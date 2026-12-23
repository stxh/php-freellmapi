<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * Playground conversation storage — the PHP port of
 * server/src/routes/bun/conversations.ts.
 *
 *   GET    /api/conversations        summaries for the sidebar
 *   POST   /api/conversations        create
 *   GET    /api/conversations/:id    full transcript
 *   PUT    /api/conversations/:id    full upsert of mutable state
 *   DELETE /api/conversations/:id    delete
 */
final class ConversationsRoutes
{
    private const MAX_TITLE_LEN = 200;
    private const MAX_MESSAGES_BYTES = 2 * 1024 * 1024;
    private const MAX_MODEL_LEN = 200;
    private const MAX_SYSTEM_PROMPT_LEN = 32_000;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $path = $req->path;
        $method = $req->method;

        if ($path === '/api/conversations') {
            if ($method === 'GET') {
                return Response::json($this->list());
            }
            if ($method === 'POST') {
                return $this->create($req);
            }
        }

        if (preg_match('#^/api/conversations/(\d+)$#', $path, $m) === 1) {
            $id = (int) $m[1];
            if ($id <= 0) {
                return $this->notFound();
            }
            switch ($method) {
                case 'GET':
                    $row = $this->row($id);
                    return $row === null ? $this->notFound() : Response::json($this->toJson($row));
                case 'PUT':
                    return $this->update($req, $id);
                case 'DELETE':
                    $changes = $this->db->prepare('DELETE FROM playground_conversations WHERE id = ?')->run($id);
                    return ($changes['changes'] ?? 0) === 0 ? $this->notFound() : Response::json(['success' => true]);
            }
        }

        return Response::error('Not found', 404, 'not_found');
    }

    private function notFound(): Response
    {
        return Response::error('Conversation not found', 404);
    }

    private function row(int $id): ?array
    {
        return $this->db->prepare('SELECT * FROM playground_conversations WHERE id = ?')->get($id);
    }

    /** @return array<string,mixed> */
    private function toJson(array $row): array
    {
        $messages = json_decode((string) ($row['messages_json'] ?? '[]'), true);
        return [
            'id' => (int) $row['id'],
            'title' => (string) ($row['title'] ?? ''),
            'messages' => is_array($messages) ? array_values($messages) : [],
            'model' => $row['model'] ?? null,
            'systemPrompt' => $row['system_prompt'] ?? null,
            'createdAt' => (int) ($row['created_at_ms'] ?? 0),
            'updatedAt' => (int) ($row['updated_at_ms'] ?? 0),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function list(): array
    {
        $rows = $this->db->prepare(
            'SELECT id, title, model, messages_json, created_at_ms, updated_at_ms
               FROM playground_conversations
              ORDER BY updated_at_ms DESC, id DESC'
        )->all();

        $out = [];
        foreach ($rows as $row) {
            $messages = json_decode((string) ($row['messages_json'] ?? '[]'), true);
            $out[] = [
                'id' => (int) $row['id'],
                'title' => (string) ($row['title'] ?? ''),
                'model' => $row['model'] ?? null,
                'messageCount' => is_array($messages) ? count($messages) : 0,
                'createdAt' => (int) ($row['created_at_ms'] ?? 0),
                'updatedAt' => (int) ($row['updated_at_ms'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Validate the mutable fields. Returns the cleaned patch, or a Response to
     * send as-is.
     *
     * @return array{0:?array,1:?Response}
     */
    private function parseBody(Request $req, string $errorMessage): array
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return [null, Response::error($errorMessage, 400)];
        }

        $patch = [];
        if (array_key_exists('title', $body)) {
            if (!is_string($body['title']) || strlen($body['title']) > self::MAX_TITLE_LEN) {
                return [null, Response::error($errorMessage, 400)];
            }
            $patch['title'] = $body['title'];
        }
        if (array_key_exists('model', $body)) {
            $model = $body['model'];
            if ($model !== null && (!is_string($model) || strlen($model) > self::MAX_MODEL_LEN)) {
                return [null, Response::error($errorMessage, 400)];
            }
            $patch['model'] = $model;
        }
        if (array_key_exists('systemPrompt', $body)) {
            $prompt = $body['systemPrompt'];
            if ($prompt !== null && (!is_string($prompt) || strlen($prompt) > self::MAX_SYSTEM_PROMPT_LEN)) {
                return [null, Response::error($errorMessage, 400)];
            }
            $patch['systemPrompt'] = $prompt;
        }
        if (array_key_exists('messages', $body)) {
            if (!is_array($body['messages']) || !array_is_list($body['messages'])) {
                return [null, Response::error($errorMessage, 400)];
            }
            foreach ($body['messages'] as $message) {
                if (!is_array($message)
                    || !in_array($message['role'] ?? null, ['user', 'assistant'], true)
                    || !is_string($message['content'] ?? null)
                ) {
                    return [null, Response::error($errorMessage, 400)];
                }
            }
            $json = json_encode($body['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return [null, Response::error($errorMessage, 400)];
            }
            if (strlen($json) > self::MAX_MESSAGES_BYTES) {
                return [null, Response::error(
                    'Conversation is too large to save (' . (int) round(strlen($json) / 1024) . ' KB; the limit is '
                    . (int) round(self::MAX_MESSAGES_BYTES / 1024) . ' KB). Start a new conversation to keep going.',
                    413,
                    'conversation_too_large'
                )];
            }
            $patch['messages_json'] = $json;
        }

        // Unknown fields are rejected, like the strict zod schema on the Bun side.
        $known = ['title', 'messages', 'model', 'systemPrompt'];
        foreach (array_keys($body) as $key) {
            if (!in_array($key, $known, true)) {
                return [null, Response::error($errorMessage, 400)];
            }
        }

        return [$patch, null];
    }

    private function create(Request $req): Response
    {
        [$patch, $error] = $this->parseBody($req, 'Invalid conversation');
        if ($error !== null) {
            return $error;
        }
        $now = Support::nowMs();
        $result = $this->db->prepare(
            'INSERT INTO playground_conversations
                    (title, messages_json, model, system_prompt, created_at_ms, updated_at_ms)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->run(
            $patch['title'] ?? '',
            $patch['messages_json'] ?? '[]',
            $patch['model'] ?? null,
            $patch['systemPrompt'] ?? null,
            $now,
            $now
        );

        $row = $this->row((int) ($result['lastInsertRowid'] ?? 0));
        return $row === null
            ? Response::error('Conversation not found', 404)
            : Response::json($this->toJson($row), 201);
    }

    private function update(Request $req, int $id): Response
    {
        $row = $this->row($id);
        if ($row === null) {
            return $this->notFound();
        }
        [$patch, $error] = $this->parseBody($req, 'Invalid conversation update');
        if ($error !== null) {
            return $error;
        }

        $this->db->prepare(
            'UPDATE playground_conversations
                SET title = ?, messages_json = ?, model = ?, system_prompt = ?, updated_at_ms = ?
              WHERE id = ?'
        )->run(
            $patch['title'] ?? (string) $row['title'],
            $patch['messages_json'] ?? (string) $row['messages_json'],
            array_key_exists('model', $patch) ? $patch['model'] : $row['model'],
            array_key_exists('systemPrompt', $patch) ? $patch['systemPrompt'] : $row['system_prompt'],
            Support::nowMs(),
            $id
        );

        $fresh = $this->row($id);
        return $fresh === null ? $this->notFound() : Response::json($this->toJson($fresh));
    }
}
