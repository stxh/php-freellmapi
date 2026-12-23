<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Crypto;
use Freellmapi\Providers\ProviderError;
use Freellmapi\Providers\Registry;

/**
 * Virtual `fusion` model.
 *
 * Port of server/src/services/fusion.ts: pick a diverse panel from the active
 * fallback chain, call each member with its own key rotation, then synthesize
 * the survivors with a judge (or return the best single answer). The result is
 * an ordinary OpenAI chat-completion body with `model: "fusion"` plus the
 * `_fusion` / optional `x_fusion` trace fields.
 */
final class Fusion
{
    public const MODEL_ID = 'fusion';

    private const DEFAULT_K = 4;
    private const HARD_MAX_K = 8;
    private const SYNTHESIS_QUORUM = 2;
    private const MAX_SLOT_ATTEMPTS = 4;
    private const MAX_JUDGE_ATTEMPTS = 6;
    private const DEFAULT_TOOL_TIMEOUT_MS = 12_000;
    private const MAX_TOOL_TIMEOUT_MS = 120_000;
    private const COOLDOWN_MS = 120_000;
    private const PAYMENT_COOLDOWN_MS = 86_400_000;

    private const JUDGE_SYSTEM_PROMPT =
        "You are the final author of a single answer. Several AI assistants each independently answered the user's most recent message; their answers are provided below, anonymized as \"Response 1\", \"Response 2\", etc. " .
        'IMPORTANT: the user will NEVER see any of those individual responses — they only ever see what you write — so your answer must be COMPLETE and fully STAND-ALONE on its own. ' .
        'Take the best parts of every response, combine the correct and most useful ideas into one coherent whole, resolve any contradictions by reasoning about which is actually right (do not just average or list options), and fill in anything they all missed. ' .
        'Then REWRITE it all from scratch, in your own words, as one clear, well-structured, self-contained answer that makes complete sense by itself. ' .
        'Do not mention that other answers exist, do not refer to "Response 1/2/3", do not compare the responses, and do not describe your process — just deliver the final, authoritative answer directly to the user.';

    private Settings $settings;

    public function __construct(
        private readonly Db $db,
        private readonly Router $router,
        private readonly RateLimit $rl,
    ) {
        $this->settings = new Settings($db);
    }

    public static function isModel(?string $model): bool
    {
        if ($model === null || $model === '') {
            return false;
        }
        $lower = strtolower($model);
        return $lower === self::MODEL_ID || str_starts_with($lower, self::MODEL_ID . ':');
    }

    public static function messagesHaveVision(array $messages): bool
    {
        foreach ($messages as $message) {
            if (self::contentHasImage($message['content'] ?? null)) {
                return true;
            }
        }
        return false;
    }

    private static function contentHasImage(mixed $content): bool
    {
        if (is_array($content)) {
            foreach ($content as $part) {
                if (is_array($part)) {
                    $type = strtolower((string) ($part['type'] ?? ''));
                    if ($type === 'image' || $type === 'image_url' || isset($part['image_url']) || isset($part['image'])) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * @return array{0:array<string,mixed>,1:string} [response body, routed-via header]
     */
    public function run(array $messages, mixed $inlineConfig, array $options, int $estimatedTokens, bool $vision = false): array
    {
        $config = $this->effectiveConfig(is_array($inlineConfig) ? $inlineConfig : []);
        $strategy = (string) $config['strategy'];
        $vision = $vision || self::messagesHaveVision($messages);

        $tools = $options['tools'] ?? [];
        $requireTools = is_array($tools) && count($tools) > 0;
        $toolChoice = $options['tool_choice'] ?? null;
        $requiredToolName = is_array($toolChoice) ? (string) ($toolChoice['function']['name'] ?? '') : '';
        $requiresToolCall = $toolChoice === 'required' || is_array($toolChoice);
        $acceptsToolCall = $toolChoice !== 'none';

        $selection = $this->selectPanel($config, [
            'requireTools' => $requireTools,
            'requireVision' => $vision,
            'estimatedTokens' => $estimatedTokens,
        ]);
        $panel = $selection['panel'];
        $overflow = $selection['overflow'];
        $dropped = $selection['dropped'];

        if (count($panel) === 0) {
            // Only the size gate rejected everything: retrying the same prompt
            // cannot help, so tell the caller to shrink it (matches TS 413).
            $retry = $this->selectPanel($config, [
                'requireTools' => $requireTools,
                'requireVision' => $vision,
                'estimatedTokens' => 1,
            ]);
            if (count($retry['panel']) > 0) {
                throw $this->contextTooLargeError($estimatedTokens);
            }
            $hint = $vision
                ? 'No vision-capable model is servable for the panel. Enable a vision model in the Fallback Chain or pass `fusion.models` with vision-capable model ids.'
                : 'Provide `fusion.models` with enabled model ids, or enable models in the Fallback Chain.';
            throw new FusionError('fusion: no usable models for the panel. ' . $hint, 400, 'invalid_request_error');
        }

        $slotOptions = $options;
        if ($requireTools && !isset($slotOptions['timeout_ms'])) {
            $slotOptions['timeout_ms'] = $this->toolTimeoutMs();
        }

        $target = count($panel);
        $candidates = array_merge($panel, $overflow);
        $answers = [];
        $okCount = 0;
        $cursor = 0;

        if ($requireTools) {
            // Tool calls are actions: walk candidates one at a time and stop at
            // the first valid structured call instead of running parallel side
            // effects across the panel.
            foreach ($candidates as $candidate) {
                $answer = $this->runSlot($candidate, $messages, $slotOptions, $estimatedTokens, $requiredToolName);
                $answers[] = $answer;
                if ($answer['status'] === 'ok' && ($answer['content'] !== '' || count($answer['toolCalls']) > 0)) {
                    $okCount++;
                    if (count($answer['toolCalls']) > 0 && $acceptsToolCall) {
                        break;
                    }
                    if (!$acceptsToolCall || (!$requiresToolCall && $okCount >= $target)) {
                        break;
                    }
                }
            }
        } else {
            while ($okCount < $target && $cursor < count($candidates)) {
                $wave = array_slice($candidates, $cursor, $target - $okCount);
                $cursor += count($wave);
                foreach ($wave as $candidate) {
                    $answer = $this->runSlot($candidate, $messages, $slotOptions, $estimatedTokens, $requiredToolName);
                    $answers[] = $answer;
                    if ($answer['status'] === 'ok' && ($answer['content'] !== '' || count($answer['toolCalls']) > 0)) {
                        $okCount++;
                    }
                }
            }
        }

        $survivors = [];
        foreach ($answers as $answer) {
            if ($answer['status'] === 'ok' && ($answer['content'] !== '' || count($answer['toolCalls']) > 0)) {
                $survivors[] = $answer;
            }
        }
        if (count($survivors) === 0) {
            throw $this->emptyPanelError($answers, $estimatedTokens);
        }

        $usage = $this->zeroUsage();
        foreach ($survivors as $answer) {
            $usage = $this->addUsage($usage, $answer['usage']);
        }

        // A structured tool call wins outright; synthesis would be unsafe.
        $toolWinner = null;
        foreach ($survivors as $answer) {
            if (count($answer['toolCalls']) > 0 && count($answer['rawChoice']) > 0) {
                $toolWinner = $answer;
                break;
            }
        }
        if ($toolWinner !== null) {
            $choice = $toolWinner['rawChoice'];
            $choice['finish_reason'] = 'tool_calls';
            $response = $this->makeResponse([$choice], $usage);
            $winner = ['platform' => $toolWinner['platform'], 'model' => $toolWinner['modelId']];
            $response['_fusion'] = [
                'panel' => $this->panelSummary($survivors),
                'judge' => null,
                'synthesized' => false,
                'tool_call_winner' => $winner,
            ];
            if ($config['expose_panel']) {
                $response['x_fusion'] = [
                    'strategy' => $strategy,
                    'synthesized' => false,
                    'judge' => null,
                    'panel_requested' => array_column($panel, 'modelId'),
                    'dropped' => $dropped,
                    'tool_call_winner' => $winner,
                    'panel' => $this->panelTrace($answers, true),
                ];
            }
            $routedVia = 'fusion(' . implode('+', array_column($survivors, 'modelId'))
                . ' -> tool_call:' . $toolWinner['modelId'] . ')';
            return [$response, $routedVia];
        }

        if ($requiresToolCall) {
            throw new FusionError(
                'fusion: no panel model returned the required tool call. Try again or pick a tool-capable `fusion.models` entry.',
                502,
                'provider_error'
            );
        }

        $textSurvivors = array_values(array_filter(
            $survivors,
            static fn (array $a): bool => $a['content'] !== ''
        ));

        $finalText = '';
        $judgeLabel = null;
        $judgeRouteLabel = null;
        $synthesized = false;

        if (count($textSurvivors) < self::SYNTHESIS_QUORUM || $strategy === 'best_of') {
            $finalText = $this->longestAnswer($textSurvivors);
        } else {
            $judgeMessages = $this->buildJudgeMessages($messages, $textSurvivors, $vision);
            $judgeEstimate = $estimatedTokens;
            foreach ($textSurvivors as $answer) {
                $judgeEstimate += (int) ceil(strlen($answer['content']) / 4);
            }
            $judgeOptions = $options;
            if ($requireTools) {
                unset($judgeOptions['tools'], $judgeOptions['tool_choice'], $judgeOptions['parallel_tool_calls']);
            }

            $configJudge = $config['judge'];
            // Use runJudgeStreaming so the client sees the judge answer live.
            $judge = $this->runJudgeStreaming(
                function (array $skipKeys, array $skipModels) use ($configJudge, $judgeEstimate, $requireTools): ?Route {
                    if ($configJudge !== null && $configJudge !== '') {
                        $candidate = $this->resolveCandidate((string) $configJudge);
                        if ($candidate === null) {
                            return null;
                        }
                        return $this->router->routePinnedModel($candidate['modelDbId'], $judgeEstimate, $skipKeys);
                    }
                    return $this->router->routeRequest($judgeEstimate, $skipKeys, null, $skipModels);
                },
                $judgeMessages,
                $judgeOptions,
                $judgeEstimate,
                self::MAX_JUDGE_ATTEMPTS,
                static fn (): string => 'rate_limited',
                []
            );

            if ($judge['ok'] && $judge['text'] !== '') {
                $finalText = $judge['text'];
                $synthesized = true;
                if ($judge['route'] !== null) {
                    $judgeRouteLabel = ['platform' => $judge['route']->platform, 'model' => $judge['route']->modelId];
                    $judgeLabel = $judge['route']->platform . '/' . $judge['route']->modelId;
                }
                $usage = $this->addUsage($usage, $judge['usage']);
            } else {
                $finalText = $this->longestAnswer($textSurvivors);
            }
        }

        $response = $this->makeResponse([[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => $finalText],
            'finish_reason' => 'stop',
        ]], $usage);
        $response['_fusion'] = [
            'panel' => $this->panelSummary($survivors),
            'judge' => $judgeRouteLabel,
            'synthesized' => $synthesized,
        ];
        if ($config['expose_panel']) {
            $response['x_fusion'] = [
                'strategy' => $strategy,
                'synthesized' => $synthesized,
                'judge' => $judgeLabel,
                'panel_requested' => array_column($panel, 'modelId'),
                'dropped' => $dropped,
                'panel' => $this->panelTrace($answers, false),
            ];
        }

        $routedVia = 'fusion(' . implode('+', array_column($textSurvivors, 'modelId'))
            . ($synthesized && $judgeLabel !== null ? ' -> ' . $judgeLabel : '') . ')';
        return [$response, $routedVia];
    }

    /** Turn a buffered fusion response into OpenAI-style SSE frames. */
    public function streamChunks(array $response, array $body): \Generator
    {
        $created = (int) ($response['created'] ?? time());
        $meta = [];
        foreach (['_fusion', 'x_fusion'] as $key) {
            if (array_key_exists($key, $response)) {
                $meta[$key] = $response[$key];
            }
        }
        $base = [
            'id' => (string) ($response['id'] ?? ''),
            'object' => 'chat.completion.chunk',
            'created' => $created,
            'model' => self::MODEL_ID,
        ];
        $choice = $response['choices'][0] ?? [];
        $finish = $choice['finish_reason'] ?? 'stop';
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];

        yield $base + $meta + [
            'choices' => [[
                'index' => 0,
                'delta' => ['role' => 'assistant'],
                'finish_reason' => null,
            ]],
        ];

        if (isset($message['tool_calls']) && is_array($message['tool_calls'])) {
            $tools = [];
            foreach ($message['tool_calls'] as $i => $tool) {
                $tools[] = ['index' => $i] + (is_array($tool) ? $tool : []);
            }
            yield $base + [
                'choices' => [[
                    'index' => 0,
                    'delta' => ['tool_calls' => $tools],
                    'finish_reason' => null,
                ]],
            ];
        } else {
            $content = (string) ($message['content'] ?? '');
            foreach (str_split($content, 96) as $part) {
                if ($part === '') {
                    continue;
                }
                yield $base + [
                    'choices' => [[
                        'index' => 0,
                        'delta' => ['content' => $part],
                        'finish_reason' => null,
                    ]],
                ];
            }
        }

        yield $base + [
            'choices' => [[
                'index' => 0,
                'delta' => [],
                'finish_reason' => $finish,
            ]],
        ];

        if ((bool) ($body['stream_options']['include_usage'] ?? false)) {
            yield $base + [
                'choices' => [],
                'usage' => $response['usage'] ?? $this->zeroUsage(),
            ];
        }
    }

    // ── config ───────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function effectiveConfig(array $request): array
    {
        $saved = $this->savedConfig();
        $requestModels = [];
        foreach (is_array($request['models'] ?? null) ? $request['models'] : [] as $model) {
            if (is_string($model) && trim($model) !== '') {
                $requestModels[] = trim($model);
            }
        }
        $models = count($requestModels) > 0
            ? $requestModels
            : ($saved['mode'] === 'explicit' ? $saved['models'] : []);

        $judge = $request['judge'] ?? $saved['judge'];
        if (!is_string($judge) || trim($judge) === '') {
            $judge = null;
        } else {
            $judge = trim($judge);
        }

        $strategy = $request['strategy'] ?? $saved['strategy'];
        if (!in_array($strategy, ['synthesize', 'best_of'], true)) {
            $strategy = $saved['strategy'];
        }

        $k = $request['k'] ?? $saved['k'];
        if (!is_numeric($k) || (int) $k <= 0) {
            $k = $saved['k'];
        }

        return [
            'models' => $models,
            'k' => $this->clampK((int) $k),
            'judge' => $judge,
            'strategy' => $strategy,
            'expose_panel' => array_key_exists('expose_panel', $request)
                ? (bool) $request['expose_panel']
                : (bool) $saved['expose_panel'],
        ];
    }

    /** @return array<string,mixed> */
    private function savedConfig(): array
    {
        $raw = $this->settings->get('fusion_config');
        $decoded = $raw !== null && $raw !== '' ? json_decode($raw, true) : null;
        if (is_array($decoded)
            && in_array($decoded['mode'] ?? null, ['auto', 'explicit'], true)
            && is_numeric($decoded['k'] ?? null)
            && in_array($decoded['strategy'] ?? null, ['synthesize', 'best_of'], true)
        ) {
            $models = [];
            foreach (is_array($decoded['models'] ?? null) ? $decoded['models'] : [] as $model) {
                if (is_string($model) && trim($model) !== '') {
                    $models[] = trim($model);
                }
            }
            $judge = $decoded['judge'] ?? null;
            return [
                'mode' => $decoded['mode'],
                'models' => array_slice(array_values(array_unique($models)), 0, $this->maxK()),
                'judge' => is_string($judge) && trim($judge) !== '' ? trim($judge) : null,
                'k' => $this->clampK((int) $decoded['k']),
                'strategy' => $decoded['strategy'],
                'expose_panel' => (bool) ($decoded['expose_panel'] ?? false),
            ];
        }
        return [
            'mode' => 'auto',
            'models' => [],
            'judge' => null,
            'k' => $this->defaultK(),
            'strategy' => 'synthesize',
            'expose_panel' => false,
        ];
    }

    private function maxK(): int
    {
        return $this->intSetting('fusion_max_k', self::HARD_MAX_K, self::HARD_MAX_K);
    }

    private function defaultK(): int
    {
        return $this->clampK($this->intSetting('fusion_default_k', self::DEFAULT_K, $this->maxK()));
    }

    private function clampK(int $k): int
    {
        return max(1, min($k, $this->maxK()));
    }

    private function intSetting(string $key, int $default, int $ceiling): int
    {
        $raw = $this->settings->get($key);
        $n = $raw !== null && ctype_digit(trim($raw)) ? (int) trim($raw) : $default;
        return $n > 0 ? min($n, $ceiling) : $default;
    }

    private function toolTimeoutMs(): int
    {
        return $this->intSetting('fusion_tool_timeout_ms', self::DEFAULT_TOOL_TIMEOUT_MS, self::MAX_TOOL_TIMEOUT_MS);
    }

    // ── panel selection ──────────────────────────────────────────────────────

    /**
     * @return array{panel:array<int,array<string,mixed>>,overflow:array<int,array<string,mixed>>,dropped:array<int,string>}
     */
    private function selectPanel(array $config, array $requirements): array
    {
        $maxK = $this->maxK();
        if (count($config['models']) > 0) {
            $panel = [];
            $dropped = [];
            $seen = [];
            foreach ($config['models'] as $id) {
                if (count($panel) >= $maxK) {
                    $dropped[] = $id . ' (over cap of ' . $maxK . ')';
                    continue;
                }
                $candidate = $this->resolveCandidate((string) $id);
                if ($candidate === null) {
                    $dropped[] = $id . ' (unknown or disabled)';
                    continue;
                }
                if (!empty($requirements['requireTools']) && !$candidate['supportsTools']) {
                    $dropped[] = $id . ' (no tool-calling support)';
                    continue;
                }
                if (!empty($requirements['requireVision']) && !$candidate['supportsVision']) {
                    $dropped[] = $id . ' (no vision support)';
                    continue;
                }
                if (isset($seen[$candidate['modelDbId']])) {
                    continue;
                }
                $seen[$candidate['modelDbId']] = true;
                $panel[] = $candidate;
            }
            return ['panel' => $panel, 'overflow' => [], 'dropped' => $dropped];
        }

        $k = $this->clampK((int) ($config['k'] ?? $this->defaultK()));
        $ordered = $this->orderedChain(
            (int) $requirements['estimatedTokens'],
            !empty($requirements['requireTools']),
            !empty($requirements['requireVision'])
        );
        $full = $this->diversifyChain($ordered);
        return [
            'panel' => array_slice($full, 0, $k),
            'overflow' => array_slice($full, $k, $k),
            'dropped' => [],
        ];
    }

    /** Active chain filtered to models that can actually serve right now. */
    private function orderedChain(int $estimatedTokens, bool $requireTools, bool $requireVision): array
    {
        $rows = $this->router->activeChain();
        $candidates = [];
        foreach ($rows as $row) {
            if ($requireTools && empty($row['supports_tools'])) {
                continue;
            }
            if ($requireVision && empty($row['supports_vision'])) {
                continue;
            }
            if (!$this->rowFitsRequestSize($row, $estimatedTokens)) {
                continue;
            }
            if (!$this->rowHasUsableKey($row)) {
                continue;
            }
            $candidates[] = $this->candidateFromRow($row);
        }
        usort($candidates, static function (array $a, array $b): int {
            return ($a['priority'] ?? 0) <=> ($b['priority'] ?? 0)
                ?: strcmp($a['platform'], $b['platform'])
                ?: strcmp($a['modelId'], $b['modelId']);
        });
        return $candidates;
    }

    /** @return array<string,mixed> */
    private function candidateFromRow(array $row): array
    {
        $dbId = (int) ($row['model_db_id'] ?? $row['id'] ?? 0);
        $modelId = (string) ($row['model_id'] ?? '');
        return [
            'modelDbId' => $dbId,
            'platform' => (string) ($row['platform'] ?? ''),
            'modelId' => $modelId,
            'displayName' => (string) ($row['display_name'] ?? $modelId),
            'supportsVision' => !empty($row['supports_vision']),
            'supportsTools' => !empty($row['supports_tools']),
            'priority' => (int) ($row['priority'] ?? 0),
        ];
    }

    /** Exact model id first; unify group ids when no direct row matches. */
    private function resolveCandidate(string $modelId): ?array
    {
        $rows = $this->db->prepare(
            'SELECT id, platform, model_id, display_name, supports_vision, supports_tools, intelligence_rank
               FROM models WHERE model_id = ? AND enabled = 1
              ORDER BY intelligence_rank ASC, id ASC'
        )->all($modelId);
        if (count($rows) > 0) {
            foreach ($rows as $row) {
                if (count($this->routableKeyIdsForModel((int) $row['id'])) > 0) {
                    return $this->candidateFromRow($row);
                }
            }
            return $this->candidateFromRow($rows[0]);
        }

        $groups = ModelGroups::getModelGroups($this->db);
        $resolved = ModelGroups::resolveRequestedIdForDispatch($modelId, $groups);
        if ($resolved === null || count($resolved['memberDbIds']) === 0) {
            return null;
        }
        $ids = array_values(array_map('intval', $resolved['memberDbIds']));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->prepare(
            "SELECT id, platform, model_id, display_name, supports_vision, supports_tools, intelligence_rank
               FROM models WHERE id IN ($placeholders) AND enabled = 1
              ORDER BY intelligence_rank ASC, id ASC"
        )->all(...$ids);
        foreach ($rows as $row) {
            if (count($this->routableKeyIdsForModel((int) $row['id'])) > 0) {
                return $this->candidateFromRow($row);
            }
        }
        return count($rows) > 0 ? $this->candidateFromRow($rows[0]) : null;
    }

    /** Provider + family diversity, preserving the routing-strategy order. */
    private function diversifyChain(array $ordered): array
    {
        $seenPlatform = [];
        $platformFirst = [];
        $platformRest = [];
        foreach ($ordered as $candidate) {
            if (isset($seenPlatform[$candidate['platform']])) {
                $platformRest[] = $candidate;
            } else {
                $seenPlatform[$candidate['platform']] = true;
                $platformFirst[] = $candidate;
            }
        }

        $seenFamily = [];
        $fresh = [];
        $duplicates = [];
        foreach (array_merge($platformFirst, $platformRest) as $candidate) {
            $family = $this->familyKey($candidate['modelId']);
            if (isset($seenFamily[$family])) {
                $duplicates[] = $candidate;
            } else {
                $seenFamily[$family] = true;
                $fresh[] = $candidate;
            }
        }
        return array_merge($fresh, $duplicates);
    }

    private function familyKey(string $modelId): string
    {
        $lower = strtolower($modelId);
        $slash = strrpos($lower, '/');
        if ($slash !== false) {
            $lower = substr($lower, $slash + 1);
        }
        $colon = strpos($lower, ':');
        if ($colon !== false) {
            $lower = substr($lower, 0, $colon);
        }
        return $lower;
    }

    private function rowFitsRequestSize(array $row, int $estimatedTokens): bool
    {
        $window = $row['context_window'] ?? null;
        if (is_numeric($window) && (int) $window > 0 && $estimatedTokens > (int) $window) {
            return false;
        }
        $tpm = $row['tpm_limit'] ?? null;
        if (is_numeric($tpm) && (int) $tpm > 0 && $estimatedTokens > (int) $tpm) {
            return false;
        }
        return true;
    }

    private function rowHasUsableKey(array $row): bool
    {
        $keys = $this->db->prepare(
            "SELECT id, model_scope_json FROM api_keys
              WHERE platform = ? AND enabled = 1 AND status IN ('healthy','unknown') ORDER BY id ASC"
        )->all((string) ($row['platform'] ?? ''));
        foreach ($keys as $key) {
            $keyId = (int) $key['id'];
            if (!$this->keyServesModel($key['model_scope_json'] ?? null, (string) ($row['model_id'] ?? ''))) {
                continue;
            }
            if ($this->rl->isCooledDown((string) ($row['platform'] ?? ''), (string) ($row['model_id'] ?? ''), $keyId)) {
                continue;
            }
            return true;
        }
        return false;
    }

    /** @return array<int,int> */
    private function routableKeyIdsForModel(int $modelDbId): array
    {
        $model = $this->db->prepare(
            'SELECT platform, model_id FROM models WHERE id = ? AND enabled = 1'
        )->get($modelDbId);
        if ($model === null) {
            return [];
        }
        $keys = $this->db->prepare(
            "SELECT id, model_scope_json FROM api_keys
              WHERE platform = ? AND enabled = 1 AND status IN ('healthy','unknown') ORDER BY id ASC"
        )->all((string) $model['platform']);
        $out = [];
        foreach ($keys as $key) {
            if ($this->keyServesModel($key['model_scope_json'] ?? null, (string) $model['model_id'])) {
                $out[] = (int) $key['id'];
            }
        }
        return $out;
    }

    private function keyServesModel(?string $scopeJson, string $modelId): bool
    {
        if ($scopeJson === null || $scopeJson === '') {
            return true;
        }
        $scope = json_decode($scopeJson, true);
        if (!is_array($scope)) {
            return true;
        }
        $models = $scope['models'] ?? $scope;
        if (!is_array($models)) {
            return true;
        }
        return in_array($modelId, $models, true);
    }

    // ── execution ────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function runSlot(array $candidate, array $messages, array $options, int $estimatedTokens, string $requiredToolName): array
    {
        $outcome = $this->runModelCall(
            function (array $skipKeys) use ($candidate, $estimatedTokens): ?Route {
                return $this->router->routePinnedModel($candidate['modelDbId'], $estimatedTokens, $skipKeys);
            },
            $messages,
            $options,
            $estimatedTokens,
            self::MAX_SLOT_ATTEMPTS,
            fn (): string => $this->router->modelFitsRequestSize($candidate['modelDbId'], $estimatedTokens)
                ? 'rate_limited'
                : 'context_too_large'
        );

        $toolCalls = $outcome['toolCalls'];
        $forbidden = ($options['tool_choice'] ?? null) === 'none' && count($toolCalls) > 0;
        $wrongTool = false;
        if ($requiredToolName !== '') {
            foreach ($toolCalls as $tool) {
                if ((string) ($tool['function']['name'] ?? '') !== $requiredToolName) {
                    $wrongTool = true;
                    break;
                }
            }
        }

        if ($outcome['ok'] && !$wrongTool && !$forbidden) {
            return [
                'modelDbId' => $candidate['modelDbId'],
                'platform' => $candidate['platform'],
                'modelId' => $candidate['modelId'],
                'displayName' => $candidate['displayName'],
                'status' => 'ok',
                'content' => $outcome['text'],
                'toolCalls' => $toolCalls,
                'rawChoice' => $outcome['rawChoice'],
                'usage' => $outcome['usage'],
                'error' => null,
                'failure' => null,
            ];
        }

        $error = $outcome['error'];
        if ($wrongTool) {
            $error = "provider returned a tool call other than required function '{$requiredToolName}'";
        } elseif ($forbidden) {
            $error = 'provider returned a tool call despite tool_choice=none';
        }
        return [
            'modelDbId' => $candidate['modelDbId'],
            'platform' => $candidate['platform'],
            'modelId' => $candidate['modelId'],
            'displayName' => $candidate['displayName'],
            'status' => 'failed',
            'content' => '',
            'toolCalls' => [],
            'rawChoice' => [],
            'usage' => $this->zeroUsage(),
            'error' => $error,
            'failure' => $outcome['ok'] ? 'error' : $outcome['failure'],
        ];
    }

    /** @return array<string,mixed> */
    private function runModelCall(
        callable $getRoute,
        array $messages,
        array $options,
        int $estimatedTokens,
        int $maxAttempts,
        callable $noRouteFailure,
    ): array {
        $skipKeys = [];
        $skipModels = [];
        $lastError = null;
        $failure = null;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $route = $getRoute($skipKeys, $skipModels);
            if ($route === null) {
                break;
            }
            if (isset($skipModels[$route->modelDbId])) {
                break;
            }

            $startedAt = (int) round(microtime(true) * 1000);
            $provider = Registry::providerFor($route->platform, $route->baseUrl);
            if ($provider === null) {
                $skipModels[$route->modelDbId] = true;
                $lastError = "platform '{$route->platform}' has no known base URL";
                $failure = $this->mergeFailure($failure, 'error');
                continue;
            }

            try {
                $result = $provider->chatCompletion($route->apiKey, $messages, $route->modelId, $options);
                $choice = is_array($result['choices'][0] ?? null) ? $result['choices'][0] : [];
                $text = $this->contentToString($choice['message']['content'] ?? '');
                $toolCalls = is_array($choice['message']['tool_calls'] ?? null) ? $choice['message']['tool_calls'] : [];
                if ($text === '' && count($toolCalls) === 0) {
                    $this->logRequest($route, 'error', $startedAt, 'empty completion (fusion)', $estimatedTokens, 0);
                    $this->coolKey($route, self::COOLDOWN_MS, 'heuristic');
                    $lastError = 'empty completion from ' . $route->displayName;
                    $failure = $this->mergeFailure($failure, 'error');
                    continue;
                }

                $usage = is_array($result['usage'] ?? null) ? $result['usage'] : [];
                $this->rl->recordRequest($route->platform, $route->modelId, $route->keyId);
                $this->rl->recordTokens($route->platform, $route->modelId, $route->keyId, (int) ($usage['total_tokens'] ?? 0));
                $this->logRequest(
                    $route,
                    'success',
                    $startedAt,
                    null,
                    (int) ($usage['prompt_tokens'] ?? $estimatedTokens),
                    (int) ($usage['completion_tokens'] ?? 0)
                );
                return [
                    'ok' => true,
                    'route' => $route,
                    'text' => $text,
                    'toolCalls' => $toolCalls,
                    'rawChoice' => $choice,
                    'usage' => $this->normalizeUsage($usage, $estimatedTokens),
                    'error' => null,
                    'failure' => null,
                ];
            } catch (ProviderError $e) {
                $message = $this->sanitize($e->getMessage());
                $this->logRequest($route, 'error', $startedAt, $message, $estimatedTokens, 0);
                $lastError = $message;
                $failure = $this->mergeFailure($failure, $this->classifyFailure($e->status, $message));

                if ($this->isContextTooLarge($e->status, $message)) {
                    $skipModels[$route->modelDbId] = true;
                    continue;
                }
                if ($this->retryable($e->status, $message)) {
                    if ($this->isModelLevelError($e->status, $message)) {
                        $skipModels[$route->modelDbId] = true;
                    }
                    $keyId = RateLimit::keyId($route->platform, $route->modelId, $route->keyId);
                    $skipKeys[$keyId] = true;
                    if ($this->isPaymentError($e->status, $message)) {
                        $this->coolKey($route, self::PAYMENT_COOLDOWN_MS, 'credit');
                    } elseif ($e->status === 401 || $e->status === 403) {
                        $this->markKeyStatus($route->keyId, 'invalid', $message);
                    } else {
                        $this->coolKey($route, self::COOLDOWN_MS, 'heuristic');
                    }
                    continue;
                }
                break;
            } catch (\Throwable $e) {
                $message = $this->sanitize($e->getMessage());
                $this->logRequest($route, 'error', $startedAt, $message, $estimatedTokens, 0);
                $lastError = $message;
                $failure = $this->mergeFailure($failure, $this->classifyFailure(0, $message));
                $skipKeys[RateLimit::keyId($route->platform, $route->modelId, $route->keyId)] = true;
                $this->coolKey($route, self::COOLDOWN_MS, 'heuristic');
                continue;
            }
        }

        if ($failure === null) {
            $failure = (string) $noRouteFailure();
            if ($failure === 'context_too_large' && $lastError === null) {
                $lastError = "request (~{$estimatedTokens} tokens) does not fit this model's context window";
            }
        }
        return [
            'ok' => false,
            'route' => null,
            'text' => '',
            'toolCalls' => [],
            'rawChoice' => [],
            'usage' => $this->zeroUsage(),
            'error' => $lastError ?? 'no available key for model',
            'failure' => $failure,
        ];
    }

    /**
     * Like runModelCall, but STREAMS the judge's answer so the client sees it
     * written live instead of waiting for the whole synthesis. Failover only
     * works before the first byte (`started`): once we've forwarded text to the
     * client we can't cleanly switch models, so a mid-stream error returns the
     * partial answer. Usage is estimated (streaming rarely echoes a usage block).
     *
     * @param callable $getRoute
     * @param callable $noRouteFailure
     * @param array    $cb ['onStart'=>callable|null, 'onDelta'=>callable|null]
     * @return array<string,mixed>
     */
    private function runJudgeStreaming(
        callable $getRoute,
        array $messages,
        array $options,
        int $estimatedTokens,
        int $maxAttempts,
        callable $noRouteFailure,
        array $cb = [],
    ): array {
        $skipKeys = [];
        $skipModels = [];
        $lastError = null;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $route = $getRoute($skipKeys, $skipModels);
            if ($route === null) {
                break;
            }
            // A pinned judge keeps handing back its one model (see runModelCall).
            if (isset($skipModels[$route->modelDbId])) {
                break;
            }

            $startedAt = (int) round(microtime(true) * 1000);
            $provider = Registry::providerFor($route->platform, $route->baseUrl);
            if ($provider === null) {
                $skipModels[$route->modelDbId] = true;
                $lastError = "platform '{$route->platform}' has no known base URL";
                continue;
            }

            try {
                $text = '';
                $started = false;
                foreach ($provider->streamChatCompletion($route->apiKey, $messages, $route->modelId, $options) as $chunk) {
                    $delta = (string) ($chunk['choices'][0]['delta']['content'] ?? '');
                    if ($delta !== '') {
                        if (!$started) {
                            $started = true;
                            if (isset($cb['onStart'])) {
                                ($cb['onStart'])(['platform' => $route->platform, 'model' => $route->modelId]);
                            }
                        }
                        $text .= $delta;
                        if (isset($cb['onDelta'])) {
                            ($cb['onDelta'])($delta);
                        }
                    }
                }

                if ($text === '') {
                    $this->logRequest($route, 'error', $startedAt, 'empty completion (fusion judge)', $estimatedTokens, 0);
                    $this->coolKey($route, self::COOLDOWN_MS, 'heuristic');
                    $lastError = 'empty judge completion from ' . $route->displayName;
                    continue;
                }

                $out = (int) ceil(strlen($text) / 4);
                $usage = ['prompt_tokens' => $estimatedTokens, 'completion_tokens' => $out, 'total_tokens' => $estimatedTokens + $out];
                $this->rl->recordRequest($route->platform, $route->modelId, $route->keyId);
                $this->rl->recordTokens($route->platform, $route->modelId, $route->keyId, $usage['total_tokens']);
                $this->logRequest(
                    $route,
                    'success',
                    $startedAt,
                    null,
                    $estimatedTokens,
                    $out
                );
                return [
                    'ok' => true,
                    'route' => $route,
                    'text' => $text,
                    'usage' => $usage,
                    'error' => null,
                    'failure' => null,
                ];
            } catch (ProviderError $e) {
                $message = $this->sanitize($e->getMessage());
                $this->logRequest($route, 'error', $startedAt, $message, $estimatedTokens, 0);
                $lastError = $message;
                // Already streamed bytes — can't fail over without duplicating output.
                // Keep whatever the client already received.
                if ($started && $text !== '') {
                    $out = (int) ceil(strlen($text) / 4);
                    return [
                        'ok' => true,
                        'route' => $route,
                        'text' => $text,
                        'usage' => ['prompt_tokens' => $estimatedTokens, 'completion_tokens' => $out, 'total_tokens' => $estimatedTokens + $out],
                        'error' => null,
                        'failure' => null,
                    ];
                }
                break;
            } catch (\Throwable $e) {
                $message = $this->sanitize($e->getMessage());
                $this->logRequest($route, 'error', $startedAt, $message, $estimatedTokens, 0);
                $lastError = $message;
                break;
            }
        }

        return [
            'ok' => false,
            'route' => null,
            'text' => '',
            'usage' => $this->zeroUsage(),
            'error' => $lastError ?? 'no available key for judge',
            'failure' => null,
        ];
    }

    private function retryable(int $status, string $message): bool
    {
        if ($status === 0 || in_array($status, [408, 409, 425, 429, 500, 502, 503, 504, 529], true)) {
            return true;
        }
        return $this->isModelLevelError($status, $message);
    }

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
            'not supported for chat', 'use /v1/',
        ] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }
        return false;
    }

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

    private function isContextTooLarge(int $status, string $message): bool
    {
        if ($status === 413) {
            return true;
        }
        if (!in_array($status, [400, 403, 422], true)) {
            return false;
        }
        $haystack = strtolower($message);
        foreach ([
            'context length', 'context_length', 'maximum context', 'max context',
            'too large', 'token limit', 'exceeds the limit', 'string too long',
        ] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }
        return false;
    }

    private function classifyFailure(int $status, string $message): string
    {
        if ($this->isContextTooLarge($status, $message)) {
            return 'context_too_large';
        }
        $haystack = strtolower($message);
        if ($status === 429 || $status === 402
            || str_contains($haystack, 'rate limit')
            || str_contains($haystack, 'too many requests')
            || $this->isPaymentError($status, $message)
        ) {
            return 'rate_limited';
        }
        return 'error';
    }

    private function mergeFailure(?string $current, string $next): string
    {
        return $current === 'context_too_large' ? $current : $next;
    }

    private function coolKey(Route $route, int $durationMs, string $source): void
    {
        $this->rl->setCooldown($route->platform, $route->modelId, $route->keyId, $durationMs, $source);
    }

    private function markKeyStatus(int $keyId, string $status, ?string $error): void
    {
        try {
            $this->db->prepare(
                'UPDATE api_keys SET status = ?, last_checked_at = ?, last_health_error = ? WHERE id = ?'
            )->run($status, gmdate('c'), $error === null ? null : substr($error, 0, 500), $keyId);
        } catch (\Throwable) {
            // Health bookkeeping must never fail a request.
        }
    }

    private function logRequest(Route $route, string $status, int $startedAt, ?string $error, int $inputTokens, int $outputTokens): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO requests (
                    platform, model_id, key_id, status, input_tokens, output_tokens, latency_ms, error,
                    requested_model, served_model, request_type, caller, model_db_id
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->run(
                $route->platform,
                $route->modelId,
                $route->keyId,
                $status,
                $inputTokens,
                $outputTokens,
                max(0, (int) round(microtime(true) * 1000) - $startedAt),
                $error === null ? null : substr($error, 0, 500),
                self::MODEL_ID,
                $route->modelId,
                'fusion',
                'fusion',
                $route->modelDbId
            );
        } catch (\Throwable) {
            // Telemetry must never fail a request.
        }
    }

    private function sanitize(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? $message);
        return strlen($message) > 500 ? substr($message, 0, 497) . '...' : $message;
    }

    // ── synthesis helpers ────────────────────────────────────────────────────

    private function contentToString(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return '';
        }
        $text = '';
        foreach ($content as $part) {
            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            } elseif (is_string($part)) {
                $text .= $part;
            }
        }
        return $text;
    }

    /** @return array<int,array<string,mixed>> */
    private function buildJudgeMessages(array $original, array $answers, bool $stripImages): array
    {
        $lines = [];
        foreach ($answers as $i => $answer) {
            $lines[] = '--- Response ' . ($i + 1) . " ---\n" . $answer['content'];
        }
        $history = $stripImages ? $this->stripImagesFromMessages($original) : $original;
        return array_merge(
            [['role' => 'system', 'content' => self::JUDGE_SYSTEM_PROMPT]],
            $history,
            [[
                'role' => 'user',
                'content' => 'Here are ' . count($answers) . " independent answers to my most recent message:\n\n"
                    . implode("\n\n", $lines) . "\n\n"
                    . 'Take the best parts of these, then rewrite one complete, self-contained answer to my most recent message in your own words. '
                    . 'I will only see your answer — not these — so do not reference them.',
            ]]
        );
    }

    private function stripImagesFromMessages(array $messages): array
    {
        foreach ($messages as &$message) {
            if (!isset($message['content']) || !is_array($message['content'])) {
                continue;
            }
            $parts = [];
            foreach ($message['content'] as $part) {
                if (is_array($part) && self::contentHasImage([$part])) {
                    continue;
                }
                $parts[] = $part;
            }
            $message['content'] = array_values($parts);
        }
        unset($message);
        return $messages;
    }

    private function longestAnswer(array $answers): string
    {
        $best = '';
        foreach ($answers as $answer) {
            if (strlen((string) $answer['content']) > strlen($best)) {
                $best = (string) $answer['content'];
            }
        }
        return $best;
    }

    /** @return array<string,int> */
    private function zeroUsage(): array
    {
        return ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
    }

    /** @return array<string,int> */
    private function normalizeUsage(array $usage, int $estimatedTokens): array
    {
        $prompt = (int) ($usage['prompt_tokens'] ?? $estimatedTokens);
        $completion = (int) ($usage['completion_tokens'] ?? 0);
        return [
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => (int) ($usage['total_tokens'] ?? ($prompt + $completion)),
        ];
    }

    /** @return array<string,int> */
    private function addUsage(array $a, array $b): array
    {
        return [
            'prompt_tokens' => (int) ($a['prompt_tokens'] ?? 0) + (int) ($b['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($a['completion_tokens'] ?? 0) + (int) ($b['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($a['total_tokens'] ?? 0) + (int) ($b['total_tokens'] ?? 0),
        ];
    }

    /** @return array<string,mixed> */
    private function makeResponse(array $choices, array $usage): array
    {
        return [
            'id' => 'fusion-' . (int) round(microtime(true) * 1000) . '-' . bin2hex(random_bytes(3)),
            'object' => 'chat.completion',
            'created' => time(),
            'model' => self::MODEL_ID,
            'choices' => $choices,
            'usage' => $usage,
        ];
    }

    /** @return array<int,array<string,string>> */
    private function panelSummary(array $answers): array
    {
        $out = [];
        foreach ($answers as $answer) {
            if ($answer['status'] !== 'ok') {
                continue;
            }
            $out[] = ['platform' => $answer['platform'], 'model' => $answer['modelId']];
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function panelTrace(array $answers, bool $includeTools): array
    {
        $out = [];
        foreach ($answers as $answer) {
            $row = [
                'model' => $answer['modelId'],
                'platform' => $answer['platform'],
                'status' => $answer['status'],
            ];
            if ($answer['status'] === 'ok') {
                $row['content'] = $answer['content'];
                if ($includeTools) {
                    $row['tool_calls'] = $answer['toolCalls'];
                }
            } else {
                $row['error'] = $answer['error'];
            }
            $out[] = $row;
        }
        return $out;
    }

    private function contextTooLargeError(int $estimatedTokens, string $trail = ''): FusionError
    {
        return new FusionError(
            "fusion: the request (~{$estimatedTokens} tokens) is too large for every panel model's context window or token limit. "
                . 'Retrying will not help: reduce the prompt/history size, or send it to a larger-context model instead of fusion.'
                . $trail,
            413,
            'context_length_exceeded'
        );
    }

    /** @return FusionError */
    private function emptyPanelError(array $answers, int $estimatedTokens): FusionError
    {
        $failures = array_column($answers, 'failure');
        $trail = '';
        if (count($answers) > 0) {
            $parts = [];
            foreach ($answers as $answer) {
                $reason = (string) ($answer['error'] ?? 'failed');
                $parts[] = $answer['modelId'] . ' (' . (strlen($reason) > 200 ? substr($reason, 0, 197) . '...' : $reason) . ')';
            }
            $trail = ' Panel: ' . implode('; ', $parts) . '.';
        }
        if (count($failures) > 0 && count(array_filter($failures, static fn ($f) => $f !== 'context_too_large')) === 0) {
            return $this->contextTooLargeError($estimatedTokens, $trail);
        }
        if (in_array('rate_limited', $failures, true)) {
            return new FusionError(
                'fusion: every panel model failed or was rate-limited. Try again shortly or pick different `fusion.models`.' . $trail,
                429,
                'rate_limit_error'
            );
        }
        return new FusionError(
            'fusion: every panel model failed upstream. Try again or pick different `fusion.models`.' . $trail,
            502,
            'provider_error'
        );
    }
}
