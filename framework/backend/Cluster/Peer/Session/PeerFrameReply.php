<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Cluster\Exception\ClusterException;
use Random\RandomException;
use Hilos\Utils\Logger;
use Throwable;
use WeakReference;

/** An existing waiter's refusal, captured without the request payload. */
final class PeerFrameReply
{
    private ?Closure $afterUnwritten = null;

    /**
     * @param string $frameType Packed DTO type of the position that owns this reply
     * @param Closure(string, ?string): void $refuse Answers for the destination and the leader known at session end
     * @param ?Closure(): void $offered Settles the application phase on the first handoff to a writer
     * @param ?WeakReference<PeerNodeSession> $uploadOrigin Original return session for a relayed file action
     * @param ?WeakReference<PeerNodeSession> $actionOrigin Original return session for a relayed ordinary action
     */
    public function __construct(
        public readonly string $frameType,
        private ?Closure $refuse,
        private ?Closure $offered = null,
        private readonly ?WeakReference $uploadOrigin = null,
        private readonly ?WeakReference $actionOrigin = null,
    ) {
    }

    /** @param PeerNodeSession $destination Session that will either hand the file action to its writer or prove its refusal */
    public function relayingUploadTo(PeerNodeSession $destination): void
    {
        if ($this->refuse !== null) {
            $this->uploadOrigin?->get()?->trackUploadRefusal($this->refuse, $destination);
        }
    }

    /** @param PeerNodeSession $destination Session that owns the ordinary action until its writer first takes it */
    public function relayingActionTo(PeerNodeSession $destination): void
    {
        if ($this->refuse !== null) {
            $this->actionOrigin?->get()?->trackActionRefusal($this->refuse, $destination);
        }
    }

    /** @param Closure(): void $wake Route fact that may have arrived before the application returned the phase */
    public function afterUnwritten(Closure $wake): void
    {
        $this->afterUnwritten = $wake;
    }

    /** Runs only when the session first hands this position to its writer. */
    public function reportOffered(): void
    {
        $offered = $this->offered;
        $this->offered = null;
        $this->refuse = null;
        $this->afterUnwritten = null;
        try {
            $offered?->__invoke();
        } catch (Throwable $failure) {
            Logger::warning("Peer frame handoff failed for {$this->frameType}: {$failure->getMessage()}");
        }
    }

    /**
     * @param string $nodeId Original destination
     * @param ?string $leaderId Leader at session end
     * @throws RandomException When cleanup during the upload refusal cannot obtain entropy
     */
    public function reportUnwritten(string $nodeId, ?string $leaderId): void
    {
        $refuse = $this->refuse;
        $wake = $this->afterUnwritten;
        $this->offered = null;
        $this->refuse = null;
        $this->afterUnwritten = null;
        try {
            $refuse?->__invoke($nodeId, $leaderId);
            $wake?->__invoke();
        } catch (Throwable $failure) {
            $cause = $failure instanceof ClusterException ? $failure->getPrevious() : $failure;
            if ($this->uploadOrigin !== null && $cause instanceof RandomException) {
                throw $cause;
            }
            Logger::warning("Peer frame refusal failed for {$nodeId}: {$failure->getMessage()}");
        }
    }
}
