<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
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
    /** @var SplQueue<PeerTopicChangeDTO> Changes in version order, including ones published by a send callback */
    private readonly SplQueue $pending;
    /** A snapshot admission or change fan-out on the stack keeps newer changes waiting. */
    private int $sending = 0;

    /**
     * @param PeerTopicName $topic Topic published by this node
     * @param MembershipPicture $picture Initial picture
     * @param Closure(PeerNodeSession, PeerTopicSnapshotDTO|PeerTopicChangeDTO, string): bool $send Admits to the exact session;
     *        returns true if the frame was accepted and the session is still current after admission
     */
    public function __construct(
        public readonly PeerTopicName $topic,
        private MembershipPicture $picture,
        private readonly Closure $send,
    ) {
        $this->recipients = new WeakMap();
        $this->pending = new SplQueue();
    }

    /**
     * @return PeerTopicSnapshotDTO Complete picture at the current version
     * @throws PeerTransportException Never: the publisher starts at the first snapshot version
     */
    public function snapshot(): PeerTopicSnapshotDTO
    {
        return new PeerTopicSnapshotDTO($this->topic, $this->version, $this->picture);
    }

    /**
     * @param PeerNodeSession $session New session to receive the snapshot and every later change
     * @throws PeerTransportException Never: the publisher starts at the first snapshot version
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

    /** @param PeerNodeSession $session Session whose copy is no longer served */
    public function unsubscribe(PeerNodeSession $session): void
    {
        unset($this->recipients[$session]);
    }

    /**
     * @param MembershipChange $change Fact changed by the owner
     * @return PeerTopicChangeDTO Version assigned to this publication, even when its delivery awaits the current fan-out
     * @throws PeerTransportException Never: changes begin after the first snapshot
     * @throws Throwable When the sender fails
     */
    public function change(MembershipChange $change): PeerTopicChangeDTO
    {
        $frame = new PeerTopicChangeDTO($this->topic, $this->version + 1, $change);
        $this->picture = $this->picture->withChange($change);
        $this->version = $frame->version;
        $this->pending->enqueue($frame);
        $this->drain();
        return $frame;
    }

    /**
     * Finish each version for its recipients before sending the next, even when a session's
     * synchronous end publishes a change or a new session subscribes on the sender's stack.
     *
     * @throws Throwable First send failure after fan-out, with an entropy refusal taking precedence
     */
    private function drain(): void
    {
        if ($this->sending > 0) {
            return;
        }
        ++$this->sending;
        $failure = null;
        try {
            while (!$this->pending->isEmpty()) {
                $frame = $this->pending->dequeue();
                $encoded = null;
                foreach (clone $this->recipients as $session => $floor) {
                    if ($floor >= $frame->version || ($this->recipients[$session] ?? null) !== $floor) {
                        continue;
                    }
                    try {
                        $encoded ??= $frame->toJson();
                        if (($this->send)($session, $frame, $encoded)) {
                            continue;
                        }
                    } catch (Throwable $raised) {
                        if ($failure === null || ($raised instanceof RandomException && !$failure instanceof RandomException)) {
                            $failure = $raised;
                        }
                    }
                    $this->unsubscribe($session);
                }
            }
        } finally {
            --$this->sending;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
