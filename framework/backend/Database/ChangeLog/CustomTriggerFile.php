<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\Database\Schema\PrimaryTableNames;

/** A project trigger statement and its declarations from one file. */
final readonly class CustomTriggerFile
{
    private const string BODY_PREFIX = "\nFOR EACH ROW ";

    /**
     * @param string $name Trigger and file stem
     * @param int $migrationIndex First migration for which the statement is valid
     * @param bool $tombstone Whether the statement removes an obsolete trigger
     * @param string $statement CREATE TRIGGER or DROP TRIGGER statement
     * @param string|null $table Subject table, null for a tombstone
     * @param string|null $timing BEFORE or AFTER, null for a tombstone
     * @param string|null $event INSERT, UPDATE or DELETE, null for a tombstone
     * @param CustomTriggerHeader $header Declared writes, empty for a tombstone
     * @param string|null $installedStatement Effective CREATE after installation preflight
     */
    public function __construct(
        public string $name,
        public int $migrationIndex,
        public bool $tombstone,
        public string $statement,
        public ?string $table,
        public ?string $timing,
        public ?string $event,
        public CustomTriggerHeader $header,
        private ?string $installedStatement = null,
    ) {
    }

    /**
     * @param string $sourceBody Original body from the checked file
     * @param string $installedBody Effective body after attribution is added
     * @return self File with the CREATE to install
     */
    public function withInstalledBody(string $sourceBody, string $installedBody): self
    {
        return new self(
            $this->name,
            $this->migrationIndex,
            $this->tombstone,
            $this->statement,
            $this->table,
            $this->timing,
            $this->event,
            $this->header,
            substr($this->statement, 0, -strlen($sourceBody)) . $installedBody,
        );
    }

    /** @return string Effective statement for a checked CREATE, or the original file statement */
    public function sql(): string
    {
        return $this->installedStatement ?? $this->statement;
    }

    /**
     * Compares the catalog coordinates and the effective compound body.
     *
     * @param array<string, mixed> $row Raw INFORMATION_SCHEMA.TRIGGERS row
     * @return bool Whether this active file is already installed exactly
     */
    public function matches(array $row): bool
    {
        if ($this->tombstone) {
            return false;
        }

        $body = strstr($this->sql(), self::BODY_PREFIX);
        return $body !== false
            && $row['TRIGGER_NAME'] === $this->name
            && $row['EVENT_MANIPULATION'] === $this->event
            && $row['EVENT_OBJECT_TABLE'] === $this->table
            && $row['ACTION_TIMING'] === $this->timing
            && $row['ACTION_STATEMENT'] === substr($body, strlen(self::BODY_PREFIX), -1);
    }

    /**
     * Compares the ON table and each header target with the live table it resolves to.
     * A name that resolves to no live table is left to the other preflight checks.
     *
     * @param array<array-key, string> $baseTables Exact live base table names keyed for lookup in the server's mode
     * @param bool $foldTableNames Whether the server resolves table names without regard to case
     * @return list<string> One problem per name spelled unlike its live table: the ON table, then the targets in header order
     */
    public function spellingProblems(array $baseTables, bool $foldTableNames): array
    {
        if ($this->table === null) {
            return [];
        }

        $problems = [];
        $live = PrimaryTableNames::resolve($this->table, $baseTables, $foldTableNames);
        if ($live !== null && $live !== $this->table) {
            $problems[] = "the ON table {$this->table} is named {$live} in the database: write it as {$live}";
        }
        foreach ($this->header->targets() as $target) {
            $live = PrimaryTableNames::resolve($target, $baseTables, $foldTableNames);
            if ($live !== null && $live !== $target) {
                $problems[] = "the header names {$target}, which is {$live} in the database: write it as {$live}";
            }
        }

        return $problems;
    }
}
