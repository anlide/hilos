<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use Hilos\Database\Schema\SetTree;

/** Places the columns custom triggers write and refuses a write the change log would not see. */
final class CustomTriggerJournal
{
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
