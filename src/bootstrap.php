<?php
declare(strict_types=1);

/**
 * FreeLLMAPI PHP — bootstrap.
 *
 * Loads .env, registers the Freellmapi\ autoloader, builds the Config, opens
 * the shared SQLite database (creating the schema on a fresh install), and
 * initializes the AES-256-GCM provider-key encryption. Mirrors the top-level
 * wiring of server/src/server.ts + src/env.ts + src/db/index.ts.
 */

$__phpRoot = dirname(__DIR__); // .../php

// ---- Errors must never reach the response body ------------------------------
// Every API answer here is JSON, and php-fpm on this host ships with
// display_errors=STDOUT: one PHP notice printed mid-response turns it into
// "Unexpected token '<'". Warnings go to the error log instead, and a fatal
// that escapes the front controller's try/catch still answers with JSON.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    error_log('[freellmapi] ' . $message . ' in ' . $file . ':' . $line);
    return true;
});

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }
    if (headers_sent()) {
        return;
    }
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'Internal error', 'type' => 'server_error']]);
});

// ---- .env loading (parsed the same way lib/config.ts does) ------------------
(function (string $root): void {
    foreach ([dirname($root) . '/.env', $root . '/.env'] as $file) {
        if (!is_file($file)) {
            continue;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            $value = trim(substr($line, $eq + 1));
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }
            if ($key !== '' && getenv($key) === false) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
            }
        }
    }
})($__phpRoot);

// ---- PSR-4-style autoloader under the Freellmapi\ namespace ----------------
// Directory names on disk are lowercase (db/, lib/, providers/, routes/), while
// namespaces are Capitalized (Freellmapi\Db\Db). Try the as-is path first, then
// segment-lowercased variants so the same tree works on case-sensitive hosts.
spl_autoload_register(function (string $class): void {
    $prefix = 'Freellmapi\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $parts = explode('\\', $relative);
    $basename = array_pop($parts);
    $dirs = array_map('strtolower', $parts);

    $candidates = [
        __DIR__ . '/' . implode('/', $parts) . '/' . $basename . '.php',
        __DIR__ . '/' . implode('/', $dirs) . '/' . $basename . '.php',
        __DIR__ . '/' . implode('/', $dirs) . '/' . strtolower($basename) . '.php',
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) {
            require_once $path;
            return;
        }
    }
});

// Classes that don't align with the PSR-4 directory layout.
spl_autoload_register(function (string $class): void {
    static $map = [
        'Freellmapi\\Routes\\ProxyRoutes' => __DIR__ . '/routes/bun/SseProxy.php',
        'Freellmapi\\Providers\\OpenAICompatProvider' => __DIR__ . '/providers/BaseProvider.php',
        'Freellmapi\\Providers\\ProviderError' => __DIR__ . '/providers/BaseProvider.php',
    ];
    if (isset($map[$class]) && is_file($map[$class])) {
        require_once $map[$class];
    }
});

// Route/response helper functions (json_response, stream_sse, apply_cors, ...).
require_once __DIR__ . '/lib/Http.php';
require_once __DIR__ . '/lib/Response.php';
require_once __DIR__ . '/routes/dispatch.php';

require_once __DIR__ . '/Config.php';

/** Global accessors kept simple (the app is a single long-lived request). */
$GLOBALS['CFG'] ??= new Config($__phpRoot);

function cfg(): Config
{
    return $GLOBALS['CFG'];
}

function envOr(string $key, string $default): string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

// Diagnostics land next to the database (never in the web root, where only the
// SPA payload is servable). FREEAPI_PHP_LOG overrides the location.
(function (): void {
    $target = getenv('FREEAPI_PHP_LOG');
    if ($target === false || trim($target) === '') {
        $dir = cfg()->dataDir;
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $target = $dir . '/php-errors.log';
    }
    @ini_set('error_log', (string) $target);
})();

// Open the database (creates it + schema on first boot) and init encryption.
$GLOBALS['DB'] ??= (static function (): Freellmapi\Db\Db {
    return Freellmapi\Db\Db::open(cfg());
})();

Freellmapi\Lib\Crypto::init($GLOBALS['DB'], cfg()->dev);
