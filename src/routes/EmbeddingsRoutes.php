<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Crypto;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;
use Freellmapi\Services\CustomEndpoint;

/**
 * Embedding model dashboard — the PHP port of
 * server/src/routes/bun/embeddings-dashboard.ts.
 *
 *   GET    /api/embeddings              families + their providers
 *   PUT    /api/embeddings              default family / priorities / enabled
 *   GET    /api/embeddings/usage        month-to-date usage per family
 *   POST   /api/embeddings/custom       register a custom embedding endpoint
 *   DELETE /api/embeddings/custom/:id   drop a custom embedding provider
 */
final class EmbeddingsRoutes
{
    private const PROBE_TIMEOUT_SECONDS = 20;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $path = $req->path;
        $method = $req->method;

        if ($path === '/api/embeddings' && $method === 'GET') {
            return Response::json($this->list());
        }
        if ($path === '/api/embeddings' && $method === 'PUT') {
            return $this->update($req);
        }
        if ($path === '/api/embeddings/usage' && $method === 'GET') {
            return Response::json($this->usage());
        }
        if ($path === '/api/embeddings/custom' && $method === 'POST') {
            return $this->createCustom($req);
        }
        if (preg_match('#^/api/embeddings/custom/(\d+)$#', $path, $m) === 1 && $method === 'DELETE') {
            return $this->deleteCustom((int) $m[1]);
        }

        return Response::error('Not found', 404, 'not_found');
    }

    private function familyOf(array $row): string
    {
        $family = trim((string) ($row['family'] ?? ''));
        if ($family !== '') {
            return $family;
        }
        $parts = explode('/', trim((string) $row['model_id']));
        return strtolower((string) end($parts));
    }

    /** @return array<string,mixed> */
    private function list(): array
    {
        $keyCounts = [];
        foreach ($this->db->prepare(
            "SELECT platform, COUNT(*) AS n FROM api_keys
              WHERE enabled = 1 AND status IN ('healthy', 'unknown') GROUP BY platform"
        )->all() as $row) {
            $keyCounts[(string) $row['platform']] = (int) $row['n'];
        }
        $customKeyIds = [];
        foreach ($this->db->prepare(
            "SELECT id FROM api_keys WHERE platform = 'custom' AND enabled = 1 AND status IN ('healthy', 'unknown')"
        )->all() as $row) {
            $customKeyIds[(int) $row['id']] = true;
        }

        $defaultRow = $this->db->prepare("SELECT value FROM settings WHERE key = 'embeddings_default_family'")->get();
        $defaultFamily = $defaultRow ? (string) $defaultRow['value'] : 'gemini-embedding-001';

        $rows = $this->db->prepare(
            'SELECT * FROM embedding_models ORDER BY family ASC, priority ASC, id ASC'
        )->all();

        $families = [];
        foreach ($rows as $row) {
            $family = $this->familyOf($row);
            $platform = (string) $row['platform'];
            $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
            if (!isset($families[$family])) {
                $families[$family] = [
                    'family' => $family,
                    'dimensions' => (int) $row['dimensions'],
                    'maxInputTokens' => $row['max_input_tokens'] === null ? null : (int) $row['max_input_tokens'],
                    'isDefault' => $family === $defaultFamily,
                    'providers' => [],
                ];
            }
            $families[$family]['providers'][] = [
                'id' => (int) $row['id'],
                'platform' => $platform,
                'modelId' => (string) $row['model_id'],
                'displayName' => (string) $row['display_name'],
                'priority' => (int) $row['priority'],
                'enabled' => (int) $row['enabled'] === 1,
                'quotaLabel' => $row['quota_label'] ?? null,
                'keyCount' => $platform === 'custom' && $keyId !== null
                    ? (isset($customKeyIds[$keyId]) ? 1 : 0)
                    : ($keyCounts[$platform] ?? 0),
                'isCustom' => $platform === 'custom',
            ];
        }

        return ['defaultFamily' => $defaultFamily, 'families' => array_values($families)];
    }

    private function update(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        try {
            $this->db->transaction(function () use ($body): void {
                if (array_key_exists('defaultFamily', $body)) {
                    if (!is_string($body['defaultFamily'])) {
                        throw new \RuntimeException('defaultFamily must be a string');
                    }
                    $this->db->prepare(
                        "INSERT INTO settings (key, value) VALUES ('embeddings_default_family', ?)
                         ON CONFLICT(key) DO UPDATE SET value = excluded.value"
                    )->run($body['defaultFamily']);
                }
                if (array_key_exists('providers', $body)) {
                    if (!is_array($body['providers'])) {
                        throw new \RuntimeException('providers must be an array');
                    }
                    $update = $this->db->prepare('UPDATE embedding_models SET priority = ?, enabled = ? WHERE id = ?');
                    foreach ($body['providers'] as $provider) {
                        if (!is_array($provider) || !is_numeric($provider['id'] ?? null)) {
                            throw new \RuntimeException('each provider needs an id');
                        }
                        $update->run(
                            (int) ($provider['priority'] ?? 0),
                            Support::bool($provider['enabled'] ?? false) ? 1 : 0,
                            (int) $provider['id']
                        );
                    }
                }
            });
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }

        return Response::json(['success' => true]);
    }

    /** @return array<string,mixed> */
    private function usage(): array
    {
        $rows = $this->db->prepare(
            "SELECT em.family, em.platform, em.model_id, em.quota_label, em.enabled, em.priority,
                    COALESCE(SUM(CASE WHEN r.created_at >= datetime('now', 'start of day') THEN 1 ELSE 0 END), 0) AS requests_today,
                    COALESCE(SUM(CASE WHEN r.created_at >= datetime('now', 'start of month') THEN r.input_tokens ELSE 0 END), 0) AS tokens_month
               FROM embedding_models em
               LEFT JOIN requests r
                      ON r.request_type = 'embedding' AND r.status = 'success'
                     AND r.platform = em.platform AND r.model_id = em.model_id
                     AND r.created_at >= datetime('now', 'start of month')
              GROUP BY em.id"
        )->all();

        $order = [];
        $byFamily = [];
        foreach ($rows as $row) {
            $family = $this->familyOf($row);
            if (!isset($byFamily[$family])) {
                $byFamily[$family] = [
                    'family' => $family,
                    'requestsToday' => 0,
                    'tokensMonth' => 0,
                    'platform' => null,
                    'quotaLabel' => null,
                    'legendPriority' => null,
                ];
                $order[$family] = count($order);
            }
            $byFamily[$family]['requestsToday'] += (int) $row['requests_today'];
            $byFamily[$family]['tokensMonth'] += (int) $row['tokens_month'];
            if ((int) $row['enabled'] === 1
                && ($byFamily[$family]['legendPriority'] === null || (int) $row['priority'] < $byFamily[$family]['legendPriority'])
            ) {
                $byFamily[$family]['platform'] = (string) $row['platform'];
                $byFamily[$family]['quotaLabel'] = $row['quota_label'] ?? null;
                $byFamily[$family]['legendPriority'] = (int) $row['priority'];
            }
        }

        uasort($byFamily, static fn (array $a, array $b): int => $order[$a['family']] <=> $order[$b['family']]);

        $families = [];
        $totalTokens = 0;
        $totalToday = 0;
        foreach ($byFamily as $family) {
            $totalTokens += $family['tokensMonth'];
            $totalToday += $family['requestsToday'];
            $families[] = [
                'family' => $family['family'],
                'requestsToday' => $family['requestsToday'],
                'tokensMonth' => $family['tokensMonth'],
                'platform' => $family['platform'],
                'quotaLabel' => $family['quotaLabel'],
            ];
        }

        return [
            'families' => $families,
            'totalTokensMonth' => $totalTokens,
            'totalRequestsToday' => $totalToday,
        ];
    }

    private function createCustom(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        $baseUrl = is_string($body['baseUrl'] ?? null) ? trim((string) $body['baseUrl']) : '';
        if (preg_match('#^https?://#i', $baseUrl) !== 1) {
            return Response::error('baseUrl must be a valid URL', 400);
        }
        $baseUrl = rtrim($baseUrl, '/');
        $modelId = is_string($body['model'] ?? null) ? trim((string) $body['model']) : '';
        $family = is_string($body['family'] ?? null) ? trim((string) $body['family']) : '';
        if ($modelId === '') {
            return Response::error('model is required', 400);
        }
        if ($family === '') {
            return Response::error('family is required', 400);
        }
        $displayName = is_string($body['displayName'] ?? null) && trim((string) $body['displayName']) !== ''
            ? trim((string) $body['displayName'])
            : $modelId;
        $label = is_string($body['label'] ?? null) ? trim((string) $body['label']) : null;
        $apiKey = is_string($body['apiKey'] ?? null) ? trim((string) $body['apiKey']) : null;
        $quotaLabel = is_string($body['quotaLabel'] ?? null) && trim((string) $body['quotaLabel']) !== ''
            ? trim((string) $body['quotaLabel'])
            : 'custom endpoint';

        $resolved = CustomEndpoint::resolveKey($this->db, $baseUrl, $apiKey, $label);
        $keyId = $resolved['keyId'];
        $storedKey = $resolved['storedKey'];

        // The family's dimensionality is fixed: a provider reporting different
        // dimensions would silently mix incompatible vectors.
        try {
            $dimensions = $this->probeDimensions($baseUrl, $storedKey, $modelId);
        } catch (\Throwable $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? (int) $e->getCode() : 502;
            return Response::error(substr($e->getMessage(), 0, 300), $status, 'upstream_error');
        }

        $existing = $this->db->prepare(
            'SELECT DISTINCT dimensions FROM embedding_models WHERE family = ?'
        )->all($family);
        foreach ($existing as $row) {
            if ((int) $row['dimensions'] !== $dimensions) {
                return Response::error(
                    "Use a new family name — family '" . $family . "' is pinned to " . (int) $existing[0]['dimensions']
                    . ' dimensions, this provider reports ' . $dimensions . '.',
                    400
                );
            }
        }

        $modelDbId = 0;
        $this->db->transaction(function () use ($family, $modelId, $displayName, $dimensions, $quotaLabel, $keyId, $baseUrl, &$modelDbId): void {
            $poolIds = CustomEndpoint::poolKeyIds($this->db, $keyId);
            $existingModel = $this->db->prepare(
                "SELECT id, key_id FROM embedding_models WHERE platform = 'custom' AND model_id = ? LIMIT 1"
            )->get($modelId);

            $bindKeyId = $keyId;
            if ($existingModel && $existingModel['key_id'] !== null && in_array((int) $existingModel['key_id'], $poolIds, true)) {
                $bindKeyId = (int) $existingModel['key_id'];
            }

            if ($existingModel) {
                $this->db->prepare(
                    'UPDATE embedding_models SET family = ?, display_name = ?, dimensions = ?, enabled = 1,
                                                 quota_label = ?, key_id = ? WHERE id = ?'
                )->run($family, $displayName, $dimensions, $quotaLabel, $bindKeyId, (int) $existingModel['id']);
                $modelDbId = (int) $existingModel['id'];
                return;
            }

            $priority = (int) ($this->db->prepare(
                'SELECT COALESCE(MAX(priority), 0) AS maxp FROM embedding_models WHERE family = ?'
            )->get($family)['maxp'] ?? 0) + 1;

            $result = $this->db->prepare(
                "INSERT INTO embedding_models (family, platform, model_id, display_name, dimensions, max_input_tokens,
                                               priority, enabled, quota_label, key_id)
                 VALUES (?, 'custom', ?, ?, ?, NULL, ?, 1, ?, ?)"
            )->run($family, $modelId, $displayName, $dimensions, $priority, $quotaLabel, $bindKeyId);
            $modelDbId = (int) ($result['lastInsertRowid'] ?? 0);
        });

        return Response::json([
            'success' => true,
            'keyId' => $keyId,
            'modelDbId' => $modelDbId,
            'platform' => 'custom',
            'baseUrl' => $baseUrl,
            'model' => $modelId,
            'family' => $family,
            'displayName' => $displayName,
            'dimensions' => $dimensions,
            'maskedKey' => Crypto::maskKey($storedKey),
        ], 201);
    }

    /** Ask the endpoint for one embedding and count the vector. */
    private function probeDimensions(string $baseUrl, string $apiKey, string $modelId): int
    {
        $ch = curl_init($baseUrl . '/embeddings');
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($apiKey !== '' && $apiKey !== 'no-key') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        curl_setopt_array($ch, \Freellmapi\Lib\Net::curlOptions() + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['model' => $modelId, 'input' => 'dimension probe'], JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::PROBE_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new \RuntimeException('Embedding probe failed: ' . $error, 502);
        }
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('Embedding probe failed with HTTP ' . $status, $status >= 400 && $status < 600 ? $status : 502);
        }
        $decoded = json_decode((string) $raw, true);
        $vector = $decoded['data'][0]['embedding'] ?? null;
        if (!is_array($vector) || count($vector) === 0) {
            throw new \RuntimeException('Endpoint returned no embedding vector', 502);
        }
        return count($vector);
    }

    private function deleteCustom(int $id): Response
    {
        $row = $this->db->prepare("SELECT key_id FROM embedding_models WHERE id = ? AND platform = 'custom'")->get($id);
        if (!$row) {
            return Response::error('Unknown custom embedding provider ' . $id, 404);
        }
        $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
        $this->db->transaction(function () use ($id, $keyId): void {
            $this->db->prepare("DELETE FROM embedding_models WHERE id = ? AND platform = 'custom'")->run($id);
            CustomEndpoint::deleteIfUnused($this->db, $keyId);
        });
        return Response::json(['success' => true]);
    }
}
