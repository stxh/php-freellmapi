<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Crypto;

/** An ordered routing candidate (a resolved, key-selected route). */
final class Route
{
    public function __construct(
        public int $modelDbId,
        public string $platform,
        public string $modelId,
        public string $displayName,
        public int $keyId,
        public string $apiKey,
        public ?string $baseUrl,
        public ?int $contextWindow,
        public ?int $tpmLimit,
        public ?int $rpdLimit,
    ) {
    }
}

/**
 * Model selection engine. The full TS router uses a Beta-Bernoulli bandit plus
 * decay-weighted stats; this PHP core implements the priority strategy with a
 * cooldown/failure penalty, which is the deterministic path the dashboard
 * "Manual" mode uses. Bandit strategies can be layered on later without changing
 * the Route contract.
 */
final class Router
{
    public function __construct(private readonly Db $db, private readonly RateLimit $rl)
    {
    }

    /**
     * Pick the next routable route.
     *
     * @param int                  $estimatedTokens
     * @param array<string,true>   $skipKeys   "platform:modelId:keyId" already failed
     * @param int|null             $preferredModelDbId  explicit pin / sticky
     * @param array<int,true>      $skipModels model db ids ruled out this request
     */
    public function routeRequest(
        int $estimatedTokens = 1000,
        array $skipKeys = [],
        ?int $preferredModelDbId = null,
        array $skipModels = [],
    ): ?Route {
        $chain = $this->activeChain();
        if (count($chain) === 0) {
            return null;
        }

        // Order: explicit pin first, then manual priority with a per-model failure
        // penalty. Precompute penalties from active cooldowns.
        $penalty = $this->cooldownPenalties($chain);
        usort($chain, static function ($a, $b) use ($penalty, $preferredModelDbId) {
            if ($preferredModelDbId !== null) {
                $ap = $a['id'] === $preferredModelDbId ? 0 : 1;
                $bp = $b['id'] === $preferredModelDbId ? 0 : 1;
                if ($ap !== $bp) {
                    return $ap <=> $bp;
                }
            }
            $ae = ($a['priority'] ?? 0) + ($penalty[$a['id']] ?? 0);
            $be = ($b['priority'] ?? 0) + ($penalty[$b['id']] ?? 0);
            return $ae <=> $be ?: ($a['priority'] ?? 0) <=> ($b['priority'] ?? 0);
        });

        foreach ($chain as $m) {
            $id = (int) $m['id'];
            if (isset($skipModels[$id])) {
                continue;
            }
            if (!$this->fitsContext($m, $estimatedTokens)) {
                continue;
            }
            $route = $this->selectKey($m, $skipKeys);
            if ($route !== null) {
                return $route;
            }
        }
        return null;
    }

    /** Hard-pin one catalog model; never fall through to another model. */
    public function routePinnedModel(int $modelDbId, int $estimatedTokens = 1000, array $skipKeys = []): ?Route
    {
        $row = $this->db->prepare(
            'SELECT id, platform, model_id, display_name, context_window, tpm_limit, rpd_limit
               FROM models WHERE id = ? AND enabled = 1'
        )->get($modelDbId);
        if ($row === null || !$this->modelRowFitsRequestSize($row, $estimatedTokens)) {
            return null;
        }
        return $this->selectKey($row, $skipKeys);
    }

    /** Whether a pinned model's known limits can hold this request. */
    public function modelFitsRequestSize(int $modelDbId, int $estimatedTokens): bool
    {
        $row = $this->db->prepare(
            'SELECT context_window, tpm_limit FROM models WHERE id = ? AND enabled = 1'
        )->get($modelDbId);
        return $row === null || $this->modelRowFitsRequestSize($row, $estimatedTokens);
    }

    /** @param array<string,mixed> $row */
    private function modelRowFitsRequestSize(array $row, int $estimatedTokens): bool
    {
        $window = $row['context_window'] ?? null;
        if (is_numeric($window) && (int) $window > 0 && $estimatedTokens > (int) $window) {
            return false;
        }
        $tpm = $row['tpm_limit'] ?? null;
        return !(is_numeric($tpm) && (int) $tpm > 0 && $estimatedTokens > (int) $tpm);
    }

    /** The active fallback chain (profile-aware), enabled rows only. */
    public function activeChain(): array
    {
        $profileId = $this->activeProfileId();
        if ($profileId !== null) {
            $rows = $this->db->prepare(<<<SQL
                SELECT pm.model_db_id AS id, pm.priority, pm.enabled,
                       m.platform, m.model_id, m.display_name, m.context_window,
                       m.tpm_limit, m.rpd_limit, m.supports_vision, m.supports_tools
                FROM profile_models pm
                JOIN models m ON m.id = pm.model_db_id AND m.enabled = 1
                WHERE pm.profile_id = ? AND pm.enabled = 1
                ORDER BY pm.priority ASC
            SQL)->all($profileId);
            if (count($rows) > 0) {
                return $rows;
            }
        }
        return $this->db->prepare(<<<SQL
            SELECT fc.model_db_id AS id, fc.priority, fc.enabled,
                   m.platform, m.model_id, m.display_name, m.context_window,
                   m.tpm_limit, m.rpd_limit, m.supports_vision, m.supports_tools
            FROM fallback_config fc
            JOIN models m ON m.id = fc.model_db_id AND m.enabled = 1
            WHERE fc.enabled = 1
            ORDER BY fc.priority ASC
        SQL)->all();
    }

    private function activeProfileId(): ?int
    {
        $row = $this->db->prepare("SELECT value FROM settings WHERE key = 'active_profile_id'")->get();
        if (!$row) {
            return null;
        }
        $id = (int) $row['value'];
        $exists = $this->db->prepare('SELECT 1 FROM profiles WHERE id = ?')->get($id);
        return $exists ? $id : null;
    }

    private function fitsContext(array $m, int $estimatedTokens): bool
    {
        $win = $m['context_window'] ?? null;
        if ($win === null) {
            return true;
        }
        return $estimatedTokens <= ((int) $win);
    }

    /** Per-model penalty positions from active cooldowns (priority strategy). */
    private function cooldownPenalties(array $chain): array
    {
        $now = (int) round(microtime(true) * 1000);
        $rows = $this->db->query('SELECT platform, model_id, expires_at_ms FROM rate_limit_cooldowns');
        $active = [];
        foreach ($rows as $r) {
            if ((int) $r['expires_at_ms'] > $now) {
                $active[$r['platform'] . ':' . $r['model_id']] = true;
            }
        }
        $penalty = [];
        foreach ($chain as $m) {
            if (isset($active[$m['platform'] . ':' . $m['model_id']])) {
                $penalty[(int) $m['id']] = 10;
            }
        }
        return $penalty;
    }

    /** Select a usable key+route for a model, honoring skipKeys and cooldowns. */
    private function selectKey(array $m, array $skipKeys): ?Route
    {
        $platform = (string) $m['platform'];
        $modelId = (string) $m['model_id'];
        $scopes = $this->db->prepare(
            "SELECT id, encrypted_key, iv, auth_tag, base_url, model_scope_json
             FROM api_keys
             WHERE platform = ? AND enabled = 1 AND status IN ('healthy','unknown')
             ORDER BY id ASC"
        )->all($platform);

        foreach ($scopes as $k) {
            $keyId = (int) $k['id'];
            $skipId = RateLimit::keyId($platform, $modelId, $keyId);
            if (isset($skipKeys[$skipId])) {
                continue;
            }
            if ($this->rl->isCooledDown($platform, $modelId, $keyId)) {
                continue;
            }
            if (!$this->keyServesModel($k['model_scope_json'] ?? null, $modelId)) {
                continue;
            }
            try {
                $apiKey = Crypto::decrypt($k['encrypted_key'], $k['iv'], $k['auth_tag']);
            } catch (\Throwable) {
                continue; // wrong key / corrupt row — try the next
            }
            return new Route(
                (int) $m['id'],
                $platform,
                $modelId,
                (string) ($m['display_name'] ?? $modelId),
                $keyId,
                $apiKey,
                ($k['base_url'] ?? '') !== '' ? (string) $k['base_url'] : null,
                isset($m['context_window']) ? (int) $m['context_window'] : null,
                isset($m['tpm_limit']) && $m['tpm_limit'] !== null ? (int) $m['tpm_limit'] : null,
                isset($m['rpd_limit']) && $m['rpd_limit'] !== null ? (int) $m['rpd_limit'] : null,
            );
        }
        return null;
    }

    /** See lib/model-scope.ts: a null scope means the key may serve any model. */
    private function keyServesModel(?string $scopeJson, string $modelId): bool
    {
        if ($scopeJson === null || $scopeJson === '') {
            return true;
        }
        $scope = json_decode($scopeJson, true);
        if (!is_array($scope)) {
            return true;
        }
        $models = $scope['models'] ?? $scope;
        if (!is_array($models)) {
            return true;
        }
        return in_array($modelId, $models, true);
    }
}
