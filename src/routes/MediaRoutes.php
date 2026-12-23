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
 * Media model dashboard — the PHP port of
 * server/src/routes/bun/media-dashboard.ts.
 *
 *   GET    /api/media                    every media model
 *   GET    /api/media/usage?modality=…   per-model usage for one modality
 *   POST   /api/media/custom             register a custom media endpoint
 *   PUT    /api/media/:id                enable/disable one model
 *   DELETE /api/media/custom/:id         drop a custom media model
 */
final class MediaRoutes
{
    private const MODALITIES = ['image', 'video', 'audio', 'transcription', 'search', 'decision', 'moderation'];

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $path = $req->path;
        $method = $req->method;

        if ($path === '/api/media' && $method === 'GET') {
            return Response::json(['models' => $this->list()]);
        }

        if ($path === '/api/media/usage' && $method === 'GET') {
            return $this->usage((string) ($req->query('modality') ?? ''));
        }

        if ($path === '/api/media/custom' && $method === 'POST') {
            return $this->createCustom($req);
        }

        if (preg_match('#^/api/media/custom/(\d+)$#', $path, $m) === 1 && $method === 'DELETE') {
            return $this->deleteCustom((int) $m[1]);
        }

        if (preg_match('#^/api/media/(\d+)$#', $path, $m) === 1 && $method === 'PUT') {
            return $this->update($req, (int) $m[1]);
        }

        return Response::error('Not found', 404, 'not_found');
    }

    /** @return list<array<string,mixed>> */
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

        $rows = $this->db->prepare('SELECT * FROM media_models ORDER BY priority ASC, id ASC')->all();

        $out = [];
        foreach ($rows as $row) {
            $platform = (string) $row['platform'];
            $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
            $out[] = [
                'id' => (int) $row['id'],
                'platform' => $platform,
                'modelId' => (string) $row['model_id'],
                'displayName' => (string) $row['display_name'],
                'modality' => (string) $row['modality'],
                'enabled' => (int) $row['enabled'] === 1,
                'quotaLabel' => $row['quota_label'] ?? null,
                'keyCount' => $platform === 'custom' && $keyId !== null
                    ? (isset($customKeyIds[$keyId]) ? 1 : 0)
                    : ($keyCounts[$platform] ?? 0),
                'isCustom' => $platform === 'custom',
            ];
        }
        return $out;
    }

    private function usage(string $modality): Response
    {
        if (!in_array($modality, self::MODALITIES, true)) {
            return Response::error('modality must be image, video, audio or transcription', 400);
        }

        $rows = $this->db->prepare(
            "SELECT mm.id, mm.platform, mm.model_id, mm.display_name, mm.quota_label,
                    COALESCE(SUM(CASE WHEN r.created_at >= datetime('now', 'start of day') THEN 1 ELSE 0 END), 0) AS requests_today,
                    COALESCE(SUM(CASE WHEN r.created_at >= datetime('now', 'start of month') THEN 1 ELSE 0 END), 0) AS requests_month
               FROM media_models mm
               LEFT JOIN requests r
                      ON r.request_type = ? AND r.status = 'success'
                     AND r.platform = mm.platform AND r.model_id = mm.model_id
                     AND r.created_at >= datetime('now', 'start of month')
              WHERE mm.modality = ? AND mm.enabled = 1
              GROUP BY mm.id
              ORDER BY mm.priority ASC"
        )->all($modality, $modality);

        $models = [];
        $today = 0;
        $month = 0;
        foreach ($rows as $row) {
            $today += (int) $row['requests_today'];
            $month += (int) $row['requests_month'];
            $models[] = [
                'id' => (int) $row['id'],
                'platform' => (string) $row['platform'],
                'modelId' => (string) $row['model_id'],
                'displayName' => (string) $row['display_name'],
                'quotaLabel' => $row['quota_label'] ?? null,
                'requestsToday' => (int) $row['requests_today'],
                'requestsMonth' => (int) $row['requests_month'],
            ];
        }

        return Response::json([
            'modality' => $modality,
            'models' => $models,
            'totalRequestsToday' => $today,
            'totalRequestsMonth' => $month,
        ]);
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
        if ($modelId === '') {
            return Response::error('model is required', 400);
        }
        $modality = is_string($body['modality'] ?? null) ? trim((string) $body['modality']) : '';
        if (!in_array($modality, ['image', 'audio', 'transcription', 'search', 'decision', 'moderation'], true)) {
            return Response::error('modality must be image, audio, transcription, search, decision or moderation', 400);
        }

        $displayName = is_string($body['displayName'] ?? null) && trim((string) $body['displayName']) !== ''
            ? trim((string) $body['displayName'])
            : null;
        $label = is_string($body['label'] ?? null) ? trim((string) $body['label']) : null;
        $apiKey = is_string($body['apiKey'] ?? null) ? trim((string) $body['apiKey']) : null;
        $quotaLabel = is_string($body['quotaLabel'] ?? null) && trim((string) $body['quotaLabel']) !== ''
            ? trim((string) $body['quotaLabel'])
            : 'custom endpoint';

        $result = null;
        $storedKey = '';
        $this->db->transaction(function () use ($baseUrl, $apiKey, $label, $modelId, $modality, $displayName, $quotaLabel, &$result, &$storedKey): void {
            $resolved = CustomEndpoint::resolveKey($this->db, $baseUrl, $apiKey, $label);
            $storedKey = $resolved['storedKey'];
            $result = $this->registerModel($resolved['keyId'], $baseUrl, $modelId, $displayName, $modality, $quotaLabel);
        });

        $stored = $this->db->prepare('SELECT display_name FROM media_models WHERE id = ?')->get($result);

        return Response::json([
            'success' => true,
            'keyId' => null,
            'modelDbId' => $result,
            'platform' => 'custom',
            'baseUrl' => $baseUrl,
            'model' => $modelId,
            'displayName' => $stored['display_name'] ?? $displayName ?? $modelId,
            'modality' => $modality,
            'maskedKey' => Crypto::maskKey($storedKey),
        ], 201);
    }

    private function registerModel(int $keyId, string $baseUrl, string $modelId, ?string $displayName, string $modality, string $quotaLabel): int
    {
        $existing = $this->db->prepare(
            "SELECT id FROM media_models WHERE platform = 'custom' AND model_id = ? AND modality = ? LIMIT 1"
        )->get($modelId, $modality);

        if ($existing) {
            $this->db->prepare(
                'UPDATE media_models SET display_name = COALESCE(?, display_name), quota_label = ?, enabled = 1,
                                         key_id = ?, endpoint_scope = ? WHERE id = ?'
            )->run($displayName, $quotaLabel, $keyId, $baseUrl, (int) $existing['id']);
            return (int) $existing['id'];
        }

        $priority = (int) ($this->db->prepare(
            "SELECT COALESCE(MAX(priority), 0) AS maxp FROM media_models WHERE platform = 'custom'"
        )->get()['maxp'] ?? 0) + 1;

        $result = $this->db->prepare(
            "INSERT INTO media_models (platform, model_id, display_name, modality, priority, enabled, quota_label, key_id, endpoint_scope)
             VALUES ('custom', ?, ?, ?, ?, 1, ?, ?, ?)"
        )->run($modelId, $displayName ?? $modelId, $modality, $priority, $quotaLabel, $keyId, $baseUrl);

        return (int) ($result['lastInsertRowid'] ?? 0);
    }

    private function update(Request $req, int $id): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        if (!array_key_exists('enabled', $body)) {
            return Response::error('Invalid request body', 400);
        }
        $changes = $this->db->prepare('UPDATE media_models SET enabled = ? WHERE id = ?')
            ->run(Support::bool($body['enabled']) ? 1 : 0, $id);
        if (($changes['changes'] ?? 0) === 0) {
            return Response::error('Unknown media model ' . $id, 404);
        }
        return Response::json(['success' => true]);
    }

    private function deleteCustom(int $id): Response
    {
        $row = $this->db->prepare("SELECT key_id FROM media_models WHERE id = ? AND platform = 'custom'")->get($id);
        if (!$row) {
            return Response::error('Unknown custom media model ' . $id, 404);
        }
        $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
        $this->db->transaction(function () use ($id, $keyId): void {
            $this->db->prepare("DELETE FROM media_models WHERE id = ? AND platform = 'custom'")->run($id);
            CustomEndpoint::deleteIfUnused($this->db, $keyId);
        });
        return Response::json(['success' => true]);
    }
}
