<?php

declare(strict_types=1);

namespace Hilos\Database\Exception;

use Hilos\Database\Transaction\CatalogHistoryCommit;

/** The caller of the physical COMMIT owns the pending group, including writes made by its callback. */
final class CatalogHistoryCommitUnknownException extends DatabaseRuntimeException
{
    /**
     * @param CatalogHistoryCommit $commit Ordered writes to check on a fresh connection
     * @param DatabaseRuntimeException $previous Driver failure at COMMIT
     */
    public function __construct(public readonly CatalogHistoryCommit $commit, DatabaseRuntimeException $previous)
    {
        parent::__construct('The catalog history commit has no definitive reply.', previous: $previous);
    }
}
