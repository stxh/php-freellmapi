<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Net;

/**
 * Embedding requests — the PHP port of the routing half of
 * services/embeddings.ts.
 *
 * Failover only ever happens WITHIN one family: the same model on another
 * provider produces compatible vectors, a different model does not. A family
 * with no enabled provider is a 503, never a silent switch to another model.
 */
final class EmbeddingRunner
{
    private const TIMEOUT_SECONDS = 45;
    private const DEFAULT_FAMILY = 'gemini-embedding-001';

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param list<string> $inputs
     * @return array{vectors:list<list<float>>,family:string,platform:string,inputTokens:int}
     */
    public function run(?string $model, array $inputs, ?int $dimensions = null): array
    {
        $family = $this->resolveFamily($model);
        if ($family === null) {
            throw new \RuntimeException(
                "Unknown embedding model '" . ($model ?? '') . "'. Use 'auto', a family name, or a provider model id.",
                400
            );
        }

        $chain = $this->db->prepare(
            'SELECT * FROM embedding_models WHERE family = ? AND enabled = 1 ORDER BY priority ASC, id ASC'
        )->all($family);
        if (count($chain) === 0) {
            throw new \RuntimeException("No enabled providers for embedding family '" . $family . "'.", 503);
        }

        $estimatedTokens = $this->estimateTokens($inputs);
        $lastError = null;

        foreach ($chain as $row) {
            $platform = (string) $row['platform'];
            $modelId = (string) $row['model_id'];
            $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
            $scope = (string) ($row['endpoint_scope'] ?? '');

            $keys = ProviderKeys::forRow($this->db, $platform, $keyId, $scope !== '' ? $scope : null);
            if ($keys === []) {
                $lastError = "no usable key for {$platform}";
                continue;
            }

            foreach ($keys as $key) {
                $startedAt = (int) round(microtime(true) * 1000);
                try {
                    [$status, $payload] = $this->call(
                        $key['baseUrl'],
                        $key['apiKey'],
                        $modelId,
                        $inputs,
                        $dimensions
                    );
                } catch (\Throwable $e) {
                    // A transport failure is still a request attempt: log it so
                    // the analytics page sees the whole story, not just HTTP ones.
                    $lastError = $e->getMessage();
                    $this->log($platform, $modelId, $key['keyId'], 'error', $estimatedTokens, 0,
                        (int) round(microtime(true) * 1000) - $startedAt, $lastError, 'embedding');
                    continue;
                }
                $latency = (int) round(microtime(true) * 1000) - $startedAt;

                if ($status < 200 || $status >= 300 || !is_array($payload)) {
                    $lastError = $this->shortError($payload, $status);
                    $this->log($platform, $modelId, $key['keyId'], 'error', $estimatedTokens, 0, $latency, $lastError, 'embedding');
                    if ($status === 401 || $status === 403) {
                        $this->markKey($key['keyId'], 'invalid', $lastError);
                    }
                    if ($status === 429 || $status >= 500) {
                        (new RateLimit($this->db))->setCooldown($platform, $modelId, $key['keyId'], 120_000);
                    }
                    continue;
                }

                $vectors = $this->extractVectors($payload);
                if ($vectors === []) {
                    $lastError = 'provider returned no embedding vectors';
                    $this->log($platform, $modelId, $key['keyId'], 'error', $estimatedTokens, 0, $latency, $lastError, 'embedding');
                    continue;
                }

                $usage = is_array($payload['usage'] ?? null) ? $payload['usage'] : [];
                $promptTokens = (int) ($usage['prompt_tokens'] ?? $estimatedTokens);
                $this->log($platform, $modelId, $key['keyId'], 'success', $promptTokens, $promptTokens, $latency, null, 'embedding');
                (new RateLimit($this->db))->recordRequest($platform, $modelId, $key['keyId']);
                (new RateLimit($this->db))->recordTokens($platform, $modelId, $key['keyId'], $promptTokens);

                return [
                    'vectors' => $vectors,
                    'family' => $family,
                    'platform' => $platform,
                    'inputTokens' => $promptTokens,
                ];
            }
        }

        throw new \RuntimeException(
            'every provider for embedding family \'' . $family . '\' failed' . ($lastError !== null ? ' (last: ' . $lastError . ')' : ''),
            502
        );
    }

    /** `auto`/omitted → the configured default; otherwise a family name or a provider model id. */
    private function resolveFamily(?string $model): ?string
    {
        $requested = $model === null ? '' : trim($model);
        if ($requested === '' || strtolower($requested) === 'auto') {
            $row = $this->db->prepare("SELECT value FROM settings WHERE key = 'embeddings_default_family'")->get();
            $default = $row !== null && trim((string) $row['value']) !== ''
                ? (string) $row['value']
                : self::DEFAULT_FAMILY;
            return $this->familyExists($default) ? $default : $this->firstFamily();
        }

        if ($this->familyExists($requested)) {
            return $requested;
        }

        $row = $this->db->prepare(
            'SELECT family FROM embedding_models WHERE model_id = ? ORDER BY priority ASC, id ASC LIMIT 1'
        )->get($requested);
        if ($row !== null && trim((string) $row['family']) !== '') {
            return (string) $row['family'];
        }

        // Family names are matched loosely ("BGEM3" vs "bge-m3").
        $normalized = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $requested) ?? '');
        foreach ($this->db->prepare('SELECT DISTINCT family FROM embedding_models')->all() as $candidate) {
            $family = (string) $candidate['family'];
            if (strtolower($family) === $normalized) {
                return $family;
            }
        }
        return null;
    }

    private function familyExists(string $family): bool
    {
        return $this->db->prepare('SELECT 1 FROM embedding_models WHERE family = ? LIMIT 1')->get($family) !== null;
    }

    private function firstFamily(): ?string
    {
        $row = $this->db->prepare(
            'SELECT family FROM embedding_models WHERE enabled = 1 ORDER BY priority ASC, id ASC LIMIT 1'
        )->get();
        return $row === null ? null : (string) $row['family'];
    }

    /**
     * One upstream POST {base}/embeddings.
     *
     * @param list<string> $inputs
     * @return array{0:int,1:?array}
     */
    private function call(string $baseUrl, string $apiKey, string $modelId, array $inputs, ?int $dimensions): array
    {
        $body = ['model' => $modelId, 'input' => count($inputs) === 1 ? $inputs[0] : $inputs];
        if ($dimensions !== null && $dimensions > 0) {
            $body['dimensions'] = $dimensions;
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($apiKey !== '' && $apiKey !== 'no-key') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        $ch = curl_init($baseUrl . '/embeddings');
        curl_setopt_array($ch, Net::curlOptions() + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new \RuntimeException('upstream unreachable: ' . $error);
        }
        $decoded = json_decode((string) $raw, true);
        return [$status, is_array($decoded) ? $decoded : null];
    }

    /** @return list<list<float>> */
    private function extractVectors(array $payload): array
    {
        $rows = $payload['data'] ?? null;
        if (!is_array($rows)) {
            return [];
        }
        $vectors = [];
        foreach ($rows as $entry) {
            $vector = is_array($entry) ? ($entry['embedding'] ?? null) : null;
            if (!is_array($vector)) {
                continue;
            }
            $vectors[] = array_map(static fn ($v): float => (float) $v, array_values($vector));
        }
        return $vectors;
    }

    /** @param list<string> $inputs */
    private function estimateTokens(array $inputs): int
    {
        $chars = 0;
        foreach ($inputs as $input) {
            $chars += strlen($input);
        }
        return (int) ceil($chars / 4);
    }

    private function shortError(?array $payload, int $status): string
    {
        $message = null;
        if ($payload !== null) {
            $inner = $payload['error']['message'] ?? $payload['message'] ?? null;
            if (is_string($inner) && $inner !== '') {
                $message = $inner;
            }
        }
        $text = $message ?? 'HTTP ' . $status;
        return strlen($text) > 200 ? substr($text, 0, 200) . '…' : $text;
    }

    private function markKey(int $keyId, string $status, ?string $error): void
    {
        try {
            $this->db->prepare(
                'UPDATE api_keys SET status = ?, last_checked_at = ?, last_health_error = ? WHERE id = ?'
            )->run($status, gmdate('c'), $error === null ? null : substr($error, 0, 500), $keyId);
        } catch (\Throwable) {
        }
    }

    private function log(
        string $platform,
        string $modelId,
        int $keyId,
        string $status,
        int $inputTokens,
        int $outputTokens,
        int $latencyMs,
        ?string $error,
        string $requestType
    ): void {
        try {
            $this->db->prepare(
                'INSERT INTO requests (platform, model_id, key_id, status, input_tokens, output_tokens,
                                       latency_ms, request_type, error)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->run($platform, $modelId, $keyId, $status, $inputTokens, $outputTokens, $latencyMs, $requestType, $error);
        } catch (\Throwable) {
            // Logging never fails the request.
        }
    }
}
