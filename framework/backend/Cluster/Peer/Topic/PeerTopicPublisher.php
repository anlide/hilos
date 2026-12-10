<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use SplQueue;
use Throwable;
use WeakMap;
use Random\RandomException;

/**
 * One node's picture and the exact sessions that have received its snapshot. The local master
 * owns this version for its lifetime. Each new session starts from the owner's current picture.
 */
final class PeerTopicPublisher
{
    private int $version = PeerTopicSnapshotDTO::FIRST_VERSION;
    /** @var WeakMap<PeerNodeSession, int> Snapshot version already covered on each session */
    private readonly WeakMap $recipients;
    /** @var WeakMap<PeerNodeSession, true> Snapshot admissions currently on the stack */
    private readonly WeakMap $subscribing;
    /** @var SplQueue<Generator<int, void, mixed, ?Throwable>> Recipient walks in version order */
    private SplQueue $pending;
    /** A snapshot admission or change fan-out on the stack keeps newer changes waiting. */
    private int $sending = 0;

    /**
     * @param PeerTopicName $topic Topic published by this node
     * @param PeerTopicPicture|Closure(): PeerTopicPicture $picture Initial picture, or the owner's current picture
     *        when the same source already maintains it before publishing each change
     * @param Closure(PeerNodeSession, PeerTopicSnapshotDTO|PeerTopicChangeDTO, ?string): (bool|Generator<int, void, mixed, bool>) $send
     *        Admits to the exact session and reports whether to keep it as a recipient. An initial snapshot must be admitted
     *        to start the subscription.
     * @param ?Closure(): iterable<?PeerNodeSession> $candidates Captures a finite roster when the version is assigned
     * @param ?Closure(Generator<int, void>): void $continueDelivery Runs or retains the walk in the master's broadcast FIFO
     * @param bool $packWhole Whether the sender uses these DTOs as whole-frame envelopes
     */
    public function __construct(
        public readonly PeerTopicName $topic,
        private PeerTopicPicture|Closure $picture,
        private readonly Closure $send,
        private readonly ?Closure $candidates = null,
        private readonly ?Closure $continueDelivery = null,
        private readonly bool $packWhole = true,
    ) {
        $this->recipients = new WeakMap();
        $this->subscribing = new WeakMap();
        $this->pending = new SplQueue();
    }

    /** @return int Ready version of the local author picture */
    public function currentVersion(): int
    {
        return $this->version;
    }

    /**
     * @return PeerTopicSnapshotDTO Complete picture at the current version
     * @throws PeerTransportException When the initial picture belongs to another topic
     */
    public function snapshot(): PeerTopicSnapshotDTO
    {
        $version = $this->topic->supportsResync() ? $this->version : null;
        $picture = $this->currentPicture();
        return new PeerTopicSnapshotDTO($this->topic, $version ?? $this->version, $picture);
    }

    /** @return PeerTopicPicture The owner's latest picture, before any pending delivery */
    public function currentPicture(): PeerTopicPicture
    {
        return $this->picture instanceof Closure ? ($this->picture)() : $this->picture;
    }

    /** @return ?PeerTopicPicture Indexed author picture when maintained directly by this publisher */
    public function storedPicture(): ?PeerTopicPicture
    {
        return $this->picture instanceof PeerTopicPicture ? $this->picture : null;
    }

    /** Drops queued recipient walks when the publisher's transport has ended. */
    public function discardPendingDelivery(): void
    {
        $this->pending = new SplQueue();
    }

    /**
     * @param PeerNodeSession $session New session to receive the snapshot and every later change
     * @throws PeerTransportException When the initial picture belongs to another topic
     * @throws Throwable When the sender fails
     */
    public function subscribe(PeerNodeSession $session): void
    {
        foreach ($this->subscribeDelivery($session) as $_) {
        }
    }

    /**
     * @param PeerNodeSession $session New session to receive the snapshot and every later change
     * @return Generator<int, void> The snapshot's admission, before the session becomes a recipient
     * @throws PeerTransportException When the initial picture belongs to another topic
     * @throws Throwable When the sender fails
     */
    public function subscribeDelivery(PeerNodeSession $session): Generator
    {
        if (isset($this->recipients[$session]) || isset($this->subscribing[$session])) {
            return;
        }
        $snapshot = $this->topic->supportsResync() ? null : $this->snapshot();
        $snapshotFailure = null;
        $this->subscribing[$session] = true;
        ++$this->sending;
        try {
            $snapshot ??= $this->snapshot();
            if (isset($this->subscribing[$session])) {
                $accepted = yield from $this->sendDelivery($session, $snapshot, $this->packWhole ? $snapshot->toJson() : null);
                if ($accepted && isset($this->subscribing[$session])) {
                    $this->recipients[$session] = $snapshot->version;
                }
            }
        } catch (Throwable $raised) {
            $snapshotFailure = $raised;
        } finally {
            unset($this->subscribing[$session]);
            --$this->sending;
        }
        try {
            $this->drain();
        } catch (Throwable $deferredFailure) {
            throw $snapshotFailure instanceof RandomException ? $snapshotFailure : $deferredFailure;
        }
        if ($snapshotFailure !== null) {
            throw $snapshotFailure;
        }
    }

    /**
     * @param PeerNodeSession $session Exact recipient of the publication
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Publication being admitted
     * @param ?string $encoded Whole wire publication if the sender uses one
     * @return Generator<int, void, mixed, bool> Admission work and whether the recipient remains subscribed
     * @throws Throwable When the sender fails
     */
    private function sendDelivery(PeerNodeSession $session, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, ?string $encoded): Generator
    {
        $result = ($this->send)($session, $frame, $encoded);
        return $result instanceof Generator ? yield from $result : $result;
    }

    /**
     * @param PeerNodeSession $session Exact recipient
     * @return bool Whether the snapshot already acquired a position or its ordered turn
     */
    public function serves(PeerNodeSession $session): bool
    {
        return isset($this->recipients[$session]);
    }

    /** @return bool Whether a new version is owed to an existing subscriber */
    public function hasRecipients(): bool
    {
        return count($this->recipients) > 0;
    }

    /** @param PeerNodeSession $session Session whose copy is no longer served */
    public function unsubscribe(PeerNodeSession $session): void
    {
        unset($this->recipients[$session], $this->subscribing[$session]);
    }

    /**
     * @param PeerTopicChange $change Fact changed by the owner
     * @param ?Closure(int): void $begin Registers the version before any recipient can answer
     * @param ?Closure(int): (void|Generator<int, void>) $complete Settles addressing after the original roster has been visited
     * @return PeerTopicChangeDTO Version assigned to this publication, even when its delivery awaits the current fan-out
     * @throws PeerTransportException When the change or picture belongs to another topic
     * @throws Throwable When the sender fails
     */
    public function change(PeerTopicChange $change, ?Closure $begin = null, ?Closure $complete = null): PeerTopicChangeDTO
    {
        $frame = new PeerTopicChangeDTO($this->topic, $this->version + 1, $change);
        if ($this->picture instanceof PeerTopicPicture) {
            $this->picture = $this->picture->withChange($change);
        }
        $this->version = $frame->version;
        $candidates = $this->candidates === null ? null : ($this->candidates)();
        $this->pending->enqueue($this->deliverChange($frame, $candidates, $complete));
        ++$this->sending;
        try {
            $begin?->__invoke($frame->version);
        } finally {
            --$this->sending;
        }
        $this->drain();
        return $frame;
    }

    /**
     * @internal Keep an existing freeze window frame behind the publications already queued for its cohort.
     * @param Closure(PeerNodeSession): void $send Sends the frame to one exact session
     * @param ?Closure(): void $complete Notifies the owner after the original cohort has been visited
     * @param ?Closure(int): void $begin Registers the captured publication version before the first visit
     * @param ?PeerNodeSession $recipient Limits the visit to the original addressed session
     * @throws Throwable When the sender fails
     */
    public function afterCurrent(
        Closure $send, ?Closure $complete = null, ?Closure $begin = null, ?PeerNodeSession $recipient = null,
    ): void
    {
        $version = $this->version;
        $candidates = $recipient !== null ? [$recipient] : $this->candidates?->__invoke();
        $this->pending->enqueue($this->deliverAfterCurrent($version, $candidates, $send, $complete));
        ++$this->sending;
        try {
            $begin?->__invoke($version);
        } finally {
            --$this->sending;
        }
        $this->drain();
    }

    /**
     * @param PeerNodeSession $session Exact session in the captured roster
     * @param int $version Last preceding publication
     * @return bool Whether the recipient's snapshot permits this delivery
     */
    public function receivesAfterVersion(PeerNodeSession $session, int $version): bool
    {
        $floor = $this->recipients[$session] ?? null;
        return $floor !== null && $floor <= $version;
    }

    /**
     * Finish each version for its recipients before sending the next, even when a session's
     * synchronous end publishes a change or a new session subscribes on the sender's stack.
     *
     * @throws Throwable First send failure after fan-out, with an entropy refusal taking precedence
     */
    private function drain(): void
    {
        if ($this->sending > 0 || $this->pending->isEmpty()) {
            return;
        }
        $delivery = $this->drainDelivery();
        // Take ownership before the initial yield so another publish or subscription cannot overtake the retained walk.
        $delivery->current();
        if ($this->continueDelivery !== null) {
            ($this->continueDelivery)($delivery);
            return;
        }
        foreach ($delivery as $_) {
        }
    }

    /**
     * @return Generator<int, void> One recipient visit or completed delivery per step
     * @throws Throwable First send failure after fan-out, with an entropy refusal taking precedence
     */
    private function drainDelivery(): Generator
    {
        ++$this->sending;
        $failure = null;
        try {
            yield;
            while (!$this->pending->isEmpty()) {
                $raised = yield from $this->pending->dequeue();
                if ($failure === null || $raised instanceof RandomException && !$failure instanceof RandomException) {
                    $failure = $raised;
                }
                yield;
            }
        } finally {
            --$this->sending;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param PeerTopicChangeDTO $frame Version shared by the original recipients
     * @param ?iterable<?PeerNodeSession> $candidates Original session slots, or null for a synchronous publisher
     * @param ?Closure(int): (void|Generator<int, void>) $complete Settles addressing, including slots already ended
     * @return Generator<int, void, mixed, ?Throwable> One visit per step, returning the first or fatal send failure
     */
    private function deliverChange(PeerTopicChangeDTO $frame, ?iterable $candidates, ?Closure $complete): Generator
    {
        $encoded = null;
        $failure = null;
        foreach ($candidates ?? $this->subscribedSessions() as $session) {
            $floor = $session === null ? null : ($this->recipients[$session] ?? null);
            if ($floor !== null && $floor < $frame->version) {
                try {
                    if ($this->packWhole) {
                        $encoded ??= $frame->toJson();
                    }
                    $accepted = yield from $this->sendDelivery($session, $frame, $encoded);
                    if (!$accepted && ($this->recipients[$session] ?? null) === $floor) {
                        $this->unsubscribe($session);
                    }
                } catch (Throwable $raised) {
                    if ($failure === null || $raised instanceof RandomException && !$failure instanceof RandomException) {
                        $failure = $raised;
                    }
                    if (($this->recipients[$session] ?? null) === $floor) {
                        $this->unsubscribe($session);
                    }
                }
            }
            yield;
        }
        $completion = $complete?->__invoke($frame->version);
        if ($completion instanceof Generator) {
            yield from $completion;
        }
        return $failure;
    }

    /**
     * @param int $version Last preceding publication
     * @param ?iterable<?PeerNodeSession> $candidates Exact slots present at enqueue
     * @param Closure(PeerNodeSession): void $send Sends the frame to one exact session
     * @param ?Closure(): void $complete Notifies the owner after the original cohort has been visited
     * @return Generator<int, void, mixed, ?Throwable> One visit per step, returning the first or fatal send failure
     */
    private function deliverAfterCurrent(int $version, ?iterable $candidates, Closure $send, ?Closure $complete): Generator
    {
        $failure = null;
        foreach ($candidates ?? $this->subscribedSessions() as $session) {
            if ($session !== null && $this->receivesAfterVersion($session, $version)) {
                try {
                    $send($session);
                } catch (Throwable $raised) {
                    if ($failure === null || $raised instanceof RandomException && !$failure instanceof RandomException) {
                        $failure = $raised;
                    }
                }
            }
            yield;
        }
        $complete?->__invoke();
        return $failure;
    }

    /** @return Generator<int, PeerNodeSession> Recipients of a synchronous topic at the start of its walk */
    private function subscribedSessions(): Generator
    {
        foreach (clone $this->recipients as $session => $floor) {
            if (($this->recipients[$session] ?? null) === $floor) {
                yield $session;
            }
        }
    }
}
