<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Services\ModelGroups;

/**
 * Native Gemini wire surface (a pragmatic subset of
 * server/src/routes/bun/gemini.ts for the PHP port):
 *
 *   GET  /v1beta/models
 *   GET  /v1beta/models/{model}
 *   POST /v1beta/models/{model}:generateContent
 *   POST /v1beta/models/{model}:streamGenerateContent
 *   POST /v1beta/models/{model}:countTokens
 *
 * Requests are translated to the OpenAI-compatible chat path implemented by
 * ProxyRoutes, then translated back to Gemini's response envelope.
 */
final class GeminiRoutes
{
    public function __construct(private readonly Db $db, private readonly ProxyRoutes $proxy)
    {
    }

    public function handle(Request $req): void
    {
        if (!$this->authorize($req)) {
            $this->sendError(401, 'Invalid API key', 'UNAUTHENTICATED');
            return;
        }

        $path = rtrim($req->path, '/');
        $method = $req->method;

        if (($path === '/v1beta/models') && $method === 'GET') {
            $this->listModels($req);
            return;
        }

        if (preg_match('#^/v1beta/models/(.+):(generateContent|streamGenerateContent|countTokens)$#', $path, $m)) {
            $model = rawurldecode($m[1]);
            $action = $m[2];
            if ($method !== 'POST') {
                $this->sendError(405, 'Method not allowed', 'FAILED_PRECONDITION');
                return;
            }
            if ($action === 'countTokens') {
                $this->countTokens($req);
                return;
            }
            $this->generateContent($req, $model, $action === 'streamGenerateContent');
            return;
        }

        if (preg_match('#^/v1beta/models/([^/:]+)$#', $path, $m) && $method === 'GET') {
            $this->getModel(rawurldecode($m[1]));
            return;
        }

        $this->sendError(404, 'Not found', 'NOT_FOUND');
    }

    private function authorize(Request $req): bool
    {
        $token = $req->header('x-goog-api-key') ?? $req->query('key') ?? $req->bearer();
        if ($token === null || $token === '') {
            return $req->isLoopback();
        }
        if (Auth::timingSafeEqual($token, Auth::unifiedKey($this->db))) {
            return true;
        }
        return $req->isLoopback();
    }

    private function listModels(Request $req): void
    {
        $listing = ModelGroups::buildModelListing($this->db);
        $availableOnly = strtolower((string) $req->query('available', ''));
        $onlyAvailable = in_array($availableOnly, ['1', 'true', 'yes'], true);

        $models = [[
            'name' => 'models/auto',
            'displayName' => 'Auto (router picks the best available model)',
            'description' => 'FreeLLMAPI automatically selects the best available model',
            'inputTokenLimit' => $listing['autoContextWindow'] ?: 128000,
            'outputTokenLimit' => 8192,
            'supportedGenerationMethods' => ['generateContent', 'streamGenerateContent', 'countTokens'],
            'version' => 'auto',
        ]];
        foreach ($listing['models'] as $model) {
            if ($onlyAvailable && (int) ($model['available'] ?? 0) !== 1) {
                continue;
            }
            $models[] = $this->modelShape($model);
        }

        json_response(['models' => $models]);
    }

    private function getModel(string $id): void
    {
        if ($id === 'auto') {
            json_response($this->modelShape(null, null, 'auto'));
            return;
        }
        $listing = ModelGroups::buildModelListing($this->db);
        foreach ($listing['models'] as $model) {
            if ((string) $model['id'] === $id) {
                json_response($this->modelShape($model));
                return;
            }
        }
        $this->sendError(404, "Model '{$id}' not found", 'NOT_FOUND');
    }

    private function modelShape(?array $model, ?int $autoContextWindow = null, string $id = 'auto'): array
    {
        $context = (int) ($model !== null
            ? ($model['contextWindow'] ?? 0)
            : ($autoContextWindow ?? 128000));
        return [
            'name' => 'models/' . ($model['id'] ?? $id),
            'displayName' => (string) ($model['name'] ?? 'Auto (router picks the best available model)'),
            'description' => $model !== null
                ? 'FreeLLMAPI catalog model served by ' . (string) ($model['ownedBy'] ?? 'freellmapi')
                : 'FreeLLMAPI automatically selects the best available model',
            'inputTokenLimit' => $context,
            'outputTokenLimit' => min(8192, $context),
            'supportedGenerationMethods' => ['generateContent', 'streamGenerateContent', 'countTokens'],
            'version' => (string) ($model['id'] ?? $id),
        ];
    }

    private function generateContent(Request $req, string $model, bool $stream): void
    {
        $body = $req->json();
        $messages = $this->toMessages($body);
        if ($messages === []) {
            $this->sendError(400, "Request must contain a non-empty 'contents' array", 'INVALID_ARGUMENT');
            return;
        }

        $generation = is_array($body['generationConfig'] ?? null) ? $body['generationConfig'] : [];
        $oai = [
            'model' => preg_replace('#^models/#', '', $model),
            'messages' => $messages,
            'stream' => $stream,
        ];
        if (isset($generation['temperature'])) {
            $oai['temperature'] = $generation['temperature'];
        }
        if (isset($generation['topP'])) {
            $oai['top_p'] = $generation['topP'];
        }
        if (isset($generation['maxOutputTokens'])) {
            $oai['max_tokens'] = $generation['maxOutputTokens'];
        }
        if (isset($generation['stopSequences']) && is_array($generation['stopSequences'])) {
            $oai['stop'] = $generation['stopSequences'];
        }

        $raw = json_encode($oai, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $result = $this->proxy->chatCompletions($oai, $raw, $stream);
        $outcome = $result[0];
        $error = $result[1] ?? null;
        $status = $result[2] ?? null;
        if ($error !== null) {
            $code = is_int($status) ? $status : 502;
            $this->sendError($code, (string) $error, $code === 429 ? 'RESOURCE_EXHAUSTED' : 'INTERNAL');
            return;
        }

        if ($stream && isset($outcome['stream'])) {
            $this->streamResponse($outcome['stream'], $outcome['first']);
            return;
        }

        $completion = $outcome['body'] ?? [];
        $choice = $completion['choices'][0] ?? [];
        $text = $this->contentToText($choice['message']['content'] ?? '');
        $finish = $this->finishReason($choice['finish_reason'] ?? 'stop');
        $usage = $completion['usage'] ?? [];

        json_response([
            'candidates' => [[
                'content' => ['role' => 'model', 'parts' => [['text' => $text]]],
                'finishReason' => $finish,
                'index' => 0,
            ]],
            'usageMetadata' => [
                'promptTokenCount' => (int) ($usage['prompt_tokens'] ?? 0),
                'candidatesTokenCount' => (int) ($usage['completion_tokens'] ?? 0),
                'totalTokenCount' => (int) ($usage['total_tokens'] ?? 0),
            ],
            'modelVersion' => (string) ($completion['model'] ?? $model),
        ]);
    }

    /** @param \Generator<int,array<string,mixed>> $gen */
    private function streamResponse(\Generator $gen, array $first): void
    {
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        @ob_end_flush();
        flush();

        $write = static function (array $chunk): void {
            echo 'data: ' . json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
            flush();
        };
        $emit = function (array $chunk) use ($write): bool {
            $choice = $chunk['choices'][0] ?? null;
            if (!is_array($choice)) {
                return false;
            }
            $delta = $this->contentToText($choice['delta']['content'] ?? '');
            if ($delta !== '') {
                $write(['candidates' => [[
                    'content' => ['role' => 'model', 'parts' => [['text' => $delta]]],
                    'index' => 0,
                ]]]);
            }
            $finish = $choice['finish_reason'] ?? null;
            if (is_string($finish) && $finish !== '') {
                $write(['candidates' => [[
                    'content' => ['role' => 'model', 'parts' => [['text' => '']]],
                    'finishReason' => $this->finishReason($finish),
                    'index' => 0,
                ]]]);
                return true;
            }
            return false;
        };

        $emit($first);
        while ($gen->valid()) {
            $gen->next();
            if (!$gen->valid()) {
                break;
            }
            $chunk = $gen->current();
            if (is_array($chunk) && $emit($chunk)) {
                break;
            }
            if (connection_aborted()) {
                break;
            }
        }
        flush();
    }

    private function countTokens(Request $req): void
    {
        $body = $req->json();
        $text = '';
        foreach ((array) ($body['contents'] ?? []) as $content) {
            $text .= $this->partsToText($content['parts'] ?? []);
        }
        if (isset($body['systemInstruction'])) {
            $text .= $this->partsToText($body['systemInstruction']['parts'] ?? []);
        }
        json_response(['totalTokens' => max(1, (int) ceil(strlen($text) / 4))]);
    }

    /** @return list<array{role:string,content:string}> */
    private function toMessages(array $body): array
    {
        $messages = [];
        $system = '';
        if (isset($body['systemInstruction'])) {
            $system = $this->partsToText($body['systemInstruction']['parts'] ?? []);
        }
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        foreach ((array) ($body['contents'] ?? []) as $content) {
            if (!is_array($content)) {
                continue;
            }
            $text = $this->partsToText($content['parts'] ?? []);
            if ($text === '') {
                continue;
            }
            $role = ($content['role'] ?? 'user') === 'model' ? 'assistant' : 'user';
            $messages[] = ['role' => $role, 'content' => $text];
        }
        return $messages;
    }

    private function partsToText(mixed $parts): string
    {
        if (!is_array($parts)) {
            return '';
        }
        $out = [];
        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }
            if (isset($part['text'])) {
                $out[] = (string) $part['text'];
            } elseif (isset($part['functionCall']) || isset($part['functionResponse'])) {
                $out[] = json_encode($part, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            }
        }
        return implode("\n", $out);
    }

    private function contentToText(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (is_array($content)) {
            $out = [];
            foreach ($content as $part) {
                if (is_string($part)) {
                    $out[] = $part;
                } elseif (is_array($part) && isset($part['text'])) {
                    $out[] = (string) $part['text'];
                }
            }
            return implode('', $out);
        }
        return '';
    }

    private function finishReason(string $reason): string
    {
        return match (strtolower($reason)) {
            'length', 'max_tokens' => 'MAX_TOKENS',
            'content_filter', 'safety' => 'SAFETY',
            'tool_calls', 'function_call' => 'STOP',
            default => 'STOP',
        };
    }

    private function sendError(int $status, string $message, string $code): void
    {
        json_response([
            'error' => [
                'code' => $status,
                'message' => $message,
                'status' => strtoupper($code),
            ],
        ], $status);
    }
}
