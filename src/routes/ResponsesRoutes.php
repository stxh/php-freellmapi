<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * OpenAI-compatible Responses API — the PHP port of the wire half of
 * server/src/routes/bun/responses.ts.
 *
 *   POST /v1/responses   (non-stream + stream)
 *
 * `input` may be a string or an array of message/input items; `instructions`
 * becomes the system message. The request runs through the same fallback loop
 * as /v1/chat/completions and the answer is rebuilt as a Responses object.
 */
final class ResponsesRoutes
{
    private const EMPTY_TEXT = 'No output was produced.';

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        if (Auth::resolveInference($this->db, $req) === null) {
            return Response::error('Invalid API key', 401, 'authentication_error');
        }

        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        $messages = $this->toChatMessages($body);
        if (isset($messages['error'])) {
            return Response::error($messages['error'], 400);
        }

        $stream = ($body['stream'] ?? false) === true;
        $model = is_string($body['model'] ?? null) && trim((string) $body['model']) !== ''
            ? trim((string) $body['model'])
            : 'auto';

        $chatBody = array_filter([
            'model' => $model,
            'messages' => $messages['messages'],
            'max_tokens' => is_numeric($body['max_output_tokens'] ?? null) ? (int) $body['max_output_tokens'] : null,
            'temperature' => $body['temperature'] ?? null,
            'top_p' => $body['top_p'] ?? null,
            'tools' => $messages['tools'],
            'tool_choice' => $messages['tool_choice'],
            'stream' => $stream,
        ], static fn ($v): bool => $v !== null);

        $result = (new ProxyRoutes($this->db))->chatCompletions($chatBody, $req->raw(), $stream);
        $error = $result[1] ?? null;
        if ($error !== null) {
            $status = is_int($result[2] ?? null) ? (int) $result[2] : 502;
            return Response::error($error, $status, $status === 429 ? 'rate_limit_error' : 'provider_error');
        }

        $outcome = $result[0];
        $responseId = 'resp_' . bin2hex(random_bytes(12));

        if (isset($outcome['stream'])) {
            $this->streamResponses($outcome['stream'], $outcome['first'], $model, $responseId);
            return Response::noop();
        }

        $choice = $outcome['body']['choices'][0] ?? [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $text = Support::contentToString($message['content'] ?? null);
        $usage = is_array($outcome['body']['usage'] ?? null) ? $outcome['body']['usage'] : [];

        $output = [];
        if ($text !== '') {
            $output[] = [
                'type' => 'message',
                'id' => 'msg_' . bin2hex(random_bytes(8)),
                'status' => 'completed',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]],
            ];
        }
        foreach (($message['tool_calls'] ?? []) as $call) {
            if (!is_array($call)) {
                continue;
            }
            $output[] = [
                'type' => 'function_call',
                'id' => 'fc_' . bin2hex(random_bytes(8)),
                'call_id' => (string) ($call['id'] ?? ''),
                'name' => (string) ($call['function']['name'] ?? ''),
                'arguments' => (string) ($call['function']['arguments'] ?? '{}'),
                'status' => 'completed',
            ];
        }

        $prompt = (int) ($usage['prompt_tokens'] ?? 0);
        $completion = (int) ($usage['completion_tokens'] ?? 0);

        return Response::json([
            'id' => $responseId,
            'object' => 'response',
            'created_at' => time(),
            'status' => 'completed',
            'model' => $model,
            'output' => $output,
            'output_text' => $text,
            'usage' => [
                'input_tokens' => $prompt,
                'input_tokens_details' => ['cached_tokens' => 0],
                'output_tokens' => $completion,
                'output_tokens_details' => ['reasoning_tokens' => 0],
                'total_tokens' => $prompt + $completion,
            ],
        ]);
    }

    // ── request conversion ────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function toChatMessages(array $body): array
    {
        $messages = [];

        $instructions = $body['instructions'] ?? null;
        if (is_string($instructions) && trim($instructions) !== '') {
            $messages[] = ['role' => 'system', 'content' => $instructions];
        }

        $input = $body['input'] ?? null;
        if (is_string($input)) {
            $messages[] = ['role' => 'user', 'content' => $input];
        } elseif (is_array($input)) {
            foreach ($input as $item) {
                if (is_string($item)) {
                    $messages[] = ['role' => 'user', 'content' => $item];
                    continue;
                }
                if (!is_array($item)) {
                    continue;
                }
                $type = (string) ($item['type'] ?? 'message');
                if ($type === 'message') {
                    $role = (string) ($item['role'] ?? 'user');
                    if ($role === 'developer') {
                        $role = 'system';
                    }
                    if (!in_array($role, ['system', 'user', 'assistant', 'tool'], true)) {
                        $role = 'user';
                    }
                    $messages[] = ['role' => $role, 'content' => $this->partsToString($item['content'] ?? '')];
                    continue;
                }
                if ($type === 'function_call_output') {
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => (string) ($item['call_id'] ?? ''),
                        'content' => $this->partsToString($item['output'] ?? ''),
                    ];
                    continue;
                }
                if ($type === 'function_call') {
                    $messages[] = [
                        'role' => 'assistant',
                        'content' => null,
                        'tool_calls' => [[
                            'id' => (string) ($item['call_id'] ?? ''),
                            'type' => 'function',
                            'function' => [
                                'name' => (string) ($item['name'] ?? ''),
                                'arguments' => (string) ($item['arguments'] ?? '{}'),
                            ],
                        ]],
                    ];
                }
            }
        } elseif ($input !== null) {
            return ['error' => 'Invalid request: `input` must be a string or an array'];
        }

        if (count($messages) === 0) {
            return ['error' => 'Invalid request: `input` is required'];
        }

        $tools = null;
        if (is_array($body['tools'] ?? null)) {
            foreach ($body['tools'] as $tool) {
                if (!is_array($tool) || ($tool['type'] ?? '') !== 'function' || !is_string($tool['name'] ?? null)) {
                    continue;
                }
                $tools[] = [
                    'type' => 'function',
                    'function' => array_filter([
                        'name' => $tool['name'],
                        'description' => is_string($tool['description'] ?? null) ? $tool['description'] : null,
                        'parameters' => is_array($tool['parameters'] ?? null) ? $tool['parameters'] : null,
                    ], static fn ($v): bool => $v !== null),
                ];
            }
            if ($tools === [] || $tools === null) {
                $tools = null;
            }
        }

        $toolChoice = null;
        $choice = $body['tool_choice'] ?? null;
        if (is_string($choice)) {
            $toolChoice = $choice;
        } elseif (is_array($choice) && is_string($choice['name'] ?? null)) {
            $toolChoice = ['type' => 'function', 'function' => ['name' => $choice['name']]];
        }

        return ['messages' => $messages, 'tools' => $tools, 'tool_choice' => $toolChoice];
    }

    private function partsToString(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return '';
        }
        $out = '';
        foreach ($content as $part) {
            if (is_string($part)) {
                $out .= $part;
                continue;
            }
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $out .= $part['text'];
            }
        }
        return $out;
    }

    /**
     * Translate the OpenAI delta generator into Responses SSE events.
     *
     * @param \Generator<int,array<string,mixed>> $gen
     * @param array<string,mixed>                 $first
     */
    private function streamResponses(\Generator $gen, array $first, string $model, string $responseId): void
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

        $itemId = 'msg_' . bin2hex(random_bytes(8));
        $send('response.created', [
            'type' => 'response.created',
            'response' => [
                'id' => $responseId,
                'object' => 'response',
                'created_at' => time(),
                'status' => 'in_progress',
                'model' => $model,
                'output' => [],
                'output_text' => '',
            ],
        ]);

        $text = '';
        $handle = function (array $chunk) use (&$text, $send, $itemId): void {
            $choice = $chunk['choices'][0] ?? [];
            $delta = is_array($choice['delta'] ?? null) ? $choice['delta'] : [];
            $piece = $delta['content'] ?? null;
            if (!is_string($piece) || $piece === '') {
                return;
            }
            if ($text === '') {
                $send('response.output_item.added', [
                    'type' => 'response.output_item.added',
                    'output_index' => 0,
                    'item' => [
                        'id' => $itemId,
                        'type' => 'message',
                        'status' => 'in_progress',
                        'role' => 'assistant',
                        'content' => [],
                    ],
                ]);
                $send('response.content_part.added', [
                    'type' => 'response.content_part.added',
                    'item_id' => $itemId,
                    'output_index' => 0,
                    'content_index' => 0,
                    'part' => ['type' => 'output_text', 'text' => '', 'annotations' => []],
                ]);
            }
            $text .= $piece;
            $send('response.output_text.delta', [
                'type' => 'response.output_text.delta',
                'item_id' => $itemId,
                'output_index' => 0,
                'content_index' => 0,
                'delta' => $piece,
            ]);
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

        $output = [];
        if ($text !== '') {
            $output[] = [
                'type' => 'message',
                'id' => $itemId,
                'status' => 'completed',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]],
            ];
            $send('response.output_text.done', [
                'type' => 'response.output_text.done',
                'item_id' => $itemId,
                'output_index' => 0,
                'content_index' => 0,
                'text' => $text,
            ]);
        }

        $send('response.completed', [
            'type' => 'response.completed',
            'response' => [
                'id' => $responseId,
                'object' => 'response',
                'created_at' => time(),
                'status' => 'completed',
                'model' => $model,
                'output' => $output,
                'output_text' => $text,
                'usage' => [
                    'input_tokens' => 0,
                    'output_tokens' => 0,
                    'total_tokens' => 0,
                ],
            ],
        ]);
    }
}
