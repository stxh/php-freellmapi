<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Crypto;
use Freellmapi\Providers\ProviderError;
use Freellmapi\Providers\Registry;
use Freellmapi\Services\Fusion;
use Freellmapi\Services\FusionError;
use Freellmapi\Services\RateLimit;
use Freellmapi\Services\Route;
use Freellmapi\Services\Router;

/**
 * OpenAI-compatible proxy surface: GET /v1/models and POST /v1/chat/completions
 * (streaming + non-streaming), with the provider fallback loop. Mirrors the core
 * of server/src/routes/bun/proxy.ts.
 */
final class ProxyRoutes
{
    private const MAX_RETRIES = 20;
    private const COOLDOWN_MS = 120_000;
    private const PAYMENT_COOLDOWN_MS = 86_400_000; // spent credit benches a key for a day

    private Router $router;
    private RateLimit $rl;

    public function __construct(private readonly Db $db)
    {
        $this->rl = new RateLimit($db);
        $this->router = new Router($db, $this->rl);
    }

    // ── /v1/models ────────────────────────────────────────────────────────────
    public function models(): array
    {
        $rows = $this->db->prepare(
            'SELECT platform, model_id, display_name, context_window
             FROM models WHERE enabled = 1 ORDER BY intelligence_rank ASC, id ASC'
        )->all();

        $groups = [];
        foreach ($rows as $r) {
            $key = self::normalizeGroupKey((string) $r['display_name']);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'label' => self::stripProviderSuffix((string) $r['display_name']),
                    'members' => [],
                ];
            }
            $groups[$key]['members'][] = $r;
        }

        $used = [];
        foreach ($groups as &$g) {
            $base = self::slugify($g['label']);
            $slug = $base;
            $n = 2;
            while (in_array($slug, $used, true)) {
                $slug = $base . '-' . $n++;
            }
            $used[] = $slug;
            $g['id'] = $slug;
        }
        unset($g);

        $data = [];
        foreach ($groups as $g) {
            $data[] = [
                'id' => $g['id'],
                'object' => 'model',
                'created' => 0,
                'owned_by' => 'freellmapi',
                'name' => $g['label'],
            ];
        }
        return ['object' => 'list', 'data' => $data];
    }

    // ── /v1/chat/completions ─────────────────────────────────────────────────
    /** @return array{0:Response1,1:null}|array{0:null,1:string} internal */
    public function chatCompletions(array $body, string $rawBody, bool $stream): array
    {
        $messages = $body['messages'] ?? [];

        // Request compression (inert unless the operator enabled a mode): a
        // smaller prompt is provider quota that never gets spent.
        $compression = new \Freellmapi\Services\Compression($this->db);
        $compressionMode = $compression->config()['mode'];
        $compressionStats = null;
        if ($compressionMode !== 'off') {
            $compressed = $compression->compress($messages, null, null, $body['tools'] ?? null);
            if (count($compressed['messages']) > 0) {
                $messages = $compressed['messages'];
                $compressionStats = $compressed['stats'];
                $compression->record($compressionMode, $compressionStats);
            }
        }

        $requestedModel = isset($body['model']) ? (string) $body['model'] : null;
        $maxTokens = isset($body['max_tokens']) ? (int) $body['max_tokens'] : 1000;

        $estimatedInput = 0;
        foreach ($messages as $m) {
            if (is_string($m['content'] ?? null)) {
                $estimatedInput += (int) ceil(strlen($m['content']) / 4);
            }
        }
        $estimatedTotal = $estimatedInput + $maxTokens;

        // `fusion` is a virtual model: it must be intercepted before catalog
        // resolution, and its fan-out calls bypass the single-response cache.
        if (Fusion::isModel($requestedModel)) {
            $fusion = new Fusion($this->db, $this->router, $this->rl);
            try {
                [$fusionBody, $routedVia] = $fusion->run(
                    $messages,
                    $body['fusion'] ?? [],
                    $this->completionOptions($body),
                    $estimatedTotal,
                    Fusion::messagesHaveVision($messages)
                );
            } catch (FusionError $e) {
                return [null, $e->getMessage(), $e->status, $e->errorCode];
            }
            $fusionRoute = new Route(0, 'fusion', Fusion::MODEL_ID, 'Fusion', 0, '', null, null, null, null);
            if ($stream) {
                $gen = $fusion->streamChunks($fusionBody, $body);
                $gen->rewind();
                $first = $gen->valid() ? $gen->current() : null;
                if ($first === null) {
                    return [null, 'fusion produced an empty stream', 502];
                }
                return [[
                    'stream' => $gen,
                    'route' => $fusionRoute,
                    'first' => $first,
                    'routedVia' => $routedVia,
                ], null];
            }
            return [[
                'body' => $fusionBody,
                'route' => $fusionRoute,
                'routedVia' => $routedVia,
            ], null];
        }

        // Resolve explicit model → its model_db_id (best enabled row).
        $preferredModelDbId = null;
        if ($requestedModel !== null && $requestedModel !== '' && strtolower($requestedModel) !== 'auto') {
            $row = $this->resolveModelId($requestedModel);
            if ($row === null) {
                return [null, "Model '{$requestedModel}' is not in the catalog or is disabled."];
            }
            $preferredModelDbId = (int) $row['id'];
        }

        $skipKeys = [];
        $skipModels = [];
        $lastError = null;
        $startedAt = (int) round(microtime(true) * 1000);
        $budgetMs = $this->timeBudgetMs();

        // ── Response cache (non-streaming, tool-free completions only) ──────
        // A hit is a provider request that never happened, i.e. free-tier quota
        // handed back. Streams are never replayed: a cached SSE body would lose
        // the timing that made it look live.
        $cache = new \Freellmapi\Services\ResponseCache($this->db);
        $cacheKey = null;
        if (!$stream && $this->cacheWanted($body) && $cache->enabled() && $cache->isCacheableBody($body)) {
            $cacheKey = $cache->computeKey($body);
            $hit = $cache->lookup($cacheKey);
            if ($hit !== null) {
                return [[
                    'body' => $hit['body'],
                    'route' => new Route(0, $hit['platform'], $hit['modelId'], $hit['modelId'], 0, '', null, null, null, null),
                    'cacheHit' => true,
                ], null];
            }
        }

        for ($attempt = 0; $attempt < self::MAX_RETRIES; $attempt++) {
            // Wall-clock budget: a pool that is failing everywhere must not hold
            // the client for a minute of serial 3-second attempts.
            if ($attempt > 0 && $budgetMs > 0
                && ((int) round(microtime(true) * 1000) - $startedAt) > $budgetMs
            ) {
                return [null, 'Fallback time budget exhausted. Last: ' . ($lastError ?? 'unknown'), 429];
            }

            $route = $this->router->routeRequest($estimatedTotal, $skipKeys, $preferredModelDbId, $skipModels);
            if ($route === null) {
                if ($lastError !== null) {
                    return [null, 'All models rate-limited. Last error: ' . $lastError, 429];
                }
                return [null, 'No routable model: enable a model in the Fallback Chain and configure an API key.', 503];
            }

            $provider = Registry::providerFor($route->platform, $route->baseUrl);
            if ($provider === null) {
                $skipModels[$route->modelDbId] = true;
                $lastError = "platform '{$route->platform}' has no known base URL";
                continue;
            }

            $opts = $this->completionOptions($body);

            // Whatever is left of the wall-clock budget bounds this attempt, so a
            // single stalled upstream cannot hold the whole request open.
            if ($budgetMs > 0) {
                $remaining = $budgetMs - ((int) round(microtime(true) * 1000) - $startedAt);
                if ($remaining > 0) {
                    $opts['timeout_ms'] = max(5_000, $remaining);
                }
            }

            $this->rl->recordRequest($route->platform, $route->modelId, $route->keyId);

            try {
                if ($stream) {
                    // Prime the stream inside the loop: the first frame proves the
                    // upstream is healthy before any byte reaches the client.
                    $gen = $provider->streamChatCompletion($route->apiKey, $messages, $route->modelId, $opts);
                    $gen->rewind();
                    $first = $gen->valid() ? $gen->current() : null;
                    if ($first === null) {
                        throw new \RuntimeException('empty completion stream');
                    }
                    $this->logRequest($route, 'success', $estimatedInput, 0, 0);
                    return [['stream' => $gen, 'route' => $route, 'first' => $first], null];
                }

                $result = $provider->chatCompletion($route->apiKey, $messages, $route->modelId, $opts);
                $usage = $result['usage'] ?? [];
                $this->rl->recordTokens($route->platform, $route->modelId, $route->keyId, (int) ($usage['total_tokens'] ?? 0));
                $this->logRequest(
                    $route,
                    'success',
                    (int) ($usage['prompt_tokens'] ?? $estimatedInput),
                    (int) ($usage['completion_tokens'] ?? 0),
                    0
                );
                if ($cacheKey !== null) {
                    $cache->store($cacheKey, $result, $route->platform, $route->modelId, $route->keyId);
                }
                return [['body' => $result, 'route' => $route], null];
            } catch (ProviderError $e) {
                $this->logRequest($route, 'error', $estimatedInput, 0, 0, $e->getMessage());
                $message = $e->getMessage();

                // The MODEL is gone (retired, unavailable upstream, unsupported
                // id) — the key itself may be perfectly good, so rule this model
                // out and keep walking the chain instead of failing the request.
                if ($this->isModelLevelError($e->status, $message)) {
                    $skipModels[$route->modelDbId] = true;
                    $lastError = $message;
                    continue;
                }

                // Spent credit / exhausted quota is a key-level state that will
                // not heal within a minute: bench it for a day and keep walking.
                if ($this->isPaymentError($e->status, $message)) {
                    $skipKeys[RateLimit::keyId($route->platform, $route->modelId, $route->keyId)] = true;
                    $this->rl->setCooldown($route->platform, $route->modelId, $route->keyId, self::PAYMENT_COOLDOWN_MS);
                    $lastError = $message;
                    continue;
                }

                // A rejected credential is a problem with this key, not with the
                // model: park it and try the platform's next key.
                if ($e->status === 401 || $e->status === 403) {
                    $this->markKeyStatus($route->keyId, 'invalid', $message);
                    $skipKeys[RateLimit::keyId($route->platform, $route->modelId, $route->keyId)] = true;
                    $lastError = $message;
                    continue;
                }

                if ($this->isRetryable($e->status)) {
                    $skipKeys[RateLimit::keyId($route->platform, $route->modelId, $route->keyId)] = true;
                    $this->rl->setCooldown($route->platform, $route->modelId, $route->keyId, self::COOLDOWN_MS);
                    $lastError = $message;
                    continue;
                }
                return [null, "Provider error ({$route->displayName}): " . $message, 502];
            } catch (\Throwable $e) {
                $this->logRequest($route, 'error', $estimatedInput, 0, 0, $e->getMessage());
                $skipKeys[RateLimit::keyId($route->platform, $route->modelId, $route->keyId)] = true;
                $this->rl->setCooldown($route->platform, $route->modelId, $route->keyId, self::COOLDOWN_MS);
                $lastError = $e->getMessage();
                continue;
            }
        }

        return [null, 'All models rate-limited after ' . self::MAX_RETRIES . ' attempts. Last: ' . ($lastError ?? 'unknown'), 429];
    }

    /** @return array<string,mixed> */
    private function completionOptions(array $body): array
    {
        $opts = [
            'temperature' => $body['temperature'] ?? null,
            'top_p' => $body['top_p'] ?? null,
            'max_tokens' => $body['max_tokens'] ?? null,
            'tools' => $body['tools'] ?? null,
            'tool_choice' => $body['tool_choice'] ?? null,
            'parallel_tool_calls' => $body['parallel_tool_calls'] ?? null,
            'stop' => $body['stop'] ?? null,
            'response_format' => $body['response_format'] ?? null,
            'reasoning_effort' => $body['reasoning_effort'] ?? null,
        ];
        return array_filter($opts, static fn ($v) => $v !== null);
    }

    private function resolveModelId(string $requested): ?array
    {
        // Exact per-provider id first, then a canonical slug match.
        $row = $this->db->prepare(
            'SELECT id FROM models WHERE model_id = ? AND enabled = 1 ORDER BY intelligence_rank ASC, id ASC LIMIT 1'
        )->get($requested);
        if ($row) {
            return $row;
        }
        $slug = self::slugify(self::stripProviderSuffix($requested));
        foreach ($this->db->prepare('SELECT id, display_name FROM models WHERE enabled = 1')->all() as $m) {
            if (self::slugify(self::stripProviderSuffix((string) $m['display_name'])) === $slug
                || self::slugify((string) $m['display_name']) === $slug) {
                return $m;
            }
        }
        return null;
    }

    /**
     * Per-request override: `X-FreeLLM-Cache: off` (or `Cache-Control:
     * no-store`) forces a fresh generation, `on` opts a request in even when
     * the global switch is off.
     */
    private function cacheWanted(array $body): bool
    {
        $directive = strtolower(trim((string) ($_SERVER['HTTP_X_FREELLM_CACHE'] ?? '')));
        if ($directive === 'off' || str_contains(strtolower((string) ($_SERVER['HTTP_CACHE_CONTROL'] ?? '')), 'no-store')) {
            return false;
        }
        return true;
    }

    /** FALLBACK_TIME_BUDGET_MS, default 45s; 0 disables the budget. */
    private function timeBudgetMs(): int
    {
        $raw = getenv('FALLBACK_TIME_BUDGET_MS');
        if ($raw !== false && ctype_digit(trim($raw))) {
            return (int) trim($raw);
        }
        return 45_000;
    }

    private function isRetryable(int $status): bool
    {
        return in_array($status, [408, 409, 425, 429, 500, 502, 503, 504, 529], true) || $status === 0;
    }

    /**
     * A failure about the model itself rather than about this key or the
     * network: the provider retired it, does not serve it, or rejected the id.
     * The chain should move on to the next model.
     */
    private function isModelLevelError(int $status, string $message): bool
    {
        if ($status === 404) {
            return true;
        }
        if (!in_array($status, [400, 403, 410, 422], true)) {
            return false;
        }
        $haystack = strtolower($message);
        foreach ([
            'model_unavailable', 'model not found', 'model_not_found', 'model does not exist',
            'unsupported model', 'unknown model', 'invalid model', 'no such model', 'model is not available',
            'model has been retired', 'does not support', 'not a chat model',
            'not supported for chat', 'is not a chat model', 'use /v1/',
        ] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Spent credit / exhausted quota. Providers disagree on the status code
     * (402, 403, even 400), so the body is the reliable signal.
     */
    private function isPaymentError(int $status, string $message): bool
    {
        if ($status === 402) {
            return true;
        }
        $haystack = strtolower($message);
        foreach ([
            'insufficient_balance', 'insufficient balance', 'insufficient_quota',
            'insufficient quota', 'quota_exceeded', 'quota exceeded', 'credit balance',
            'out of credits', 'exceeded your current quota', 'billing',
        ] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** Record a per-key health verdict learned from a real request. */
    private function markKeyStatus(int $keyId, string $status, ?string $error): void
    {
        try {
            $this->db->prepare(
                'UPDATE api_keys SET status = ?, last_checked_at = ?, last_health_error = ? WHERE id = ?'
            )->run($status, gmdate('c'), $error === null ? null : substr($error, 0, 500), $keyId);
        } catch (\Throwable) {
            // Health bookkeeping must never fail the request.
        }
    }

    private function logRequest(Route $route, string $status, int $inputTokens, int $outputTokens, int $latencyMs, ?string $error = null): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO requests (platform, model_id, key_id, status, input_tokens, output_tokens, latency_ms, error)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->run($route->platform, $route->modelId, $route->keyId, $status, $inputTokens, $outputTokens, $latencyMs, $error);
        } catch (\Throwable) {
            // never fail a request over logging
        }
    }

    // ── grouping helpers (mirror services/model-groups.ts) ───────────────────
    public static function stripProviderSuffix(string $name): string
    {
        $s = trim($name);
        do {
            $prev = $s;
            $s = trim((string) preg_replace('/\s*\([^()]*\)\s*$/', '', $s));
            $s = trim((string) preg_replace('/\s+free$/i', '', $s));
        } while ($s !== $prev);
        return $s;
    }

    public static function normalizeGroupKey(string $name): string
    {
        return trim(strtolower((string) preg_replace('/[\s\-_]+/', ' ', self::stripProviderSuffix($name))));
    }

    public static function slugify(string $label): string
    {
        // Lowercase FIRST — stripping on the original would delete capital
        // letters (D/S/V/P…) that aren't in the [a-z0-9] allowlist.
        $slug = strtolower($label);
        $slug = (string) preg_replace('/[^a-z0-9.\s-]/', '', $slug);
        $slug = trim((string) preg_replace('/\s+/', '-', $slug));
        $slug = (string) preg_replace('/-+/', '-', $slug);
        $slug = trim($slug, '-');
        return $slug !== '' ? $slug : 'model';
    }
}
