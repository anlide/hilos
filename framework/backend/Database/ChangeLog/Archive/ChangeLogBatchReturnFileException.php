<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Hilos\Fs\Exception\FileReadException;
use Throwable;

/** A return-file diagnosis suitable for the archive owner's refusal mapping. */
final class ChangeLogBatchReturnFileException extends FileReadException
{
    /**
     * @param ChangeLogBatchReturnRefusal $refusal File refusal code
     * @param string $message Diagnostic for the server
     * @param ?Throwable $previous Cause of this read failure
     */
    public function __construct(
        public readonly ChangeLogBatchReturnRefusal $refusal,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
