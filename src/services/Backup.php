<?php
declare(strict_types=1);

namespace Freellmapi\Services;

use Freellmapi\Db\Db;
use Freellmapi\Lib\Crypto;
use Freellmapi\Lib\HttpError;

/**
 * SQL snapshot management — the PHP port of server/src/services/backups.ts.
 *
 * Dumps are plain SQL (CREATE TABLE IF NOT EXISTS + DELETE + INSERT) written
 * beside the database, indexed in the `backups` table. Accounts, sessions and
 * URL tokens are never included: a dump is a file an operator downloads and
 * mails around, so it must not carry dashboard credentials, and restoring one
 * must not log the operator out mid-restore.
 */
final class Backup
{
    public const SCHEDULE_SETTING = 'backup_schedule';
    public const LAST_RUN_SETTING = 'backup_last_run_day';
    public const DUMP_FORMAT = 1;
    public const BACKUP_SOURCES = ['manual', 'scheduled', 'pre-restore', 'pre-update'];
    public const AUTO_DUMP_SOURCES = ['scheduled', 'pre-update'];
    public const DEFAULT_AUTO_DUMP_RETENTION = 10;

    /** Credentials and live login state — never dumped, never restored. */
    private const EXCLUDED_TABLES = ['users', 'sessions', 'url_tokens'];

    private const SELECT_COLUMNS = 'id, filename, filepath, filesize, is_full, source, created_at, tables_json';

    private const DEFAULT_SCHEDULE = [
        'enabled' => false,
        'time' => '03:00',
        'intervalDays' => 1,
        'backupPath' => '',
    ];

    // ── Table selection ───────────────────────────────────────────────────

    private static function isInternalTable(string $name): bool
    {
        return $name === 'migrations' || $name === 'backups' || str_starts_with($name, 'sqlite_');
    }

    public static function isExcludedTable(string $name): bool
    {
        return in_array($name, self::EXCLUDED_TABLES, true);
    }

    private static function isBackupableTable(string $name): bool
    {
        return !self::isInternalTable($name) && !self::isExcludedTable($name);
    }

    /** @return list<string> every table a dump may contain, in a stable order */
    public static function listTables(Db $db): array
    {
        $names = [];
        foreach ($db->prepare("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->all() as $row) {
            $name = (string) $row['name'];
            if (self::isBackupableTable($name)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    // ── Backup directory (confined to the database directory) ─────────────

    public static function dataDir(Db $db): string
    {
        $name = $db->name;
        if ($name !== '' && $name !== ':memory:') {
            $real = realpath($name);
            return dirname($real === false ? $name : $real);
        }
        $path = getenv('FREEAPI_DB_PATH');
        if ($path !== false && trim($path) !== '') {
            return dirname(trim($path));
        }
        return getcwd() ?: '.';
    }

    private static function isInside(string $root, string $target): bool
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $target = str_replace('\\', '/', $target);
        return $target === $root || str_starts_with($target, $root . '/');
    }

    /**
     * Resolve (and create) the directory a dump is written to. `$override` is
     * relative to the database directory and may not escape it — otherwise an
     * operator-supplied path is an arbitrary-write primitive.
     */
    public static function resolveBackupDir(Db $db, ?string $override = null): string
    {
        $root = self::dataDir($db);
        $trimmed = trim((string) $override);
        $dir = $trimmed !== ''
            ? self::joinPath($root, $trimmed)
            : self::joinPath($root, 'backups');

        $dir = self::normalizePath($dir);
        if (!self::isInside(self::normalizePath($root), $dir)) {
            throw new HttpError('backupPath must stay inside the database directory (' . $root . ')', 400);
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new HttpError('Could not create the backup directory', 500);
        }

        // Best-effort symlink hardening: a link planted inside the data
        // directory must not widen the write target.
        $realRoot = realpath($root);
        $realDir = realpath($dir);
        if ($realRoot !== false && $realDir !== false && !self::isInside($realRoot, $realDir)) {
            throw new HttpError('backupPath resolves outside the database directory (' . $realRoot . ')', 400);
        }

        return $dir;
    }

    private static function joinPath(string $root, string $rel): string
    {
        $rel = str_replace('\\', '/', $rel);
        if (preg_match('#^([A-Za-z]:)?/#', $rel) === 1) {
            return $rel;
        }
        return rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $rel;
    }

    /** Collapse `a/./b`, `a/../b` so the containment check sees the real path. */
    public static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = '';
        if (preg_match('#^([A-Za-z]:)?/#', $path, $m) === 1) {
            $prefix = $m[0];
            $path = substr($path, strlen($prefix));
        }
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }
        return $prefix . implode('/', $parts);
    }

    public static function assertBackupPathAllowed(Db $db, string $backupPath): void
    {
        if (trim($backupPath) === '') {
            return;
        }
        self::resolveBackupDir($db, $backupPath);
    }

    // ── Schedule ──────────────────────────────────────────────────────────

    /** @return array{enabled:bool,time:string,intervalDays:int,backupPath:string} */
    public static function readSchedule(Db $db): array
    {
        $row = $db->prepare('SELECT value FROM settings WHERE key = ?')->get(self::SCHEDULE_SETTING);
        if (!$row || trim((string) $row['value']) === '') {
            return self::DEFAULT_SCHEDULE;
        }
        $parsed = json_decode((string) $row['value'], true);
        if (!is_array($parsed)) {
            return self::DEFAULT_SCHEDULE;
        }
        return [
            'enabled' => ($parsed['enabled'] ?? false) === true,
            'time' => (is_string($parsed['time'] ?? null) && preg_match('/^\d{2}:\d{2}$/', $parsed['time']) === 1)
                ? $parsed['time']
                : self::DEFAULT_SCHEDULE['time'],
            'intervalDays' => (is_numeric($parsed['intervalDays'] ?? null) && (int) $parsed['intervalDays'] >= 1)
                ? (int) floor((float) $parsed['intervalDays'])
                : self::DEFAULT_SCHEDULE['intervalDays'],
            'backupPath' => is_string($parsed['backupPath'] ?? null) ? $parsed['backupPath'] : '',
        ];
    }

    /** @param array{enabled:bool,time:string,intervalDays:int,backupPath:string} $schedule */
    public static function writeSchedule(Db $db, array $schedule): array
    {
        self::setSetting($db, self::SCHEDULE_SETTING, json_encode($schedule, JSON_UNESCAPED_SLASHES) ?: '{}');
        return $schedule;
    }

    private static function setSetting(Db $db, string $key, string $value): void
    {
        $db->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        )->run($key, $value);
    }

    // ── Dump rendering ────────────────────────────────────────────────────

    /** Identity of the schema a dump was taken against. */
    public static function schemaVersion(Db $db): string
    {
        $rows = [];
        try {
            foreach ($db->prepare('SELECT filename FROM migrations ORDER BY filename')->all() as $row) {
                $rows[] = (string) $row['filename'];
            }
        } catch (\Throwable) {
            $rows = [];
        }
        $latest = count($rows) > 0 ? $rows[count($rows) - 1] : '(none)';
        return count($rows) . ' migrations, latest ' . $latest;
    }

    private static function currentKeyFingerprint(): string
    {
        return Crypto::keyFingerprint() ?? 'none';
    }

    private static function renderHeader(Db $db, array $tables, string $createdAt): string
    {
        return implode("\n", [
            '-- freellmapi database backup',
            '-- format: ' . self::DUMP_FORMAT,
            '-- created: ' . $createdAt,
            '-- schema: ' . self::schemaVersion($db),
            '-- key-fingerprint: ' . self::currentKeyFingerprint(),
            '-- tables: ' . implode(', ', $tables),
            '-- excluded by policy: ' . implode(', ', self::EXCLUDED_TABLES),
            '',
        ]);
    }

    private static function readHeaderField(string $sql, string $field): ?string
    {
        if (preg_match('/^--\s*' . preg_quote($field, '/') . ':\s*(.*)$/m', $sql, $m) !== 1) {
            return null;
        }
        return trim($m[1]);
    }

    /**
     * @return array{format:int,schema:string,keyFingerprint:string,tables:list<string>}
     */
    private static function parseHeader(string $sql): array
    {
        $format = self::readHeaderField($sql, 'format');
        $schema = self::readHeaderField($sql, 'schema');
        $fingerprint = self::readHeaderField($sql, 'key-fingerprint');
        $tablesLine = self::readHeaderField($sql, 'tables');

        if ($format === null || $schema === null || $fingerprint === null || !ctype_digit($format)) {
            throw new HttpError('This file is not a freellmapi backup (its header is missing or damaged).', 400);
        }

        $tables = [];
        foreach (explode(',', $tablesLine ?? '') as $table) {
            $table = trim($table);
            if ($table !== '') {
                $tables[] = $table;
            }
        }

        return [
            'format' => (int) $format,
            'schema' => $schema,
            'keyFingerprint' => $fingerprint,
            'tables' => $tables,
        ];
    }

    private static function sqliteEscape(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? (string) $value : 'NULL';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        $s = (string) $value;
        // A NUL-byte-free text value round-trips through a quoted literal.
        return "'" . str_replace("'", "''", $s) . "'";
    }

    private static function createTableSql(Db $db, string $table): ?string
    {
        $row = $db->prepare(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?"
        )->get($table);
        $sql = $row['sql'] ?? null;
        if (!is_string($sql) || trim($sql) === '') {
            return null;
        }
        return (string) preg_replace('/^CREATE TABLE/i', 'CREATE TABLE IF NOT EXISTS', $sql) . ';';
    }

    private static function dumpTable(Db $db, string $table): string
    {
        $columns = [];
        foreach ($db->query('PRAGMA table_info("' . str_replace('"', '""', $table) . '")') as $column) {
            $columns[] = (string) $column['name'];
        }
        $quoted = implode(', ', array_map(static fn (string $c): string => '"' . $c . '"', $columns));

        $lines = ['DELETE FROM "' . $table . '";'];
        $rows = $db->prepare('SELECT * FROM "' . str_replace('"', '""', $table) . '"')->all();
        if (count($rows) > 0) {
            $values = [];
            foreach ($rows as $row) {
                $values[] = '(' . implode(', ', array_map(
                    static fn (string $c): string => self::sqliteEscape($row[$c] ?? null),
                    $columns
                )) . ')';
            }
            $lines[] = 'INSERT INTO "' . $table . '" (' . $quoted . ") VALUES\n  " . implode(",\n  ", $values) . ';';
        }
        return implode("\n", $lines);
    }

    private static function sqliteDump(Db $db, array $tables, string $createdAt): string
    {
        $lines = [self::renderHeader($db, $tables, $createdAt)];
        foreach ($tables as $table) {
            $create = self::createTableSql($db, $table);
            if ($create !== null) {
                $lines[] = $create;
            }
            $lines[] = self::dumpTable($db, $table);
        }
        return implode("\n", $lines) . "\n";
    }

    // ── Create ────────────────────────────────────────────────────────────

    /**
     * @param list<string> $tables  empty = the full backupable set
     * @return array<string,mixed> the backup meta
     */
    public static function create(
        Db $db,
        array $tables = [],
        string $source = 'manual',
        ?string $backupPath = null
    ): array {
        $available = self::listTables($db);
        $requested = array_values(array_filter($tables, static fn (string $t): bool => in_array($t, $available, true)));
        $isFull = count($requested) === 0;
        $selected = $isFull ? $available : $requested;

        if (count($selected) === 0) {
            throw new HttpError('No tables to backup', 400);
        }

        $createdAt = gmdate('Y-m-d\TH:i:s\Z');
        $stamp = str_replace(['-', ':'], '', gmdate('Ymd\THis', time()));
        $prefix = $source === 'scheduled' ? 'auto-backup' : ($source === 'manual' ? 'backup' : $source);
        $filename = $prefix . '-' . $stamp . '-' . bin2hex(random_bytes(3)) . '.sql';

        $dir = self::resolveBackupDir($db, $backupPath ?? self::readSchedule($db)['backupPath']);
        $filepath = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $filename;

        $written = @file_put_contents($filepath, self::sqliteDump($db, $selected, $createdAt));
        if ($written === false) {
            throw new HttpError('Could not write the backup file', 500);
        }
        @chmod($filepath, 0600);

        $filesize = (int) (@filesize($filepath) ?: $written);
        $result = $db->prepare(
            'INSERT INTO backups (filename, filepath, filesize, is_full, source, created_at, tables_json)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->run(
            $filename,
            $filepath,
            $filesize,
            $isFull ? 1 : 0,
            $source,
            $createdAt,
            json_encode($selected, JSON_UNESCAPED_SLASHES) ?: '[]'
        );

        try {
            self::pruneAutoDumps($db);
        } catch (\Throwable) {
            // Retention is housekeeping; never fail the dump that succeeded.
        }

        return [
            'id' => (int) ($result['lastInsertRowid'] ?? 0),
            'filename' => $filename,
            'filesize' => $filesize,
            'isFull' => $isFull,
            'source' => $source,
            'createdAt' => $createdAt,
            'tables' => $selected,
        ];
    }

    /** Bound the pile of automatic dumps, never touching manual/pre-restore ones. */
    public static function pruneAutoDumps(Db $db, ?int $keep = null): int
    {
        $env = getenv('AUTO_BACKUP_DUMP_RETENTION');
        $keep = $keep ?? (($env !== false && is_numeric($env)) ? (int) $env : self::DEFAULT_AUTO_DUMP_RETENTION);
        if ($keep <= 0) {
            return 0;
        }

        $sources = self::AUTO_DUMP_SOURCES;
        $placeholders = implode(', ', array_fill(0, count($sources), '?'));
        $params = array_merge($sources, $sources, [$keep]);

        $stale = $db->prepare(
            'SELECT id FROM backups
              WHERE source IN (' . $placeholders . ')
                AND id NOT IN (
                  SELECT id FROM backups
                   WHERE source IN (' . $placeholders . ')
                   ORDER BY created_at DESC, id DESC
                   LIMIT ?
                )
              ORDER BY id ASC'
        )->all(...$params);

        $deleted = 0;
        foreach ($stale as $row) {
            try {
                self::delete($db, (int) $row['id']);
                $deleted++;
            } catch (\Throwable) {
                // Not ours to delete (path outside the data directory).
            }
        }
        return $deleted;
    }

    // ── Read / download / delete / restore ────────────────────────────────

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public static function listBackups(Db $db, int $page = 1, int $pageSize = 20): array
    {
        $page = max(1, $page);
        $pageSize = min(200, max(1, $pageSize));
        $total = (int) ($db->prepare('SELECT COUNT(*) AS n FROM backups')->get()['n'] ?? 0);
        $rows = $db->prepare(
            'SELECT ' . self::SELECT_COLUMNS . ' FROM backups ORDER BY id DESC LIMIT ? OFFSET ?'
        )->all($pageSize, ($page - 1) * $pageSize);

        $items = [];
        foreach ($rows as $row) {
            $tables = json_decode((string) ($row['tables_json'] ?? '[]'), true);
            $items[] = [
                'id' => (int) $row['id'],
                'filename' => (string) $row['filename'],
                'filesize' => (int) $row['filesize'],
                'isFull' => (int) $row['is_full'] === 1,
                'source' => in_array((string) $row['source'], self::BACKUP_SOURCES, true) ? (string) $row['source'] : 'manual',
                'createdAt' => (string) $row['created_at'],
                'tables' => is_array($tables) ? array_map('strval', $tables) : [],
            ];
        }
        return ['items' => $items, 'total' => $total];
    }

    private static function readRow(Db $db, int $id): array
    {
        $row = $db->prepare('SELECT ' . self::SELECT_COLUMNS . ' FROM backups WHERE id = ?')->get($id);
        if (!$row) {
            throw new HttpError('Backup not found', 404);
        }
        return $row;
    }

    /** The recorded path, re-checked against the data directory on every read. */
    private static function filePath(Db $db, array $row): string
    {
        $root = self::normalizePath(self::dataDir($db));
        $candidate = trim((string) ($row['filepath'] ?? '')) !== ''
            ? self::normalizePath((string) $row['filepath'])
            : self::normalizePath(
                self::joinPath(self::resolveBackupDir($db, self::readSchedule($db)['backupPath']), (string) $row['filename'])
            );
        if (!self::isInside($root, $candidate)) {
            throw new HttpError('Backup file lies outside the database directory', 400);
        }
        return $candidate;
    }

    /** @return array{path:string,filename:string} */
    public static function file(Db $db, int $id): array
    {
        $row = self::readRow($db, $id);
        $path = self::filePath($db, $row);
        if (!is_file($path)) {
            throw new HttpError('Backup file is missing', 404);
        }
        return ['path' => $path, 'filename' => (string) $row['filename']];
    }

    public static function delete(Db $db, int $id): void
    {
        $row = self::readRow($db, $id);
        $path = self::filePath($db, $row);
        if (is_file($path)) {
            @unlink($path);
        }
        $db->prepare('DELETE FROM backups WHERE id = ?')->run($id);
    }

    /**
     * Restore a dump: verify header/schema/key, take a pre-restore snapshot,
     * then replay the file inside one transaction with foreign keys off.
     *
     * @return array{backup:array<string,mixed>,snapshot:array<string,mixed>}
     */
    public static function restore(Db $db, int $id): array
    {
        $row = self::readRow($db, $id);
        $path = self::filePath($db, $row);
        if (!is_file($path)) {
            throw new HttpError('Backup file is missing', 404);
        }

        $sql = (string) file_get_contents($path);
        $header = self::parseHeader($sql);

        if ($header['format'] !== self::DUMP_FORMAT) {
            throw new HttpError(
                'This backup uses dump format ' . $header['format'] . '; this server reads format ' . self::DUMP_FORMAT . '.',
                409
            );
        }

        $currentSchema = self::schemaVersion($db);
        if ($header['schema'] !== $currentSchema) {
            throw new HttpError(
                'This backup was taken at a different schema version (backup: ' . $header['schema']
                . '; database: ' . $currentSchema . '). Restore it into a server running the matching version.',
                409
            );
        }

        $fingerprint = self::currentKeyFingerprint();
        if ($header['keyFingerprint'] !== $fingerprint) {
            throw new HttpError(
                'This backup was written under a different ENCRYPTION_KEY (backup: ' . $header['keyFingerprint']
                . '; server: ' . $fingerprint . '). The stored provider keys could not be decrypted. '
                . 'Restore it on the server that holds the original key.',
                409
            );
        }

        $offending = null;
        foreach ($header['tables'] as $table) {
            if (self::isExcludedTable($table)) {
                $offending = $table;
                break;
            }
        }
        if ($offending !== null || preg_match(self::excludedStatementRegex(), self::withoutLiterals($sql)) === 1) {
            throw new HttpError(
                'This backup writes to ' . ($offending ?? 'an account or session table')
                . ', which backups never include. Refusing to restore it.',
                400
            );
        }

        // Written before a single row changes: the wrong file is one restore away
        // from being undone.
        $snapshot = self::create($db, [], 'pre-restore');

        $meta = self::listBackups($db, 1, 1)['items'][0] ?? null;
        $backupMeta = self::metaOf($row);

        $fkBefore = self::foreignKeysEnabled($db);
        try {
            $db->exec('PRAGMA foreign_keys = OFF');
            $db->transaction(function () use ($db, $header, $sql): void {
                // Replaying historical rows is not new activity — drop the
                // triggers on the restored tables so their ledgers do not
                // double-count, then restore the triggers inside the same
                // transaction.
                $triggers = [];
                if (count($header['tables']) > 0) {
                    $placeholders = implode(', ', array_fill(0, count($header['tables']), '?'));
                    foreach ($db->prepare(
                        "SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name IN ($placeholders)"
                    )->all(...$header['tables']) as $trigger) {
                        $triggers[] = $trigger;
                        $db->exec('DROP TRIGGER "' . str_replace('"', '""', (string) $trigger['name']) . '"');
                    }
                }
                $db->exec($sql);
                foreach ($triggers as $trigger) {
                    $triggerSql = (string) ($trigger['sql'] ?? '');
                    if ($triggerSql !== '') {
                        $db->exec($triggerSql);
                    }
                }
            });
        } catch (\Throwable $e) {
            throw new HttpError(
                'Restore failed and was rolled back; the database is unchanged (' . $e->getMessage() . '). '
                . 'A snapshot of the current data was saved as ' . ($snapshot['filename'] ?? 'a new dump') . '.',
                400
            );
        } finally {
            if ($fkBefore) {
                try {
                    $db->exec('PRAGMA foreign_keys = ON');
                } catch (\Throwable) {
                    // Re-applied on the next connection either way.
                }
            }
        }

        return ['backup' => $backupMeta, 'snapshot' => $snapshot];
    }

    /** @return array<string,mixed> */
    private static function metaOf(array $row): array
    {
        $tables = json_decode((string) ($row['tables_json'] ?? '[]'), true);
        return [
            'id' => (int) $row['id'],
            'filename' => (string) $row['filename'],
            'filesize' => (int) $row['filesize'],
            'isFull' => (int) $row['is_full'] === 1,
            'source' => in_array((string) $row['source'], self::BACKUP_SOURCES, true) ? (string) $row['source'] : 'manual',
            'createdAt' => (string) $row['created_at'],
            'tables' => is_array($tables) ? array_map('strval', $tables) : [],
        ];
    }

    private static function foreignKeysEnabled(Db $db): bool
    {
        try {
            return (int) ($db->prepare('PRAGMA foreign_keys')->get()['foreign_keys'] ?? 0) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Statements naming a table the dump policy excludes. */
    private static function excludedStatementRegex(): string
    {
        $names = implode('|', self::EXCLUDED_TABLES);
        return '/\b(?:INSERT(?:\s+OR\s+\w+)?\s+INTO|REPLACE\s+INTO|DELETE\s+FROM|UPDATE(?:\s+OR\s+\w+)?|DROP\s+TABLE)'
            . '\s+(?:"?main"?\s*\.\s*)?"?(?:' . $names . ')"?\b/i';
    }

    /**
     * The dump with every single-quoted SQL literal blanked and every comment
     * removed, so a saved chat that says "update users" is not mistaken for a
     * statement.
     */
    private static function withoutLiterals(string $sql): string
    {
        return (string) preg_replace_callback(
            '/"(?:[^"]|"")*"|\'(?:[^\']|\'\')*\'|--[^\n]*|\/\*[\s\S]*?\*\//',
            static function (array $m): string {
                $token = $m[0];
                if ($token[0] === '"') {
                    return $token;
                }
                return $token[0] === "'" ? "''" : ' ';
            },
            $sql
        );
    }
}
