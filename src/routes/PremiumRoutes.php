<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;

/**
 * Premium stubs — the PHP port of server/src/routes/bun/premium.ts.
 *
 * This build has no premium backend; the dashboard expects these endpoints to
 * answer so the Premium page renders instead of erroring.
 *
 *   GET    /api/premium           status (delegated to AdminRoutes)
 *   POST   /api/premium/key       store a key
 *   DELETE /api/premium/key       forget it
 *   POST   /api/premium/sync      stub
 *   POST   /api/premium/portal    stub
 */
final class PremiumRoutes
{
    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        $path = $req->path;
        $method = $req->method;

        if ($path === '/api/premium/key') {
            Auth::requireSession($this->db, $req);

            if ($method === 'POST') {
                $body = [];
                try {
                    $body = $req->json();
                } catch (\Throwable) {
                    $body = [];
                }
                $key = is_string($body['key'] ?? null) ? trim((string) $body['key']) : '';
                if ($key === '') {
                    return Response::json(['success' => false, 'message' => 'Key required'], 400);
                }
                $this->db->prepare(
                    "INSERT INTO settings (key, value) VALUES ('premium_key', ?)
                     ON CONFLICT(key) DO UPDATE SET value = excluded.value"
                )->run($key);
                return Response::json(['success' => true]);
            }

            if ($method === 'DELETE') {
                $this->db->prepare("DELETE FROM settings WHERE key = 'premium_key'")->run();
                return Response::json(['success' => true]);
            }
        }

        if ($path === '/api/premium/sync' && $method === 'POST') {
            Auth::requireSession($this->db, $req);
            return Response::json(['success' => false, 'message' => 'Premium sync not available in this build']);
        }

        if ($path === '/api/premium/portal' && $method === 'POST') {
            Auth::requireSession($this->db, $req);
            return Response::json(['url' => '']);
        }

        // GET /api/premium keeps its existing implementation.
        return (new AdminRoutes($this->db))->handle($req);
    }
}
