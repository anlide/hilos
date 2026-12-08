<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Closure;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;

/** One worker IPC line. Its admission lives as long as an unwritten serialized copy. */
final readonly class UploadWorkerWrite
{
    /**
     * @param string $receiptId Original pending portion
     * @param Closure(): bool $permitted Whether the declaration, placement and peer session still admit the first byte
     *        Throws {@see RtActionsStateCollectionNullException} if the collection is unavailable and
     *        {@see RtCollectionNotReadableException} if its declaration cannot be read.
     * @param Closure(): void $started Transfer the pending receipt to the worker that accepted the first byte
     */
    public function __construct(public string $receiptId, public Closure $permitted, public Closure $started)
    {
    }
}
