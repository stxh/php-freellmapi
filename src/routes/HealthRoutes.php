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
 * Provider/key health for the dashboard — the PHP port of
 * server/src/routes/bun/health.ts.
 *
 *   GET  /api/health             per-platform rollup + every key's status
 *   POST /api/health/check/:id   re-validate one key
 *   POST /api/health/check-all   re-validate every enabled key
 *
 * A check is one GET on the provider's own /models endpoint with the stored
 * credential: 200 is healthy, 401/403 is invalid, 429 is rate_limited, anything
 * unreachable is error. Same verdicts the Bun server records.
 */
final class HealthRoutes
{
    private const CHECK_TIMEOUT_SECONDS = 20;
    private const CHECK_ALL_BUDGET_SECONDS = 90;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $method = $req->method;
        $path = $req->path;

        if ($path === '/api/health' && $method === 'GET') {
            return Response::json($this->overview());
        }

        if (preg_match('#^/api/health/check/(\d+)$#', $path, $m) === 1 && $method === 'POST') {
            $status = $this->checkKey((int) $m[1]);
            if ($status === null) {
                return Response::json(['success' => false, 'error' => 'Key not found'], 404);
            }
            return Response::json(['success' => true, 'status' => $status]);
        }

        if ($path === '/api/health/check-all' && $method === 'POST') {
            return Response::json($this->checkAll());
        }

        return Response::error('Not found', 404, 'not_found');
    }

    /** @return array<string,mixed> */
    private function overview(): array
    {
        $platforms = $this->db->prepare(
            "SELECT platform,
                    COUNT(*) AS total_keys,
                    SUM(CASE WHEN status = 'healthy' THEN 1 ELSE 0 END) AS healthy_keys,
                    SUM(CASE WHEN status = 'rate_limited' THEN 1 ELSE 0 END) AS rate_limited_keys,
                    SUM(CASE WHEN status = 'invalid' THEN 1 ELSE 0 END) AS invalid_keys,
                    SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) AS error_keys,
                    SUM(CASE WHEN status = 'unknown' THEN 1 ELSE 0 END) AS unknown_keys,
                    SUM(CASE WHEN enabled = 1 THEN 1 ELSE 0 END) AS enabled_keys
               FROM api_keys
              GROUP BY platform
              ORDER BY platform"
        )->all();

        $keys = $this->db->prepare(
            'SELECT id, platform, label, status, enabled, created_at, last_checked_at
               FROM api_keys
              ORDER BY platform, created_at DESC'
        )->all();

        $rows = [];
        foreach ($platforms as $p) {
            $rows[] = [
                'platform' => (string) $p['platform'],
                'hasProvider' => Registry::isSupported((string) $p['platform']),
                'totalKeys' => (int) $p['total_keys'],
                'healthyKeys' => (int) $p['healthy_keys'],
                'rateLimitedKeys' => (int) $p['rate_limited_keys'],
                'invalidKeys' => (int) $p['invalid_keys'],
                'errorKeys' => (int) $p['error_keys'],
                'unknownKeys' => (int) $p['unknown_keys'],
                'enabledKeys' => (int) $p['enabled_keys'],
            ];
        }

        return [
            'degradation' => $this->degradation($rows),
            'platforms' => $rows,
            'keys' => array_map(static fn (array $k): array => [
                'id' => (int) $k['id'],
                'platform' => (string) $k['platform'],
                'label' => (string) ($k['label'] ?? ''),
                'status' => (string) $k['status'],
                'enabled' => (int) $k['enabled'] === 1,
                'createdAt' => $k['created_at'] ?? null,
                'lastCheckedAt' => $k['last_checked_at'] ?? null,
            ], $keys),
        ];
    }

    /**
     * A single-word pool verdict: a platform with no usable credential at all
     * cannot serve, and that is what the dashboard banner reports.
     *
     * @param list<array<string,mixed>> $platforms
     */
    private function degradation(array $platforms): array
    {
        $withCapacity = 0;
        $withoutCapacity = [];
        foreach ($platforms as $p) {
            $usable = ($p['healthyKeys'] ?? 0) + ($p['unknownKeys'] ?? 0);
            if ($usable > 0) {
                $withCapacity++;
            } else {
                $withoutCapacity[] = $p['platform'];
            }
        }
        $status = count($withoutCapacity) === 0
            ? 'healthy'
            : ($withCapacity === 0 ? 'down' : 'degraded');
        return [
            'status' => $status,
            'platformsWithoutCapacity' => $withoutCapacity,
        ];
    }

    /** Re-validate one stored key. Returns the new status, or null when absent. */
    private function checkKey(int $id): ?string
    {
        $row = $this->db->prepare(
            'SELECT id, platform, encrypted_key, iv, auth_tag, base_url, label FROM api_keys WHERE id = ?'
        )->get($id);
        if (!$row) {
            return null;
        }
        [$status, $error] = $this->probe($row);
        $this->record($id, $status, $error);
        return $status;
    }

    /** @return array{checked:int,healthy:int,invalid:int,rate_limited:int,error:int} */
    private function checkAll(): array
    {
        $rows = $this->db->prepare(
            'SELECT id, platform, encrypted_key, iv, auth_tag, base_url, label FROM api_keys WHERE enabled = 1'
        )->all();

        $counts = ['checked' => 0, 'healthy' => 0, 'invalid' => 0, 'rate_limited' => 0, 'error' => 0];
        $deadline = time() + self::CHECK_ALL_BUDGET_SECONDS;

        foreach ($rows as $row) {
            if (time() > $deadline) {
                break;
            }
            [$status, $error] = $this->probe($row);
            $this->record((int) $row['id'], $status, $error);
            $counts['checked']++;
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * One probe against the provider's model listing.
     *
     * @return array{0:string,1:?string} [status, health error]
     */
    private function probe(array $row): array
    {
        $platform = (string) $row['platform'];
        try {
            $apiKey = Crypto::decrypt($row['encrypted_key'], $row['iv'], $row['auth_tag']);
        } catch (\Throwable) {
            return ['invalid', 'Stored key could not be decrypted (wrong ENCRYPTION_KEY?)'];
        }

        $baseUrl = ($row['base_url'] ?? '') !== '' ? rtrim((string) $row['base_url'], '/') : (Registry::baseUrl($platform) ?? '');
        if ($baseUrl === '') {
            return ['error', 'No base URL for platform ' . $platform];
        }
        if (str_contains($baseUrl, '{account}')) {
            // Cloudflare's endpoint needs the account id the key carries.
            return ['unknown', null];
        }

        $url = $baseUrl . '/models';
        $ch = curl_init($url);
        curl_setopt_array($ch, \Freellmapi\Lib\Net::curlOptions() + [
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::CHECK_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Accept: application/json',
            ],
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false) {
            return ['error', 'Unreachable: ' . ($err !== '' ? $err : 'transport error')];
        }
        if ($status >= 200 && $status < 300) {
            return ['healthy', null];
        }
        if ($status === 401 || $status === 403) {
            return ['invalid', $this->shortError((string) $body, $status)];
        }
        if ($status === 429) {
            return ['rate_limited', $this->shortError((string) $body, $status)];
        }
        if ($status === 0) {
            return ['error', 'Unreachable: no HTTP response'];
        }
        return ['error', $this->shortError((string) $body, $status)];
    }

    private function record(int $id, string $status, ?string $error): void
    {
        try {
            $this->db->prepare(
                'UPDATE api_keys SET status = ?, last_checked_at = ?, last_health_error = ? WHERE id = ?'
            )->run($status, gmdate('c'), $error, $id);
        } catch (\Throwable) {
            $this->db->prepare('UPDATE api_keys SET status = ?, last_checked_at = ? WHERE id = ?')
                ->run($status, gmdate('c'), $id);
        }
    }

    private function shortError(string $body, int $status): string
    {
        $text = $body;
        $decoded = json_decode($body, true);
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
        return 'HTTP ' . $status . ': ' . $text;
    }
}
