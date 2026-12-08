<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;

/** WorkerServer's actual delivery and final process-departure facts for the master ledger. */
interface UploadMemoryDeliverySink extends UploadMemoryPoolSink
{
    /**
     * @param WebSocketFrameBinarySignalDTO $frame The same admitted raw object, through any agent-start hold
     * @param WorkerClient $worker Actual destination connection
     * @param ?Closure(UploadWorkerWrite): void $enqueue Queue the serialized line, absent for a synchronous consumer
     * @return string|UploadFrameAssignment|null IPC receipt, interruption before IPC, or null for unbudgeted input
     * @throws LogicException When a queued receipt cannot be assigned to this incarnation
     * @throws PeerTransportException When the original peer grant cannot be canceled
     * @throws InvalidArgumentException When the interruption signal cannot be named
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws RtCollectionNotReadableException When the declaration cannot be read
     * @throws InvalidFormatException When the worker line cannot be formed
     */
    public function assignUploadFrame(
        WebSocketFrameBinarySignalDTO $frame, WorkerClient $worker, ?Closure $enqueue = null,
    ): string|UploadFrameAssignment|null;

    /**
     * @param WorkerClient $worker Channel whose buffers are deleted and whose exact process has exited
     */
    public function discardUploadWorker(WorkerClient $worker): void;
}
