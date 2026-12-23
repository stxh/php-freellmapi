<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Crypto;

/**
 * Custom-endpoint credential pool — the PHP port of services/custom-endpoint.ts.
 *
 * A custom OpenAI-compatible endpoint is identified by its base_url; several
 * credential rows may share one base_url and every one of them serves the
 * endpoint's whole model list. These helpers resolve a base_url to its
 * credential, list a pool, and clean up a credential nothing else uses.
 */
final class CustomEndpoint
{
    /**
     * Resolve (or create) the credential row for an endpoint.
     *
     * @return array{keyId:int,storedKey:string,created:bool}
     */
    public static function resolveKey(Db $db, string $baseUrl, ?string $apiKey, ?string $label): array
    {
        $baseUrl = rtrim($baseUrl, '/');
        $rows = $db->prepare(
            "SELECT id, encrypted_key, iv, auth_tag FROM api_keys
              WHERE platform = 'custom' AND base_url = ? ORDER BY id ASC"
        )->all($baseUrl);

        $submitted = ($apiKey !== null && trim($apiKey) !== '') ? trim($apiKey) : null;

        foreach ($rows as $row) {
            if ($submitted === null) {
                try {
                    return [
                        'keyId' => (int) $row['id'],
                        'storedKey' => Crypto::decrypt($row['encrypted_key'], $row['iv'], $row['auth_tag']),
                        'created' => false,
                    ];
                } catch (\Throwable) {
                    continue;
                }
            }
            // A submitted key is a rotation for the first credential of the pool.
            [$a, $b, $c] = self::encryptOrNull($submitted);
            if ($a !== null) {
                $db->prepare('UPDATE api_keys SET encrypted_key = ?, iv = ?, auth_tag = ?, enabled = 1 WHERE id = ?')
                    ->run($a, $b, $c, (int) $row['id']);
            }
            return ['keyId' => (int) $row['id'], 'storedKey' => $submitted, 'created' => false];
        }

        $plain = $submitted ?? 'no-key';
        [$a, $b, $c] = self::encryptOrNull($plain);
        $result = $db->prepare(
            "INSERT INTO api_keys (platform, label, encrypted_key, iv, auth_tag, status, enabled, base_url)
             VALUES ('custom', ?, ?, ?, ?, 'unknown', 1, ?)"
        )->run(
            ($label !== null && trim($label) !== '') ? trim($label) : self::defaultLabel($baseUrl),
            $a,
            $b,
            $c,
            $baseUrl
        );

        return ['keyId' => (int) ($result['lastInsertRowid'] ?? 0), 'storedKey' => $plain, 'created' => true];
    }

    /** @return array{0:?string,1:?string,2:?string} */
    private static function encryptOrNull(string $plain): array
    {
        $encrypted = Crypto::encrypt($plain);
        return [$encrypted['encrypted'], $encrypted['iv'], $encrypted['authTag']];
    }

    public static function defaultLabel(string $baseUrl): string
    {
        $parts = parse_url($baseUrl);
        if (is_array($parts) && isset($parts['host'])) {
            return $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }
        return 'custom endpoint';
    }

    /**
     * Every credential of the pool a key belongs to (same base_url).
     *
     * @return list<int>
     */
    public static function poolKeyIds(Db $db, int $keyId): array
    {
        $row = $db->prepare('SELECT platform, base_url FROM api_keys WHERE id = ?')->get($keyId);
        if (!$row || (string) $row['platform'] !== 'custom' || (string) ($row['base_url'] ?? '') === '') {
            return [$keyId];
        }
        $ids = [];
        foreach ($db->prepare(
            "SELECT id FROM api_keys WHERE platform = 'custom' AND base_url = ? ORDER BY id"
        )->all((string) $row['base_url']) as $pool) {
            $ids[] = (int) $pool['id'];
        }
        return count($ids) > 0 ? $ids : [$keyId];
    }

    /**
     * Delete a credential row once nothing on the endpoint uses it any more.
     */
    public static function deleteIfUnused(Db $db, ?int $keyId): void
    {
        if ($keyId === null || $keyId <= 0) {
            return;
        }
        foreach ([
            "SELECT 1 AS used FROM models WHERE key_id = ? LIMIT 1",
            "SELECT 1 AS used FROM embedding_models WHERE key_id = ? LIMIT 1",
            "SELECT 1 AS used FROM media_models WHERE key_id = ? LIMIT 1",
        ] as $sql) {
            try {
                if ($db->prepare($sql)->get($keyId) !== null) {
                    return;
                }
            } catch (\Throwable) {
                // A trimmed schema without that catalog cannot reference the key.
            }
        }
        $db->prepare('DELETE FROM api_keys WHERE id = ? AND platform = ?')->run($keyId, 'custom');
    }
}
