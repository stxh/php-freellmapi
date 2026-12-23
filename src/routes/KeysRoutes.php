<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Crypto;
use Freellmapi\Lib\Password;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;
use Freellmapi\Providers\ProviderError;
use Freellmapi\Providers\Registry;

/**
 * Provider credentials for the dashboard — the PHP port of
 * server/src/routes/bun/keys.ts.
 *
 *   GET    /api/keys                       list (delegated to AdminRoutes)
 *   GET    /api/keys/providers             provider checklist
 *   POST   /api/keys                       add a platform key
 *   POST   /api/keys/custom                register a custom OpenAI-compatible endpoint
 *   GET    /api/keys/export                plaintext export (json|env|csv, re-auth)
 *   POST   /api/keys/preview               parse uploaded files, flag duplicates
 *   POST   /api/keys/import-selected       import the previewed selection
 *   GET    /api/keys/keyless-available     keyless platforms not configured yet
 *   POST   /api/keys/keyless-available/enable | /dismiss
 *   PATCH  /api/keys/:id                   label / enabled / per-key model scope
 *   DELETE /api/keys/:id | /api/keys/:id/cooldowns
 *   POST   /api/keys/:id/toggle | /api/keys/:id/reveal
 *   PATCH  /api/keys/platform/:platform    enable or disable every key of a platform
 *   POST   /api/keys/custom/discover-models | /api/keys/custom/probe
 */
final class KeysRoutes
{
    private const DISMISSED_KEYLESS_SETTING = 'keyless_available_dismissed';
    private const MAX_MODEL_SCOPE_ENTRIES = 100;
    private const MAX_MODEL_SCOPE_LENGTH = 200;
    private const DISCOVERY_TIMEOUT_SECONDS = 20;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        // The listing itself lives with the rest of the dashboard reads.
        if ($req->path === '/api/keys' && $req->method === 'GET') {
            return (new AdminRoutes($this->db))->handle($req);
        }

        Auth::requireSession($this->db, $req);
        $path = $req->path;
        $method = $req->method;

        if ($path === '/api/keys/providers' && $method === 'GET') {
            return Response::json($this->providers());
        }

        if ($path === '/api/keys' && $method === 'POST') {
            return $this->addKey($req);
        }

        if ($path === '/api/keys/custom' && $method === 'POST') {
            return $this->addCustomEndpoint($req);
        }

        if ($path === '/api/keys/export' && $method === 'GET') {
            return $this->export($req);
        }

        if ($path === '/api/keys/preview' && $method === 'POST') {
            return $this->preview($req);
        }

        if ($path === '/api/keys/import-selected' && $method === 'POST') {
            return $this->importSelected($req);
        }

        if ($path === '/api/keys/discovered-models' && $method === 'POST') {
            return $this->registerDiscovered($req);
        }

        if ($path === '/api/keys/keyless-available' && $method === 'GET') {
            return Response::json(['platforms' => $this->keylessAvailable()]);
        }

        if (preg_match('#^/api/keys/keyless-available/(enable|dismiss)$#', $path, $m) === 1 && $method === 'POST') {
            return $this->keylessAction($req, $m[1]);
        }

        if ($path === '/api/keys/custom/discover-models' && $method === 'POST') {
            return $this->discoverModels($req);
        }

        if ($path === '/api/keys/custom/probe' && $method === 'POST') {
            return $this->probeEndpoint($req);
        }

        if (preg_match('#^/api/keys/platform/([A-Za-z0-9_-]+)$#', $path, $m) === 1 && $method === 'PATCH') {
            return $this->togglePlatform($req, $m[1]);
        }

        if (preg_match('#^/api/keys/(\d+)/cooldowns$#', $path, $m) === 1 && $method === 'DELETE') {
            return $this->clearCooldowns((int) $m[1]);
        }

        if (preg_match('#^/api/keys/(\d+)/toggle$#', $path, $m) === 1 && $method === 'POST') {
            return $this->toggleKey((int) $m[1]);
        }

        if (preg_match('#^/api/keys/(\d+)/reveal$#', $path, $m) === 1 && $method === 'POST') {
            return $this->reveal($req, (int) $m[1]);
        }

        if (preg_match('#^/api/keys/(\d+)$#', $path, $m) === 1) {
            $id = (int) $m[1];
            if ($method === 'PATCH') {
                return $this->patch($req, $id);
            }
            if ($method === 'DELETE') {
                return $this->delete($id);
            }
        }

        return Response::error('Not found', 404, 'not_found');
    }

    // ── Providers ─────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function providers(): array
    {
        $counts = [];
        foreach ($this->db->prepare(
            'SELECT platform, COUNT(*) AS total_keys,
                    SUM(CASE WHEN enabled = 1 THEN 1 ELSE 0 END) AS enabled_keys
               FROM api_keys GROUP BY platform'
        )->all() as $row) {
            $counts[(string) $row['platform']] = $row;
        }

        $out = [];
        foreach (Registry::all() as $platform => $meta) {
            $count = $counts[$platform] ?? null;
            $keyCount = $count === null ? 0 : (int) $count['total_keys'];
            $out[] = [
                'platform' => $platform,
                'name' => Registry::displayName($platform),
                'kind' => 'chat',
                'keyless' => (bool) $meta['keyless'],
                'configured' => $keyCount > 0,
                'keyCount' => $keyCount,
                'enabledKeyCount' => $count === null ? 0 : (int) $count['enabled_keys'],
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        $configured = count(array_filter($out, static fn (array $p): bool => $p['configured']));

        return [
            'providers' => $out,
            'summary' => [
                'total' => count($out),
                'configured' => $configured,
                'unconfigured' => count($out) - $configured,
            ],
        ];
    }

    // ── Add a key ─────────────────────────────────────────────────────────

    private function addKey(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        $platform = is_string($body['platform'] ?? null) ? trim($body['platform']) : '';
        $label = is_string($body['label'] ?? null) ? trim($body['label']) : '';
        $rawKey = is_string($body['key'] ?? null) ? trim($body['key']) : '';
        $baseUrl = is_string($body['baseUrl'] ?? null) ? trim($body['baseUrl']) : '';

        if ($platform === '' || !Registry::isSupported($platform) || $platform === 'custom') {
            return Response::error('Unsupported platform: ' . $platform, 400);
        }

        $keyless = Registry::isKeyless($platform);
        if (!$keyless && $rawKey === '') {
            return Response::error('key is required', 400);
        }
        // Keyless providers get a sentinel so routing sees the platform as
        // configured; the provider simply omits the auth header.
        $keyToStore = $keyless ? ($rawKey !== '' ? $rawKey : 'no-key') : $rawKey;

        $existingCount = (int) ($this->db->prepare(
            'SELECT COUNT(*) AS cnt FROM api_keys WHERE platform = ? AND enabled = 1'
        )->get($platform)['cnt'] ?? 0);

        if ($keyless) {
            $existing = $this->db->prepare('SELECT id FROM api_keys WHERE platform = ? LIMIT 1')->get($platform);
            if ($existing) {
                $this->db->prepare("UPDATE api_keys SET enabled = 1, status = 'unknown' WHERE id = ?")
                    ->run((int) $existing['id']);
                if ($existingCount === 0) {
                    $this->db->prepare('UPDATE models SET enabled = 1 WHERE platform = ?')->run($platform);
                }
                return Response::json([
                    'id' => (int) $existing['id'],
                    'platform' => $platform,
                    'label' => $label,
                    'maskedKey' => Crypto::maskKey($keyToStore),
                    'status' => 'unknown',
                    'enabled' => true,
                ]);
            }
        }

        $encrypted = Crypto::encrypt($keyToStore);
        $this->db->prepare(
            "INSERT INTO api_keys (platform, label, encrypted_key, iv, auth_tag, status, enabled, base_url)
             VALUES (?, ?, ?, ?, ?, 'unknown', 1, ?)"
        )->run(
            $platform,
            $label,
            $encrypted['encrypted'],
            $encrypted['iv'],
            $encrypted['authTag'],
            $baseUrl !== '' ? $baseUrl : null
        );

        if ($existingCount === 0) {
            $this->db->prepare('UPDATE models SET enabled = 1 WHERE platform = ?')->run($platform);
        }

        $modelsAvailable = (int) ($this->db->prepare(
            'SELECT COUNT(*) AS c FROM models WHERE platform = ? AND enabled = 1'
        )->get($platform)['c'] ?? 0);

        $notice = $modelsAvailable === 0
            ? 'Key saved, but no ' . $platform . ' models are in your catalog yet. '
                . 'Add ' . $platform . ' as a custom OpenAI-compatible provider with its base URL '
                . 'to discover available models.'
            : null;

        return Response::json([
            'success' => true,
            'platform' => $platform,
            'modelsAvailable' => $modelsAvailable,
            'notice' => $notice,
        ], 201);
    }

    /**
     * Register a custom OpenAI-compatible endpoint: one api_keys row plus its
     * model rows (all sharing the endpoint's base_url scope).
     */
    private function addCustomEndpoint(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        $baseUrlRaw = is_string($body['baseUrl'] ?? null) ? trim((string) $body['baseUrl']) : '';
        if ($baseUrlRaw === '') {
            return Response::error('baseUrl is required', 400);
        }
        if (preg_match('#^https?://#i', $baseUrlRaw) !== 1) {
            return Response::error('baseUrl must be an http(s) URL', 400);
        }
        $baseUrl = rtrim($baseUrlRaw, '/');

        $apiKey = is_string($body['apiKey'] ?? null) ? trim((string) $body['apiKey']) : '';
        $label = is_string($body['label'] ?? null) ? trim((string) $body['label']) : '';
        $displayName = is_string($body['displayName'] ?? null) ? trim((string) $body['displayName']) : '';

        $rawModels = [];
        if (is_string($body['model'] ?? null) && trim((string) $body['model']) !== '') {
            $rawModels[] = trim((string) $body['model']);
        }
        if (is_array($body['models'] ?? null)) {
            foreach ($body['models'] as $model) {
                if (is_string($model) && trim($model) !== '') {
                    $rawModels[] = trim($model);
                    continue;
                }
                if (is_array($model)) {
                    $id = $model['model'] ?? $model['id'] ?? null;
                    if (is_string($id) && trim($id) !== '') {
                        $rawModels[] = trim($id);
                    }
                }
            }
        }
        if (count($rawModels) === 0) {
            return Response::error('at least one model (model or models) is required', 400);
        }
        $uniqueModels = array_values(array_unique($rawModels));

        $pinned = is_numeric($body['keyId'] ?? null) ? (int) $body['keyId'] : null;

        // Reuse an existing credential row for the same endpoint when possible.
        $keyId = $pinned;
        if ($keyId !== null) {
            $row = $this->db->prepare('SELECT id, base_url FROM api_keys WHERE id = ?')->get($keyId);
            if (!$row || (string) ($row['base_url'] ?? '') !== $baseUrl) {
                return Response::error('keyId does not name a credential of this endpoint', 400);
            }
        } else {
            $existing = $this->db->prepare(
                "SELECT id FROM api_keys WHERE platform = 'custom' AND base_url = ? ORDER BY id LIMIT 1"
            )->get($baseUrl);
            if ($existing) {
                $keyId = (int) $existing['id'];
                if ($apiKey !== '') {
                    $encrypted = Crypto::encrypt($apiKey);
                    $this->db->prepare(
                        'UPDATE api_keys SET encrypted_key = ?, iv = ?, auth_tag = ?, enabled = 1 WHERE id = ?'
                    )->run($encrypted['encrypted'], $encrypted['iv'], $encrypted['authTag'], $keyId);
                }
            }
        }

        $created = 0;
        $registered = [];
        $this->db->transaction(function () use (&$keyId, $baseUrl, $apiKey, $label, $uniqueModels, $displayName, &$created, &$registered): void {
            if ($keyId === null) {
                $encrypted = Crypto::encrypt($apiKey !== '' ? $apiKey : 'no-key');
                $result = $this->db->prepare(
                    "INSERT INTO api_keys (platform, label, encrypted_key, iv, auth_tag, status, enabled, base_url)
                     VALUES ('custom', ?, ?, ?, ?, 'unknown', 1, ?)"
                )->run(
                    $label !== '' ? $label : $baseUrl,
                    $encrypted['encrypted'],
                    $encrypted['iv'],
                    $encrypted['authTag'],
                    $baseUrl
                );
                $keyId = (int) ($result['lastInsertRowid'] ?? 0);
            }

            foreach ($uniqueModels as $modelId) {
                $existing = $this->db->prepare(
                    "SELECT id FROM models WHERE platform = 'custom' AND model_id = ? AND key_id = ?"
                )->get($modelId, $keyId);
                if ($existing) {
                    $registered[] = ['model' => $modelId, 'displayName' => null, 'created' => false];
                    continue;
                }
                $this->db->prepare(
                    "INSERT INTO models (platform, model_id, display_name, intelligence_rank, speed_rank,
                                         size_label, monthly_token_budget, enabled, supports_vision, supports_tools,
                                         key_id, source, endpoint_scope)
                     VALUES ('custom', ?, ?, 500, 500, '', '', 1, 0, 1, ?, 'custom', ?)"
                )->run(
                    $modelId,
                    $displayName !== '' ? $displayName : $modelId,
                    $keyId,
                    $baseUrl
                );
                $registered[] = ['model' => $modelId, 'displayName' => $displayName !== '' ? $displayName : $modelId, 'created' => true];
                $created++;
            }
        });

        return Response::json([
            'success' => true,
            'platform' => 'custom',
            'baseUrl' => $baseUrl,
            'keyId' => $keyId,
            'model' => $registered[0]['model'] ?? $uniqueModels[0],
            'models' => $registered,
            'created' => $created > 0,
        ], 201);
    }

    /**
     * Register models the operator just discovered on a NATIVE platform key
     * (the endpoint was queried with the key that was already saved).
     */
    private function registerDiscovered(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        $keyId = is_numeric($body['keyId'] ?? null) ? (int) $body['keyId'] : null;
        $models = $body['models'] ?? null;
        if ($keyId === null) {
            return Response::error('keyId is required', 400);
        }
        if (!is_array($models) || count($models) === 0) {
            return Response::error('models must be a non-empty array of model ids', 400);
        }
        $key = $this->db->prepare('SELECT platform FROM api_keys WHERE id = ?')->get($keyId);
        if (!$key) {
            return Response::error('Key not found', 404);
        }
        $platform = (string) $key['platform'];

        $created = 0;
        $this->db->transaction(function () use ($models, $platform, &$created): void {
            foreach ($models as $entry) {
                $modelId = is_array($entry) ? (string) ($entry['model'] ?? $entry['id'] ?? '') : (string) $entry;
                if (trim($modelId) === '') {
                    continue;
                }
                $existing = $this->db->prepare(
                    'SELECT id FROM models WHERE platform = ? AND model_id = ?'
                )->get($platform, $modelId);
                if ($existing) {
                    continue;
                }
                $this->db->prepare(
                    'INSERT INTO models (platform, model_id, display_name, intelligence_rank, speed_rank, size_label,
                                         monthly_token_budget, enabled, supports_vision, supports_tools, source)
                     VALUES (?, ?, ?, 500, 500, \'\', \'\', 1, 0, 1, \'discovered\')'
                )->run($platform, $modelId, $modelId);
                $created++;
            }
        });

        return Response::json(['success' => true, 'created' => $created, 'platform' => $platform]);
    }

    // ── Export ────────────────────────────────────────────────────────────

    private function export(Request $req): Response
    {
        $password = $req->header('x-reauth-password');
        if ($password === null || $password === '') {
            return Response::error('Password verification required to export keys', 403, 'authentication_error');
        }
        if (!$this->verifyPassword($password)) {
            return Response::error('Password verification failed', 403, 'authentication_error');
        }

        $format = strtolower((string) ($req->query('format') ?? 'json'));
        $healthyOnly = (string) ($req->query('healthy') ?? '') === 'true';

        $rows = $this->db->prepare(
            'SELECT * FROM api_keys' . ($healthyOnly ? " WHERE status = 'healthy'" : '') . ' ORDER BY platform, created_at ASC'
        )->all();

        $exported = [];
        foreach ($rows as $row) {
            $key = '';
            try {
                $key = Crypto::decrypt($row['encrypted_key'], $row['iv'], $row['auth_tag']);
            } catch (\Throwable) {
                $key = '';
            }
            $platform = (string) $row['platform'];
            $baseUrl = ($row['base_url'] ?? '') !== '' ? (string) $row['base_url'] : null;
            // A custom endpoint exports even when it only holds the no-key
            // sentinel: its base_url is what restores it.
            $exportable = $platform === 'custom' ? $baseUrl !== null : (trim($key) !== '' && $key !== 'no-key');
            if (!$exportable) {
                continue;
            }
            $exported[] = [
                'platform' => $platform,
                'key' => $key,
                'label' => (string) ($row['label'] ?? ''),
                'baseUrl' => $baseUrl,
            ];
        }

        if (count($exported) === 0) {
            return Response::error('No keys to export', 404);
        }

        if ($format === 'env') {
            $seen = [];
            $customIndex = 0;
            $lines = [];
            foreach ($exported as $entry) {
                if ($entry['platform'] === 'custom' && $entry['baseUrl'] !== null) {
                    $customIndex++;
                    $label = $entry['label'] !== '' ? $entry['label'] : ('custom endpoint ' . $customIndex);
                    $lines[] = '# ' . $label . "\n"
                        . 'CUSTOM_' . $customIndex . '_BASE_URL=' . $entry['baseUrl'] . "\n"
                        . 'CUSTOM_' . $customIndex . '_KEY=' . $entry['key'];
                    continue;
                }
                $n = ($seen[$entry['platform']] ?? 0) + 1;
                $seen[$entry['platform']] = $n;
                $envKey = strtoupper($entry['platform']) . '_KEY' . ($n > 1 ? '_' . $n : '') . '=' . $entry['key'];
                $lines[] = $entry['label'] !== '' ? '# ' . $entry['label'] . "\n" . $envKey : $envKey;
            }
            return (new Response(200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="freellmapi-keys.env"',
            ], implode("\n\n", $lines) . "\n"));
        }

        if ($format === 'csv') {
            $escape = static fn (string $v): string => '"' . str_replace('"', '""', $v) . '"';
            $neutralize = static fn (string $v): string => preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'" . $v : $v;
            $lines = ['platform,key,label,base_url'];
            foreach ($exported as $entry) {
                $lines[] = implode(',', [
                    $escape($entry['platform']),
                    $escape($entry['key']),
                    $escape($neutralize($entry['label'])),
                    $escape($entry['baseUrl'] ?? ''),
                ]);
            }
            return (new Response(200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="freellmapi-keys.csv"',
            ], implode("\n", $lines) . "\n"));
        }

        $payload = [
            'version' => 1,
            'exportedAt' => gmdate('c'),
            'source' => 'freellmapi',
            'keys' => array_map(static fn (array $entry): array => [
                'platform' => $entry['platform'],
                'key' => $entry['key'],
                'label' => $entry['label'],
                'baseUrl' => $entry['baseUrl'] ?? null,
            ], $exported),
        ];
        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="freellmapi-keys.json"',
        ], json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    private function verifyPassword(string $password): bool
    {
        $user = $this->db->prepare('SELECT password_hash FROM users ORDER BY id LIMIT 1')->get();
        if (!$user) {
            return false;
        }
        return Password::verify($password, (string) $user['password_hash']);
    }

    // ── Import ────────────────────────────────────────────────────────────

    /**
     * Parse uploaded key files into candidates and flag the duplicates. Nothing
     * is persisted here — the dashboard posts the chosen subset to
     * /api/keys/import-selected.
     */
    private function preview(Request $req): Response
    {
        $files = $_FILES['files'] ?? null;
        if (!is_array($files) || !isset($files['name'])) {
            return Response::error('No files uploaded', 400);
        }
        $names = is_array($files['name']) ? $files['name'] : [$files['name']];
        $tmpNames = is_array($files['tmp_name'] ?? null) ? $files['tmp_name'] : [$files['tmp_name'] ?? ''];
        if (count($names) > 10) {
            return Response::error('Too many files. Maximum is 10', 413);
        }

        $existing = $this->existingPlaintextKeys();
        $keys = [];
        $skipped = [];
        $duplicates = 0;

        foreach ($names as $index => $name) {
            $tmp = $tmpNames[$index] ?? '';
            if (!is_string($tmp) || !is_file($tmp)) {
                continue;
            }
            $content = (string) file_get_contents($tmp);
            if (trim($content) === '') {
                return Response::error('File contains no data', 400);
            }
            $parsed = $this->parseKeyFile($content, (string) $name);
            foreach ($parsed['keys'] as $candidate) {
                $isDuplicate = isset($existing[trim($candidate['keyValue'])]);
                if ($isDuplicate) {
                    $duplicates++;
                }
                $keys[] = [
                    'keyName' => $candidate['keyName'],
                    'keyValue' => $candidate['keyValue'],
                    'detectedPlatform' => $candidate['platform'],
                    'prefix' => $candidate['prefix'],
                    'baseUrl' => $candidate['baseUrl'] ?? null,
                    'models' => $candidate['models'] ?? null,
                    'isDuplicate' => $isDuplicate,
                ];
            }
            foreach ($parsed['skipped'] as $line) {
                $skipped[] = $line;
            }
        }

        return Response::json([
            'keys' => $keys,
            'total' => count($keys),
            'skipped' => $skipped,
            'duplicates' => $duplicates,
        ]);
    }

    private function importSelected(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        $keys = $body['keys'] ?? null;
        if (!is_array($keys) || count($keys) > 100) {
            return Response::error('keys must be an array of at most 100 entries', 400);
        }

        $existing = $this->existingPlaintextKeys();
        $imported = 0;
        $modelsRegistered = 0;
        $errors = [];

        foreach ($keys as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $platform = is_string($entry['platform'] ?? null) ? trim($entry['platform']) : '';
            $keyValue = is_string($entry['keyValue'] ?? null) ? trim($entry['keyValue']) : '';
            $keyName = is_string($entry['keyName'] ?? null) && trim($entry['keyName']) !== ''
                ? trim($entry['keyName'])
                : $platform;

            if ($platform === '' || $keyValue === '') {
                $errors[] = ['key' => $keyName, 'error' => 'platform and keyValue are required'];
                continue;
            }

            if ($platform === 'custom') {
                $baseUrl = is_string($entry['baseUrl'] ?? null) ? trim($entry['baseUrl']) : '';
                if ($baseUrl === '') {
                    $errors[] = ['key' => $keyName, 'error' => 'Custom providers must be added with a base URL'];
                    continue;
                }
                $baseUrl = rtrim($baseUrl, '/');
                $models = is_array($entry['models'] ?? null) ? $entry['models'] : [];
                $fakeBody = [
                    'baseUrl' => $baseUrl,
                    'apiKey' => $keyValue === 'no-key' ? '' : $keyValue,
                    'label' => $keyName,
                    'models' => array_values(array_filter(array_map(
                        static fn ($m): ?string => is_array($m) ? (string) ($m['id'] ?? '') : null,
                        $models
                    ), static fn (?string $id): bool => $id !== null && $id !== '')),
                ];
                if (count($fakeBody['models']) === 0) {
                    $errors[] = ['key' => $keyName, 'error' => 'Custom import needs at least one model'];
                    continue;
                }
                $result = $this->addCustomEndpoint(new Request('POST', '/api/keys/custom', [], json_encode($fakeBody) ?: '{}', [], $req->ip, $req->host));
                if ($result->status >= 400) {
                    $errors[] = ['key' => $keyName, 'error' => 'custom endpoint import failed'];
                    continue;
                }
                $imported++;
                $modelsRegistered += count($fakeBody['models']);
                continue;
            }

            if (!Registry::isSupported($platform)) {
                $errors[] = ['key' => $keyName, 'error' => 'Unsupported platform: ' . $platform];
                continue;
            }
            if (isset($existing[$keyValue])) {
                $errors[] = ['key' => $keyName, 'error' => 'Duplicate key — already exists'];
                continue;
            }

            $encrypted = Crypto::encrypt($keyValue);
            $this->db->prepare(
                "INSERT INTO api_keys (platform, label, encrypted_key, iv, auth_tag, status, enabled)
                 VALUES (?, ?, ?, ?, ?, 'unknown', 1)"
            )->run($platform, $keyName, $encrypted['encrypted'], $encrypted['iv'], $encrypted['authTag']);
            $existing[$keyValue] = true;
            $imported++;
        }

        return Response::json([
            'imported' => $imported,
            'skipped' => [],
            'errors' => $errors,
            'total' => count($keys),
            'modelsRegistered' => $modelsRegistered,
        ]);
    }

    /** @return array<string,true> plaintext keys already stored (decryptable ones) */
    private function existingPlaintextKeys(): array
    {
        $out = [];
        foreach ($this->db->prepare('SELECT encrypted_key, iv, auth_tag FROM api_keys')->all() as $row) {
            try {
                $out[Crypto::decrypt($row['encrypted_key'], $row['iv'], $row['auth_tag'])] = true;
            } catch (\Throwable) {
                // skip undecryptable rows
            }
        }
        return $out;
    }

    /**
     * Minimal key-file parser: JSON exports (`{keys:[{platform,key,label,baseUrl}]}`)
     * and `NAME=value` / `NAME: value` lines.
     *
     * @return array{keys:list<array<string,mixed>>,skipped:list<string>}
     */
    private function parseKeyFile(string $content, string $name): array
    {
        $keys = [];
        $skipped = [];

        $isJson = preg_match('/\.jsonc?$/i', $name) === 1 || str_starts_with(ltrim($content), '{');
        if ($isJson) {
            $decoded = json_decode($content, true);
            if (is_array($decoded) && is_array($decoded['keys'] ?? null)) {
                foreach ($decoded['keys'] as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $platform = is_string($entry['platform'] ?? null) ? strtolower(trim((string) $entry['platform'])) : '';
                    $value = is_string($entry['key'] ?? null) ? trim((string) $entry['key']) : '';
                    if ($platform === '' || $value === '') {
                        continue;
                    }
                    $keys[] = [
                        'keyName' => (string) ($entry['label'] ?? $platform),
                        'keyValue' => $value,
                        'platform' => $platform,
                        'prefix' => $platform,
                        'baseUrl' => isset($entry['baseUrl']) && is_string($entry['baseUrl']) ? $entry['baseUrl'] : null,
                    ];
                }
                return ['keys' => $keys, 'skipped' => $skipped];
            }
            // Fall through to the line parser for a JSON file of another shape.
        }

        foreach (preg_split("/\r?\n/", $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '//')) {
                continue;
            }
            if (preg_match('/^([A-Za-z0-9_.-]+)\s*[=:]\s*(.+)$/', $line, $m) !== 1) {
                $skipped[] = $line;
                continue;
            }
            $keyName = $m[1];
            $value = trim($m[2], " \t\"'");
            $platform = $this->inferPlatform($keyName, $value);
            if ($platform === null) {
                $skipped[] = $line;
                continue;
            }
            $keys[] = [
                'keyName' => $keyName,
                'keyValue' => $value,
                'platform' => $platform,
                'prefix' => $platform,
            ];
        }
        return ['keys' => $keys, 'skipped' => $skipped];
    }

    /** Longest-prefix match of an env-style key name against known platforms. */
    private function inferPlatform(string $keyName, string $value): ?string
    {
        $upper = strtoupper($keyName);
        $best = null;
        $bestLength = 0;
        foreach (array_keys(Registry::all()) as $platform) {
            $needle = strtoupper(str_replace('-', '_', $platform));
            if (($upper === $needle . '_KEY' || str_starts_with($upper, $needle . '_'))
                && strlen($needle) > $bestLength
            ) {
                $best = $platform;
                $bestLength = strlen($needle);
            }
        }
        if ($best !== null) {
            return $best;
        }
        // Well-known key shapes.
        if (str_starts_with($value, 'gsk_')) {
            return 'groq';
        }
        if (str_starts_with($value, 'AIza')) {
            return 'google';
        }
        if (str_starts_with($value, 'sk-or-')) {
            return 'openrouter';
        }
        if (str_starts_with($value, 'nvapi-')) {
            return 'nvidia';
        }
        return null;
    }

    // ── Keyless platforms ─────────────────────────────────────────────────

    /** Keyless platforms that have no stored key yet and were not dismissed. */
    private function keylessAvailable(): array
    {
        $configured = [];
        foreach ($this->db->prepare('SELECT DISTINCT platform FROM api_keys')->all() as $row) {
            $configured[(string) $row['platform']] = true;
        }
        $dismissed = [];
        $raw = $this->db->prepare('SELECT value FROM settings WHERE key = ?')->get(self::DISMISSED_KEYLESS_SETTING);
        if ($raw) {
            foreach (explode(',', (string) $raw['value']) as $platform) {
                $platform = trim($platform);
                if ($platform !== '') {
                    $dismissed[$platform] = true;
                }
            }
        }

        $out = [];
        foreach (Registry::all() as $platform => $meta) {
            if (!$meta['keyless'] || isset($configured[$platform]) || isset($dismissed[$platform])) {
                continue;
            }
            $out[] = [
                'platform' => $platform,
                'name' => Registry::displayName($platform),
                'baseUrl' => $meta['baseUrl'],
            ];
        }
        return $out;
    }

    private function keylessAction(Request $req, string $action): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            $body = [];
        }
        $platform = is_string($body['platform'] ?? null) ? trim($body['platform']) : '';
        if ($platform === '' || !Registry::isKeyless($platform)) {
            return Response::error('Unknown keyless platform', 400);
        }

        if ($action === 'enable') {
            $existing = $this->db->prepare('SELECT id FROM api_keys WHERE platform = ? LIMIT 1')->get($platform);
            if ($existing) {
                $this->db->prepare("UPDATE api_keys SET enabled = 1, status = 'unknown' WHERE id = ?")
                    ->run((int) $existing['id']);
            } else {
                $encrypted = Crypto::encrypt('no-key');
                $this->db->prepare(
                    "INSERT INTO api_keys (platform, label, encrypted_key, iv, auth_tag, status, enabled)
                     VALUES (?, ?, ?, ?, ?, 'unknown', 1)"
                )->run($platform, Registry::displayName($platform), $encrypted['encrypted'], $encrypted['iv'], $encrypted['authTag']);
            }
            $this->db->prepare('UPDATE models SET enabled = 1 WHERE platform = ?')->run($platform);
            return Response::json(['success' => true, 'platform' => $platform]);
        }

        $raw = $this->db->prepare('SELECT value FROM settings WHERE key = ?')->get(self::DISMISSED_KEYLESS_SETTING);
        $set = [];
        if ($raw) {
            foreach (explode(',', (string) $raw['value']) as $item) {
                $item = trim($item);
                if ($item !== '') {
                    $set[$item] = true;
                }
            }
        }
        $set[$platform] = true;
        $this->db->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        )->run(self::DISMISSED_KEYLESS_SETTING, implode(',', array_keys($set)));

        return Response::json(['success' => true, 'platform' => $platform]);
    }

    // ── Per-key writes ────────────────────────────────────────────────────

    private function patch(Request $req, int $id): Response
    {
        $key = $this->db->prepare('SELECT id FROM api_keys WHERE id = ?')->get($id);
        if (!$key) {
            return Response::text('Not Found', 404);
        }
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        $sets = [];
        $values = [];
        $finalScope = null;

        if (array_key_exists('label', $body) && is_string($body['label'])) {
            $sets[] = 'label = ?';
            $values[] = $body['label'];
        }
        if (array_key_exists('baseUrl', $body)) {
            $sets[] = 'base_url = ?';
            $values[] = is_string($body['baseUrl']) && trim($body['baseUrl']) !== '' ? rtrim(trim($body['baseUrl']), '/') : null;
        }
        if (array_key_exists('enabled', $body)) {
            $sets[] = 'enabled = ?';
            $values[] = Support::bool($body['enabled']) ? 1 : 0;
        }
        if (array_key_exists('modelScope', $body)) {
            $scope = $body['modelScope'];
            if ($scope === null) {
                $sets[] = 'model_scope_json = ?';
                $values[] = null;
            } elseif (is_array($scope)) {
                if (count($scope) === 0) {
                    $sets[] = 'model_scope_json = ?';
                    $values[] = null;
                } else {
                    if (count($scope) > self::MAX_MODEL_SCOPE_ENTRIES) {
                        return Response::error('modelScope: at most ' . self::MAX_MODEL_SCOPE_ENTRIES . ' entries', 400);
                    }
                    $ids = [];
                    foreach ($scope as $model) {
                        if (!is_string($model) || $model === '' || strlen($model) > self::MAX_MODEL_SCOPE_LENGTH) {
                            return Response::error('modelScope: entries must be non-empty strings of max length ' . self::MAX_MODEL_SCOPE_LENGTH, 400);
                        }
                        $ids[$model] = true;
                    }
                    $finalScope = array_keys($ids);
                    $sets[] = 'model_scope_json = ?';
                    $values[] = json_encode($finalScope, JSON_UNESCAPED_SLASHES) ?: null;
                }
            } else {
                return Response::error('modelScope must be an array of model ids or null', 400);
            }
        }

        if (count($sets) === 0) {
            return Response::error('No valid fields to update', 400);
        }
        $values[] = $id;
        $this->db->prepare('UPDATE api_keys SET ' . implode(', ', $sets) . ' WHERE id = ?')->run(...$values);

        return Response::json(['success' => true, 'modelScope' => $finalScope]);
    }

    private function delete(int $id): Response
    {
        $key = $this->db->prepare('SELECT platform FROM api_keys WHERE id = ?')->get($id);
        if (!$key) {
            return Response::text('Not Found', 404);
        }
        $platform = (string) $key['platform'];
        $this->db->prepare('DELETE FROM api_keys WHERE id = ?')->run($id);

        $remaining = (int) ($this->db->prepare(
            'SELECT COUNT(*) AS cnt FROM api_keys WHERE platform = ? AND enabled = 1'
        )->get($platform)['cnt'] ?? 0);
        if ($remaining === 0 && $platform !== 'custom') {
            $this->db->prepare('UPDATE models SET enabled = 0 WHERE platform = ?')->run($platform);
        }
        try {
            $this->db->prepare('DELETE FROM rate_limit_cooldowns WHERE key_id = ?')->run($id);
        } catch (\Throwable) {
        }

        return Response::json(['success' => true]);
    }

    private function toggleKey(int $id): Response
    {
        $row = $this->db->prepare('SELECT enabled FROM api_keys WHERE id = ?')->get($id);
        if (!$row) {
            return Response::text('Not Found', 404);
        }
        $enabled = (int) $row['enabled'] === 1 ? 0 : 1;
        $this->db->prepare('UPDATE api_keys SET enabled = ? WHERE id = ?')->run($enabled, $id);
        return Response::json(['success' => true, 'enabled' => $enabled === 1]);
    }

    private function togglePlatform(Request $req, string $platform): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        if (!array_key_exists('enabled', $body)) {
            return Response::error('enabled is required', 400);
        }
        $enabled = Support::bool($body['enabled']) ? 1 : 0;

        $rows = $this->db->prepare('SELECT id FROM api_keys WHERE platform = ?')->all($platform);
        if (count($rows) === 0) {
            return Response::json(['success' => true, 'changed' => 0]);
        }
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $this->db->transaction(function () use ($enabled, $placeholders, $ids, $platform): void {
            $this->db->prepare('UPDATE api_keys SET enabled = ? WHERE id IN (' . $placeholders . ')')
                ->run($enabled, ...$ids);
            $this->db->prepare('UPDATE models SET enabled = ? WHERE platform = ?')->run($enabled, $platform);
        });

        return Response::json(['success' => true, 'changed' => count($rows)]);
    }

    private function clearCooldowns(int $id): Response
    {
        $exists = $this->db->prepare('SELECT 1 FROM api_keys WHERE id = ?')->get($id);
        if (!$exists) {
            return Response::error('Key not found', 404);
        }
        $cleared = $this->db->prepare('DELETE FROM rate_limit_cooldowns WHERE key_id = ?')->run($id)['changes'] ?? 0;
        return Response::json(['success' => true, 'cleared' => $cleared]);
    }

    private function reveal(Request $req, int $id): Response
    {
        $password = $req->header('x-reauth-password');
        if ($password === null || $password === '' || !$this->verifyPassword($password)) {
            return Response::error('Password verification required to reveal a key', 403, 'authentication_error');
        }
        $row = $this->db->prepare('SELECT encrypted_key, iv, auth_tag FROM api_keys WHERE id = ?')->get($id);
        if (!$row) {
            return Response::error('Key not found', 404);
        }
        try {
            return Response::json(['key' => Crypto::decrypt($row['encrypted_key'], $row['iv'], $row['auth_tag'])]);
        } catch (\Throwable) {
            return Response::error('This key could not be decrypted. It was stored with a different ENCRYPTION_KEY.', 500);
        }
    }

    // ── Custom endpoint introspection ─────────────────────────────────────

    /**
     * Resolve a {keyId?|baseUrl?} reference to one custom endpoint.
     *
     * @return array{baseUrl:string,keyId:?int,apiKey:?string}|Response
     */
    private function resolveEndpoint(array $body)
    {
        $keyId = is_numeric($body['keyId'] ?? null) ? (int) $body['keyId'] : null;
        $baseUrl = is_string($body['baseUrl'] ?? null) ? rtrim(trim((string) $body['baseUrl']), '/') : '';
        $submittedKey = is_string($body['apiKey'] ?? null) ? trim((string) $body['apiKey']) : '';

        if ($keyId !== null) {
            $row = $this->db->prepare(
                'SELECT id, platform, base_url, encrypted_key, iv, auth_tag FROM api_keys WHERE id = ?'
            )->get($keyId);
            if (!$row || (string) $row['platform'] !== 'custom' || (string) ($row['base_url'] ?? '') === '') {
                return Response::error('keyId does not name a custom endpoint', 400);
            }
            if ($baseUrl !== '' && $baseUrl !== (string) $row['base_url']) {
                return Response::error('baseUrl does not match the endpoint keyId belongs to', 400);
            }
            $storedKey = null;
            try {
                $storedKey = Crypto::decrypt($row['encrypted_key'], $row['iv'], $row['auth_tag']);
            } catch (\Throwable) {
            }
            return [
                'baseUrl' => (string) $row['base_url'],
                'keyId' => (int) $row['id'],
                'apiKey' => $submittedKey !== '' ? $submittedKey : $storedKey,
            ];
        }

        if ($baseUrl === '') {
            return Response::error('baseUrl or keyId is required', 400);
        }
        if (preg_match('#^https?://#i', $baseUrl) !== 1) {
            return Response::error('baseUrl must be an http(s) URL', 400);
        }
        $rows = $this->db->prepare(
            "SELECT id, encrypted_key, iv, auth_tag FROM api_keys
              WHERE platform = 'custom' AND base_url = ? ORDER BY id"
        )->all($baseUrl);
        foreach ($rows as $row) {
            try {
                return [
                    'baseUrl' => $baseUrl,
                    'keyId' => (int) $row['id'],
                    'apiKey' => $submittedKey !== '' ? $submittedKey : Crypto::decrypt($row['encrypted_key'], $row['iv'], $row['auth_tag']),
                ];
            } catch (\Throwable) {
                // try the next credential
            }
        }
        return [
            'baseUrl' => $baseUrl,
            'keyId' => count($rows) > 0 ? (int) $rows[0]['id'] : null,
            'apiKey' => $submittedKey !== '' ? $submittedKey : null,
        ];
    }

    private function discoverModels(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            $body = [];
        }
        $endpoint = $this->resolveEndpoint($body);
        if ($endpoint instanceof Response) {
            return $endpoint;
        }

        $apiKey = $endpoint['apiKey'] ?? 'no-key';
        $url = $endpoint['baseUrl'] . '/models';
        [$status, $payload, $error] = $this->curlJson('GET', $url, $apiKey, null);
        if ($status === 0) {
            return Response::error('Model discovery failed: ' . $error, 502);
        }
        if ($status < 200 || $status >= 300) {
            return Response::error(
                'The endpoint answered HTTP ' . $status . ' to its model list' . $this->errorDetail($payload),
                $status === 401 || $status === 403 ? 401 : 502,
                'upstream_error'
            );
        }

        $ids = [];
        foreach (($payload['data'] ?? $payload['models'] ?? []) as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? $entry['name'] ?? null) : $entry;
            if (is_string($id) && trim($id) !== '') {
                $ids[trim($id)] = true;
            }
        }
        if (count($ids) === 0) {
            return Response::error('The endpoint returned no models', 502, 'upstream_error');
        }

        // "Already registered" means bound to THIS endpoint.
        $registered = [];
        if ($endpoint['keyId'] !== null) {
            foreach ($this->db->prepare(
                "SELECT model_id FROM models WHERE platform = 'custom' AND key_id = ?"
            )->all($endpoint['keyId']) as $row) {
                $registered[(string) $row['model_id']] = true;
            }
        }

        $models = [];
        foreach (array_keys($ids) as $id) {
            $models[] = ['id' => $id, 'registered' => isset($registered[$id])];
        }

        return Response::json([
            'baseUrl' => $endpoint['baseUrl'],
            'keyId' => $endpoint['keyId'],
            'models' => $models,
            'total' => count($models),
            'registeredCount' => count(array_filter($models, static fn (array $m): bool => $m['registered'])),
        ]);
    }

    /**
     * Fire one minimal real chat request at the endpoint so an unmeasured model
     * gets a reliability/speed sample immediately.
     */
    private function probeEndpoint(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            $body = [];
        }
        $endpoint = $this->resolveEndpoint($body);
        if ($endpoint instanceof Response) {
            return $endpoint;
        }

        $modelId = null;
        if ($endpoint['keyId'] !== null) {
            $row = $this->db->prepare(
                "SELECT model_id FROM models WHERE platform = 'custom' AND key_id = ? ORDER BY id LIMIT 1"
            )->get($endpoint['keyId']);
            $modelId = $row ? (string) $row['model_id'] : null;
        }
        if ($modelId === null) {
            return Response::error('No registered model on this endpoint to probe', 400);
        }

        $apiKey = $endpoint['apiKey'] ?? 'no-key';
        $startedAt = Support::nowMs();
        [$status, $payload, $error] = $this->curlJson('POST', $endpoint['baseUrl'] . '/chat/completions', $apiKey, [
            'model' => $modelId,
            'messages' => [['role' => 'user', 'content' => 'ping']],
            'max_tokens' => 8,
            'temperature' => 0,
        ]);
        $latency = Support::nowMs() - $startedAt;

        if ($status === 0) {
            return Response::error('Probe failed: ' . $error, 502);
        }
        if ($status < 200 || $status >= 300) {
            return Response::error(
                'The endpoint answered HTTP ' . $status . $this->errorDetail($payload),
                $status === 401 || $status === 403 ? 401 : 502,
                'upstream_error'
            );
        }

        try {
            $this->db->prepare(
                "INSERT INTO requests (platform, model_id, key_id, status, input_tokens, output_tokens,
                                       latency_ms, ttfb_ms, request_type)
                 VALUES ('custom', ?, ?, 'success', ?, ?, ?, ?, 'chat')"
            )->run(
                $modelId,
                $endpoint['keyId'],
                (int) ($payload['usage']['prompt_tokens'] ?? 0),
                (int) ($payload['usage']['completion_tokens'] ?? 0),
                $latency,
                $latency
            );
        } catch (\Throwable) {
        }
        try {
            $this->db->prepare('DELETE FROM rate_limit_cooldowns WHERE key_id = ?')->run($endpoint['keyId']);
        } catch (\Throwable) {
        }

        return Response::json(['modelId' => $modelId, 'latencyMs' => $latency]);
    }

    /**
     * @param array<string,mixed>|null $payload
     * @return array{0:int,1:?array,2:string} [status, decoded body, curl error]
     */
    private function curlJson(string $method, string $url, string $apiKey, ?array $payload): array
    {
        $ch = curl_init($url);
        $headers = ['Accept: application/json'];
        if ($apiKey !== '' && $apiKey !== 'no-key') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::DISCOVERY_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        curl_setopt_array($ch, \Freellmapi\Lib\Net::curlOptions() + $options);
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($raw === false) {
            return [0, null, $error !== '' ? $error : 'transport error'];
        }
        $decoded = json_decode((string) $raw, true);
        return [$status, is_array($decoded) ? $decoded : null, ''];
    }

    private function errorDetail(?array $payload): string
    {
        if ($payload === null) {
            return '';
        }
        $message = $payload['error']['message'] ?? $payload['message'] ?? null;
        return is_string($message) && $message !== '' ? (': ' . substr($message, 0, 200)) : '';
    }
}
