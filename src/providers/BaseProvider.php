<?php
declare(strict_types=1);

namespace Freellmapi\Providers;

/**
 * Provider abstraction. The OpenAI-compatible implementation covers all 35
 * gateway platforms registered in Registry; specialized adapters (Google,
 * Cloudflare, Cohere, ...) can subclass BaseProvider later without touching
 * the router or the proxy route.
 */
abstract class BaseProvider
{
    public function __construct(
        public readonly string $platform,
        public readonly string $name,
        public readonly string $baseUrl,
    ) {
    }

    /**
     * @param array<int,array<string,mixed>> $messages
     * @param array<string,mixed>            $options
     * @return array<string,mixed> decoded OpenAI-style chat completion response
     */
    abstract public function chatCompletion(string $apiKey, array $messages, string $modelId, array $options = []): array;

    /**
     * @return \Generator<int,array<string,mixed>> decoded SSE chunk arrays
     */
    abstract public function streamChatCompletion(string $apiKey, array $messages, string $modelId, array $options = []): \Generator;

    /** Lightweight key check; returns true/false (or throws on inconclusive). */
    public function validateKey(string $apiKey): bool
    {
        return $apiKey !== '';
    }
}

/**
 * Generic OpenAI-compatible provider (Groq, Cerebras, NVIDIA, Mistral,
 * OpenRouter, HuggingFace, Ollama, OpenCode, and every relay in Registry).
 */
final class OpenAICompatProvider extends BaseProvider
{
    public function __construct(
        string $platform,
        string $name,
        string $baseUrl,
        private readonly int $timeoutMs = 60_000,
    ) {
        parent::__construct($platform, $name, rtrim($baseUrl, '/'));
    }

    public function chatCompletion(string $apiKey, array $messages, string $modelId, array $options = []): array
    {
        $payload = $this->buildPayload($messages, $modelId, $options, false);
        $timeoutMs = isset($options['timeout_ms']) && is_numeric($options['timeout_ms']) ? (int) $options['timeout_ms'] : null;
        [$status, $body, $err] = $this->request($apiKey, '/chat/completions', $payload, $timeoutMs);
        if ($status < 200 || $status >= 300) {
            throw $this->httpError($status, $body, $err);
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw $this->providerError(502, 'invalid JSON from upstream');
        }
        return $decoded;
    }

    /**
     * Stream the upstream SSE body, yielding each `data:` frame as it arrives.
     *
     * curl_exec would block until the whole response is buffered, which makes
     * "streaming" indistinguishable from a slow non-stream call — the client
     * sees nothing until the last token. A curl_multi/sELECT loop hands control
     * back between chunks, and the write callback parses complete frames into a
     * queue the generator drains, so bytes reach the caller as they land.
     */
    public function streamChatCompletion(string $apiKey, array $messages, string $modelId, array $options = []): \Generator
    {
        $payload = $this->buildPayload($messages, $modelId, $options, true);
        $url = $this->baseUrl . '/chat/completions';
        $headers = $this->headers($apiKey) + ['Accept' => 'text/event-stream'];

        $timeoutSeconds = isset($options['timeout_ms']) && is_numeric($options['timeout_ms'])
            ? max(1, (int) ceil(((float) $options['timeout_ms']) / 1000))
            : (int) ceil($this->timeoutMs / 1000);

        $ch = curl_init($url);
        curl_setopt_array($ch, \Freellmapi\Lib\Net::curlOptions() + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 20,
            // Abort a stream that stops producing bytes instead of waiting out
            // the whole timeout in silence.
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 60,
        ]);

        /** @var list<array<string,mixed>> $frameQueue */
        $frameQueue = [];
        /** @var string $tail */
        $tail = '';
        /** @var string $errorBody */
        $errorBody = '';
        /** @var int $status */
        $status = 0;

        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, string $chunk) use (&$frameQueue, &$tail, &$errorBody, &$status): int {
            $status = $status ?: (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($status >= 400) {
                // Error bodies are JSON, not SSE; collect and fail once done.
                $errorBody .= $chunk;
                return strlen($chunk);
            }
            $tail .= $chunk;
            while (($pos = strpos($tail, "\n")) !== false) {
                $line = trim(substr($tail, 0, $pos));
                $tail = substr($tail, $pos + 1);
                if ($line === '' || !str_starts_with($line, 'data:')) {
                    continue;
                }
                $data = trim(substr($line, 5));
                if ($data === '' || $data === '[DONE]') {
                    continue;
                }
                $decoded = json_decode($data, true);
                if (is_array($decoded)) {
                    $frameQueue[] = $decoded;
                }
            }
            return strlen($chunk);
        });

        $canMulti = function_exists('curl_multi_init')
            && function_exists('curl_multi_exec')
            && function_exists('curl_multi_select')
            && function_exists('curl_multi_add_handle')
            && function_exists('curl_multi_remove_handle')
            && function_exists('curl_multi_close');

        try {
            if ($canMulti) {
                $multi = curl_multi_init();
                curl_multi_add_handle($multi, $ch);

                $running = 0;
                do {
                    $mrc = curl_multi_exec($multi, $running);
                    while (count($frameQueue) > 0) {
                        yield array_shift($frameQueue);
                    }
                    if ($running > 0) {
                        curl_multi_select($multi, 1.0);
                    }
                    if ($mrc !== CURLM_OK && $mrc !== CURLM_CALL_MULTI_PERFORM) {
                        break;
                    }
                } while ($running > 0);

                // Drain whatever the last chunk left queued or terminated.
                while (count($frameQueue) > 0) {
                    yield array_shift($frameQueue);
                }

                curl_multi_remove_handle($multi, $ch);
                curl_multi_close($multi);
            } else {
                // Shared hosts sometimes disable curl_multi_*. Fall back to a
                // blocking exec: frames are collected by WRITEFUNCTION and
                // yielded once the response completes (no live streaming).
                curl_exec($ch);
                while (count($frameQueue) > 0) {
                    yield array_shift($frameQueue);
                }
            }

            $status = $status ?: (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlError = curl_error($ch);
            $curlErrno = curl_errno($ch);

            if ($curlErrno !== 0) {
                throw $this->providerError(0, 'upstream stream failed: ' . $curlError);
            }
            if ($status >= 400) {
                throw $this->httpError($status, $errorBody, '');
            }
        } finally {
            curl_close($ch);
        }
    }

    /** @return array{0:int,1:string,2:string} [status, body, curlError] */
    private function request(string $apiKey, string $path, array $payload, ?int $timeoutMs = null): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, \Freellmapi\Lib\Net::curlOptions() + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $this->headers($apiKey),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeoutMs !== null ? max(1, (int) ceil($timeoutMs / 1000)) : (int) ceil($this->timeoutMs / 1000),
            CURLOPT_CONNECTTIMEOUT => 20,
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($body === false) {
            return [0, '', $err];
        }
        return [$status, (string) $body, $err];
    }

    private function headers(string $apiKey): array
    {
        return [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ];
    }

    private function buildPayload(array $messages, string $modelId, array $options, bool $stream): array
    {
        $payload = [
            'model' => $modelId,
            'messages' => $messages,
        ];
        if ($stream) {
            $payload['stream'] = true;
        }
        foreach (['temperature', 'top_p', 'max_tokens', 'tools', 'tool_choice', 'parallel_tool_calls', 'stop', 'response_format', 'reasoning_effort'] as $k) {
            $value = $options[$k] ?? null;
            if ($value !== null) {
                $payload[$k] = $value;
            }
        }
        return $payload;
    }

    private function httpError(int $status, string $body, string $err): ProviderError
    {
        $msg = $body !== '' ? $body : ('HTTP ' . $status . ($err ? ' ' . $err : ''));
        return new ProviderError($status, $this->platform, $msg);
    }

    private function providerError(int $status, string $msg): ProviderError
    {
        return new ProviderError($status, $this->platform, $msg);
    }
}

/** Carries the upstream HTTP status so the fallback loop can classify it. */
class ProviderError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $platform,
        string $message,
    ) {
        parent::__construct($message, $status);
    }
}
