<?php
declare(strict_types=1);

namespace Freellmapi\Lib;

/**
 * Minimal response value object. Handlers return one of these and the front
 * controller calls send(). Streaming handlers write straight to output and
 * return Response::noop().
 */
final class Response
{
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string $body = '',
        public bool $noop = false,
    ) {
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self($status, $headers + ['Content-Type' => 'application/json'], self::encode($data));
    }

    public static function text(string $text, int $status = 200, array $headers = []): self
    {
        return new self($status, $headers + ['Content-Type' => 'text/plain; charset=utf-8'], $text);
    }

    public static function html(string $html, int $status = 200, array $headers = []): self
    {
        return new self($status, $headers + ['Content-Type' => 'text/html; charset=utf-8'], $html);
    }

    public static function error(string $message, int $status = 400, string $type = 'invalid_request_error', ?string $code = null): self
    {
        $error = ['message' => $message, 'type' => $type];
        if ($code !== null) {
            $error['code'] = $code;
        }
        return self::json(['error' => $error], $status);
    }

    public static function noop(): self
    {
        return new self(200, [], '', true);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    private static function encode(mixed $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $json === false ? 'null' : $json;
    }

    public function send(): void
    {
        if ($this->noop) {
            return;
        }
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo $this->body;
    }
}
