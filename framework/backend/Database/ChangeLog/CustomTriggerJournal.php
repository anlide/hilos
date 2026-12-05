<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Backup\Exception\AnonymizationConfigException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Exception\InvalidMountedCollectionException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Exception\UnplacedJournalColumnException;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Database\Schema\JournaledTables;
use Hilos\Database\Schema\SetTree;

/** Places the columns custom triggers write and refuses a write the change log would not see. */
final class CustomTriggerJournal
{
    /**
     * Places every mounted journaled live table and then the columns its custom triggers write.
     *
     * @param array<string, true> $liveTables Primary-schema base tables
     * @param iterable<string, LiveTableSchema> $schemas Live schemas keyed by table name
     * @param list<CustomTriggerFile> $files Custom trigger files in filename order
     * @return array<string, array<string, JournalColumnPlacement>> Placed columns by journaled live table
     * @throws InvalidMountedCollectionException When a mounted collection has no valid Entity or class chain
     * @throws AnonymizationConfigException When a personal-data verdict is malformed
     * @throws NamedDatabaseException When a mounted database name or configured binding cannot be resolved
     * @throws UnplacedJournalColumnException When a column or declaration cannot be placed safely
     * @throws InvalidArgumentException When a placement cannot carry its reason or storage mode
     * @throws DatabaseException When a custom trigger writes outside the change log, naming every problem at once
     */
    public static function livePlacements(array $liveTables, iterable $schemas, array $files): array
    {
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

        return self::place($files, $placements, $liveTables, $entities);
    }

    /**
     * @param list<CustomTriggerFile> $files Custom trigger files in filename order
     * @param array<string, array<string, JournalColumnPlacement>> $placements Entity placements by journaled live table
     * @param array<string, true> $liveTables Primary-schema base tables
     * @param array<string, class-string<Entity>> $entities Mounted Entities by journaled live table
     * @return array<string, array<string, JournalColumnPlacement>> The placements with every column a custom trigger writes in TRIG
     * @throws DatabaseException When a custom trigger writes outside the change log, naming every problem at once
     * @throws InvalidArgumentException When a custom trigger placement cannot carry its storage mode
     */
    public static function place(array $files, array $placements, array $liveTables, array $entities): array
    {
        $problems = [];
        foreach ($files as $file) {
            if ($file->tombstone) {
                continue;
            }

            $filename = $file->name . '.sql';
            foreach ($file->header->writes as $table => $columns) {
                $problem = self::tableProblem("{$filename}: writes {$table}", $liveTables, $placements, $table);
                if ($problem !== null) {
                    $problems[] = $problem;
                    continue;
                }

                $setColumn = SetTree::setColumnOf($entities[$table]);
                $shortPathColumn = SetTree::shortPathOf($entities[$table]);
                foreach ($columns as $column) {
                    $target = "{$filename}: writes {$table}.{$column}";
                    $placement = $placements[$table][$column] ?? null;
                    if ($placement === null) {
                        $problems[] = "{$target}, which {$table} does not have; spell the column as the schema does";
                        continue;
                    }

                    switch ($placement->mode) {
                        case JournalColumnMode::VALUE:
                        case JournalColumnMode::PERSONAL:
                        case JournalColumnMode::BINARY:
                            if ($column === $setColumn || $column === $shortPathColumn) {
                                $declaration = $column === $setColumn ? Entity::META_SET_VIA : Entity::META_SET_SHORT_PATH;
                                $problems[] = "{$target}, which {$declaration} uses for row ownership; "
                                    . 'a custom trigger cannot write a row ownership column';
                                break;
                            }
                            $placements[$table][$column] = new JournalColumnPlacement(JournalColumnMode::TRIG, storedAs: $placement->mode);
                            break;
                        case JournalColumnMode::TRIG:
                            break;
                        case JournalColumnMode::NOISE:
                        case JournalColumnMode::SECRET:
                            $declaration = $placement->mode === JournalColumnMode::NOISE ? '_journalNoise' : '_journalSecrets';
                            $problems[] = "{$target}, which {$declaration} excludes from the change log; "
                                . 'a column a custom trigger writes cannot be excluded';
                            break;
                        case JournalColumnMode::RECORD_KEY:
                            $problems[] = "{$target}, the record key of {$table}; a custom trigger cannot write a record key";
                            break;
                    }
                }
            }

            foreach (['inserts into' => $file->header->inserts, 'deletes from' => $file->header->deletes] as $verb => $tables) {
                foreach ($tables as $table) {
                    $problem = self::tableProblem("{$filename}: {$verb} {$table}", $liveTables, $placements, $table);
                    if ($problem !== null) {
                        $problems[] = $problem;
                    }
                }
            }
        }

        if ($problems !== []) {
            throw new DatabaseException('Custom trigger writes refused: ' . implode('; ', $problems));
        }
        return $placements;
    }

    /**
     * @param string $target Filename, verb and table for the diagnostic
     * @param array<string, true> $liveTables Primary-schema base tables
     * @param array<string, array<string, JournalColumnPlacement>> $placements Entity placements by journaled live table
     * @param string $table Declared table name
     * @return ?string Refusal for a target table, if any
     */
    private static function tableProblem(string $target, array $liveTables, array $placements, string $table): ?string
    {
        if (!isset($liveTables[$table])) {
            return "{$target}, which is not a table of the primary schema";
        }
        if (!isset($placements[$table])) {
            return "{$target}, which is not under the change log; a table a custom trigger writes needs an Entity with _journaled";
        }
        return null;
    }
}
