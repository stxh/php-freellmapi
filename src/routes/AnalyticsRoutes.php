<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * Usage analytics for the dashboard — the PHP port of
 * server/src/routes/bun/analytics.ts.
 *
 * Every aggregate reads the `requests` log over the requested range and groups
 * by the same keys the Bun server does. Custom endpoints group by the serving
 * key's base_url (providerIdFor) so two relays never collapse into one row.
 */
final class AnalyticsRoutes
{
    private const RANGES = ['24h', '7d', '30d', '90d', 'all'];

    /** Endpoint identity of a request row: the serving key's base_url, '' when none. */
    private const ENDPOINT_ID_SQL = "COALESCE(rtrim(trim(k.base_url), '/'), '')";

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        if (!$req->isMethod('GET')) {
            return Response::error('Method not allowed', 405, 'not_found');
        }

        $path = $req->path;
        $range = (string) ($req->query('range') ?? '7d');
        $since = $this->timeFilter($range);

        if (preg_match('#^/api/analytics/requests/(\d+)$#', $path, $m) === 1) {
            return $this->requestDetail((int) $m[1]);
        }

        switch ($path) {
            case '/api/analytics/summary':
                return Response::json($this->summary($since));
            case '/api/analytics/search':
                return Response::json($this->search((string) ($req->query('range') ?? '7d')));
            case '/api/analytics/timeline':
                return Response::json($this->timeline($since, $range));
            case '/api/analytics/requests-over-time':
                return Response::json($this->requestsOverTime($since, $range));
            case '/api/analytics/platforms':
                return Response::json($this->platforms($since));
            case '/api/analytics/by-platform':
                return Response::json($this->byPlatform($since));
            case '/api/analytics/models':
                return Response::json($this->models($since));
            case '/api/analytics/by-model':
                return Response::json($this->byModel($since));
            case '/api/analytics/by-client':
                return Response::json($this->byClient($since));
            case '/api/analytics/by-key':
                return Response::json($this->byKey($since));
            case '/api/analytics/recent':
                return Response::json($this->recent($since, (int) ($req->query('limit') ?? 50)));
            case '/api/analytics/errors':
                return Response::json($this->errors($since));
            case '/api/analytics/error-distribution':
                return Response::json($this->errorDistribution($since));
            case '/api/analytics/requests':
                return Response::json($this->requests($req, $since));
        }

        return Response::error('Not Found', 404, 'not_found');
    }

    private function timeFilter(string $range): string
    {
        return match ($range) {
            '24h' => "datetime('now', '-1 day')",
            '30d', '90d' => "datetime('now', '-" . (int) substr($range, 0, 2) . " days')",
            'all' => "datetime('now', '-10 years')",
            default => "datetime('now', '-7 days')",
        };
    }

    // ── Provider identity (lib/provider-identity.ts) ──────────────────────

    private function providerIdFor(string $platform, ?string $baseUrl): string
    {
        if ($platform !== 'custom') {
            return $platform;
        }
        return ($baseUrl !== null && $baseUrl !== '') ? 'custom:' . $baseUrl : 'custom';
    }

    private function providerDisplayName(string $platform, ?string $baseUrl): string
    {
        if ($platform !== 'custom' || $baseUrl === null || $baseUrl === '') {
            return $platform;
        }
        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['host'])) {
            return $platform;
        }
        $host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($path !== '') {
            $segments = explode('/', ltrim($path, '/'));
            if (!(count($segments) === 1 && preg_match('/^v\d+[a-z0-9._-]*$/i', $segments[0]) === 1)) {
                $host .= $path;
            }
        }
        return $host;
    }

    // ── Endpoints ─────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function summary(string $since): array
    {
        $stats = $this->db->prepare(
            "SELECT COUNT(*) AS total_requests,
                    SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success_count,
                    SUM(input_tokens) AS total_input_tokens,
                    SUM(output_tokens) AS total_output_tokens,
                    AVG(latency_ms) AS avg_latency_ms
               FROM requests
              WHERE created_at >= $since"
        )->get() ?? [];

        $totalRequests = (int) ($stats['total_requests'] ?? 0);
        $successes = (int) ($stats['success_count'] ?? 0);
        $input = (int) ($stats['total_input_tokens'] ?? 0);
        $output = (int) ($stats['total_output_tokens'] ?? 0);

        return [
            'totalRequests' => $totalRequests,
            'successRate' => round($totalRequests > 0 ? ($successes / $totalRequests) * 100 : 0, 1),
            'avgLatencyMs' => (int) round((float) ($stats['avg_latency_ms'] ?? 0)),
            'totalTokens' => $input + $output,
            'estimatedSavings' => round(($input / 1_000_000) * 3 + ($output / 1_000_000) * 15, 2),
        ];
    }

    /**
     * Web-search usage from its own log (search_requests), so chat totals stay
     * chat-only.
     *
     * @return array<string,mixed>
     */
    private function search(string $range): array
    {
        $range = in_array($range, self::RANGES, true) ? $range : '7d';
        $since = $this->timeFilter($range);

        try {
            $stats = $this->db->prepare(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success_count,
                        AVG(latency_ms) AS avg_latency_ms
                   FROM search_requests
                  WHERE created_at >= $since"
            )->get() ?? [];
            $byEngine = $this->db->prepare(
                "SELECT platform, COUNT(*) AS requests,
                        SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success_count
                   FROM search_requests
                  WHERE created_at >= $since
                  GROUP BY platform
                  ORDER BY requests DESC"
            )->all();
        } catch (\Throwable) {
            return ['totalSearches' => 0, 'successRate' => 0, 'avgLatencyMs' => 0, 'byEngine' => []];
        }

        $total = (int) ($stats['total'] ?? 0);
        $successes = (int) ($stats['success_count'] ?? 0);

        return [
            'totalSearches' => $total,
            'successRate' => $total > 0 ? round(($successes / $total) * 100, 1) : 0,
            'avgLatencyMs' => (int) round((float) ($stats['avg_latency_ms'] ?? 0)),
            'byEngine' => array_map(static fn (array $row): array => [
                'platform' => (string) $row['platform'],
                'requests' => (int) $row['requests'],
                'successRate' => (int) $row['requests'] > 0
                    ? round(((int) $row['success_count'] / (int) $row['requests']) * 100, 1)
                    : 0,
            ], $byEngine),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function timeline(string $since, string $range): array
    {
        $groupBy = $range === '24h'
            ? "strftime('%Y-%m-%dT%H:00:00', created_at)"
            : "strftime('%Y-%m-%dT00:00:00', created_at)";

        $rows = $this->db->prepare(
            "SELECT $groupBy AS timestamp,
                    COUNT(*) AS requests,
                    SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success_count,
                    SUM(CASE WHEN status != 'success' THEN 1 ELSE 0 END) AS failure_count,
                    SUM(input_tokens) AS input_tokens,
                    SUM(output_tokens) AS output_tokens
               FROM requests
              WHERE created_at >= $since
              GROUP BY $groupBy
              ORDER BY timestamp ASC"
        )->all();

        return array_map(static fn (array $row): array => [
            'timestamp' => (string) $row['timestamp'],
            'requests' => (int) $row['requests'],
            'successCount' => (int) ($row['success_count'] ?? 0),
            'failureCount' => (int) ($row['failure_count'] ?? 0),
            'inputTokens' => (int) ($row['input_tokens'] ?? 0),
            'outputTokens' => (int) ($row['output_tokens'] ?? 0),
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function requestsOverTime(string $since, string $range): array
    {
        $dateFormat = $range === '24h' ? '%Y-%m-%d %H:00' : '%Y-%m-%d';
        $groupBy = $range === '24h' ? "strftime('%Y-%m-%d %H:00', created_at)" : 'date(created_at)';

        $rows = $this->db->prepare(
            "SELECT strftime('$dateFormat', created_at) AS period,
                    COUNT(*) AS total,
                    SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success
               FROM requests
              WHERE created_at >= $since
              GROUP BY $groupBy
              ORDER BY period ASC"
        )->all();

        return array_map(static fn (array $row): array => [
            'period' => (string) $row['period'],
            'total' => (int) $row['total'],
            'success' => (int) ($row['success'] ?? 0),
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function platforms(string $since): array
    {
        $rows = $this->db->prepare(
            "SELECT platform,
                    COUNT(*) AS total_requests,
                    SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success_count,
                    AVG(latency_ms) AS avg_latency_ms,
                    SUM(input_tokens) AS total_input,
                    SUM(output_tokens) AS total_output
               FROM requests
              WHERE created_at >= $since
              GROUP BY platform
              ORDER BY total_requests DESC"
        )->all();

        return array_map(static fn (array $row): array => [
            'platform' => (string) $row['platform'],
            'totalRequests' => (int) $row['total_requests'],
            'successRate' => (int) $row['total_requests'] > 0
                ? round(((int) $row['success_count'] / (int) $row['total_requests']) * 100, 1)
                : 0,
            'avgLatencyMs' => (int) round((float) ($row['avg_latency_ms'] ?? 0)),
            'totalTokens' => (int) ($row['total_input'] ?? 0) + (int) ($row['total_output'] ?? 0),
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function byPlatform(string $since): array
    {
        $rows = $this->db->prepare(
            'SELECT r.platform,
                    ' . self::ENDPOINT_ID_SQL . ' AS base_url,
                    COUNT(*) AS requests,
                    SUM(CASE WHEN r.status = \'success\' THEN 1 ELSE 0 END) AS success_count,
                    AVG(r.latency_ms) AS avg_latency_ms,
                    SUM(r.input_tokens) AS total_input_tokens,
                    SUM(r.output_tokens) AS total_output_tokens
               FROM requests r
               LEFT JOIN api_keys k ON k.id = r.key_id
              WHERE r.created_at >= ' . $since . '
              GROUP BY r.platform, ' . self::ENDPOINT_ID_SQL . '
              ORDER BY requests DESC'
        )->all();

        $out = [];
        foreach ($rows as $row) {
            $platform = (string) $row['platform'];
            $baseUrl = (string) ($row['base_url'] ?? '');
            $requests = (int) $row['requests'];
            $out[] = [
                'platform' => $platform,
                'providerId' => $this->providerIdFor($platform, $baseUrl),
                'endpoint' => $this->providerDisplayName($platform, $baseUrl),
                'requests' => $requests,
                'successRate' => $requests > 0 ? round(((int) $row['success_count'] / $requests) * 100, 1) : 0,
                'avgLatencyMs' => (int) round((float) ($row['avg_latency_ms'] ?? 0)),
                'p95LatencyMs' => null,
                'avgTtfbMs' => null,
                'errorCount' => $requests - (int) $row['success_count'],
                'avgTokensPerSecond' => null,
                'totalInputTokens' => (int) ($row['total_input_tokens'] ?? 0),
                'totalOutputTokens' => (int) ($row['total_output_tokens'] ?? 0),
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function models(string $since): array
    {
        $rows = $this->db->prepare(
            "SELECT platform, model_id,
                    COUNT(*) AS total_requests,
                    SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success_count,
                    AVG(latency_ms) AS avg_latency_ms
               FROM requests
              WHERE created_at >= $since
              GROUP BY platform, model_id
              ORDER BY total_requests DESC
              LIMIT 20"
        )->all();

        return array_map(static fn (array $row): array => [
            'platform' => (string) $row['platform'],
            'modelId' => (string) $row['model_id'],
            'totalRequests' => (int) $row['total_requests'],
            'successRate' => (int) $row['total_requests'] > 0
                ? round(((int) $row['success_count'] / (int) $row['total_requests']) * 100, 1)
                : 0,
            'avgLatencyMs' => (int) round((float) ($row['avg_latency_ms'] ?? 0)),
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function byModel(string $since): array
    {
        $rows = $this->db->prepare(
            'SELECT r.platform,
                    ' . self::ENDPOINT_ID_SQL . ' AS base_url,
                    r.model_id,
                    COALESCE(m.display_name, r.model_id) AS display_name,
                    COUNT(*) AS requests,
                    SUM(CASE WHEN r.status = \'success\' THEN 1 ELSE 0 END) AS success_count,
                    AVG(r.latency_ms) AS avg_latency_ms,
                    SUM(r.input_tokens) AS total_input_tokens,
                    SUM(r.output_tokens) AS total_output_tokens
               FROM requests r
               LEFT JOIN api_keys k ON k.id = r.key_id
               LEFT JOIN models m
                      ON m.platform = r.platform AND m.model_id = r.model_id
                     AND m.endpoint_scope = ' . self::ENDPOINT_ID_SQL . '
              WHERE r.created_at >= ' . $since . '
              GROUP BY r.platform, ' . self::ENDPOINT_ID_SQL . ', r.model_id
              ORDER BY requests DESC
              LIMIT 50'
        )->all();

        $out = [];
        foreach ($rows as $row) {
            $platform = (string) $row['platform'];
            $baseUrl = (string) ($row['base_url'] ?? '');
            $requests = (int) $row['requests'];
            $out[] = [
                'platform' => $platform,
                'providerId' => $this->providerIdFor($platform, $baseUrl),
                'endpoint' => $this->providerDisplayName($platform, $baseUrl),
                'modelId' => (string) $row['model_id'],
                'displayName' => (string) $row['display_name'],
                'requests' => $requests,
                'successRate' => $requests > 0 ? round(((int) $row['success_count'] / $requests) * 100, 1) : 0,
                'avgLatencyMs' => (int) round((float) ($row['avg_latency_ms'] ?? 0)),
                'totalInputTokens' => (int) ($row['total_input_tokens'] ?? 0),
                'totalOutputTokens' => (int) ($row['total_output_tokens'] ?? 0),
                'pinnedRequests' => 0,
                'estimatedCost' => 0,
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function byClient(string $since): array
    {
        $rows = $this->db->prepare(
            "SELECT COALESCE(client_agent, 'unknown') AS client_agent,
                    COUNT(*) AS requests,
                    SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success_count,
                    AVG(latency_ms) AS avg_latency_ms,
                    SUM(input_tokens) AS total_input_tokens,
                    SUM(output_tokens) AS total_output_tokens,
                    MAX(created_at) AS last_seen_at
               FROM requests
              WHERE created_at >= $since
              GROUP BY client_agent
              ORDER BY requests DESC"
        )->all();

        return array_map(static fn (array $row): array => [
            'clientAgent' => (string) $row['client_agent'],
            'requests' => (int) $row['requests'],
            'successRate' => (int) $row['requests'] > 0
                ? round(((int) $row['success_count'] / (int) $row['requests']) * 100, 1)
                : 0,
            'avgLatencyMs' => (int) round((float) ($row['avg_latency_ms'] ?? 0)),
            'totalInputTokens' => (int) ($row['total_input_tokens'] ?? 0),
            'totalOutputTokens' => (int) ($row['total_output_tokens'] ?? 0),
            'lastSeenAt' => $row['last_seen_at'] ?? null,
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function byKey(string $since): array
    {
        $rows = $this->db->prepare(
            'SELECT r.key_id, k.label, k.platform,
                    COUNT(*) AS requests,
                    SUM(CASE WHEN r.status = \'success\' THEN 1 ELSE 0 END) AS success_count,
                    AVG(r.latency_ms) AS avg_latency_ms,
                    SUM(r.input_tokens) AS total_input_tokens,
                    SUM(r.output_tokens) AS total_output_tokens
               FROM requests r
               LEFT JOIN api_keys k ON k.id = r.key_id
              WHERE r.created_at >= ' . $since . '
              GROUP BY r.key_id
              ORDER BY requests DESC'
        )->all();

        return array_map(static fn (array $row): array => [
            'keyId' => $row['key_id'] === null ? null : (int) $row['key_id'],
            'label' => $row['label'] ?? null,
            'platform' => $row['platform'] ?? null,
            'requests' => (int) $row['requests'],
            'successRate' => (int) $row['requests'] > 0
                ? round(((int) $row['success_count'] / (int) $row['requests']) * 100, 1)
                : 0,
            'avgLatencyMs' => (int) round((float) ($row['avg_latency_ms'] ?? 0)),
            'totalInputTokens' => (int) ($row['total_input_tokens'] ?? 0),
            'totalOutputTokens' => (int) ($row['total_output_tokens'] ?? 0),
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function recent(string $since, int $limit): array
    {
        $rows = $this->db->prepare(
            "SELECT * FROM requests WHERE created_at >= $since ORDER BY created_at DESC LIMIT ?"
        )->all(max(1, min($limit, 500)));

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'platform' => (string) $row['platform'],
            'modelId' => (string) $row['model_id'],
            'status' => (string) $row['status'],
            'inputTokens' => (int) ($row['input_tokens'] ?? 0),
            'outputTokens' => (int) ($row['output_tokens'] ?? 0),
            'latencyMs' => (int) ($row['latency_ms'] ?? 0),
            'error' => $row['error'] ?? null,
            'createdAt' => $row['created_at'] ?? null,
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function errors(string $since): array
    {
        $rows = $this->db->prepare(
            "SELECT id, platform, model_id, error, latency_ms, created_at
               FROM requests
              WHERE status != 'success' AND created_at >= $since
              ORDER BY created_at DESC
              LIMIT 100"
        )->all();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'platform' => (string) $row['platform'],
            'modelId' => (string) $row['model_id'],
            'error' => (string) ($row['error'] ?? ''),
            'latencyMs' => (int) ($row['latency_ms'] ?? 0),
            'createdAt' => $row['created_at'] ?? null,
        ], $rows);
    }

    /** @return array<string,mixed> */
    private function errorDistribution(string $since): array
    {
        $byPlatform = $this->db->prepare(
            "SELECT platform, COUNT(*) AS count
               FROM requests
              WHERE status != 'success' AND created_at >= $since
              GROUP BY platform
              ORDER BY count DESC"
        )->all();

        $detailed = $this->db->prepare(
            "SELECT platform, model_id,
                    CASE
                      WHEN error LIKE '%rate%' OR error LIKE '%429%' THEN 'rate_limit'
                      WHEN error LIKE '%timeout%' THEN 'timeout'
                      WHEN error LIKE '%auth%' OR error LIKE '%401%' OR error LIKE '%403%' THEN 'auth'
                      WHEN error LIKE '%5xx%' OR error LIKE '%500%' OR error LIKE '%502%'
                        OR error LIKE '%503%' THEN 'server_error'
                      ELSE 'other'
                    END AS error_category,
                    COUNT(*) AS count
               FROM requests
              WHERE status != 'success' AND created_at >= $since
              GROUP BY platform, model_id, error_category
              ORDER BY count DESC"
        )->all();

        $categories = [];
        foreach ($detailed as $row) {
            $category = (string) $row['error_category'];
            $categories[$category] = ($categories[$category] ?? 0) + (int) $row['count'];
        }
        arsort($categories);

        $byCategory = [];
        foreach ($categories as $category => $count) {
            $byCategory[] = ['category' => $category, 'count' => $count];
        }

        return [
            'byCategory' => $byCategory,
            'byPlatform' => array_map(static fn (array $row): array => [
                'platform' => (string) $row['platform'],
                'count' => (int) $row['count'],
            ], $byPlatform),
            'detailed' => array_map(static fn (array $row): array => [
                'platform' => (string) $row['platform'],
                'model_id' => (string) $row['model_id'],
                'error_category' => (string) $row['error_category'],
                'count' => (int) $row['count'],
            ], $detailed),
        ];
    }

    /** @return array<string,mixed> */
    private function requests(Request $req, string $since): array
    {
        $limit = (int) ($req->query('limit') ?? 100);
        $status = Support::firstParam($req->query, 'status');
        $platform = Support::firstParam($req->query, 'platform');

        $query = 'SELECT * FROM requests WHERE created_at >= ' . $since;
        $params = [];
        if ($status === 'success') {
            $query .= " AND status = 'success'";
        } elseif ($status === 'error') {
            $query .= " AND status != 'success'";
        }
        if ($platform !== null && $platform !== '' && $platform !== 'all') {
            $query .= ' AND platform = ?';
            $params[] = $platform;
        }
        $query .= ' ORDER BY created_at DESC LIMIT ?';
        $params[] = max(1, min($limit, 500));

        $rows = $this->db->prepare($query)->all(...$params);

        return [
            'total' => count($rows),
            'rows' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'platform' => (string) $row['platform'],
                'modelId' => (string) $row['model_id'],
                'requestedModel' => $row['requested_model'] ?? null,
                'requestType' => $row['request_type'] ?? 'chat',
                'status' => (string) $row['status'],
                'inputTokens' => (int) ($row['input_tokens'] ?? 0),
                'outputTokens' => (int) ($row['output_tokens'] ?? 0),
                'latencyMs' => (int) ($row['latency_ms'] ?? 0),
                'error' => $row['error'] ?? null,
                'clientIp' => $row['client_ip'] ?? null,
                'clientUserAgent' => $row['client_user_agent'] ?? null,
                'createdAt' => $row['created_at'] ?? null,
                'attemptCount' => 0,
            ], $rows),
        ];
    }

    /** @return Response */
    private function requestDetail(int $requestId)
    {
        $row = $this->db->prepare('SELECT * FROM requests WHERE id = ?')->get($requestId);
        if (!$row) {
            return Response::error('Not Found', 404, 'not_found');
        }

        $attempts = [];
        try {
            $attempts = $this->db->prepare(
                'SELECT ordinal, platform, model_id, key_ordinal, outcome, start_offset_ms, duration_ms, error_summary
                   FROM request_attempts WHERE request_id = ? ORDER BY ordinal ASC'
            )->all($requestId);
        } catch (\Throwable) {
            $attempts = [];
        }

        return Response::json([
            'id' => (int) $row['id'],
            'platform' => (string) $row['platform'],
            'modelId' => (string) $row['model_id'],
            'requestedModel' => $row['requested_model'] ?? null,
            'requestType' => $row['request_type'] ?? 'chat',
            'status' => (string) $row['status'],
            'inputTokens' => (int) ($row['input_tokens'] ?? 0),
            'outputTokens' => (int) ($row['output_tokens'] ?? 0),
            'latencyMs' => (int) ($row['latency_ms'] ?? 0),
            'error' => $row['error'] ?? null,
            'clientIp' => $row['client_ip'] ?? null,
            'clientUserAgent' => $row['client_user_agent'] ?? null,
            'createdAt' => $row['created_at'] ?? null,
            'ttfbMs' => $row['ttfb_ms'] ?? null,
            'attempts' => array_map(static fn (array $a): array => [
                'ordinal' => (int) $a['ordinal'],
                'platform' => (string) $a['platform'],
                'modelId' => (string) $a['model_id'],
                'keyOrdinal' => $a['key_ordinal'] === null ? null : (int) $a['key_ordinal'],
                'outcome' => (string) $a['outcome'],
                'startOffsetMs' => (int) ($a['start_offset_ms'] ?? 0),
                'durationMs' => (int) ($a['duration_ms'] ?? 0),
                'errorSummary' => $a['error_summary'] ?? null,
            ], $attempts),
        ]);
    }
}
