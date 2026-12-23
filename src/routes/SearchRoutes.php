<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Crypto;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Providers\Registry;

/**
 * Models → Search (dashboard) — the PHP port of the dashboard half of
 * server/src/routes/bun/search.ts.
 *
 * Engines live in `media_models` with modality 'search' (catalog rows plus
 * custom relays). The chain order is the row priority with a local override
 * map, keys come from `api_keys`, and usage is counted from `search_requests`.
 *
 *   GET   /api/search/status              readiness from local state only
 *   GET   /api/search/engines             every engine with its key/usage state
 *   PATCH /api/search/engines/:id         enable/disable, move in the chain
 *   POST  /api/search/engines/:id/test    one real search pinned to that row
 *   GET   /v1/search/engines              engines an API caller can pin
 */
final class SearchRoutes
{
    private const SEARCH_MODALITY = 'search';
    private const PRIORITY_OVERRIDES_SETTING = 'search_engine_priority';
    private const CONTENT_CHARS = 2000;
    private const FETCH_TIMEOUT_SECONDS = 25;
    private const FREE_LAG_MS = 30 * 24 * 60 * 60 * 1000;

    /** Platforms that can serve a search (and therefore appear in ready counts). */
    private const SEARCH_PLATFORMS = [
        'tavily', 'exa', 'firecrawl', 'linkup', 'parallel',
        'serpsearch', 'keenable', 'brave', 'outcrawl', 'tinyfish',
    ];

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        $path = $req->path;
        $method = $req->method;

        // /v1/search/engines authenticates like the rest of /v1, not the dashboard.
        if ($path === '/v1/search/engines' && $method === 'GET') {
            if (Auth::resolveInference($this->db, $req) === null) {
                return Response::error('Invalid API key', 401, 'authentication_error');
            }
            $data = [];
            foreach ($this->listEngines() as $engine) {
                if ($engine['enabled'] !== true) {
                    continue;
                }
                $data[] = [
                    'id' => $engine['engineId'],
                    'object' => 'search_engine',
                    'provider' => $engine['platform'],
                    'name' => $engine['displayName'],
                    'available' => $engine['healthyKeyCount'] > 0,
                ];
            }
            return Response::json(['object' => 'list', 'data' => $data]);
        }

        Auth::requireSession($this->db, $req);

        if ($path === '/api/search/status' && $method === 'GET') {
            return Response::json($this->status());
        }

        if ($path === '/api/search/engines' && $method === 'GET') {
            return Response::json($this->listEngines());
        }

        if (preg_match('#^/api/search/engines/(\d+)$#', $path, $m) === 1 && $method === 'PATCH') {
            return $this->patch($req, (int) $m[1]);
        }

        if (preg_match('#^/api/search/engines/(\d+)/test$#', $path, $m) === 1 && $method === 'POST') {
            return $this->test($req, (int) $m[1]);
        }

        return Response::error('Not Found', 404, 'not_found');
    }

    // ── Engine rows ───────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    private function engineRows(): array
    {
        $rows = $this->db->prepare(
            'SELECT id, platform, model_id, display_name, priority, enabled, quota_label, key_id, meta_json, endpoint_scope
               FROM media_models
              WHERE modality = ?
              ORDER BY priority ASC, id ASC'
        )->all(self::SEARCH_MODALITY);

        $overrides = $this->priorityOverrides();
        foreach ($rows as &$row) {
            $key = $row['platform'] . ':' . $row['model_id'];
            $row['effectivePriority'] = $overrides[$key] ?? (int) $row['priority'];
        }
        unset($row);

        usort($rows, static function (array $a, array $b): int {
            return ($a['effectivePriority'] <=> $b['effectivePriority']) ?: ((int) $a['id'] <=> (int) $b['id']);
        });
        return $rows;
    }

    /** @return array<string,float> */
    private function priorityOverrides(): array
    {
        $row = $this->db->prepare('SELECT value FROM settings WHERE key = ?')->get(self::PRIORITY_OVERRIDES_SETTING);
        if (!$row) {
            return [];
        }
        $decoded = json_decode((string) $row['value'], true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_numeric($value)) {
                $out[(string) $key] = (float) $value;
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function listEngines(): array
    {
        $keys = $this->db->prepare(
            "SELECT id, platform, enabled, status FROM api_keys
              WHERE platform = 'custom' OR platform IN ('" . implode("', '", self::SEARCH_PLATFORMS) . "')"
        )->all();

        $healthy = static fn (array $key): bool =>
            (int) $key['enabled'] === 1 && in_array((string) $key['status'], ['healthy', 'unknown'], true);

        $monthCounts = [];
        try {
            foreach ($this->db->prepare(
                "SELECT platform, engine_id, COUNT(*) AS n FROM search_requests
                  WHERE status = 'ok' AND created_at >= datetime('now', 'start of month')
                  GROUP BY platform, engine_id"
            )->all() as $row) {
                $monthCounts[$row['platform'] . ':' . $row['engine_id']] = (int) $row['n'];
            }
        } catch (\Throwable) {
            $monthCounts = [];
        }

        $out = [];
        foreach ($this->engineRows() as $row) {
            $meta = $this->parseMeta($row['meta_json'] ?? null);
            $platform = (string) $row['platform'];
            $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
            $own = $platform === 'custom'
                ? array_values(array_filter($keys, static fn (array $k): bool => (int) $k['id'] === $keyId))
                : array_values(array_filter($keys, static fn (array $k): bool => (string) $k['platform'] === $platform));

            $premiumSince = is_string($meta['premiumSince'] ?? null) ? $meta['premiumSince'] : null;
            $premiumMs = $premiumSince !== null ? strtotime($premiumSince) : false;

            $out[] = [
                'id' => (int) $row['id'],
                'platform' => $platform,
                'engineId' => (string) $row['model_id'],
                'displayName' => (string) $row['display_name'],
                'priority' => (int) round((float) $row['effectivePriority']),
                'enabled' => (int) $row['enabled'] === 1,
                'quotaLabel' => (string) ($row['quota_label'] ?? ''),
                'creditsPerQuery' => is_numeric($meta['creditsPerQuery'] ?? null) ? (float) $meta['creditsPerQuery'] : null,
                'features' => is_array($meta['features'] ?? null) ? $meta['features'] : new \stdClass(),
                'premiumSince' => $premiumSince,
                'freeFrom' => $premiumMs !== false
                    ? gmdate('Y-m-d\TH:i:s\Z', $premiumMs + (int) round(self::FREE_LAG_MS / 1000))
                    : null,
                'isCustom' => $platform === 'custom',
                'keyCount' => count($own),
                'healthyKeyCount' => count(array_filter($own, $healthy)),
                'searchesThisMonth' => $monthCounts[$platform . ':' . $row['model_id']] ?? 0,
            ];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function parseMeta(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    // ── Status ────────────────────────────────────────────────────────────

    /**
     * Readiness from local state only: catalog rows, saved keys, cooldowns. No
     * provider probe, no quota spent.
     *
     * @return array<string,mixed>
     */
    private function status(): array
    {
        $keys = $this->db->prepare('SELECT id, platform, status FROM api_keys WHERE enabled = 1')->all();

        $engines = [];
        foreach ($this->engineRows() as $row) {
            $platform = (string) $row['platform'];
            if ($platform !== 'custom' && !in_array($platform, self::SEARCH_PLATFORMS, true)) {
                continue;
            }
            $keyId = $row['key_id'] === null ? null : (int) $row['key_id'];
            $own = $platform === 'custom'
                ? array_values(array_filter($keys, static fn (array $k): bool => (int) $k['id'] === $keyId))
                : array_values(array_filter($keys, static fn (array $k): bool => (string) $k['platform'] === $platform));
            $usable = array_values(array_filter(
                $own,
                static fn (array $k): bool => in_array((string) $k['status'], ['healthy', 'unknown'], true)
            ));

            if ((int) $row['enabled'] !== 1) {
                $state = 'disabled';
            } elseif (count($own) === 0) {
                $state = 'needs_key';
            } elseif (count($usable) === 0) {
                $state = 'key_error';
            } elseif ($this->allCooledDown($platform, (string) $row['model_id'], $usable)) {
                $state = 'cooling_down';
            } else {
                $state = 'ready';
            }

            $engines[] = [
                'engine' => (string) $row['model_id'],
                'platform' => $platform,
                'state' => $state,
            ];
        }

        $inCatalog = [];
        foreach ($this->engineRows() as $row) {
            $inCatalog[(string) $row['platform']] = true;
        }
        $missing = [];
        foreach ($keys as $key) {
            $platform = (string) $key['platform'];
            if (in_array($platform, self::SEARCH_PLATFORMS, true) && !isset($inCatalog[$platform])) {
                $missing[$platform] = true;
            }
        }

        $status = 'needs_configuration';
        foreach ($engines as $engine) {
            if ($engine['state'] === 'ready') {
                $status = 'ready';
                break;
            }
            if ($engine['state'] === 'cooling_down') {
                $status = 'cooling_down';
            }
        }

        return [
            'status' => $status,
            'engines' => $engines,
            'missing_from_catalog' => array_keys($missing),
            'catalog' => [
                'appliedVersion' => $this->setting('catalog_applied_version'),
                'appliedTier' => $this->setting('catalog_applied_tier'),
                'lastSyncMs' => (int) ($this->setting('catalog_last_sync_ms') ?? 0) ?: null,
                'lastError' => $this->setting('catalog_last_error'),
            ],
        ];
    }

    private function setting(string $key): ?string
    {
        $row = $this->db->prepare('SELECT value FROM settings WHERE key = ?')->get($key);
        return $row ? (string) $row['value'] : null;
    }

    /** @param list<array<string,mixed>> $usableKeys */
    private function allCooledDown(string $platform, string $modelId, array $usableKeys): bool
    {
        $now = (int) round(microtime(true) * 1000);
        foreach ($usableKeys as $key) {
            $row = $this->db->prepare(
                'SELECT 1 FROM rate_limit_cooldowns WHERE platform = ? AND model_id = ? AND key_id = ? AND expires_at_ms > ?'
            )->get($platform, $modelId, (int) $key['id'], $now);
            if ($row === null) {
                return false;
            }
        }
        return count($usableKeys) > 0;
    }

    // ── Toggle / reorder ──────────────────────────────────────────────────

    private function patch(Request $req, int $id): Response
    {
        if ($id <= 0) {
            return Response::error('Invalid engine id', 400);
        }
        $row = $this->db->prepare(
            'SELECT id, platform, model_id FROM media_models WHERE id = ? AND modality = ?'
        )->get($id, self::SEARCH_MODALITY);
        if (!$row) {
            return Response::error('Search engine not found', 404);
        }

        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        if (!array_key_exists('enabled', $body) && !array_key_exists('priority', $body)) {
            return Response::error('Provide enabled and/or priority', 400);
        }

        if (array_key_exists('enabled', $body)) {
            if (!is_bool($body['enabled'])) {
                return Response::error('enabled must be a boolean', 400);
            }
            $this->db->prepare('UPDATE media_models SET enabled = ? WHERE id = ?')
                ->run($body['enabled'] ? 1 : 0, $id);
        }

        if (array_key_exists('priority', $body)) {
            if (!is_int($body['priority']) || $body['priority'] < 0) {
                return Response::error('priority must be a non-negative integer', 400);
            }
            $this->applyOrder($id, (int) $body['priority']);
        }

        foreach ($this->listEngines() as $engine) {
            if ($engine['id'] === $id) {
                return Response::json($engine);
            }
        }
        return Response::error('Search engine not found', 404);
    }

    /** Renumber every engine 0..n-1 with the moved row at `$priority`. */
    private function applyOrder(int $movedId, int $priority): void
    {
        $rows = $this->engineRows();
        $moved = null;
        $rest = [];
        foreach ($rows as $row) {
            if ((int) $row['id'] === $movedId) {
                $moved = $row;
                continue;
            }
            $rest[] = $row;
        }
        if ($moved === null) {
            return;
        }
        $index = max(0, min($priority, count($rest)));
        array_splice($rest, $index, 0, [$moved]);

        $overrides = [];
        foreach ($rest as $i => $row) {
            $overrides[$row['platform'] . ':' . $row['model_id']] = $i;
            $this->db->prepare('UPDATE media_models SET priority = ? WHERE id = ?')->run($i, (int) $row['id']);
        }
        $this->db->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        )->run(self::PRIORITY_OVERRIDES_SETTING, json_encode($overrides, JSON_UNESCAPED_SLASHES) ?: '{}');
    }

    // ── Per-card test ─────────────────────────────────────────────────────

    /** One real search pinned to that engine row, so the operator sees what the
     *  engine actually returns. */
    private function test(Request $req, int $id): Response
    {
        if ($id <= 0) {
            return Response::error('Invalid engine id', 400);
        }
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('A valid engine and query are required', 400);
        }
        $query = is_string($body['query'] ?? null) ? trim((string) $body['query']) : '';
        if ($query === '' || strlen($query) > 400) {
            return Response::error('A valid engine and query are required', 400);
        }

        $row = $this->db->prepare(
            'SELECT id, platform, model_id, endpoint_scope, key_id FROM media_models WHERE id = ? AND modality = ?'
        )->get($id, self::SEARCH_MODALITY);
        if (!$row) {
            return Response::error('Search engine not found', 404);
        }

        $platform = (string) $row['platform'];
        $baseUrl = (string) ($row['endpoint_scope'] ?? '');
        if ($baseUrl === '') {
            $baseUrl = Registry::baseUrl($platform) ?? '';
        }
        if ($baseUrl === '') {
            return Response::error('This engine has no endpoint configured yet', 400);
        }

        [$apiKey, $keyId] = $this->pickKey($platform, $row['key_id'] === null ? null : (int) $row['key_id']);
        $startedAt = (int) round(microtime(true) * 1000);

        [$status, $payload, $error] = $this->searchUpstream($platform, rtrim($baseUrl, '/'), $apiKey, $query, 1);
        $latency = (int) round(microtime(true) * 1000) - $startedAt;

        if ($status === 0) {
            $this->logSearch((string) $row['model_id'], $platform, $keyId, 'error', $latency, 0, $error);
            return Response::error('search error: ' . $error, 502);
        }
        if ($status < 200 || $status >= 300) {
            $this->logSearch((string) $row['model_id'], $platform, $keyId, 'error', $latency, 0, 'HTTP ' . $status);
            return Response::error('search error: ' . $platform . ' ' . $status, $status >= 400 && $status < 600 ? $status : 502);
        }

        $results = $this->normalizeHits($platform, $payload);
        $this->logSearch((string) $row['model_id'], $platform, $keyId, 'ok', $latency, count($results), null);

        return Response::json([
            'query' => $query,
            'results' => $results,
            'provider' => $platform,
            'engine' => (string) $row['model_id'],
        ]);
    }

    /** @return array{0:string,1:?int} [plaintext key, key id] */
    private function pickKey(string $platform, ?int $keyId): array
    {
        if ($keyId !== null) {
            $row = $this->db->prepare('SELECT id, encrypted_key, iv, auth_tag FROM api_keys WHERE id = ?')->get($keyId);
            if ($row) {
                try {
                    return [Crypto::decrypt($row['encrypted_key'], $row['iv'], $row['auth_tag']), (int) $row['id']];
                } catch (\Throwable) {
                    return ['', $keyId];
                }
            }
        }
        $rows = $this->db->prepare(
            "SELECT id, encrypted_key, iv, auth_tag FROM api_keys
              WHERE platform = ? AND enabled = 1 AND status IN ('healthy', 'unknown') ORDER BY id LIMIT 5"
        )->all($platform);
        foreach ($rows as $row) {
            try {
                return [Crypto::decrypt($row['encrypted_key'], $row['iv'], $row['auth_tag']), (int) $row['id']];
            } catch (\Throwable) {
                continue;
            }
        }
        return ['', 0];
    }

    /**
     * One upstream search in the platform's wire shape. Tavily (and every
     * OpenAI-relay custom engine) takes POST {base}/search with a JSON body.
     *
     * @return array{0:int,1:?array,2:string}
     */
    private function searchUpstream(string $platform, string $baseUrl, string $apiKey, string $query, int $maxResults): array
    {
        $payload = [
            'query' => $query,
            'max_results' => max(1, min($maxResults, 20)),
            'include_answer' => false,
        ];
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($apiKey !== '' && $apiKey !== 'no-key') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
            if ($platform === 'tavily') {
                $headers[] = 'X-Api-Key: ' . $apiKey;
            }
        }

        $ch = curl_init($baseUrl . '/search');
        curl_setopt_array($ch, \Freellmapi\Lib\Net::curlOptions() + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::FETCH_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($raw === false) {
            return [0, null, $error !== '' ? $error : 'transport error'];
        }
        $decoded = json_decode((string) $raw, true);
        return [$status, is_array($decoded) ? $decoded : null, ''];
    }

    /**
     * Flatten an engine's payload into {title,url,content,score} hits.
     *
     * @return list<array{title:string,url:string,content:string,score:float}>
     */
    private function normalizeHits(string $platform, ?array $payload): array
    {
        if ($payload === null) {
            return [];
        }
        $rows = $payload['results'] ?? $payload['data'] ?? $payload['organic_results'] ?? $payload['web']['results'] ?? [];
        if (!is_array($rows)) {
            return [];
        }

        $hits = [];
        $count = count($rows);
        foreach (array_values($rows) as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $url = (string) ($row['url'] ?? $row['link'] ?? '');
            if ($url === '') {
                continue;
            }
            $content = (string) ($row['content'] ?? $row['snippet'] ?? $row['description'] ?? '');
            if (strlen($content) > self::CONTENT_CHARS) {
                $content = substr($content, 0, self::CONTENT_CHARS) . '…';
            }
            $hits[] = [
                'title' => (string) ($row['title'] ?? ''),
                'url' => $url,
                'content' => $content,
                'score' => is_numeric($row['score'] ?? null)
                    ? round((float) $row['score'], 3)
                    : round(1 - $i / max($count, 1), 3),
            ];
        }
        return $hits;
    }

    private function logSearch(
        string $engineId,
        string $platform,
        int $keyId,
        string $status,
        int $latencyMs,
        int $resultCount,
        ?string $error
    ): void {
        try {
            $this->db->prepare(
                'INSERT INTO search_requests
                        (engine_id, platform, key_id, status, latency_ms, result_count, client_agent, error)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->run(
                $engineId,
                $platform,
                $keyId > 0 ? $keyId : null,
                $status === 'ok' ? 'ok' : 'error',
                $latencyMs,
                $resultCount,
                'dashboard',
                $error
            );
        } catch (\Throwable) {
            // The ledger is diagnostics; a schema without it still answers.
        }
    }
}
