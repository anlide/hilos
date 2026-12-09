<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Throwable;
use Random\RandomException;

/**
 * Numbers reliable peer payloads and replays outstanding writes across connections. The owner chooses
 * which control frames ride the session. Its link writes numbered payloads and receipts.
 *
 * Each connection preserves order and starts replay at or before the receiver's next position.
 * Even when two connections overlap, either one can only supply the next payload or a duplicate.
 *
 * Framework-first: the master's session owns both the resend prefix and the payloads waiting behind it.
 * Both survive a change of writer and expire with this session. No other process reads these bytes through Hilos::$rt.
 */
final class PeerSession
{
    /** Maximum payload bytes admitted for transmission and replay until acknowledged. */
    public const int RESEND_LIMIT_BYTES = 64 * 1024 * 1024;

    /** Waiting payloads may occupy at most one additional resend window. */
    private const int WAITING_LIMIT_BYTES = self::RESEND_LIMIT_BYTES;

    /** @var ?Closure(PeerSessionEnvelope): void Writer of the currently attached connection */
    private ?Closure $write = null;
    /** @var ?Closure(self, int, int, int, bool, ?PeerPayloadSpan): void Reserves a consecutive range in this writer's FIFO */
    private ?Closure $offer = null;
    /** Exact unacknowledged suffix, indexed by position and cumulative payload bytes. */
    private ?PeerPayloadSpan $outstanding = null;
    private int $admittedThrough = 0;
    private int $resendBytes = 0;
    private int $waitingBytes = 0;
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
    /** Only the accepted prefix can still be handed to its current writer before overflow notification. */
    private bool $overflowing = false;
    private bool $retired = false;

    /**
     * @param Closure(string): void $deliver Hands one newly accepted payload to the session's owner
     * @param Closure(PeerSessionEndReason, PeerSessionRemainder): void $ended Reports the cause and outstanding payloads in sequence order
     * @param int $resendLimitBytes Maximum admitted payload bytes, also the upper bound on waiting payload bytes
     * @param PeerCleanup $cleanup Owner of retired payload blocks
     * @param ?Closure(): void $onReceipt Cues exact-session work when the acknowledged prefix advances
     */
    public function __construct(
        private readonly Closure $deliver,
        private readonly Closure $ended,
        private readonly int $resendLimitBytes = self::RESEND_LIMIT_BYTES,
        private readonly PeerCleanup $cleanup = new PeerCleanup(),
        private readonly ?Closure $onReceipt = null,
    ) {
    }

    /**
     * The owner may have frames of its own to send again on the new connection, outside this session's numbering,
     * each of which first went out at a known place among the positions ({@see self::admittedThrough()}). Given
     * those places, the replay is offered in runs with the owner's frames between them, so the new connection
     * carries both rows in the order the old one did: every position through a frame's mark ahead of the frame,
     * every later position behind it. A frame whose mark the peer already acknowledged goes ahead of the whole
     * replay, and one marked at the last admitted position behind it.
     *
     * @param Closure(PeerSessionEnvelope): void $write Writer for the new connection
     * @param int $peerReceivedThrough Position the peer reported when establishing this connection
     * @param Closure(self, int, int, int, bool, ?PeerPayloadSpan): void $offer Reserves positions and bytes, with pacing and the optional packed turn
     * @param list<int> $marks Mark of each frame the owner sends again, in the order it wrote them: never descending
     * @param ?Closure(int): void $interleave Writes the owner's frame at the given index of $marks to the new
     *     connection, in its place among the runs offered; required with marks
     * @return bool Whether this writer still owns the session after its offer
     * @throws PeerTransportException If the peer claims a position never handed to a writer
     * @throws InvalidArgumentException If a buffered position cannot form a numbered envelope
     */
    public function attach(Closure $write, int $peerReceivedThrough, Closure $offer, array $marks = [], ?Closure $interleave = null): bool
    {
        if ($this->retired || $this->endReason !== null || $this->overflowing) {
            return false;
        }
        $this->acknowledge($peerReceivedThrough);
        $this->write = $write;
        $this->offer = $offer;
        $this->lastAcknowledgementWritten = 0;
        $this->nextToWrite = $this->acknowledgedThrough + 1;
        $first = $this->nextToWrite;
        $offered = 0;
        foreach ($marks as $index => $mark) {
            $last = min($mark, $this->admittedThrough);
            if ($last >= $first) {
                $through = $this->outstanding->prefixBytes($last - $this->acknowledgedThrough);
                $offer($this, $first, $last, $through - $offered, true, null);
                if ($this->write !== $write) {
                    // The offer ended the session or handed it to another writer: the rest is no longer this one's.
                    return false;
                }
                $offered = $through;
                $first = $last + 1;
            }
            $interleave($index);
        }
        if ($this->write === $write && $first <= $this->admittedThrough) {
            $offer($this, $first, $this->admittedThrough, $this->resendBytes - $offered, true, null);
        }
        return $this->write === $write;
    }

    /** The master has stopped. Surrender its physical window without reporting a peer end on the wire. */
    public function retire(): void
    {
        $this->detach();
        if ($this->overflowing && $this->endReason === null) {
            // sendSpan owns the already decided end and its remainder until the offer returns.
            return;
        }
        $this->retired = true;
        $span = $this->outstanding;
        $this->outstanding = null;
        $this->resendBytes = 0;
        $this->waitingBytes = 0;
        $this->cleanup->retire($span);
    }

    /** Keep both directions' session positions while the connection is down. */
    public function detach(): void
    {
        $this->write = null;
        $this->offer = null;
    }

    /**
     * @param int $bytes Size of one optional control payload
     * @return bool Whether it fits before the overflow position
     */
    public function canRetainPayload(int $bytes): bool
    {
        if ($this->retired || $this->endReason !== null || $this->overflowing) {
            return false;
        }
        return $bytes <= min(self::WAITING_LIMIT_BYTES, $this->resendLimitBytes) - $this->waitingBytes
            || ($this->admittedThrough === $this->lastSequence && $bytes <= $this->resendLimitBytes - $this->resendBytes);
    }

    /**
     * @param string $payload Bytes to retain until the peer acknowledges their position
     * @param string|PeerFrameReply|null $slot Packed type or compact reply of the peer DTO
     * @return PeerSendAdmission Disposition of this position
     * @throws LogicException If the session already ended
     * @throws InvalidArgumentException If a buffered position cannot form a numbered envelope
     */
    public function send(string $payload, string|PeerFrameReply|null $slot = null): PeerSendAdmission
    {
        return $this->sendSpan(PeerPayloadSpan::single($payload, $slot));
    }

    /**
     * A span the session has no room for - behind a full resend window, past the room for the payloads waiting
     * behind it - ends the session with {@see PeerSessionEndReason::ResendBufferFull} inside this call, once the
     * writer was offered what did fit: the payload at the boundary is retained for its outcome, and the rest is
     * refused. The sender did not end the session by intent, and the end is reported to the owner on the sender's
     * stack all the same ({@see self::end()}). Both callbacks keep their own exception contracts.
     * If both fail, the offer's exception reaches the caller unless the end raised a {@see RandomException}.
     *
     * @param PeerPayloadSpan $span Validated consecutive payloads of one ordered turn
     * @param ?Closure(int, int, int, ?int): void $reserve Writer reserving interleaved lines at the exact admission boundary
     * @param ?PeerCleanup $packedBy Owner that already charged freshly packed input against retired capacity
     * @param int $indexedBytes Input borrowed from a prepared index and first admitted here
     * @return PeerSendAdmission Disposition of the last payload in this turn
     * @throws LogicException If the session already ended
     * @throws InvalidArgumentException If an admitted position cannot form an envelope
     */
    public function sendSpan(PeerPayloadSpan $span, ?Closure $reserve = null, ?PeerCleanup $packedBy = null, int $indexedBytes = 0): PeerSendAdmission
    {
        if ($this->retired || $this->endReason !== null || $this->overflowing) {
            throw new LogicException('Cannot send a payload after the peer session ended');
        }
        if ($packedBy !== $this->cleanup || $this->resendLimitBytes !== self::RESEND_LIMIT_BYTES) {
            $this->cleanup->reuse($span->bytes, $this->resendLimitBytes);
        } elseif ($indexedBytes > 0) {
            $this->cleanup->reuse($indexedBytes, $this->resendLimitBytes);
        }
        $first = $this->lastSequence + 1;
        $fit = $this->admittedThrough === $this->lastSequence ? $span->fitting($this->resendLimitBytes - $this->resendBytes) : 0;
        $admitted = $span->prefixBytes($fit);
        $capacity = min(self::WAITING_LIMIT_BYTES, $this->resendLimitBytes) - $this->waitingBytes + $admitted;
        $overflow = $span->bytes > $capacity;
        $admission = PeerSendAdmission::Accepted;
        if ($overflow) {
            [$span, $unused] = $span->split($span->fitting($capacity) + 1);
            $admission = $unused === null ? PeerSendAdmission::RetainedOnOverflow : PeerSendAdmission::Refused;
            $this->cleanup->retire($unused);
        }
        $this->outstanding = PeerPayloadSpan::join($this->outstanding, $span);
        $this->lastSequence += $span->frames;
        $this->admittedThrough += $fit;
        $this->resendBytes += $admitted;
        $this->waitingBytes += $span->bytes - $admitted;
        $this->overflowing = $overflow;
        $failure = null;
        try {
            if ($reserve !== null) {
                $reserve($first, $fit, $admitted, $overflow ? $span->frames - 1 : null);
            } else {
                $this->offerThrough($first, $admitted, false, $span);
            }
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        if ($overflow) {
            try {
                $this->end(PeerSessionEndReason::ResendBufferFull);
            } catch (Throwable $endFailure) {
                if ($failure === null || $endFailure instanceof RandomException) {
                    $failure = $endFailure;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        return $admission;
    }

    /**
     * @param PeerSessionEnvelope $envelope Receipt and optional payload from either connection
     * @throws PeerTransportException If the receipt exceeds the written prefix or the payload skips a position
     * @throws InvalidArgumentException If a newly admitted position cannot form a numbered envelope
     */
    public function receive(PeerSessionEnvelope $envelope): void
    {
        if ($this->retired || $this->endReason !== null || $this->overflowing) {
            return;
        }
        if ($envelope->sequence !== null && $envelope->sequence > $this->receivedThrough + 1) {
            throw new PeerTransportException("Peer sequence {$envelope->sequence} skips a position after {$this->receivedThrough}");
        }
        $first = $this->admittedThrough + 1;
        $previousReceipt = $this->acknowledgedThrough;
        $admittedBytes = $this->acknowledge($envelope->acknowledged);
        $accept = $envelope->sequence === $this->receivedThrough + 1;
        if ($accept) {
            $this->receivedThrough = $envelope->sequence;
        } elseif (!$envelope->isAcknowledgementOnly()) {
            ++$this->duplicatesDropped;
        }
        $this->offerThrough($first, $admittedBytes, true);
        if ($this->acknowledgedThrough > $previousReceipt) {
            ($this->onReceipt)?->__invoke();
        }
        if ($accept) {
            ($this->deliver)($envelope->payload);
        }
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

    /** @return int Highest position ever handed to a link, including its pending FIFO */
    public function writtenThrough(): int
    {
        return $this->writtenThrough;
    }

    /**
     * @return int Last position admitted for transmission. While a writer is attached, every position through this
     *     one already has its place in that writer's FIFO - taken by it or reserved as a range it takes later - so a
     *     line the owner queues there now goes out behind all of them and ahead of every later position
     */
    public function admittedThrough(): int
    {
        return $this->admittedThrough;
    }

    /**
     * @param int $position Position assigned by this session
     * @return bool Whether the other node accepted the position into its session
     */
    public function hasReceipt(int $position): bool
    {
        return $this->acknowledgedThrough >= $position;
    }

    /** @return int Position the next single payload would acquire */
    public function nextPosition(): int
    {
        return $this->lastSequence + 1;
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

    /**
     * Report the first cause and the unacknowledged payloads to the owner once. The report runs on the stack of
     * whoever ended the session - a sender's own, when {@see self::sendSpan()} ends it on overflow - and what it
     * raises reaches that caller: the owner keeps out of the report whatever is not the ender's to run or to
     * answer for.
     * The owner ends it with {@see PeerSessionEndReason::Silence} when no connection of the node has been heard for the
     * link timeout, and with {@see PeerSessionEndReason::Left} when the node announced its own departure.
     * HIL-2383 handles overflow of frames held while waiting for their mark.
     *
     * @param PeerSessionEndReason $reason Cause to report with the outstanding payloads
     */
    public function end(PeerSessionEndReason $reason): void
    {
        if ($this->retired || $this->endReason !== null) {
            return;
        }
        $this->endReason = $this->overflowing ? PeerSessionEndReason::ResendBufferFull : $reason;
        $this->write = null;
        $this->offer = null;
        $leftover = new PeerSessionRemainder(
            $this->acknowledgedThrough, $this->writtenThrough, $this->lastSequence, $this->outstanding, $this->cleanup,
        );
        $this->outstanding = null;
        $this->resendBytes = 0;
        $this->waitingBytes = 0;
        ($this->ended)($this->endReason, $leftover);
    }

    /**
     * @param int $position Last position received by the peer
     * @return int Newly admitted payload bytes
     * @throws PeerTransportException If the peer acknowledges an unwritten position
     */
    private function acknowledge(int $position): int
    {
        if ($position > $this->writtenThrough) {
            throw new PeerTransportException("Peer acknowledged {$position} after highest written position {$this->writtenThrough}");
        }
        if ($position <= $this->acknowledgedThrough) {
            return 0;
        }
        [$confirmed, $this->outstanding] = $this->outstanding->split($position - $this->acknowledgedThrough);
        $this->acknowledgedThrough = $position;
        $this->nextToWrite = max($this->nextToWrite, $position + 1);
        $previous = $this->resendBytes - $confirmed->bytes;
        $this->cleanup->retire($confirmed);
        $fit = $this->outstanding?->fitting($this->resendLimitBytes) ?? 0;
        $this->admittedThrough = $position + $fit;
        $this->resendBytes = $this->outstanding?->prefixBytes($fit) ?? 0;
        $this->waitingBytes = ($this->outstanding?->bytes ?? 0) - $this->resendBytes;
        return $this->resendBytes - $previous;
    }

    /**
     * @param int $first First position newly eligible on this writer
     * @param int $bytes Payload bytes of the newly eligible range
     * @param bool $paced Whether a handshake or receipt released this range together
     * @param ?PeerPayloadSpan $span Packed turn for classifying ordinary output at admission
     */
    private function offerThrough(int $first, int $bytes, bool $paced, ?PeerPayloadSpan $span = null): void
    {
        if ($this->offer !== null && $first <= $this->admittedThrough) {
            ($this->offer)($this, $first, $this->admittedThrough, $bytes, $paced, $span);
        }
    }

    /**
     * @param int $through End of the FIFO range the current writer is ready to take
     * @param int $acknowledged Reverse receipt reserved with this range
     * @return ?PeerSessionEnvelope Next handoff, or null when the range was exhausted or acknowledged on another reader
     * @throws InvalidArgumentException If a retained position cannot form an envelope
     */
    public function takeNext(int $through, int $acknowledged): ?PeerSessionEnvelope
    {
        if ($this->write === null || $this->nextToWrite > min($through, $this->admittedThrough)) {
            return null;
        }
        $sequence = $this->nextToWrite;
        $payload = $this->outstanding->payload($sequence - $this->acknowledgedThrough - 1, $reply);
        $envelope = PeerSessionEnvelope::numbered($sequence, $acknowledged, $payload);
        ++$this->nextToWrite;
        $this->lastAcknowledgementWritten = max($this->lastAcknowledgementWritten, $acknowledged);
        if ($sequence <= $this->writtenThrough) {
            ++$this->resent;
        } else {
            $this->writtenThrough = $sequence;
            $reply?->reportOffered();
        }
        return $envelope;
    }
}
