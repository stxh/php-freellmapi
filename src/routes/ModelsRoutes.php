<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Crypto;
use Freellmapi\Lib\HttpError;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;
use Freellmapi\Providers\ProviderError;
use Freellmapi\Providers\Registry;

/**
 * Catalog model surface for the dashboard — the PHP port of
 * server/src/routes/bun/models.ts plus the model-detail handlers the SPA
 * expects (PATCH/DELETE /api/models/:id, POST /api/models/:id/test).
 *
 *   GET    /api/models                list the catalog with fallback state
 *   POST   /api/models/:id/toggle     enable/disable one model
 *   POST   /api/models/:id/test       fire one minimal real completion
 *   PATCH  /api/models/:id            per-model settings (recorded as overrides)
 *   DELETE /api/models/:id            drop a custom-endpoint model row
 */
final class ModelsRoutes
{
    private const TEST_PROMPT = 'Reply with the single word: ok';
    private const TEST_TIMEOUT_MS = 30_000;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $method = $req->method;
        $path = $req->path;

        if ($path === '/api/models' && $method === 'GET') {
            return Response::json($this->list());
        }

        if ($path === '/api/models' && $method === 'POST') {
            return $this->create($req);
        }

        if (preg_match('#^/api/models/custom/(\d+)$#', $path, $m) === 1 && $method === 'DELETE') {
            return $this->delete((int) $m[1]);
        }

        if (preg_match('#^/api/models/(\d+)/toggle$#', $path, $m) === 1 && $method === 'POST') {
            return $this->toggle((int) $m[1]);
        }

        if (preg_match('#^/api/models/(\d+)/test$#', $path, $m) === 1 && $method === 'POST') {
            return $this->test($req, (int) $m[1]);
        }

        if (preg_match('#^/api/models/(\d+)$#', $path, $m) === 1) {
            $id = (int) $m[1];
            if ($method === 'PATCH') {
                return $this->patch($req, $id);
            }
            if ($method === 'DELETE') {
                return $this->delete($id);
            }
        }

        if ($path === '/api/models/sync/models-dev' && $method === 'POST') {
            return Response::error(
                'models.dev catalog sync needs outbound network access and is not implemented in the PHP build',
                501,
                'not_implemented'
            );
        }

        return Response::error('Not found', 404, 'not_found');
    }

    // ── GET /api/models ───────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    private function list(): array
    {
        $rows = $this->db->prepare(
            'SELECT m.*, fc.priority, fc.enabled AS fallback_enabled
               FROM models m
               LEFT JOIN fallback_config fc ON fc.model_db_id = m.id
              ORDER BY COALESCE(fc.priority, m.intelligence_rank) ASC'
        )->all();

        $keyCounts = [];
        foreach ($this->db->prepare(
            'SELECT platform, COUNT(*) AS count FROM api_keys WHERE enabled = 1 GROUP BY platform'
        )->all() as $k) {
            $keyCounts[(string) $k['platform']] = (int) $k['count'];
        }

        $overrides = $this->overrideBlobs();

        $out = [];
        foreach ($rows as $m) {
            $platform = (string) $m['platform'];
            $overrideKey = $platform . "\0" . (string) $m['model_id'];
            $hasOverrides = isset($overrides[$overrideKey]);
            $out[] = [
                'id' => (int) $m['id'],
                'platform' => $platform,
                'modelId' => (string) $m['model_id'],
                'displayName' => (string) $m['display_name'],
                'intelligenceRank' => (int) $m['intelligence_rank'],
                'speedRank' => (int) $m['speed_rank'],
                'sizeLabel' => (string) $m['size_label'],
                'rpmLimit' => $m['rpm_limit'] === null ? null : (int) $m['rpm_limit'],
                'rpdLimit' => $m['rpd_limit'] === null ? null : (int) $m['rpd_limit'],
                'tpmLimit' => $m['tpm_limit'] === null ? null : (int) $m['tpm_limit'],
                'tpdLimit' => $m['tpd_limit'] === null ? null : (int) $m['tpd_limit'],
                'monthlyTokenBudget' => (string) $m['monthly_token_budget'],
                'monthlyTokenBudgetTokens' => Support::parseBudget((string) $m['monthly_token_budget']),
                'contextWindow' => $m['context_window'] === null ? null : (int) $m['context_window'],
                'enabled' => (int) $m['enabled'] === 1,
                'fallbackEnabled' => (int) ($m['fallback_enabled'] ?? 0) === 1,
                'supportsVision' => (int) ($m['supports_vision'] ?? 0) === 1,
                'supportsTools' => (int) ($m['supports_tools'] ?? 0) === 1,
                'hasProvider' => Registry::isSupported($platform) || $platform === 'custom',
                'keyCount' => $keyCounts[$platform] ?? 0,
                'overridden' => $hasOverrides,
            ];
        }
        return $out;
    }

    /** @return array<string,true> platform\0model_id keys that carry overrides */
    private function overrideBlobs(): array
    {
        $out = [];
        try {
            foreach ($this->db->prepare('SELECT platform, model_id FROM model_overrides')->all() as $r) {
                $out[(string) $r['platform'] . "\0" . (string) $r['model_id']] = true;
            }
        } catch (\Throwable) {
            // Trimmed schemas without the override table simply report nothing.
        }
        return $out;
    }

    // ── POST /api/models ──────────────────────────────────────────────────

    /**
     * Add a model to the catalog by hand — either a custom-endpoint model
     * (needs the endpoint's keyId) or an extra model id on a platform that is
     * already configured.
     */
    private function create(Request $req): Response
    {
        $body = $req->json();
        $platform = is_string($body['platform'] ?? null) ? trim((string) $body['platform']) : '';
        $modelId = is_string($body['modelId'] ?? null) ? trim((string) $body['modelId']) : '';
        if ($platform === '' || $modelId === '') {
            return Response::error('platform and modelId are required', 400);
        }

        $keyId = is_numeric($body['keyId'] ?? null) ? (int) $body['keyId'] : null;
        $baseUrl = null;
        if ($platform === 'custom') {
            if ($keyId === null) {
                return Response::error('keyId is required for a custom model', 400);
            }
            $key = $this->db->prepare('SELECT id, base_url FROM api_keys WHERE id = ?')->get($keyId);
            if (!$key || (string) ($key['base_url'] ?? '') === '') {
                return Response::error('keyId does not name a custom endpoint', 400);
            }
            $baseUrl = (string) $key['base_url'];
        } elseif (!Registry::isSupported($platform)) {
            return Response::error('Unsupported platform: ' . $platform, 400);
        }

        $existing = $this->db->prepare(
            'SELECT id FROM models WHERE platform = ? AND model_id = ? AND (key_id IS ? OR key_id = ?)'
        )->get($platform, $modelId, $keyId, $keyId);
        if ($existing) {
            return Response::error('This model already exists on that platform', 409);
        }

        $displayName = is_string($body['displayName'] ?? null) && trim((string) $body['displayName']) !== ''
            ? trim((string) $body['displayName'])
            : $modelId;
        $nullableInt = static fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;

        $this->db->prepare(
            'INSERT INTO models (platform, model_id, display_name, intelligence_rank, speed_rank, size_label,
                                 rpm_limit, rpd_limit, tpm_limit, tpd_limit, monthly_token_budget,
                                 context_window, enabled, supports_vision, supports_tools, key_id, source, endpoint_scope)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)'
        )->run(
            $platform,
            $modelId,
            $displayName,
            is_numeric($body['intelligenceRank'] ?? null) ? (int) $body['intelligenceRank'] : 500,
            is_numeric($body['speedRank'] ?? null) ? (int) $body['speedRank'] : 500,
            is_string($body['sizeLabel'] ?? null) ? (string) $body['sizeLabel'] : '',
            $nullableInt($body['rpmLimit'] ?? null),
            $nullableInt($body['rpdLimit'] ?? null),
            $nullableInt($body['tpmLimit'] ?? null),
            $nullableInt($body['tpdLimit'] ?? null),
            is_string($body['monthlyTokenBudget'] ?? null) ? (string) $body['monthlyTokenBudget'] : '',
            $nullableInt($body['contextWindow'] ?? null),
            Support::bool($body['supportsVision'] ?? false) ? 1 : 0,
            Support::bool($body['supportsTools'] ?? true) ? 1 : 0,
            $keyId,
            $platform === 'custom' ? 'custom' : 'manual',
            $baseUrl
        );

        $id = $this->db->lastInsertRowid();
        return Response::json(['success' => true, 'id' => $id, 'platform' => $platform, 'modelId' => $modelId], 201);
    }

    // ── POST /api/models/:id/toggle ───────────────────────────────────────

    private function toggle(int $id): Response
    {
        $row = $this->db->prepare('SELECT enabled FROM models WHERE id = ?')->get($id);
        if (!$row) {
            return Response::text('Not Found', 404);
        }
        $newEnabled = (int) $row['enabled'] === 1 ? 0 : 1;
        $this->db->prepare('UPDATE models SET enabled = ? WHERE id = ?')->run($newEnabled, $id);
        return Response::json(['success' => true, 'enabled' => $newEnabled === 1]);
    }

    // ── PATCH /api/models/:id ─────────────────────────────────────────────

    private function patch(Request $req, int $id): Response
    {
        $row = $this->db->prepare('SELECT * FROM models WHERE id = ?')->get($id);
        if (!$row) {
            return Response::error('Model not found', 404, 'not_found');
        }

        $body = $req->json();

        // field => [column, kind] where kind is 'string' | 'int' | 'nullableInt' | 'bool'
        $fields = [
            'displayName' => ['display_name', 'string'],
            'contextWindow' => ['context_window', 'nullableInt'],
            'intelligenceRank' => ['intelligence_rank', 'rank'],
            'speedRank' => ['speed_rank', 'rank'],
            'sizeLabel' => ['size_label', 'sizeLabel'],
            'rpmLimit' => ['rpm_limit', 'nullableInt'],
            'rpdLimit' => ['rpd_limit', 'nullableInt'],
            'tpmLimit' => ['tpm_limit', 'nullableInt'],
            'tpdLimit' => ['tpd_limit', 'nullableInt'],
            'supportsVision' => ['supports_vision', 'bool'],
            'supportsTools' => ['supports_tools', 'bool'],
        ];

        $sets = [];
        $values = [];
        $overrides = [];
        $fallbackEnabled = null;

        foreach ($fields as $name => [$column, $kind]) {
            if (!array_key_exists($name, $body)) {
                continue;
            }
            $value = $body[$name];
            switch ($kind) {
                case 'string':
                    $value = trim((string) $value);
                    if ($value === '') {
                        return Response::error('displayName must not be empty', 400);
                    }
                    break;
                case 'int':
                    if (!is_numeric($value)) {
                        return Response::error($name . ' must be a number', 400);
                    }
                    $value = (int) $value;
                    break;
                case 'rank':
                    if (!is_numeric($value) || (int) $value < 1 || (int) $value > 1000) {
                        return Response::error($name . ' must be an integer between 1 and 1000', 400);
                    }
                    $value = (int) $value;
                    break;
                case 'nullableInt':
                    if ($value === null) {
                        break;
                    }
                    if (!is_numeric($value) || (int) $value <= 0) {
                        return Response::error($name . ' must be a positive integer or null', 400);
                    }
                    $value = (int) $value;
                    break;
                case 'sizeLabel':
                    $value = trim((string) $value);
                    break;
                case 'bool':
                    $value = Support::bool($value) ? 1 : 0;
                    break;
            }
            $sets[] = $column . ' = ?';
            $values[] = $value;
            $overrides[$name] = $value;
        }

        if (array_key_exists('fallbackEnabled', $body)) {
            $fallbackEnabled = Support::bool($body['fallbackEnabled']);
        }

        if (count($sets) === 0 && $fallbackEnabled === null) {
            return Response::error('No valid fields to update', 400);
        }

        $this->db->transaction(function () use ($row, $id, $sets, $values, $overrides, $fallbackEnabled): void {
            if (count($sets) > 0) {
                $this->recordOverrides((string) $row['platform'], (string) $row['model_id'], $overrides, $row);
                $params = $values;
                $params[] = $id;
                $this->db->prepare('UPDATE models SET ' . implode(', ', $sets) . ' WHERE id = ?')->run(...$params);
            }
            if ($fallbackEnabled !== null) {
                $this->db->prepare(
                    'INSERT INTO fallback_config (model_db_id, priority, enabled) VALUES (?, 0, ?)
                     ON CONFLICT(model_db_id) DO UPDATE SET enabled = excluded.enabled'
                )->run($id, $fallbackEnabled ? 1 : 0);
            }
        });

        $fresh = $this->db->prepare('SELECT m.*, fc.enabled AS fallback_enabled FROM models m LEFT JOIN fallback_config fc ON fc.model_db_id = m.id WHERE m.id = ?')->get($id);
        if (!$fresh) {
            return Response::error('Model not found', 404, 'not_found');
        }
        return Response::json([
            'id' => (int) $fresh['id'],
            'platform' => (string) $fresh['platform'],
            'modelId' => (string) $fresh['model_id'],
            'displayName' => (string) $fresh['display_name'],
            'intelligenceRank' => (int) $fresh['intelligence_rank'],
            'speedRank' => (int) $fresh['speed_rank'],
            'sizeLabel' => (string) $fresh['size_label'],
            'rpmLimit' => $fresh['rpm_limit'] === null ? null : (int) $fresh['rpm_limit'],
            'rpdLimit' => $fresh['rpd_limit'] === null ? null : (int) $fresh['rpd_limit'],
            'tpmLimit' => $fresh['tpm_limit'] === null ? null : (int) $fresh['tpm_limit'],
            'tpdLimit' => $fresh['tpd_limit'] === null ? null : (int) $fresh['tpd_limit'],
            'contextWindow' => $fresh['context_window'] === null ? null : (int) $fresh['context_window'],
            'supportsVision' => (int) ($fresh['supports_vision'] ?? 0) === 1,
            'supportsTools' => (int) ($fresh['supports_tools'] ?? 0) === 1,
            'enabled' => (int) $fresh['enabled'] === 1,
            'fallbackEnabled' => (int) ($fresh['fallback_enabled'] ?? 0) === 1,
        ]);
    }

    /**
     * Record the edited fields as durable overrides. The pre-edit catalog value
     * is captured once under `catalogDefaults` so a later catalog sync can tell
     * an operator edit from the catalog's own value (services/model-state.ts).
     */
    private function recordOverrides(string $platform, string $modelId, array $overrides, array $row): void
    {
        $columns = [
            'displayName' => 'display_name',
            'intelligenceRank' => 'intelligence_rank',
            'speedRank' => 'speed_rank',
            'sizeLabel' => 'size_label',
            'rpmLimit' => 'rpm_limit',
            'rpdLimit' => 'rpd_limit',
            'tpmLimit' => 'tpm_limit',
            'tpdLimit' => 'tpd_limit',
            'contextWindow' => 'context_window',
            'supportsVision' => 'supports_vision',
            'supportsTools' => 'supports_tools',
        ];

        try {
            $existing = $this->db->prepare(
                'SELECT overrides_json FROM model_overrides WHERE platform = ? AND model_id = ?'
            )->get($platform, $modelId);
            $blob = $existing ? json_decode((string) $existing['overrides_json'], true) : null;
            if (!is_array($blob)) {
                $blob = [];
            }
            $baselines = [];
            if (isset($blob['catalogDefaults']) && is_array($blob['catalogDefaults'])) {
                $baselines = $blob['catalogDefaults'];
                unset($blob['catalogDefaults']);
            }
            foreach ($overrides as $name => $value) {
                $column = $columns[$name] ?? null;
                if ($column === null) {
                    continue;
                }
                if (!array_key_exists($name, $baselines)) {
                    $baselines[$name] = $row[$column] === null ? null : (
                        in_array($name, ['supportsVision', 'supportsTools'], true)
                            ? ((int) $row[$column] === 1)
                            : $row[$column]
                    );
                }
                $blob[$name] = $value;
            }
            $blob['catalogDefaults'] = $baselines;
            $json = json_encode($blob, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $this->db->prepare(
                'INSERT INTO model_overrides (platform, model_id, overrides_json, updated_at)
                 VALUES (?, ?, ?, datetime(\'now\'))
                 ON CONFLICT(platform, model_id) DO UPDATE SET overrides_json = excluded.overrides_json,
                                                               updated_at = excluded.updated_at'
            )->run($platform, $modelId, $json);
        } catch (\Throwable) {
            // An install whose schema predates model_overrides still applies the
            // edit; it just cannot pin it across a catalog sync.
        }
    }

    // ── DELETE /api/models/:id ────────────────────────────────────────────

    private function delete(int $id): Response
    {
        $row = $this->db->prepare('SELECT id, platform, key_id FROM models WHERE id = ?')->get($id);
        if (!$row) {
            return Response::error('Model not found', 404, 'not_found');
        }
        if ((string) $row['platform'] !== 'custom') {
            return Response::error('Only custom-endpoint models can be deleted', 400);
        }
        $this->db->transaction(function () use ($id, $row): void {
            $this->db->prepare('DELETE FROM models WHERE id = ?')->run($id);
            try {
                $this->db->prepare('DELETE FROM profile_models WHERE model_db_id = ?')->run($id);
            } catch (\Throwable) {
            }
            try {
                $this->db->prepare('DELETE FROM fallback_config WHERE model_db_id = ?')->run($id);
            } catch (\Throwable) {
            }
        });
        return Response::json(['success' => true]);
    }

    // ── POST /api/models/:id/test ─────────────────────────────────────────

    /**
     * Fire one minimal completion at a model so an unmeasured row gets a real
     * reliability/speed sample. A successful probe is logged to `requests` and
     * lifts the key's cooldowns, exactly like a normal routed request.
     */
    private function test(Request $req, int $id): Response
    {
        $row = $this->db->prepare(
            'SELECT id, platform, model_id, display_name, key_id FROM models WHERE id = ?'
        )->get($id);
        if (!$row) {
            return Response::error('Model not found', 404, 'not_found');
        }

        $candidates = $this->db->prepare(
            "SELECT id, encrypted_key, iv, auth_tag, base_url
               FROM api_keys
              WHERE platform = ? AND enabled = 1 AND status IN ('healthy', 'unknown')
              ORDER BY id ASC
              LIMIT 5"
        )->all((string) $row['platform']);

        if (count($candidates) === 0) {
            return Response::json(['success' => false, 'latencyMs' => 0, 'error' => 'No usable key for this platform'], 200);
        }

        $lastError = 'no route';
        foreach ($candidates as $candidate) {
            $keyId = (int) $candidate['id'];
            try {
                $apiKey = Crypto::decrypt($candidate['encrypted_key'], $candidate['iv'], $candidate['auth_tag']);
            } catch (\Throwable) {
                $lastError = 'Stored key could not be decrypted';
                continue;
            }
            $baseUrl = ($candidate['base_url'] ?? '') !== '' ? (string) $candidate['base_url'] : null;
            $provider = Registry::providerFor((string) $row['platform'], $baseUrl);
            if ($provider === null) {
                return Response::json([
                    'success' => false,
                    'latencyMs' => 0,
                    'error' => 'No provider adapter for platform ' . $row['platform'],
                ], 200);
            }

            $startedAt = Support::nowMs();
            try {
                $response = $provider->chatCompletion(
                    $apiKey,
                    [['role' => 'user', 'content' => self::TEST_PROMPT]],
                    (string) $row['model_id'],
                    ['max_tokens' => 32, 'temperature' => 0]
                );
            } catch (ProviderError $e) {
                $lastError = $this->shortError($e->getMessage(), $e->status);
                $this->db->prepare(
                    'UPDATE api_keys SET last_checked_at = ?, last_health_error = ? WHERE id = ?'
                )->run(gmdate('c'), $lastError, $keyId);
                continue;
            } catch (\Throwable $e) {
                $lastError = $this->shortError($e->getMessage(), 0);
                continue;
            }

            $latencyMs = Support::nowMs() - $startedAt;
            $this->recordProbe($row, $keyId, $latencyMs, $response);
            return Response::json([
                'success' => true,
                'latencyMs' => $latencyMs,
                'model' => (string) $row['model_id'],
                'platform' => (string) $row['platform'],
            ], 200);
        }

        return Response::json(['success' => false, 'latencyMs' => 0, 'error' => $lastError], 200);
    }

    /** Log the successful probe and clear the key's cooldowns. */
    private function recordProbe(array $row, int $keyId, int $latencyMs, array $response): void
    {
        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
        $input = (int) ($usage['prompt_tokens'] ?? 0);
        $output = (int) ($usage['completion_tokens'] ?? 0);
        try {
            $this->db->prepare(
                "INSERT INTO requests (platform, model_id, key_id, status, input_tokens, output_tokens,
                                       latency_ms, ttfb_ms, request_type, model_db_id)
                 VALUES (?, ?, ?, 'success', ?, ?, ?, ?, 'chat', ?)"
            )->run(
                (string) $row['platform'],
                (string) $row['model_id'],
                $keyId,
                $input,
                $output,
                $latencyMs,
                $latencyMs,
                (int) $row['id']
            );
        } catch (\Throwable) {
            // A schema without ttfb_ms/model_db_id still gets the sample below.
            try {
                $this->db->prepare(
                    "INSERT INTO requests (platform, model_id, key_id, status, input_tokens, output_tokens, latency_ms, request_type)
                     VALUES (?, ?, ?, 'success', ?, ?, ?, 'chat')"
                )->run((string) $row['platform'], (string) $row['model_id'], $keyId, $input, $output, $latencyMs);
            } catch (\Throwable) {
            }
        }
        try {
            $this->db->prepare('DELETE FROM rate_limit_cooldowns WHERE key_id = ?')->run($keyId);
        } catch (\Throwable) {
        }
        try {
            $this->db->prepare('UPDATE api_keys SET status = \'healthy\', last_checked_at = ?, last_health_error = NULL WHERE id = ?')
                ->run(gmdate('c'), $keyId);
        } catch (\Throwable) {
        }
    }

    private function shortError(string $message, int $status): string
    {
        $text = $message;
        $decoded = json_decode($message, true);
        if (is_array($decoded)) {
            $inner = $decoded['error']['message'] ?? $decoded['message'] ?? null;
            if (is_string($inner) && $inner !== '') {
                $text = $inner;
            }
        }
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if (strlen($text) > 300) {
            $text = substr($text, 0, 300) . '…';
        }
        return $status > 0 ? ('HTTP ' . $status . ': ' . $text) : $text;
    }
}
