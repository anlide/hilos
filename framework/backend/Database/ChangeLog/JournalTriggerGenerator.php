<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Closure;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Migration;
use Hilos\Database\Schema\EntityDatabaseStartupGuard;
use Hilos\Database\Schema\EntitySchemaAudit;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Database\Schema\JournaledTables;
use Hilos\HilosException;

/** Validates the applied schema and prepares all project service trigger files. */
final class JournalTriggerGenerator
{
    private const array JOURNAL_TABLES = [
        'hilos_change_log_table', 'hilos_change_log_field', 'hilos_change_log_receipt',
        'hilos_change_log', 'hilos_change_log_change', 'hilos_change_log_value',
    ];

    /**
     * The caller can inspect this complete plan without writing files or applying SQL.
     *
     * @return list<JournalTriggerFile> Canonical files and tombstones in table-name order
     * @throws HilosException When migrations, schema, file preflight, or journal placement refuses the plan
     */
    public static function plan(): array
    {
        [$plan] = self::planWithCustomFiles(
            static fn(int $migrationIndex): array => CustomTriggerFiles::readAll($migrationIndex, forGeneration: true),
        );
        return $plan;
    }

    /**
     * Calculates placements and reads the custom files before rendering the service plan.
     *
     * @internal
     * @param Closure(int, array<string, true>, array<string, LiveTableSchema>): list<CustomTriggerFile> $readCustomFiles
     *     Reader given the applied level, exact primary base-table names and live schemas
     * @param bool $readOnly Whether to plan against successful migration history without the rollout check
     * @return array{list<JournalTriggerFile>, list<CustomTriggerFile>, int,
     *     Closure(array<string, array<string, mixed>>): array<string, CustomTriggerDeliveryKey|string>}
     *     Service plan, checked custom files, applied level and key classification from the verified installed catalog
     * @throws HilosException When migration, schema, placement, or file preflight fails
     */
    public static function planWithCustomFiles(Closure $readCustomFiles, bool $readOnly = false): array
    {
        EntityDatabaseStartupGuard::assertMountedBindings();
        $originalIndex = Database::getCurrentIndex();
        try {
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $migrationIndex = self::migrationIndex($readOnly);
            self::assertJournalDatabase();

            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $mounted = JournaledTables::mounted();
            $schemas = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $liveTables = array_fill_keys(EntitySchemaAudit::liveTables(DatabaseConnectionDefaults::PRIMARY_INDEX), true);
            $types = JournalTriggerColumnTypes::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $pii = PiiRegistry::collect();

            $entities = [];
            foreach ($mounted as $entityClass) {
                if (isset($liveTables[$entityClass::_table])) {
                    $entities[$entityClass::_table] = $entityClass;
                }
            }
            ksort($entities);
            self::assertEntitySchema(array_values($entities));

            $placements = [];
            foreach ($entities as $table => $entityClass) {
                $placements[$table] = JournalColumnPolicy::forTable($entityClass, $schemas[$table], $pii);
            }
            $customFiles = $readCustomFiles($migrationIndex, $liveTables, $schemas);
            $placements = CustomTriggerJournal::place($customFiles, $placements, $liveTables, $entities);

            $files = [];
            foreach (array_keys($entities) as $table) {
                array_push($files, ...JournalTriggerRenderer::render($schemas[$table], $placements[$table], $types, $migrationIndex));
            }
            foreach (JournalTriggerFiles::existingTables() as $table) {
                if (!isset($entities[$table])) {
                    array_push($files, ...JournalTriggerRenderer::tombstones($table, $migrationIndex));
                }
            }

            usort($files, static fn(JournalTriggerFile $a, JournalTriggerFile $b): int => strcmp($a->name, $b->name));
            return [
                $files,
                $customFiles,
                $migrationIndex,
                static fn(array $installed): array => self::deliveryKeys($customFiles, $schemas, $types, $installed),
            ];
        } finally {
            Database::useConnection($originalIndex);
        }
    }

    /**
     * @param list<CustomTriggerFile> $files Custom files from preflight
     * @param array<string, LiveTableSchema> $schemas Tables in the physical primary schema
     * @param JournalTriggerColumnTypes $types Column definitions from that schema
     * @param array<string, array<string, mixed>> $installed Verified installed triggers indexed by name
     * @return array<string, CustomTriggerDeliveryKey|string> Physical delivery key or refusal by target table
     */
    private static function deliveryKeys(
        array $files,
        array $schemas,
        JournalTriggerColumnTypes $types,
        array $installed,
    ): array {
        $keys = [];
        foreach ($files as $file) {
            if ($file->tombstone) {
                continue;
            }
            foreach ([...array_keys($file->header->writes), ...$file->header->inserts, ...$file->header->deletes] as $table) {
                $keys[$table] ??= isset($schemas[$table])
                    ? $types->deliveryKey($schemas[$table], $installed)
                    : 'physical target table is unconfirmed';
            }
        }

        return $keys;
    }

    /**
     * @param bool $readOnly Whether to read only successful migration history
     * @return int Migration level for the trigger plan
     * @throws DatabaseException When migration history cannot be read or the strict rollout check fails
     */
    private static function migrationIndex(bool $readOnly): int
    {
        if ($readOnly) {
            $applied = Migration::appliedIndices();
            return $applied === [] ? 0 : max($applied);
        }

        $status = Migration::getStatus();
        if ($status['failed_migrations'] !== [] || $status['pending_count'] !== 0) {
            throw new DatabaseException('Journal trigger generation requires all migrations applied and none failed');
        }
        return $status['current_index'];
    }

    /**
     * @throws DatabaseException When the derived journal schema or its six tables are absent
     */
    private static function assertJournalDatabase(): void
    {
        if (!in_array(ChangeLogDatabase::CONNECTION_INDEX, Database::getConfiguredIndices(), true)) {
            throw new DatabaseException('Change log database connection is not configured');
        }
        $configured = Database::getConnectionConfig(ChangeLogDatabase::CONNECTION_INDEX)->database;
        if ($configured !== ChangeLogDatabase::configuredName()) {
            throw new DatabaseException("Change log database name does not match the primary database: {$configured}");
        }
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        Database::sql(
            'SELECT TABLE_NAME FROM information_schema.TABLES'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'",
        );
        $live = array_column(Database::rows(), 'TABLE_NAME');
        foreach (self::JOURNAL_TABLES as $table) {
            if (!in_array($table, $live, true)) {
                throw new DatabaseException("Change log database lacks {$table}");
            }
        }
    }

    /**
     * @param list<class-string<Entity>> $entities Mounted Entity classes for present tables
     * @throws DatabaseException When an Entity differs from the live SQL schema
     */
    private static function assertEntitySchema(array $entities): void
    {
        $mismatches = EntitySchemaAudit::audit($entities, DatabaseConnectionDefaults::PRIMARY_INDEX);
        if ($mismatches !== []) {
            throw new DatabaseException('Journaled Entity schema mismatch: '
                . implode('; ', array_map(static fn($problem): string => $problem->describe(), $mismatches)));
        }
    }
}
