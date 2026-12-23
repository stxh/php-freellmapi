<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * Dashboard settings surface — the PHP port of
 * server/src/routes/bun/settings.ts (plus the shapes the SPA actually reads:
 * the proxy panel's mapped object and the system-date mode).
 *
 *   GET|PUT /api/settings/update-check              auto update reminder
 *   GET|PUT /api/settings/enable-mcp                /mcp surface toggle
 *   GET|PUT /api/settings/min-reliability-floor     router reliability floor
 *   GET|PUT /api/settings/provider-moment-attribution
 *   GET     /api/settings/api-key | POST .../regenerate
 *   GET|PUT /api/settings/proxy | POST /api/settings/proxy/test
 *   GET|PUT /api/settings/compression
 *   GET|PUT /api/settings/fusion
 *   GET|PUT /api/settings/unify
 *   GET|PUT /api/settings/anthropic-map | gemini-map
 *   GET|PUT /api/settings/agent-compatibility
 *   GET|PUT /api/settings/system-date
 *   GET|POST /api/settings/url-tokens   DELETE /api/settings/url-tokens/:id
 *   GET     /api/settings/version
 */
final class SettingsRoutes
{
    private const ROUTING_STRATEGIES = ['priority', 'balanced', 'smartest', 'fastest', 'reliable', 'custom', 'decision'];
    private const COMPRESSION_MODES = ['off', 'lossless', 'standard', 'aggressive'];
    private const SYSTEM_DATE_MODES = ['off', 'web_search', 'always'];
    private const OLLAMA_MODES = ['off', 'open-loopback', 'key-required'];

    private const COMPRESSION_ENGINE_DEFAULTS = [
        'dedup' => ['enabled' => true, 'minBlockChars' => 80, 'minBlockLines' => 3],
        'lite' => ['enabled' => true],
        'read-lifecycle' => ['enabled' => true],
        'toolfilter' => [
            'enabled' => true,
            'intensity' => 'standard',
            'maxLinesPerResult' => 120,
            'maxCharsPerResult' => 12_000,
            'disabledFilters' => [],
        ],
        'jsoncompact' => ['enabled' => true, 'minRows' => 8],
        'relevance' => ['enabled' => true, 'maxChars' => 18_000],
        'aging' => ['enabled' => true, 'liveTurns' => 3, 'condenseAfterTurns' => 8],
        'hard-budget' => ['enabled' => true],
    ];

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $path = $req->path;
        $method = $req->method;

        switch ($path) {
            case '/api/settings/version':
                if ($method === 'GET') {
                    return Response::json(['version' => $this->appVersion()]);
                }
                break;

            case '/api/settings/api-key':
                if ($method === 'GET') {
                    return Response::json(['apiKey' => Auth::unifiedKey($this->db)]);
                }
                break;

            case '/api/settings/api-key/regenerate':
                if ($method === 'POST') {
                    return Response::json(['apiKey' => Auth::regenerateUnifiedKey($this->db)]);
                }
                break;

            case '/api/settings/update-check':
                if ($method === 'GET') {
                    return Response::json(['enabled' => $this->setting('update_check_enabled') === '1']);
                }
                if ($method === 'PUT') {
                    $enabled = $this->requireBool($req, 'enabled', 'update check');
                    if ($enabled instanceof Response) {
                        return $enabled;
                    }
                    $this->writeSetting('update_check_enabled', $enabled ? '1' : '0');
                    return Response::json(['enabled' => $enabled]);
                }
                break;

            case '/api/settings/enable-mcp':
                if ($method === 'GET') {
                    // Fresh installs default off; an install that stored the
                    // flag keeps whatever it stored.
                    return Response::json(['enabled' => $this->setting('enable_mcp') === '1']);
                }
                if ($method === 'PUT') {
                    $enabled = $this->requireBool($req, 'enabled', 'MCP');
                    if ($enabled instanceof Response) {
                        return $enabled;
                    }
                    $this->writeSetting('enable_mcp', $enabled ? '1' : '0');
                    return Response::json(['enabled' => $enabled]);
                }
                break;

            case '/api/settings/min-reliability-floor':
                if ($method === 'GET') {
                    return Response::json(['floor' => $this->reliabilityFloor()]);
                }
                if ($method === 'PUT') {
                    $body = $req->json();
                    if (!array_key_exists('floor', $body)) {
                        return Response::error('Invalid min-reliability-floor: send {"floor": 0..1 | null}', 400);
                    }
                    $floor = $body['floor'];
                    if ($floor === null) {
                        $this->db->prepare("DELETE FROM settings WHERE key = 'routing_min_reliability_floor'")->run();
                        return Response::json(['floor' => null]);
                    }
                    if (!is_numeric($floor) || (float) $floor < 0 || (float) $floor > 1) {
                        return Response::error('Invalid min-reliability-floor: floor must be between 0 and 1', 400);
                    }
                    $this->writeSetting('routing_min_reliability_floor', (string) (float) $floor);
                    return Response::json(['floor' => (float) $floor]);
                }
                break;

            case '/api/settings/provider-moment-attribution':
                if ($method === 'GET') {
                    return Response::json(['enabled' => $this->providerMomentAttribution()]);
                }
                if ($method === 'PUT') {
                    $body = $req->json();
                    if (!array_key_exists('enabled', $body) || !is_bool($body['enabled'])) {
                        return Response::error('Invalid provider-moment-attribution: send {"enabled": true|false}', 400);
                    }
                    $this->writeSetting('routing_provider_moment_attribution', $body['enabled'] ? '1' : '0');
                    return Response::json(['enabled' => $body['enabled']]);
                }
                break;

            case '/api/settings/proxy':
                if ($method === 'GET') {
                    return Response::json($this->proxySettings());
                }
                if ($method === 'PUT') {
                    return $this->saveProxySettings($req);
                }
                break;

            case '/api/settings/proxy/test':
                if ($method === 'POST') {
                    return Response::json($this->testProxy($req));
                }
                break;

            case '/api/settings/compression':
                if ($method === 'GET') {
                    return Response::json($this->compressionConfig());
                }
                if ($method === 'PUT') {
                    return $this->saveCompressionConfig($req);
                }
                break;

            case '/api/settings/fusion':
                if ($method === 'GET') {
                    return Response::json([
                        'config' => $this->savedFusionConfig(),
                        'maxK' => $this->fusionMaxK(),
                    ]);
                }
                if ($method === 'PUT') {
                    return $this->saveFusionConfig($req);
                }
                break;

            case '/api/settings/unify':
                if ($method === 'GET') {
                    return Response::json([
                        'enabled' => $this->unifyEnabled(),
                        'overrides' => $this->unifyOverrides(),
                    ]);
                }
                if ($method === 'PUT') {
                    return $this->saveUnifySettings($req);
                }
                break;

            case '/api/settings/anthropic-map':
                if ($method === 'GET') {
                    return Response::json(['map' => $this->modelMap('anthropic_model_map', ['default', 'opus', 'sonnet', 'haiku'])]);
                }
                if ($method === 'PUT') {
                    return $this->saveModelMap($req, 'anthropic_model_map', ['default', 'opus', 'sonnet', 'haiku']);
                }
                break;

            case '/api/settings/gemini-map':
                if ($method === 'GET') {
                    return Response::json(['map' => $this->modelMap('gemini_model_map', ['default', 'pro', 'flash', 'flashLite'])]);
                }
                if ($method === 'PUT') {
                    return $this->saveModelMap($req, 'gemini_model_map', ['default', 'pro', 'flash', 'flashLite']);
                }
                break;

            case '/api/settings/agent-compatibility':
                if ($method === 'GET') {
                    return Response::json($this->agentCompatibility());
                }
                if ($method === 'PUT') {
                    return $this->saveAgentCompatibility($req);
                }
                break;

            case '/api/settings/system-date':
                if ($method === 'GET') {
                    return Response::json(['mode' => $this->systemDateMode()]);
                }
                if ($method === 'PUT') {
                    $body = $req->json();
                    $mode = $this->stringAt($body, 'mode');
                    if ($mode === null || !in_array($mode, self::SYSTEM_DATE_MODES, true)) {
                        return Response::error('Invalid system date mode: expected off | web_search | always', 400);
                    }
                    $this->writeSetting('inject_system_date', $mode);
                    return Response::json(['mode' => $mode]);
                }
                break;

            case '/api/settings/url-tokens':
                if ($method === 'GET') {
                    return Response::json(['tokens' => $this->listUrlTokens()]);
                }
                if ($method === 'POST') {
                    return $this->mintUrlToken($req);
                }
                break;
        }

        if (preg_match('#^/api/settings/url-tokens/(\d+)$#', $path, $m) === 1 && $method === 'DELETE') {
            $id = (int) $m[1];
            $changes = $this->db->prepare(
                "UPDATE url_tokens SET revoked_at = datetime('now') WHERE id = ? AND revoked_at IS NULL"
            )->run($id);
            if (($changes['changes'] ?? 0) < 1) {
                return Response::error('Active URL token not found', 404, 'not_found_error');
            }
            return new Response(204, [], '');
        }

        return Response::error('Not found', 404, 'not_found');
    }

    // ── Small settings helpers ────────────────────────────────────────────

    private function setting(string $key): ?string
    {
        $row = $this->db->prepare('SELECT value FROM settings WHERE key = ?')->get($key);
        return $row ? (string) $row['value'] : null;
    }

    private function writeSetting(string $key, string $value): void
    {
        $this->db->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        )->run($key, $value);
    }

    private function deleteSetting(string $key): void
    {
        $this->db->prepare('DELETE FROM settings WHERE key = ?')->run($key);
    }

    /** @return bool|Response */
    private function requireBool(Request $req, string $field, string $label)
    {
        $body = $req->json();
        if (!array_key_exists($field, $body) || !is_bool($body[$field])) {
            return Response::error('Invalid ' . $label . ' setting: send {"' . $field . '": true|false}', 400);
        }
        return $body[$field];
    }

    private function stringAt(array $body, string $field): ?string
    {
        $value = $body[$field] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function appVersion(): ?string
    {
        $env = getenv('FREEAPI_VERSION');
        if ($env !== false && trim($env) !== '') {
            return trim($env);
        }
        $dir = dirname(__DIR__, 2);
        for ($i = 0; $i < 6; $i++) {
            $file = $dir . '/desktop/package.json';
            if (is_file($file)) {
                $raw = @file_get_contents($file);
                if ($raw !== false) {
                    $parsed = json_decode($raw, true);
                    if (is_array($parsed) && isset($parsed['version']) && is_string($parsed['version']) && trim($parsed['version']) !== '') {
                        return trim($parsed['version']);
                    }
                }
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        return null;
    }

    // ── Router-facing toggles ─────────────────────────────────────────────

    private function reliabilityFloor(): ?float
    {
        $raw = $this->setting('routing_min_reliability_floor');
        if ($raw === null || !is_numeric($raw)) {
            return null;
        }
        $n = (float) $raw;
        return ($n >= 0 && $n <= 1) ? $n : null;
    }

    private function providerMomentAttribution(): bool
    {
        $env = getenv('ROUTER_PROVIDER_MOMENT_ATTRIBUTION');
        $stored = $this->setting('routing_provider_moment_attribution');
        if ($stored !== null) {
            return $stored === '1';
        }
        return $env !== false && in_array(strtolower(trim($env)), ['1', 'true', 'on', 'yes'], true);
    }

    // ── Proxy ─────────────────────────────────────────────────────────────

    /** @return array<string,mixed> the shape components/keys/proxy-settings-section.tsx reads */
    private function proxySettings(): array
    {
        $url = $this->setting('proxy_url');
        if ($url === null || $url === '') {
            $env = getenv('PROXY_URL');
            $url = ($env !== false && trim($env) !== '') ? trim($env) : '';
        }
        $mode = $this->setting('proxy_mode');
        if ($mode === null || !in_array($mode, ['forward', 'reverse'], true)) {
            $envMode = getenv('PROXY_MODE');
            $mode = ($envMode !== false && in_array(strtolower(trim($envMode)), ['forward', 'reverse'], true))
                ? strtolower(trim($envMode))
                : 'forward';
        }
        $bypassRaw = $this->setting('proxy_bypass') ?? '';
        $bypass = array_values(array_filter(array_map(
            static fn (string $p): string => strtolower(trim($p)),
            explode(',', $bypassRaw)
        ), static fn (string $p): bool => $p !== ''));

        $tokenRow = $this->setting('fetch_relay_token');
        $envToken = getenv('FETCH_RELAY_TOKEN');

        return [
            'proxyUrl' => $url,
            'proxyMode' => $mode,
            'fetchRelayTokenConfigured' => ($tokenRow !== null && $tokenRow !== '')
                || ($envToken !== false && trim($envToken) !== ''),
            'enabled' => $url !== '',
            'bypassPlatforms' => $bypass,
            'active' => $url !== '',
        ];
    }

    private function saveProxySettings(Request $req): Response
    {
        $body = $req->json();

        if (array_key_exists('proxyUrl', $body)) {
            $url = is_string($body['proxyUrl']) ? trim($body['proxyUrl']) : '';
            if ($url === '') {
                $this->deleteSetting('proxy_url');
            } else {
                if (preg_match('#^(https?|socks5h?)://#i', $url) !== 1) {
                    return Response::error('proxyUrl must start with http://, https://, socks4:// or socks5://', 400);
                }
                $this->writeSetting('proxy_url', $url);
            }
        }

        if (array_key_exists('proxyMode', $body)) {
            $mode = is_string($body['proxyMode']) ? strtolower(trim($body['proxyMode'])) : '';
            if (!in_array($mode, ['forward', 'reverse'], true)) {
                return Response::error('proxyMode must be "forward" or "reverse"', 400);
            }
            $this->writeSetting('proxy_mode', $mode);
        }

        if (array_key_exists('bypassPlatforms', $body)) {
            $list = $body['bypassPlatforms'];
            if (!is_array($list)) {
                return Response::error('bypassPlatforms must be an array of platform ids', 400);
            }
            $clean = [];
            foreach ($list as $platform) {
                if (is_string($platform) && trim($platform) !== '') {
                    $clean[strtolower(trim($platform))] = true;
                }
            }
            $value = implode(',', array_keys($clean));
            if ($value === '') {
                $this->deleteSetting('proxy_bypass');
            } else {
                $this->writeSetting('proxy_bypass', $value);
            }
        }

        if (array_key_exists('fetchRelayToken', $body)) {
            $token = is_string($body['fetchRelayToken']) ? trim($body['fetchRelayToken']) : '';
            if ($token === '') {
                $this->deleteSetting('fetch_relay_token');
            } else {
                // Stored as-is; the relay client base64url-encodes it on use.
                $this->writeSetting('fetch_relay_token', $token);
            }
        }

        return Response::json($this->proxySettings());
    }

    /** @return array<string,mixed> {ok, latencyMs, status?, error?, target} */
    private function testProxy(Request $req): array
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            $body = [];
        }
        $proxyUrl = is_string($body['proxyUrl'] ?? null) ? trim((string) $body['proxyUrl']) : '';
        if ($proxyUrl === '') {
            $proxyUrl = $this->proxySettings()['proxyUrl'];
        }

        $target = trim((string) (getenv('PROXY_TEST_URL') ?: 'https://api.groq.com/openai/v1/models'));
        $startedAt = Support::nowMs();

        $ch = curl_init($target);
        $options = [
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];
        if ($proxyUrl !== '') {
            $options[CURLOPT_PROXY] = $proxyUrl;
            $options[CURLOPT_PROXYTYPE] = str_starts_with(strtolower($proxyUrl), 'socks5')
                ? CURLPROXY_SOCKS5_HOSTNAME
                : (str_starts_with(strtolower($proxyUrl), 'socks4') ? CURLPROXY_SOCKS4 : CURLPROXY_HTTP);
        }
        curl_setopt_array($ch, \Freellmapi\Lib\Net::curlOptions() + $options);
        $bodyOut = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $latency = Support::nowMs() - $startedAt;
        if ($bodyOut === false) {
            return ['ok' => false, 'latencyMs' => $latency, 'error' => $error !== '' ? $error : 'transport error', 'target' => $target];
        }
        // Any HTTP answer proves the proxy carried the request; 401/403 from the
        // target endpoint is a successful tunnel.
        $ok = $status > 0;
        return [
            'ok' => $ok,
            'latencyMs' => $latency,
            'status' => $status,
            'error' => $ok ? null : 'no HTTP response',
            'target' => $target,
        ];
    }

    // ── Compression ───────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function compressionConfig(): array
    {
        $raw = $this->setting('compression');
        $stored = $raw !== null && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($stored)) {
            $stored = [];
        }

        $engines = [];
        foreach (self::COMPRESSION_ENGINE_DEFAULTS as $id => $defaults) {
            $engines[$id] = array_merge($defaults, is_array($stored['engines'][$id] ?? null) ? $stored['engines'][$id] : []);
        }
        foreach (($stored['engines'] ?? []) as $id => $config) {
            if (!isset($engines[$id]) && is_array($config)) {
                $engines[$id] = $config + ['enabled' => true];
            }
        }

        $mode = is_string($stored['mode'] ?? null) && in_array($stored['mode'], self::COMPRESSION_MODES, true)
            ? $stored['mode']
            : $this->envCompressionMode();

        $out = [
            'mode' => $mode,
            'engines' => $engines,
            'trustProjectFilters' => (bool) ($stored['trustProjectFilters'] ?? false),
            'prefixFreeze' => (bool) ($stored['prefixFreeze'] ?? true),
        ];
        if (isset($stored['autoTriggerEstTokens']) && is_numeric($stored['autoTriggerEstTokens'])) {
            $out['autoTriggerEstTokens'] = (int) $stored['autoTriggerEstTokens'];
        }
        if (isset($stored['targetTokens']) && is_numeric($stored['targetTokens'])) {
            $out['targetTokens'] = (int) $stored['targetTokens'];
        }
        return $out;
    }

    private function envCompressionMode(): string
    {
        $env = getenv('FREELLMAPI_COMPRESSION');
        $mode = $env !== false ? strtolower(trim($env)) : '';
        return in_array($mode, self::COMPRESSION_MODES, true) ? $mode : 'off';
    }

    private function saveCompressionConfig(Request $req): Response
    {
        $patch = $req->json();
        $current = $this->compressionConfig();

        if (array_key_exists('mode', $patch)) {
            if (!is_string($patch['mode']) || !in_array($patch['mode'], self::COMPRESSION_MODES, true)) {
                return Response::error('Invalid compression config: mode must be one of ' . implode('|', self::COMPRESSION_MODES), 400);
            }
            $current['mode'] = $patch['mode'];
        }
        if (array_key_exists('engines', $patch)) {
            if (!is_array($patch['engines'])) {
                return Response::error('Invalid compression config: engines must be an object', 400);
            }
            foreach ($patch['engines'] as $id => $config) {
                if (!is_array($config)) {
                    return Response::error('Invalid compression config: engine "' . $id . '" must be an object', 400);
                }
                $current['engines'][$id] = array_merge($current['engines'][$id] ?? [], $config);
            }
        }
        foreach (['autoTriggerEstTokens', 'targetTokens'] as $field) {
            if (!array_key_exists($field, $patch)) {
                continue;
            }
            $value = $patch[$field];
            if ($value === null) {
                unset($current[$field]);
                continue;
            }
            if (!is_numeric($value) || (int) $value <= 0) {
                return Response::error('Invalid compression config: ' . $field . ' must be a positive integer or null', 400);
            }
            $current[$field] = (int) $value;
        }
        foreach (['trustProjectFilters', 'prefixFreeze'] as $field) {
            if (array_key_exists($field, $patch)) {
                $current[$field] = Support::bool($patch[$field]);
            }
        }

        $this->writeSetting('compression', json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        return Response::json($current);
    }

    // ── Fusion ────────────────────────────────────────────────────────────

    private function fusionMaxK(): int
    {
        $raw = $this->setting('fusion_max_k');
        $n = $raw !== null && ctype_digit(trim($raw)) ? (int) trim($raw) : 8;
        return max(1, min($n, 8));
    }

    private function fusionDefaultK(): int
    {
        $raw = $this->setting('fusion_default_k');
        $n = $raw !== null && ctype_digit(trim($raw)) ? (int) trim($raw) : 4;
        return max(1, min($n, $this->fusionMaxK()));
    }

    /** @return array<string,mixed> */
    private function savedFusionConfig(): array
    {
        $raw = $this->setting('fusion_config');
        if ($raw !== null && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && $this->validFusionConfig($decoded)) {
                return [
                    'mode' => $decoded['mode'],
                    'models' => array_values($decoded['models'] ?? []),
                    'judge' => $decoded['judge'] ?? null,
                    'k' => (int) $decoded['k'],
                    'strategy' => $decoded['strategy'],
                    'expose_panel' => (bool) $decoded['expose_panel'],
                ];
            }
        }
        return [
            'mode' => 'auto',
            'models' => [],
            'judge' => null,
            'k' => $this->fusionDefaultK(),
            'strategy' => 'synthesize',
            'expose_panel' => false,
        ];
    }

    private function validFusionConfig(array $config): bool
    {
        return in_array($config['mode'] ?? null, ['auto', 'explicit'], true)
            && is_numeric($config['k'] ?? null) && (int) $config['k'] > 0
            && in_array($config['strategy'] ?? null, ['synthesize', 'best_of'], true);
    }

    private function saveFusionConfig(Request $req): Response
    {
        $body = $req->json();
        if (!$this->validFusionConfig($body)) {
            return Response::error(
                'Invalid fusion config: expected {mode: auto|explicit, k: int>0, strategy: synthesize|best_of}',
                400
            );
        }
        $models = [];
        foreach (($body['models'] ?? []) as $model) {
            if (is_string($model) && trim($model) !== '') {
                $models[trim($model)] = true;
            }
        }
        $maxK = $this->fusionMaxK();
        $judge = is_string($body['judge'] ?? null) && trim((string) $body['judge']) !== '' ? trim((string) $body['judge']) : null;

        $normalized = [
            'mode' => $body['mode'],
            'models' => array_slice(array_keys($models), 0, $maxK),
            'judge' => $judge,
            'k' => max(1, min((int) $body['k'], $maxK)),
            'strategy' => $body['strategy'],
            'expose_panel' => Support::bool($body['expose_panel'] ?? false),
        ];
        $this->writeSetting('fusion_config', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        return Response::json(['config' => $normalized, 'maxK' => $maxK]);
    }

    // ── Unify ─────────────────────────────────────────────────────────────

    private function unifyEnabled(): bool
    {
        $stored = $this->setting('unify_models_enabled');
        return $stored === null ? true : $stored === '1';
    }

    /** @return array{merges:array<int,mixed>,splits:array<int,mixed>} */
    private function unifyOverrides(): array
    {
        $raw = $this->setting('model_unify_overrides');
        if ($raw === null || trim($raw) === '') {
            return ['merges' => [], 'splits' => []];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['merges' => [], 'splits' => []];
        }
        return [
            'merges' => is_array($decoded['merges'] ?? null) ? array_values($decoded['merges']) : [],
            'splits' => is_array($decoded['splits'] ?? null) ? array_values($decoded['splits']) : [],
        ];
    }

    private function saveUnifySettings(Request $req): Response
    {
        $body = $req->json();

        if (array_key_exists('enabled', $body)) {
            $this->writeSetting('unify_models_enabled', Support::bool($body['enabled']) ? '1' : '0');
        }

        if (array_key_exists('overrides', $body)) {
            $overrides = $body['overrides'];
            if (!is_array($overrides)) {
                return Response::error('Invalid unify overrides: expected an object', 400);
            }
            $merges = [];
            foreach (($overrides['merges'] ?? []) as $merge) {
                if (!is_array($merge) || !is_string($merge['into'] ?? null) || trim((string) $merge['into']) === '') {
                    return Response::error('Invalid unify overrides: each merge needs a non-empty "into"', 400);
                }
                $keys = [];
                foreach (($merge['keys'] ?? []) as $key) {
                    if (is_string($key) && trim($key) !== '') {
                        $keys[] = trim($key);
                    }
                }
                if (count($keys) === 0) {
                    return Response::error('Invalid unify overrides: each merge needs at least one key', 400);
                }
                $merges[] = ['into' => trim((string) $merge['into']), 'keys' => $keys];
            }
            $splits = [];
            foreach (($overrides['splits'] ?? []) as $split) {
                if (!is_array($split) || !is_string($split['member'] ?? null) || trim((string) $split['member']) === '') {
                    return Response::error('Invalid unify overrides: each split needs a non-empty "member"', 400);
                }
                $entry = ['member' => trim((string) $split['member'])];
                if (isset($split['groupKey']) && is_string($split['groupKey']) && trim($split['groupKey']) !== '') {
                    $entry['groupKey'] = trim($split['groupKey']);
                }
                $splits[] = $entry;
            }
            $this->writeSetting(
                'model_unify_overrides',
                json_encode(['merges' => $merges, 'splits' => $splits], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'
            );
        }

        return Response::json([
            'enabled' => $this->unifyEnabled(),
            'overrides' => $this->unifyOverrides(),
        ]);
    }

    // ── Claude / Gemini family maps ───────────────────────────────────────

    /**
     * @param list<string> $families
     * @return array<string,string>
     */
    private function modelMap(string $settingKey, array $families): array
    {
        $raw = $this->setting($settingKey);
        $decoded = $raw !== null ? json_decode($raw, true) : null;
        $out = [];
        foreach ($families as $family) {
            $value = is_array($decoded) ? ($decoded[$family] ?? null) : null;
            $out[$family] = is_string($value) && $value !== '' ? $value : 'auto';
        }
        return $out;
    }

    /** @param list<string> $families */
    private function saveModelMap(Request $req, string $settingKey, array $families): Response
    {
        $patch = $req->json();
        $current = $this->modelMap($settingKey, $families);
        $unknown = array_diff(array_keys($patch), $families);
        if (count($unknown) > 0) {
            return Response::error(
                'Unknown ' . $settingKey . ' field(s): ' . implode(', ', $unknown),
                400
            );
        }
        foreach ($families as $family) {
            if (!array_key_exists($family, $patch)) {
                continue;
            }
            $value = $patch[$family];
            if (!is_string($value) || trim($value) === '') {
                return Response::error($family . ' must be a non-empty model id or "auto"', 400);
            }
            $current[$family] = trim($value);
        }
        $this->writeSetting($settingKey, json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        return Response::json(['map' => $current]);
    }

    // ── Agent compatibility ───────────────────────────────────────────────

    /** @return array{ollamaEmulation:string,exposeClaudeDiscoveryAliases:bool} */
    private function agentCompatibility(): array
    {
        $mode = $this->setting('ollama_emulation');
        return [
            'ollamaEmulation' => in_array($mode, self::OLLAMA_MODES, true) ? (string) $mode : 'off',
            'exposeClaudeDiscoveryAliases' => $this->setting('expose_cc_discovery_aliases') === '1',
        ];
    }

    private function saveAgentCompatibility(Request $req): Response
    {
        $patch = $req->json();
        $unknown = array_diff(array_keys($patch), ['ollamaEmulation', 'exposeClaudeDiscoveryAliases']);
        if (count($unknown) > 0) {
            return Response::error('Unknown agent compatibility field(s): ' . implode(', ', $unknown), 400);
        }
        if (array_key_exists('ollamaEmulation', $patch)) {
            if (!is_string($patch['ollamaEmulation']) || !in_array($patch['ollamaEmulation'], self::OLLAMA_MODES, true)) {
                return Response::error('ollamaEmulation must be one of ' . implode('|', self::OLLAMA_MODES), 400);
            }
            $this->writeSetting('ollama_emulation', $patch['ollamaEmulation']);
        }
        if (array_key_exists('exposeClaudeDiscoveryAliases', $patch)) {
            $this->writeSetting(
                'expose_cc_discovery_aliases',
                Support::bool($patch['exposeClaudeDiscoveryAliases']) ? '1' : '0'
            );
        }
        return Response::json($this->agentCompatibility());
    }

    // ── System date ───────────────────────────────────────────────────────

    private function systemDateMode(): string
    {
        $stored = $this->setting('inject_system_date');
        if ($stored !== null && in_array($stored, self::SYSTEM_DATE_MODES, true)) {
            return $stored;
        }
        $env = getenv('FREELLMAPI_INJECT_SYSTEM_DATE');
        $mode = $env !== false ? strtolower(trim($env)) : '';
        return in_array($mode, self::SYSTEM_DATE_MODES, true) ? $mode : 'off';
    }

    // ── URL tokens ────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    private function listUrlTokens(): array
    {
        $rows = $this->db->prepare(
            'SELECT id, label, token_prefix, created_at, last_used_at, revoked_at
               FROM url_tokens
              ORDER BY id DESC'
        )->all();
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'label' => (string) ($r['label'] ?? ''),
            'tokenPrefix' => (string) ($r['token_prefix'] ?? ''),
            'createdAt' => $r['created_at'] ?? null,
            'lastUsedAt' => $r['last_used_at'] ?? null,
            'revokedAt' => $r['revoked_at'] ?? null,
        ], $rows);
    }

    private function mintUrlToken(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            $body = [];
        }
        $label = is_string($body['label'] ?? null) ? trim($body['label']) : '';
        if (strlen($label) > 120) {
            return Response::error('Invalid URL token label', 400);
        }

        $token = 'flmurl_' . rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $prefix = substr($token, 0, 12) . '…';
        $result = $this->db->prepare(
            'INSERT INTO url_tokens (token_hash, label, token_prefix) VALUES (?, ?, ?)'
        )->run(hash('sha256', $token), $label, $prefix);
        $id = (int) ($result['lastInsertRowid'] ?? 0);

        $row = $id > 0
            ? $this->db->prepare('SELECT id, label, token_prefix, created_at, last_used_at, revoked_at FROM url_tokens WHERE id = ?')->get($id)
            : null;

        return Response::json([
            'id' => $id,
            'label' => (string) ($row['label'] ?? $label),
            'tokenPrefix' => (string) ($row['token_prefix'] ?? $prefix),
            'createdAt' => $row['created_at'] ?? null,
            'lastUsedAt' => $row['last_used_at'] ?? null,
            'revokedAt' => $row['revoked_at'] ?? null,
            'token' => $token,
        ], 201);
    }
}
