<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Hilos\Fs\Exception\FileReadException;

/** A system failure reading or closing the worker's private return snapshot. */
final class ChangeLogBatchReturnSnapshotException extends FileReadException
{
}
