<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * Minimal MCP server: stateless Streamable HTTP over JSON-RPC 2.0.
 *
 * Implements initialize / ping / tools/list / tools/call, exposing the chat
 * completion and web-search surfaces as tools. Gated by the same unified key
 * as /v1 — the protocol names providers, models and keys.
 */
final class McpRoutes
{
    private const PROTOCOL_VERSION = '2025-06-18';

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        if (Auth::resolveInference($this->db, $req) === null) {
            return Response::error('Invalid API key', 401, 'authentication_error');
        }
        if (!$req->isMethod('POST')) {
            return Response::error('Use POST for MCP JSON-RPC (no server-initiated stream in this build)', 405, 'invalid_request_error');
        }

        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::json(self::err(null, -32700, 'Parse error'), 400);
        }

        $id = $body['id'] ?? null;
        $method = is_string($body['method'] ?? null) ? $body['method'] : '';
        $params = is_array($body['params'] ?? null) ? $body['params'] : [];

        return match ($method) {
            'initialize' => Response::json(self::ok($id, [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'freellmapi', 'version' => '1.0.0'],
            ])),
            'ping' => Response::json(self::ok($id, new \stdClass())),
            'tools/list' => Response::json(self::ok($id, ['tools' => self::tools()])),
            'tools/call' => $this->callTool($id, $params),
            default => Response::json(self::err($id, -32601, 'Method not found: ' . $method)),
        };
    }

    /** @return list<array<string,mixed>> */
    private static function tools(): array
    {
        return [
            [
                'name' => 'chat_completion',
                'description' => 'Run an OpenAI-compatible chat completion through the free-model router.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'messages' => ['type' => 'array', 'description' => 'OpenAI chat messages'],
                        'model' => ['type' => 'string', 'description' => 'Model id or "auto"'],
                        'max_tokens' => ['type' => 'integer'],
                    ],
                    'required' => ['messages'],
                ],
            ],
            [
                'name' => 'web_search',
                'description' => 'Search the web through the configured search engines.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string'],
                        'max_results' => ['type' => 'integer'],
                    ],
                    'required' => ['query'],
                ],
            ],
        ];
    }

    private function callTool(mixed $id, array $params): Response
    {
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        if ($name === 'chat_completion') {
            $messages = is_array($args['messages'] ?? null) ? $args['messages'] : [];
            if ($messages === []) {
                return Response::json(self::err($id, -32602, 'messages is required'));
            }
            $chatBody = array_filter([
                'model' => is_string($args['model'] ?? null) ? $args['model'] : 'auto',
                'messages' => $messages,
                'max_tokens' => is_numeric($args['max_tokens'] ?? null) ? (int) $args['max_tokens'] : null,
            ], static fn ($v): bool => $v !== null);

            $result = (new ProxyRoutes($this->db))->chatCompletions($chatBody, json_encode($chatBody) ?: '{}', false);
            if (($result[1] ?? null) !== null) {
                return Response::json(self::ok($id, [
                    'content' => [['type' => 'text', 'text' => 'error: ' . $result[1]]],
                    'isError' => true,
                ]));
            }
            $choice = $result[0]['body']['choices'][0] ?? [];
            return Response::json(self::ok($id, [
                'content' => [['type' => 'text', 'text' => Support::contentToString($choice['message']['content'] ?? null)]],
                'isError' => false,
            ]));
        }

        if ($name === 'web_search') {
            $query = is_string($args['query'] ?? null) ? trim((string) $args['query']) : '';
            if ($query === '') {
                return Response::json(self::err($id, -32602, 'query is required'));
            }
            $payload = json_encode([
                'query' => $query,
                'max_results' => is_numeric($args['max_results'] ?? null) ? (int) $args['max_results'] : 5,
            ]) ?: '{}';
            $res = (new SearchInferenceRoutes($this->db))->handle(
                new Request('POST', '/v1/search', [], $payload, [], '127.0.0.1', 'localhost')
            );
            $decoded = json_decode($res->body, true);
            $ok = is_array($decoded) && isset($decoded['results']);
            $text = $ok
                ? (string) json_encode($decoded['results'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                : (string) ($decoded['error']['message'] ?? 'search failed');
            return Response::json(self::ok($id, [
                'content' => [['type' => 'text', 'text' => $text]],
                'isError' => !$ok,
            ]));
        }

        return Response::json(self::err($id, -32602, 'Unknown tool: ' . $name));
    }

    /** @return array<string,mixed> */
    private static function ok(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string,mixed> */
    private static function err(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
