<?php

declare(strict_types=1);

namespace Hilos\Database;

/**
 * SQL statement fragments used by the MySQL access layer.
 */
final class DatabaseSql
{
    public const string PING = 'SELECT 1';

    public const string UNLOCK_TABLES = 'UNLOCK TABLES';

    public const string LOCK_TABLES_PREFIX = 'LOCK TABLES';

    public const string LOCK_TYPE_READ = 'READ';

    public const string LOCK_TYPE_WRITE = 'WRITE';

    public const string SQL_NULL = 'NULL';

    /** MariaDB applies this row lock timeout for the INSERT alone. */
    public const string INSERT_NOWAIT = 'SET STATEMENT innodb_lock_wait_timeout=0 FOR INSERT INTO ';

    /**
     * The transaction statements never reach mysqli as text — the driver has its own calls for
     * them — so they exist to name the failing operation in an exception. ROLLBACK TO SAVEPOINT
     * is the one that does go as text: mysqli has no call for it, and the name mysqli_rollback()
     * accepts is only a comment on its ROLLBACK, so {@see rollbackToSavepoint()} spells it out.
     */
    public const string START_TRANSACTION = 'START TRANSACTION';

    public const string COMMIT = 'COMMIT';

    public const string ROLLBACK = 'ROLLBACK';

    public const string SAVEPOINT = 'SAVEPOINT';

    public const string RELEASE_SAVEPOINT = 'RELEASE SAVEPOINT';

    public const string ROLLBACK_TO_SAVEPOINT = 'ROLLBACK TO SAVEPOINT';

    public const string NEXT_TRANSACTION_REPEATABLE_READ = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';

    public const string SESSION_MAX_STATEMENT_TIME_GET = 'SELECT @@max_statement_time';

    public const string SESSION_FACTS = 'SELECT CONNECTION_ID() AS connection_id, @@hostname AS member, '
        . '@@SESSION.wsrep_sync_wait AS wsrep_sync_wait, @@SESSION.wsrep_dirty_reads AS wsrep_dirty_reads';

    public const string SESSION_MAX_STATEMENT_TIME_SET = 'SET SESSION max_statement_time = %d';

    /**
     * Session clock for a handle that is not published yet. The offset does not
     * need the server's time-zone tables; a named zone would.
     */
    public const string SESSION_TIME_ZONE_UTC = "SET SESSION time_zone = '+00:00'";

    /**
     * @param string $sql SQL template, before parameter values are inserted
     * @return bool Whether the statement only reads by its first keyword
     */
    public static function onlyReads(string $sql): bool
    {
        return preg_match('/^\s*(SELECT|SHOW)\b/i', $sql) === 1;
    }

    /**
     * @param string $table Table name (unescaped, used for probe only)
     * @return string SQL that succeeds when table exists and fails otherwise
     */
    public static function tableExistsProbe(string $table): string
    {
        return 'SELECT 1 FROM `' . $table . '` LIMIT 1';
    }

    /**
     * @param string $savepoint Savepoint name, one the framework minted itself
     * @return string SQL that rolls the transaction back to that savepoint and keeps the savepoint
     */
    public static function rollbackToSavepoint(string $savepoint): string
    {
        return self::ROLLBACK_TO_SAVEPOINT . ' ' . $savepoint;
    }
}
