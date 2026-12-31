<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Utils\Logger;

/** The last complete version received from one topic owner, with evidence scoped to its session. */
final class PeerTopicCopy
{
    public private(set) int $version = 0;
    public private(set) bool $fresh = false;
    public private(set) ?PeerTopicPicture $picture = null;
    private ?PeerNodeSession $session = null;
    private int $seenVersion = 0;

    /** @var array<string, true> Addresses with hosting or failure evidence awaiting a covering snapshot */
    private array $uncoveredHostedAddresses = [];

    /**
     * @param PeerTopicName $topic Topic of the copy
     * @param string $nodeId Node that owns the picture
     * @param ?Closure(FreezeIntent|FreezeWindowInput): void $retainFreeze Binds accepted freeze data to its local retirement owner
     * @param ?PeerNodeSession $recoverySession Exact source of a copy that can heal within its session
     */
    public function __construct(
        public readonly PeerTopicName $topic,
        public readonly string $nodeId,
        private readonly ?Closure $retainFreeze = null,
        private readonly ?PeerNodeSession $recoverySession = null,
    ) {
    }

    /**
     * @param PeerNodeSession $session Owner's session carrying this snapshot
     * @param PeerTopicSnapshotDTO $snapshot Complete picture, including the first one after an owner restart
     * @throws PeerTransportException When the snapshot belongs to another copy or changes a known order
     */
    public function applySnapshot(PeerNodeSession $session, PeerTopicSnapshotDTO $snapshot): void
    {
        if ($session->nodeId !== $this->nodeId || $snapshot->topic !== $this->topic) {
            throw new PeerTransportException('Peer topic snapshot belongs to another copy');
        }
        if ($this->session === $session && $this->picture instanceof ConnectionsPicture && $snapshot->picture instanceof ConnectionsPicture) {
            $snapshot->picture->requireUnchangedOrders($this->picture);
        }
        if ($this->topic === PeerTopicName::Membership) {
            if (!$this->acceptsMembershipSnapshot($session, $snapshot->version)) {
                return;
            }
            $this->seenVersion = $snapshot->version;
        }
        if ($this->recoverySession !== null) {
            if (!$this->acceptsRecoverySnapshot($session, $snapshot->version)) {
                return;
            }
            $this->seenVersion = $snapshot->version;
            $this->uncoveredHostedAddresses = [];
        }
        if ($snapshot->picture instanceof FreezePicture) {
            if ($snapshot->picture->intent !== null) {
                ($this->retainFreeze)?->__invoke($snapshot->picture->intent);
            }
            if ($snapshot->picture->windowInput !== null) {
                ($this->retainFreeze)?->__invoke($snapshot->picture->windowInput);
            }
        }
        $this->session = $session;
        $this->picture = $snapshot->picture;
        $this->version = $snapshot->version;
        $this->fresh = true;
    }

    /**
     * @param PeerNodeSession $session Current membership publisher
     * @param int $version Complete version offered by the publisher
     * @return bool Whether the picture starts a generation or covers its observed version floor
     */
    public function acceptsMembershipSnapshot(PeerNodeSession $session, int $version): bool
    {
        return $this->session !== $session
            || ($version >= $this->seenVersion && (!$this->fresh || $version > $this->version));
    }

    /**
     * @param PeerNodeSession $session Current membership publisher
     * @return bool Whether a missing version bars the publisher's voting facts
     */
    public function hasMembershipGapFor(PeerNodeSession $session): bool
    {
        return $this->session === $session && !$this->fresh;
    }

    /**
     * @param PeerNodeSession $session Exact source of the incoming snapshot
     * @param int $version Complete version offered by the source
     * @return bool Whether a recovery topic would replace its current copy
     */
    public function acceptsRecoverySnapshot(PeerNodeSession $session, int $version): bool
    {
        return $session === $this->recoverySession && $session->session->endReason() === null
            && $version >= $this->seenVersion && $version > $this->version;
    }

    /**
     * @param PeerNodeSession $session Source session
     * @param PeerTopicChangeDTO $frame Numbered change received from the owner
     * @param ?ConnectionsOrderIndex $orders Validated next index when the browser topic checked its orders in portions
     * @return ?PeerTopicChange Accepted fact for the reader to act on, or null when the copy cannot use it
     * @throws PeerTransportException When a change belongs to another topic or changes a known order
     */
    public function applyChange(
        PeerNodeSession $session, PeerTopicChangeDTO $frame, ?ConnectionsOrderIndex $orders = null,
    ): ?PeerTopicChange {
        if ($this->topic === PeerTopicName::Membership && $frame->topic === $this->topic) {
            if ($this->session === null) {
                $this->session = $session;
                $this->seenVersion = $frame->version;
            } elseif ($this->session === $session && $frame->version > $this->seenVersion) {
                $this->seenVersion = $frame->version;
                if ($this->fresh && $frame->version !== $this->version + 1) {
                    $this->fresh = false;
                    Logger::warning("Peer membership from {$this->nodeId} is missing a version before {$frame->version}");
                }
            }
        }
        if ($this->recoverySession !== null) {
            if ($session !== $this->recoverySession || $session->session->endReason() !== null
                || $frame->topic !== $this->topic || $frame->version <= $this->seenVersion) {
                return null;
            }
            $this->seenVersion = $frame->version;
            if (!$this->fresh || $frame->version !== $this->version + 1) {
                $this->fresh = false;
                if ($frame->change instanceof HostedAgentsChange
                    && ($frame->change->value instanceof PeerPlacedAgentEntry || $frame->change->value instanceof HostedAgentFailure)) {
                    $this->uncoveredHostedAddresses[$frame->change->agentKey()] = true;
                }
                return null;
            }
        }
        if (!$this->isFreshFor($session) || $this->picture === null || $frame->topic !== $this->topic || $frame->version <= $this->version) {
            return null;
        }
        if ($frame->version !== $this->version + 1) {
            $this->markStale($session);
            Logger::warning("Peer topic {$this->topic->value} from {$this->nodeId}: version {$frame->version} after {$this->version}, "
                . 'copy is stale until the next session');
            return null;
        }
        if ($frame->change instanceof FreezeChange
            && ($frame->change->value instanceof FreezeIntent || $frame->change->value instanceof FreezeWindowInput)) {
            ($this->retainFreeze)?->__invoke($frame->change->value);
        }
        $this->picture = $this->picture instanceof ConnectionsPicture
            ? $this->picture->withChange($frame->change, $orders)
            : $this->picture->withChange($frame->change);
        $this->version = $frame->version;
        return $frame->change;
    }

    /**
     * @param string $agentId Address whose hosting or failure was reported
     * @return bool Whether the retained picture or an uncovered change mentions the address
     */
    public function hasObservedHostedAddress(string $agentId): bool
    {
        return isset($this->uncoveredHostedAddresses[$agentId])
            || ($this->picture instanceof HostedAgentsPicture
                && (isset($this->picture->entriesByOrderKey()[$agentId]) || isset($this->picture->failuresByAddress()[$agentId])));
    }

    /**
     * Includes a skipped publication in the version floor a recovery snapshot must cover.
     *
     * @param int $version Version deliberately skipped on this recovery copy's own session
     */
    public function noteMissingVersion(int $version): void
    {
        if ($version > $this->version) {
            $this->seenVersion = max($this->seenVersion, $version);
            $this->fresh = false;
        }
    }

    /**
     * @param PeerNodeSession $session Session carrying the owner's facts
     * @return bool Whether the complete copy belongs to this exact session and has no gap
     */
    public function isFreshFor(PeerNodeSession $session): bool
    {
        return $this->fresh && $this->session === $session;
    }

    /** @return bool Whether a missing version still needs a complete picture */
    public function needsResync(): bool
    {
        return $this->recoverySession !== null && !$this->fresh && $this->seenVersion > $this->version;
    }

    /** @param PeerNodeSession $session Session that ended or lost its contiguous copy */
    public function markStale(PeerNodeSession $session): void
    {
        if ($session === $this->recoverySession) {
            $this->uncoveredHostedAddresses = [];
        }
        if ($this->session === $session) {
            $this->session = null;
            $this->fresh = false;
            if ($this->picture instanceof FreezePicture) {
                $this->picture = new FreezePicture(null, $this->picture->applied);
            } elseif ($this->recoverySession !== null) {
                $this->picture = null;
            }
        }
    }
}
