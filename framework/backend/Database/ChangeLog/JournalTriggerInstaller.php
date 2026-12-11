<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Closure;
use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\MysqlClientErrorCode;
use Hilos\Database\Schema\PrimaryTableNames;
use Hilos\Hilos;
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
        CustomTriggerWriteColumnSource::invalidate();
        $originalIndex = Database::getCurrentIndex();
        try {
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            [$files, $database, $session, $classifyKeys] = self::preflight(readOnly: false);
            $tryReconnect = $session === null;
            $live = self::checkedCatalog($files, $session);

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
                        $file instanceof JournalTriggerFile ? $file->sql($database) : $file->sql(),
                        tryReconnect: $tryReconnect,
                    );
                } catch (DatabaseException $e) {
                    throw new DatabaseException(self::failurePrefix($file) . $e->getMessage(), previous: $e);
                }
            }

            $live = self::verifyCatalog($files, $database, $session);
        } finally {
            Database::useConnection($originalIndex);
        }
        CustomTriggerWriteColumnSource::publish($files, $classifyKeys($live));
    }

    /**
     * Checks the source files against the installed primary catalog without applying DDL.
     *
     * @internal
     * @param bool $beforeOfflineWrite Allow an uninstalled service set when no custom source or installed custom trigger exists
     * @return array{list<CustomTriggerFile>, array<string, CustomTriggerDeliveryKey|string>} Confirmed active files and their target keys
     * @throws DatabaseException When preflight, catalog reading or verification fails
     */
    public static function verifyWithDeliveryKeys(bool $beforeOfflineWrite = false): array
    {
        $indices = Database::getConfiguredIndices();
        $primaryConfigured = in_array(DatabaseConnectionDefaults::PRIMARY_INDEX, $indices, true);
        $journalConfigured = $primaryConfigured
            && in_array(ChangeLogDatabase::CONNECTION_INDEX, $indices, true)
            && ChangeLogDatabase::isJournalConnection(
                ChangeLogDatabase::CONNECTION_INDEX,
                Database::getConnectionConfig(ChangeLogDatabase::CONNECTION_INDEX)->database,
            );
        if (!$journalConfigured && !Hilos::hasFeature(HilosFeature::CHANGE_LOG)) {
            CustomTriggerFiles::refuseWithoutJournal();
            if ($beforeOfflineWrite && $primaryConfigured && self::hasInstalledCustomTrigger()) {
                throw new DatabaseException('Installed custom triggers need the change log.');
            }
            return [[], []];
        }
        Database::getDatabase(DatabaseNames::CHANGE_LOG);

        $originalIndex = Database::getCurrentIndex();
        try {
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            if ($beforeOfflineWrite && CustomTriggerFiles::sourceEntries() === [] && !self::hasInstalledCustomTrigger()) {
                return [[], []];
            }

            [$files, $database, $session, $classifyKeys] = self::preflight(readOnly: true);
            $live = self::verifyCatalog($files, $database, $session);

            $customFiles = array_values(array_filter(
                $files,
                static fn(JournalTriggerFile|CustomTriggerFile $file): bool => $file instanceof CustomTriggerFile && !$file->tombstone,
            ));
            return [$customFiles, $classifyKeys($live)];
        } finally {
            Database::useConnection($originalIndex);
        }
    }

    /**
     * Verifies the primary trigger catalog against the source files without applying DDL.
     *
     * @internal
     * @return array<string, list<string>> Active verified triggers keyed by primary table name
     * @throws DatabaseException When preflight, catalog reading, verification or connection restoration fails
     */
    public static function verifiedActivePrimaryTriggers(): array
    {
        $originalIndex = Database::getCurrentIndex();
        try {
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            [$files, $database, $session] = self::preflight(readOnly: true);
            $live = self::verifyCatalog($files, $database, $session);

            $triggers = [];
            foreach ($files as $name => $file) {
                if ($file->tombstone) {
                    continue;
                }
                $table = (string)$live[$name]['EVENT_OBJECT_TABLE'];
                $triggers[$table][] = $name;
            }
            ksort($triggers);
            foreach ($triggers as &$names) {
                sort($names);
            }
            unset($names);

            return $triggers;
        } finally {
            Database::useConnection($originalIndex);
        }
    }

    /**
     * @return bool Whether the primary catalog contains a trigger outside the service naming convention
     * @throws DatabaseException When the primary catalog cannot be read
     */
    private static function hasInstalledCustomTrigger(): bool
    {
        foreach (array_keys(self::catalog(tryReconnect: true)) as $name) {
            if (preg_match(JournalTriggerFiles::SERVICE_FILE_PATTERN, $name . '.sql') !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param bool $readOnly Whether verification can use the current applied level and an absent directory
     * @return array{
     *     array<string, JournalTriggerFile|CustomTriggerFile>, string, array{int, string, string, bool, string}|null,
     *     Closure(array<string, array<string, mixed>>): array<string, CustomTriggerDeliveryKey|string>
     * } Expected files by name, journal schema name, pinned custom session and delivery key classifier
     * @throws DatabaseException When schema or file preflight fails
     */
    private static function preflight(bool $readOnly): array
    {
        try {
            $session = null;
            [$plan, $customFiles, $migrationIndex, $classifyKeys] = JournalTriggerGenerator::planWithCustomFiles(
                static function (int $migrationIndex, array $liveTables, array $schemas) use (&$session, $readOnly): array {
                    $baseTables = [];
                    return CustomTriggerFiles::readForInstallation(
                        $migrationIndex,
                        static function (CustomTriggerFile $file, string $body) use (
                            &$session,
                            &$baseTables,
                            $liveTables,
                            $schemas,
                        ): CustomTriggerFile|string {
                            if ($session === null) {
                                // The schema has been read. Pin the session before the first body check.
                                $session = self::customTriggerSession(tryReconnect: true);
                                $baseTables = PrimaryTableNames::index(array_keys($liveTables), $session[self::SESSION_FOLDS_TABLE_NAMES]);
                            }
                            [, $sqlMode, $clientCharset] = $session;
                            return CustomTriggerBody::installationProblem($body, $sqlMode, $clientCharset)
                                ?? self::checkCustomCreate($file, $body, $baseTables, $schemas, $session);
                        },
                        allowAbsent: $readOnly,
                    );
                },
                readOnly: $readOnly,
            );
            $files = array_column([
                ...JournalTriggerFiles::readAll($plan, $migrationIndex, allowAbsent: $readOnly),
                ...$customFiles,
            ], null, 'name');
            return [$files, ChangeLogDatabase::configuredName(), $session, $classifyKeys];
        } catch (HilosException $e) {
            throw new DatabaseException('Trigger preflight failed: ' . $e->getMessage(), previous: $e);
        }
    }

    /**
     * @param array<string, JournalTriggerFile|CustomTriggerFile> $files Expected trigger files keyed by name
     * @param array{int, string, string, bool, string}|null $session Session used to preflight custom triggers
     * @return array<string, array<string, mixed>> Primary catalog on the preflight session when pinned
     * @throws DatabaseException When the catalog cannot be read, contains unfiled triggers or lost its preflight session
     */
    private static function checkedCatalog(array $files, ?array $session): array
    {
        $live = self::catalog(tryReconnect: $session === null);
        self::refuseUnfiledTriggers($files, $live);
        if ($session !== null && $session !== self::customTriggerSession(tryReconnect: false)) {
            throw new DatabaseException('The primary session changed after custom trigger preflight');
        }

        return $live;
    }

    /**
     * @param array<string, JournalTriggerFile|CustomTriggerFile> $files Expected trigger files keyed by name
     * @param string $database Journal database name
     * @param array{int, string, string, bool, string}|null $session Session used to preflight custom triggers
     * @return array<string, array<string, mixed>> Confirmed installed triggers keyed by name
     * @throws DatabaseException When the primary catalog cannot be confirmed against the files
     */
    private static function verifyCatalog(array $files, string $database, ?array $session): array
    {
        $live = self::checkedCatalog($files, $session);
        foreach ($files as $name => $file) {
            $row = $live[$name] ?? null;
            if ($file->tombstone ? $row !== null : ($row === null || !self::matches($file, $row, $database, $session))) {
                throw new DatabaseException(self::failurePrefix($file) . 'installed state differs from its file');
            }
        }

        return $live;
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
            . ' ' . PrimaryTableNames::FOLDING_PROJECTION . ', DATABASE() AS schema_name',
            tryReconnect: $tryReconnect,
        )->row();
        if ($row === null) {
            throw new DatabaseException('The primary session returned no SQL mode');
        }

        return [(int)$row['id'], $row['mode'], $row['charset'], (bool)$row[PrimaryTableNames::FOLDING_FIELD], $row['schema_name']];
    }

    /**
     * @param CustomTriggerFile $file Active custom trigger from the file reader
     * @param string $body Verbatim compound body including its terminator
     * @param array<array-key, string> $baseTables Exact base table names keyed for case-aware ON lookup
     * @param array<string, LiveTableSchema> $schemas Live schemas from the service trigger plan
     * @param array{int, string, string, bool, string} $session Primary installation session
     * @return CustomTriggerFile|string Checked file with effective SQL, or its preflight problem
     * @throws DatabaseException When the server cannot complete the prepare check
     */
    private static function checkCustomCreate(
        CustomTriggerFile $file,
        string $body,
        array $baseTables,
        array $schemas,
        array $session,
    ): CustomTriggerFile|string {
        [, $sqlMode, $clientCharset, $foldTableNames, $primarySchema] = $session;
        $table = (string)$file->table;
        $onTable = PrimaryTableNames::resolve($table, $baseTables, $foldTableNames);
        if ($onTable === null) {
            return "the ON table {$table} is not a primary-schema base table";
        }
        $problems = $file->spellingProblems($baseTables, $foldTableNames);
        if ($problems !== []) {
            return implode(', ', $problems);
        }
        $problem = self::prepareCustomTrigger($file->statement);
        if ($problem !== null) {
            return $problem;
        }
        $checked = CustomTriggerWrites::check(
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
        if (is_array($checked)) {
            return implode(', ', $checked);
        }

        $installedBody = $checked->installedBody($file->name, $schemas[$onTable] ?? null);
        if ($installedBody === $body) {
            return $file;
        }
        $effective = $file->withInstalledBody($body, $installedBody);
        $problem = self::prepareCustomTrigger($effective->sql());
        return $problem === null ? $effective : 'effective CREATE: ' . $problem;
    }

    /**
     * The hex literal gives MariaDB the source bytes without session-dependent string escaping.
     * PREPARE checks one statement in the session's parser. It is released without execution.
     *
     * @param string $statement Source or effective CREATE TRIGGER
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
            return array_column(Database::sql(
                'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT, SQL_MODE,'
                . ' CHARACTER_SET_CLIENT, DATABASE_COLLATION'
                . ' FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()'
                . ' AND BINARY TRIGGER_SCHEMA = BINARY DATABASE() AND BINARY EVENT_OBJECT_SCHEMA = BINARY DATABASE()'
                . ' ORDER BY TRIGGER_NAME',
                tryReconnect: $tryReconnect,
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->rows(), null, 'TRIGGER_NAME');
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
