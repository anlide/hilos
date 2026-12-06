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
    /** @var SplQueue<Generator<int, void, mixed, ?Throwable>> Recipient walks in version order */
    private readonly SplQueue $pending;
    /** A snapshot admission or change fan-out on the stack keeps newer changes waiting. */
    private int $sending = 0;

    /**
     * @param PeerTopicName $topic Topic published by this node
     * @param PeerTopicPicture|Closure(): PeerTopicPicture $picture Initial picture, or the owner's current picture
     *        when the same source already maintains it before publishing each change
     * @param Closure(PeerNodeSession, PeerTopicSnapshotDTO|PeerTopicChangeDTO, string): bool $send Admits to the exact session;
     *        returns true if the frame was accepted and the session is still current after admission
     * @param ?Closure(): iterable<?PeerNodeSession> $candidates Captures a finite roster when the version is assigned
     * @param ?Closure(Generator<int, void>): void $continueDelivery Runs or retains the walk in the master's broadcast FIFO
     */
    public function __construct(
        public readonly PeerTopicName $topic,
        private PeerTopicPicture|Closure $picture,
        private readonly Closure $send,
        private readonly ?Closure $candidates = null,
        private readonly ?Closure $continueDelivery = null,
    ) {
        $this->recipients = new WeakMap();
        $this->pending = new SplQueue();
    }

    /**
     * @return PeerTopicSnapshotDTO Complete picture at the current version
     * @throws PeerTransportException When the initial picture belongs to another topic
     */
    public function snapshot(): PeerTopicSnapshotDTO
    {
        $picture = $this->picture instanceof Closure ? ($this->picture)() : $this->picture;
        return new PeerTopicSnapshotDTO($this->topic, $this->version, $picture);
    }

    /**
     * @param PeerNodeSession $session New session to receive the snapshot and every later change
     * @throws PeerTransportException When the initial picture belongs to another topic
     * @throws Throwable When the sender fails
     */
    public function subscribe(PeerNodeSession $session): void
    {
        if (isset($this->recipients[$session])) {
            return;
        }
        $snapshot = $this->snapshot();
        $snapshotFailure = null;
        ++$this->sending;
        try {
            if (($this->send)($session, $snapshot, $snapshot->toJson())) {
                $this->recipients[$session] = $snapshot->version;
            }
        } catch (Throwable $raised) {
            $snapshotFailure = $raised;
        } finally {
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
     * @param PeerNodeSession $session Exact recipient
     * @return bool Whether the snapshot already acquired a position or its ordered turn
     */
    public function serves(PeerNodeSession $session): bool
    {
        return isset($this->recipients[$session]);
    }

    /** @param PeerNodeSession $session Session whose copy is no longer served */
    public function unsubscribe(PeerNodeSession $session): void
    {
        unset($this->recipients[$session]);
    }

    /**
     * @param PeerTopicChange $change Fact changed by the owner
     * @return PeerTopicChangeDTO Version assigned to this publication, even when its delivery awaits the current fan-out
     * @throws PeerTransportException When the change or picture belongs to another topic
     * @throws Throwable When the sender fails
     */
    public function change(PeerTopicChange $change): PeerTopicChangeDTO
    {
        $frame = new PeerTopicChangeDTO($this->topic, $this->version + 1, $change);
        if ($this->picture instanceof PeerTopicPicture) {
            $this->picture = $this->picture->withChange($change);
        }
        $this->version = $frame->version;
        $candidates = $this->candidates === null ? null : ($this->candidates)();
        $this->pending->enqueue($this->deliverChange($frame, $candidates));
        $this->drain();
        return $frame;
    }

    /**
     * @internal Keep an existing freeze window frame behind the publications already queued for its cohort.
     * @param Closure(PeerNodeSession): void $send Sends the frame to one exact session
     * @throws Throwable When the sender fails
     */
    public function afterCurrent(Closure $send): void
    {
        $candidates = $this->candidates === null ? null : ($this->candidates)();
        $this->pending->enqueue($this->deliverAfterCurrent($this->version, $candidates, $send));
        $this->drain();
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
     * @return Generator<int, void, mixed, ?Throwable> One visit per step, returning the first or fatal send failure
     */
    private function deliverChange(PeerTopicChangeDTO $frame, ?iterable $candidates): Generator
    {
        $encoded = null;
        $failure = null;
        foreach ($candidates ?? $this->subscribedSessions() as $session) {
            $floor = $session === null ? null : ($this->recipients[$session] ?? null);
            if ($floor !== null && $floor < $frame->version) {
                try {
                    $encoded ??= $frame->toJson();
                    if (!(($this->send)($session, $frame, $encoded)) && ($this->recipients[$session] ?? null) === $floor) {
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
        return $failure;
    }

    /**
     * @param int $version Last preceding publication
     * @param ?iterable<?PeerNodeSession> $candidates Exact slots present at enqueue
     * @param Closure(PeerNodeSession): void $send Sends the frame to one exact session
     * @return Generator<int, void, mixed, ?Throwable> One visit per step, returning the first or fatal send failure
     */
    private function deliverAfterCurrent(int $version, ?iterable $candidates, Closure $send): Generator
    {
        $failure = null;
        foreach ($candidates ?? $this->subscribedSessions() as $session) {
            $floor = $session === null ? null : ($this->recipients[$session] ?? null);
            if ($floor !== null && $floor <= $version) {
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
