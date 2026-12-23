<?php
declare(strict_types=1);

namespace Freellmapi\Lib;

use Freellmapi\Db\Db;

/**
 * AES-256-GCM encryption for provider API keys. Byte-for-byte compatible with
 * server/src/lib/crypto.ts:
 *   - 32-byte key, hex-encoded (64 hex chars) from ENCRYPTION_KEY
 *   - 16-byte random IV, hex-encoded
 *   - hex ciphertext, 16-byte GCM auth tag hex-encoded
 *
 * Dev fallback (non-production): a key file next to the DB, then a legacy
 * `settings.encryption_key` row, then a freshly generated key persisted to the
 * file — the same precedence as the TS implementation, so a database written by
 * the Bun server decrypts under this one.
 */
final class Crypto
{
    private const ALGORITHM = 'aes-256-gcm';
    private const KEY_BYTES = 32;
    private const KEY_HEX_LEN = 64;
    private const AUTH_TAG_LEN = 16;
    private const PLACEHOLDER = 'your-64-char-hex-key-here';
    private const KEY_FILE = '.encryption-key';

    private static ?string $key = null; // raw 32-byte key

    public static function init(Db $db, bool $dev): void
    {
        if (self::$key !== null) {
            return;
        }

        // 1. Explicit env key always wins.
        $env = getenv('ENCRYPTION_KEY');
        if ($env !== false && $env !== '' && $env !== self::PLACEHOLDER) {
            self::$key = self::parseHexKey($env);
            return;
        }

        if (!$dev) {
            throw new \RuntimeException(
                'ENCRYPTION_KEY is required in production. Set a 64-char hex key '
                . '(generate: php -r "echo bin2hex(random_bytes(32));").'
            );
        }

        $keyFile = ($db->memory || $db->name === ':memory:')
            ? null
            : dirname($db->name) . '/' . self::KEY_FILE;

        if ($keyFile === null) {
            $row = $db->prepare("SELECT value FROM settings WHERE key = 'encryption_key'")->get();
            if ($row && strlen((string) $row['value']) === self::KEY_HEX_LEN) {
                self::$key = self::parseHexKey((string) $row['value']);
                return;
            }
            self::$key = random_bytes(self::KEY_BYTES);
            $db->prepare("INSERT INTO settings (key, value) VALUES ('encryption_key', ?)")
                ->run(bin2hex(self::$key));
            return;
        }

        // 2. Existing key file next to the DB.
        if (is_file($keyFile)) {
            $hex = trim((string) file_get_contents($keyFile));
            if (strlen($hex) === self::KEY_HEX_LEN) {
                self::$key = self::parseHexKey($hex);
                return;
            }
        }

        // 3. Legacy key in the settings table → migrate to the file.
        $legacy = $db->prepare("SELECT value FROM settings WHERE key = 'encryption_key'")->get();
        if ($legacy && strlen((string) $legacy['value']) === self::KEY_HEX_LEN) {
            self::$key = self::parseHexKey((string) $legacy['value']);
            self::writeKeyFile($keyFile, bin2hex(self::$key));
            $db->prepare("DELETE FROM settings WHERE key = 'encryption_key'")->run();
            return;
        }

        // 4. Fresh key persisted to the file.
        self::$key = random_bytes(self::KEY_BYTES);
        self::writeKeyFile($keyFile, bin2hex(self::$key));
    }

    private static function parseHexKey(string $hex): string
    {
        if (strlen($hex) !== self::KEY_HEX_LEN || !ctype_xdigit($hex)) {
            throw new \RuntimeException(
                'Invalid ENCRYPTION_KEY: expected 64 hex chars (32 bytes), got ' . strlen($hex) . '.'
            );
        }
        return hex2bin($hex);
    }

    private static function writeKeyFile(string $file, string $hex): void
    {
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(6));
        file_put_contents($tmp, $hex);
        @chmod($tmp, 0600);
        rename($tmp, $file);
        @chmod($file, 0600);
    }

    private static function key(): string
    {
        if (self::$key === null) {
            throw new \RuntimeException('Encryption key not initialized — call Crypto::init() first.');
        }
        return self::$key;
    }

    /** @return array{encrypted:string, iv:string, authTag:string} */
    public static function encrypt(string $text): array
    {
        $iv = random_bytes(16);
        $tag = '';
        $cipher = openssl_encrypt(
            $text,
            self::ALGORITHM,
            self::key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::AUTH_TAG_LEN
        );
        if ($cipher === false) {
            throw new \RuntimeException('AES-256-GCM encryption failed.');
        }
        return [
            'encrypted' => bin2hex($cipher),
            'iv' => bin2hex($iv),
            'authTag' => bin2hex($tag),
        ];
    }

    public static function decrypt(string $encrypted, string $iv, string $authTag): string
    {
        $plain = openssl_decrypt(
            hex2bin($encrypted),
            self::ALGORITHM,
            self::key(),
            OPENSSL_RAW_DATA,
            hex2bin($iv),
            hex2bin($authTag)
        );
        if ($plain === false) {
            throw new \RuntimeException('AES-256-GCM decryption failed (wrong key or tampered ciphertext).');
        }
        return $plain;
    }

    public static function isInitialized(): bool
    {
        return self::$key !== null;
    }

    /**
     * Stable identity of the key this process decrypts with — the dump header
     * records it so a restore can refuse a backup written under another
     * ENCRYPTION_KEY. Same shape as encryptionKeyFingerprint() in the TS code.
     */
    public static function keyFingerprint(): ?string
    {
        if (self::$key === null) {
            return null;
        }
        return 'sha256:' . substr(hash('sha256', self::$key), 0, 16);
    }

    /** Same masking rules as server/src/lib/crypto.ts (maskKey). */
    public static function maskKey(string $key): string
    {
        if (strlen($key) < 5) {
            return '****';
        }
        if (strlen($key) <= 8) {
            return '****' . substr($key, -2);
        }
        return substr($key, 0, 4) . '...' . substr($key, -4);
    }

    /** Decrypt an api_keys / client_profiles style row, or null on failure. */
    public static function decryptRow(array $row): ?string
    {
        $enc = (string) ($row['encrypted_key'] ?? '');
        $iv = (string) ($row['iv'] ?? '');
        $tag = (string) ($row['auth_tag'] ?? '');
        if ($enc === '' || $iv === '' || $tag === '') {
            return null;
        }
        try {
            return self::decrypt($enc, $iv, $tag);
        } catch (\Throwable) {
            return null;
        }
    }
}
