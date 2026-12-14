<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Throwable;

/** Local authority to return one lost attempt to a remote socket owner. */
final class PendingPageRecoverySource extends SignalSource
{
    private bool $deferred = false;

    private ?string $peer = null;

    private bool $pendingPeerOutcome = false;

    private bool $waitingForWriter = false;

    /**
     * @param PendingPageIndex $pages Original ledger
     * @param int $sourceId Exact selected address of the lost attempt
     * @param Closure(PendingPageDelivery): void $settle Releases the exact attempt and its local hold
     * @param Closure(SignalDispatch): Generator<int, void> $resume Same effect if recaptured during addressed lookup
     * @param ?Closure(?Closure, ?string): void $continueAfterWrite Wakes other returns and a delayed cohort
     * @param ?SignalSourceInterface $originalSource Sender of an ordinary completion
     * @param ?Closure(): void $afterWrite Finishes the serving registration after its common control
     * @param ?string $completedMirrorGeneration Actual execution of an ordinary FULL on the original IPC
     */
    public function __construct(
        private readonly PendingPageIndex $pages,
        private readonly int $sourceId,
        private readonly Closure $settle,
        private readonly Closure $resume,
        private readonly ?Closure $continueAfterWrite = null,
        ?SignalSourceInterface $originalSource = null,
        private readonly ?Closure $afterWrite = null,
        private readonly ?string $completedMirrorGeneration = null,
    ) {
        parent::__construct($originalSource?->getSource() ?? self::DAEMON, $originalSource?->getType(), $originalSource?->getIndex());
    }

    /** @return bool Whether the original address can be returned through the transport now */
    public function isCurrent(): bool
    {
        $pending = $this->pages->candidate($this->sourceId);
        if ($pending === null || $this->deferred || $pending->pageAdmission?->session->session->endReason() !== null) {
            return false;
        }
        $boundary = $this->pages->blockingNodeAddress($pending->nodeId, $this->sourceId);
        if ($boundary !== null) {
            $this->deferred = true;
            $this->pages->deferRecoveryEffect($boundary, $pending->acceptKey, $pending->page, $this->resume);
            return false;
        }

        return true;
    }

    /** @return ?PeerPageAdmission Socket admission held by the exact serving attempt */
    public function pageAdmission(): ?PeerPageAdmission
    {
        return $this->pages->candidate($this->sourceId)?->pageAdmission;
    }

    /** @return ?string Generation proven by the successful FULL on its original execution */
    public function pageMirrorGeneration(): ?string
    {
        return $this->pageAdmission() === null ? null : $this->completedMirrorGeneration;
    }

    /** @param string $nodeId Original socket owner's peer route */
    public function notePeer(string $nodeId): void
    {
        $this->peer = $nodeId;
    }

    /**
     * @return ?PeerFrameReply Exact application outcome while the frame is held by the session
     * @throws Throwable When the abandoned hold fails to dispose on handoff
     */
    public function peerReply(): ?PeerFrameReply
    {
        if (!$this->pages->claimPageOutcome($this->sourceId, $this)) {
            return null;
        }
        $this->pendingPeerOutcome = true;
        return new PeerFrameReply(PeerClientSignalDTO::MESSAGE_TYPE, $this->peerRefused(...), function (): void {
            $this->pendingPeerOutcome = false;
            $this->pages->releasePageOutcome($this->sourceId, $this);
            try {
                $this->complete();
                $this->afterWrite?->__invoke();
            } finally {
                $this->continueAfterWrite?->__invoke($this->waitingForWriter ? $this->resume : null, $this->peer);
            }
        });
    }

    /** @return bool Whether a writer or future route fact still owns the effect */
    public function isDeferred(): bool
    {
        return $this->deferred || $this->pendingPeerOutcome;
    }

    /** Remembers that handing the frame to a writer must resume the remaining cohort. */
    public function finishPeerAdmission(): void
    {
        $this->waitingForWriter = $this->pendingPeerOutcome;
    }

    /** Restores the same effect after an unwritten position. */
    private function peerRefused(): void
    {
        $this->pages->releasePageOutcome($this->sourceId, $this);
        $this->pendingPeerOutcome = false;
        $this->finishDispatch();
    }

    /** Retains the exact phase when this pass reached neither a socket nor an outstanding send. */
    public function finishDispatch(): void
    {
        if ($this->isDeferred() || !$this->isCurrent()) {
            return;
        }
        $pending = $this->pages->candidate($this->sourceId);
        $this->deferred = true;
        $this->pages->deferPeerRecoveryEffect(
            $this->peer, $pending->acceptKey, $pending->page, $this->resume, trackedSession: $pending->pageAdmission?->session,
        );
    }

    /**
     * Releases only this address when its return has been admitted.
     *
     * @throws Throwable When an abandoned hold fails to dispose
     */
    public function complete(): void
    {
        $pending = $this->pages->candidate($this->sourceId);
        if ($pending !== null) {
            ($this->settle)($pending);
        }
    }
}
