<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;

/**
 * Numbers reliable peer payloads and replays outstanding writes across connections. The owner chooses
 * the delivery class of each frame. Peer link integration and wire encoding belong to HIL-2354.
 *
 * Each connection preserves order and starts replay at or before the receiver's next position.
 * Even when two connections overlap, either one can only supply the next payload or a duplicate.
 *
 * Framework-first: one master's session owns its positions, resend buffer and counts for the life of the
 * process. Only this instance reads them, and a restart starts a new session. Replicating this
 * state through Hilos::$rt would give other processes a copy they have no use for.
 */
final class PeerSession
{
    /** Maximum unacknowledged payload bytes retained across connections. */
    public const int RESEND_LIMIT_BYTES = 8 * 1024 * 1024;

    /** @var ?Closure(PeerSessionEnvelope): void Writer of the currently attached connection */
    private ?Closure $write = null;
    /** @var array<int, string> Unacknowledged payload bytes indexed by session sequence */
    private array $resend = [];
    private int $resendBytes = 0;
    private int $lastSequence = 0;
    /** All positions through this one have been handed to a writer at least once. */
    private int $writtenThrough = 0;
    private int $acknowledgedThrough = 0;
    /** Next buffered position to hand to the currently attached writer */
    private int $nextToWrite = 1;
    private int $receivedThrough = 0;
    /** Last received position reported through the currently attached writer */
    private int $lastAcknowledgementWritten = 0;
    private int $resent = 0;
    private int $duplicatesDropped = 0;
    private ?PeerSessionEndReason $endReason = null;

    /**
     * @param Closure(string): void $deliver Hands one newly accepted payload to the session's owner
     * @param Closure(PeerSessionEndReason, list<PeerSessionLeftover>): void $ended Reports the cause and outstanding payloads in sequence order
     * @param int $resendLimitBytes Maximum total payload bytes awaiting acknowledgment
     */
    public function __construct(
        private readonly Closure $deliver,
        private readonly Closure $ended,
        private readonly int $resendLimitBytes = self::RESEND_LIMIT_BYTES,
    ) {
    }

    /**
     * @param Closure(PeerSessionEnvelope): void $write Writer for the new connection
     * @param int $peerReceivedThrough Position the peer reported when establishing this connection
     * @throws PeerTransportException If the peer claims a position never handed to a writer
     * @throws InvalidArgumentException If a buffered position cannot form a numbered envelope
     */
    public function attach(Closure $write, int $peerReceivedThrough): void
    {
        if ($this->endReason !== null) {
            return;
        }
        $this->acknowledge($peerReceivedThrough);
        $this->write = $write;
        $this->lastAcknowledgementWritten = 0;
        $this->nextToWrite = $this->acknowledgedThrough + 1;
        $this->writePending();
    }

    /** Keep both directions' session positions while the connection is down. */
    public function detach(): void
    {
        $this->write = null;
    }

    /**
     * @param string $payload Bytes to retain until the peer acknowledges their position
     * @throws LogicException If the session already ended
     * @throws InvalidArgumentException If a buffered position cannot form a numbered envelope
     */
    public function send(string $payload): void
    {
        if ($this->endReason !== null) {
            throw new LogicException('Cannot send a payload after the peer session ended');
        }
        $this->resend[++$this->lastSequence] = $payload;
        $this->resendBytes += strlen($payload);
        if ($this->resendBytes > $this->resendLimitBytes) {
            $this->end(PeerSessionEndReason::ResendBufferFull);
            return;
        }
        $this->writePending();
    }

    /**
     * @param PeerSessionEnvelope $envelope Receipt and optional payload from either connection
     * @throws PeerTransportException If the receipt exceeds the written prefix or the payload skips a position
     */
    public function receive(PeerSessionEnvelope $envelope): void
    {
        if ($this->endReason !== null) {
            return;
        }
        $this->acknowledge($envelope->acknowledged);
        if ($envelope->isAcknowledgementOnly()) {
            return;
        }
        if ($envelope->sequence <= $this->receivedThrough) {
            ++$this->duplicatesDropped;
            return;
        }
        if ($envelope->sequence !== $this->receivedThrough + 1) {
            throw new PeerTransportException("Peer sequence {$envelope->sequence} skips a position after {$this->receivedThrough}");
        }
        $this->receivedThrough = $envelope->sequence;
        ($this->deliver)($envelope->payload);
    }

    /**
     * Send any receipt still due at the end of the owner's read pass.
     *
     * @throws InvalidArgumentException If the received position cannot form an acknowledgment
     */
    public function flushAcknowledgement(): void
    {
        if ($this->write !== null && $this->receivedThrough > $this->lastAcknowledgementWritten) {
            $this->lastAcknowledgementWritten = $this->receivedThrough;
            ($this->write)(PeerSessionEnvelope::acknowledgement($this->receivedThrough));
        }
    }

    /** @return int Last position accepted into this session, including during a delivery that threw */
    public function receivedThrough(): int
    {
        return $this->receivedThrough;
    }

    /** @return ?PeerSessionEndReason Cause of termination, or null while the session accepts payloads */
    public function endReason(): ?PeerSessionEndReason
    {
        return $this->endReason;
    }

    /** @return PeerSessionCounters Snapshot of this session's frame counts across all its connections */
    public function counters(): PeerSessionCounters
    {
        return new PeerSessionCounters($this->lastSequence, $this->acknowledgedThrough, $this->resent, $this->duplicatesDropped);
    }

    /** @param PeerSessionEndReason $reason Cause to report with the outstanding payloads */
    private function end(PeerSessionEndReason $reason): void
    {
        $this->endReason = $reason;
        $this->write = null;
        $leftover = [];
        foreach ($this->resend as $sequence => $payload) {
            $leftover[] = new PeerSessionLeftover($sequence, $payload, $sequence <= $this->writtenThrough);
        }
        $this->resend = [];
        $this->resendBytes = 0;
        ($this->ended)($reason, $leftover);
    }

    /**
     * @param int $position Last position received by the peer
     * @throws PeerTransportException If the peer acknowledges an unwritten position
     */
    private function acknowledge(int $position): void
    {
        if ($position > $this->writtenThrough) {
            throw new PeerTransportException("Peer acknowledged {$position} after highest written position {$this->writtenThrough}");
        }
        while ($this->acknowledgedThrough < $position) {
            ++$this->acknowledgedThrough;
            $this->resendBytes -= strlen($this->resend[$this->acknowledgedThrough]);
            unset($this->resend[$this->acknowledgedThrough]);
        }
        $this->nextToWrite = max($this->nextToWrite, $this->acknowledgedThrough + 1);
    }

    /** @throws InvalidArgumentException If a buffered position cannot form a numbered envelope */
    private function writePending(): void
    {
        while ($this->write !== null && $this->nextToWrite <= $this->lastSequence) {
            $sequence = $this->nextToWrite++;
            $envelope = PeerSessionEnvelope::numbered($sequence, $this->receivedThrough, $this->resend[$sequence]);
            if ($sequence <= $this->writtenThrough) {
                ++$this->resent;
            } else {
                $this->writtenThrough = $sequence;
            }
            $this->lastAcknowledgementWritten = $envelope->acknowledged;
            ($this->write)($envelope);
        }
    }
}
