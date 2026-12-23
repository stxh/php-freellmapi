<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Services\ResponseCache;

/**
 * Response-cache status and controls — the PHP port of
 * server/src/routes/bun/cache.ts.
 *
 *   GET    /api/cache/stats    entries, hits, tokens saved, hit rate
 *   PUT    /api/cache/config   toggle the cache at runtime (no restart)
 *   DELETE /api/cache          flush every entry
 */
final class CacheRoutes
{
    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $cache = new ResponseCache($this->db);
        $path = $req->path;

        if ($path === '/api/cache/stats' && $req->isMethod('GET')) {
            $stats = $cache->stats();
            return Response::json([
                'enabled' => $cache->enabled(),
                'ttlSeconds' => (int) round($cache->ttlMs() / 1000),
                'maxEntries' => $cache->maxEntries(),
                'maxTemperature' => $cache->maxTemperature(),
                'entries' => $stats['entries'],
                'totalHits' => $stats['totalHits'],
                'estimatedRequestsSaved' => $stats['estimatedRequestsSaved'],
                'savedPromptTokens' => $stats['savedPromptTokens'],
                'savedCompletionTokens' => $stats['savedCompletionTokens'],
                'lookupHits' => $stats['lookupHits'],
                'lookupMisses' => $stats['lookupMisses'],
                'hitRate' => $stats['hitRate'],
                // "Saved" tokens are provider tokens a hit avoided spending.
                'savedTokens' => $stats['savedPromptTokens'] + $stats['savedCompletionTokens'],
            ]);
        }

        if ($path === '/api/cache/config' && $req->isMethod('PUT')) {
            $body = [];
            try {
                $body = $req->json();
            } catch (\Throwable) {
                return Response::error('Invalid JSON', 400);
            }
            if (!array_key_exists('enabled', $body)) {
                return Response::error('`enabled` must be a boolean or null', 400);
            }
            $enabled = $body['enabled'];
            if ($enabled === null) {
                $cache->setEnabled(null);
            } elseif (is_bool($enabled)) {
                $cache->setEnabled($enabled);
            } else {
                return Response::error('`enabled` must be a boolean or null', 400);
            }
            return Response::json(['enabled' => $cache->enabled()]);
        }

        if ($path === '/api/cache' && $req->isMethod('DELETE')) {
            return Response::json(['cleared' => $cache->clear()]);
        }

        return Response::error('Not Found', 404, 'not_found');
    }
}
