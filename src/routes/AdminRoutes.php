<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Crypto;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;
use Freellmapi\Providers\Registry;

/**
 * Read-only dashboard API surface for the PHP port.
 *
 * Mirrors the GET handlers the SPA calls on load, reading the shared SQLite
 * database directly:
 *   GET /api/settings/version        GET /api/settings/api-key
 *   GET /api/premium                 GET /api/keys
 *   GET /api/analytics/summary       GET /api/fallback
 *   GET /api/fallback/token-usage    GET /api/fallback/routing
 *   GET /api/fallback/rate-limit-usage
 *   GET /api/fallback/penalty-inspector
 *   GET /api/profiles                GET /api/profiles/active
 *
 * These are dashboard routes, so they require a session exactly like the Bun
 * server's `/api/*` gate (with the same loopback development escape hatch).
 */
final class AdminRoutes
{
    private const RESERVED_PLACEHOLDERS = ['auto', 'smart', 'fast', 'cheap', 'budget', 'intelligence', 'speed', 'active', 'default'];

    private const ROUTING_STRATEGIES = ['priority', 'balanced', 'smartest', 'fastest', 'reliable', 'custom', 'decision'];
    private const BANDIT_PRESETS = [
        'balanced' => ['reliability' => 0.5, 'speed' => 0.25, 'intelligence' => 0.25],
        'smartest' => ['reliability' => 0.35, 'speed' => 0.1, 'intelligence' => 0.55],
        'fastest' => ['reliability' => 0.35, 'speed' => 0.55, 'intelligence' => 0.1],
        'reliable' => ['reliability' => 0.7, 'speed' => 0.15, 'intelligence' => 0.15],
    ];
    private const PROFILE_COLUMNS =
        'id, name, emoji, color, type, is_favorite, sort_order, auto_sort, routing_strategy, layout_config, auto_include_new_models, created_at';

    private const RATE_LIMIT_MINUTE_MS = 60_000;
    private const RATE_LIMIT_DAY_MS = 86_400_000;
    private const STATS_WINDOW_MS = 604_800_000; // 7 days
    private const HALF_LIFE_DAYS = 2.0;
    private const HEADROOM_FLOOR = 0.1;
    private const HEADROOM_RAMP_START = 0.2;
    private const RATE_LIMIT_MAX_DAMP = 0.6;
    private const MAX_PENALTY = 10;
    private const SPEED_PRIOR = 0.6;
    private const SPEED_SCALE_TOK_S = 60.0;
    private const TTFB_BEST_MS = 300.0;
    private const TTFB_WORST_MS = 5000.0;
    private const INSPECTOR_LOOKBACK_MINUTES = 30;
    private const MAX_ERRORS_PER_MODEL = 5;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        // Dashboard reads: session required (loopback dev escape hatch lives in
        // Auth::requireSession). Throws HttpError 401 which index.php maps.
        Auth::requireSession($this->db, $req);

        $path = $req->path;
        if (!$req->isMethod('GET')) {
            return Response::error('Method not allowed', 405, 'not_found');
        }

        switch ($path) {
            case '/api/settings/version':
                return Response::json(['version' => $this->appVersion()]);

            case '/api/settings/api-key':
                return Response::json(['apiKey' => Auth::unifiedKey($this->db)]);

            case '/api/premium':
                return $this->premium();

            case '/api/keys':
                return Response::json($this->keys());

            case '/api/analytics/summary':
                return Response::json($this->analyticsSummary((string) ($req->query('range') ?? '7d')));

            case '/api/fallback':
                return $this->fallback($req);

            case '/api/fallback/token-usage':
                return Response::json($this->tokenUsage());

            case '/api/fallback/routing':
                return Response::json($this->routing());

            case '/api/fallback/rate-limit-usage':
                return Response::json($this->rateLimitUsage());

            case '/api/fallback/penalty-inspector':
                return Response::json($this->penaltyInspector());

            case '/api/profiles':
                $rows = $this->db->prepare(
                    'SELECT ' . self::PROFILE_COLUMNS . ' FROM profiles
                     ORDER BY (CASE WHEN type = \'default\' THEN 1 ELSE 0 END) DESC,
                              is_favorite DESC, sort_order ASC, id ASC'
                )->all();
                return Response::json($rows);

            case '/api/profiles/active':
                return Response::json(['activeProfileId' => $this->storedProfileId()]);
        }

        return Response::error('Not found', 404, 'not_found');
    }

    // ── Settings / premium ────────────────────────────────────────────────

    private function appVersion(): ?string
    {
        $env = getenv('FREEAPI_VERSION');
        if ($env !== false && trim($env) !== '') {
            return trim($env);
        }
        // Same precedence as server/src/lib/app-version.ts: walk up looking for
        // desktop/package.json, which carries the released app version.
        $dir = dirname(__DIR__, 3);
        for ($i = 0; $i < 6; $i++) {
            $file = $dir . '/desktop/package.json';
            if (is_file($file)) {
                $raw = @file_get_contents($file);
                if ($raw !== false) {
                    $parsed = json_decode($raw, true);
                    if (is_array($parsed) && isset($parsed['version']) && is_string($parsed['version']) && trim($parsed['version']) !== '') {
                        return trim($parsed['version']);
                    }
                }
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        return null;
    }

    private function premium(): Response
    {
        $root = $this->setting('premium_key');
        $masked = $root !== null && $root !== '' ? '••••••' . substr($root, -4) : null;
        return Response::json([
            'hasKey' => $root !== null && $root !== '',
            'maskedKey' => $masked,
            'license' => null,
            'catalog' => [
                'baseUrl' => '',
                'appliedVersion' => null,
                'appliedTier' => null,
                'lastSyncMs' => null,
                'lastError' => null,
            ],
            'siteUrl' => '',
        ]);
    }

    // ── Keys ──────────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    private function keys(): array
    {
        $rows = $this->db->prepare('SELECT * FROM api_keys ORDER BY created_at DESC')->all();

        // Models attached to custom endpoints, grouped by endpoint (base_url),
        // so several credentials of one relay share its model list.
        $customModels = [];
        foreach ([
            "SELECT key_id, id, 'chat' AS kind, model_id, display_name, NULL AS family FROM models WHERE platform = 'custom' AND key_id IS NOT NULL",
            "SELECT key_id, id, 'embedding' AS kind, model_id, display_name, family FROM embedding_models WHERE platform = 'custom' AND key_id IS NOT NULL",
            "SELECT key_id, id, modality AS kind, model_id, display_name, NULL AS family FROM media_models WHERE platform = 'custom' AND key_id IS NOT NULL",
        ] as $sql) {
            try {
                foreach ($this->db->query($sql) as $r) {
                    $customModels[] = $r;
                }
            } catch (\Throwable) {
                // A trimmed schema that lacks one of the optional catalogs must
                // not break the key list.
            }
        }

        $endpointOfKey = [];
        foreach ($rows as $row) {
            if (($row['platform'] ?? '') === 'custom' && (string) ($row['base_url'] ?? '') !== '') {
                $endpointOfKey[(int) $row['id']] = (string) $row['base_url'];
            }
        }
        $endpointOf = static fn (int $id): string => $endpointOfKey[$id] ?? ('key:' . $id);

        $modelsByEndpoint = [];
        foreach ($customModels as $m) {
            $keyId = $m['key_id'] === null ? null : (int) $m['key_id'];
            if ($keyId === null) {
                continue;
            }
            $modelsByEndpoint[$endpointOf($keyId)][] = [
                'id' => $m['id'] === null ? null : (int) $m['id'],
                'kind' => (string) $m['kind'],
                'modelId' => (string) $m['model_id'],
                'displayName' => (string) $m['display_name'],
                'family' => $m['family'] ?? null,
            ];
        }
        $kindOrder = ['chat' => 0, 'embedding' => 1, 'image' => 2, 'audio' => 3];
        foreach ($modelsByEndpoint as &$list) {
            usort($list, static function (array $a, array $b) use ($kindOrder): int {
                $ka = $kindOrder[$a['kind']] ?? 99;
                $kb = $kindOrder[$b['kind']] ?? 99;
                return $ka <=> $kb ?: strcmp((string) $a['displayName'], (string) $b['displayName']);
            });
        }
        unset($list);

        $cooldownsByKey = $this->activeCooldownsForKeys(array_map(static fn ($r) => (int) $r['id'], $rows));

        $out = [];
        foreach ($rows as $row) {
            $realKey = Crypto::decryptRow($row);
            $masked = $realKey === null ? '[decrypt failed]' : Crypto::maskKey($realKey);
            $keyId = (int) $row['id'];
            $platform = (string) $row['platform'];
            $baseUrl = $row['base_url'] ?? null;

            $scope = $this->parseModelScope($row['model_scope_json'] ?? null);
            $exportable = $platform === 'custom'
                ? ((string) ($baseUrl ?? '') !== '')
                : ($realKey !== null && trim($realKey) !== '' && $realKey !== 'no-key');

            $out[] = [
                'id' => $keyId,
                'platform' => $platform,
                'label' => (string) ($row['label'] ?? ''),
                'maskedKey' => $masked,
                'baseUrl' => ($baseUrl === null || $baseUrl === '') ? null : (string) $baseUrl,
                'status' => (string) $row['status'],
                'enabled' => (int) $row['enabled'] === 1,
                'keyless' => Registry::isKeyless($platform),
                'exportable' => $exportable,
                'createdAt' => $row['created_at'] ?? null,
                'lastCheckedAt' => $row['last_checked_at'] ?? null,
                'lastHealthError' => $row['last_health_error'] ?? null,
                'modelScope' => $scope,
                'models' => $platform === 'custom' ? ($modelsByEndpoint[$endpointOf($keyId)] ?? []) : null,
                'cooldowns' => array_map(static fn (array $c): array => [
                    'modelId' => $c['modelId'],
                    'expiresAtMs' => $c['expiresAtMs'],
                    'remainingMs' => $c['remainingMs'],
                ], $cooldownsByKey[$keyId] ?? []),
            ];
        }
        return $out;
    }

    /** @return array<int,list<array{modelId:string,expiresAtMs:int,remainingMs:int}>> */
    private function activeCooldownsForKeys(array $keyIds): array
    {
        $keyIds = array_values(array_unique(array_filter($keyIds, static fn ($id) => is_int($id) && $id > 0)));
        if (count($keyIds) === 0) {
            return [];
        }
        $now = Support::nowMs();
        $placeholders = implode(', ', array_fill(0, count($keyIds), '?'));
        $rows = $this->db->prepare(
            "SELECT platform, model_id, key_id, expires_at_ms
               FROM rate_limit_cooldowns
              WHERE expires_at_ms > ? AND key_id IN ($placeholders)
              ORDER BY expires_at_ms ASC"
        )->all($now, ...$keyIds);

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['key_id']][] = [
                'modelId' => (string) $row['model_id'],
                'expiresAtMs' => (int) $row['expires_at_ms'],
                'remainingMs' => max(0, (int) $row['expires_at_ms'] - $now),
            ];
        }
        return $grouped;
    }

    // ── Analytics ─────────────────────────────────────────────────────────

    private function analyticsSummary(string $range): array
    {
        $since = match ($range) {
            '24h' => "datetime('now', '-1 day')",
            '30d' => "datetime('now', '-30 days')",
            default => "datetime('now', '-7 days')",
        };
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
        $successRate = $totalRequests > 0 ? ($successes / $totalRequests) * 100 : 0;
        $savings = ($input / 1_000_000) * 3 + ($output / 1_000_000) * 15;

        return [
            'totalRequests' => $totalRequests,
            'successRate' => round($successRate, 1),
            'avgLatencyMs' => (int) round((float) ($stats['avg_latency_ms'] ?? 0)),
            'totalTokens' => $input + $output,
            'estimatedSavings' => round($savings, 2),
        ];
    }

    // ── Fallback chain ────────────────────────────────────────────────────

    private function fallback(Request $req): Response
    {
        $requested = Support::firstParam($req->query, 'profile');
        if ($requested !== null) {
            $profileId = (int) $requested;
            if ($profileId <= 0 || !$this->db->prepare('SELECT 1 FROM profiles WHERE id = ?')->get($profileId)) {
                return Response::error('no such profile: ' . $requested, 404, 'not_found');
            }
        } else {
            $profileId = $this->activeProfileId();
        }

        if ($profileId !== null) {
            $rows = $this->db->prepare(
                'SELECT m.id AS model_db_id, pm.priority AS chain_priority, pm.enabled AS chain_enabled,
                        fc.priority AS catalog_priority,
                        m.platform, m.model_id, m.display_name, m.intelligence_rank,
                        m.speed_rank, m.size_label, m.rpm_limit, m.rpd_limit,
                        m.monthly_token_budget
                   FROM models m
                   LEFT JOIN profile_models pm ON pm.profile_id = ? AND pm.model_db_id = m.id
                   LEFT JOIN fallback_config fc ON fc.model_db_id = m.id
                  WHERE m.enabled = 1'
            )->all($profileId);
            $rows = $this->orderProfileRows($rows);
        } else {
            $rows = $this->db->prepare(
                'SELECT fc.model_db_id, fc.priority, fc.enabled,
                        m.platform, m.model_id, m.display_name, m.intelligence_rank,
                        m.speed_rank, m.size_label, m.rpm_limit, m.rpd_limit,
                        m.monthly_token_budget
                   FROM fallback_config fc
                   JOIN models m ON m.id = fc.model_db_id
                  ORDER BY fc.priority ASC'
            )->all();
        }

        $keyCounts = [];
        foreach ($this->db->prepare(
            "SELECT platform, COUNT(*) AS count FROM api_keys
              WHERE enabled = 1 AND status IN ('healthy', 'unknown') GROUP BY platform"
        )->all() as $k) {
            $keyCounts[(string) $k['platform']] = (int) $k['count'];
        }

        $penalties = $this->cooldownPenalties();

        $out = [];
        foreach ($rows as $r) {
            $platform = (string) $r['platform'];
            $modelKey = $platform . ':' . (string) $r['model_id'];
            $penalty = $penalties[$modelKey] ?? ['value' => 0, 'hits' => 0];
            $priority = (int) $r['priority'];
            $out[] = [
                'modelDbId' => (int) $r['model_db_id'],
                'priority' => $priority,
                'effectivePriority' => $priority + $penalty['value'],
                'penalty' => $penalty['value'],
                'rateLimitHits' => $penalty['hits'],
                'enabled' => (int) $r['enabled'] === 1,
                'platform' => $platform,
                'modelId' => (string) $r['model_id'],
                'displayName' => (string) $r['display_name'],
                'intelligenceRank' => (int) $r['intelligence_rank'],
                'speedRank' => (int) $r['speed_rank'],
                'sizeLabel' => (string) $r['size_label'],
                'rpmLimit' => $r['rpm_limit'] === null ? null : (int) $r['rpm_limit'],
                'rpdLimit' => $r['rpd_limit'] === null ? null : (int) $r['rpd_limit'],
                'monthlyTokenBudget' => (string) $r['monthly_token_budget'],
                'monthlyTokenBudgetTokens' => Support::parseBudget((string) $r['monthly_token_budget']),
                'keyCount' => $keyCounts[$platform] ?? 0,
            ];
        }
        return Response::json($out);
    }

    /** @param list<array<string,mixed>> $rows */
    private function orderProfileRows(array $rows): array
    {
        $inChain = [];
        $rest = [];
        foreach ($rows as $r) {
            if ($r['chain_priority'] !== null) {
                $inChain[] = $r;
            } else {
                $rest[] = $r;
            }
        }
        usort($inChain, static fn (array $a, array $b): int =>
            ((int) $a['chain_priority'] <=> (int) $b['chain_priority'])
            ?: ((int) $a['model_db_id'] <=> (int) $b['model_db_id'])
        );
        usort($rest, static function (array $a, array $b): int {
            $ap = $a['catalog_priority'] ?? PHP_INT_MAX;
            $bp = $b['catalog_priority'] ?? PHP_INT_MAX;
            return ((int) $ap <=> (int) $bp) ?: ((int) $a['model_db_id'] <=> (int) $b['model_db_id']);
        });

        $maxStored = count($inChain) > 0 ? (int) $inChain[count($inChain) - 1]['chain_priority'] : 0;
        $out = [];
        foreach ($inChain as $r) {
            $r['priority'] = (int) $r['chain_priority'];
            $r['enabled'] = $r['chain_enabled'];
            $out[] = $r;
        }
        foreach ($rest as $i => $r) {
            $r['priority'] = $maxStored + 1 + $i;
            $r['enabled'] = 0;
            $out[] = $r;
        }
        return $out;
    }

    /** @return array<string,array{value:int,hits:int}> keyed platform:model_id */
    private function cooldownPenalties(): array
    {
        $now = Support::nowMs();
        $rows = $this->db->prepare(
            'SELECT platform, model_id, COUNT(*) AS hits
               FROM rate_limit_cooldowns
              WHERE expires_at_ms > ?
              GROUP BY platform, model_id'
        )->all($now);

        $out = [];
        foreach ($rows as $r) {
            // The PHP router benches a model by +10 while any key is cooling
            // down, so the dashboard's effective priority reflects that.
            $out[$r['platform'] . ':' . $r['model_id']] = [
                'value' => 10,
                'hits' => (int) $r['hits'],
            ];
        }
        return $out;
    }

    private function tokenUsage(): array
    {
        $firstOfMonth = gmdate('Y-m-d H:i:s', strtotime(gmdate('Y-m-01 00:00:00')));
        $usage = $this->db->prepare(
            'SELECT m.display_name, m.model_id, m.platform, m.monthly_token_budget,
                    COALESCE(SUM(r.input_tokens + r.output_tokens), 0) AS used
               FROM models m
               LEFT JOIN api_keys k ON k.platform = m.platform AND k.enabled = 1
               LEFT JOIN requests r ON r.model_id = m.model_id AND r.platform = m.platform
                    AND r.created_at >= ?
              WHERE m.enabled = 1
              GROUP BY m.id
              ORDER BY m.intelligence_rank ASC'
        )->all($firstOfMonth);

        $totalBudget = 0;
        $totalUsed = 0;
        $models = [];
        foreach ($usage as $m) {
            $budget = Support::parseBudget((string) $m['monthly_token_budget']);
            $totalBudget += $budget;
            $totalUsed += (int) ($m['used'] ?? 0);
            $models[] = [
                'displayName' => (string) $m['display_name'],
                'modelId' => (string) $m['model_id'],
                'platform' => (string) $m['platform'],
                'budget' => $budget,
            ];
        }
        return ['totalBudget' => $totalBudget, 'totalUsed' => $totalUsed, 'models' => $models];
    }

    // ── Routing scores ────────────────────────────────────────────────────

    private function routing(): array
    {
        $strategy = $this->routingStrategy();
        $profileId = $this->activeProfileId();
        $chain = $profileId !== null
            ? $this->db->prepare(
                'SELECT m.id AS model_db_id, COALESCE(c.priority, 0) AS priority, COALESCE(c.enabled, 0) AS enabled,
                        m.platform, m.model_id, m.display_name, m.intelligence_rank,
                        m.size_label, m.monthly_token_budget,
                        m.rpm_limit, m.rpd_limit, m.tpm_limit, m.tpd_limit,
                        m.supports_vision, m.supports_tools, m.context_window, m.key_id, m.endpoint_scope
                   FROM models m
                   LEFT JOIN (SELECT model_db_id, priority, enabled FROM profile_models WHERE profile_id = ?) c
                          ON c.model_db_id = m.id
                  WHERE m.enabled = 1
                  ORDER BY c.priority ASC'
            )->all($profileId)
            : $this->db->prepare(
                'SELECT m.id AS model_db_id, COALESCE(c.priority, 0) AS priority, COALESCE(c.enabled, 0) AS enabled,
                        m.platform, m.model_id, m.display_name, m.intelligence_rank,
                        m.size_label, m.monthly_token_budget,
                        m.rpm_limit, m.rpd_limit, m.tpm_limit, m.tpd_limit,
                        m.supports_vision, m.supports_tools, m.context_window, m.key_id, m.endpoint_scope
                   FROM models m
                   LEFT JOIN (SELECT model_db_id, priority, enabled FROM fallback_config) c
                          ON c.model_db_id = m.id
                  WHERE m.enabled = 1
                  ORDER BY c.priority ASC'
            )->all();

        $weights = $this->weightsFor($strategy) ?? self::BANDIT_PRESETS['balanced'];
        $active = $this->weightsWithPeak($strategy);

        $composites = [];
        foreach ($chain as $e) {
            $composites[] = $this->intelligenceComposite((string) $e['size_label'], (int) $e['intelligence_rank']);
        }
        $intelMin = count($composites) > 0 ? min($composites) : 0.0;
        $intelMax = count($composites) > 0 ? max($composites) : 0.0;

        $keyCounts = [];
        foreach ($this->db->prepare(
            "SELECT platform, COUNT(*) AS count FROM api_keys
              WHERE enabled = 1 AND status IN ('healthy', 'unknown') GROUP BY platform"
        )->all() as $k) {
            $keyCounts[(string) $k['platform']] = (int) $k['count'];
        }

        $now = Support::nowMs();
        $stats = $this->modelStats($now);
        $snapshot = $this->windowUsageSnapshot($now);
        $headroomCfg = $this->headroomThresholds();
        $penalties = $this->cooldownPenalties();

        $scores = [];
        foreach ($chain as $entry) {
            $platform = (string) $entry['platform'];
            $modelId = (string) $entry['model_id'];
            $stat = $stats[$platform . ':' . $modelId] ?? null;
            $successes = (float) ($stat['successes'] ?? 0);
            $failures = (float) ($stat['failures'] ?? 0);
            $reliability = ($successes + 1) / ($successes + $failures + 2);

            $speed = $this->speedScore((float) ($stat['tokPerSec'] ?? 0), $stat['avgTtfbMs'] ?? null);
            $intelligence = $intelMax <= $intelMin
                ? 1.0
                : ($this->intelligenceComposite((string) $entry['size_label'], (int) $entry['intelligence_rank']) - $intelMin) / ($intelMax - $intelMin);

            $budget = Support::parseBudget((string) $entry['monthly_token_budget'])
                * max(1, $keyCounts[$platform] ?? 1);
            $monthlyHeadroom = $this->headroomFactor((float) ($stat['monthlyUsedTokens'] ?? 0), (float) $budget, $headroomCfg);
            $windowHeadroom = $this->rateWindowHeadroomFactor(
                $this->modelWindowUsedFraction(
                    $platform,
                    $modelId,
                    $entry['key_id'] === null ? null : (int) $entry['key_id'],
                    [
                        'rpm' => $entry['rpm_limit'] === null ? null : (int) $entry['rpm_limit'],
                        'rpd' => $entry['rpd_limit'] === null ? null : (int) $entry['rpd_limit'],
                        'tpm' => $entry['tpm_limit'] === null ? null : (int) $entry['tpm_limit'],
                        'tpd' => $entry['tpd_limit'] === null ? null : (int) $entry['tpd_limit'],
                    ],
                    $snapshot
                ),
                $headroomCfg
            );
            $headroom = min($monthlyHeadroom, $windowHeadroom);

            $penalty = $penalties[$platform . ':' . $modelId] ?? ['value' => 0];
            $rl = $this->rateLimitFactor((float) $penalty['value']);
            $score = $this->combineScore($reliability, $speed, $intelligence, $headroom, $rl, $weights);

            $scores[] = [
                'modelDbId' => (int) $entry['model_db_id'],
                'platform' => $platform,
                'modelId' => $modelId,
                'displayName' => (string) $entry['display_name'],
                'enabled' => (int) $entry['enabled'] === 1,
                'reliability' => $reliability,
                'speed' => $speed,
                'intelligence' => $intelligence,
                'headroom' => $headroom,
                'rateLimit' => $rl,
                'score' => $score,
                'totalRequests' => (int) round($successes + $failures),
            ];
        }
        usort($scores, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return [
            'strategy' => $strategy,
            'keySelectionStrategy' => $this->keySelectionStrategy(),
            'weights' => $active['weights'],
            'customWeights' => $this->customWeights(),
            'exploreEnabled' => $this->setting('routing_explore_enabled') === '1',
            'peakAdjusted' => $active['adjusted'],
            'peakHours' => $this->peakHoursConfig(),
            'cooldownCeilingMs' => $this->cooldownCeilingMs(),
            'scores' => $scores,
        ];
    }

    private function routingStrategy(): string
    {
        $raw = $this->setting('routing_strategy');
        return $raw !== null && in_array($raw, self::ROUTING_STRATEGIES, true)
            ? $raw
            : 'balanced';
    }

    private function keySelectionStrategy(): string
    {
        $raw = $this->setting('key_selection_strategy');
        return in_array($raw, ['auto', 'least-remaining'], true) ? $raw : 'auto';
    }

    private function customWeights(): array
    {
        $raw = $this->setting('routing_custom_weights');
        if ($raw !== null && $raw !== '') {
            $w = json_decode($raw, true);
            if (is_array($w)
                && isset($w['reliability'], $w['speed'], $w['intelligence'])
                && is_numeric($w['reliability']) && is_numeric($w['speed']) && is_numeric($w['intelligence'])
                && $w['reliability'] >= 0 && $w['speed'] >= 0 && $w['intelligence'] >= 0
                && ($w['reliability'] + $w['speed'] + $w['intelligence']) > 0
            ) {
                return [
                    'reliability' => (float) $w['reliability'],
                    'speed' => (float) $w['speed'],
                    'intelligence' => (float) $w['intelligence'],
                ];
            }
        }
        return self::BANDIT_PRESETS['balanced'];
    }

    /** @return array{weights:?array,adjusted:bool} */
    private function weightsWithPeak(string $strategy): array
    {
        if ($strategy === 'priority') {
            return ['weights' => null, 'adjusted' => false];
        }
        if ($strategy === 'custom') {
            return ['weights' => $this->customWeights(), 'adjusted' => false];
        }
        if ($strategy === 'decision') {
            return $this->weightsWithPeak('balanced');
        }
        $base = self::BANDIT_PRESETS[$strategy] ?? self::BANDIT_PRESETS['balanced'];
        $config = $this->peakHoursConfig();
        if (in_array($strategy, ['fastest', 'reliable'], true) || !$this->isPeakHours($config)) {
            return ['weights' => $base, 'adjusted' => false];
        }
        $shift = $base['speed'] * 0.6;
        if ($shift <= 0) {
            return ['weights' => $base, 'adjusted' => false];
        }
        return [
            'weights' => [
                'reliability' => $base['reliability'] + $shift,
                'speed' => $base['speed'] - $shift,
                'intelligence' => $base['intelligence'],
            ],
            'adjusted' => true,
        ];
    }

    private function weightsFor(string $strategy): ?array
    {
        return $this->weightsWithPeak($strategy)['weights'];
    }

    /** @return array{enabled:bool,startHour:int,endHour:int,timezone:string} */
    private function peakHoursConfig(): array
    {
        $start = (int) ($this->setting('routing_peak_start_hour') ?? '18');
        $end = (int) ($this->setting('routing_peak_end_hour') ?? '6');
        $tz = $this->setting('routing_peak_timezone') ?? 'UTC';
        if ($start < 0 || $start > 23) {
            $start = 18;
        }
        if ($end < 0 || $end > 23) {
            $end = 6;
        }
        if (!$this->isValidTimezone($tz)) {
            $tz = 'UTC';
        }
        return [
            'enabled' => $this->setting('routing_peak_hours_adjust') === '1',
            'startHour' => $start,
            'endHour' => $end,
            'timezone' => $tz,
        ];
    }

    private function isValidTimezone(string $tz): bool
    {
        try {
            new \DateTimeZone($tz);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function isPeakHours(array $config): bool
    {
        if (!$config['enabled'] || $config['startHour'] === $config['endHour']) {
            return false;
        }
        try {
            $now = new \DateTimeImmutable('now', new \DateTimeZone($config['timezone']));
        } catch (\Throwable) {
            return false;
        }
        $h = (int) $now->format('G');
        return $config['startHour'] < $config['endHour']
            ? $h >= $config['startHour'] && $h < $config['endHour']
            : $h >= $config['startHour'] || $h < $config['endHour'];
    }

    private function cooldownCeilingMs(): ?int
    {
        $raw = $this->setting('routing_cooldown_ceiling_ms');
        if ($raw === null || trim($raw) === '' || !ctype_digit(trim($raw))) {
            return null;
        }
        $n = (int) $raw;
        return ($n >= self::RATE_LIMIT_MINUTE_MS && $n <= self::RATE_LIMIT_DAY_MS) ? $n : null;
    }

    /** @return array{rampStart:?float,floor:?float} */
    private function headroomThresholds(): array
    {
        $read = function (string $key): ?float {
            $raw = $this->setting($key);
            if ($raw === null || trim($raw) === '' || !is_numeric($raw)) {
                return null;
            }
            $n = (float) $raw;
            return ($n >= 0 && $n <= 1) ? $n : null;
        };
        return [
            'rampStart' => $read('routing_headroom_ramp_start'),
            'floor' => $read('routing_headroom_floor'),
        ];
    }

    /**
     * Decay-weighted per-model request stats over the last 7 days.
     *
     * @return array<string,array{successes:float,failures:float,tokPerSec:float,avgTtfbMs:?float,monthlyUsedTokens:int}>
     */
    private function modelStats(int $nowMs): array
    {
        $since = gmdate('Y-m-d H:i:s', (int) floor(($nowMs - self::STATS_WINDOW_MS) / 1000));
        $markers = ['timeout', 'stalled', 'etimedout', 'aborted'];
        $timeoutSql = implode(' OR ', array_map(
            static fn (string $m): string => "lower(coalesce(error, '')) LIKE '%" . $m . "%'",
            $markers
        ));

        $buckets = $this->db->prepare(
            "SELECT platform, model_id, key_id,
                    CAST((julianday('now') - julianday(created_at)) AS INTEGER) AS age_days,
                    COUNT(*) AS total,
                    SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS successes,
                    SUM(CASE WHEN status = 'success' THEN output_tokens ELSE 0 END) AS succ_out,
                    SUM(CASE WHEN status = 'success' THEN latency_ms ELSE 0 END) AS succ_lat,
                    SUM(CASE WHEN status = 'success' AND ttfb_ms IS NOT NULL THEN ttfb_ms ELSE 0 END) AS succ_ttfb_sum,
                    SUM(CASE WHEN status = 'success' AND ttfb_ms IS NOT NULL THEN 1 ELSE 0 END) AS succ_ttfb_cnt,
                    SUM(CASE WHEN status != 'success' AND ($timeoutSql) THEN 1 ELSE 0 END) AS timeouts,
                    SUM(CASE WHEN status != 'success' AND ($timeoutSql)
                             THEN MIN(MAX(latency_ms, 0), 120000) ELSE 0 END) AS timeout_lat
               FROM requests
              WHERE created_at >= ? AND status <> 'canceled'
              GROUP BY platform, model_id, key_id, age_days"
        )->all($since);

        $acc = [];
        foreach ($buckets as $b) {
            $key = $b['platform'] . ':' . $b['model_id'];
            $age = max(0, (int) $b['age_days']);
            $w = 0.5 ** ($age / self::HALF_LIFE_DAYS);
            $a = $acc[$key] ?? ['wSucc' => 0.0, 'wFail' => 0.0, 'wOut' => 0.0, 'wLat' => 0.0, 'wTtfbSum' => 0.0, 'wTtfbCnt' => 0.0];
            $a['wSucc'] += $w * (int) $b['successes'];
            $a['wFail'] += $w * ((int) $b['total'] - (int) $b['successes']);
            $a['wOut'] += $w * (int) $b['succ_out'];
            $a['wLat'] += $w * ((int) $b['succ_lat'] + (int) $b['timeout_lat']);
            $a['wTtfbSum'] += $w * ((int) $b['succ_ttfb_sum'] + (int) $b['timeout_lat']);
            $a['wTtfbCnt'] += $w * ((int) $b['succ_ttfb_cnt'] + (int) $b['timeouts']);
            $acc[$key] = $a;
        }

        $usageMap = [];
        foreach ($this->db->prepare(
            "SELECT platform, model_id, COALESCE(SUM(input_tokens + output_tokens), 0) AS used
               FROM requests
              WHERE created_at >= datetime('now', 'start of month') AND request_type = 'chat'
              GROUP BY platform, model_id"
        )->all() as $u) {
            $usageMap[$u['platform'] . ':' . $u['model_id']] = (int) $u['used'];
        }

        $out = [];
        foreach ($acc as $key => $a) {
            $out[$key] = [
                'successes' => $a['wSucc'],
                'failures' => $a['wFail'],
                'tokPerSec' => $a['wLat'] > 0 ? ($a['wOut'] * 1000) / $a['wLat'] : 0.0,
                'avgTtfbMs' => $a['wTtfbCnt'] > 0 ? $a['wTtfbSum'] / $a['wTtfbCnt'] : null,
                'monthlyUsedTokens' => $usageMap[$key] ?? 0,
            ];
        }
        foreach ($usageMap as $key => $used) {
            if (!isset($out[$key])) {
                $out[$key] = [
                    'successes' => 0.0,
                    'failures' => 0.0,
                    'tokPerSec' => 0.0,
                    'avgTtfbMs' => null,
                    'monthlyUsedTokens' => $used,
                ];
            }
        }
        return $out;
    }

    private function speedScore(float $tokPerSec, ?float $ttfbMs): float
    {
        if ($tokPerSec <= 0 && $ttfbMs === null) {
            return self::SPEED_PRIOR;
        }
        $tp = $tokPerSec <= 0 ? 0.0 : 1 - exp(-$tokPerSec / self::SPEED_SCALE_TOK_S);
        if ($ttfbMs === null) {
            return $tp;
        }
        $ttfb = $ttfbMs <= self::TTFB_BEST_MS
            ? 1.0
            : ($ttfbMs >= self::TTFB_WORST_MS
                ? 0.0
                : 1 - ($ttfbMs - self::TTFB_BEST_MS) / (self::TTFB_WORST_MS - self::TTFB_BEST_MS));
        if ($tokPerSec <= 0) {
            return $ttfb;
        }
        return 0.6 * $tp + 0.4 * $ttfb;
    }

    private function intelligenceComposite(string $sizeLabel, int $rank): float
    {
        $tier = ['Frontier' => 4, 'Large' => 3, 'Medium' => 2, 'Small' => 1][$sizeLabel] ?? 0;
        return $tier * 1000 - sqrt(max(1, $rank)) * 31;
    }

    private function headroomFactor(float $used, float $budget, array $cfg): float
    {
        if ($budget <= 0) {
            return 1.0;
        }
        return $this->headroomRamp(1 - $used / $budget, $cfg);
    }

    private function rateWindowHeadroomFactor(?float $usedFraction, array $cfg): float
    {
        if ($usedFraction === null || !is_finite($usedFraction)) {
            return 1.0;
        }
        return $this->headroomRamp(1 - $usedFraction, $cfg);
    }

    private function headroomRamp(float $remainingRaw, array $cfg): float
    {
        $rampStart = $cfg['rampStart'] ?? self::HEADROOM_RAMP_START;
        $floor = $cfg['floor'] ?? self::HEADROOM_FLOOR;
        $remaining = max(0.0, min(1.0, $remainingRaw));
        if ($remaining >= $rampStart) {
            return 1.0;
        }
        return $floor + (1 - $floor) * ($remaining / $rampStart);
    }

    private function rateLimitFactor(float $penalty): float
    {
        $p = min(max(0.0, $penalty), self::MAX_PENALTY);
        return 1 - ($p / self::MAX_PENALTY) * self::RATE_LIMIT_MAX_DAMP;
    }

    private function combineScore(
        float $reliability,
        float $speed,
        float $intelligence,
        float $headroom,
        float $rateLimit,
        array $weights
    ): float {
        $wSum = $weights['reliability'] + $weights['speed'] + $weights['intelligence'];
        if ($wSum <= 0) {
            $wSum = 1.0;
        }
        $base = (
            $weights['reliability'] * $reliability
            + $weights['speed'] * $speed
            + $weights['intelligence'] * $intelligence
        ) / $wSum;
        return $base * $headroom * $rateLimit;
    }

    /** @return array{usage:array<string,array{rpm:int,rpd:int,tpm:int,tpd:int}>,keys:array<string,list<array>>,base:array<int,?string>}|null */
    private function windowUsageSnapshot(int $nowMs): ?array
    {
        // Daily windows: Google resets at midnight Pacific, every other provider
        // keeps a sliding 24h — the same split the Bun service enforces (#2166).
        [$googleDayStartMs, $otherDayStartMs] = $this->dailyWindowStarts($nowMs);
        $daySql = "created_at_ms > CASE WHEN platform = 'google' THEN ? ELSE ? END";

        $rows = $this->db->prepare(
            "SELECT platform, model_id, key_id,
                    SUM(CASE WHEN kind = 'request' AND created_at_ms > ? THEN 1 ELSE 0 END) AS rpm_used,
                    SUM(CASE WHEN kind = 'request' AND $daySql THEN 1 ELSE 0 END) AS rpd_used,
                    SUM(CASE WHEN kind = 'tokens' AND created_at_ms > ? THEN tokens ELSE 0 END) AS tpm_used,
                    SUM(CASE WHEN kind = 'tokens' AND $daySql THEN tokens ELSE 0 END) AS tpd_used
               FROM rate_limit_usage
              WHERE created_at_ms > ?
              GROUP BY platform, model_id, key_id"
        )->all(
            $nowMs - self::RATE_LIMIT_MINUTE_MS,
            $googleDayStartMs,
            $otherDayStartMs,
            $nowMs - self::RATE_LIMIT_MINUTE_MS,
            $googleDayStartMs,
            $otherDayStartMs,
            $nowMs - self::RATE_LIMIT_DAY_MS
        );

        $usage = [];
        foreach ($rows as $r) {
            $usage[$r['platform'] . "\0" . $r['model_id'] . "\0" . $r['key_id']] = [
                'rpm' => (int) $r['rpm_used'],
                'rpd' => (int) $r['rpd_used'],
                'tpm' => (int) $r['tpm_used'],
                'tpd' => (int) $r['tpd_used'],
            ];
        }

        $base = [];
        $keys = [];
        foreach ($this->db->prepare(
            'SELECT id, platform, base_url, model_scope_json, enabled, status FROM api_keys'
        )->all() as $k) {
            $base[(int) $k['id']] = $k['base_url'] === null ? null : (string) $k['base_url'];
            if ((int) $k['enabled'] !== 1 || !in_array($k['status'], ['healthy', 'unknown'], true)) {
                continue;
            }
            $keys[(string) $k['platform']][] = [
                'id' => (int) $k['id'],
                'baseUrl' => $k['base_url'] === null ? null : (string) $k['base_url'],
                'scope' => $this->parseModelScope($k['model_scope_json'] ?? null),
            ];
        }
        return ['usage' => $usage, 'keys' => $keys, 'base' => $base];
    }

    /** @return array{0:int,1:int} [google midnight Pacific, sliding 24h] in epoch ms */
    private function dailyWindowStarts(int $nowMs): array
    {
        try {
            $tz = new \DateTimeZone('America/Los_Angeles');
            $now = (new \DateTimeImmutable('@' . (int) floor($nowMs / 1000)))->setTimezone($tz);
            $googleStartMs = $now->setTime(0, 0, 0)->getTimestamp() * 1000;
        } catch (\Throwable) {
            $googleStartMs = $nowMs - self::RATE_LIMIT_DAY_MS;
        }
        return [$googleStartMs, $nowMs - self::RATE_LIMIT_DAY_MS];
    }

    private function modelWindowUsedFraction(string $platform, string $modelId, ?int $keyId, array $limits, ?array $snapshot): ?float
    {
        if ($limits['rpm'] === null && $limits['rpd'] === null && $limits['tpm'] === null && $limits['tpd'] === null) {
            return null;
        }
        if ($snapshot === null) {
            return null;
        }
        $pool = $snapshot['keys'][$platform] ?? [];
        if (count($pool) === 0) {
            return null;
        }
        $endpointBaseUrl = ($platform === 'custom' && $keyId !== null) ? ($snapshot['base'][$keyId] ?? null) : null;

        $best = null;
        foreach ($pool as $k) {
            if ($k['scope'] !== null && !in_array($modelId, $k['scope'], true)) {
                continue;
            }
            if ($platform === 'custom' && $keyId !== null) {
                if ($endpointBaseUrl === null ? $k['id'] !== $keyId : $k['baseUrl'] !== $endpointBaseUrl) {
                    continue;
                }
            }
            $usage = $snapshot['usage'][$platform . "\0" . $modelId . "\0" . $k['id']]
                ?? ['rpm' => 0, 'rpd' => 0, 'tpm' => 0, 'tpd' => 0];
            $pressure = 0.0;
            foreach (['rpm', 'rpd', 'tpm', 'tpd'] as $win) {
                $limit = $limits[$win];
                if ($limit !== null && $limit > 0) {
                    $pressure = max($pressure, $usage[$win] / $limit);
                }
            }
            if ($best === null || $pressure < $best) {
                $best = $pressure;
            }
            if ($best <= 0) {
                break;
            }
        }
        return $best === null ? null : min(1.0, $best);
    }

    // ── Rate-limit usage ──────────────────────────────────────────────────

    private function rateLimitUsage(): array
    {
        $now = Support::nowMs();
        $models = $this->db->prepare(
            'SELECT id AS model_db_id, platform, model_id, key_id, rpm_limit, rpd_limit, tpm_limit
               FROM models WHERE enabled = 1'
        )->all();

        $snapshot = $this->windowUsageSnapshot($now);
        $rows = [];
        foreach ($models as $m) {
            $platform = (string) $m['platform'];
            $modelId = (string) $m['model_id'];
            $keyId = $m['key_id'] === null ? null : (int) $m['key_id'];
            $limits = [
                'rpm' => $m['rpm_limit'] === null ? null : (int) $m['rpm_limit'],
                'rpd' => $m['rpd_limit'] === null ? null : (int) $m['rpd_limit'],
                'tpm' => $m['tpm_limit'] === null ? null : (int) $m['tpm_limit'],
            ];
            $best = $this->bestKeyUsage($platform, $modelId, $keyId, $limits, $snapshot);
            if ($best === null) {
                $rows[] = [
                    'modelDbId' => (int) $m['model_db_id'],
                    'platform' => $platform,
                    'modelId' => $modelId,
                    'rpm' => null,
                    'rpd' => null,
                    'tpm' => null,
                ];
                continue;
            }
            $rows[] = [
                'modelDbId' => (int) $m['model_db_id'],
                'platform' => $platform,
                'modelId' => $modelId,
                'rpm' => $limits['rpm'] !== null ? ['used' => $best['rpm'], 'limit' => $limits['rpm']] : null,
                'rpd' => $limits['rpd'] !== null ? ['used' => $best['rpd'], 'limit' => $limits['rpd']] : null,
                'tpm' => $limits['tpm'] !== null ? ['used' => $best['tpm'], 'limit' => $limits['tpm']] : null,
            ];
        }
        return ['generatedAtMs' => $now, 'rows' => $rows];
    }

    private function bestKeyUsage(string $platform, string $modelId, ?int $keyId, array $limits, ?array $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }
        $pool = $snapshot['keys'][$platform] ?? [];
        if (count($pool) === 0) {
            return null;
        }
        $endpointBaseUrl = ($platform === 'custom' && $keyId !== null) ? ($snapshot['base'][$keyId] ?? null) : null;

        $best = null;
        $bestPressure = INF;
        foreach ($pool as $k) {
            if ($k['scope'] !== null && !in_array($modelId, $k['scope'], true)) {
                continue;
            }
            if ($platform === 'custom' && $keyId !== null) {
                if ($endpointBaseUrl === null ? $k['id'] !== $keyId : $k['baseUrl'] !== $endpointBaseUrl) {
                    continue;
                }
            }
            $usage = $snapshot['usage'][$platform . "\0" . $modelId . "\0" . $k['id']]
                ?? ['rpm' => 0, 'rpd' => 0, 'tpm' => 0, 'tpd' => 0];
            $pressure = 0.0;
            foreach (['rpm', 'rpd', 'tpm'] as $win) {
                $limit = $limits[$win];
                if ($limit !== null && $limit > 0) {
                    $pressure = max($pressure, $usage[$win] / $limit);
                }
            }
            if ($pressure < $bestPressure) {
                $bestPressure = $pressure;
                $best = $usage;
            }
        }
        return $best;
    }

    // ── Penalty inspector ─────────────────────────────────────────────────

    private function penaltyInspector(): array
    {
        $now = Support::nowMs();
        $rows = [];

        // Penalty rows mirror the PHP router's cooldown-derived demotion.
        $penalties = $this->cooldownPenalties();
        if (count($penalties) > 0) {
            $pairs = [];
            $params = [];
            foreach ($penalties as $pair => $info) {
                [$platform, $modelId] = explode(':', $pair, 2);
                $pairs[] = '(platform = ? AND model_id = ?)';
                $params[] = $platform;
                $params[] = $modelId;
            }
            $models = $this->db->prepare(
                'SELECT m.id AS model_db_id, m.platform, m.model_id, m.display_name,
                        m.enabled AS model_enabled, fc.enabled AS fallback_enabled, fc.priority
                   FROM models m
                   LEFT JOIN fallback_config fc ON fc.model_db_id = m.id
                  WHERE ' . implode(' OR ', $pairs)
            )->all(...$params);
            foreach ($models as $m) {
                $key = $this->inspectorKey((int) $m['model_db_id'], (string) $m['platform'], (string) $m['model_id']);
                $row = $this->ensureInspectorRow($rows, $key, $m);
                $info = $penalties[$m['platform'] . ':' . $m['model_id']];
                $row['penalty'] = [
                    'hits' => $info['hits'],
                    'value' => $info['value'],
                    'rateLimitFactor' => $this->rateLimitFactor((float) $info['value']),
                ];
                $row['reasons'][] = 'penalty';
                $rows[$key] = $row;
            }
        }

        $cooldowns = $this->db->prepare(
            "SELECT c.platform, c.model_id, c.key_id, c.expires_at_ms,
                    m.id AS model_db_id, m.display_name, m.enabled AS model_enabled,
                    fc.enabled AS fallback_enabled, fc.priority,
                    ak.label AS key_label, ak.status AS key_status
               FROM rate_limit_cooldowns c
               LEFT JOIN models m ON m.platform = c.platform AND m.model_id = c.model_id
               LEFT JOIN fallback_config fc ON fc.model_db_id = m.id
               LEFT JOIN api_keys ak ON ak.id = c.key_id
              WHERE c.expires_at_ms > ?
              ORDER BY c.expires_at_ms ASC"
        )->all($now);
        foreach ($cooldowns as $c) {
            $key = $this->inspectorKey(
                $c['model_db_id'] === null ? null : (int) $c['model_db_id'],
                (string) $c['platform'],
                (string) $c['model_id']
            );
            $row = $this->ensureInspectorRow($rows, $key, $c);
            $row['cooldowns'][] = [
                'keyId' => (int) $c['key_id'],
                'keyLabel' => $c['key_label'] ?? null,
                'keyStatus' => $c['key_status'] ?? null,
                'expiresAtMs' => (int) $c['expires_at_ms'],
                'expiresInMs' => max(0, (int) $c['expires_at_ms'] - $now),
            ];
            $this->addReason($row, 'cooldown');
            $rows[$key] = $row;
        }

        $since = gmdate('Y-m-d H:i:s', (int) floor(($now - self::INSPECTOR_LOOKBACK_MINUTES * 60_000) / 1000));
        $errors = $this->db->prepare(
            "SELECT r.id, r.platform, r.model_id, r.key_id, r.error, r.latency_ms, r.created_at,
                    m.id AS model_db_id, m.display_name, m.enabled AS model_enabled,
                    fc.enabled AS fallback_enabled, fc.priority, ak.label AS key_label
               FROM requests r
               LEFT JOIN models m ON m.platform = r.platform AND m.model_id = r.model_id
               LEFT JOIN fallback_config fc ON fc.model_db_id = m.id
               LEFT JOIN api_keys ak ON ak.id = r.key_id
              WHERE r.status = 'error' AND r.created_at >= ?
              ORDER BY r.created_at DESC, r.id DESC
              LIMIT 250"
        )->all($since);
        foreach ($errors as $e) {
            $key = $this->inspectorKey(
                $e['model_db_id'] === null ? null : (int) $e['model_db_id'],
                (string) $e['platform'],
                (string) $e['model_id']
            );
            $row = $this->ensureInspectorRow($rows, $key, $e);
            $row['recentErrorCount']++;
            if (count($row['recentErrors']) < self::MAX_ERRORS_PER_MODEL) {
                $row['recentErrors'][] = [
                    'id' => (int) $e['id'],
                    'keyId' => $e['key_id'] === null ? null : (int) $e['key_id'],
                    'keyLabel' => $e['key_label'] ?? null,
                    'error' => ($e['error'] ?? null) !== null && $e['error'] !== '' ? (string) $e['error'] : 'Unknown upstream error',
                    'latencyMs' => (int) $e['latency_ms'],
                    'createdAt' => (string) $e['created_at'],
                ];
            }
            $this->addReason($row, 'recent_errors');
            $rows[$key] = $row;
        }

        $ordered = array_values($rows);
        usort($ordered, static function (array $a, array $b): int {
            return ($b['penalty']['value'] <=> $a['penalty']['value'])
                ?: (count($b['cooldowns']) <=> count($a['cooldowns']))
                ?: ($b['recentErrorCount'] <=> $a['recentErrorCount'])
                ?: (($a['priority'] ?? PHP_INT_MAX) <=> ($b['priority'] ?? PHP_INT_MAX))
                ?: strcmp($a['displayName'], $b['displayName']);
        });

        return [
            'generatedAtMs' => $now,
            'lookbackMinutes' => self::INSPECTOR_LOOKBACK_MINUTES,
            'rows' => $ordered,
        ];
    }

    private function inspectorKey(?int $modelDbId, string $platform, string $modelId): string
    {
        return $modelDbId !== null ? 'id:' . $modelDbId : 'model:' . $platform . ':' . $modelId;
    }

    /** @param array<string,array<string,mixed>> $rows */
    private function ensureInspectorRow(array &$rows, string $key, array $input): array
    {
        if (isset($rows[$key])) {
            return $rows[$key];
        }
        $platform = (string) $input['platform'];
        $modelId = (string) $input['model_id'];
        $display = $input['display_name'] ?? null;
        $enabled = $input['model_enabled'] ?? null;
        $fallback = $input['fallback_enabled'] ?? null;
        $priority = $input['priority'] ?? null;
        return [
            'modelDbId' => isset($input['model_db_id']) && $input['model_db_id'] !== null ? (int) $input['model_db_id'] : null,
            'platform' => $platform,
            'modelId' => $modelId,
            'displayName' => ($display === null || $display === '') ? $modelId : (string) $display,
            'enabled' => $enabled !== 0,
            'fallbackEnabled' => $fallback !== 0,
            'priority' => $priority === null ? null : (int) $priority,
            'penalty' => ['hits' => 0, 'value' => 0, 'rateLimitFactor' => 1.0],
            'cooldowns' => [],
            'recentErrors' => [],
            'recentErrorCount' => 0,
            'reasons' => [],
        ];
    }

    private function addReason(array &$row, string $reason): void
    {
        if (!in_array($reason, $row['reasons'], true)) {
            $row['reasons'][] = $reason;
        }
    }

    // ── Shared helpers ────────────────────────────────────────────────────

    private function setting(string $key): ?string
    {
        $row = $this->db->prepare('SELECT value FROM settings WHERE key = ?')->get($key);
        return $row ? (string) $row['value'] : null;
    }

    private function activeProfileId(): ?int
    {
        $id = $this->storedProfileId();
        if ($id === null) {
            return null;
        }
        return $this->db->prepare('SELECT 1 FROM profiles WHERE id = ?')->get($id) ? $id : null;
    }

    /** Raw `active_profile_id` setting, without the existence check. */
    private function storedProfileId(): ?int
    {
        $row = $this->db->prepare("SELECT value FROM settings WHERE key = 'active_profile_id'")->get();
        if (!$row || !preg_match('/^\d+$/', (string) $row['value'])) {
            return null;
        }
        return (int) $row['value'];
    }

    /** @return list<string>|null */
    private function parseModelScope(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $raw = json_decode($json, true);
        if (!is_array($raw)) {
            return null;
        }
        $ids = [];
        foreach ($raw as $v) {
            if (is_string($v) && $v !== '') {
                $ids[] = $v;
            }
        }
        return count($ids) > 0 ? $ids : null;
    }
}
