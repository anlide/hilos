<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Utils\Logger;

/** The last complete version received from one topic owner, retained when its session ends. */
final class PeerTopicCopy
{
    public private(set) int $version = 0;
    public private(set) bool $fresh = false;
    public private(set) ?PeerTopicPicture $picture = null;
    private ?PeerNodeSession $session = null;

    /**
     * @param PeerTopicName $topic Topic of the copy
     * @param string $nodeId Node that owns the picture
     * @param ?Closure(FreezeIntent): void $retainFreeze Binds accepted freeze data to its local retirement owner
     */
    public function __construct(
        public readonly PeerTopicName $topic,
        public readonly string $nodeId,
        private readonly ?Closure $retainFreeze = null,
    ) {
    }

    /**
     * @param PeerNodeSession $session Owner's session carrying this snapshot
     * @param PeerTopicSnapshotDTO $snapshot Complete picture, including the first one after an owner restart
     * @throws PeerTransportException When the snapshot belongs to another owner or topic
     */
    public function applySnapshot(PeerNodeSession $session, PeerTopicSnapshotDTO $snapshot): void
    {
        if ($session->nodeId !== $this->nodeId || $snapshot->topic !== $this->topic) {
            throw new PeerTransportException('Peer topic snapshot belongs to another copy');
        }
        if ($snapshot->picture instanceof FreezePicture && $snapshot->picture->intent !== null) {
            ($this->retainFreeze)?->__invoke($snapshot->picture->intent);
        }
        $this->session = $session;
        $this->picture = $snapshot->picture;
        $this->version = $snapshot->version;
        $this->fresh = true;
    }

    /**
     * @param PeerNodeSession $session Source session
     * @param PeerTopicChangeDTO $frame Numbered change received from the owner
     * @return ?PeerTopicChange Accepted fact for the reader to act on, or null when the copy cannot use it
     * @throws PeerTransportException If a change belongs to a different topic than the stored picture
     */
    public function applyChange(PeerNodeSession $session, PeerTopicChangeDTO $frame): ?PeerTopicChange
    {
        if (!$this->isFreshFor($session) || $this->picture === null || $frame->topic !== $this->topic || $frame->version <= $this->version) {
            return null;
        }
        if ($frame->version !== $this->version + 1) {
            $this->fresh = false;
            Logger::warning("Peer topic {$this->topic->value} from {$this->nodeId}: version {$frame->version} after {$this->version}, "
                . 'copy is stale until the next session');
            return null;
        }
        if ($frame->change instanceof FreezeChange && $frame->change->value instanceof FreezeIntent) {
            ($this->retainFreeze)?->__invoke($frame->change->value);
        }
        $this->picture = $this->picture->withChange($frame->change);
        $this->version = $frame->version;
        return $frame->change;
    }

    /**
     * @param PeerNodeSession $session Session carrying the owner's facts
     * @return bool Whether the complete copy belongs to this exact session and has no gap
     */
    public function isFreshFor(PeerNodeSession $session): bool
    {
        return $this->fresh && $this->session === $session;
    }

    /** @param PeerNodeSession $session Session that ended */
    public function markStale(PeerNodeSession $session): void
    {
        if ($this->session === $session) {
            $this->session = null;
            $this->fresh = false;
        }
    }
}
