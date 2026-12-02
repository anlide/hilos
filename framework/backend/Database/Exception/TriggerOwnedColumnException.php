<?php

declare(strict_types=1);

namespace Hilos\Database\Exception;

use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;

/** Refuses an explicit ORM write to a column maintained by a custom trigger. */
final class TriggerOwnedColumnException extends WriteNotAllowedException
{
    /**
     * @param string $table Physical table name
     * @param string $column Column named by the write
     */
    public function __construct(string $table, string $column)
    {
        parent::__construct("ORM cannot write '{$table}.{$column}': this column is written by a custom trigger.");
    }
}
