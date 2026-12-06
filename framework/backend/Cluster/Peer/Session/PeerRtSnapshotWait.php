<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** One correlation can continue to mark a copy incomplete after its active wait ends. */
final class PeerRtSnapshotWait
{
    public private(set) ?PeerRtSnapshotOutcome $outcome = null;
    public private(set) bool $refused = false;

    /**
     * @param PeerRtSnapshotDeadlines $deadlines Owner of the active wait
     * @param int $slot Local admission sequence ordering equal-duration deadlines
     * @param string $nodeId Exact session's node
     * @param string $sessionId Exact session's generation
     * @param string $collectionKey Collection owed by that session
     * @param float $deadline Local absolute monotonic deadline
     * @param PeerRtSnapshotEnd $end Exact generation's end on the same clock
     * @param ?int $version Interest version awaiting the original area
     * @param ?int $repairId Repair that superseded the original wait
     * @param ?PeerSourceInterestAdmission $admission Physical publication owing the collection
     */
    public function __construct(
        private readonly PeerRtSnapshotDeadlines $deadlines,
        public readonly int $slot,
        public readonly string $nodeId,
        public readonly string $sessionId,
        public readonly string $collectionKey,
        public readonly float $deadline,
        private readonly PeerRtSnapshotEnd $end,
        public readonly ?int $version,
        public readonly ?int $repairId,
        public readonly ?PeerSourceInterestAdmission $admission = null,
    ) {
    }

    /** Settle a known local refusal or elapsed deadline before considering another disposition. */
    public function expireIfDue(): void
    {
        if ($this->end->at !== null) {
            $this->finish(PeerRtSnapshotOutcome::SessionEnded);
        } elseif ($this->admission?->refusedAt !== null) {
            $this->finish(PeerRtSnapshotOutcome::AdmissionRefused);
        } elseif ($this->outcome === null && $this->deadlines->hasElapsed($this)) {
            $this->finish(PeerRtSnapshotOutcome::TimedOut);
        }
    }

    /**
     * An answer can still resolve the copy after the active wait has expired.
     *
     * @param PeerRtSnapshotOutcome $outcome Answer or admission disposition
     */
    public function answer(PeerRtSnapshotOutcome $outcome): void
    {
        $this->expireIfDue();
        $this->refused = $this->admission?->refusedAt !== null || $outcome === PeerRtSnapshotOutcome::ProducerRefused
            || $outcome === PeerRtSnapshotOutcome::AdmissionRefused;
        $this->finish($outcome);
    }

    /** @param PeerRtSnapshotOutcome $outcome First terminal result of the active wait */
    public function finish(PeerRtSnapshotOutcome $outcome): void
    {
        if ($this->outcome !== null) {
            return;
        }
        $refusedAt = $this->admission?->refusedAt;
        $endedAt = $this->end->at;
        if ($endedAt !== null && ($refusedAt === null || $endedAt < $refusedAt)) {
            $outcome = $endedAt >= $this->deadline ? PeerRtSnapshotOutcome::TimedOut : PeerRtSnapshotOutcome::SessionEnded;
        } elseif ($refusedAt !== null) {
            $this->refused = true;
            $outcome = $refusedAt >= $this->deadline ? PeerRtSnapshotOutcome::TimedOut : PeerRtSnapshotOutcome::AdmissionRefused;
        }
        $this->outcome = $outcome;
        $this->deadlines->remove($this);
    }
}
