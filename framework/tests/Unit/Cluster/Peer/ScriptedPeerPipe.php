<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Peer\PeerLink;
use InvalidArgumentException;

/** A duplex peer connection whose writes and cuts are driven by the test. */
final class ScriptedPeerPipe
{
    public const int DEFAULT_CAPACITY_BYTES = 65536;

    /** @var ?Closure(string): void Network journal observing the loss of a local end */
    public ?Closure $onVanish = null;

    private readonly ScriptedPeerTransport $dialer;
    private readonly ScriptedPeerTransport $acceptor;
    private bool $cut = false;
    /** @var list<Closure(): void> Observers in registration order */
    private array $cutObservers = [];

    /**
     * @param string $dialerNodeId Node opening the connection
     * @param string $acceptorNodeId Node accepting the connection
     * @param int $capacityBytes Unread byte allowance per direction
     * @param bool $delayDialerTls Whether the dialer waits for manual TLS completion
     * @param bool $delayAcceptorTls Whether the acceptor waits for manual TLS completion
     */
    public function __construct(
        private readonly string $dialerNodeId,
        private readonly string $acceptorNodeId,
        int $capacityBytes = self::DEFAULT_CAPACITY_BYTES,
        bool $delayDialerTls = false,
        bool $delayAcceptorTls = false,
    ) {
        if ($dialerNodeId === $acceptorNodeId) {
            throw new InvalidArgumentException('The two pipe ends need distinct node IDs');
        }
        if ($capacityBytes < 0) {
            throw new InvalidArgumentException('Pipe capacity cannot be negative');
        }
        $this->dialer = new ScriptedPeerTransport($this, $dialerNodeId, $acceptorNodeId, $capacityBytes, $delayDialerTls);
        $this->acceptor = new ScriptedPeerTransport($this, $acceptorNodeId, $dialerNodeId, $capacityBytes, $delayAcceptorTls);
    }

    /** @return ScriptedPeerTransport Dialer's handle for both socket and transport */
    public function dialerEnd(): ScriptedPeerTransport
    {
        return $this->dialer;
    }

    /** @return ScriptedPeerTransport Acceptor's handle for both socket and transport */
    public function acceptorEnd(): ScriptedPeerTransport
    {
        return $this->acceptor;
    }

    /**
     * @param PeerLink $writer Link on this pipe whose write portions to advance
     * @return list<string> All complete frames read from the writer, including earlier portions
     */
    public function drainWriter(PeerLink $writer): array
    {
        $reader = $writer->getSocket() === $this->dialer ? $this->acceptor : $this->dialer;
        while ($writer->hasPendingWrite()) {
            $writer->write();
            if ($reader->read(self::DEFAULT_CAPACITY_BYTES) === '') {
                break;
            }
        }
        return $reader->deliveredFrames;
    }

    /** @param string $fromNodeId Sender whose subsequent writes stay in flight */
    public function hold(string $fromNodeId): void
    {
        $this->receiverFor($fromNodeId)->holdIncoming();
    }

    /** @param string $fromNodeId Sender whose held bytes become readable */
    public function release(string $fromNodeId): void
    {
        $this->receiverFor($fromNodeId)->releaseIncoming();
    }

    /**
     * A line of a given type is taken ahead of the older ones, as the writer of a busy link lets unguaranteed
     * output go ahead of numbered control, so only such a type may be named. The writer makes an exception that
     * this method does not: the answer to a poll or a vote request waits for the voter record published before
     * it. A test that takes the answer first chooses an order harsher than a link ever gives.
     *
     * @param string $fromNodeId Sender whose held line becomes readable while the others stay in flight
     * @param ?string $frameType Wire type of the line to take ahead of the older ones, or null for the oldest
     * @return ?string That line without its LF, or null when no such line is held
     */
    public function releaseFrame(string $fromNodeId, ?string $frameType = null): ?string
    {
        return $this->receiverFor($fromNodeId)->releaseIncomingFrame($frameType);
    }

    /**
     * @param string $fromNodeId Sender whose frames to count
     * @param int $frames Absolute frame number, including handshake frames
     */
    public function cutAfter(string $fromNodeId, int $frames): void
    {
        $this->receiverFor($fromNodeId)->cutAfterFrame($frames);
    }

    /**
     * @param string $fromNodeId Sender whose frames to inspect
     * @param string $frameType Wire type of the frame that triggers the cut
     */
    public function cutAfterFirst(string $fromNodeId, string $frameType): void
    {
        $this->receiverFor($fromNodeId)->cutOnFrameType($frameType);
    }

    /** @param string $nodeId End that disappears while its peer can still drain readable bytes */
    public function vanish(string $nodeId): void
    {
        $end = $this->endFor($nodeId);
        if ($end->vanished) {
            return;
        }
        $end->vanish();
        $this->receiverFor($nodeId)->discardHeld();
        $this->onVanish?->__invoke($nodeId);
    }

    /** Both readers may drain the bytes that reached them before the cut. */
    public function cut(): void
    {
        if ($this->cut) {
            return;
        }
        $this->cut = true;
        $this->dialer->discardHeld();
        $this->acceptor->discardHeld();
        foreach ($this->cutObservers as $observer) {
            $observer();
        }
        $this->cutObservers = [];
    }

    /**
     * @internal Orders the network's cut and link-drop entries.
     * @param Closure(): void $observer Runs once the pipe is cut, immediately if it already was
     */
    public function afterCut(Closure $observer): void
    {
        if ($this->cut) {
            $observer();
        } else {
            $this->cutObservers[] = $observer;
        }
    }

    /** @return bool Whether the connection has stopped accepting bytes */
    public function isCut(): bool
    {
        return $this->cut;
    }

    /**
     * @param string $fromNodeId Sender of the frames
     * @return list<string> Frames whose terminating LF was read, without the LF
     */
    public function deliveredFrames(string $fromNodeId): array
    {
        return $this->receiverFor($fromNodeId)->deliveredFrames;
    }

    /** @return int Bytes admitted into either direction plus bytes actually read back */
    public function movedBytes(): int
    {
        return $this->dialer->movedBytes + $this->acceptor->movedBytes;
    }

    /**
     * @param string $nodeId Owner of the local handle
     * @return ScriptedPeerTransport End attached to that node
     */
    public function endFor(string $nodeId): ScriptedPeerTransport
    {
        return $this->receiverFor($nodeId) === $this->acceptor ? $this->dialer : $this->acceptor;
    }

    /**
     * @internal Routes transport writes and the test's controls to the same incoming stream.
     * @param string $fromNodeId Sender of the bytes
     * @return ScriptedPeerTransport End that receives the bytes
     */
    public function receiverFor(string $fromNodeId): ScriptedPeerTransport
    {
        return match ($fromNodeId) {
            $this->dialerNodeId => $this->acceptor,
            $this->acceptorNodeId => $this->dialer,
            default => throw new InvalidArgumentException("Unknown pipe sender '{$fromNodeId}'"),
        };
    }
}
