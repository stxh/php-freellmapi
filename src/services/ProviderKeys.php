<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Crypto;
use Freellmapi\Providers\Registry;

/**
 * Credential selection for the non-chat inference surfaces (embeddings, media,
 * decisions). The chat router has its own picker; these surfaces only need
 * "walk this model's platform keys until one decrypts and is not benched".
 */
final class ProviderKeys
{
    /**
     * Every usable credential for one catalog row, in id order.
     *
     * @return list<array{keyId:int,apiKey:string,baseUrl:string}>
     */
    public static function forRow(Db $db, string $platform, ?int $keyId = null, ?string $endpointScope = null): array
    {
        if ($keyId !== null) {
            $rows = $db->prepare(
                'SELECT id, encrypted_key, iv, auth_tag, base_url FROM api_keys WHERE id = ?'
            )->all($keyId);
        } else {
            $rows = $db->prepare(
                "SELECT id, encrypted_key, iv, auth_tag, base_url FROM api_keys
                  WHERE platform = ? AND enabled = 1 AND status IN ('healthy', 'unknown')
                  ORDER BY id ASC"
            )->all($platform);
        }

        $out = [];
        foreach ($rows as $row) {
            $enabled = $db->prepare('SELECT enabled, status FROM api_keys WHERE id = ?')->get((int) $row['id']);
            if ($enabled === null
                || (int) $enabled['enabled'] !== 1
                || !in_array((string) $enabled['status'], ['healthy', 'unknown'], true)
            ) {
                continue;
            }
            try {
                $apiKey = Crypto::decrypt(
                    (string) $row['encrypted_key'],
                    (string) $row['iv'],
                    (string) $row['auth_tag']
                );
            } catch (\Throwable) {
                continue; // wrong ENCRYPTION_KEY / corrupt row — try the next
            }
            $baseUrl = ($row['base_url'] ?? '') !== ''
                ? (string) $row['base_url']
                : ($endpointScope !== null && $endpointScope !== ''
                    ? $endpointScope
                    : (Registry::baseUrl($platform) ?? ''));
            if ($baseUrl === '') {
                continue;
            }
            $out[] = ['keyId' => (int) $row['id'], 'apiKey' => $apiKey, 'baseUrl' => rtrim($baseUrl, '/')];
        }
        return $out;
    }
}
