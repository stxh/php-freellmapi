<?php
declare(strict_types=1);

namespace Freellmapi\Db;

/**
 * Backwards-compat shim. The real SQLite3 wrapper lives in Db.php
 * (Freellmapi\Db\Db / Freellmapi\Db\Statement). The old PDO-based body here
 * never worked against the `sqlite3`-only runtime; this file now just
 * re-exports the working class so any legacy reference still resolves.
 */

require_once __DIR__ . '/Db.php';

if (!class_exists(Database::class, false)) {
    /** @deprecated use Freellmapi\Db\Db */
    class_alias(Db::class, __NAMESPACE__ . '\\Database');
}
