<?php
declare(strict_types=1);

namespace Freellmapi\Db;

use SQLite3;
use SQLite3Result;
use SQLite3Stmt;

/**
 * Thin synchronous wrapper over the native SQLite3 extension, mimicking the
 * bun:sqlite contract the TS code relies on:
 *   prepare($sql)->get(...$params)  → ?array
 *   prepare($sql)->all(...$params)  → array[]
 *   prepare($sql)->run(...$params)  → ['changes'=>int,'lastInsertRowid'=>int]
 *   exec($sql) / transaction(callable) / query($sql)
 *
 * The runtime has the `sqlite3` extension but not `pdo_sqlite`, so PDO is not
 * an option here.
 */
final class Statement
{
    public function __construct(private readonly SQLite3 $conn, private readonly SQLite3Stmt $stmt)
    {
    }

    public function get(...$params): ?array
    {
        $result = $this->exec($params);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        return $row === false ? null : $row;
    }

    public function all(...$params): array
    {
        $result = $this->exec($params);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();
        return $rows;
    }

    public function scalar(mixed $default = null, ...$params): mixed
    {
        $result = $this->exec($params);
        $row = $result->fetchArray(SQLITE3_NUM);
        $result->finalize();
        return $row === false ? $default : ($row[0] ?? $default);
    }

    public function run(...$params): array
    {
        $this->bind($params);
        $this->stmt->execute();
        $changes = $this->conn->changes();
        $lastId = $this->conn->lastInsertRowID();
        return ['changes' => $changes, 'lastInsertRowid' => $lastId];
    }

    private function exec(array $params): SQLite3Result
    {
        $this->bind($params);
        $result = $this->stmt->execute();
        if (!$result instanceof SQLite3Result) {
            throw new \RuntimeException('SQLite3 execute() failed: ' . $this->conn->lastErrorMsg());
        }
        return $result;
    }

    private function bind(array $params): void
    {
        foreach (array_values($params) as $i => $value) {
            $type = SQLITE3_TEXT;
            if (is_int($value)) {
                $type = SQLITE3_INTEGER;
            } elseif (is_float($value)) {
                $type = SQLITE3_FLOAT;
            } elseif (is_null($value)) {
                $type = SQLITE3_NULL;
            } elseif (is_bool($value)) {
                $value = $value ? 1 : 0;
                $type = SQLITE3_INTEGER;
            }
            $this->stmt->bindValue($i + 1, $value, $type);
        }
    }
}

final class Db
{
    public readonly string $name;
    public readonly bool $memory;
    private SQLite3 $conn;
    private int $txDepth = 0;
    private int $savepointSeq = 0;

    private function __construct(string $name, bool $memory, SQLite3 $conn)
    {
        $this->name = $name;
        $this->memory = $memory;
        $this->conn = $conn;
    }

    public static function open(\Config $cfg): self
    {
        $dir = dirname($cfg->dbPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $conn = new SQLite3($cfg->dbPath, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $conn->enableExceptions(true);
        $conn->exec('PRAGMA journal_mode = WAL');
        $conn->exec('PRAGMA synchronous = NORMAL');
        $conn->exec('PRAGMA busy_timeout = 5000');
        $conn->exec('PRAGMA foreign_keys = ON');
        $db = new self($cfg->dbPath, false, $conn);
        $db->ensureSchema();
        return $db;
    }

    /** Create the full schema + seed on a fresh database (idempotent). */
    private function ensureSchema(): void
    {
        $hasModels = (int) $this->conn->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='models'"
        );
        if ($hasModels === 0) {
            $schemaFile = __DIR__ . '/schema.sql';
            $seedFile = __DIR__ . '/seed.sql';
            $schema = @file_get_contents($schemaFile);
            if ($schema === false || trim($schema) === '') {
                throw new \RuntimeException("db/schema.sql missing — cannot initialize database");
            }
            $this->conn->exec($schema);
            $seed = @file_get_contents($seedFile);
            if ($seed !== false && trim($seed) !== '') {
                $this->conn->exec($seed);
            }
        }
        $this->ensureUnifiedKey();
        $this->ensureActiveProfile();
        $this->ensureAdmin();
    }

    /**
     * Provision the dashboard account from ADMIN_PASSWORD on a fresh install.
     *
     * Opt-in on purpose: a fresh database must open on the first-run SETUP
     * page, so one ADMIN_PASSWORD in an .env uploaded from another machine no
     * longer creates an account the operator never asked for. Set
     * FREEAPI_PROVISION_ADMIN=1 to restore the old auto-provisioning.
     */
    private function ensureAdmin(): void
    {
        $count = (int) $this->prepare('SELECT COUNT(*) AS cnt FROM users')->get()['cnt'];
        if ($count > 0) {
            return;
        }
        $optIn = getenv('FREEAPI_PROVISION_ADMIN');
        if ($optIn === false || !in_array(strtolower(trim((string) $optIn)), ['1', 'true', 'on', 'yes'], true)) {
            return;
        }
        $password = getenv('ADMIN_PASSWORD');
        if ($password === false || $password === '') {
            return;
        }
        $email = getenv('ADMIN_EMAIL');
        if ($email === false || $email === '') {
            $email = 'admin@example.com';
        }
        $this->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)')
            ->run($email, \Freellmapi\Lib\Password::hash($password));
    }

    private function ensureUnifiedKey(): void
    {
        $row = $this->prepare("SELECT value FROM settings WHERE key = 'unified_api_key'")->get();
        if ($row && (string) $row['value'] !== '') {
            return;
        }
        $key = 'freellmapi-' . bin2hex(random_bytes(24));
        $this->prepare(
            "INSERT INTO settings (key, value) VALUES ('unified_api_key', ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value"
        )->run($key);
    }

    private function ensureActiveProfile(): void
    {
        $row = $this->prepare("SELECT value FROM settings WHERE key = 'active_profile_id'")->get();
        if ($row && (string) $row['value'] !== '') {
            return;
        }
        $profile = $this->prepare(
            "SELECT id FROM profiles ORDER BY (CASE WHEN type = 'default' THEN 0 ELSE 1 END), id ASC LIMIT 1"
        )->get();
        if ($profile) {
            $this->prepare(
                "INSERT INTO settings (key, value) VALUES ('active_profile_id', ?)
                 ON CONFLICT(key) DO UPDATE SET value = excluded.value"
            )->run((string) $profile['id']);
        }
    }

    public function prepare(string $sql): Statement
    {
        $stmt = $this->conn->prepare($sql);
        if ($stmt === false) {
            throw new \RuntimeException('SQLite3 prepare() failed: ' . $this->conn->lastErrorMsg() . ' — ' . $sql);
        }
        return new Statement($this->conn, $stmt);
    }

    public function exec(string $sql): void
    {
        $this->conn->exec($sql);
    }

    public function query(string $sql): array
    {
        $res = $this->conn->query($sql);
        $rows = [];
        if ($res instanceof SQLite3Result) {
            while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    public function queryOne(string $sql): ?array
    {
        $res = $this->conn->query($sql);
        if (!$res instanceof SQLite3Result) {
            return null;
        }
        $row = $res->fetchArray(SQLITE3_ASSOC);
        return $row === false ? null : $row;
    }

    /** Run a callback inside a transaction; nested calls use SAVEPOINTs. */
    public function transaction(callable $fn): mixed
    {
        $outermost = $this->txDepth === 0;
        $savepoint = 'freellmapi_tx_' . (++$this->savepointSeq);
        $this->conn->exec($outermost ? 'BEGIN' : "SAVEPOINT {$savepoint}");
        $this->txDepth++;
        try {
            $result = $fn();
            $this->txDepth--;
            $this->conn->exec($outermost ? 'COMMIT' : "RELEASE SAVEPOINT {$savepoint}");
            return $result;
        } catch (\Throwable $e) {
            $this->txDepth--;
            try {
                if ($outermost) {
                    $this->conn->exec('ROLLBACK');
                } else {
                    $this->conn->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
                    $this->conn->exec("RELEASE SAVEPOINT {$savepoint}");
                }
            } catch (\Throwable) {
                // preserve the original error
            }
            throw $e;
        }
    }

    public function lastInsertRowid(): int
    {
        return (int) $this->conn->lastInsertRowID();
    }

    public function close(): void
    {
        $this->conn->close();
    }
}
