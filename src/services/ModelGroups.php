<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Support;

/**
 * Model grouping — the PHP port of services/model-groups.ts. Unification is
 * always on (the TS code hardcodes isUnifyEnabled() === true): one logical model
 * served by several providers becomes one entry on /v1/models and fails over
 * across its members.
 *
 * The grouping key is derived from the curated display_name; operator merges /
 * splits live in the `model_unify_overrides` setting exactly as in the TS code.
 */
final class ModelGroups
{
    public const UNIFY_OVERRIDES_KEY = 'model_unify_overrides';
    public const CONTEXT_WINDOW_SAFETY_FACTOR = 1.15;

    public static function stripProviderSuffix(string $displayName): string
    {
        $s = trim($displayName);
        do {
            $prev = $s;
            $s = trim((string) preg_replace('/\s*\([^()]*\)\s*$/', '', $s));
            $s = trim((string) preg_replace('/\s+free$/i', '', $s));
        } while ($s !== $prev);
        return $s;
    }

    public static function normalizeGroupKey(string $displayName): string
    {
        return trim((string) preg_replace('/[\s\-_]+/', ' ', strtolower(self::stripProviderSuffix($displayName))));
    }

    public static function slugifyGroupLabel(string $label): string
    {
        $slug = strtolower($label);
        $slug = (string) preg_replace('/[^a-z0-9.\s-]/', '', $slug);
        $slug = trim((string) preg_replace('/\s+/', '-', $slug));
        $slug = (string) preg_replace('/-+/', '-', $slug);
        $slug = trim($slug, '-');
        return $slug !== '' ? $slug : 'model';
    }

    public static function advertisedContextWindow(mixed $raw): ?int
    {
        if (!is_numeric($raw) || (int) $raw <= 0) {
            return null;
        }
        return (int) floor(((int) $raw) / self::CONTEXT_WINDOW_SAFETY_FACTOR);
    }

    public static function servableContextWindow(array $windows): ?int
    {
        $known = array_values(array_filter(array_map(static fn ($w) => is_numeric($w) && (int) $w > 0 ? (int) $w : null, $windows), static fn ($w) => $w !== null));
        if (count($known) === 0) {
            return null;
        }
        rsort($known);
        return $known[(int) floor(count($known) / 2)];
    }

    /** @return array{merges:array<int,array{into:string,keys:array<int,string>}>,splits:array<int,array{member:string,groupKey:?string}>} */
    private static function overrides(Db $db): array
    {
        $row = $db->prepare('SELECT value FROM settings WHERE key = ?')->get(self::UNIFY_OVERRIDES_KEY);
        if (!$row || trim((string) $row['value']) === '') {
            return ['merges' => [], 'splits' => []];
        }
        $decoded = json_decode((string) $row['value'], true);
        if (!is_array($decoded)) {
            return ['merges' => [], 'splits' => []];
        }
        return [
            'merges' => is_array($decoded['merges'] ?? null) ? $decoded['merges'] : [],
            'splits' => is_array($decoded['splits'] ?? null) ? $decoded['splits'] : [],
        ];
    }

    /**
     * Group the whole catalog. Member rows carry the columns callers need:
     * model_db_id, platform, model_id, display_name, intelligence_rank,
     * endpoint_scope, context_window, enabled, supports_tools, supports_vision.
     */
    public static function getModelGroups(Db $db): array
    {
        $rows = $db->prepare(
            'SELECT id AS model_db_id, platform, model_id, display_name, intelligence_rank,
                    context_window, enabled, supports_tools, supports_vision, endpoint_scope
               FROM models ORDER BY id ASC'
        )->all();
        return self::groupRows($rows, self::overrides($db));
    }

    /** @param array<int,array<string,mixed>> $rows */
    public static function groupRows(array $rows, array $ov): array
    {
        $map = [];
        foreach ($rows as $row) {
            $memberId = $row['platform'] . ':' . $row['model_id'];
            $qid = ($row['endpoint_scope'] ?? '') !== '' ? $memberId . '#' . $row['endpoint_scope'] : null;

            $token = null;
            $userDefined = false;

            foreach ($ov['splits'] ?? [] as $split) {
                $member = (string) ($split['member'] ?? '');
                if ($member === $memberId || ($qid !== null && $member === $qid)) {
                    $gk = $split['groupKey'] ?? null;
                    $token = $gk ? self::normalizeGroupKey((string) $gk) : '__split__:' . $member;
                    $userDefined = true;
                    break;
                }
            }

            if ($token === null) {
                $base = self::normalizeGroupKey((string) ($row['display_name'] ?? ''));
                foreach ($ov['merges'] ?? [] as $merge) {
                    $into = (string) ($merge['into'] ?? '');
                    if ($into === '') {
                        continue;
                    }
                    foreach (($merge['keys'] ?? []) as $k) {
                        $k = (string) $k;
                        if ($k === $memberId || ($qid !== null && $k === $qid) || self::normalizeGroupKey($k) === $base) {
                            $token = self::normalizeGroupKey($into);
                            $userDefined = true;
                            break 2;
                        }
                    }
                }
                if ($token === null) {
                    $token = $base;
                }
            }

            if (!isset($map[$token])) {
                $map[$token] = [
                    'groupKey' => $token,
                    'canonicalId' => '',
                    'groupLabel' => self::stripProviderSuffix((string) ($row['display_name'] ?? '')),
                    'members' => [],
                    'userDefined' => false,
                ];
            }
            $map[$token]['members'][] = $row;
            $map[$token]['userDefined'] = $map[$token]['userDefined'] || $userDefined;
        }

        // Representative label: best (lowest) intelligence_rank, then shortest
        // stripped name, then model_db_id.
        foreach ($map as &$g) {
            $members = $g['members'];
            usort($members, static function ($a, $b) {
                $ar = $a['intelligence_rank'] ?? PHP_INT_MAX;
                $br = $b['intelligence_rank'] ?? PHP_INT_MAX;
                if ($ar !== $br) {
                    return $ar <=> $br;
                }
                $al = strlen(self::stripProviderSuffix((string) $a['display_name']));
                $bl = strlen(self::stripProviderSuffix((string) $b['display_name']));
                if ($al !== $bl) {
                    return $al <=> $bl;
                }
                return (int) $a['model_db_id'] <=> (int) $b['model_db_id'];
            });
            $g['groupLabel'] = self::stripProviderSuffix((string) $members[0]['display_name']);
        }
        unset($g);

        // Deterministic canonical ids, collisions suffixed -2, -3 …
        $groups = array_values($map);
        usort($groups, static fn ($a, $b) => strcmp($a['groupKey'], $b['groupKey']));
        $used = [];
        foreach ($groups as &$g) {
            $base = self::slugifyGroupLabel($g['groupLabel']);
            $cand = $base;
            $n = 2;
            while (in_array($cand, $used, true)) {
                $cand = $base . '-' . $n++;
            }
            $used[] = $cand;
            $g['canonicalId'] = $cand;
        }
        unset($g);
        return $groups;
    }

    /**
     * Resolve a requested model id to member db ids, tiered literal-before-slug.
     *
     * @return array{memberDbIds:int[],demotedDbIds:array<int,true>}|null
     */
    public static function resolveRequestedIdForDispatch(string $requested, array $groups): ?array
    {
        if ($requested === '') {
            return null;
        }

        // Exactly one row named "platform:model_id".
        $exact = [];
        foreach ($groups as $g) {
            foreach ($g['members'] as $m) {
                if ($m['platform'] . ':' . $m['model_id'] === $requested) {
                    $exact[] = (int) $m['model_db_id'];
                }
            }
        }
        if (count($exact) > 0) {
            return ['memberDbIds' => $exact, 'demotedDbIds' => []];
        }

        $literal = [];
        $slugOnly = [];
        $seen = [];
        $literalSeen = [];
        $slugSeen = [];
        foreach ($groups as $g) {
            $byMember = false;
            foreach ($g['members'] as $m) {
                if ($m['model_id'] === $requested) {
                    $byMember = true;
                    break;
                }
            }
            if (!$byMember && $g['canonicalId'] !== $requested) {
                continue;
            }
            $bucketLiteral = $byMember || $g['userDefined'];
            foreach ($g['members'] as $m) {
                $id = (int) $m['model_db_id'];
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                if ($bucketLiteral) {
                    $literal[] = $id;
                    $literalSeen[$id] = true;
                } else {
                    $slugOnly[] = $id;
                    $slugSeen[$id] = true;
                }
            }
        }
        $all = array_merge($literal, $slugOnly);
        if (count($all) === 0) {
            return null;
        }
        return ['memberDbIds' => $all, 'demotedDbIds' => $slugSeen];
    }

    /**
     * The shared listing behind /v1/models, Anthropic /v1/models, Gemini and
     * Ollama. Available-first, then enabled, smartest, name.
     */
    public static function buildModelListing(Db $db): array
    {
        $rows = $db->prepare(
            'SELECT m.id, m.platform, m.model_id, m.display_name, m.intelligence_rank,
                    m.context_window, m.enabled, m.supports_tools, m.supports_vision,
                    (CASE WHEN m.enabled = 1 AND EXISTS (
                        SELECT 1 FROM api_keys k
                         WHERE k.platform = m.platform AND k.enabled = 1
                           AND (m.key_id IS NULL OR k.id = m.key_id)
                    ) THEN 1 ELSE 0 END) AS available
               FROM models m'
        )->all();
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }

        $groups = self::getModelGroups($db);
        $models = [];
        foreach ($groups as $g) {
            $infos = [];
            foreach ($g['members'] as $m) {
                $info = $byId[(int) $m['model_db_id']] ?? null;
                if ($info !== null) {
                    $infos[] = $info;
                }
            }
            if (count($infos) === 0) {
                continue;
            }
            $available = 0;
            $enabled = 0;
            $intel = PHP_INT_MAX;
            $tools = false;
            $vision = false;
            $platforms = [];
            $windows = [];
            $memberIds = [];
            foreach ($infos as $i) {
                if ((int) $i['available'] === 1) {
                    $available = 1;
                }
                if ((int) $i['enabled'] === 1) {
                    $enabled = 1;
                }
                $intel = min($intel, (int) $i['intelligence_rank']);
                $tools = $tools || ((int) $i['supports_tools'] === 1);
                $vision = $vision || ((int) $i['supports_vision'] === 1);
                $platforms[$i['platform']] = true;
                $windows[] = $i['context_window'];
                $memberIds[] = (int) $i['id'];
            }
            $models[] = [
                'id' => $g['canonicalId'],
                'name' => $g['groupLabel'],
                'ownedBy' => 'freellmapi',
                'available' => $available,
                'enabled' => $enabled,
                'contextWindow' => self::advertisedContextWindow(self::servableContextWindow($windows)),
                'intel' => $intel,
                'platforms' => array_keys($platforms),
                'supportsTools' => $tools,
                'supportsVision' => $vision,
                'memberDbIds' => $memberIds,
            ];
        }

        usort($models, static function ($a, $b) {
            return ($b['available'] - $a['available'])
                ?: ($b['enabled'] - $a['enabled'])
                ?: ($a['intel'] <=> $b['intel'])
                ?: strcmp($a['name'], $b['name']);
        });

        $availableWindows = [];
        foreach ($models as $m) {
            if ($m['available'] === 1) {
                $availableWindows[] = $m['contextWindow'];
            }
        }
        return ['models' => $models, 'autoContextWindow' => self::servableContextWindow($availableWindows)];
    }
}
