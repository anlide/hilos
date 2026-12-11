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
use WeakReference;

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
    /** Default resend window in bytes; the per-node ceiling comes from CLUSTER_SESSION_RESEND_WINDOW_BYTES. */
    public const int RESEND_LIMIT_BYTES = 64 * 1024 * 1024;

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
    /** @var array<string, int> Latest unacknowledged numbered predecessor in each control group */
    private array $orderTails = [];
    /** @var array<int, array<string, true>> Tails in sequence order for bounded receipt cleanup */
    private array $orderPositions = [];
    private bool $orderCleanupScheduled = false;

    /** All positions through this one have been handed to a writer at least once. */
    private int $writtenThrough = 0;
    private int $acknowledgedThrough = 0;
    /** Next buffered position to hand to the currently attached writer */
    private int $nextToWrite = 1;
    private int $receivedThrough = 0;
    /** Next incoming position being admitted, still invisible to receipts and handshakes. */
    private ?int $receivingSequence = null;
    /** Last received position reported through the currently attached writer */
    private int $lastAcknowledgementWritten = 0;
    private int $resent = 0;
    private int $duplicatesDropped = 0;
    private ?PeerSessionEndReason $endReason = null;
    /** Only the accepted prefix can still be handed to its current writer before overflow notification. */
    private bool $overflowing = false;
    private bool $retired = false;

    private int $freezeBytesNeeded = 0;
    /** @var ?Closure(): void Exact freeze publication waiting for replay or writer capacity */
    private ?Closure $wakeFreeze = null;

    /**
     * @param ?Closure(string): void $deliver Default handler when the owner supplies no separate admission
     * @param Closure(PeerSessionEndReason, PeerSessionRemainder): void $ended Reports the cause and outstanding payloads in sequence order
     * @param int $resendLimitBytes Maximum admitted payload bytes, also the upper bound on waiting payload bytes
     * @param PeerCleanup $cleanup Owner of retired payload blocks
     * @param ?Closure(int): bool $freezeWriterRoom Whether the current writer has room for a numbered freeze line
     * @param ?Closure(): void $onReceipt Cues exact-session work when the acknowledged prefix advances
     */
    public function __construct(
        private readonly ?Closure $deliver,
        private readonly Closure $ended,
        private readonly int $resendLimitBytes = self::RESEND_LIMIT_BYTES,
        private readonly PeerCleanup $cleanup = new PeerCleanup(),
        private readonly ?Closure $freezeWriterRoom = null,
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
        $this->wakeFreeze = null;
        $this->cleanup->retire($span);
        $this->retireOrderGroups();
    }

    /** Keep both directions' session positions while the connection is down. */
    public function detach(): void
    {
        $this->write = null;
        $this->offer = null;
    }

    /** @return int Largest numbered payload this session can transmit through its resend window */
    public function resendWindowBytes(): int
    {
        return $this->resendLimitBytes;
    }

    /**
     * @param int $bytes Packed part's payload bytes
     * @return bool Whether a freeze part fits both the resend window and the current writer
     */
    public function canAdmitFreezePart(int $bytes): bool
    {
        if ($this->retired || $this->endReason !== null || $this->overflowing || $this->admittedThrough !== $this->lastSequence
            || $bytes > $this->resendLimitBytes - $this->resendBytes) {
            return false;
        }
        return $this->freezeWriterRoom === null
            || ($this->freezeWriterRoom)($bytes + strlen(PeerSessionWire::prefix($this->nextPosition(), $this->receivedThrough)));
    }

    /**
     * @param int $bytes Size of the one prepared part
     * @param Closure(): void $wake Makes this exact publication runnable when the part fits
     */
    public function waitForFreezeCapacity(int $bytes, Closure $wake): void
    {
        if ($this->canAdmitFreezePart($bytes)) {
            $wake();
            return;
        }
        $this->freezeBytesNeeded = $bytes;
        $this->wakeFreeze = $wake;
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
        return $bytes <= $this->resendLimitBytes - $this->waitingBytes
            || ($this->admittedThrough === $this->lastSequence && $bytes <= $this->resendLimitBytes - $this->resendBytes);
    }

    /**
     * @param string|PeerMarkedPayload $payload Bytes to retain until the peer acknowledges their position
     * @param string|PeerFrameReply|null $slot Packed type or compact reply of the peer DTO
     * @param array<string, true> $groups Local order keys shared with link-local control
     * @param ?Closure(int, PeerSendAdmission): void $committed Records the disposition before the writer is notified
     * @param ?Closure(Throwable, bool): void $offerFailed Handles an admission notification failure before session-end callbacks run
     * @param bool $freezeTransport Whether to charge physical writer and retirement work on this position
     * @return PeerSendAdmission Disposition of this position
     * @throws LogicException If the session already ended
     * @throws InvalidArgumentException If a buffered position cannot form a numbered envelope
     */
    public function send(
        string|PeerMarkedPayload $payload, string|PeerFrameReply|null $slot = null, array $groups = [], ?Closure $committed = null,
        ?Closure $offerFailed = null, bool $freezeTransport = false,
    ): PeerSendAdmission {
        return $this->sendSpan(
            PeerPayloadSpan::single($payload, $slot, $freezeTransport), groups: array_fill_keys(array_keys($groups), 0),
            committed: $committed, offerFailed: $offerFailed,
        );
    }

    /**
     * A span the session has no room for - behind a full resend window, past the room for the payloads waiting
     * behind it - ends the session with {@see PeerSessionEndReason::ResendBufferFull} inside this call, once the
     * writer was offered what did fit: the payload at the boundary is retained for its outcome, and the rest is
     * refused. The sender did not end the session by intent, and the end is reported to the owner on the sender's
     * stack all the same ({@see self::end()}). Both callbacks keep their own exception contracts.
     * An admission owner can handle the offer's failure. An unhandled failure reaches the caller unless the
     * end raised a {@see RandomException}.
     *
     * @param PeerPayloadSpan $span Validated consecutive payloads of one ordered turn
     * @param ?Closure(int, int, int, ?int): void $reserve Writer reserving interleaved lines at the exact admission boundary
     * @param ?PeerCleanup $packedBy Owner that already charged freshly packed input against retired capacity
     * @param int $indexedBytes Input borrowed from a prepared index and first admitted here
     * @param array<string, int> $groups Local order keys and their latest zero-based payload offsets
     * @param ?Closure(int, PeerSendAdmission): void $committed Records the first position and disposition without invoking ports
     * @param ?Closure(Throwable, bool): void $offerFailed Handles an admission notification failure before session-end callbacks run
     * @param ?int $packedWindowBytes Resend window bytes already charged by the packer, or null when uncharged
     * @return PeerSendAdmission Disposition of the last payload in this turn
     * @throws LogicException If the session already ended
     * @throws InvalidArgumentException If an admitted position cannot form an envelope
     */
    public function sendSpan(
        PeerPayloadSpan $span,
        ?Closure $reserve = null,
        ?PeerCleanup $packedBy = null,
        int $indexedBytes = 0,
        array $groups = [],
        ?Closure $committed = null,
        ?Closure $offerFailed = null,
        ?int $packedWindowBytes = null,
    ): PeerSendAdmission {
        if ($this->retired || $this->endReason !== null || $this->overflowing) {
            throw new LogicException('Cannot send a payload after the peer session ended');
        }
        if ($packedBy !== $this->cleanup || $packedWindowBytes !== $this->resendLimitBytes) {
            $this->cleanup->reuse($span->bytes, $this->resendLimitBytes);
        } elseif ($indexedBytes > 0) {
            $this->cleanup->reuse($indexedBytes, $this->resendLimitBytes);
        }
        $first = $this->lastSequence + 1;
        $fit = $this->admittedThrough === $this->lastSequence ? $span->fitting($this->resendLimitBytes - $this->resendBytes) : 0;
        $admitted = $span->prefixBytes($fit);
        $capacity = $this->resendLimitBytes - $this->waitingBytes + $admitted;
        $overflow = $span->bytes > $capacity;
        $admission = PeerSendAdmission::Accepted;
        if ($overflow) {
            [$span, $unused] = $span->split($span->fitting($capacity) + 1);
            $admission = $unused === null ? PeerSendAdmission::RetainedOnOverflow : PeerSendAdmission::Refused;
            $this->cleanup->retire($unused);
        }
        $this->outstanding = PeerPayloadSpan::join($this->outstanding, $span);
        $this->lastSequence += $span->frames;
        if (!$overflow) {
            $this->indexOrderGroups($first, $groups);
        }
        $this->admittedThrough += $fit;
        $this->resendBytes += $admitted;
        $this->waitingBytes += $span->bytes - $admitted;
        $this->overflowing = $overflow;
        $failure = null;
        try {
            $committed?->__invoke($first, $admission);
            if ($reserve !== null) {
                $reserve($first, $fit, $admitted, $overflow ? $span->frames - 1 : null);
            } else {
                $this->offerThrough($first, $admitted, false, $span);
            }
        } catch (Throwable $raised) {
            if ($offerFailed === null) {
                $failure = $raised;
            } else {
                try {
                    $offerFailed($raised, $overflow);
                } catch (Throwable $unhandled) {
                    $failure = $unhandled;
                }
            }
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
     * @param ?Closure(Closure(): void): void $admit Owner's admission, which publishes the receipt only on acceptance
     * @throws PeerTransportException If the receipt exceeds the written prefix or the payload skips a position
     * @throws InvalidArgumentException If a newly admitted position cannot form a numbered envelope
     */
    public function receive(PeerSessionEnvelope $envelope, ?Closure $admit = null): void
    {
        $this->receivePosition(
            $envelope->sequence, $envelope->acknowledged, $admit, fn () => ($this->deliver)?->__invoke($envelope->payload),
        );
    }

    /**
     * @internal
     * @param ?int $sequence Sender's position, null for a standalone acknowledgment
     * @param int $acknowledged Reverse receipt of a previously written position
     * @param ?Closure(Closure(): void): void $admit Accepts the decoded frame and publishes its receipt
     * @param ?Closure(): void $deliver Deliver the already accepted frame when there is no separate admission
     * @throws PeerTransportException If a receipt or sequence falls outside this session's prefix
     * @throws InvalidArgumentException If a newly admitted position cannot form a numbered envelope
     */
    public function receivePosition(?int $sequence, int $acknowledged, ?Closure $admit, ?Closure $deliver = null): void
    {
        if ($this->retired || $this->endReason !== null || $this->overflowing) {
            return;
        }
        if ($sequence !== null && $sequence > $this->receivedThrough + 1) {
            throw new PeerTransportException("Peer sequence {$sequence} skips a position after {$this->receivedThrough}");
        }
        $first = $this->admittedThrough + 1;
        $previousReceipt = $this->acknowledgedThrough;
        $admittedBytes = $this->acknowledge($acknowledged);
        $receiptAdvanced = $this->acknowledgedThrough > $previousReceipt;
        if ($sequence !== $this->receivedThrough + 1 || $this->receivingSequence !== null) {
            if ($sequence !== null) {
                ++$this->duplicatesDropped;
            }
            $this->offerThrough($first, $admittedBytes, true);
            if ($receiptAdvanced) {
                ($this->onReceipt)?->__invoke();
            }
            $this->wakeFreezePart();
            return;
        }

        if ($admit === null) {
            $this->receivedThrough = $sequence;
            $this->offerThrough($first, $admittedBytes, true);
            if ($receiptAdvanced) {
                ($this->onReceipt)?->__invoke();
            }
            $deliver?->__invoke();
            $this->wakeFreezePart();
            return;
        }

        $this->receivingSequence = $sequence;
        try {
            // Reserve newly writable output without advertising the position still being admitted.
            $this->offerThrough($first, $admittedBytes, true);
            if ($this->retired || $this->endReason !== null) {
                return;
            }
            $admit(function () use ($sequence): void {
                if ($this->receivingSequence === $sequence && !$this->retired && $this->endReason === null) {
                    $this->receivedThrough = $sequence;
                    $this->receivingSequence = null;
                }
            });
        } finally {
            if ($this->receivingSequence === $sequence) {
                $this->receivingSequence = null;
            }
            if ($receiptAdvanced) {
                ($this->onReceipt)?->__invoke();
            }
            $this->wakeFreezePart();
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

    /**
     * @param string $group Key shared with an unconfirmed control frame
     * @return int Latest numbered predecessor still owed to this group, or zero once obtained
     */
    public function pendingOrderPosition(string $group): int
    {
        $position = $this->orderTails[$group] ?? 0;
        return $position > $this->acknowledgedThrough ? $position : 0;
    }

    /**
     * @param int $first First position just assigned
     * @param array<string, int> $groups Last payload offset by group, in ascending position order
     */
    private function indexOrderGroups(int $first, array $groups): void
    {
        foreach ($groups as $group => $offset) {
            $previous = $this->orderTails[$group] ?? null;
            if ($previous !== null) {
                unset($this->orderPositions[$previous][$group]);
                if ($this->orderPositions[$previous] === []) {
                    unset($this->orderPositions[$previous]);
                }
            }
            $position = $first + $offset;
            $this->orderTails[$group] = $position;
            $this->orderPositions[$position][$group] = true;
        }
    }

    /** @return bool Whether another receipt index entry can be retired */
    private function discardAcknowledgedOrder(): bool
    {
        $position = array_key_first($this->orderPositions);
        if ($position !== null && $position <= $this->acknowledgedThrough) {
            $group = array_key_first($this->orderPositions[$position]);
            unset($this->orderPositions[$position][$group], $this->orderTails[$group]);
            if ($this->orderPositions[$position] === []) {
                unset($this->orderPositions[$position]);
            }
        }
        $next = array_key_first($this->orderPositions);
        return $this->orderCleanupScheduled = $next !== null && $next <= $this->acknowledgedThrough;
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
     * The receiving hold ends it with {@see PeerSessionEndReason::AfterHoldFull} on overflow.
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
        $this->wakeFreeze = null;
        $this->retireOrderGroups();
        ($this->ended)($this->endReason, $leftover);
    }

    /** Transfer both order indexes without freeing a generation's whole key set in the closing callback. */
    private function retireOrderGroups(): void
    {
        if ($this->orderPositions === []) {
            return;
        }
        $positions = $this->orderPositions;
        $tails = $this->orderTails;
        $this->orderPositions = [];
        $this->orderTails = [];
        $this->cleanup->discard(static function () use (&$positions, &$tails): bool {
            $position = array_key_first($positions);
            $group = array_key_first($positions[$position]);
            unset($positions[$position][$group], $tails[$group]);
            if ($positions[$position] === []) {
                unset($positions[$position]);
            }
            return $positions !== [];
        });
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
        if (!$this->orderCleanupScheduled && $this->discardAcknowledgedOrder()) {
            $session = WeakReference::create($this);
            $this->cleanup->schedule(static fn (): bool => $session->get()?->discardAcknowledgedOrder() ?? false);
        }
        $this->cleanup->retire($confirmed);
        $fit = $this->outstanding?->fitting($this->resendLimitBytes) ?? 0;
        $this->admittedThrough = $position + $fit;
        $this->resendBytes = $this->outstanding?->prefixBytes($fit) ?? 0;
        $this->waitingBytes = ($this->outstanding?->bytes ?? 0) - $this->resendBytes;
        return $this->resendBytes - $previous;
    }

    /** Rechecks the exact session after a receipt, physical release or writer attachment. */
    public function wakeFreezePart(): void
    {
        if ($this->wakeFreeze !== null && $this->canAdmitFreezePart($this->freezeBytesNeeded)) {
            $wake = $this->wakeFreeze;
            $this->wakeFreeze = null;
            $wake();
        }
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
     * @param int $through End of the current writer's reservation
     * @param int $acknowledged Reverse receipt reserved with the range
     * @return ?int Wire bytes of the next handoff if it carries freeze work
     */
    public function nextFreezeWireBytes(int $through, int $acknowledged): ?int
    {
        if ($this->write === null || $this->nextToWrite > min($through, $this->admittedThrough)) {
            return null;
        }
        $bytes = $this->outstanding->freezePayloadBytes($this->nextToWrite - $this->acknowledgedThrough - 1);
        return $bytes === null ? null : $bytes + strlen(PeerSessionWire::prefix($this->nextToWrite, $acknowledged));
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
        $payload = $this->outstanding->retainedPayload($sequence - $this->acknowledgedThrough - 1, $reply);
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
