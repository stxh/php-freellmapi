<?php
declare(strict_types=1);

/**
 * FreeLLMAPI PHP front controller.
 *
 * Single entry point for caddy/nginx + php-fpm (or php-cgi): serves the built
 * SPA from the web dir, and dispatches the API surface to the route handlers.
 * The app can be mounted at the web root or under a prefix such as
 * /php-freellmapi — a forwarded prefix is stripped before routing.
 */

require_once __DIR__ . '/src/bootstrap.php';

use Freellmapi\Lib\Auth;
use Freellmapi\Lib\HttpError;
use Freellmapi\Lib\Request;
use Freellmapi\Routes\AdminRoutes;
use Freellmapi\Routes\AnalyticsRoutes;
use Freellmapi\Routes\AnthropicRoutes;
use Freellmapi\Routes\AudioRoutes;
use Freellmapi\Routes\AuthRoutes;
use Freellmapi\Routes\BackupsRoutes;
use Freellmapi\Routes\CacheRoutes;
use Freellmapi\Routes\CompressionRoutes;
use Freellmapi\Routes\ClientProfilesRoutes;
use Freellmapi\Routes\DecisionsRoutes;
use Freellmapi\Routes\CompletionsRoutes;
use Freellmapi\Routes\ConversationsRoutes;
use Freellmapi\Routes\EmbeddingsRoutes;
use Freellmapi\Routes\FallbackRoutes;
use Freellmapi\Routes\GeminiRoutes;
use Freellmapi\Routes\HealthRoutes;
use Freellmapi\Routes\InferenceMediaRoutes;
use Freellmapi\Routes\KeysRoutes;
use Freellmapi\Routes\LogsRoutes;
use Freellmapi\Routes\MediaRoutes;
use Freellmapi\Routes\McpRoutes;
use Freellmapi\Routes\ModelsRoutes;
use Freellmapi\Routes\ModerationsRoutes;
use Freellmapi\Routes\PremiumRoutes;
use Freellmapi\Routes\ProfilesRoutes;
use Freellmapi\Routes\ResponsesRoutes;
use Freellmapi\Routes\ProxyRoutes;
use Freellmapi\Routes\SearchInferenceRoutes;
use Freellmapi\Routes\SearchRoutes;
use Freellmapi\Routes\SettingsRoutes;
use function Freellmapi\Routes\apply_cors;
use function Freellmapi\Routes\error_response;
use function Freellmapi\Routes\json_response;
use function Freellmapi\Routes\stream_sse;

$db = $GLOBALS['DB'];
$configuredWebDir = cfg()->webDir;

$req = Request::fromGlobals();
$method = $req->method;
$path = normalize_path($req);
// Remember what normalize_path() stripped — the mount — before the request
// object is rewritten to the stripped path (serve_static needs it later).
$GLOBALS['MOUNT'] = $path === $req->path
    ? ''
    : rtrim(substr($req->path, 0, strlen($req->path) - strlen($path)), '/');
if ($path !== $req->path) {
    $req = $req->withPath($path);
}

// ── CORS preflight ───────────────────────────────────────────────────────────
if ($method === 'OPTIONS') {
    apply_cors();
    http_response_code(204);
    return;
}

// ── Static assets + SPA fallback ─────────────────────────────────────────────
// Serve a real file from the web dir when present; otherwise, for non-API GET
// routes without an extension, fall back to index.html (client-side routing).
if ($method === 'GET' && !is_api_path($path)) {
    $webRoot = realpath($configuredWebDir);
    if ($webRoot !== false) {
        $rel = ltrim($path, '/');
        $candidate = $rel === '' ? $webRoot . '/index.html' : $webRoot . '/' . $rel;
        $realCandidate = realpath($candidate);
        if ($realCandidate !== false
            && is_file($realCandidate)
            && str_starts_with($realCandidate, $webRoot . DIRECTORY_SEPARATOR)
            && is_servable_static(substr(str_replace('\\', '/', $realCandidate), strlen($webRoot)))
        ) {
            serve_static($realCandidate, mount_prefix($req));
            return;
        }
        // A direct hit on the front controller (or the SPA entry) serves the app.
        if (basename($path) === 'index.php') {
            $index = $webRoot . '/index.html';
            if (is_file($index)) {
                serve_static($index, mount_prefix($req));
                return;
            }
        }
        // SPA fallback for extension-less routes.
        if (!str_contains(basename($path), '.')) {
            $index = $webRoot . '/index.html';
            if (is_file($index)) {
                serve_static($index, mount_prefix($req));
                return;
            }
        }
    }
}

// ── API / proxy routes ───────────────────────────────────────────────────────
// A chat completion walks up to 20 fallback hops and a streamed answer can run
// for minutes; PHP's default execution limit would fatal mid-request and the
// client would see a bare 500. 0 = no limit; FREEAPI_MAX_EXECUTION_SECONDS
// pins a finite ceiling for hosts whose FastCGI transport enforces its own.
$maxExecution = getenv('FREEAPI_MAX_EXECUTION_SECONDS');
set_time_limit(
    ($maxExecution !== false && ctype_digit(trim($maxExecution))) ? (int) trim($maxExecution) : 0
);
ignore_user_abort(false);

try {
    apply_cors();
    route_api($db, $method, $path, $req);
} catch (HttpError $e) {
    error_response($e->getMessage(), $e->type, $e->status, $e->errorCode);
} catch (\Throwable $e) {
    error_response('Internal error: ' . $e->getMessage(), 'server_error', 500);
}

// ─────────────────────────────────────────────────────────────────────────────

/** Strip a forwarded mount prefix (e.g. /php-freellmapi) from REQUEST_URI. */
function normalize_path(Request $req): string
{
    $path = $req->path;

    // FastCGI keeps the original REQUEST_URI when Caddy's handle_path /
    // strip_prefix rewrites the path, so collect every prefix we could be
    // mounted under and strip the first match.
    $prefixes = [];
    $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_PREFIX'] ?? ''), '/');
    if ($forwarded !== '') {
        $prefixes[] = '/' . $forwarded;
    }
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $scriptMount = rtrim(str_replace('\\', '/', dirname($script)), '/');
    if ($scriptMount !== '' && $scriptMount !== '.' && $scriptMount !== '/') {
        $prefixes[] = $scriptMount;
    }
    foreach (array_unique($prefixes) as $mount) {
        if ($mount !== '/' && ($path === $mount || str_starts_with($path, $mount . '/'))) {
            return substr($path, strlen($mount)) ?: '/';
        }
    }

    // Unknown mount (a proxy that neither rewrote SCRIPT_NAME nor sent
    // X-Forwarded-Prefix): strip leading segments until what remains is
    // something this app actually serves. Nothing here depends on what the
    // installation directory happens to be called.
    $segments = array_values(array_filter(explode('/', $path), static fn ($s) => $s !== ''));
    for ($i = 1; $i <= count($segments); $i++) {
        $candidate = '/' . implode('/', array_slice($segments, $i - 1));
        if (is_api_path($candidate) || $candidate === '/' || is_servable_static($candidate)) {
            return $candidate;
        }
    }
    return $path;
}

/**
 * The PHP app root also holds .env, the SQLite database and the PHP sources, so
 * only expose the built SPA payload (plus its precompressed siblings).
 */
function is_servable_static(string $relative): bool
{
    if (in_array($relative, ['/index.html', '/index.html.br', '/index.html.gz'], true)) {
        return true;
    }
    if (preg_match('#^/(favicon|icons)\.svg(\.(br|gz))?$#', $relative) === 1) {
        return true;
    }
    return str_starts_with($relative, '/assets/');
}

/** True for every request that must reach route_api(), never the SPA fallback. */
function is_api_path(string $path): bool
{
    return $path === '/api' || str_starts_with($path, '/api/')
        || $path === '/v1' || str_starts_with($path, '/v1/')
        || $path === '/v1beta' || str_starts_with($path, '/v1beta/')
        || str_starts_with($path, '/v1messages')
        || $path === '/mcp' || str_starts_with($path, '/mcp/')
        || in_array($path, ['/livez', '/readyz', '/ping'], true);
}

function route_api(\Freellmapi\Db\Db $db, string $method, string $path, Request $req): void
{
    // Health / debug (no auth)
    if ($path === '/api/ping' || $path === '/ping') {
        json_response(['status' => 'ok', 'timestamp' => gmdate('c')]);
        return;
    }
    // Operational status for uptime checks / orchestrators: truthful, and free
    // of secrets (booleans and counts only).
    if ($path === '/api/status' && $method === 'GET') {
        $dbOk = true;
        try {
            $db->prepare('SELECT 1')->get();
        } catch (\Throwable) {
            $dbOk = false;
        }
        $models = 0;
        $keys = 0;
        if ($dbOk) {
            try {
                $models = (int) ($db->prepare('SELECT COUNT(*) AS n FROM models WHERE enabled = 1')->get()['n'] ?? 0);
            } catch (\Throwable) {
            }
            try {
                $keys = (int) ($db->prepare('SELECT COUNT(*) AS n FROM api_keys WHERE enabled = 1')->get()['n'] ?? 0);
            } catch (\Throwable) {
            }
        }
        json_response([
            'status' => $dbOk ? 'ok' : 'unavailable',
            'version' => getenv('FREEAPI_VERSION') ?: null,
            'checks' => [
                'db' => $dbOk,
                'encryption_key' => \Freellmapi\Lib\Crypto::keyFingerprint() !== null,
                'openssl_cli' => \Freellmapi\Lib\Password::opensslAvailable(),
                'data_writable' => (function (): bool {
                    try {
                        $dir = cfg()->dataDir;
                        $probe = $dir . '/.write-probe';
                        $ok = @file_put_contents($probe, 'x') !== false;
                        @unlink($probe);
                        return $ok;
                    } catch (\Throwable) {
                        return false;
                    }
                })(),
            ],
            'models' => $models,
            'keys' => $keys,
            'sessions' => $dbOk ? (int) ($db->prepare('SELECT COUNT(*) AS n FROM sessions WHERE expires_at_ms > ' . (int) round(microtime(true) * 1000))->get()['n'] ?? 0) : 0,
            'time' => gmdate('c'),
        ], $dbOk ? 200 : 503);
        return;
    }

    if ($path === '/livez' || $path === '/readyz') {
        json_response(['status' => 'ok']);
        return;
    }

    // Dashboard auth routes (no session required — this IS the auth surface).
    if (str_starts_with($path, '/api/auth/')) {
        (new AuthRoutes($db))->handle($req)->send();
        return;
    }

    // Dashboard surfaces, one module per API prefix (session-gated inside, like
    // the Bun server's `/api/*` gate).
    if ($path === '/api/settings' || str_starts_with($path, '/api/settings/')) {
        (new SettingsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/models' || str_starts_with($path, '/api/models/')) {
        (new ModelsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/keys' || str_starts_with($path, '/api/keys/')) {
        (new KeysRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/health' || str_starts_with($path, '/api/health/')) {
        (new HealthRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/fallback' || str_starts_with($path, '/api/fallback/')) {
        (new FallbackRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/profiles' || str_starts_with($path, '/api/profiles/')) {
        (new ProfilesRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/analytics' || str_starts_with($path, '/api/analytics/')) {
        (new AnalyticsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/media' || str_starts_with($path, '/api/media/')) {
        (new MediaRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/embeddings' || str_starts_with($path, '/api/embeddings/')) {
        (new EmbeddingsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/logs' || str_starts_with($path, '/api/logs/')) {
        (new LogsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/conversations' || str_starts_with($path, '/api/conversations/')) {
        (new ConversationsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/client-profiles' || str_starts_with($path, '/api/client-profiles/')) {
        (new ClientProfilesRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/backups' || str_starts_with($path, '/api/backups/')) {
        (new BackupsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/search' || str_starts_with($path, '/api/search/')) {
        (new SearchRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/decisions' || str_starts_with($path, '/api/decisions/')) {
        (new DecisionsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/cache' || str_starts_with($path, '/api/cache/')) {
        (new CacheRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/compression' || str_starts_with($path, '/api/compression/')) {
        (new CompressionRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/api/premium' || str_starts_with($path, '/api/premium/')) {
        (new PremiumRoutes($db))->handle($req)->send();
        return;
    }

    if (str_starts_with($path, '/api/')) {
        (new AdminRoutes($db))->handle($req)->send();
        return;
    }

    // Gemini CLI / native Gemini wire surface.
    if ($path === '/v1beta' || str_starts_with($path, '/v1beta/')) {
        (new GeminiRoutes($db, new ProxyRoutes($db)))->handle($req);
        return;
    }

    // Anthropic Messages API and the Responses API (inference auth, handled inside).
    if ($path === '/v1/messages' || $path === '/v1/messages/count_tokens') {
        (new AnthropicRoutes($db))->handle($req);
        return;
    }

    if ($path === '/mcp') {
        (new McpRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/v1/search') {
        (new SearchInferenceRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/v1/audio/speech' || $path === '/v1/audio/transcriptions') {
        (new AudioRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/v1/completions') {
        (new CompletionsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/v1/moderations') {
        (new ModerationsRoutes($db))->handle($req)->send();
        return;
    }

    if ($path === '/v1/responses') {
        (new ResponsesRoutes($db))->handle($req)->send();
        return;
    }

    // Non-chat inference surfaces (inference auth, handled inside).
    if ($path === '/v1/embeddings' || $path === '/v1/images/generations') {
        (new InferenceMediaRoutes($db))->handle($req)->send();
        return;
    }

    // Search engines / decision models a /v1 caller can pin (inference auth,
    // handled inside each module).
    if ($path === '/v1/search/engines') {
        (new SearchRoutes($db))->handle($req)->send();
        return;
    }
    if ($path === '/v1/decisions/models' || $path === '/v1/decisions' || $path === '/v1/systemone') {
        (new DecisionsRoutes($db))->handle($req)->send();
        return;
    }

    // Inference credential gate for /v1/* (Bearer key, client profile, loopback).
    if (str_starts_with($path, '/v1/') || $path === '/v1') {
        $cred = Auth::resolveInference($db, $req);
        if ($cred === null) {
            error_response('Invalid API key', 'authentication_error', 401);
            return;
        }
        $req = $cred['systemPrompt'] !== null
            ? $req->withHeader('x-freellmapi-system-prompt', $cred['systemPrompt'])
            : $req;

        if ($path === '/v1/models' && $method === 'GET') {
            json_response((new ProxyRoutes($db))->models());
            return;
        }

        if ($path === '/v1/chat/completions' && $method === 'POST') {
            $raw = $req->raw();
            $body = json_decode($raw, true);
            if (!is_array($body) || !isset($body['messages']) || !is_array($body['messages']) || count($body['messages']) === 0) {
                error_response("Invalid request: 'messages' must be a non-empty array");
                return;
            }
            if ($cred['systemPrompt'] !== null) {
                $body['messages'] = Auth::applySystemPrompt($body['messages'], $cred['systemPrompt']);
            }
            $stream = ($body['stream'] ?? false) === true;

            $result = (new ProxyRoutes($db))->chatCompletions($body, $raw, $stream);
            $outcome = $result[0];
            $error = $result[1] ?? null;
            $statusFlag = $result[2] ?? null;
            if ($error !== null) {
                $status = is_int($statusFlag) ? $statusFlag : 502;
                $type = $status === 429 ? 'rate_limit_error'
                    : (in_array($status, [400, 413], true) ? 'invalid_request_error' : 'provider_error');
                $code = isset($result[3]) && is_string($result[3]) ? $result[3] : null;
                error_response($error, $type, $status, $code);
                return;
            }
            $routedVia = $outcome['routedVia'] ?? ($outcome['route']->platform . '/' . $outcome['route']->modelId);
            if (isset($outcome['stream'])) {
                stream_sse($outcome['stream'], $outcome['first'], [
                    'platform' => $outcome['route']->platform,
                    'modelId' => $outcome['route']->modelId,
                    'routedVia' => $routedVia,
                ]);
                return;
            }
            header('X-Routed-Via: ' . $routedVia);
            json_response($outcome['body']);
            return;
        }
    }

    error_response('Not found', 'not_found', 404);
}

function serve_static(string $file, string $mount = ''): void
{
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = [
        'html' => 'text/html; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'mjs' => 'application/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'map' => 'application/json',
        'txt' => 'text/plain; charset=utf-8',
    ][$ext] ?? 'application/octet-stream';

    header('Content-Type: ' . $mime);
    if ($ext === 'css') {
        // Font/asset URLs inside a stylesheet resolve against the stylesheet
        // itself, so a root-absolute url(/assets/…) escapes the mount. Strip the
        // leading slash path: the file already lives in <mount>/assets/.
        echo preg_replace('#url\(/[^)]*/([^/)]+?)([?#][^)]*)?\)#', 'url($1$2)', (string) file_get_contents($file));
        return;
    }
    if ($ext === 'html') {
        header('Cache-Control: no-cache');
    }
    if ($ext === 'css') {
        // Font/asset URLs inside a stylesheet resolve against the stylesheet
        // itself, so a root-absolute url(/assets/…) escapes the mount. Strip the
        // leading slash path: the file already lives in <mount>/assets/.
        echo preg_replace('#url\(/[^)]*/([^/)]+?)([?#][^)]*)?\)#', 'url($1$2)', (string) file_get_contents($file));
        return;
    }
    if ($ext === 'html') {
        echo adapt_spa_html((string) file_get_contents($file), $mount);
        return;
    }
    header('Content-Length: ' . (string) filesize($file));
    readfile($file);
}

/** The mount prefix normalize_path() stripped, or '' when the app is at / */
function mount_prefix(Request $req): string
{
    return (string) ($GLOBALS['MOUNT'] ?? '');
}

/**
 * Make the pre-built SPA work under ANY mount path without rebuilding it.
 *
 * The bundle is built with base '/', so its asset URLs and its API calls are
 * absolute-root paths. Three things happen here, all at serve time:
 *   - <base href="{mount}/"> so relative URLs resolve under the mount;
 *   - root-absolute asset references are made relative, so the <base> applies;
 *   - a fetch/XHR shim prefixes '/api' and '/v1' calls with the mount, which is
 *     what makes the bundle's baked-in absolute API paths land correctly.
 */
function adapt_spa_html(string $html, string $mount): string
{
    $prefix = $mount === '' ? '' : $mount;
    $shim = '<script>(function(){var M=' . json_encode($prefix) . ';window.__FLM_MOUNT__=M;'
        . 'if(M){var h=window.location.origin+M+"/";var b=document.head.querySelector("base");'
        . 'if(b){b.href=h;}else{b=document.createElement("base");b.href=h;document.head.insertBefore(b,document.head.firstChild);}}'
        . 'if(!M)return;'
        . 'function fix(u){return typeof u==="string"&&u.charAt(0)==="/"&&!u.startsWith(M+"/")&&(u==="/api"||u.startsWith("/api/")||u==="/v1"||u.startsWith("/v1/")||u.startsWith("/v1beta/")||u.startsWith("/livez")||u.startsWith("/readyz"))?M+u:u;}'
        . 'var f=window.fetch;window.fetch=function(i,o){try{if(typeof i==="string"){i=fix(i);}else if(i&&i.url){var u=fix(i.url);if(u!==i.url){i=new Request(u,i);}}}catch(e){}return f.call(this,i,o);};'
        . '})();</script>';

    if ($prefix !== '') {
        // Absolute-root asset references only resolve through <base> once relative.
        $html = preg_replace('#(src|href)="/(?:[^"]*/)?(assets/|favicon\.svg|icons\.svg)#', '$1="$2', $html) ?? $html;
    }
    $base = '';
    if ($prefix !== '') {
        $shim = '<script type="importmap">' . json_encode([
            'imports' => ['/assets/' => $prefix . '/assets/'],
        ]) . '</script>' . $shim;
    }

    if (stripos($html, '<head>') !== false) {
        return preg_replace('/<head>/i', '<head>' . $base . $shim, $html, 1) ?? $html;
    }
    return $base . $shim . $html;
}
