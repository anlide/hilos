<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtWorkerThawCapture;
use Hilos\Socket\Client\WorkerClient;
use SplQueue;

/** One original worker slot and the preparation reserved at its loss position. */
final class RtReplicaFreezeWorker
{
    /** @var SplQueue<RtReplicaFreezeVisit> Notices ordered after thaws already taken by this link */
    public readonly SplQueue $ordered;

    private bool $prepared = false;
    private ?RtWorkerThawCapture $thaws;

    /**
     * @param int $slot Original roster slot
     * @param WorkerClient $client Exact transport in the slot
     * @param RtSyncStreamChannel $channel Exact outgoing stream of the worker
     * @param int $revision Last stream position before the loss
     * @param RtWorkerThawCapture $thaws Thaw positions at admission, possibly shared by several losses
     */
    public function __construct(
        public readonly int $slot,
        public readonly WorkerClient $client,
        public readonly RtSyncStreamChannel $channel,
        public readonly int $revision,
        RtWorkerThawCapture $thaws,
    ) {
        $this->ordered = new SplQueue();
        $this->thaws = $thaws;
    }

    /**
     * @param string $collection Original affected collection of the confirming write
     * @param string $row Confirmed row
     * @return ?int Stream position of the thaw that precedes the loss, absent when there is none
     */
    public function queuedThawRevision(string $collection, string $row): ?int
    {
        return $this->thaws?->queuedRevision($collection, $row);
    }

    /**
     * @param string $collection Original affected collection
     * @param string $row Original affected row
     * @return bool Whether this exact link already took a subsequent thaw
     */
    public function hasWrittenLaterThaw(string $collection, string $row): bool
    {
        return $this->thaws?->hasWrittenLater($collection, $row) ?? false;
    }

    /** Releases the original positions when the last cut and notice have been prepared. */
    public function finishPreparation(): void
    {
        $this->thaws = null;
        $this->prepared = true;
    }

    /** @return bool Whether the frames owed by the reserved turn have been prepared */
    public function isPrepared(): bool
    {
        return $this->prepared;
    }
}
