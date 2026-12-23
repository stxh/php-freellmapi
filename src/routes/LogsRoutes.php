<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * Live server-log viewer — the PHP port of server/src/routes/bun/logs.ts.
 *
 *   GET  /api/logs        tail the log, filtered, with a `sinceId` cursor
 *   POST /api/logs/clear  empty the log
 *
 * The endpoint is polled, so its contract is a cursor rather than pagination:
 * the client keeps the `nextId` it was last handed and sends it back as
 * `sinceId`. `nextId` is the table's highest id, not the highest id returned,
 * so a poll whose matches were all filtered away still advances the cursor.
 * Rows live in `server_logs`; the Bun server keeps a ring buffer on top of the
 * same table, and the counts below are computed over the same 1000-row window.
 */
final class LogsRoutes
{
    private const LEVELS = ['trace', 'debug', 'info', 'warn', 'error'];
    private const RING_CAPACITY = 1000;
    private const DEFAULT_LIMIT = 200;
    private const MAX_LIMIT = 500;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);

        if ($req->path === '/api/logs' && $req->isMethod('GET')) {
            return $this->query($req);
        }
        if ($req->path === '/api/logs/clear' && $req->isMethod('POST')) {
            $this->db->prepare('DELETE FROM server_logs')->run();
            return Response::json(['ok' => true]);
        }

        return Response::error('Not Found', 404, 'not_found');
    }

    private function query(Request $req): Response
    {
        $rawLevels = Support::firstParam($req->query, 'levels');
        $levels = [];
        if ($rawLevels !== null && trim($rawLevels) !== '') {
            foreach (explode(',', $rawLevels) as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                if (!in_array($part, self::LEVELS, true)) {
                    return Response::error(
                        "Unknown log level '" . $part . "'. Known levels: " . implode(', ', self::LEVELS),
                        400
                    );
                }
                $levels[] = $part;
            }
        }

        $rawSinceId = Support::firstParam($req->query, 'sinceId');
        $sinceId = null;
        if ($rawSinceId !== null && trim($rawSinceId) !== '') {
            if (!ctype_digit(trim($rawSinceId))) {
                return Response::error('sinceId must be a non-negative integer', 400);
            }
            $sinceId = (int) trim($rawSinceId);
        }

        $rawLimit = Support::firstParam($req->query, 'limit');
        $limit = ($rawLimit !== null && is_numeric($rawLimit)) ? (int) $rawLimit : self::DEFAULT_LIMIT;
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $nextId = (int) ($this->db->prepare('SELECT COALESCE(MAX(id), 0) AS max_id FROM server_logs')->get()['max_id'] ?? 0);

        $entries = [];
        // A caller already caught up costs one comparison, not a scan.
        if ($sinceId === null || $sinceId < $nextId) {
            $where = [];
            $params = [];
            if ($sinceId !== null) {
                $where[] = 'id > ?';
                $params[] = $sinceId;
            }
            if (count($levels) > 0) {
                $where[] = 'level IN (' . implode(', ', array_fill(0, count($levels), '?')) . ')';
                foreach ($levels as $level) {
                    $params[] = $level;
                }
            }
            $provider = Support::firstParam($req->query, 'provider');
            if ($provider !== null && trim($provider) !== '') {
                $where[] = 'provider = ?';
                $params[] = trim($provider);
            }
            $event = Support::firstParam($req->query, 'event');
            if ($event !== null && trim($event) !== '') {
                $where[] = 'event = ?';
                $params[] = trim($event);
            }
            $needle = Support::firstParam($req->query, 'q');
            if ($needle !== null && trim($needle) !== '') {
                $where[] = "lower(COALESCE(message, '') || ' ' || COALESCE(provider, '') || ' '"
                    . " || COALESCE(source, '') || ' ' || COALESCE(event, '')) LIKE ?";
                $params[] = '%' . strtolower(trim($needle)) . '%';
            }

            $sql = 'SELECT id, level, source, provider, model, event, request_id, message, created_at_ms
                      FROM server_logs';
            if (count($where) > 0) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
            }
            $sql .= ' ORDER BY id DESC LIMIT ' . $limit;
            $rows = $this->db->prepare($sql)->all(...$params);
            // Walk backwards so the limit bounds the work; hand back oldest→newest.
            $entries = array_reverse($rows);
        }

        return Response::json([
            'entries' => array_map([$this, 'toJson'], $entries),
            'nextId' => $nextId,
            'counts' => $this->levelCounts(),
        ]);
    }

    /** @return array<string,mixed> */
    private function toJson(array $row): array
    {
        $out = [
            'id' => (int) $row['id'],
            'ts' => gmdate('Y-m-d\TH:i:s\Z', (int) floor(((int) $row['created_at_ms']) / 1000)),
            'level' => (string) $row['level'],
        ];
        foreach (['source', 'provider', 'model', 'event', 'request_id'] as $field) {
            $value = $row[$field] ?? null;
            if ($value !== null && $value !== '') {
                $out[$field === 'request_id' ? 'requestId' : $field] = (string) $value;
            }
        }
        $out['message'] = (string) ($row['message'] ?? '');
        return $out;
    }

    /** @return array{debug:int,info:int,warn:int,error:int} */
    private function levelCounts(): array
    {
        $counts = ['debug' => 0, 'info' => 0, 'warn' => 0, 'error' => 0];
        $rows = $this->db->prepare(
            'SELECT level, COUNT(*) AS n FROM (
                SELECT level FROM server_logs ORDER BY id DESC LIMIT ' . self::RING_CAPACITY . '
             ) GROUP BY level'
        )->all();
        foreach ($rows as $row) {
            $level = (string) $row['level'];
            $n = (int) $row['n'];
            // trace is folded into debug, exactly like the Bun ring's counts.
            if ($level === 'trace' || $level === 'debug') {
                $counts['debug'] += $n;
            } elseif (isset($counts[$level])) {
            $counts[$level] += $n;
            }
        }
        return $counts;
    }
}
