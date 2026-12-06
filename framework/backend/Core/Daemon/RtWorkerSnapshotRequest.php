<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Socket\Client\WorkerClient;
use WeakReference;

/** A worker's request for the first snapshot, bound to its reading and original transport. */
final readonly class RtWorkerSnapshotRequest
{
    /**
     * @param int $announcement Worker report this snapshot answers
     * @param ?RtReadInterest $reading Published read at admission, absent while waiting for a new read
     * @param int $revision Reader revision when the worker asked, also before the union includes the read
     * @param ?WeakReference<WorkerClient> $worker Original worker transport when admitted from IPC
     */
    public function __construct(
        public int $announcement,
        public ?RtReadInterest $reading,
        public int $revision,
        private ?WeakReference $worker,
    ) {
    }

    /**
     * @param ?WorkerClient $client Worker being considered for delivery
     * @return bool Whether that transport owns the request
     */
    public function belongsTo(?WorkerClient $client): bool
    {
        return $this->worker === null || ($client !== null && $this->worker->get() === $client);
    }
}
