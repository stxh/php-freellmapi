<?php
declare(strict_types=1);

namespace Freellmapi\Lib;

use Freellmapi\Db\Db;

/**
 * Authentication for the two surfaces the TS backend keeps separate:
 *
 *  - /api/* (dashboard) requires a **session** token — a 256-bit random value
 *    whose sha256 lives in `sessions.token_hash`, joined to `users`. The unified
 *    inference key does NOT open the dashboard, mirroring lib/auth.ts.
 *  - /v1/* and /mcp accept an **inference** credential: the unified key, a
 *    `sk-cp-` client-profile key (resolved by sha256 and carrying an enforced
 *    system prompt), or loopback in development.
 */
final class Auth
{
    public const CLIENT_PROFILE_PREFIX = 'sk-cp-';

    public static function unifiedKey(Db $db): string
    {
        $row = $db->prepare("SELECT value FROM settings WHERE key = 'unified_api_key'")->get();
        if ($row && (string) $row['value'] !== '') {
            return (string) $row['value'];
        }
        $key = 'freellmapi-' . bin2hex(random_bytes(24));
        $db->prepare(
            "INSERT INTO settings (key, value) VALUES ('unified_api_key', ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value"
        )->run($key);
        return $key;
    }

    public static function regenerateUnifiedKey(Db $db): string
    {
        $key = 'freellmapi-' . bin2hex(random_bytes(24));
        $db->prepare(
            "INSERT INTO settings (key, value) VALUES ('unified_api_key', ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value"
        )->run($key);
        return $key;
    }

    /** Constant-time string comparison that never branches on length. */
    public static function timingSafeEqual(string $a, string $b): bool
    {
        $digestA = hash_hmac('sha256', $a, str_repeat("\0", 32), true);
        $digestB = hash_hmac('sha256', $b, str_repeat("\0", 32), true);
        return hash_equals($digestA, $digestB);
    }

    /** Dashboard session from the Bearer token, or null. */
    public static function sessionUser(Db $db, Request $req): ?array
    {
        $token = $req->bearer();
        if ($token === null || $token === '') {
            return null;
        }
        $hash = hash('sha256', $token);
        $row = $db->prepare(
            'SELECT u.id AS id, u.email AS email
               FROM sessions s
               JOIN users u ON s.user_id = u.id
              WHERE s.token_hash = ? AND s.expires_at_ms > ?'
        )->get($hash, (int) round(microtime(true) * 1000));
        if (!$row) {
            return null;
        }
        return ['id' => (int) $row['id'], 'email' => (string) $row['email']];
    }

    /**
     * Resolve a dashboard caller. When FREELMAPI_ALLOW_LOOPBACK_ADMIN=1 a
     * loopback request with no session is accepted as a dev escape hatch; the
     * production path is session-only, exactly like the Bun server.
     */
    public static function requireSession(Db $db, Request $req): array
    {
        $user = self::sessionUser($db, $req);
        if ($user !== null) {
            return $user;
        }
        if ($req->isLoopback() && getenv('FREELMAPI_ALLOW_LOOPBACK_ADMIN') === '1') {
            return ['id' => 0, 'email' => 'loopback@localhost'];
        }
        throw new HttpError('Unauthorized', 401, 'authentication_error');
    }

    /**
     * Resolve an inference credential.
     *
     * @return array{kind:string,profileId:?int,name:?string,systemPrompt:?string}|null
     */
    public static function resolveInference(Db $db, Request $req): ?array
    {
        $token = $req->bearer();
        if ($token === null || $token === '') {
            return $req->isLoopback()
                ? ['kind' => 'loopback', 'profileId' => null, 'name' => null, 'systemPrompt' => null]
                : null;
        }
        if (self::timingSafeEqual($token, self::unifiedKey($db))) {
            return ['kind' => 'unified', 'profileId' => null, 'name' => null, 'systemPrompt' => null];
        }
        if (str_starts_with($token, self::CLIENT_PROFILE_PREFIX)) {
            $row = $db->prepare(
                'SELECT id, name, system_prompt, enabled FROM client_profiles WHERE token_hash = ?'
            )->get(hash('sha256', $token));
            if ($row && (int) $row['enabled'] === 1) {
                $prompt = isset($row['system_prompt']) && trim((string) $row['system_prompt']) !== ''
                    ? (string) $row['system_prompt']
                    : null;
                return [
                    'kind' => 'profile',
                    'profileId' => (int) $row['id'],
                    'name' => (string) $row['name'],
                    'systemPrompt' => $prompt,
                ];
            }
        }
        return null;
    }

    public static function requireInference(Db $db, Request $req): array
    {
        $resolved = self::resolveInference($db, $req);
        if ($resolved === null) {
            throw new HttpError('Invalid API key', 401, 'authentication_error');
        }
        return $resolved;
    }

    /** Prepend an enforced client-profile system prompt (no-op for null). */
    public static function applySystemPrompt(array $messages, ?string $prompt): array
    {
        if ($prompt === null || trim($prompt) === '') {
            return $messages;
        }
        return array_merge([['role' => 'system', 'content' => $prompt]], $messages);
    }

    public static function mintClientProfileKey(): string
    {
        return self::CLIENT_PROFILE_PREFIX . bin2hex(random_bytes(24));
    }

    public static function hashClientProfileKey(string $key): string
    {
        return hash('sha256', $key);
    }
}
