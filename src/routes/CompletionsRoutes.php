<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * Legacy OpenAI completions — the PHP port of
 * server/src/routes/bun/completions.ts.
 *
 *   POST /v1/completions   (non-stream + stream)
 *
 * The prompt/suffix form is converted to a user message and dispatched through
 * the same fallback loop as the chat surface, then rebuilt as the
 * `text_completion` object old SDKs expect.
 */
final class CompletionsRoutes
{
    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        if (Auth::resolveInference($this->db, $req) === null) {
            return Response::error('Invalid API key', 401, 'authentication_error');
        }
        if (!$req->isMethod('POST')) {
            return Response::error('Method not allowed', 405, 'invalid_request_error');
        }

        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        $prompt = $body['prompt'] ?? '';
        if (is_array($prompt)) {
            // Batched prompts are not part of the contract this shim serves.
            return Response::error('Invalid request: `prompt` must be a string', 400);
        }
        if (!is_string($prompt)) {
            return Response::error('Invalid request: `prompt` must be a string', 400);
        }
        $suffix = is_string($body['suffix'] ?? null) ? $body['suffix'] : null;

        $messages = $suffix !== null && $suffix !== ''
            ? [[
                'role' => 'user',
                'content' => $prompt . "\n\nComplete the text before this suffix:\n" . $suffix,
            ]]
            : [['role' => 'user', 'content' => $prompt]];

        $stream = ($body['stream'] ?? false) === true;
        $maxTokens = is_numeric($body['max_tokens'] ?? null) && (int) $body['max_tokens'] > 0
            ? (int) $body['max_tokens']
            : 128;

        $chatBody = array_filter([
            'model' => is_string($body['model'] ?? null) ? $body['model'] : 'auto',
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'temperature' => $body['temperature'] ?? null,
            'top_p' => $body['top_p'] ?? null,
            'stop' => $body['stop'] ?? null,
            'stream' => $stream,
        ], static fn ($v): bool => $v !== null);

        $result = (new ProxyRoutes($this->db))->chatCompletions($chatBody, $req->raw(), $stream);
        $error = $result[1] ?? null;
        if ($error !== null) {
            $status = is_int($result[2] ?? null) ? (int) $result[2] : 502;
            return Response::error($error, $status, $status === 429 ? 'rate_limit_error' : 'provider_error');
        }

        $outcome = $result[0];
        $model = (string) ($chatBody['model'] ?? 'auto');

        if (isset($outcome['stream'])) {
            $this->streamCompletion($outcome['stream'], $outcome['first'], $model);
            return Response::noop();
        }

        $choice = $outcome['body']['choices'][0] ?? [];
        $usage = is_array($outcome['body']['usage'] ?? null) ? $outcome['body']['usage'] : [];

        return Response::json([
            'id' => 'cmpl-' . bin2hex(random_bytes(12)),
            'object' => 'text_completion',
            'created' => time(),
            'model' => $model,
            'choices' => [[
                'text' => Support::contentToString($choice['message']['content'] ?? null),
                'index' => 0,
                'logprobs' => null,
                'finish_reason' => $choice['finish_reason'] ?? 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
            ],
        ]);
    }

    /**
     * OpenAI legacy-completions SSE: `text_completion` chunks whose choice holds
     * `text` rather than a `delta` object.
     *
     * @param \Generator<int,array<string,mixed>> $gen
     * @param array<string,mixed>                 $first
     */
    private function streamCompletion(\Generator $gen, array $first, string $model): void
    {
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
        @ob_end_flush();
        flush();

        $id = 'cmpl-' . bin2hex(random_bytes(12));
        $created = time();

        $write = static function (string $text, ?string $finish = null) use ($id, $created, $model): void {
            echo 'data: ' . json_encode([
                'id' => $id,
                'object' => 'text_completion',
                'created' => $created,
                'model' => $model,
                'choices' => [[
                    'text' => $text,
                    'index' => 0,
                    'logprobs' => null,
                    'finish_reason' => $finish,
                ]],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
            flush();
        };

        $emit = static function (array $chunk) use ($write): ?string {
            $choice = $chunk['choices'][0] ?? [];
            $piece = $choice['delta']['content'] ?? null;
            if (is_string($piece) && $piece !== '') {
                $write($piece);
            }
            return isset($choice['finish_reason']) && $choice['finish_reason'] !== null
                ? (string) $choice['finish_reason']
                : null;
        };

        $finish = $emit($first);
        while ($gen->valid()) {
            $gen->next();
            if (!$gen->valid()) {
                break;
            }
            $chunk = $gen->current();
            if (is_array($chunk)) {
                $finish = $emit($chunk) ?? $finish;
            }
            if (connection_aborted()) {
                return;
            }
        }
        $write('', $finish ?? 'stop');
        echo "data: [DONE]\n\n";
        flush();
    }
}
