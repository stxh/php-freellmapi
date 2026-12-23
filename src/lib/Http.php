<?php
declare(strict_types=1);

namespace Freellmapi\Lib;

/**
 * Request value object built from the PHP SAPI superglobals. Route handlers
 * receive one of these instead of poking at $_SERVER / php://input directly,
 * which keeps them portable between php-fpm, php-cgi and `php -S`.
 */
final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        private readonly string $rawBody,
        /** @var array<string,string> lowercased header name → value */
        private readonly array $headers,
        public readonly string $ip,
        public readonly string $host,
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
        $query = $_GET;
        if ($query === []) {
            $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
            if ($qs !== '') {
                parse_str($qs, $query);
            }
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif ($key === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            } elseif ($key === 'CONTENT_LENGTH') {
                $headers['content-length'] = $value;
            }
        }

        // Apache under CGI/FastCGI may drop Authorization from $_SERVER even
        // with CGIPassAuth; getallheaders() reads the raw request either way.
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (is_string($name) && is_string($value) && !isset($headers[strtolower($name)])) {
                    $headers[strtolower($name)] = $value;
                }
            }
        }

        $raw = file_get_contents('php://input');
        if ($raw === false) {
            $raw = '';
        }

        $forwarded = $headers['x-forwarded-for'] ?? null;
        $ip = $forwarded !== null
            ? trim(explode(',', $forwarded)[0])
            : (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

        $host = $headers['host'] ?? (string) ($_SERVER['SERVER_NAME'] ?? 'localhost');

        return new self($method, $path, is_array($query) ? $query : [], $raw, $headers, $ip, $host);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bearer(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth !== null && preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            return trim($m[1]);
        }
        $apiKey = $this->header('x-api-key');
        if ($apiKey !== null && $apiKey !== '') {
            return trim($apiKey);
        }
        return null;
    }

    /** Decoded JSON object. Empty body reads as []. Throws on malformed JSON. */
    public function json(): array
    {
        $text = trim($this->rawBody);
        if ($text === '') {
            return [];
        }
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new HttpError('Invalid JSON', 400, 'invalid_request_error');
        }
        return $decoded;
    }

    /** Decoded JSON, preserving the "was it an array?" distinction for list bodies. */
    public function jsonList(): array
    {
        $text = trim($this->rawBody);
        if ($text === '') {
            return [];
        }
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new HttpError('Invalid JSON', 400, 'invalid_request_error');
        }
        return $decoded;
    }

    public function raw(): string
    {
        return $this->rawBody;
    }

    public function query(string $name, mixed $default = null): mixed
    {
        return $this->query[$name] ?? $default;
    }

    /** @return list<string> */
    public function segments(): array
    {
        return array_values(array_filter(explode('/', $this->path), static fn ($s) => $s !== ''));
    }

    public function isMethod(string ...$methods): bool
    {
        return in_array($this->method, $methods, true);
    }

    public function isLoopback(): bool
    {
        return in_array($this->ip, ['127.0.0.1', '::1', '::ffff:127.0.0.1', 'localhost'], true);
    }

    public function origin(): ?string
    {
        return $this->header('origin');
    }

    /** Clone with an extra/replaced header (used by URL-token injection). */
    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[strtolower($name)] = $value;
        return new self($this->method, $this->path, $this->query, $this->rawBody, $headers, $this->ip, $this->host);
    }

    /** Clone with a rewritten path (used to strip a mount prefix). */
    public function withPath(string $path): self
    {
        return new self($this->method, $path, $this->query, $this->rawBody, $this->headers, $this->ip, $this->host);
    }
}

/** Thrown by handlers/services to short-circuit into an error response. */
final class HttpError extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 400,
        public readonly string $type = 'invalid_request_error',
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message);
    }
}
