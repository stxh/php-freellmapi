<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Support;

/**
 * Request compression — the PHP port of the parts of
 * services/compression/ that pay for themselves on a free-tier gateway.
 *
 * Engines implemented here, all lossless or explicitly lossy-by-policy:
 *   dedup       drop consecutive duplicate messages (lossless)
 *   toolfilter  cap tool-result bodies by lines and characters
 *   relevance   keep the newest window of context up to a char budget
 *   hard-budget drop the oldest turns until an estimated-token target fits
 *
 * The Bun pipeline's remaining engines (lite, read-lifecycle, jsoncompact,
 * aging) are catalogued in the config but are not applied here; a preview
 * reports them as skipped rather than silently pretending.
 *
 * Statistics are persisted in `settings` because PHP has no process to keep a
 * counter in; the shape matches getCompressionStats() in the TS code.
 */
final class Compression
{
    public const SETTING = 'compression';
    public const STATS_SETTING = 'compression_stats';
    public const MODES = ['off', 'lossless', 'standard', 'aggressive'];

    /** Engines with a PHP implementation. */
    private const IMPLEMENTED = ['dedup', 'toolfilter', 'relevance', 'hard-budget'];

    private const ENGINE_DEFAULTS = [
        'dedup' => ['enabled' => true, 'minBlockChars' => 80, 'minBlockLines' => 3],
        'lite' => ['enabled' => true],
        'read-lifecycle' => ['enabled' => true],
        'toolfilter' => [
            'enabled' => true,
            'intensity' => 'standard',
            'maxLinesPerResult' => 120,
            'maxCharsPerResult' => 12_000,
            'disabledFilters' => [],
        ],
        'jsoncompact' => ['enabled' => true, 'minRows' => 8],
        'relevance' => ['enabled' => true, 'maxChars' => 18_000],
        'aging' => ['enabled' => true, 'liveTurns' => 3, 'condenseAfterTurns' => 8],
        'hard-budget' => ['enabled' => true],
    ];

    private const DEFAULT_TARGET_TOKENS = 6000;

    public function __construct(private readonly Db $db)
    {
    }

    // ── Config ────────────────────────────────────────────────────────────

    /** @return array{mode:string,engines:array<string,array<string,mixed>>,trustProjectFilters:bool,prefixFreeze:bool,targetTokens?:int} */
    public function config(): array
    {
        $raw = $this->setting(self::SETTING);
        $stored = $raw !== null && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($stored)) {
            $stored = [];
        }

        $engines = [];
        foreach (self::ENGINE_DEFAULTS as $id => $defaults) {
            $engines[$id] = array_merge($defaults, is_array($stored['engines'][$id] ?? null) ? $stored['engines'][$id] : []);
        }
        foreach (($stored['engines'] ?? []) as $id => $config) {
            if (!isset($engines[$id]) && is_array($config)) {
                $engines[$id] = $config + ['enabled' => true];
            }
        }

        $envMode = strtolower(trim((string) (getenv('FREELLMAPI_COMPRESSION') ?: '')));
        $mode = is_string($stored['mode'] ?? null) && in_array($stored['mode'], self::MODES, true)
            ? $stored['mode']
            : (in_array($envMode, self::MODES, true) ? $envMode : 'off');

        $out = [
            'mode' => $mode,
            'engines' => $engines,
            'trustProjectFilters' => (bool) ($stored['trustProjectFilters'] ?? false),
            'prefixFreeze' => (bool) ($stored['prefixFreeze'] ?? true),
        ];
        if (isset($stored['targetTokens']) && is_numeric($stored['targetTokens'])) {
            $out['targetTokens'] = (int) $stored['targetTokens'];
        }
        return $out;
    }

    private function setting(string $key): ?string
    {
        $row = $this->db->prepare('SELECT value FROM settings WHERE key = ?')->get($key);
        return $row ? (string) $row['value'] : null;
    }

    // ── Pipeline ──────────────────────────────────────────────────────────

    /**
     * @param list<array<string,mixed>> $messages
     * @param array<string,mixed>|null  $tools
     * @return array{messages:list<array<string,mixed>>,stats:array<string,mixed>}
     */
    public function compress(array $messages, ?string $mode = null, ?int $targetTokens = null, ?array $tools = null): array
    {
        $config = $this->config();
        $mode = $mode !== null && in_array($mode, self::MODES, true) ? $mode : $config['mode'];
        $engines = $config['engines'];
        $target = $targetTokens ?? ($config['targetTokens'] ?? null);

        $startedAt = (int) round(microtime(true) * 1000);
        $originalChars = $this->chars($messages);
        $stages = [];
        $current = $messages;

        if ($mode !== 'off') {
            // dedup — consecutive duplicates carry no new information.
            [$current, $stage] = $this->applyDedup($current, $engines['dedup']);
            $stages[] = $stage;

            // toolfilter — tool bodies are the bulk of an agent transcript.
            [$current, $stage] = $this->applyToolFilter($current, $engines['toolfilter']);
            $stages[] = $stage;

            // relevance — keep the newest context inside a char budget.
            [$current, $stage] = $this->applyRelevance($current, $engines['relevance'], $mode);
            $stages[] = $stage;

            // hard-budget — a hard estimated-token ceiling.
            [$current, $stage] = $this->applyHardBudget($current, $engines['hard-budget'], $target ?? self::DEFAULT_TARGET_TOKENS);
            $stages[] = $stage;

            // Catalogue-only engines are reported, never silently applied.
            foreach (['lite', 'read-lifecycle', 'jsoncompact', 'aging'] as $id) {
                $stages[] = [
                    'engine' => $id,
                    'applied' => false,
                    'discarded' => 'unsupported',
                    'savedChars' => 0,
                ];
            }
        } else {
            foreach (array_keys($engines) as $id) {
                $stages[] = ['engine' => $id, 'applied' => false, 'discarded' => 'disabled', 'savedChars' => 0];
            }
        }

        $compressedChars = $this->chars($current);
        $estOriginal = (int) ceil($originalChars / 4);
        $estCompressed = (int) ceil($compressedChars / 4);

        $stats = [
            'originalChars' => $originalChars,
            'compressedChars' => $compressedChars,
            'estOriginalTokens' => $estOriginal,
            'estCompressedTokens' => $estCompressed,
            'estSavedTokens' => max(0, $estOriginal - $estCompressed),
            'enginesApplied' => array_values(array_map(
                static fn (array $s): string => $s['engine'],
                array_filter($stages, static fn (array $s): bool => $s['applied'] === true)
            )),
            'discardedByGate' => array_values(array_map(
                static fn (array $s): string => $s['engine'],
                array_filter($stages, static fn (array $s): bool => $s['applied'] !== true)
            )),
            'durationMs' => (int) round(microtime(true) * 1000) - $startedAt,
            'stages' => $stages,
        ];

        return ['messages' => $current, 'stats' => $stats];
    }

    /** @param list<array<string,mixed>> $messages */
    private function chars(array $messages): int
    {
        $sum = 0;
        foreach ($messages as $message) {
            $sum += strlen($this->messageText($message));
            foreach (($message['tool_calls'] ?? []) as $call) {
                if (is_array($call)) {
                    $sum += strlen((string) ($call['function']['arguments'] ?? ''));
                }
            }
        }
        return $sum;
    }

    private function messageText(array $message): string
    {
        return Support::contentToString($message['content'] ?? null);
    }

    /**
     * @param list<array<string,mixed>> $messages
     * @return array{0:list<array<string,mixed>>,1:array<string,mixed>}
     */
    private function applyDedup(array $messages, array $engine): array
    {
        if (($engine['enabled'] ?? true) !== true) {
            return [$messages, ['engine' => 'dedup', 'applied' => false, 'discarded' => 'disabled', 'savedChars' => 0]];
        }
        $before = $this->chars($messages);
        $out = [];
        $previousKey = null;
        foreach ($messages as $message) {
            $key = (string) ($message['role'] ?? '') . "\0" . $this->messageText($message);
            if ($previousKey !== null && $key === $previousKey) {
                continue;
            }
            $previousKey = $key;
            $out[] = $message;
        }
        $saved = $before - $this->chars($out);
        return [$out, [
            'engine' => 'dedup',
            'applied' => $saved > 0,
            'discarded' => 'unchanged',
            'savedChars' => max(0, $saved),
        ]];
    }

    /**
     * @param list<array<string,mixed>> $messages
     * @return array{0:list<array<string,mixed>>,1:array<string,mixed>}
     */
    private function applyToolFilter(array $messages, array $engine): array
    {
        if (($engine['enabled'] ?? true) !== true) {
            return [$messages, ['engine' => 'toolfilter', 'applied' => false, 'discarded' => 'disabled', 'savedChars' => 0]];
        }
        $maxLines = max(1, (int) ($engine['maxLinesPerResult'] ?? 120));
        $maxChars = max(200, (int) ($engine['maxCharsPerResult'] ?? 12_000));

        $before = $this->chars($messages);
        $out = [];
        foreach ($messages as $message) {
            if (($message['role'] ?? '') !== 'tool') {
                $out[] = $message;
                continue;
            }
            $text = $this->messageText($message);
            $lines = preg_split("/\r?\n/", $text) ?: [];
            $truncated = false;
            if (count($lines) > $maxLines) {
                $lines = array_slice($lines, 0, $maxLines);
                $lines[] = '… (' . (count(preg_split("/\r?\n/", $text) ?: []) - $maxLines) . ' more lines truncated)';
                $truncated = true;
            }
            $joined = implode("\n", $lines);
            if (strlen($joined) > $maxChars) {
                $joined = substr($joined, 0, $maxChars) . '… (truncated)';
                $truncated = true;
            }
            if ($truncated) {
                $message['content'] = $joined;
            }
            $out[] = $message;
        }
        $saved = $before - $this->chars($out);
        return [$out, [
            'engine' => 'toolfilter',
            'applied' => $saved > 0,
            'discarded' => 'unchanged',
            'savedChars' => max(0, $saved),
        ]];
    }

    /**
     * Keep the newest messages inside a character budget, always preserving the
     * leading system prompt and the final turn.
     *
     * @param list<array<string,mixed>> $messages
     * @return array{0:list<array<string,mixed>>,1:array<string,mixed>}
     */
    private function applyRelevance(array $messages, array $engine, string $mode): array
    {
        if (($engine['enabled'] ?? true) !== true) {
            return [$messages, ['engine' => 'relevance', 'applied' => false, 'discarded' => 'disabled', 'savedChars' => 0]];
        }
        $budget = (int) ($engine['maxChars'] ?? 18_000);
        if ($mode === 'aggressive') {
            $budget = max(2_000, (int) floor($budget / 2));
        }
        if ($this->chars($messages) <= $budget) {
            return [$messages, ['engine' => 'relevance', 'applied' => false, 'discarded' => 'unchanged', 'savedChars' => 0]];
        }

        $before = $this->chars($messages);
        $head = [];
        $body = $messages;
        if (($messages[0]['role'] ?? '') === 'system') {
            $head[] = array_shift($body);
        }

        $kept = [];
        $used = $this->chars($head);
        foreach (array_reverse($body) as $message) {
            $size = strlen($this->messageText($message));
            if ($used + $size > $budget && count($kept) > 0) {
                continue;
            }
            $kept[] = $message;
            $used += $size;
        }
        $kept = array_reverse($kept);
        $out = array_merge($head, $kept);
        $saved = $before - $this->chars($out);
        return [$out, [
            'engine' => 'relevance',
            'applied' => $saved > 0,
            'discarded' => 'unchanged',
            'savedChars' => max(0, $saved),
        ]];
    }

    /**
     * @param list<array<string,mixed>> $messages
     * @return array{0:list<array<string,mixed>>,1:array<string,mixed>}
     */
    private function applyHardBudget(array $messages, array $engine, int $targetTokens): array
    {
        if (($engine['enabled'] ?? true) !== true || $targetTokens <= 0) {
            return [$messages, ['engine' => 'hard-budget', 'applied' => false, 'discarded' => 'disabled', 'savedChars' => 0]];
        }
        if ((int) ceil($this->chars($messages) / 4) <= $targetTokens) {
            return [$messages, ['engine' => 'hard-budget', 'applied' => false, 'discarded' => 'unchanged', 'savedChars' => 0]];
        }

        $before = $this->chars($messages);
        $head = [];
        $body = $messages;
        if (($messages[0]['role'] ?? '') === 'system') {
            $head[] = array_shift($body);
        }
        $budgetChars = $targetTokens * 4;
        $kept = [];
        $used = $this->chars($head);
        foreach (array_reverse($body) as $message) {
            $size = strlen($this->messageText($message));
            if ($used + $size > $budgetChars && count($kept) > 0) {
                continue;
            }
            $kept[] = $message;
            $used += $size;
        }
        $out = array_merge($head, array_reverse($kept));
        $saved = $before - $this->chars($out);
        return [$out, [
            'engine' => 'hard-budget',
            'applied' => $saved > 0,
            'discarded' => 'unchanged',
            'savedChars' => max(0, $saved),
        ]];
    }

    // ── Stats ─────────────────────────────────────────────────────────────

    /** Fold one request's stats into the persisted aggregates. */
    public function record(string $mode, array $stats): void
    {
        $agg = $this->statsRaw();
        $agg['requests']++;
        if ($stats['compressedChars'] < $stats['originalChars']) {
            $agg['compressedRequests']++;
        }
        $agg['originalChars'] += (int) $stats['originalChars'];
        $agg['compressedChars'] += (int) $stats['compressedChars'];
        $agg['totalDurationMs'] += (int) $stats['durationMs'];

        $agg['byMode'][$mode] = $agg['byMode'][$mode] ?? ['requests' => 0, 'savedChars' => 0];
        $agg['byMode'][$mode]['requests']++;
        $agg['byMode'][$mode]['savedChars'] += max(0, (int) $stats['originalChars'] - (int) $stats['compressedChars']);

        foreach (($stats['stages'] ?? []) as $stage) {
            $id = (string) ($stage['engine'] ?? '');
            if ($id === '') {
                continue;
            }
            $row = $agg['engines'][$id] ?? ['applied' => 0, 'discarded' => 0, 'savedChars' => 0];
            if (($stage['applied'] ?? false) === true) {
                $row['applied']++;
            } elseif (($stage['discarded'] ?? '') !== 'disabled' && ($stage['discarded'] ?? '') !== 'unchanged') {
                $row['discarded']++;
            }
            $row['savedChars'] += (int) ($stage['savedChars'] ?? 0);
            $agg['engines'][$id] = $row;
        }

        $this->writeStats($agg);
    }

    /** @return array<string,mixed> the shape `/api/compression/stats` returns */
    public function stats(): array
    {
        $agg = $this->statsRaw();
        $savedChars = max(0, $agg['originalChars'] - $agg['compressedChars']);

        $byMode = [];
        foreach ($agg['byMode'] as $mode => $row) {
            $byMode[$mode] = $row + ['estSavedTokens' => (int) floor($row['savedChars'] / 4)];
        }
        ksort($agg['engines']);

        return [
            'requests' => $agg['requests'],
            'compressedRequests' => $agg['compressedRequests'],
            'originalChars' => $agg['originalChars'],
            'compressedChars' => $agg['compressedChars'],
            'estSavedTokens' => (int) floor($savedChars / 4),
            'savingsPercent' => $agg['originalChars'] > 0
                ? round(($savedChars / $agg['originalChars']) * 10_000) / 100
                : 0,
            'avgDurationMs' => $agg['requests'] > 0
                ? round($agg['totalDurationMs'] / $agg['requests'], 2)
                : 0,
            'byMode' => $byMode === [] ? new \stdClass() : $byMode,
            'engines' => $agg['engines'] === [] ? new \stdClass() : $agg['engines'],
        ];
    }

    /** @return array{requests:int,compressedRequests:int,originalChars:int,compressedChars:int,totalDurationMs:int,byMode:array<string,array{requests:int,savedChars:int}>,engines:array<string,array{applied:int,discarded:int,savedChars:int}>} */
    private function statsRaw(): array
    {
        $raw = $this->setting(self::STATS_SETTING);
        $decoded = $raw !== null && $raw !== '' ? json_decode($raw, true) : null;
        $base = [
            'requests' => 0,
            'compressedRequests' => 0,
            'originalChars' => 0,
            'compressedChars' => 0,
            'totalDurationMs' => 0,
            'byMode' => [],
            'engines' => [],
        ];
        if (!is_array($decoded)) {
            return $base;
        }
        return array_merge($base, [
            'requests' => (int) ($decoded['requests'] ?? 0),
            'compressedRequests' => (int) ($decoded['compressedRequests'] ?? 0),
            'originalChars' => (int) ($decoded['originalChars'] ?? 0),
            'compressedChars' => (int) ($decoded['compressedChars'] ?? 0),
            'totalDurationMs' => (int) ($decoded['totalDurationMs'] ?? 0),
            'byMode' => is_array($decoded['byMode'] ?? null) ? $decoded['byMode'] : [],
            'engines' => is_array($decoded['engines'] ?? null) ? $decoded['engines'] : [],
        ]);
    }

    private function writeStats(array $agg): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO settings (key, value) VALUES (?, ?)
                 ON CONFLICT(key) DO UPDATE SET value = excluded.value'
            )->run(self::STATS_SETTING, json_encode($agg, JSON_UNESCAPED_SLASHES) ?: '{}');
        } catch (\Throwable) {
            // Statistics never fail a request.
        }
    }
}
