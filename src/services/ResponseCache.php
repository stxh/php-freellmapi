<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;

/**
 * Response cache — the PHP port of the storage half of services/cache.ts.
 *
 * A byte-identical prompt served from cache is a provider request that never
 * happened, so a hit gives free-tier quota back. Entries live in the
 * `response_cache` table keyed by a canonical hash of everything that can
 * change the answer; TTL, the temperature ceiling and the entry cap are read
 * on every call so the dashboard can retune them live.
 *
 * Only non-streaming, tool-free completions are cached (streamed bodies cannot
 * be replayed frame-for-frame without also caching the timing that made them
 * look live).
 */
final class ResponseCache
{
    public const ENABLED_SETTING = 'response_cache_enabled';
    public const KEY_VERSION = 4;

    public function __construct(private readonly Db $db)
    {
    }

    // ── Config ────────────────────────────────────────────────────────────

    public function enabled(): bool
    {
        $stored = $this->setting(self::ENABLED_SETTING);
        if ($stored !== null && trim($stored) !== '') {
            return $this->truthy($stored);
        }
        return $this->truthy((string) (getenv('RESPONSE_CACHE') ?: ''));
    }

    /** Master switch, dashboard toggle first, then RESPONSE_CACHE. */
    public function setEnabled(?bool $enabled): void
    {
        $value = $enabled === null ? '' : ($enabled ? '1' : '0');
        $this->db->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        )->run(self::ENABLED_SETTING, $value);
    }

    public function ttlMs(): int
    {
        return (int) ($this->envNumber('RESPONSE_CACHE_TTL_SECONDS', 3600) * 1000);
    }

    public function maxEntries(): int
    {
        return (int) floor($this->envNumber('RESPONSE_CACHE_MAX_ENTRIES', 5000));
    }

    public function maxTemperature(): float
    {
        return $this->envNumber('RESPONSE_CACHE_MAX_TEMPERATURE', 1.0);
    }

    private function envNumber(string $name, float $fallback): float
    {
        $raw = getenv($name);
        if ($raw === false || trim($raw) === '' || !is_numeric(trim($raw))) {
            return $fallback;
        }
        $value = (float) trim($raw);
        return $value >= 0 ? $value : $fallback;
    }

    private function truthy(string $raw): bool
    {
        return preg_match('/^(1|true|on|yes)$/i', trim($raw)) === 1;
    }

    private function setting(string $key): ?string
    {
        $row = $this->db->prepare('SELECT value FROM settings WHERE key = ?')->get($key);
        return $row ? (string) $row['value'] : null;
    }

    // ── Keys ──────────────────────────────────────────────────────────────

    /**
     * Canonical hash of everything that can change the answer. Two requests
     * differing only in one sampling knob must never share an entry.
     */
    public function computeKey(array $body): string
    {
        $model = $body['model'] ?? null;
        $model = (!is_string($model) || $model === '' || $model === 'auto') ? 'auto' : $model;

        $canonical = [
            'v' => self::KEY_VERSION,
            'model' => $model,
            'messages' => $body['messages'] ?? [],
            'temperature' => $body['temperature'] ?? null,
            'top_p' => $body['top_p'] ?? 1,
            'max_tokens' => $body['max_tokens'] ?? null,
            'tools' => $body['tools'] ?? null,
            'tool_choice' => $body['tool_choice'] ?? null,
            'parallel_tool_calls' => $body['parallel_tool_calls'] ?? null,
            'stop' => $body['stop'] ?? null,
            'response_format' => $body['response_format'] ?? null,
            'n' => $body['n'] ?? null,
            'seed' => $body['seed'] ?? null,
            'top_k' => $body['top_k'] ?? null,
            'min_p' => $body['min_p'] ?? null,
            'presence_penalty' => $body['presence_penalty'] ?? null,
            'frequency_penalty' => $body['frequency_penalty'] ?? null,
            'repetition_penalty' => $body['repetition_penalty'] ?? null,
            'reasoning_effort' => $body['reasoning_effort'] ?? null,
        ];
        $json = json_encode($this->canonicalize($canonical), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return hash('sha256', $json === false ? '' : $json);
    }

    /** Sort keys recursively so two structurally equal requests hash alike. */
    private function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $child) {
            $value[$key] = $this->canonicalize($child);
        }
        return $value;
    }

    /** A request is cacheable when its temperature is omitted or at/below the cap. */
    public function isCacheableTemperature(mixed $temperature): bool
    {
        if ($temperature === null) {
            return true;
        }
        if (!is_numeric($temperature)) {
            return true;
        }
        return (float) $temperature <= $this->maxTemperature();
    }

    /** Requests that ask for tools or several choices are pinned to fresh runs. */
    public function isCacheableBody(array $body): bool
    {
        if (isset($body['tools']) && is_array($body['tools']) && count($body['tools']) > 0) {
            return false;
        }
        if (isset($body['n']) && is_numeric($body['n']) && (int) $body['n'] > 1) {
            return false;
        }
        return $this->isCacheableTemperature($body['temperature'] ?? null);
    }

    // ── Reads / writes ────────────────────────────────────────────────────

    /**
     * @return array{body:array<string,mixed>,platform:string,modelId:string}|null
     *         the cached completion plus the route that produced it
     */
    public function lookup(string $key): ?array
    {
        $now = (int) round(microtime(true) * 1000);
        $row = $this->db->prepare(
            'SELECT cache_key, body_json, platform, model_id, expires_at_ms
               FROM response_cache WHERE cache_key = ?'
        )->get($key);

        if ($row === null) {
            $this->bumpCounter('response_cache_lookup_misses');
            return null;
        }
        if ((int) $row['expires_at_ms'] > 0 && (int) $row['expires_at_ms'] <= $now) {
            $this->db->prepare('DELETE FROM response_cache WHERE cache_key = ?')->run($key);
            $this->bumpCounter('response_cache_lookup_misses');
            return null;
        }

        $this->db->prepare(
            'UPDATE response_cache SET hit_count = hit_count + 1, last_hit_at_ms = ? WHERE cache_key = ?'
        )->run($now, $key);
        $this->bumpCounter('response_cache_lookup_hits');

        $decoded = json_decode((string) $row['body_json'], true);
        if (!is_array($decoded)) {
            return null;
        }
        return [
            'body' => $decoded,
            'platform' => (string) $row['platform'],
            'modelId' => (string) $row['model_id'],
        ];
    }

    public function store(string $key, array $body, string $platform, string $modelId, int $keyId): void
    {
        $now = (int) round(microtime(true) * 1000);
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : [];
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return;
        }

        $this->db->prepare(
            'INSERT INTO response_cache
                    (cache_key, body_json, platform, model_id, key_id, prompt_tokens,
                     completion_tokens, hit_count, created_at_ms, last_hit_at_ms, expires_at_ms)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)
             ON CONFLICT(cache_key) DO UPDATE SET body_json = excluded.body_json,
                                                  expires_at_ms = excluded.expires_at_ms'
        )->run(
            $key,
            $json,
            $platform,
            $modelId,
            $keyId > 0 ? $keyId : null,
            (int) ($usage['prompt_tokens'] ?? 0),
            (int) ($usage['completion_tokens'] ?? 0),
            $now,
            $now,
            $now + $this->ttlMs()
        );

        $this->evictOverflow();
    }

    /** Least-recently-used entries go first, so the table stays bounded. */
    private function evictOverflow(): void
    {
        $max = $this->maxEntries();
        if ($max <= 0) {
            return;
        }
        $count = (int) ($this->db->prepare('SELECT COUNT(*) AS n FROM response_cache')->get()['n'] ?? 0);
        if ($count <= $max) {
            return;
        }
        $this->db->prepare(
            'DELETE FROM response_cache WHERE cache_key IN (
                 SELECT cache_key FROM response_cache
                  ORDER BY last_hit_at_ms ASC, created_at_ms ASC
                  LIMIT ?
             )'
        )->run($count - $max);
    }

    /** @return int rows removed */
    public function clear(): int
    {
        return (int) ($this->db->prepare('DELETE FROM response_cache')->run()['changes'] ?? 0);
    }

    // ── Stats ─────────────────────────────────────────────────────────────

    /**
     * @return array{entries:int,totalHits:int,estimatedRequestsSaved:int,
     *               savedPromptTokens:int,savedCompletionTokens:int,
     *               lookupHits:int,lookupMisses:int,hitRate:float}
     */
    public function stats(): array
    {
        $entries = 0;
        $totalHits = 0;
        $savedPrompt = 0;
        $savedCompletion = 0;
        $rows = $this->db->prepare(
            'SELECT hit_count, prompt_tokens, completion_tokens FROM response_cache'
        )->all();
        foreach ($rows as $row) {
            $hits = (int) $row['hit_count'];
            $entries++;
            $totalHits += $hits;
            $savedPrompt += $hits * (int) $row['prompt_tokens'];
            $savedCompletion += $hits * (int) $row['completion_tokens'];
        }

        $lookupHits = (int) ($this->setting('response_cache_lookup_hits') ?? 0);
        $lookupMisses = (int) ($this->setting('response_cache_lookup_misses') ?? 0);
        $lookups = $lookupHits + $lookupMisses;

        return [
            'entries' => $entries,
            'totalHits' => $totalHits,
            'estimatedRequestsSaved' => $totalHits,
            'savedPromptTokens' => $savedPrompt,
            'savedCompletionTokens' => $savedCompletion,
            'lookupHits' => $lookupHits,
            'lookupMisses' => $lookupMisses,
            'hitRate' => $lookups > 0 ? round($lookupHits / $lookups, 4) : 0.0,
        ];
    }

    /**
     * Lookup counters live in `settings` so they survive across requests: PHP
     * has no long-lived process to keep a counter in.
     */
    private function bumpCounter(string $key): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO settings (key, value) VALUES (?, ?)
                 ON CONFLICT(key) DO UPDATE SET value = CAST(CAST(value AS INTEGER) + 1 AS TEXT)'
            )->run($key, '1');
        } catch (\Throwable) {
            // Statistics are diagnostics; never fail the request over them.
        }
    }
}
