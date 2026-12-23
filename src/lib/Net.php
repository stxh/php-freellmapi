<?php
declare(strict_types=1);

namespace Freellmapi\Lib;

/**
 * Outbound-HTTPS defaults for every cURL handle in the port.
 *
 * Windows PHP ships with `curl.cainfo` and `openssl.cafile` unset, and both
 * are PHP_INI_SYSTEM — they cannot be set at runtime. Without a bundle every
 * upstream call fails with "SSL certificate problem: unable to get local
 * issuer certificate" (cURL error 60), which the fallback loop then reports as
 * a rate-limit exhaustion several layers away from the real cause.
 *
 * The bundle is resolved once, in this order:
 *   1. FREEAPI_CA_BUNDLE / SSL_CERT_FILE / CA_BUNDLE env var (operator override)
 *   2. <data dir>/cacert.pem — installed beside the database
 *   3. PHP's own extras/ssl/cacert.pem (php.net Windows builds ship one)
 *   4. a Git-for-Windows / MSYS2 bundle, if one is present
 *
 * Verification is never disabled: an unverifiable provider URL is a
 * configuration problem to fix, not a check to skip.
 */
final class Net
{
    private static bool $resolved = false;
    private static ?string $caInfo = null;

    public static function caInfo(): ?string
    {
        if (self::$resolved) {
            return self::$caInfo;
        }
        self::$resolved = true;

        $candidates = [];
        foreach (['FREEAPI_CA_BUNDLE', 'SSL_CERT_FILE', 'CA_BUNDLE', 'CURL_CA_BUNDLE'] as $env) {
            $value = getenv($env);
            if ($value !== false && trim($value) !== '') {
                $candidates[] = trim($value);
            }
        }
        if (function_exists('cfg')) {
            try {
                $candidates[] = cfg()->dataDir . '/cacert.pem';
            } catch (\Throwable) {
                // Config not built yet (early bootstrap / tests).
            }
        }
        $candidates[] = PHP_BINARY !== '' ? dirname(PHP_BINARY) . '/extras/ssl/cacert.pem' : '';
        $candidates[] = 'C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt';
        $candidates[] = 'C:/Program Files (x86)/Git/usr/ssl/certs/ca-bundle.crt';
        $candidates[] = '/etc/ssl/certs/ca-certificates.crt';
        $candidates[] = '/etc/pki/tls/certs/ca-bundle.crt';

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_readable($candidate)) {
                self::$caInfo = $candidate;
                return self::$caInfo;
            }
        }
        return null;
    }

    /**
     * cURL options shared by every outbound request in the port.
     *
     * @return array<int,mixed>
     */
    public static function curlOptions(): array
    {
        $options = [
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Keyless providers need no credentials; an empty string would be
            // rejected by some gateways, and an auth header can be added later.
            CURLOPT_FOLLOWLOCATION => false,
        ];
        $caInfo = self::caInfo();
        if ($caInfo !== null) {
            $options[CURLOPT_CAINFO] = $caInfo;
        }
        return $options;
    }

    /** Apply the shared options to an existing handle. */
    public static function apply(mixed $ch): void
    {
        curl_setopt_array($ch, self::curlOptions());
    }
}
