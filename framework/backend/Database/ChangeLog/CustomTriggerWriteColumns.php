<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\PhpType;

/**
 * One confirmed primary-schema snapshot of the targets and columns maintained by custom triggers.
 *
 * @internal
 */
final readonly class CustomTriggerWriteColumns
{
    private const array READ_BACK_EVENTS = ['INSERT', 'UPDATE'];

    private string $primaryIdentity;

    /** @var array<string, array<string, true>> Column sets keyed by exact physical table name */
    private array $columns;

    /** @var array<string, array<string, array<string, true>>> Column sets keyed by exact subject table and event */
    private array $beforeColumns;

    /** @var array<string, array<string, array<string, array<string, string>>>> Triggers by subject table, event and target table */
    private array $touchedTables;

    /** @var array<string, array<string, list<string>>> Updated columns by exact trigger name and target table */
    private array $triggerWrites;

    /**
     * @param array<array-key, CustomTriggerFile|JournalTriggerFile> $files Files confirmed against the current primary catalog
     * @param array<string, CustomTriggerDeliveryKey|string> $deliveryKeys Physical target keys or refusals from that catalog
     * @throws NamedDatabaseException When the primary binding has no physical identity
     */
    public function __construct(array $files, private array $deliveryKeys = [])
    {
        $this->primaryIdentity = Database::getDatabase(DatabaseNames::PRIMARY)->getIdentity();
        $columns = [];
        $beforeColumns = [];
        $touchedTables = [];
        $triggerWrites = [];
        foreach ($files as $file) {
            if (!$file instanceof CustomTriggerFile || $file->tombstone) {
                continue;
            }
            $triggerWrites[$file->name] = $file->header->writes;
            foreach ($file->header->writes as $table => $declaredColumns) {
                foreach ($declaredColumns as $column) {
                    $columns[$table][$column] = true;
                }
            }

            if ($file->table !== null && $file->event !== null) {
                $targets = [...array_keys($file->header->writes), ...$file->header->inserts, ...$file->header->deletes];
                foreach ($targets as $target) {
                    $touchedTables[$file->table][$file->event][$target][$file->name] = $file->name;
                }
            }

            if ($file->timing !== 'BEFORE' || $file->table === null || !in_array($file->event, self::READ_BACK_EVENTS, true)) {
                continue;
            }
            foreach ($file->header->writes[$file->table] ?? [] as $column) {
                $beforeColumns[$file->table][$file->event][$column] = true;
            }
        }
        $this->columns = $columns;
        $this->beforeColumns = $beforeColumns;
        $this->touchedTables = $touchedTables;
        $this->triggerWrites = $triggerWrites;
    }

    /**
     * @param DatabaseBinding $binding Binding of the row being written
     * @param string $table Exact physical table name
     * @return array<string, true> Columns maintained by custom triggers on this physical table
     * @throws NamedDatabaseException When the binding has no physical identity
     */
    public function forTable(DatabaseBinding $binding, string $table): array
    {
        if ($binding->getIdentity() !== $this->primaryIdentity) {
            return [];
        }

        return $this->columns[$table] ?? [];
    }

    /**
     * @param DatabaseBinding $binding Binding of the row being written
     * @param string $table Exact physical table name
     * @param string $event Event of the write. Only INSERT and UPDATE have projections.
     * @return array<string, true> Columns assigned by a BEFORE trigger on this row
     * @throws NamedDatabaseException When the binding has no physical identity
     */
    public function forBeforeEvent(DatabaseBinding $binding, string $table, string $event): array
    {
        if ($binding->getIdentity() !== $this->primaryIdentity) {
            return [];
        }

        return $this->beforeColumns[$table][$event] ?? [];
    }

    /**
     * @param DatabaseBinding $binding Binding of the row being written
     * @param string $table Exact source table name
     * @param string $event Exact source event, INSERT, UPDATE or DELETE
     * @return array<string, list<string>> Exact target table names with the triggers that touch them
     * @throws NamedDatabaseException When the binding has no physical identity
     */
    public function touchedBy(DatabaseBinding $binding, string $table, string $event): array
    {
        if ($binding->getIdentity() !== $this->primaryIdentity) {
            return [];
        }

        return array_map(array_values(...), $this->touchedTables[$table][$event] ?? []);
    }

    /**
     * @param DatabaseBinding $binding Mounted target schema
     * @return bool Whether the binding resolves to the same endpoint and schema as the catalog
     * @throws NamedDatabaseException When the binding has no physical identity
     */
    public function matchesDatabase(DatabaseBinding $binding): bool
    {
        return $binding->getIdentity() === $this->primaryIdentity;
    }

    /**
     * @param DatabaseBinding $binding Mounted target schema
     * @param string $table Exact physical target table name
     * @param list<string> $primary Primary key declared by the mounted Entity
     * @return CustomTriggerDeliveryKey|string Confirmed key in physical order, or the reason the mount cannot use it
     * @throws NamedDatabaseException When the binding has no physical identity
     * @throws DatabaseException When the target connection is not configured
     */
    public function deliveryKey(DatabaseBinding $binding, string $table, array $primary): CustomTriggerDeliveryKey|string
    {
        if (!$this->matchesDatabase($binding)) {
            return 'target database differs from the verified primary database';
        }

        $key = $this->deliveryKeys[$table] ?? 'physical primary key is unconfirmed';
        if (is_string($key)) {
            return $key;
        }

        if (array_keys($key->columns) !== $primary) {
            return 'mounted primary key differs from the verified physical key';
        }
        if (array_any($key->columns, static fn(PhpType $type): bool => $type !== PhpType::INTEGER)
            && Database::getConnectionConfig($binding->connectionIndex)->charset !== DatabaseConnectionDefaults::CHARSET) {
            return 'target connection does not confirm exact UTF-8 reads';
        }

        return $key;
    }

    /**
     * @param DatabaseBinding $binding Binding of the row that the trigger updated
     * @param string $trigger Exact trigger name from the confirmed catalog
     * @param string $table Exact target table name
     * @return list<string> Columns in that trigger's writes declaration for this table
     * @throws NamedDatabaseException When the binding has no physical identity
     */
    public function writesByTrigger(DatabaseBinding $binding, string $trigger, string $table): array
    {
        if ($binding->getIdentity() !== $this->primaryIdentity) {
            return [];
        }

        return $this->triggerWrites[$trigger][$table] ?? [];
    }
}
