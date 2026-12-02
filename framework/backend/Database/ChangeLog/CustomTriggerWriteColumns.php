<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Exception\NamedDatabaseException;

/**
 * One confirmed primary-schema snapshot of the columns maintained by custom triggers.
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

    /**
     * @param array<array-key, CustomTriggerFile|JournalTriggerFile> $files Files confirmed against the current primary catalog
     * @throws NamedDatabaseException When the primary binding has no physical identity
     */
    public function __construct(array $files)
    {
        $this->primaryIdentity = Database::getDatabase(DatabaseNames::PRIMARY)->getIdentity();
        $columns = [];
        $beforeColumns = [];
        foreach ($files as $file) {
            if (!$file instanceof CustomTriggerFile || $file->tombstone) {
                continue;
            }
            foreach ($file->header->writes as $table => $declaredColumns) {
                foreach ($declaredColumns as $column) {
                    $columns[$table][$column] = true;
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
}
