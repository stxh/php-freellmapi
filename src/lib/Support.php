<?php
declare(strict_types=1);

namespace Freellmapi\Lib;

/**
 * Small stateless helpers shared by the route handlers. Each mirrors a function
 * from the TS backend (lib/content.ts, lib/budget.ts, lib/json.ts) so the PHP
 * port reasons about requests the same way.
 */
final class Support
{
    public static function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    public static function nowIso(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    /** Flatten OpenAI message content (string | null | block[]). */
    public static function contentToString(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if ($content === null) {
            return '';
        }
        if (!is_array($content)) {
            return '';
        }
        $out = '';
        foreach ($content as $b) {
            if (is_string($b)) {
                $out .= $b;
                continue;
            }
            if (is_array($b)) {
                $text = $b['text'] ?? null;
                $type = $b['type'] ?? null;
                if (is_string($text) && ($type === 'text' || $type === null)) {
                    $out .= $text;
                }
            }
        }
        return $out;
    }

    public static function contentHasImage(mixed $content): bool
    {
        if (!is_array($content)) {
            return false;
        }
        foreach ($content as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if ($type === 'image_url' || $type === 'image') {
                return true;
            }
        }
        return false;
    }

    public static function messageHasImage(array $messages): bool
    {
        foreach ($messages as $m) {
            if (is_array($m) && self::contentHasImage($m['content'] ?? null)) {
                return true;
            }
        }
        return false;
    }

    public static function flattenMessageContent(array $messages): array
    {
        return array_map(static function ($m) {
            if (is_array($m)) {
                $m['content'] = self::contentToString($m['content'] ?? null);
            }
            return $m;
        }, $messages);
    }

    public static function stripImagesFromMessages(array $messages): array
    {
        return array_map(static function ($m) {
            if (!is_array($m) || !is_array($m['content'] ?? null)) {
                return $m;
            }
            $kept = array_values(array_filter($m['content'], static function ($block) {
                $type = is_array($block) ? ($block['type'] ?? null) : null;
                return $type !== 'image_url' && $type !== 'image';
            }));
            if (count($kept) === count($m['content'])) {
                return $m;
            }
            $m['content'] = count($kept) > 0 ? $kept : '';
            return $m;
        }, $messages);
    }

    public static function estimateInputTokens(array $messages, ?array $tools = null): int
    {
        $sum = 0;
        foreach ($messages as $m) {
            if (!is_array($m)) {
                continue;
            }
            $calls = 0;
            foreach (($m['tool_calls'] ?? []) as $call) {
                if (is_array($call)) {
                    $fn = $call['function'] ?? [];
                    $calls += strlen((string) ($fn['name'] ?? '')) + strlen((string) ($fn['arguments'] ?? ''));
                }
            }
            $sum += (int) ceil((strlen(self::contentToString($m['content'] ?? null)) + $calls) / 4);
        }
        if ($tools !== null && count($tools) > 0) {
            $encoded = json_encode($tools, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $sum += (int) ceil(strlen($encoded === false ? '' : $encoded) / 4);
        }
        return $sum;
    }

    public static function parseBudget(?string $s): int
    {
        if ($s === null || $s === '') {
            return 0;
        }
        $label = strtolower($s);
        $head = trim((string) preg_replace('/\([^)]*\)/', '', $label));
        if (!preg_match('/~?([\d.]+)(?:-([\d.]+))?([mk])(?![a-z])/', $head, $m)) {
            return 0;
        }
        $high = (float) ($m[2] !== '' ? $m[2] : $m[1]);
        $tail = substr($head, (int) (strpos($head, $m[0]) + strlen($m[0])));
        if (preg_match('/^\s*(?:rpd|rpm|rph|rps|req|requests?|calls?|messages?|prompts?|neurons?)\b/', $tail)) {
            return 0;
        }
        $tokens = (int) ($high * ($m[3] === 'm' ? 1_000_000 : 1_000));
        $period = explode(',', explode('·', explode(';', $tail)[0])[0])[0];
        $perDay = (bool) preg_match('/\b(?:per\s*)?days?\b|\bdaily\b|\b24\s*h(?:rs?|ours?)?\b/', $period);
        return $perDay ? $tokens * 30 : $tokens;
    }

    public static function effectiveMonthlyBudget(array $m): int
    {
        $fromLabel = self::parseBudget(isset($m['monthly_token_budget']) ? (string) $m['monthly_token_budget'] : '');
        if ($fromLabel > 0) {
            return $fromLabel;
        }
        $tpd = $m['tpd_limit'] ?? null;
        return ($tpd !== null && (int) $tpd > 0) ? (int) $tpd * 30 : 0;
    }

    /** @return string|null normalised label, '' for blank, null when invalid */
    public static function normalizeBudgetInput(?string $raw): ?string
    {
        $s = trim((string) $raw);
        if ($s === '') {
            return '';
        }
        if (preg_match('/^\d[\d,_ ]*$/', $s)) {
            $n = (float) preg_replace('/[,_ ]/', '', $s);
            if ($n <= 0) {
                return null;
            }
            return $n >= 1_000_000
                ? rtrim(rtrim(number_format($n / 1_000_000, 3, '.', ''), '0'), '.') . 'M'
                : rtrim(rtrim(number_format($n / 1_000, 3, '.', ''), '0'), '.') . 'K';
        }
        return self::parseBudget($s) > 0 ? $s : null;
    }

    /** Coerce response frames to the OpenAI contract (content array → string). */
    public static function normalizeOutboundContent(array $payload): array
    {
        $choices = $payload['choices'] ?? null;
        if (!is_array($choices)) {
            return $payload;
        }
        foreach ($choices as &$choice) {
            if (!is_array($choice)) {
                continue;
            }
            if (isset($choice['delta']) && is_array($choice['delta']) && is_array($choice['delta']['content'] ?? null)) {
                $choice['delta']['content'] = self::contentToString($choice['delta']['content']);
            }
            if (isset($choice['message']) && is_array($choice['message']) && is_array($choice['message']['content'] ?? null)) {
                $choice['message']['content'] = self::contentToString($choice['message']['content']);
            }
        }
        unset($choice);
        return $payload;
    }

    public static function sanitizeResponse(array $payload): array
    {
        if (isset($payload['model']) && !is_string($payload['model'])) {
            $payload['model'] = (string) $payload['model'];
        }
        if (is_array($payload['choices'] ?? null)) {
            foreach ($payload['choices'] as &$choice) {
                if (!is_array($choice)) {
                    continue;
                }
                if (!array_key_exists('finish_reason', $choice)) {
                    $choice['finish_reason'] = null;
                }
                if (isset($choice['message']) && is_array($choice['message']) && array_key_exists('tool_calls', $choice['message']) && $choice['message']['tool_calls'] === null) {
                    unset($choice['message']['tool_calls']);
                }
                if (isset($choice['delta']) && is_array($choice['delta']) && array_key_exists('tool_calls', $choice['delta']) && $choice['delta']['tool_calls'] === null) {
                    unset($choice['delta']['tool_calls']);
                }
            }
            unset($choice);
        }
        return $payload;
    }

    public static function bool(mixed $v, bool $default = false): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return $v !== 0;
        }
        if (is_string($v)) {
            $l = strtolower(trim($v));
            if (in_array($l, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($l, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }
        return $default;
    }

    public static function firstParam(array $query, string $name): ?string
    {
        if (!array_key_exists($name, $query)) {
            return null;
        }
        $v = $query[$name];
        if (is_array($v)) {
            $v = reset($v);
        }
        return $v === null ? null : (string) $v;
    }
}
