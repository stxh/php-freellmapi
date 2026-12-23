<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * Fallback-chain writes and the quota outlook — the parts of
 * server/src/routes/bun/fallback.ts the read-only AdminRoutes module does not
 * cover.
 *
 *   PUT    /api/fallback                     reorder / toggle the active chain
 *   POST   /api/fallback/sort/:preset        sort the chain by a preset
 *   PUT    /api/fallback/routing             strategy, weights, peak hours, ceiling
 *   DELETE /api/fallback/penalty-inspector   clear every penalty / cooldown
 *   GET    /api/fallback/quota-forecast      per-pool remaining quota + forecast
 *
 * Every other /api/fallback path (the GET reads) is delegated to AdminRoutes so
 * the scoring code lives in one place.
 */
final class FallbackRoutes
{
    private const SORT_PRESETS = ['intelligence', 'speed', 'budget'];
    private const ROUTING_STRATEGIES = ['priority', 'balanced', 'smartest', 'fastest', 'reliable', 'custom', 'decision'];
    private const MIN_COOLDOWN_CEILING_MS = 60_000;
    private const MAX_COOLDOWN_CEILING_MS = 86_400_000;
    private const OBSERVATION_WINDOW_MINUTES = 60;
    private const MINIMUM_REQUESTS = 3;
    private const STALE_OBSERVATION_MINUTES = 30;
    private const LOW_BALANCE_PCT = 10.0;
    private const EXHAUSTING_SOON_MINUTES = 20.0;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        $path = $req->path;
        $method = $req->method;

        if ($path === '/api/fallback' && $method === 'PUT') {
            Auth::requireSession($this->db, $req);
            return $this->saveChain($req);
        }

        if (preg_match('#^/api/fallback/sort/([a-z]+)$#', $path, $m) === 1 && $method === 'POST') {
            Auth::requireSession($this->db, $req);
            return $this->sortChain($m[1]);
        }

        if ($path === '/api/fallback/routing' && $method === 'PUT') {
            Auth::requireSession($this->db, $req);
            return $this->saveRouting($req);
        }

        if ($path === '/api/fallback/penalty-inspector' && $method === 'DELETE') {
            Auth::requireSession($this->db, $req);
            return $this->clearPressure();
        }

        if ($path === '/api/fallback/quota-forecast' && $method === 'GET') {
            Auth::requireSession($this->db, $req);
            return Response::json($this->quotaForecast());
        }

        return (new AdminRoutes($this->db))->handle($req);
    }

    // ── Chain writes ──────────────────────────────────────────────────────

    /**
     * Resolve the chain a write targets: `?profile=` when given, else the active
     * profile, else null (the global fallback_config).
     *
     * @return array{id:?int,error:?Response}
     */
    private function resolveProfileId(Request $req): array
    {
        $requested = Support::firstParam($req->query, 'profile');
        if ($requested === null) {
            $active = $this->db->prepare("SELECT value FROM settings WHERE key = 'active_profile_id'")->get();
            $id = ($active && preg_match('/^\d+$/', (string) $active['value'])) ? (int) $active['value'] : null;
            if ($id !== null && !$this->db->prepare('SELECT 1 FROM profiles WHERE id = ?')->get($id)) {
                $id = null;
            }
            return ['id' => $id, 'error' => null];
        }
        $id = (int) $requested;
        if ($id <= 0 || !$this->db->prepare('SELECT 1 FROM profiles WHERE id = ?')->get($id)) {
            return ['id' => null, 'error' => Response::error('no such profile: ' . $requested, 404, 'not_found')];
        }
        return ['id' => $id, 'error' => null];
    }

    private function saveChain(Request $req): Response
    {
        $resolved = $this->resolveProfileId($req);
        if ($resolved['error'] !== null) {
            return $resolved['error'];
        }
        $profileId = $resolved['id'];

        $body = $req->jsonList();
        $entries = array_values(array_filter($body, static fn ($e): bool => is_array($e)));
        if (count($entries) !== count($body)) {
            return Response::error('Expected a JSON array of {modelDbId, priority, enabled}', 400);
        }

        try {
            $this->db->transaction(function () use ($entries, $profileId): void {
                if ($profileId !== null) {
                    // UPSERT: a hand-built chain has most models unnamed yet, and
                    // turning one ON is exactly the write that names it.
                    $upsert = $this->db->prepare(
                        'INSERT INTO profile_models (profile_id, model_db_id, priority, enabled)
                         VALUES (?, ?, ?, ?)
                         ON CONFLICT(profile_id, model_db_id)
                         DO UPDATE SET priority = excluded.priority, enabled = excluded.enabled'
                    );
                    foreach ($entries as $entry) {
                        $upsert->run(
                            $profileId,
                            (int) ($entry['modelDbId'] ?? 0),
                            (int) ($entry['priority'] ?? 0),
                            Support::bool($entry['enabled'] ?? false) ? 1 : 0
                        );
                    }
                    return;
                }
                $update = $this->db->prepare(
                    'UPDATE fallback_config SET priority = ?, enabled = ? WHERE model_db_id = ?'
                );
                foreach ($entries as $entry) {
                    $update->run(
                        (int) ($entry['priority'] ?? 0),
                        Support::bool($entry['enabled'] ?? false) ? 1 : 0,
                        (int) ($entry['modelDbId'] ?? 0)
                    );
                }
            });
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        return Response::json(['success' => true]);
    }

    private function sortChain(string $preset): Response
    {
        if (!in_array($preset, self::SORT_PRESETS, true)) {
            return Response::text('Invalid preset', 400);
        }

        $models = $this->db->prepare(
            'SELECT id, intelligence_rank, speed_rank, monthly_token_budget FROM models'
        )->all();

        usort($models, static function (array $a, array $b) use ($preset): int {
            switch ($preset) {
                case 'speed':
                    return (int) $a['speed_rank'] <=> (int) $b['speed_rank'];
                case 'budget':
                    $aBudget = Support::parseBudget((string) ($a['monthly_token_budget'] ?? ''));
                    $bBudget = Support::parseBudget((string) ($b['monthly_token_budget'] ?? ''));
                    return $bBudget <=> $aBudget;
                default:
                    return (int) $a['intelligence_rank'] <=> (int) $b['intelligence_rank'];
            }
        });

        $active = $this->db->prepare("SELECT value FROM settings WHERE key = 'active_profile_id'")->get();
        $profileId = ($active && preg_match('/^\d+$/', (string) $active['value'])) ? (int) $active['value'] : null;
        if ($profileId !== null && !$this->db->prepare('SELECT 1 FROM profiles WHERE id = ?')->get($profileId)) {
            $profileId = null;
        }

        $this->db->transaction(function () use ($models, $profileId): void {
            if ($profileId !== null) {
                // A preset sorts the whole catalog seen through the chain, so an
                // unnamed model gets its row written too — switched OFF, which is
                // how it was displayed. Sorting never enables anything.
                $upsert = $this->db->prepare(
                    'INSERT INTO profile_models (profile_id, model_db_id, priority, enabled)
                     VALUES (?, ?, ?, 0)
                     ON CONFLICT(profile_id, model_db_id) DO UPDATE SET priority = excluded.priority'
                );
                foreach ($models as $i => $model) {
                    $upsert->run($profileId, (int) $model['id'], $i + 1);
                }
                return;
            }
            $update = $this->db->prepare('UPDATE fallback_config SET priority = ? WHERE model_db_id = ?');
            foreach ($models as $i => $model) {
                $update->run($i + 1, (int) $model['id']);
            }
        });

        return Response::json(['success' => true]);
    }

    // ── Routing settings ──────────────────────────────────────────────────

    private function saveRouting(Request $req): Response
    {
        $body = $req->json();

        $strategy = $body['strategy'] ?? 'balanced';
        if (!is_string($strategy) || !in_array($strategy, self::ROUTING_STRATEGIES, true)) {
            return Response::error('strategy must be one of ' . implode(', ', self::ROUTING_STRATEGIES), 400);
        }

        if (array_key_exists('cooldownCeilingMs', $body) && $body['cooldownCeilingMs'] !== null) {
            $ceiling = $body['cooldownCeilingMs'];
            if (!is_int($ceiling) && !(is_float($ceiling) && floor($ceiling) === $ceiling)) {
                return Response::error('cooldownCeilingMs must be an integer, or null', 400);
            }
            $ceiling = (int) $ceiling;
            if ($ceiling < self::MIN_COOLDOWN_CEILING_MS) {
                return Response::error('cooldownCeilingMs must be at least ' . self::MIN_COOLDOWN_CEILING_MS . ' (1 minute)', 400);
            }
            if ($ceiling > self::MAX_COOLDOWN_CEILING_MS) {
                return Response::error('cooldownCeilingMs must be at most ' . self::MAX_COOLDOWN_CEILING_MS . ' (24 hours)', 400);
            }
        }

        if (array_key_exists('weights', $body) && $body['weights'] !== null) {
            $weights = $body['weights'];
            if (!is_array($weights)
                || !isset($weights['reliability'], $weights['speed'], $weights['intelligence'])
                || !is_numeric($weights['reliability']) || !is_numeric($weights['speed']) || !is_numeric($weights['intelligence'])
                || (float) $weights['reliability'] < 0 || (float) $weights['speed'] < 0 || (float) $weights['intelligence'] < 0
                || ((float) $weights['reliability'] + (float) $weights['speed'] + (float) $weights['intelligence']) <= 0
            ) {
                return Response::error('weights must be {reliability, speed, intelligence} with at least one positive value', 400);
            }
        }

        if (array_key_exists('keySelectionStrategy', $body)
            && !in_array($body['keySelectionStrategy'], ['auto', 'least-remaining'], true)
        ) {
            return Response::error('keySelectionStrategy must be "auto" or "least-remaining"', 400);
        }

        if (array_key_exists('peakHours', $body) && $body['peakHours'] !== null) {
            $peak = $body['peakHours'];
            if (!is_array($peak)) {
                return Response::error('peakHours must be an object', 400);
            }
            foreach (['startHour', 'endHour'] as $field) {
                if (array_key_exists($field, $peak)
                    && (!is_numeric($peak[$field]) || (int) $peak[$field] < 0 || (int) $peak[$field] > 23)
                ) {
                    return Response::error('peakHours.' . $field . ' must be an integer between 0 and 23', 400);
                }
            }
            if (array_key_exists('timezone', $peak) && is_string($peak['timezone'])) {
                try {
                    new \DateTimeZone($peak['timezone']);
                } catch (\Throwable) {
                    return Response::error('peakHours.timezone is not a valid timezone', 400);
                }
            }
        }

        $this->setSetting('routing_strategy', $strategy);
        if (array_key_exists('weights', $body) && $body['weights'] !== null) {
            $this->setSetting('routing_custom_weights', json_encode([
                'reliability' => (float) $body['weights']['reliability'],
                'speed' => (float) $body['weights']['speed'],
                'intelligence' => (float) $body['weights']['intelligence'],
            ], JSON_UNESCAPED_SLASHES) ?: '{}');
        }
        if (array_key_exists('keySelectionStrategy', $body)) {
            $this->setSetting('key_selection_strategy', (string) $body['keySelectionStrategy']);
        }
        if (array_key_exists('peakHours', $body) && is_array($body['peakHours'])) {
            $peak = $body['peakHours'];
            if (array_key_exists('enabled', $peak)) {
                $this->setSetting('routing_peak_hours_adjust', Support::bool($peak['enabled']) ? '1' : '0');
            }
            if (array_key_exists('startHour', $peak)) {
                $this->setSetting('routing_peak_start_hour', (string) (int) $peak['startHour']);
            }
            if (array_key_exists('endHour', $peak)) {
                $this->setSetting('routing_peak_end_hour', (string) (int) $peak['endHour']);
            }
            if (array_key_exists('timezone', $peak) && is_string($peak['timezone'])) {
                $this->setSetting('routing_peak_timezone', $peak['timezone']);
            }
        }
        if (array_key_exists('cooldownCeilingMs', $body)) {
            if ($body['cooldownCeilingMs'] === null) {
                $this->db->prepare("DELETE FROM settings WHERE key = 'routing_cooldown_ceiling_ms'")->run();
            } else {
                $this->setSetting('routing_cooldown_ceiling_ms', (string) (int) $body['cooldownCeilingMs']);
            }
        }

        // Answer with the same scoreboard the GET returns.
        $readReq = new Request('GET', $req->path, $req->query, '', [], $req->ip, $req->host);
        return (new AdminRoutes($this->db))->handle($readReq);
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        )->run($key, $value);
    }

    // ── Router pressure reset ─────────────────────────────────────────────

    /** Drop every cooldown and stale usage row so a stuck pool can route again. */
    private function clearPressure(): Response
    {
        $cooldowns = 0;
        $usage = 0;
        try {
            $cooldowns = $this->db->prepare('DELETE FROM rate_limit_cooldowns')->run()['changes'] ?? 0;
        } catch (\Throwable) {
        }
        try {
            $usage = $this->db->prepare('DELETE FROM rate_limit_usage')->run()['changes'] ?? 0;
        } catch (\Throwable) {
        }
        return Response::json([
            'success' => true,
            'clearedCooldowns' => $cooldowns,
            'clearedUsageRows' => $usage,
        ]);
    }

    // ── Quota outlook ─────────────────────────────────────────────────────

    /**
     * Per-provider-pool remaining quota and the projected exhaustion time.
     *
     * Limits come from `provider_quota_state` (what the provider last reported
     * through a rate-limit response); traffic comes from this instance's own
     * request log. A pool the provider never reported has no honest number to
     * show, so it is reported as unavailable rather than guessed at.
     *
     * @return array<string,mixed>
     */
    private function quotaForecast(): array
    {
        $nowMs = Support::nowMs();
        $generatedAt = gmdate('Y-m-d\TH:i:s\Z', (int) floor($nowMs / 1000));
        $windowStartMs = $nowMs - self::OBSERVATION_WINDOW_MINUTES * 60_000;

        // Requests per pool inside the observation window, from the request log.
        $traffic = [];
        try {
            $rows = $this->db->prepare(
                'SELECT platform, COUNT(*) AS count
                   FROM requests
                  WHERE created_at_ms > ? AND status = \'success\'
                  GROUP BY platform'
            )->all($windowStartMs);
            foreach ($rows as $r) {
                $traffic[(string) $r['platform']] = (int) $r['count'];
            }
        } catch (\Throwable) {
            // A schema without created_at_ms falls back to zero traffic.
        }

        $states = [];
        try {
            $states = $this->db->prepare(
                'SELECT platform, key_id, quota_pool_key, metric, limit_value, remaining_value,
                        reset_at, observed_at, confidence
                   FROM provider_quota_state
                  ORDER BY platform ASC, updated_at DESC'
            )->all();
        } catch (\Throwable) {
            $states = [];
        }

        $pools = [];
        if (count($states) === 0) {
            // Nothing reported: list the platforms that have keys so the panel
            // still names what it is waiting on.
            $platforms = $this->db->prepare(
                'SELECT DISTINCT platform FROM api_keys WHERE enabled = 1 ORDER BY platform ASC'
            )->all();
            foreach ($platforms as $row) {
                $platform = (string) $row['platform'];
                $pools[] = $this->poolRow(
                    $platform,
                    $platform . ' · ' . 'reported quota',
                    null,
                    null,
                    null,
                    null,
                    $traffic[$platform] ?? 0,
                    'quota_not_reported'
                );
            }
        } else {
            foreach ($states as $state) {
                $platform = (string) $state['platform'];
                $limit = $state['limit_value'] === null ? null : (float) $state['limit_value'];
                $remaining = $state['remaining_value'] === null ? null : (float) $state['remaining_value'];
                $resetAt = $this->isoOrNull($state['reset_at'] ?? null);
                $observedAt = $this->isoOrNull($state['observed_at'] ?? null);

                $recent = $traffic[$platform] ?? 0;
                $pools[] = $this->poolRow(
                    $platform,
                    (string) ($state['quota_pool_key'] ?? $platform) . ' · ' . (string) ($state['metric'] ?? 'requests'),
                    $limit,
                    $remaining,
                    $resetAt,
                    $observedAt,
                    $recent,
                    null
                );
            }
            // A platform with keys but no reported quota still deserves a row.
            $withState = array_flip(array_map(static fn (array $p): string => (string) $p['platform'], $states));
            $platforms = $this->db->prepare(
                'SELECT DISTINCT platform FROM api_keys WHERE enabled = 1 ORDER BY platform ASC'
            )->all();
            foreach ($platforms as $row) {
                $platform = (string) $row['platform'];
                if (isset($withState[$platform])) {
                    continue;
                }
                $pools[] = $this->poolRow(
                    $platform,
                    $platform . ' · reported quota',
                    null,
                    null,
                    null,
                    null,
                    $traffic[$platform] ?? 0,
                    'quota_not_reported'
                );
            }
        }

        return [
            'generatedAt' => $generatedAt,
            'observationWindowMinutes' => self::OBSERVATION_WINDOW_MINUTES,
            'minimumRequests' => self::MINIMUM_REQUESTS,
            'pools' => $pools,
        ];
    }

    /** @return array<string,mixed> */
    private function poolRow(
        string $platform,
        string $pool,
        ?float $limit,
        ?float $remaining,
        ?string $resetAt,
        ?string $observedAt,
        int $recentRequestCount,
        ?string $unavailableReason
    ): array {
        $ratePerMin = $recentRequestCount > 0
            ? $recentRequestCount / self::OBSERVATION_WINDOW_MINUTES
            : 0.0;

        $remainingPct = ($limit !== null && $limit > 0 && $remaining !== null)
            ? max(0.0, min(100.0, ($remaining / $limit) * 100))
            : null;

        $status = 'unknown';
        $warning = null;
        $estimatedExhaustionAt = null;

        if ($unavailableReason !== null) {
            $status = 'unavailable';
        } elseif ($observedAt === null || $remaining === null) {
            $status = 'unknown';
        } else {
            $observedTs = strtotime($observedAt);
            $ageMinutes = $observedTs !== false ? (time() - $observedTs) / 60 : INF;
            if ($ageMinutes > self::STALE_OBSERVATION_MINUTES) {
                $status = 'stale';
                $unavailableReason = 'stale_observation';
            } elseif ($recentRequestCount < self::MINIMUM_REQUESTS) {
                $status = 'insufficient_data';
            } elseif ($remaining <= 0) {
                $status = 'exhausted';
            } else {
                $minutesLeft = $ratePerMin > 0 ? $remaining / $ratePerMin : INF;
                if (is_finite($minutesLeft)) {
                    $estimatedExhaustionAt = gmdate(
                        'Y-m-d\TH:i:s\Z',
                        time() + (int) round($minutesLeft * 60)
                    );
                }
                $resetsFirst = $resetAt !== null
                    && strtotime($resetAt) !== false
                    && ($estimatedExhaustionAt === null || strtotime($estimatedExhaustionAt) > strtotime($resetAt));
                $status = $resetsFirst ? 'resets_first' : 'forecast';
                if ($remainingPct !== null && $remainingPct < self::LOW_BALANCE_PCT) {
                    $warning = 'low_balance';
                } elseif (is_finite($minutesLeft) && $minutesLeft < self::EXHAUSTING_SOON_MINUTES) {
                    $warning = 'exhausting_soon';
                }
            }
        }

        return [
            'platform' => $platform,
            'pool' => $pool,
            'limit' => $limit === null ? null : (int) round($limit),
            'remaining' => $remaining === null ? null : (int) round($remaining),
            'remainingPct' => $remainingPct === null ? null : (int) round($remainingPct),
            'observedAt' => $observedAt,
            'resetAt' => $resetAt,
            'recentRequestCount' => $recentRequestCount,
            'ratePerMin' => round($ratePerMin, 2),
            'unavailableReason' => $unavailableReason,
            'estimatedExhaustionAt' => $estimatedExhaustionAt,
            'status' => $status,
            'warning' => $warning,
        ];
    }

    private function isoOrNull(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $ts = strtotime($value);
        return $ts === false ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}
