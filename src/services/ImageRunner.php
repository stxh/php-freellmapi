<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Net;

/**
 * Image generation — the PHP port of the image half of services/media.ts.
 *
 * The media catalog is its own table: an image request never falls back to a
 * chat model, and gateway providers gain nothing by answering one. Failover
 * walks the enabled `marketing` rows in priority order; a model pinned by the
 * caller that is missing or disabled is a 400, never a silent substitution.
 */
final class ImageRunner
{
    private const TIMEOUT_SECONDS = 120;

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @return array{images:list<array<string,mixed>>,modelId:string,platform:string}
     */
    public function run(?string $model, string $prompt, int $n = 1, ?string $size = null): array
    {
        $requested = $model === null ? '' : trim($model);
        if ($requested !== '' && strtolower($requested) !== 'auto') {
            $rows = $this->db->prepare(
                "SELECT * FROM media_models
                  WHERE modality = 'image' AND model_id = ? AND enabled = 1
                  ORDER BY priority ASC, id ASC"
            )->all($requested);
            if (count($rows) === 0) {
                throw new \RuntimeException("Unknown image model '" . $requested . "'. Use 'auto' or a model id from /api/media.", 400);
            }
        } else {
            $rows = $this->db->prepare(
                "SELECT * FROM media_models WHERE modality = 'image' AND enabled = 1 ORDER BY priority ASC, id ASC"
            )->all();
        }

        if (count($rows) === 0) {
            throw new \RuntimeException('No image model is enabled. Add one on the Media page (or as a custom endpoint).', 503);
        }

        $lastError = null;
        foreach ($rows as $row) {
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
                    [$status, $payload] = $this->call($key['baseUrl'], $key['apiKey'], $modelId, $prompt, $n, $size);
                } catch (\Throwable $e) {
                    $lastError = $e->getMessage();
                    $this->log($row, $key['keyId'], 'error',
                        (int) round(microtime(true) * 1000) - $startedAt, $lastError);
                    continue;
                }
                $latency = (int) round(microtime(true) * 1000) - $startedAt;

                if ($status < 200 || $status >= 300 || !is_array($payload)) {
                    $lastError = $this->shortError($payload, $status);
                    $this->log($row, $key['keyId'], 'error', $latency, $lastError);
                    if ($status === 401 || $status === 403) {
                        $this->markKey($key['keyId'], 'invalid', $lastError);
                    }
                    if ($status === 429 || $status >= 500) {
                        (new RateLimit($this->db))->setCooldown($platform, $modelId, $key['keyId'], 120_000);
                    }
                    continue;
                }

                $images = $this->extractImages($payload);
                if ($images === []) {
                    $lastError = 'provider returned no images';
                    $this->log($row, $key['keyId'], 'error', $latency, $lastError);
                    continue;
                }

                $this->log($row, $key['keyId'], 'success', $latency, null);
                (new RateLimit($this->db))->recordRequest($platform, $modelId, $key['keyId']);

                return ['images' => $images, 'modelId' => $modelId, 'platform' => $platform];
            }
        }

        throw new \RuntimeException(
            'every image model failed' . ($lastError !== null ? ' (last: ' . $lastError . ')' : ''),
            502
        );
    }

    /** @return array{0:int,1:?array} */
    private function call(string $baseUrl, string $apiKey, string $modelId, string $prompt, int $n, ?string $size): array
    {
        $body = ['model' => $modelId, 'prompt' => $prompt, 'n' => max(1, min($n, 4))];
        if ($size !== null && trim($size) !== '') {
            $body['size'] = trim($size);
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($apiKey !== '' && $apiKey !== 'no-key') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        $ch = curl_init($baseUrl . '/images/generations');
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

    /** @return list<array<string,mixed>> */
    private function extractImages(array $payload): array
    {
        $rows = $payload['data'] ?? null;
        if (!is_array($rows)) {
            return [];
        }
        $images = [];
        foreach ($rows as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (isset($entry['url']) && is_string($entry['url']) && $entry['url'] !== '') {
                $images[] = ['url' => $entry['url']];
                continue;
            }
            if (isset($entry['b64_json']) && is_string($entry['b64_json']) && $entry['b64_json'] !== '') {
                $images[] = ['b64_json' => $entry['b64_json']];
            }
        }
        return $images;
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

    private function log(array $row, int $keyId, string $status, int $latencyMs, ?string $error): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO requests (platform, model_id, key_id, status, input_tokens, output_tokens,
                                       latency_ms, request_type, media_model_db_id, error)
                 VALUES (?, ?, ?, ?, 0, 0, ?, \'image\', ?, ?)'
            )->run(
                (string) $row['platform'],
                (string) $row['model_id'],
                $keyId,
                $status,
                $latencyMs,
                isset($row['id']) ? (int) $row['id'] : null,
                $error
            );
        } catch (\Throwable) {
            try {
                $this->db->prepare(
                    'INSERT INTO requests (platform, model_id, key_id, status, input_tokens, output_tokens,
                                           latency_ms, request_type, error)
                     VALUES (?, ?, ?, ?, 0, 0, ?, \'image\', ?)'
                )->run((string) $row['platform'], (string) $row['model_id'], $keyId, $status, $latencyMs, $error);
            } catch (\Throwable) {
            }
        }
    }
}
