<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * Anthropic-compatible Messages API — the PHP port of the wire half of
 * server/src/routes/bun/anthropic.ts.
 *
 *   POST /v1/messages               chat via the shared router
 *   POST /v1/messages/count_tokens  token estimate
 *
 * Requests are translated to the internal OpenAI chat shape, dispatched through
 * the same fallback loop as /v1/chat/completions, and translated back:
 * Claude family names come from the `anthropic_model_map` setting, and content
 * blocks (tool_use / tool_result / image) map onto OpenAI tool messages.
 */
final class AnthropicRoutes
{
    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): void
    {
        if (Auth::resolveInference($this->db, $req) === null) {
            Response::error('Invalid API key', 401, 'authentication_error')->send();
            return;
        }

        if ($req->path === '/v1/messages/count_tokens') {
            $this->countTokens($req)->send();
            return;
        }

        $this->messages($req)->send();
    }

    // ── count_tokens ──────────────────────────────────────────────────────

    private function countTokens(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        $converted = $this->toChat($body);
        if (isset($converted['error'])) {
            return Response::error($converted['error'], 400);
        }

        $chars = 0;
        foreach ($converted['messages'] as $message) {
            $chars += strlen(Support::contentToString($message['content'] ?? null));
        }
        return Response::json(['input_tokens' => (int) ceil($chars / 4)]);
    }

    // ── /v1/messages ──────────────────────────────────────────────────────

    private function messages(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        $converted = $this->toChat($body);
        if (isset($converted['error'])) {
            return Response::error($converted['error'], 400);
        }

        $stream = ($body['stream'] ?? false) === true;
        $model = $this->resolveModel(is_string($body['model'] ?? null) ? $body['model'] : null);

        $chatBody = array_filter([
            'model' => $model,
            'messages' => $converted['messages'],
            'max_tokens' => is_numeric($body['max_tokens'] ?? null) ? (int) $body['max_tokens'] : 1024,
            'temperature' => $body['temperature'] ?? null,
            'top_p' => $body['top_p'] ?? null,
            'stop' => $body['stop_sequences'] ?? null,
            'tools' => $converted['tools'] ?? null,
            'tool_choice' => $converted['tool_choice'] ?? null,
            'stream' => $stream,
        ], static fn ($v): bool => $v !== null);

        $proxy = new ProxyRoutes($this->db);
        $result = $proxy->chatCompletions($chatBody, $req->raw(), $stream);
        $error = $result[1] ?? null;
        if ($error !== null) {
            $status = is_int($result[2] ?? null) ? (int) $result[2] : 502;
            return Response::error($error, $status, $status === 429 ? 'rate_limit_error' : 'provider_error');
        }

        $outcome = $result[0];
        if (isset($outcome['stream'])) {
            $this->streamAnthropic($outcome['stream'], $outcome['first'], $model, (int) ($chatBody['max_tokens'] ?? 1024));
            return Response::noop();
        }

        return Response::json($this->toAnthropicResponse(
            $outcome['body'],
            $model,
            (int) ($chatBody['max_tokens'] ?? 1024)
        ));
    }

    // ── request conversion ────────────────────────────────────────────────

    /** @return array<mixed> */
    private function toChat(array $body): array
    {
        $messages = [];
        $system = $body['system'] ?? null;
        if (is_string($system) && trim($system) !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        } elseif (is_array($system)) {
            $text = '';
            foreach ($system as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                    $text .= $block['text'];
                }
            }
            if ($text !== '') {
                $messages[] = ['role' => 'system', 'content' => $text];
            }
        }

        $raw = $body['messages'] ?? null;
        if (!is_array($raw) || count($raw) === 0) {
            return ['error' => 'Invalid request: `messages` is required'];
        }

        foreach ($raw as $message) {
            if (!is_array($message)) {
                return ['error' => 'Invalid request: each message must be an object'];
            }
            $role = (string) ($message['role'] ?? '');
            if (!in_array($role, ['user', 'assistant'], true)) {
                return ['error' => 'Invalid request: message role must be "user" or "assistant"'];
            }
            $content = $message['content'] ?? '';
            if (is_string($content)) {
                $messages[] = ['role' => $role, 'content' => $content];
                continue;
            }
            if (!is_array($content)) {
                return ['error' => 'Invalid request: message content must be a string or an array of blocks'];
            }

            $texts = [];
            $toolCalls = [];
            $toolResults = [];
            $images = [];
            foreach ($content as $block) {
                if (!is_array($block)) {
                    continue;
                }
                $type = (string) ($block['type'] ?? '');
                if ($type === 'text' && is_string($block['text'] ?? null)) {
                    $texts[] = $block['text'];
                } elseif ($type === 'tool_use') {
                    $toolCalls[] = [
                        'id' => (string) ($block['id'] ?? ''),
                        'type' => 'function',
                        'function' => [
                            'name' => (string) ($block['name'] ?? ''),
                            'arguments' => json_encode($block['input'] ?? new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                        ],
                    ];
                } elseif ($type === 'tool_result') {
                    $toolResults[] = [
                        'role' => 'tool',
                        'tool_call_id' => (string) ($block['tool_use_id'] ?? ''),
                        'content' => Support::contentToString($block['content'] ?? ''),
                    ];
                } elseif ($type === 'image') {
                    $images[] = ['type' => 'image_url', 'image_url' => ['url' => $this->imageUrl($block)]];
                }
            }
            $text = implode("\n", $texts);

            if ($role === 'assistant') {
                $entry = ['role' => 'assistant', 'content' => $text !== '' ? $text : null];
                if (count($toolCalls) > 0) {
                    $entry['tool_calls'] = $toolCalls;
                }
                $messages[] = $entry;
                continue;
            }

            foreach ($toolResults as $toolResult) {
                $messages[] = $toolResult;
            }
            if (count($images) > 0) {
                $blocks = [];
                if ($text !== '') {
                    $blocks[] = ['type' => 'text', 'text' => $text];
                }
                $messages[] = ['role' => 'user', 'content' => array_merge($blocks, $images)];
            } elseif ($text !== '') {
                $messages[] = ['role' => 'user', 'content' => $text];
            }
        }

        $tools = null;
        if (is_array($body['tools'] ?? null) && count($body['tools']) > 0) {
            $tools = [];
            foreach ($body['tools'] as $tool) {
                if (!is_array($tool) || !is_string($tool['name'] ?? null)) {
                    continue;
                }
                $tools[] = [
                    'type' => 'function',
                    'function' => array_filter([
                        'name' => $tool['name'],
                        'description' => is_string($tool['description'] ?? null) ? $tool['description'] : null,
                        'parameters' => is_array($tool['input_schema'] ?? null)
                            ? $tool['input_schema']
                            : ['type' => 'object', 'properties' => new \stdClass()],
                    ], static fn ($v): bool => $v !== null),
                ];
            }
            if (count($tools) === 0) {
                $tools = null;
            }
        }

        $toolChoice = null;
        $choice = $body['tool_choice'] ?? null;
        if (is_array($choice)) {
            $type = (string) ($choice['type'] ?? '');
            if ($type === 'any') {
                $toolChoice = 'required';
            } elseif ($type === 'auto') {
                $toolChoice = 'auto';
            } elseif ($type === 'none') {
                $toolChoice = 'none';
            } elseif ($type === 'tool' && is_string($choice['name'] ?? null)) {
                $toolChoice = ['type' => 'function', 'function' => ['name' => $choice['name']]];
            }
        }

        return [
            'messages' => $messages,
            'tools' => $tools,
            'tool_choice' => $toolChoice,
        ];
    }

    private function imageUrl(array $block): string
    {
        $source = is_array($block['source'] ?? null) ? $block['source'] : [];
        if (($source['type'] ?? '') === 'base64' && is_string($source['data'] ?? null)) {
            $media = is_string($source['media_type'] ?? null) ? $source['media_type'] : 'image/png';
            return 'data:' . $media . ';base64,' . $source['data'];
        }
        return is_string($source['url'] ?? null) ? $source['url'] : '';
    }

    /** Claude family name → 'auto' or a pinned catalog model id. */
    private function resolveModel(?string $requested): string
    {
        $row = $this->db->prepare("SELECT value FROM settings WHERE key = 'anthropic_model_map'")->get();
        $map = $row !== null ? json_decode((string) $row['value'], true) : null;
        if (!is_array($map)) {
            $map = ['default' => 'auto', 'opus' => 'auto', 'sonnet' => 'auto', 'haiku' => 'auto'];
        }

        $name = strtolower($requested ?? '');
        $family = 'default';
        foreach (['opus', 'sonnet', 'haiku'] as $candidate) {
            if (str_contains($name, $candidate)) {
                $family = $candidate;
                break;
            }
        }
        $mapped = is_string($map[$family] ?? null) ? trim((string) $map[$family]) : 'auto';
        if ($mapped === '' || $mapped === 'auto' || str_starts_with($mapped, 'tier:')) {
            return 'auto';
        }
        return $mapped;
    }

    // ── response conversion ───────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function toAnthropicResponse(array $chat, string $model, int $maxTokens): array
    {
        $choice = $chat['choices'][0] ?? [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $finish = $choice['finish_reason'] ?? null;

        $blocks = [];
        $reasoning = $message['reasoning_content'] ?? ($message['reasoning'] ?? null);
        if (is_string($reasoning) && $reasoning !== '') {
            $blocks[] = ['type' => 'thinking', 'thinking' => $reasoning, 'signature' => ''];
        }
        $text = Support::contentToString($message['content'] ?? null);
        if ($text !== '') {
            $blocks[] = ['type' => 'text', 'text' => $text];
        }
        $toolCalls = is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [];
        foreach ($toolCalls as $call) {
            $blocks[] = [
                'type' => 'tool_use',
                'id' => (string) ($call['id'] ?? ''),
                'name' => (string) ($call['function']['name'] ?? ''),
                'input' => json_decode((string) ($call['function']['arguments'] ?? '{}'), true) ?? new \stdClass(),
            ];
        }

        $usage = is_array($chat['usage'] ?? null) ? $chat['usage'] : [];
        $stopReason = count($toolCalls) > 0 || $finish === 'tool_calls'
            ? 'tool_use'
            : ($finish === 'length' ? 'max_tokens' : 'end_turn');

        return [
            'id' => 'msg_' . bin2hex(random_bytes(12)),
            'type' => 'message',
            'role' => 'assistant',
            'model' => $model,
            'content' => $blocks,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => [
                'input_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            ],
        ];
    }

    /**
     * Translate the OpenAI delta generator into Anthropic's SSE event sequence.
     *
     * @param \Generator<int,array<string,mixed>> $gen
     * @param array<string,mixed>                 $first
     */
    private function streamAnthropic(\Generator $gen, array $first, string $model, int $maxTokens): void
    {
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
        @ob_end_flush();
        flush();

        $send = static function (string $event, array $payload): void {
            echo 'event: ' . $event . "\n";
            echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
            flush();
        };

        $messageId = 'msg_' . bin2hex(random_bytes(12));
        $send('message_start', [
            'type' => 'message_start',
            'message' => [
                'id' => $messageId,
                'type' => 'message',
                'role' => 'assistant',
                'model' => $model,
                'content' => [],
                'stop_reason' => null,
                'stop_sequence' => null,
                'usage' => ['input_tokens' => 0, 'output_tokens' => 0],
            ],
        ]);

        $blockIndex = 0;
        $textStarted = false;
        $toolIndexBySlot = [];
        $finish = null;

        $handle = function (array $chunk) use (&$blockIndex, &$textStarted, &$toolIndexBySlot, &$finish, $send): void {
            $choice = $chunk['choices'][0] ?? [];
            if (isset($choice['finish_reason']) && $choice['finish_reason'] !== null) {
                $finish = (string) $choice['finish_reason'];
            }
            $delta = is_array($choice['delta'] ?? null) ? $choice['delta'] : [];

            $text = $delta['content'] ?? null;
            if (is_string($text) && $text !== '') {
                if (!$textStarted) {
                    $send('content_block_start', [
                        'type' => 'content_block_start',
                        'index' => $blockIndex,
                        'content_block' => ['type' => 'text', 'text' => ''],
                    ]);
                    $textStarted = true;
                }
                $send('content_block_delta', [
                    'type' => 'content_block_delta',
                    'index' => $blockIndex,
                    'delta' => ['type' => 'text_delta', 'text' => $text],
                ]);
            }

            foreach (($delta['tool_calls'] ?? []) as $call) {
                $slot = (int) ($call['index'] ?? 0);
                if (!isset($toolIndexBySlot[$slot])) {
                    if ($textStarted) {
                        $send('content_block_stop', ['type' => 'content_block_stop', 'index' => $blockIndex]);
                        $blockIndex++;
                        $textStarted = false;
                    }
                    $toolIndexBySlot[$slot] = $blockIndex;
                    $send('content_block_start', [
                        'type' => 'content_block_start',
                        'index' => $blockIndex,
                        'content_block' => [
                            'type' => 'tool_use',
                            'id' => (string) ($call['id'] ?? ''),
                            'name' => (string) ($call['function']['name'] ?? ''),
                            'input' => new \stdClass(),
                        ],
                    ]);
                }
                $args = $call['function']['arguments'] ?? '';
                if (is_string($args) && $args !== '') {
                    $send('content_block_delta', [
                        'type' => 'content_block_delta',
                        'index' => $toolIndexBySlot[$slot],
                        'delta' => ['type' => 'input_json_delta', 'partial_json' => $args],
                    ]);
                }
            }
        };

        $handle($first);
        while ($gen->valid()) {
            $gen->next();
            if (!$gen->valid()) {
                break;
            }
            $chunk = $gen->current();
            if (is_array($chunk)) {
                $handle($chunk);
            }
            if (connection_aborted()) {
                return;
            }
        }

        if ($textStarted) {
            $send('content_block_stop', ['type' => 'content_block_stop', 'index' => $blockIndex]);
        }
        foreach ($toolIndexBySlot as $index) {
            $send('content_block_stop', ['type' => 'content_block_stop', 'index' => $index]);
        }

        $stopReason = count($toolIndexBySlot) > 0 || $finish === 'tool_calls'
            ? 'tool_use'
            : ($finish === 'length' ? 'max_tokens' : 'end_turn');
        $send('message_delta', [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null],
            'usage' => ['output_tokens' => 0],
        ]);
        $send('message_stop', ['type' => 'message_stop']);
    }
}
