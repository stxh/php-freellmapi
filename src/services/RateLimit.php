<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;

/**
 * Per-key cooldowns and usage accounting, backed by rate_limit_cooldowns /
 * rate_limit_usage — the same tables the TS router writes, so state is shared
 * with the Bun server.
 */
final class RateLimit
{
    public function __construct(private readonly Db $db)
    {
    }

    public static function keyId(string $platform, string $modelId, int $keyId): string
    {
        return "{$platform}:{$modelId}:{$keyId}";
    }

    public function isCooledDown(string $platform, string $modelId, int $keyId): bool
    {
        $row = $this->db->prepare(
            'SELECT expires_at_ms FROM rate_limit_cooldowns WHERE platform = ? AND model_id = ? AND key_id = ?'
        )->get($platform, $modelId, $keyId);
        if (!$row) {
            return false;
        }
        return (int) $row['expires_at_ms'] > (int) round(microtime(true) * 1000);
    }

    public function setCooldown(string $platform, string $modelId, int $keyId, int $durationMs, string $source = 'heuristic'): void
    {
        $nowMs = (int) round(microtime(true) * 1000);
        $this->db->prepare(
            'INSERT INTO rate_limit_cooldowns (platform, model_id, key_id, expires_at_ms, created_at, source, set_at_ms)
             VALUES (?, ?, ?, ?, datetime(\'now\'), ?, ?)
             ON CONFLICT(platform, model_id, key_id) DO UPDATE SET
               expires_at_ms = excluded.expires_at_ms, created_at = excluded.created_at,
               source = excluded.source, set_at_ms = excluded.set_at_ms'
        )->run($platform, $modelId, $keyId, $nowMs + $durationMs, $source, $nowMs);
    }

    public function clearCooldown(string $platform, string $modelId, int $keyId): void
    {
        $this->db->prepare(
            'DELETE FROM rate_limit_cooldowns WHERE platform = ? AND model_id = ? AND key_id = ?'
        )->run($platform, $modelId, $keyId);
    }

    public function recordRequest(string $platform, string $modelId, int $keyId): void
    {
        $this->db->prepare(
            "INSERT INTO rate_limit_usage (platform, model_id, key_id, kind, tokens, created_at_ms, created_at)
             VALUES (?, ?, ?, 'request', 1, ?, datetime('now'))"
        )->run($platform, $modelId, $keyId, (int) round(microtime(true) * 1000));
    }

    public function recordTokens(string $platform, string $modelId, int $keyId, int $tokens): void
    {
        if ($tokens <= 0) {
            return;
        }
        $this->db->prepare(
            "INSERT INTO rate_limit_usage (platform, model_id, key_id, kind, tokens, created_at_ms, created_at)
             VALUES (?, ?, ?, 'tokens', ?, ?, datetime('now'))"
        )->run($platform, $modelId, $keyId, $tokens, (int) round(microtime(true) * 1000));
    }
}
