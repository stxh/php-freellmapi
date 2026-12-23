<?php
declare(strict_types=1);

namespace Freellmapi\Lib;

/**
 * Password hashing compatible with server/src/lib/password.ts.
 *
 * The TS backend stores `scrypt$<saltHex>$<hashHex>` from Node's
 * `crypto.scryptSync(password, salt, 64)` — standard scrypt with N=16384,
 * r=8, p=1, dkLen=64. PHP has no scrypt binding, so this shells out to the
 * `openssl` CLI (`openssl kdf ... SCRYPT`, present on any host that links
 * OpenSSL — verified byte-identical to Node). A pure-PHP scrypt fallback keeps
 * the code working on hosts without the binary, at the cost of speed; it is
 * only ever reached for that rare case.
 *
 * Inputs are passed hex-encoded (`hexpass` / `hexsalt`) so neither shell
 * quoting nor non-ASCII/whitespace bytes can break the derivation.
 */
final class Password
{
    private const N = 16384;
    private const R = 8;
    private const P = 1;
    private const KEYLEN = 64;
    private const SALT_BYTES = 16;

    /**
     * Hash a password. The Bun-compatible scrypt form is used when the OpenSSL
     * CLI can run; otherwise PHP's own argon2id takes over.
     *
     * Pure-PHP scrypt (the last-resort fallback) costs seconds per attempt on a
     * shared host — hundreds of 16 MB salsa loops in userland — which reads as
     * "login does nothing" to the operator. A native argon2id hash is
     * milliseconds, and verify() understands both formats.
     */
    public static function hash(string $password): string
    {
        if (self::deriveViaOpenssl($password, random_bytes(self::SALT_BYTES), self::KEYLEN) === null) {
            $native = password_hash($password, self::nativeAlgorithm());
            if (is_string($native) && $native !== '') {
                return $native;
            }
        }
        $salt = random_bytes(self::SALT_BYTES);
        $dk = self::derive($password, $salt, self::KEYLEN);
        return 'scrypt$' . bin2hex($salt) . '$' . bin2hex($dk);
    }

    private static function nativeAlgorithm(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public static function verify(string $password, string $stored): bool
    {
        // Native argon2/bcrypt hash (written when the OpenSSL CLI is missing).
        if (str_starts_with($stored, '$argon2') || str_starts_with($stored, '$2y$')) {
            return password_verify($password, $stored);
        }
        $parts = explode('$', $stored);
        if (count($parts) !== 3 || $parts[0] !== 'scrypt') {
            return false;
        }
        $salt = @hex2bin($parts[1]);
        $expected = @hex2bin($parts[2]);
        if ($salt === false || $expected === false || $expected === '') {
            return false;
        }
        $dkLen = strlen($expected);

        // Prefer the OpenSSL CLI (fast, matches Node's scrypt). If it returns a
        // result that doesn't match, fall back to the pure-PHP implementation:
        // some hosts ship an openssl binary that exits 0 but produces wrong
        // SCRYPT output (version/flag quirks), which would otherwise lock users
        // out after migrating a database between machines.
        $native = null;
        try {
            $native = self::deriveViaOpenssl($password, $salt, $dkLen);
        } catch (\Throwable $e) {
            error_log('[freellmapi] openssl scrypt verify failed: ' . $e->getMessage());
        }
        if (is_string($native)) {
            if (hash_equals($expected, $native)) {
                return true;
            }
            // OpenSSL gave a wrong answer; try the pure-PHP reference path below.
            error_log('[freellmapi] openssl scrypt mismatch during verify; falling back to pure-php scrypt');
        }

        try {
            $actual = self::scryptPure($password, $salt, self::N, self::R, self::P, $dkLen);
        } catch (\Throwable $e) {
            error_log('[freellmapi] pure-php scrypt verify failed: ' . $e->getMessage());
            return false;
        }
        return hash_equals($expected, $actual);
    }

    private static function derive(string $password, string $salt, int $dkLen): string
    {
        $native = self::deriveViaOpenssl($password, $salt, $dkLen);
        if ($native !== null) {
            return $native;
        }
        return self::scryptPure($password, $salt, self::N, self::R, self::P, $dkLen);
    }

    /** Native scrypt via the OpenSSL CLI. Returns null when unavailable. */
    private static function deriveViaOpenssl(string $password, string $salt, int $dkLen): ?string
    {
        if (!function_exists('proc_open') || !function_exists('proc_close')) {
            return null;
        }
        $binary = self::opensslBinary();
        if ($binary === null) {
            return null;
        }
        $args = [
            $binary, 'kdf',
            '-keylen', (string) $dkLen,
            '-kdfopt', 'hexpass:' . bin2hex($password),
            '-kdfopt', 'hexsalt:' . bin2hex($salt),
            '-kdfopt', 'n:' . self::N,
            '-kdfopt', 'r:' . self::R,
            '-kdfopt', 'p:' . self::P,
            'SCRYPT',
        ];
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($args, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || !is_string($out)) {
            return null;
        }
        $hex = strtolower(str_replace([':', "\n", "\r", ' '], '', trim($out)));
        if (strlen($hex) !== $dkLen * 2 || !ctype_xdigit($hex)) {
            return null;
        }
        return hex2bin($hex) ?: null;
    }

    public static function opensslAvailable(): bool
    {
        return self::opensslBinary() !== null;
    }

    private static function opensslBinary(): ?string
    {
        static $resolved = false;
        static $binary = null;
        if ($resolved) {
            return $binary;
        }
        $resolved = true;
        if (!function_exists('proc_open') || !function_exists('proc_close')) {
            return null;
        }
        $candidates = [];
        $env = getenv('OPENSSL_BINARY');
        if ($env !== false && $env !== '') {
            $candidates[] = $env;
        }
        $candidates[] = PHP_OS_FAMILY === 'Windows' ? 'openssl.exe' : 'openssl';
        $candidates[] = 'openssl';
        foreach (array_unique($candidates) as $candidate) {
            $check = @proc_open(
                [$candidate, 'version'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            if (!is_resource($check)) {
                continue;
            }
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($check);
            if ($code === 0 && is_string($out) && stripos($out, 'OpenSSL') !== false) {
                $binary = $candidate;
                return $binary;
            }
        }
        return null;
    }

    // ── Pure-PHP fallback (standard scrypt, slow but correct) ────────────────

    private static function scryptPure(string $password, string $salt, int $n, int $r, int $p, int $dkLen): string
    {
        $blockLen = 128 * $r;
        $b = hash_pbkdf2('sha256', $password, $salt, 1, $p * $blockLen, true);
        for ($i = 0; $i < $p; $i++) {
            $chunk = substr($b, $i * $blockLen, $blockLen);
            $mixed = self::roMix($chunk, $n, $r);
            $b = substr_replace($b, $mixed, $i * $blockLen, $blockLen);
        }
        return hash_pbkdf2('sha256', $password, $b, 1, $dkLen, true);
    }

    private static function roMix(string $block, int $n, int $r): string
    {
        $words = 2 * $r; // number of 64-byte sub-blocks
        $x = $block;
        $v = [];
        for ($i = 0; $i < $n; $i++) {
            $v[$i] = $x;
            $x = self::blockMix($x, $r);
        }
        for ($i = 0; $i < $n; $i++) {
            $j = self::le32(substr($x, ($words - 1) * 64, 4)) & ($n - 1);
            $x = self::blockMix($x ^ $v[$j], $r);
        }
        return $x;
    }

    private static function blockMix(string $b, int $r): string
    {
        $words = 2 * $r;
        $x = substr($b, ($words - 1) * 64, 64);
        $y = [];
        for ($i = 0; $i < $words; $i++) {
            $x = self::salsa20_8($x ^ substr($b, $i * 64, 64));
            $y[$i] = $x;
        }
        $out = '';
        for ($i = 0; $i < $words; $i += 2) {
            $out .= $y[$i];
        }
        for ($i = 1; $i < $words; $i += 2) {
            $out .= $y[$i];
        }
        return $out;
    }

    private static function salsa20_8(string $in): string
    {
        $w = array_values(unpack('V16', $in));
        $x0 = $w[0]; $x1 = $w[1]; $x2 = $w[2]; $x3 = $w[3];
        $x4 = $w[4]; $x5 = $w[5]; $x6 = $w[6]; $x7 = $w[7];
        $x8 = $w[8]; $x9 = $w[9]; $x10 = $w[10]; $x11 = $w[11];
        $x12 = $w[12]; $x13 = $w[13]; $x14 = $w[14]; $x15 = $w[15];

        for ($i = 0; $i < 4; $i++) {
            $x4 ^= self::rotl(($x0 + $x12) & 0xffffffff, 7);
            $x8 ^= self::rotl(($x4 + $x0) & 0xffffffff, 9);
            $x12 ^= self::rotl(($x8 + $x4) & 0xffffffff, 13);
            $x0 ^= self::rotl(($x12 + $x8) & 0xffffffff, 18);

            $x9 ^= self::rotl(($x5 + $x1) & 0xffffffff, 7);
            $x13 ^= self::rotl(($x9 + $x5) & 0xffffffff, 9);
            $x1 ^= self::rotl(($x13 + $x9) & 0xffffffff, 13);
            $x5 ^= self::rotl(($x1 + $x13) & 0xffffffff, 18);

            $x14 ^= self::rotl(($x10 + $x6) & 0xffffffff, 7);
            $x2 ^= self::rotl(($x14 + $x10) & 0xffffffff, 9);
            $x6 ^= self::rotl(($x2 + $x14) & 0xffffffff, 13);
            $x10 ^= self::rotl(($x6 + $x2) & 0xffffffff, 18);

            $x3 ^= self::rotl(($x15 + $x11) & 0xffffffff, 7);
            $x7 ^= self::rotl(($x3 + $x15) & 0xffffffff, 9);
            $x11 ^= self::rotl(($x7 + $x3) & 0xffffffff, 13);
            $x15 ^= self::rotl(($x11 + $x7) & 0xffffffff, 18);

            $x1 ^= self::rotl(($x0 + $x3) & 0xffffffff, 7);
            $x2 ^= self::rotl(($x1 + $x0) & 0xffffffff, 9);
            $x3 ^= self::rotl(($x2 + $x1) & 0xffffffff, 13);
            $x0 ^= self::rotl(($x3 + $x2) & 0xffffffff, 18);

            $x6 ^= self::rotl(($x5 + $x4) & 0xffffffff, 7);
            $x7 ^= self::rotl(($x6 + $x5) & 0xffffffff, 9);
            $x4 ^= self::rotl(($x7 + $x6) & 0xffffffff, 13);
            $x5 ^= self::rotl(($x4 + $x7) & 0xffffffff, 18);

            $x11 ^= self::rotl(($x10 + $x9) & 0xffffffff, 7);
            $x8 ^= self::rotl(($x11 + $x10) & 0xffffffff, 9);
            $x9 ^= self::rotl(($x8 + $x11) & 0xffffffff, 13);
            $x10 ^= self::rotl(($x9 + $x8) & 0xffffffff, 18);

            $x12 ^= self::rotl(($x15 + $x14) & 0xffffffff, 7);
            $x13 ^= self::rotl(($x12 + $x15) & 0xffffffff, 9);
            $x14 ^= self::rotl(($x13 + $x12) & 0xffffffff, 13);
            $x15 ^= self::rotl(($x14 + $x13) & 0xffffffff, 18);
        }

        return pack(
            'V16',
            ($x0 + $w[0]) & 0xffffffff, ($x1 + $w[1]) & 0xffffffff,
            ($x2 + $w[2]) & 0xffffffff, ($x3 + $w[3]) & 0xffffffff,
            ($x4 + $w[4]) & 0xffffffff, ($x5 + $w[5]) & 0xffffffff,
            ($x6 + $w[6]) & 0xffffffff, ($x7 + $w[7]) & 0xffffffff,
            ($x8 + $w[8]) & 0xffffffff, ($x9 + $w[9]) & 0xffffffff,
            ($x10 + $w[10]) & 0xffffffff, ($x11 + $w[11]) & 0xffffffff,
            ($x12 + $w[12]) & 0xffffffff, ($x13 + $w[13]) & 0xffffffff,
            ($x14 + $w[14]) & 0xffffffff, ($x15 + $w[15]) & 0xffffffff
        );
    }

    private static function rotl(int $v, int $n): int
    {
        return ((($v << $n) | ($v >> (32 - $n))) & 0xffffffff);
    }

    private static function le32(string $b): int
    {
        return ord($b[0]) | (ord($b[1]) << 8) | (ord($b[2]) << 16) | (ord($b[3]) << 24);
    }
}
