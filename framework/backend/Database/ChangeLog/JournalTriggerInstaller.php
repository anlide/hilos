<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\MysqlClientErrorCode;
use Hilos\HilosException;

/** Reconciles service and custom triggers under the caller's schema rollout claim. */
final class JournalTriggerInstaller
{
    private const string CUSTOM_PREPARED_STATEMENT = 'hilos_custom_trigger_preflight';
    private const int SESSION_FOLDS_TABLE_NAMES = 3;

    /**
     * Preflights every source file and live trigger before the first DDL. MariaDB does not
     * roll trigger DDL back; a retry converges after a partial failure without touching matches.
     *
     * @throws DatabaseException When preflight, catalog reading, trigger DDL or final verification fails
     */
    public static function apply(): void
    {
        $originalIndex = Database::getCurrentIndex();
        try {
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            try {
                $session = null;
                [$plan, $customFiles, $migrationIndex] = JournalTriggerGenerator::planWithCustomFiles(
                    static function (int $migrationIndex, array $liveTables) use (&$session): array {
                        $tableNames = array_keys($liveTables);
                        $baseTables = array_combine($tableNames, $tableNames);
                        return CustomTriggerFiles::readForInstallation(
                            $migrationIndex,
                            static function (CustomTriggerFile $file, string $body) use (&$session, &$baseTables): ?string {
                                if ($session === null) {
                                    // The schema has been read. Pin the session before the first body check.
                                    $session = self::customTriggerSession(tryReconnect: true);
                                    if ($session[self::SESSION_FOLDS_TABLE_NAMES]) {
                                        $baseTables = array_change_key_case($baseTables);
                                    }
                                }
                                [, $sqlMode, $clientCharset] = $session;
                                return CustomTriggerBody::installationProblem($body, $sqlMode, $clientCharset)
                                    ?? self::checkCustomCreate($file, $body, $baseTables, $session);
                            },
                        );
                    },
                );
                $files = array_column([
                    ...JournalTriggerFiles::readAll($plan, $migrationIndex),
                    ...$customFiles,
                ], null, 'name');
                $database = ChangeLogDatabase::configuredName();
            } catch (HilosException $e) {
                throw new DatabaseException('Trigger preflight failed: ' . $e->getMessage(), previous: $e);
            }
            $tryReconnect = $session === null;
            $live = self::catalog($tryReconnect);
            self::refuseUnfiledTriggers($files, $live);
            if ($session !== null && $session !== self::customTriggerSession(tryReconnect: false)) {
                throw new DatabaseException('The primary session changed after custom trigger preflight');
            }

            foreach ($files as $name => $file) {
                $row = $live[$name] ?? null;
                try {
                    if ($file->tombstone ? $row === null : ($row !== null && self::matches($file, $row, $database, $session))) {
                        continue;
                    }
                    if (!$file->tombstone && $row !== null) {
                        Database::sql('DROP TRIGGER `' . $name . '`', tryReconnect: $tryReconnect);
                    }
                    Database::sql(
                        $file instanceof JournalTriggerFile ? $file->sql($database) : $file->statement,
                        tryReconnect: $tryReconnect,
                    );
                } catch (DatabaseException $e) {
                    throw new DatabaseException(self::failurePrefix($file) . $e->getMessage(), previous: $e);
                }
            }

            $live = self::catalog($tryReconnect);
            self::refuseUnfiledTriggers($files, $live);
            foreach ($files as $name => $file) {
                $row = $live[$name] ?? null;
                if ($file->tombstone ? $row !== null : ($row === null || !self::matches($file, $row, $database, $session))) {
                    throw new DatabaseException(self::failurePrefix($file) . 'installed state differs from its file');
                }
            }
        } finally {
            Database::useConnection($originalIndex);
        }
    }

    /**
     * @param bool $tryReconnect Whether to reconnect before taking the initial snapshot
     * @return array{int, string, string, bool, string} Session id, SQL mode, client charset, table-name folding and primary schema
     * @throws DatabaseException When the session cannot be read
     */
    private static function customTriggerSession(bool $tryReconnect): array
    {
        $row = Database::sql(
            'SELECT CONNECTION_ID() AS id, @@SESSION.sql_mode AS mode, @@SESSION.character_set_client AS charset,'
            . ' @@GLOBAL.lower_case_table_names AS table_name_case, DATABASE() AS schema_name',
            tryReconnect: $tryReconnect,
        )->row();
        if ($row === null) {
            throw new DatabaseException('The primary session returned no SQL mode');
        }

        return [(int)$row['id'], $row['mode'], $row['charset'], (int)$row['table_name_case'] !== 0, $row['schema_name']];
    }

    /**
     * @param CustomTriggerFile $file Active custom trigger from the file reader
     * @param string $body Verbatim compound body from BEGIN through END;
     * @param array<array-key, string> $baseTables Exact base table names keyed for case-aware ON lookup
     * @param array{int, string, string, bool, string} $session Primary installation session
     * @return ?string File problem or null when the source is ready for installation
     * @throws DatabaseException When the server cannot complete the prepare check
     */
    private static function checkCustomCreate(
        CustomTriggerFile $file,
        string $body,
        array $baseTables,
        array $session,
    ): ?string {
        [, $sqlMode, $clientCharset, $foldTableNames, $primarySchema] = $session;
        $table = (string)$file->table;
        $onTable = $baseTables[$foldTableNames ? strtolower($table) : $table] ?? null;
        if ($onTable === null) {
            return "the ON table {$table} is not a primary-schema base table";
        }
        $problem = self::prepareCustomTrigger($file->statement);
        if ($problem !== null) {
            return $problem;
        }
        $problems = CustomTriggerWrites::problems(
            $body,
            $file->header,
            $onTable,
            (string)$file->timing,
            (string)$file->event,
            $primarySchema,
            $baseTables,
            $foldTableNames,
            $sqlMode,
            $clientCharset,
        );
        return $problems === [] ? null : implode(', ', $problems);
    }

    /**
     * The hex literal gives MariaDB the source bytes without session-dependent string escaping.
     * PREPARE checks one statement in the session's parser. It is released without execution.
     *
     * @param string $statement Original CREATE TRIGGER from the file
     * @return ?string MariaDB's refusal of the statement in its own words with the error code, or null when PREPARE succeeds
     * @throws DatabaseException When the client loses the session during prepare or cannot release the prepared statement
     */
    private static function prepareCustomTrigger(string $statement): ?string
    {
        try {
            Database::sql(
                "PREPARE " . self::CUSTOM_PREPARED_STATEMENT . " FROM X'" . bin2hex($statement) . "'",
                tryReconnect: false,
            );
        } catch (DatabaseException $e) {
            if (!MysqlClientErrorCode::isClientError($e->getMysqlErrorCode())) {
                return 'MariaDB did not accept the statement: ' . $e->getMysqlErrorMessage()
                    . ' (error ' . $e->getMysqlErrorCode() . ')';
            }
            throw new DatabaseException('Custom trigger PREPARE is unavailable on the primary session: ' . $e->getMessage(), previous: $e);
        }
        try {
            Database::sql('DEALLOCATE PREPARE ' . self::CUSTOM_PREPARED_STATEMENT, tryReconnect: false);
        } catch (DatabaseException $e) {
            throw new DatabaseException('Cannot release custom trigger PREPARE on the primary session: ' . $e->getMessage(), previous: $e);
        }

        return null;
    }

    /**
     * @param JournalTriggerFile|CustomTriggerFile $file Active trigger file
     * @param array<string, mixed> $row Raw primary-schema catalog row
     * @param string $database Journal database name
     * @param array{int, string, string, bool, string}|null $session Session used to preflight custom triggers
     * @return bool Whether the live trigger matches the active file
     * @throws DatabaseException When the journal database name is invalid
     */
    private static function matches(JournalTriggerFile|CustomTriggerFile $file, array $row, string $database, ?array $session): bool
    {
        if ($file instanceof JournalTriggerFile) {
            return $file->matches($row, $database);
        }
        if ($session === null) {
            return false;
        }
        [, $sqlMode, $clientCharset, $foldTableNames] = $session;
        if ($foldTableNames && $file->table !== null && strcasecmp($file->table, $row['EVENT_OBJECT_TABLE']) === 0) {
            $row['EVENT_OBJECT_TABLE'] = $file->table;
        }
        return $file->matches($row)
            && $row['CHARACTER_SET_CLIENT'] === $clientCharset
            && array_fill_keys(explode(',', $row['SQL_MODE']), true) == array_fill_keys(explode(',', $sqlMode), true);
    }

    /**
     * @param JournalTriggerFile|CustomTriggerFile $file Trigger file that could not be reconciled
     * @return string Trigger kind and name for an installation error
     */
    private static function failurePrefix(JournalTriggerFile|CustomTriggerFile $file): string
    {
        $kind = $file instanceof JournalTriggerFile ? 'Journal trigger' : 'Custom trigger';
        return "{$kind} {$file->name}: ";
    }

    /**
     * @param bool $tryReconnect Whether the catalog may be read on a replacement session
     * @return array<string, array<string, mixed>> Raw primary-schema trigger rows keyed by name
     * @throws DatabaseException When the primary trigger catalog cannot be read
     */
    private static function catalog(bool $tryReconnect): array
    {
        try {
            Database::sql(
                'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT, SQL_MODE, CHARACTER_SET_CLIENT'
                . ' FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME',
                tryReconnect: $tryReconnect,
            );
            return array_column(Database::rows(), null, 'TRIGGER_NAME');
        } catch (DatabaseException $e) {
            throw new DatabaseException('Journal trigger catalog: ' . $e->getMessage(), previous: $e);
        }
    }

    /**
     * @param array<string, JournalTriggerFile|CustomTriggerFile> $files Validated trigger files keyed by name
     * @param array<string, array<string, mixed>> $live Raw primary-schema catalog
     * @throws DatabaseException When any live trigger has no source file
     */
    private static function refuseUnfiledTriggers(array $files, array $live): void
    {
        $unfiled = array_diff_key($live, $files);
        if ($unfiled !== []) {
            throw new DatabaseException('Triggers without files: ' . implode(', ', array_keys($unfiled)));
        }
    }
}
