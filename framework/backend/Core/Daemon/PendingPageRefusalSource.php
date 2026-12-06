<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Core\Router\SignalSource;
use Hilos\Utils\Logger;

/** Selected address of an undelivered page attempt until its refusal takes effect. */
final class PendingPageRefusalSource extends SignalSource
{
    private bool $started = false;

    private bool $claimed = true;

    private ?string $peer = null;

    private bool $pendingPeerOutcome = false;

    private ?Closure $afterError = null;

    /**
     * @param PendingPageIndex $pages Original master's ledger
     * @param int $sourceId Exact selected address of the unwritten request
     * @param string $acceptKey Original socket
     * @param PageDeliveryRefusal $refusal Effect still owed when another freeze starts during lookup
     * @param string $reason Original reason for the subscription refusal journal
     */
    public function __construct(
        private readonly PendingPageIndex $pages,
        private readonly int $sourceId,
        private readonly string $acceptKey,
        public readonly PageDeliveryRefusal $refusal,
        private readonly string $reason,
    ) {
        parent::__construct(self::DAEMON);
    }

    /**
     * @return bool Whether this refusal can still act on the original token
     */
    public function isCurrent(): bool
    {
        if (!$this->claimed || !$this->pages->ownsNodeRefusal($this->sourceId, $this)) {
            return false;
        }
        $pending = $this->pages->candidate($this->sourceId);
        if ($pending === null) {
            return false;
        }
        if ($this->pages->holdsNodeRecovery($pending)) {
            $this->returnToLedger();
            return false;
        }
        return true;
    }

    /**
     * @return ?self A fresh claim for a later source fact, absent while a dispatch owns the refusal
     */
    public function claim(): ?self
    {
        if ($this->claimed) {
            return null;
        }
        $claim = clone $this;
        $claim->claimed = true;
        return $claim;
    }

    /** @param string $nodeId Peer on whose route this claim is attempting admission */
    public function notePeer(string $nodeId): void
    {
        $this->peer = $nodeId;
    }

    /** @param Closure(): void $complete Queues completion only after the refusal's error has reached its writer */
    public function afterError(Closure $complete): void
    {
        $this->afterError = $complete;
    }

    /**
     * @param bool $completion Whether the peer frame owns completion
     * @return PeerFrameReply The phase transferred to the original peer session
     */
    public function peerReply(bool $completion): PeerFrameReply
    {
        $this->pendingPeerOutcome = true;
        return new PeerFrameReply(PeerClientSignalDTO::MESSAGE_TYPE, function (): void {
            $this->pendingPeerOutcome = false;
            $this->returnToLedger();
        }, function () use ($completion): void {
            $this->pendingPeerOutcome = false;
            if ($completion) {
                $this->complete();
            } else {
                $this->admitError();
            }
        });
    }

    /** Returns the outcome while invalidating every envelope in its previous claim. */
    public function returnToLedger(): void
    {
        if ($this->claimed && $this->pages->ownsNodeRefusal($this->sourceId, $this)) {
            $refusal = clone $this;
            $refusal->claimed = false;
            $refusal->pendingPeerOutcome = false;
            $refusal->afterError = null;
            $this->afterError = null;
            $this->pages->restoreNodeRefusal($this->sourceId, $this, $refusal, $this->peer);
        }
    }

    /** Records a subscription error admitted by the physical socket or peer. */
    public function admitError(): void
    {
        if (!$this->pages->ownsNodeRefusal($this->sourceId, $this) || $this->started) {
            return;
        }
        if (!$this->refusal->update) {
            Logger::warning("Page subscription to '{$this->refusal->page}' refused for '{$this->acceptKey}': {$this->reason}");
        }
        $this->started = true;
        $pending = $this->pages->candidate($this->sourceId);
        if ($pending?->handoff) {
            $pending->awaitsRecovery = true;
            $this->pages->finishNodeHandoffRefusal($this->sourceId);
        }
        $afterError = $this->afterError;
        $this->afterError = null;
        $afterError?->__invoke();
    }

    /** @return bool Whether only completion remains after the error was admitted */
    public function needsOnlyCompletion(): bool
    {
        return $this->started;
    }

    /** @param bool $completion Whether the finished dispatch was the completion envelope */
    public function finishDispatch(bool $completion): void
    {
        if (!$this->pendingPeerOutcome && ($completion || !$this->started)) {
            $this->returnToLedger();
        }
    }

    /** Retires this address after the transport has decided its completion. */
    public function complete(): void
    {
        if (!$this->pages->ownsNodeRefusal($this->sourceId, $this)) {
            return;
        }
        $pending = $this->pages->candidate($this->sourceId);
        if ($pending !== null) {
            $this->pages->remove($pending->acceptKey, $pending->deliveryId);
        }
    }
}
