<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Crypto;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;

/**
 * Client-profile CRUD — the PHP port of server/src/routes/bun/client-profiles.ts.
 *
 * A client profile is an `sk-cp-…` key that authenticates an inference caller
 * and injects a system prompt. The full key is returned exactly once (create
 * and rotate); the list only ever shows the masked form rendered from the
 * encrypted copy, since the auth path stores nothing but a hash.
 *
 *   GET    /api/client-profiles
 *   POST   /api/client-profiles                → {…profile, key}
 *   POST   /api/client-profiles/:id/rotate     → {…profile, key}
 *   PATCH  /api/client-profiles/:id
 *   DELETE /api/client-profiles/:id
 */
final class ClientProfilesRoutes
{
    private const MAX_NAME_LEN = 100;
    private const MAX_PROMPT_LEN = 32_000;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $path = $req->path;
        $method = $req->method;
        $segments = array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
        // ['api', 'client-profiles', ...]
        $count = count($segments);

        if ($count === 2 && $method === 'GET') {
            $rows = $this->db->prepare('SELECT * FROM client_profiles ORDER BY id')->all();
            return Response::json(array_map([$this, 'toJson'], $rows));
        }

        if ($count === 2 && $method === 'POST') {
            return $this->create($req);
        }

        if ($count === 4 && ($segments[3] ?? '') === 'rotate' && $method === 'POST') {
            return $this->rotate($segments[2]);
        }

        if ($count === 3 && $method === 'PATCH') {
            return $this->update($req, $segments[2]);
        }

        if ($count === 3 && $method === 'DELETE') {
            return $this->delete($segments[2]);
        }

        return Response::error('Not Found', 404, 'not_found');
    }

    private function parseId(string $raw): ?int
    {
        return preg_match('/^\d+$/', $raw) === 1 && (int) $raw > 0 ? (int) $raw : null;
    }

    private function row(int $id): ?array
    {
        return $this->db->prepare('SELECT * FROM client_profiles WHERE id = ?')->get($id);
    }

    /** @return array<string,mixed> */
    private function toJson(array $row): array
    {
        $masked = '[decrypt failed]';
        try {
            $masked = Crypto::maskKey(Crypto::decrypt(
                (string) $row['encrypted_key'],
                (string) $row['iv'],
                (string) $row['auth_tag']
            ));
        } catch (\Throwable) {
            $masked = '[decrypt failed]';
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'maskedKey' => $masked,
            'systemPrompt' => $row['system_prompt'] ?? null,
            'enabled' => (int) $row['enabled'] === 1,
            'createdAt' => $row['created_at'] ?? null,
            'updatedAt' => $row['updated_at'] ?? null,
        ];
    }

    private function create(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            $body = [];
        }

        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        if ($name === '' || strlen($name) > self::MAX_NAME_LEN) {
            return Response::error('A profile name is required', 400);
        }
        $promptRaw = $body['systemPrompt'] ?? null;
        if ($promptRaw !== null && !is_string($promptRaw)) {
            return Response::error('A profile name is required', 400);
        }
        if (is_string($promptRaw) && strlen($promptRaw) > self::MAX_PROMPT_LEN) {
            return Response::error('A profile name is required', 400);
        }
        $prompt = is_string($promptRaw) && trim($promptRaw) !== '' ? trim($promptRaw) : null;

        $key = Auth::mintClientProfileKey();
        $encrypted = Crypto::encrypt($key);
        $result = $this->db->prepare(
            'INSERT INTO client_profiles (name, token_hash, encrypted_key, iv, auth_tag, system_prompt)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->run(
            $name,
            Auth::hashClientProfileKey($key),
            $encrypted['encrypted'],
            $encrypted['iv'],
            $encrypted['authTag'],
            $prompt
        );

        $row = $this->row((int) ($result['lastInsertRowid'] ?? 0));
        if ($row === null) {
            return Response::error('Client profile not found', 404);
        }
        // The only time the full key leaves the server (besides rotate).
        return Response::json($this->toJson($row) + ['key' => $key], 201);
    }

    private function rotate(string $rawId): Response
    {
        $id = $this->parseId($rawId);
        if ($id === null) {
            return Response::error('Invalid profile id', 400);
        }
        if ($this->row($id) === null) {
            return Response::error('Client profile not found', 404);
        }

        $key = Auth::mintClientProfileKey();
        $encrypted = Crypto::encrypt($key);
        $this->db->prepare(
            'UPDATE client_profiles
                SET token_hash = ?, encrypted_key = ?, iv = ?, auth_tag = ?, updated_at = datetime(\'now\')
              WHERE id = ?'
        )->run(
            Auth::hashClientProfileKey($key),
            $encrypted['encrypted'],
            $encrypted['iv'],
            $encrypted['authTag'],
            $id
        );

        $row = $this->row($id);
        return $row === null
            ? Response::error('Client profile not found', 404)
            : Response::json($this->toJson($row) + ['key' => $key]);
    }

    private function update(Request $req, string $rawId): Response
    {
        $id = $this->parseId($rawId);
        if ($id === null) {
            return Response::error('Invalid profile id', 400);
        }

        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid profile update', 400);
        }

        $row = $this->row($id);
        if ($row === null) {
            return Response::error('Client profile not found', 404);
        }

        $name = $row['name'];
        if (array_key_exists('name', $body)) {
            if (!is_string($body['name']) || trim($body['name']) === '' || strlen(trim($body['name'])) > self::MAX_NAME_LEN) {
                return Response::error('Invalid profile update', 400);
            }
            $name = trim($body['name']);
        }

        $prompt = $row['system_prompt'] ?? null;
        if (array_key_exists('systemPrompt', $body)) {
            $value = $body['systemPrompt'];
            if ($value !== null && (!is_string($value) || strlen($value) > self::MAX_PROMPT_LEN)) {
                return Response::error('Invalid profile update', 400);
            }
            // null clears the prompt; the key then authenticates without
            // injecting anything.
            $prompt = (is_string($value) && trim($value) !== '') ? trim($value) : null;
        }

        $enabled = (int) $row['enabled'];
        if (array_key_exists('enabled', $body)) {
            if (!is_bool($body['enabled'])) {
                return Response::error('Invalid profile update', 400);
            }
            $enabled = $body['enabled'] ? 1 : 0;
        }

        $this->db->prepare(
            'UPDATE client_profiles
                SET name = ?, system_prompt = ?, enabled = ?, updated_at = datetime(\'now\')
              WHERE id = ?'
        )->run($name, $prompt, $enabled, $id);

        $fresh = $this->row($id);
        return $fresh === null
            ? Response::error('Client profile not found', 404)
            : Response::json($this->toJson($fresh));
    }

    private function delete(string $rawId): Response
    {
        $id = $this->parseId($rawId);
        if ($id === null) {
            return Response::error('Invalid profile id', 400);
        }
        $result = $this->db->prepare('DELETE FROM client_profiles WHERE id = ?')->run($id);
        if (($result['changes'] ?? 0) === 0) {
            return Response::error('Client profile not found', 404);
        }
        return Response::json(['success' => true]);
    }
}
