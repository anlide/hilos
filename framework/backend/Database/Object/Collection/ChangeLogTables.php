<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\TimeConstants;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerFile;
use Hilos\Database\ChangeLog\CustomTriggerFiles;
use Hilos\Database\ChangeLog\CustomTriggerHeader;
use Hilos\Database\ChangeLog\CustomTriggerJournal;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\Section\ChangeLogColumn;
use Hilos\Database\ChangeLog\Section\ChangeLogNoisyColumn;
use Hilos\Database\ChangeLog\Section\ChangeLogOverview;
use Hilos\Database\ChangeLog\Section\ChangeLogReadCollection;
use Hilos\Database\ChangeLog\Section\ChangeLogTableDetail;
use Hilos\Database\ChangeLog\Section\ChangeLogTableOwner;
use Hilos\Database\ChangeLog\Section\ChangeLogTableSummary;
use Hilos\Database\ChangeLog\Section\ChangeLogTrigger;
use Hilos\Database\ChangeLog\Section\ChangeLogTriggerOwner;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\ChangeLogTables as EntityChangeLogTables;
use Hilos\Database\Entity\Item\ChangeLogEntry as EntityChangeLogEntry;
use Hilos\Database\Migration;
use Hilos\Database\Object\Item\ChangeLogTable as ObjectChangeLogTable;
use Hilos\Database\Object\Objects;
use Hilos\Database\Schema\EntitySchemaAudit;
use Hilos\Database\Schema\FrameworkTablesWithoutEntity;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Database\Schema\JournaledTables;
use Hilos\Database\Schema\LiveTableNames;
use Hilos\Database\Schema\PrimaryTableNames;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * @extends Objects<ObjectChangeLogTable>
 * @method ObjectChangeLogTable|null current()
 * @method ObjectChangeLogTable|null first()
 * @method ObjectChangeLogTable|null last()
 * @method ObjectChangeLogTable|null get(int|string $key)
 * @method ObjectChangeLogTable|null offsetGet(mixed $offset)
 */
class ChangeLogTables extends Objects
{
    public const string OBJECT_CLASS = ObjectChangeLogTable::class;
    public const string ENTITY_COLLECTION_CLASS = EntityChangeLogTables::class;
    public const string COLLECTION_KEY = HilosDbContext::changeLogTables;
    public const bool CACHE_ROWS = false;

    private const string DATABASE_REQUIRED_MESSAGE = 'Journal section reads require a database-backed collection';

    /**
     * @return ChangeLogOverview Exact row count, approximate bytes, and journaled live table names
     * @throws HilosException When the journal or live schema cannot be read
     */
    public function sectionOverview(): ChangeLogOverview
    {
        return $this->preservingConnection(function (): ChangeLogOverview {
            $entries = count(Hilos::$db->changeLogEntries);
            $oldest = Hilos::$db->changeLogEntries->oldestCreatedAt();
            $bytes = ChangeLogDatabase::approximateBytes();

            $live = EntitySchemaAudit::liveTables(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $journaled = array_fill_keys(array_map(
                static fn(string $entityClass): string => $entityClass::_table,
                array_values(JournaledTables::mounted()),
            ), true);
            $journaledNames = array_keys(array_intersect_key($journaled, array_fill_keys($live, true)));
            sort($journaledNames, SORT_STRING);

            return new ChangeLogOverview(
                $entries,
                $bytes,
                $oldest,
                $journaledNames,
                count($live),
            );
        });
    }

    /**
     * @return ChangeLogReadCollection<ChangeLogTableSummary> Every live base table in name order
     * @throws HilosException When journal SQL, live schema, trigger files, or placement cannot be read
     */
    public function sectionTables(): ChangeLogReadCollection
    {
        return $this->preservingConnection(function (): ChangeLogReadCollection {
            $live = EntitySchemaAudit::liveTableNamesWithCaseMode(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $schemas = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $files = $this->activeCustomFiles();
            $placements = $this->sectionPlacements($live->names, $schemas, $files);
            return $this->sectionSummaries($live->names, $placements, $files, $this->customTriggerSources($live, $files));
        });
    }

    /**
     * @return ChangeLogReadCollection<ChangeLogNoisyColumn> Live journaled noise declarations in table and column order
     * @throws HilosException When live schema, personal-data verdicts, or column placement cannot be read
     */
    public function sectionNoisyColumns(): ChangeLogReadCollection
    {
        return $this->preservingConnection(function (): ChangeLogReadCollection {
            $schemas = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $pii = PiiRegistry::collect();
            $mounted = [];
            foreach (JournaledTables::mounted() as $entityClass) {
                $mounted[$entityClass::_table] = $entityClass;
            }

            $noisyColumns = [];
            foreach ($schemas as $table => $schema) {
                $entityClass = $mounted[$table] ?? null;
                if ($entityClass === null) {
                    continue;
                }
                foreach (JournalColumnPolicy::forTable($entityClass, $schema, $pii) as $column => $placement) {
                    if ($placement->mode === JournalColumnMode::NOISE) {
                        $noisyColumns[] = new ChangeLogNoisyColumn($table, $column, $placement->reason);
                    }
                }
            }
            usort($noisyColumns, static fn(ChangeLogNoisyColumn $left, ChangeLogNoisyColumn $right): int =>
                strcmp($left->table, $right->table) ?: strcmp($left->column, $right->column));
            return ChangeLogReadCollection::fromArray($noisyColumns);
        });
    }

    /**
     * @param string $name Live table name
     * @return ?ChangeLogTableDetail Null when no live table has this name
     * @throws HilosException When schema, placement, or trigger files cannot be read
     */
    public function sectionTable(string $name): ?ChangeLogTableDetail
    {
        return $this->preservingConnection(function () use ($name): ?ChangeLogTableDetail {
            $live = EntitySchemaAudit::liveTableNamesWithCaseMode(DatabaseConnectionDefaults::PRIMARY_INDEX);
            if (!in_array($name, $live->names, true)) {
                return null;
            }

            $schemas = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $files = $this->activeCustomFiles();
            $placements = $this->sectionPlacements($live->names, $schemas, $files);
            $sources = $this->customTriggerSources($live, $files);
            foreach ($this->sectionSummaries($live->names, $placements, $files, $sources) as $summary) {
                if ($summary->name !== $name) {
                    continue;
                }

                $schema = $schemas[$name];
                $types = $summary->journaled ? JournalTriggerColumnTypes::read(DatabaseConnectionDefaults::PRIMARY_INDEX) : null;
                $columns = [];
                foreach (array_keys($schema->columns) as $column) {
                    $placement = $placements[$name][$column] ?? null;
                    $kind = $placement === null ? null : $types->kindFor($schema, $column, $placement);
                    $columns[] = new ChangeLogColumn(
                        $column,
                        (string)$schema->typeOf($column),
                        $placement?->mode,
                        $kind === 'key' ? null : $kind,
                        $placement?->reason,
                    );
                }

                return new ChangeLogTableDetail($summary, $columns, $this->sectionTriggers($summary, $files, $sources)->toArray());
            }

            return null;
        });
    }

    /**
     * Names are external catalog keys; array offsets remain global dictionary row ids.
     *
     * @param string $name Live or formerly journaled table name
     * @return ?int Fresh journal dictionary id, or null when absent
     * @throws DatabaseException When the collection is not database-backed or journal SQL fails
     */
    public function sectionIdByName(string $name): ?int
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $table = $binding->getSqlTableName($this->getTableName());
        $row = Database::sql(
            "SELECT `id` FROM {$table} WHERE `name` = ? LIMIT 1",
            [$name],
            index: $binding->connectionIndex,
        )->row();
        return $row === null ? null : (int)$row['id'];
    }

    /**
     * @return ChangeLogReadCollection<CustomTriggerFile> Active custom trigger declarations in filename order
     * @throws DatabaseException When migration history or the trigger files cannot be read
     */
    private function activeCustomFiles(): ChangeLogReadCollection
    {
        $applied = Migration::appliedIndices();
        $files = CustomTriggerFiles::readAll($applied === [] ? 0 : max($applied));

        return ChangeLogReadCollection::fromArray(array_values(array_filter(
            $files,
            static fn(CustomTriggerFile $file): bool => !$file->tombstone,
        )));
    }

    /**
     * Resolve source names for this read. An absent source keeps its declaration available on target tables.
     *
     * @param LiveTableNames $live Live primary base table names and case mode
     * @param ChangeLogReadCollection<CustomTriggerFile> $files Active custom trigger declarations
     * @return array<string, string> Source table names by trigger name
     */
    private function customTriggerSources(LiveTableNames $live, ChangeLogReadCollection $files): array
    {
        if ($files->isEmpty()) {
            return [];
        }

        $index = PrimaryTableNames::index($live->names, $live->foldCase);
        $sources = [];
        foreach ($files as $file) {
            $declared = (string)$file->table;
            $sources[$file->name] = PrimaryTableNames::resolve($declared, $index, $live->foldCase) ?? $declared;
        }
        return $sources;
    }

    /**
     * @param list<string> $live Live primary base tables
     * @param iterable<string, LiveTableSchema> $schemas Live schemas keyed by table name
     * @param ChangeLogReadCollection<CustomTriggerFile> $files Active custom trigger declarations
     * @return array<string, array<string, JournalColumnPlacement>> Placed columns by journaled live table
     * @throws HilosException When an Entity, column policy, or custom trigger write cannot be placed
     */
    private function sectionPlacements(array $live, iterable $schemas, ChangeLogReadCollection $files): array
    {
        $liveTables = array_fill_keys($live, true);
        $entities = [];
        foreach (JournaledTables::mounted() as $entityClass) {
            if (isset($liveTables[$entityClass::_table])) {
                $entities[$entityClass::_table] = $entityClass;
            }
        }

        $placements = [];
        if ($entities !== []) {
            $pii = PiiRegistry::collect();
            foreach ($schemas as $table => $schema) {
                if (isset($entities[$table])) {
                    $placements[$table] = JournalColumnPolicy::forTable($entities[$table], $schema, $pii);
                }
            }
        }

        return CustomTriggerJournal::place($files->toArray(), $placements, $liveTables, $entities);
    }

    /**
     * @param list<string> $live Live primary base tables in name order
     * @param array<string, array<string, JournalColumnPlacement>> $placements Placed columns by journaled live table
     * @param ChangeLogReadCollection<CustomTriggerFile> $files Active custom trigger declarations
     * @param array<string, string> $sources Source table names by trigger name
     * @return ChangeLogReadCollection<ChangeLogTableSummary> Table declarations and current activity
     * @throws DatabaseException When journal SQL or the framework table inventory cannot be read
     */
    private function sectionSummaries(
        array $live,
        array $placements,
        ChangeLogReadCollection $files,
        array $sources,
    ): ChangeLogReadCollection {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $tables = $binding->getSqlTableName($this->getTableName());
        $entries = $binding->getSqlTableName(EntityChangeLogEntry::_table);
        $rows = Database::sql(
            "SELECT t.`name`, COUNT(*) AS recent_count FROM {$entries} l"
            . " JOIN {$tables} t ON t.`id` = l.`table_id`"
            . ' WHERE l.`created_at` >= ? GROUP BY t.`id`, t.`name`',
            [TimeHelper::nowMs() - TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND],
            index: $binding->connectionIndex,
        )->rows();
        $recent = [];
        foreach ($rows as $row) {
            $recent[(string)$row['name']] = (int)$row['recent_count'];
        }
        $rows = Database::sql(
            "SELECT t.`name`, (SELECT MAX(l.`created_at`) FROM {$entries} l"
            . ' WHERE l.`table_id` = t.`id`) AS last_change_at'
            . " FROM {$tables} t",
            index: $binding->connectionIndex,
        )->rows();
        $last = [];
        foreach ($rows as $row) {
            $last[(string)$row['name']] = $row['last_change_at'] === null ? null : (int)$row['last_change_at'];
        }


        $framework = array_fill_keys(FrameworkTablesWithoutEntity::tables(), true);
        foreach (EntitySchemaAudit::frameworkEntities() as $entityClass) {
            $framework[$entityClass::_table] = true;
        }

        $on = [];
        $into = [];
        foreach ($files as $file) {
            $source = $sources[$file->name];
            $on[$source] = ($on[$source] ?? 0) + 1;
            foreach ($this->targetTables($file->header) as $table) {
                if ($table !== $source) {
                    $into[$table] = ($into[$table] ?? 0) + 1;
                }
            }
        }

        $summaries = [];
        foreach ($live as $name) {
            $journaled = isset($placements[$name]);
            $modeCounts = [];
            foreach ($placements[$name] ?? [] as $placement) {
                $mode = $placement->mode->value;
                $modeCounts[$mode] = ($modeCounts[$mode] ?? 0) + 1;
            }
            $summaries[] = new ChangeLogTableSummary(
                $name,
                isset($framework[$name]) ? ChangeLogTableOwner::FRAMEWORK : ChangeLogTableOwner::PROJECT,
                $journaled,
                $modeCounts,
                $journaled ? ($recent[$name] ?? 0) : null,
                $journaled ? ($last[$name] ?? null) : null,
                $on[$name] ?? 0,
                $into[$name] ?? 0,
            );
        }

        return ChangeLogReadCollection::fromArray($summaries);
    }

    /**
     * @param ChangeLogTableSummary $summary The table receiving the snapshot
     * @param ChangeLogReadCollection<CustomTriggerFile> $files Active custom trigger declarations in filename order
     * @param array<string, string> $sources Source table names by trigger name
     * @return ChangeLogReadCollection<ChangeLogTrigger> Service triggers, custom triggers on the table, then incoming custom triggers
     * @throws DatabaseException When a service trigger file cannot be read
     */
    private function sectionTriggers(
        ChangeLogTableSummary $summary,
        ChangeLogReadCollection $files,
        array $sources,
    ): ChangeLogReadCollection {
        $triggers = [];
        if ($summary->journaled) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $triggerName = 'hilos_cl_' . $summary->name . '_after_' . strtolower($event);
                $triggers[] = new ChangeLogTrigger(
                    $triggerName,
                    ChangeLogTriggerOwner::SERVICE,
                    'AFTER',
                    $event,
                    $summary->name,
                    new CustomTriggerHeader([], [], []),
                    JournalTriggerFiles::validFrom($triggerName),
                );
            }
        }

        $incoming = [];
        foreach ($files as $file) {
            $source = $sources[$file->name];
            $onTable = $source === $summary->name;
            if (!$onTable && !in_array($summary->name, $this->targetTables($file->header), true)) {
                continue;
            }

            $trigger = new ChangeLogTrigger(
                $file->name, ChangeLogTriggerOwner::CUSTOM, $file->timing, $file->event, $source, $file->header, $file->migrationIndex,
            );
            if ($onTable) {
                $triggers[] = $trigger;
            } else {
                $incoming[] = $trigger;
            }
        }

        return ChangeLogReadCollection::fromArray(array_merge($triggers, $incoming));
    }

    /**
     * @param CustomTriggerHeader $header Declared UPDATE, INSERT, and DELETE targets
     * @return array<int, string> Distinct tables receiving writes
     */
    private function targetTables(CustomTriggerHeader $header): array
    {
        return array_unique(array_merge(array_keys($header->writes), $header->inserts, $header->deletes));
    }

    /**
     * Metadata readers can select primary implicitly; restore the caller even when policy validation fails.
     * Journal queries use their binding's explicit connection index instead.
     *
     * @template T
     * @param callable(): T $read Fresh schema or journal read
     * @return T Typed result of the read
     * @throws DatabaseException When the journal connection is not configured
     */
    private function preservingConnection(callable $read): mixed
    {
        if (!in_array(ChangeLogDatabase::CONNECTION_INDEX, Database::getConfiguredIndices(), true)) {
            throw new DatabaseException('Change log database connection is not configured');
        }
        $previous = Database::getCurrentIndex();
        try {
            return $read();
        } finally {
            Database::useConnection($previous);
        }
    }
}
