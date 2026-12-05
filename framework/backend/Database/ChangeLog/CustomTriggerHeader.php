<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

/** The writes declared by a project trigger file, in header order. */
final readonly class CustomTriggerHeader
{
    /**
     * @param array<string, list<string>> $writes Updated columns by table
     * @param list<string> $inserts Tables that receive new rows
     * @param list<string> $deletes Tables from which rows are deleted
     */
    public function __construct(public array $writes, public array $inserts, public array $deletes)
    {
    }

    /**
     * @return list<string> Every table the trigger writes, once each: UPDATE targets, then INSERT, then DELETE
     */
    public function targets(): array
    {
        return array_values(array_unique([...array_keys($this->writes), ...$this->inserts, ...$this->deletes]));
    }
}
