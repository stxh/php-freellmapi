<?php
declare(strict_types=1);

/**
 * Immutable runtime configuration resolved once at boot from environment
 * variables and the repo layout. Mirrors server/src/env.ts + lib/config.ts.
 */
final class Config
{
    public readonly string $root;
    public readonly string $repoRoot;
    public readonly string $dataDir;
    public readonly string $dbPath;
    public readonly string $webDir;
    public readonly bool $dev;

    public function __construct(string $phpRoot)
    {
        $this->root = $phpRoot;                       // .../php
        $this->repoRoot = dirname($phpRoot);          // .../bun-freellmapi
        $this->dev = self::env('NODE_ENV') !== 'production';

        // Everything is derived from the installation directory, so the tree can
        // be copied anywhere and still boots: <app>/data next to the code, or the
        // Bun layout (<repo>/server/src/data) when the whole repo is deployed.
        $appData = $phpRoot . '/data';
        $this->dataDir = self::env('FREEAPI_DATA_DIR')
            ?? (is_dir($appData) || !is_dir($this->repoRoot . '/server/src/data')
                ? $appData
                : $this->repoRoot . '/server/src/data');
        $this->dbPath = self::env('FREEAPI_DB_PATH')
            ?: ($this->dataDir . '/freeapi.db');

        // Built SPA (bun run build → server/dist/web). Overridable for caddy/nginx.
        // The built SPA usually sits in the app root itself; the Bun build output
        // is the fallback. Both are relative to the tree, never to a server path.
        $this->webDir = self::env('FREELLMAPI_WEB_DIR')
            ?: (is_file($phpRoot . '/index.html')
                ? $phpRoot
                : $this->repoRoot . '/server/dist/web');
    }

    private static function env(string $key): ?string
    {
        $v = getenv($key);
        return ($v === false || $v === '') ? null : $v;
    }
}
