<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Runtime\RtStaleness;
use Hilos\Socket\Server\WorkerServer;
use Hilos\TruthSource\RtReplicaOriginMap;
use SplQueue;

/** Original master-local freeze and page recovery work of one ended peer generation. */
final class RtReplicaDeparture
{
    /** @var array<int, RtReplicaFreezeWorker> Exact outgoing links observed before preparation, by original slot */
    public array $workers = [];
    public int $lossSequence = 0;
    public ?int $lastWorkerSlot = null;
    public ?WorkerServer $workerServer = null;
    public int $pendingHandoverThaws = 0;
    public bool $retryQueued = false;

    /** @var array<string, array<string, true>> Rows whose loss notice follows a promised handover write */
    public array $handoverRows = [];

    /** @var ?Generator<int, void> Shared cursor registering this loss against published handover promises */
    public ?Generator $handoverRegistration = null;

    /** @var ?Generator<int, void> Unfinished original slot and cut preparation on the source FIFO */
    public ?Generator $preparation = null;

    /** @var SplQueue<RtReplicaFreezeVisit> Only the original worker visits still owed */
    public readonly SplQueue $visits;

    /**
     * @param PeerNodeSession $session Exact generation whose freeze must finish
     * @param RtReplicaOriginMap $origins Exact owner of the current reverse index
     * @param RtReplicaCohortRead $cohort Original reverse index membership
     * @param int $admittedThrough Last original row admission
     * @param float $at Moment of the exact loss
     * @param ?RtStalenessCheckpoint $marks Original effective marks, held until visits have been prepared
     * @param PendingPageIndex $pages Original pending page index
     * @param int $pageBoundary Last selected-address generation covered by the departure
     * @param Generator<int, ?int> $pageCandidates Original page cohort captured at the loss
     */
    public function __construct(
        public readonly PeerNodeSession $session,
        public readonly RtReplicaOriginMap $origins,
        public readonly RtReplicaCohortRead $cohort,
        public readonly int $admittedThrough,
        public readonly float $at,
        private ?RtStalenessCheckpoint $marks,
        public readonly PendingPageIndex $pages,
        public readonly int $pageBoundary,
        public readonly Generator $pageCandidates,
    ) {
        $this->visits = new SplQueue();
    }

    /**
     * @param string $collection Replica collection
     * @param string $id Original row
     * @return float Original effective moment for the worker notice
     */
    public function moment(string $collection, string $id): float
    {
        return min($this->marks->since($collection, $id) ?? $this->at, $this->at);
    }

    /**
     * @param string $collection Replica collection
     * @param string $id Original row
     * @param float $since Original effective moment
     */
    public function materialize(string $collection, string $id, float $since): void
    {
        RtStaleness::coverReplicaLoss($collection, $this->marks->revision);
        if ($this->origins->nodeOfRow($collection, $id, $this->admittedThrough) === $this->session->nodeId
            && $this->origins->epoch($collection, $id)?->since($this->marks->revision) !== null) {
            RtStaleness::materializeReplicaLoss($collection, $id, $since);
        }
    }

    /** Releases only the original row and moment history; collection readiness still owes the visits. */
    public function releaseRows(): void
    {
        $this->cohort->releaseRows();
        $this->marks = null;
    }
}
