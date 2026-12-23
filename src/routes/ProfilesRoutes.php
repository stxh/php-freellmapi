<?php
declare(strict_types=1);

namespace Freellmapi\Routes;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Auth;
use Freellmapi\Lib\Request;
use Freellmapi\Lib\Response;
use Freellmapi\Lib\Support;

/**
 * Named fallback chains — the PHP port of server/src/routes/bun/profiles.ts.
 *
 *   GET    /api/profiles                       every chain
 *   POST   /api/profiles                       create (copy the catalog, or empty)
 *   PUT    /api/profiles/:id                   rename / favourite / layout / preset
 *   DELETE /api/profiles/:id                   delete (not the last, not a built-in)
 *   GET    /api/profiles/:id/models            the chain's rows in priority order
 *   PUT    /api/profiles/:id/reorder           replace the chain
 *   POST   /api/profiles/:id/reset             baseline layout + copy of the global chain
 *   POST   /api/profiles/:id/sort/:preset      sort the chain's own rows
 *   GET    /api/profiles/active                the active chain id
 *   POST   /api/profiles/active                switch the active chain
 */
final class ProfilesRoutes
{
    private const RESERVED_NAMES = ['auto', 'smart', 'fast', 'cheap', 'budget', 'intelligence', 'speed', 'active', 'default'];
    private const SORT_PRESETS = ['intelligence', 'speed', 'budget'];
    private const ROUTING_PRESETS = ['priority', 'balanced', 'smartest', 'fastest', 'reliable'];
    private const AUTO_SORTS = ['intelligence', 'speed', 'budget'];
    private const PROFILE_COLUMNS =
        'id, name, emoji, color, type, is_favorite, sort_order, auto_sort, routing_strategy, layout_config, auto_include_new_models, created_at';

    private const BASELINE_LAYOUT = '{"viewMode":"list","compactMode":false,"limitsMode":false,"limitsVariant":"circle",'
        . '"sortDisabledToBottom":false,'
        . '"kanbanLayout":[{"id":"board-default","type":"board","title":"Default","emoji":"📋","color":"rgb(99, 102, 241)","collapsed":false,"items":[]}],'
        . '"tierLayout":[{"id":"tier-default","type":"tier","title":"Default","emoji":"📋","color":"rgb(99, 102, 241)","collapsed":false,"items":[]}]}';

    private ?bool $hasRetirementColumn = null;

    public function __construct(private readonly Db $db)
    {
    }

    public function handle(Request $req): Response
    {
        Auth::requireSession($this->db, $req);
        $path = $req->path;
        $method = $req->method;

        if ($path === '/api/profiles' && $method === 'GET') {
            return Response::json($this->db->prepare(
                'SELECT ' . self::PROFILE_COLUMNS . ' FROM profiles
                 ORDER BY (CASE WHEN type = \'default\' THEN 1 ELSE 0 END) DESC,
                          is_favorite DESC, sort_order ASC, id ASC'
            )->all());
        }

        if ($path === '/api/profiles/active') {
            if ($method === 'GET') {
                return Response::json(['activeProfileId' => $this->storedActiveId()]);
            }
            if ($method === 'POST') {
                return $this->setActive($req);
            }
        }

        if ($path === '/api/profiles' && $method === 'POST') {
            return $this->create($req);
        }

        if (preg_match('#^/api/profiles/(\d+)/models$#', $path, $m) === 1 && $method === 'GET') {
            return $this->listModels((int) $m[1]);
        }

        if (preg_match('#^/api/profiles/(\d+)/reorder$#', $path, $m) === 1 && $method === 'PUT') {
            return $this->reorder($req, (int) $m[1]);
        }

        if (preg_match('#^/api/profiles/(\d+)/reset$#', $path, $m) === 1 && $method === 'POST') {
            return $this->reset((int) $m[1]);
        }

        if (preg_match('#^/api/profiles/(\d+)/sort/([^/]+)$#', $path, $m) === 1 && $method === 'POST') {
            return $this->sort((int) $m[1], rawurldecode($m[2]));
        }

        if (preg_match('#^/api/profiles/(\d+)$#', $path, $m) === 1) {
            $id = (int) $m[1];
            if ($method === 'PUT') {
                return $this->update($req, $id);
            }
            if ($method === 'DELETE') {
                return $this->delete($id);
            }
        }

        return Response::error('Not Found', 404, 'not_found');
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function profileRow(int $id): ?array
    {
        return $this->db->prepare('SELECT ' . self::PROFILE_COLUMNS . ' FROM profiles WHERE id = ?')->get($id);
    }

    private function notFound(): Response
    {
        return Response::error('Profile not found', 404);
    }

    private function storedActiveId(): ?int
    {
        $row = $this->db->prepare("SELECT value FROM settings WHERE key = 'active_profile_id'")->get();
        if (!$row || !preg_match('/^\d+$/', (string) $row['value'])) {
            return null;
        }
        return (int) $row['value'];
    }

    private function setActiveSetting(?int $id): void
    {
        if ($id === null) {
            $this->db->prepare("DELETE FROM settings WHERE key = 'active_profile_id'")->run();
            return;
        }
        $this->db->prepare(
            "INSERT INTO settings (key, value) VALUES ('active_profile_id', ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value"
        )->run((string) $id);
    }

    /** `disabled_by_retirement` arrived in a later schema; detect it once. */
    private function retirementColumn(): bool
    {
        if ($this->hasRetirementColumn !== null) {
            return $this->hasRetirementColumn;
        }
        $this->hasRetirementColumn = false;
        try {
            foreach ($this->db->query('PRAGMA table_info(profile_models)') as $column) {
                if (($column['name'] ?? '') === 'disabled_by_retirement') {
                    $this->hasRetirementColumn = true;
                    break;
                }
            }
        } catch (\Throwable) {
            $this->hasRetirementColumn = false;
        }
        return $this->hasRetirementColumn;
    }

    /** @return list<string> */
    private function validateName(mixed $value): array
    {
        if (!is_string($value)) {
            return ['Profile name is required'];
        }
        $name = trim($value);
        if ($name === '') {
            return ['Profile name cannot be empty'];
        }
        if (strlen($name) > 20) {
            return ['Profile name must not exceed 20 characters'];
        }
        if (preg_match('/^[a-zA-Z0-9\-_]+$/', $name) !== 1) {
            return ['Only Latin letters, digits, hyphens (-) and underscores (_) are allowed'];
        }
        if (in_array(strtolower($name), self::RESERVED_NAMES, true)) {
            return ['This name is reserved by the system'];
        }
        return [];
    }

    // ── Active chain ──────────────────────────────────────────────────────

    private function setActive(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        $profileId = $body['profileId'] ?? null;

        if ($profileId === null) {
            $this->setActiveSetting(null);
            return Response::json(['activeProfileId' => null]);
        }
        if (!is_numeric($profileId) || !$this->profileRow((int) $profileId)) {
            return $this->notFound();
        }
        $this->setActiveSetting((int) $profileId);
        return Response::json(['activeProfileId' => (int) $profileId]);
    }

    // ── Create ────────────────────────────────────────────────────────────

    private function create(Request $req): Response
    {
        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        $errors = $this->validateName($body['name'] ?? null);
        if (count($errors) > 0) {
            return Response::error(implode(', ', $errors), 400);
        }
        $name = trim((string) $body['name']);
        $emoji = is_string($body['emoji'] ?? null) ? $body['emoji'] : '';
        if (strlen($emoji) > 4) {
            $emoji = substr($emoji, 0, 4);
        }
        $color = is_string($body['color'] ?? null) && trim((string) $body['color']) !== ''
            ? trim((string) $body['color'])
            : '#6366f1';
        $sourceProfileId = is_numeric($body['sourceProfileId'] ?? null) ? (int) $body['sourceProfileId'] : null;
        $empty = Support::bool($body['empty'] ?? false);

        $duplicate = $this->db->prepare('SELECT id FROM profiles WHERE LOWER(name) = LOWER(?)')->get($name);
        if ($duplicate) {
            return Response::error("Profile with name '" . $name . "' already exists", 409);
        }

        $maxOrder = (int) ($this->db->prepare('SELECT COALESCE(MAX(sort_order), 0) AS mx FROM profiles')->get()['mx'] ?? 0);

        $layoutConfig = null;
        $autoSort = null;
        if ($sourceProfileId !== null) {
            $source = $this->db->prepare('SELECT layout_config, auto_sort FROM profiles WHERE id = ?')->get($sourceProfileId);
            if ($source) {
                $layoutConfig = $source['layout_config'];
                $autoSort = $source['auto_sort'];
            }
        }

        $profileId = 0;
        $this->db->transaction(function () use ($name, $emoji, $color, $maxOrder, $layoutConfig, $autoSort, $empty, $sourceProfileId, &$profileId): void {
            $result = $this->db->prepare(
                'INSERT INTO profiles (name, emoji, color, type, sort_order, layout_config, auto_sort, auto_include_new_models)
                 VALUES (?, ?, ?, \'custom\', ?, ?, ?, ?)'
            )->run($name, $emoji, $color, $maxOrder + 1, $layoutConfig, $autoSort, $empty ? 0 : 1);
            $profileId = (int) ($result['lastInsertRowid'] ?? 0);

            // `empty` wins over `sourceProfileId`: it is the more specific ask.
            if ($empty) {
                return;
            }
            if ($sourceProfileId !== null && $this->profileRow($sourceProfileId) !== null) {
                $this->copyModels($profileId, 'SELECT model_db_id, priority, enabled FROM profile_models WHERE profile_id = ? ORDER BY priority ASC', [$sourceProfileId], false);
                return;
            }
            $this->copyModels($profileId, 'SELECT model_db_id, priority, enabled FROM fallback_config ORDER BY priority ASC', [], false);
        });

        $row = $this->profileRow($profileId);
        return Response::json($row, 201);
    }

    /**
     * Copy chain rows into a profile.
     *
     * @param list<mixed> $params
     */
    private function copyModels(int $profileId, string $selectSql, array $params, bool $keepRetirement): void
    {
        $rows = $this->db->prepare($selectSql)->all(...$params);
        if ($this->retirementColumn()) {
            $insert = $this->db->prepare(
                'INSERT INTO profile_models (profile_id, model_db_id, priority, enabled, disabled_by_retirement)
                 VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($rows as $row) {
                $insert->run(
                    $profileId,
                    (int) $row['model_db_id'],
                    (int) $row['priority'],
                    (int) $row['enabled'],
                    $keepRetirement ? (int) ($row['disabled_by_retirement'] ?? 0) : 0
                );
            }
            return;
        }
        $insert = $this->db->prepare(
            'INSERT INTO profile_models (profile_id, model_db_id, priority, enabled) VALUES (?, ?, ?, ?)'
        );
        foreach ($rows as $row) {
            $insert->run($profileId, (int) $row['model_db_id'], (int) $row['priority'], (int) $row['enabled']);
        }
    }

    // ── Read / update / delete ────────────────────────────────────────────

    private function listModels(int $profileId): Response
    {
        if ($this->profileRow($profileId) === null) {
            return $this->notFound();
        }
        $rows = $this->db->prepare(
            'SELECT pm.model_db_id, pm.priority, pm.enabled,
                    m.platform, m.model_id, m.display_name, m.intelligence_rank,
                    m.speed_rank, m.size_label, m.rpm_limit, m.rpd_limit,
                    m.tpm_limit, m.tpd_limit, m.monthly_token_budget
               FROM profile_models pm
               JOIN models m ON m.id = pm.model_db_id
              WHERE pm.profile_id = ? AND m.enabled = 1
              ORDER BY pm.priority ASC'
        )->all($profileId);
        foreach ($rows as &$row) {
            $row['enabled'] = (int) $row['enabled'] === 1;
        }
        unset($row);
        return Response::json($rows);
    }

    private function update(Request $req, int $profileId): Response
    {
        $profile = $this->profileRow($profileId);
        if ($profile === null) {
            return $this->notFound();
        }

        $body = [];
        try {
            $body = $req->json();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }

        $isProtected = in_array((string) $profile['type'], ['default', 'builtin'], true);

        if (array_key_exists('name', $body)) {
            $errors = $this->validateName($body['name']);
            if (count($errors) > 0) {
                return Response::error(implode(', ', $errors), 400);
            }
            if ($isProtected && trim((string) $body['name']) !== (string) $profile['name']) {
                return Response::error('Built-in chains cannot be renamed', 403);
            }
            $duplicate = $this->db->prepare(
                'SELECT id FROM profiles WHERE LOWER(name) = LOWER(?) AND id != ?'
            )->get(trim((string) $body['name']), $profileId);
            if ($duplicate) {
                return Response::error("Profile with name '" . trim((string) $body['name']) . "' already exists", 409);
            }
        }

        $sets = [];
        $values = [];
        foreach ($body as $key => $value) {
            if ($value === null && !in_array($key, ['auto_sort', 'layout_config', 'routing_strategy'], true)) {
                continue;
            }
            if ($isProtected && in_array($key, ['name', 'emoji', 'color'], true)) {
                continue;
            }
            switch ($key) {
                case 'name':
                    $columns = 'name = ?';
                    $value = trim((string) $value);
                    break;
                case 'emoji':
                    $columns = 'emoji = ?';
                    $value = is_string($value) ? substr($value, 0, 4) : '';
                    break;
                case 'color':
                    $columns = 'color = ?';
                    $value = (string) $value;
                    break;
                case 'is_favorite':
                    $columns = 'is_favorite = ?';
                    $value = Support::bool($value) ? 1 : 0;
                    break;
                case 'sort_order':
                    $columns = 'sort_order = ?';
                    $value = (int) $value;
                    break;
                case 'auto_sort':
                    if ($value !== null && !in_array($value, self::AUTO_SORTS, true)) {
                        return Response::error('auto_sort must be intelligence, speed, budget or null', 400);
                    }
                    $columns = 'auto_sort = ?';
                    break;
                case 'layout_config':
                    $columns = 'layout_config = ?';
                    break;
                case 'auto_include_new_models':
                    $columns = 'auto_include_new_models = ?';
                    $value = Support::bool($value) ? 1 : 0;
                    break;
                case 'routing_strategy':
                    if ($value !== null && !in_array($value, self::ROUTING_PRESETS, true)) {
                        return Response::error('routing_strategy must be one of ' . implode(', ', self::ROUTING_PRESETS), 400);
                    }
                    $columns = 'routing_strategy = ?';
                    break;
                default:
                    continue 2;
            }
            $sets[] = $columns;
            $values[] = $value;
        }

        if (count($sets) > 0) {
            $values[] = $profileId;
            $this->db->prepare('UPDATE profiles SET ' . implode(', ', $sets) . ' WHERE id = ?')->run(...$values);
        }

        if (!empty($body['auto_sort']) && is_string($body['auto_sort'])) {
            try {
                $this->sortProfileModels($profileId, $body['auto_sort']);
            } catch (\Throwable) {
                // A bad preset was already rejected above; keep the update.
            }
        }

        return Response::json($this->profileRow($profileId));
    }

    private function delete(int $profileId): Response
    {
        $profile = $this->db->prepare('SELECT id, type FROM profiles WHERE id = ?')->get($profileId);
        if (!$profile) {
            return $this->notFound();
        }
        if (in_array((string) $profile['type'], ['default', 'builtin'], true)) {
            return Response::error('Cannot delete the default profile', 400);
        }
        $count = (int) ($this->db->prepare('SELECT COUNT(*) AS cnt FROM profiles')->get()['cnt'] ?? 0);
        if ($count <= 1) {
            return Response::error('Cannot delete the last profile', 400);
        }

        $activeId = $this->storedActiveId();
        $this->db->prepare('DELETE FROM profiles WHERE id = ?')->run($profileId);

        if ($activeId === $profileId) {
            $fallback = $this->db->prepare(
                "SELECT id FROM profiles WHERE type IN ('default', 'builtin') ORDER BY id ASC LIMIT 1"
            )->get();
            if (!$fallback) {
                $fallback = $this->db->prepare('SELECT id FROM profiles ORDER BY sort_order ASC LIMIT 1')->get();
            }
            $this->setActiveSetting($fallback ? (int) $fallback['id'] : null);
        }

        return Response::json(['success' => true]);
    }

    // ── Chain body writes ─────────────────────────────────────────────────

    private function reorder(Request $req, int $profileId): Response
    {
        if ($this->profileRow($profileId) === null) {
            return $this->notFound();
        }
        $body = [];
        try {
            $body = $req->jsonList();
        } catch (\Throwable) {
            return Response::error('Invalid JSON', 400);
        }
        if (!array_is_list($body)) {
            return Response::error('Expected a JSON array of {modelDbId, priority, enabled}', 400);
        }

        $hasRetirement = $this->retirementColumn();
        $marked = [];
        if ($hasRetirement) {
            foreach ($this->db->prepare(
                'SELECT model_db_id FROM profile_models WHERE profile_id = ? AND disabled_by_retirement = 1'
            )->all($profileId) as $row) {
                $marked[(int) $row['model_db_id']] = true;
            }
        }

        $this->db->transaction(function () use ($body, $profileId, $hasRetirement, $marked): void {
            $this->db->prepare('DELETE FROM profile_models WHERE profile_id = ?')->run($profileId);
            if ($hasRetirement) {
                $insert = $this->db->prepare(
                    'INSERT INTO profile_models (profile_id, model_db_id, priority, enabled, disabled_by_retirement)
                     VALUES (?, ?, ?, ?, ?)'
                );
                foreach ($body as $entry) {
                    $modelId = (int) ($entry['modelDbId'] ?? 0);
                    $enabled = Support::bool($entry['enabled'] ?? false);
                    $insert->run(
                        $profileId,
                        $modelId,
                        (int) ($entry['priority'] ?? 0),
                        $enabled ? 1 : 0,
                        (!$enabled && isset($marked[$modelId])) ? 1 : 0
                    );
                }
                return;
            }
            $insert = $this->db->prepare(
                'INSERT INTO profile_models (profile_id, model_db_id, priority, enabled) VALUES (?, ?, ?, ?)'
            );
            foreach ($body as $entry) {
                $insert->run(
                    $profileId,
                    (int) ($entry['modelDbId'] ?? 0),
                    (int) ($entry['priority'] ?? 0),
                    Support::bool($entry['enabled'] ?? false) ? 1 : 0
                );
            }
        });

        return Response::json(['success' => true]);
    }

    private function reset(int $profileId): Response
    {
        if ($this->profileRow($profileId) === null) {
            return $this->notFound();
        }
        $this->db->transaction(function () use ($profileId): void {
            $this->db->prepare('UPDATE profiles SET layout_config = ?, auto_sort = NULL WHERE id = ?')
                ->run(self::BASELINE_LAYOUT, $profileId);
            $this->db->prepare('DELETE FROM profile_models WHERE profile_id = ?')->run($profileId);
            $this->copyModels($profileId, 'SELECT model_db_id, priority, enabled FROM fallback_config ORDER BY priority ASC', [], false);
        });
        return Response::json($this->profileRow($profileId));
    }

    private function sort(int $profileId, string $preset): Response
    {
        if ($this->profileRow($profileId) === null) {
            return $this->notFound();
        }
        try {
            $this->sortProfileModels($profileId, $preset);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        return Response::json(['success' => true, 'preset' => $preset]);
    }

    /**
     * Reorder the rows the chain already holds — never the catalog. Rows are
     * updated in place so each keeps its enabled flag (and retirement mark).
     */
    private function sortProfileModels(int $profileId, string $preset): void
    {
        if (!in_array($preset, self::SORT_PRESETS, true)) {
            throw new \RuntimeException('Unknown preset: ' . $preset . '. Use: intelligence, speed, budget');
        }

        if ($preset === 'budget') {
            $rows = $this->db->prepare(
                'SELECT m.id, m.monthly_token_budget, m.tpd_limit
                   FROM profile_models pm
                   JOIN models m ON m.id = pm.model_db_id
                  WHERE pm.profile_id = ?
                  ORDER BY pm.priority ASC'
            )->all($profileId);
            $scores = [];
            foreach ($rows as $row) {
                $scores[] = [$row, Support::effectiveMonthlyBudget($row)];
            }
            usort($scores, static fn (array $a, array $b): int => $b[1] <=> $a[1]);
            $order = array_map(static fn (array $pair): int => (int) $pair[0]['id'], $scores);
        } else {
            $column = $preset === 'speed' ? 'm.speed_rank' : 'm.intelligence_rank';
            $rows = $this->db->prepare(
                'SELECT m.id
                   FROM profile_models pm
                   JOIN models m ON m.id = pm.model_db_id
                  WHERE pm.profile_id = ?
                  ORDER BY ' . $column . ' ASC, pm.priority ASC'
            )->all($profileId);
            $order = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        }

        $update = $this->db->prepare(
            'UPDATE profile_models SET priority = ? WHERE profile_id = ? AND model_db_id = ?'
        );
        $this->db->transaction(function () use ($order, $update, $profileId): void {
            foreach ($order as $i => $modelId) {
                $update->run($i + 1, $profileId, $modelId);
            }
        });
    }
}
