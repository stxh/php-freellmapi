<?php
declare(strict_types=1);

/**
 * Response helpers: JSON envelope, CORS, and the SSE writer used to stream an
 * upstream chat-completion generator to the client with X-Accel-Buffering: no
 * (so nginx/caddy don't buffer the stream). Mirrors the streaming half of
 * server/src/routes/bun/proxy.ts.
 */

namespace Freellmapi\Routes;

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function error_response(string $message, string $type = 'invalid_request_error', int $status = 400, ?string $code = null): void
{
    $error = ['message' => $message, 'type' => $type];
    if ($code !== null) {
        $error['code'] = $code;
    }
    json_response(['error' => $error], $status);
}

function apply_cors(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ($origin !== null) {
        header('Access-Control-Allow-Origin: ' . $origin);
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
    header('Access-Control-Allow-Credentials: true');
}

/**
 * Stream a chat-completion generator as OpenAI-style SSE.
 *
 * @param \Generator<int,array<string,mixed>> $gen
 * @param array<string,mixed>                 $first  the already-primed first chunk
 * @param array{platform:string,modelId:string} $route
 */
function stream_sse(\Generator $gen, array $first, array $route): void
{
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');
    $routedVia = $route['routedVia'] ?? ($route['platform'] . '/' . $route['modelId']);
    header('X-Routed-Via: ' . $routedVia);
    @ob_end_flush();
    flush();

    $write = static function (array $chunk): void {
        echo 'data: ' . json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        flush();
    };

    $write($first);
    while ($gen->valid()) {
        $gen->next();
        if (!$gen->valid()) {
            break;
        }
        $chunk = $gen->current();
        if (is_array($chunk)) {
            $write($chunk);
        }
        if (connection_aborted()) {
            break;
        }
    }
    echo "data: [DONE]\n\n";
    flush();
}
