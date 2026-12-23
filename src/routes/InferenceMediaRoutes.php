<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Services\EmbeddingRunner;
use Freellmapi\Services\ImageRunner;

/**
 * The non-chat OpenAI-compatible inference surfaces:
 *
 *   POST /v1/embeddings           auto | family | provider model id
 *   POST /v1/images/generations   auto | media model id
 *
 * Both authenticate exactly like /v1/chat/completions (unified key, client
 * profile, or loopback) and both fail over only WITHIN their own catalog —
 * embeddings within one family, images across image providers.
 */
final class InferenceMediaRoutes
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

        return $req->path === '/v1/embeddings'
            ? $this->embeddings($body)
            : $this->images($body);
    }

    // ── /v1/embeddings ────────────────────────────────────────────────────

    private function embeddings(array $body): Response
    {
        $input = $body['input'] ?? null;
        $inputs = [];
        if (is_string($input) && $input !== '') {
            $inputs = [$input];
        } elseif (is_array($input)) {
            foreach ($input as $value) {
                if (is_string($value) && $value !== '') {
                    $inputs[] = $value;
                }
            }
        }
        if (count($inputs) === 0) {
            return Response::error('Invalid request: `input` is required', 400);
        }

        $model = is_string($body['model'] ?? null) ? $body['model'] : null;
        $dimensions = null;
        if (array_key_exists('dimensions', $body)) {
            if (!is_numeric($body['dimensions']) || (int) $body['dimensions'] <= 0) {
                return Response::error('Invalid request: `dimensions` must be a positive integer', 400);
            }
            $dimensions = (int) $body['dimensions'];
        }

        try {
            $result = (new EmbeddingRunner($this->db))->run($model, $inputs, $dimensions);
        } catch (\Throwable $e) {
            return $this->failure('embedding error: ', $e);
        }

        $data = [];
        foreach ($result['vectors'] as $index => $vector) {
            $data[] = ['object' => 'embedding', 'index' => $index, 'embedding' => $vector];
        }

        return Response::json([
            'object' => 'list',
            'data' => $data,
            'model' => $result['family'],
            'provider' => $result['platform'],
            'usage' => [
                'prompt_tokens' => $result['inputTokens'],
                'total_tokens' => $result['inputTokens'],
            ],
        ]);
    }

    // ── /v1/images/generations ────────────────────────────────────────────

    private function images(array $body): Response
    {
        $prompt = is_string($body['prompt'] ?? null) ? trim((string) $body['prompt']) : '';
        if ($prompt === '') {
            return Response::error('Invalid request: `prompt` is required', 400);
        }
        $model = is_string($body['model'] ?? null) ? $body['model'] : null;

        $n = 1;
        if (array_key_exists('n', $body)) {
            if (!is_numeric($body['n']) || (int) $body['n'] < 1 || (int) $body['n'] > 4) {
                return Response::error('Invalid request: `n` must be between 1 and 4', 400);
            }
            $n = (int) $body['n'];
        }
        $size = is_string($body['size'] ?? null) ? $body['size'] : null;

        try {
            $result = (new ImageRunner($this->db))->run($model, $prompt, $n, $size);
        } catch (\Throwable $e) {
            return $this->failure('image generation error: ', $e);
        }

        return Response::json([
            'created' => time(),
            'data' => $result['images'],
            'model' => $result['modelId'],
            'provider' => $result['platform'],
        ]);
    }

    // ── Error mapping ─────────────────────────────────────────────────────

    private function failure(string $prefix, \Throwable $e): Response
    {
        $status = $e->getCode() >= 400 && $e->getCode() < 600 ? (int) $e->getCode() : 502;
        $type = match ($status) {
            400, 413 => 'invalid_request_error',
            401 => 'authentication_error',
            429 => 'rate_limit_error',
            default => 'server_error',
        };
        return Response::error($prefix . $e->getMessage(), $status, $type);
    }
}
