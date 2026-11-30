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
}
