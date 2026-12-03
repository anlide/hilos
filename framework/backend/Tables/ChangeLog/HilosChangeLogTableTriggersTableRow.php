<?php

declare(strict_types=1);

namespace Hilos\Tables\ChangeLog;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Database\ChangeLog\Section\ChangeLogTrigger;

/** The public metadata of one service or custom trigger. */
final class HilosChangeLogTableTriggersTableRow extends AbstractTableRow
{
    public const string name = 'name';
    public const string owner = 'owner';
    public const string timing = 'timing';
    public const string event = 'event';
    public const string table = 'table';
    public const string writesTo = 'writesTo';
    public const string validFromMigration = 'validFromMigration';

    private const string TARGET_STATEMENT = 'statement';
    private const string TARGET_COLUMNS = 'columns';

    /**
     * @param string $name Trigger name and row key
     * @param string $owner Service or custom ownership
     * @param string $timing BEFORE or AFTER
     * @param string $event INSERT, UPDATE or DELETE
     * @param string $table Live table on which the trigger runs
     * @param list<array{table: string, statement: string, columns: list<string>}> $writesTo Declared custom write targets
     * @param int $validFromMigration Migration declared in the trigger file header
     */
    public function __construct(
        public string $name,
        public string $owner,
        public string $timing,
        public string $event,
        public string $table,
        public array $writesTo,
        public int $validFromMigration,
    ) {
    }

    /**
     * @param ChangeLogTrigger $trigger Trigger declaration read from its file
     * @return self Inline trigger metadata with its declared write targets
     */
    public static function fromTrigger(ChangeLogTrigger $trigger): self
    {
        $targets = [];
        foreach ($trigger->writes->writes as $table => $columns) {
            $targets[] = [self::table => $table, self::TARGET_STATEMENT => 'UPDATE', self::TARGET_COLUMNS => $columns];
        }
        foreach (['INSERT' => $trigger->writes->inserts, 'DELETE' => $trigger->writes->deletes] as $statement => $tables) {
            foreach ($tables as $table) {
                $targets[] = [self::table => $table, self::TARGET_STATEMENT => $statement, self::TARGET_COLUMNS => []];
            }
        }

        return new self(
            $trigger->name,
            $trigger->owner->value,
            $trigger->timing,
            $trigger->event,
            $trigger->table,
            $targets,
            $trigger->validFromMigration,
        );
    }

    /** @return string Trigger name */
    public function getRowKey(): string
    {
        return $this->name;
    }

    /** @return string Payload field carrying the trigger key */
    public static function keyField(): string
    {
        return self::name;
    }

    /** @return array<string, mixed> Inline trigger slot without an entity id or SQL body */
    public function toArray(): array
    {
        return [
            self::name => $this->name,
            self::owner => $this->owner,
            self::timing => $this->timing,
            self::event => $this->event,
            self::table => $this->table,
            self::writesTo => $this->writesTo,
            self::validFromMigration => $this->validFromMigration,
        ];
    }

    /**
     * @param array<string, mixed> $data Trigger slot payload
     * @return static Reconstructed trigger metadata
     * @throws InvalidFormatException When a field is missing or has the wrong type
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, self::name),
            self::requireString($data, self::owner),
            self::requireString($data, self::timing),
            self::requireString($data, self::event),
            self::requireString($data, self::table),
            self::readTargets($data),
            self::requireInt($data, self::validFromMigration),
        );
    }

    /**
     * @param array<string, mixed> $data Trigger slot payload
     * @return list<array{table: string, statement: string, columns: list<string>}> Write targets in declared order
     * @throws InvalidFormatException When a target or one of its columns is malformed
     */
    private static function readTargets(array $data): array
    {
        $targets = self::requireArray($data, self::writesTo);
        if (!array_is_list($targets)) {
            throw new InvalidFormatException('Trigger write targets must be a list');
        }
        $writesTo = [];
        foreach ($targets as $target) {
            if (!is_array($target)) {
                throw new InvalidFormatException('Trigger write target must be an array');
            }
            $columns = self::requireArray($target, self::TARGET_COLUMNS);
            if (!array_is_list($columns) || array_filter($columns, is_string(...)) !== $columns) {
                throw new InvalidFormatException('Trigger write target columns must be a list of strings');
            }
            $writesTo[] = [
                self::table => self::requireString($target, self::table),
                self::TARGET_STATEMENT => self::requireString($target, self::TARGET_STATEMENT),
                self::TARGET_COLUMNS => $columns,
            ];
        }

        return $writesTo;
    }
}
