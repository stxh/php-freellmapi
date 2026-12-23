<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Services\Compression;

/**
 * Compression diagnostics — the PHP port of
 * server/src/routes/bun/compression.ts.
 *
 *   GET  /api/compression/stats    config + persisted savings aggregates
 *   POST /api/compression/preview  dry-run the pipeline, nothing recorded
 */
final class CompressionRoutes
{
    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $compression = new Compression($this->db);

        if ($req->path === '/api/compression/stats' && $req->isMethod('GET')) {
            return Response::json(['config' => $compression->config()] + $compression->stats());
        }

        if ($req->path === '/api/compression/preview' && $req->isMethod('POST')) {
            return $this->preview($req, $compression);
        }

        return Response::error('Not Found', 404, 'not_found');
    }

    /**
     * Accepts raw messages, a full request body containing messages, or a bare
     * string — the dashboard's preview box sends whichever it has.
     */
    private function preview(Request $req, Compression $compression): Response
    {
        $raw = trim($req->raw());
        $body = null;
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            $body = is_array($decoded) ? $decoded : $raw;
        }

        $messages = $this->extractMessages($body);
        if ($messages === null || count($messages) === 0) {
            return Response::error(
                'Preview requires `messages`, a request `body` containing messages, or a string `body`.',
                400
            );
        }

        $mode = null;
        if (is_array($body) && is_string($body['mode'] ?? null) && in_array($body['mode'], Compression::MODES, true)) {
            $mode = $body['mode'];
        }
        $targetTokens = null;
        if (is_array($body) && is_numeric($body['targetTokens'] ?? null) && (int) $body['targetTokens'] > 0) {
            $targetTokens = (int) $body['targetTokens'];
        }
        $tools = is_array($body) && is_array($body['tools'] ?? null) ? $body['tools'] : null;

        $result = $compression->compress($messages, $mode, $targetTokens, $tools);
        $stats = $result['stats'];

        return Response::json([
            'mode' => $mode ?? $compression->config()['mode'],
            'original' => $messages,
            'compressed' => $result['messages'],
            'diff' => [
                'beforeChars' => $stats['originalChars'],
                'afterChars' => $stats['compressedChars'],
                'savedChars' => $stats['originalChars'] - $stats['compressedChars'],
            ],
            // Preview never records: the operator is experimenting, not
            // generating traffic, and mixing the two would inflate the panel.
            'stats' => $stats,
        ]);
    }

    /** @return list<array<string,mixed>>|null */
    private function extractMessages(mixed $body): ?array
    {
        if (is_string($body)) {
            return [['role' => 'user', 'content' => $body]];
        }
        if (!is_array($body)) {
            return null;
        }
        if (is_array($body['messages'] ?? null)) {
            return $this->validateMessages($body['messages']);
        }
        if (is_string($body['body'] ?? null)) {
            return [['role' => 'user', 'content' => $body['body']]];
        }
        if (is_array($body['body'] ?? null) && is_array($body['body']['messages'] ?? null)) {
            return $this->validateMessages($body['body']['messages']);
        }
        return null;
    }

    /**
     * @param array<mixed> $messages
     * @return list<array<string,mixed>>|null
     */
    private function validateMessages(array $messages): ?array
    {
        $out = [];
        foreach ($messages as $message) {
            if (!is_array($message)) {
                return null;
            }
            $role = $message['role'] ?? null;
            if (!in_array($role, ['system', 'user', 'assistant', 'tool'], true)) {
                return null;
            }
            $content = $message['content'] ?? null;
            if (!is_string($content) && $content !== null && !is_array($content)) {
                return null;
            }
            $out[] = $message;
        }
        return $out;
    }
}
