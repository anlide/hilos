<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

/** States persisted for a journal archive batch. */
enum ChangeLogBatchState: string
{
    case Transferring = 'transferring';
    case Archived = 'archived';
    case Returning = 'returning';
    case Returned = 'returned';
}
