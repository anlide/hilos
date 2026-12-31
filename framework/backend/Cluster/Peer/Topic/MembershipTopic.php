<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Throwable;
use Random\RandomException;

/** The membership picture this node publishes and the independent copies it keeps from its peers. */
final class MembershipTopic
{
    public readonly PeerTopicPublisher $publisher;
    private readonly string $localNodeId;
    /** @var array<string, PeerNodeEntry> Last entry each node supplied about itself */
    private array $firstHand;
    /** @var array<string, PeerTopicCopy> Last complete picture of each owner, retained across sessions */
    private array $copies = [];

    /**
     * @param PeerNodeEntry $local Local identity at startup
     * @param NodePlacementModeState $placement Placement mode the local node starts in
     * @param Closure(PeerNodeSession): bool $isCurrent Checks the peer server's live session for this owner
     * @param Closure(PeerNodeSession, PeerTopicSnapshotDTO|PeerTopicChangeDTO, string): bool $send Admits a publication to its exact session
     * @param ?MembershipVoting $voting Local voter fact at startup, null for a slave
     * @param ?BrowserEntranceState $browserEntrance State of the local browser entrance named so far, null for none
     */
    public function __construct(
        PeerNodeEntry $local,
        NodePlacementModeState $placement,
        private readonly Closure $isCurrent,
        Closure $send,
        ?MembershipVoting $voting,
        ?BrowserEntranceState $browserEntrance = null,
    ) {
        $this->localNodeId = $local->nodeId;
        $this->firstHand = [$local->nodeId => $local];
        $leadership = $local->role === NodeRole::Master ? new MembershipLeadershipClaim(0, false) : null;
        $picture = new MembershipPicture(
            [$local],
            $leadership,
            null,
            new MembershipPlacement($placement->mode, $placement->revision),
            $voting,
            $browserEntrance === null ? null : new MembershipBrowserEntrance($browserEntrance),
        );
        $this->publisher = new PeerTopicPublisher(PeerTopicName::Membership, $picture, $send);
    }

    /** @return PeerNodeEntry The local record a fresh or replacement writer can advertise in its handshake */
    public function localEntry(): PeerNodeEntry
    {
        return $this->firstHand[$this->localNodeId];
    }

    /**
     * @param PeerNodeEntry $entry Local registry record after a reload
     * @throws ClusterException When the membership change cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function recordLocal(PeerNodeEntry $entry): void
    {
        if ($entry->nodeId === $this->localNodeId) {
            $this->publishNode($entry);
        }
    }

    /**
     * @param PeerNodeSession $source Session that supplied the entry
     * @param PeerNodeEntry $entry A node described by the peer
     * @throws ClusterException When the membership change cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function recordFirstHand(PeerNodeSession $source, PeerNodeEntry $entry): void
    {
        if ($entry->nodeId === $source->nodeId && ($this->isCurrent)($source)) {
            $this->publishNode($entry->withStart($source->remoteStart));
        }
    }

    /**
     * @param string $nodeId Node whose start is needed
     * @return ?string Last start authenticated locally for this node
     */
    public function directStart(string $nodeId): ?string
    {
        return ($this->firstHand[$nodeId] ?? null)?->start;
    }

    /**
     * @param PeerNodeSession $source Session carrying an incoming topic frame
     * @return ?PeerTopicCopy Owner's copy, or null when the source session has ended or been replaced
     */
    public function copyFor(PeerNodeSession $source): ?PeerTopicCopy
    {
        if (!($this->isCurrent)($source)) {
            return null;
        }
        return $this->copies[$source->nodeId] ??= new PeerTopicCopy(PeerTopicName::Membership, $source->nodeId);
    }

    /**
     * @param array<string, PeerNodeSession> $sessions Current generations held by the peer server
     * @return iterable<string, MembershipLeadershipClaim> Fresh claims from their owning masters
     */
    public function freshMasterClaims(array $sessions): iterable
    {
        foreach ($sessions as $owner) {
            $copy = $this->copies[$owner->nodeId] ?? null;
            $picture = $copy?->picture;
            if ($owner->identity?->role !== NodeRole::Master || $copy?->isFreshFor($owner) !== true
                || !$picture instanceof MembershipPicture || $picture->leadership === null) {
                continue;
            }
            if (!$picture->leadership->leads || self::leadingVoting($owner, $picture) !== null) {
                yield $owner->nodeId => $picture->leadership;
            }
        }
    }

    /**
     * @param PeerNodeSession $owner Direct master whose claim won the worker's observation
     * @return ?VoterSetRecord Latest record that names the claimant's exact pair in that term
     */
    public function leaderVoterRecord(PeerNodeSession $owner): ?VoterSetRecord
    {
        $copy = $this->copies[$owner->nodeId] ?? null;
        $picture = $copy?->isFreshFor($owner) === true ? $copy->picture : null;
        return $picture instanceof MembershipPicture && $picture->leadership?->leads === true
            ? self::leadingVoting($owner, $picture)?->record : null;
    }

    /**
     * @param PeerNodeSession $owner Direct master presenting its own authority
     * @param MembershipPicture $picture Contiguous picture from the same start
     * @return ?MembershipVoting Latest fact compatible with the leadership claim and file pair
     */
    private static function leadingVoting(PeerNodeSession $owner, MembershipPicture $picture): ?MembershipVoting
    {
        $voting = $picture->voting;
        $handshake = $owner->handshakeVoting;
        if ($voting === null || $handshake === null || $voting->fileId !== $handshake->fileId
            || $handshake->state === MembershipVoting::STATE_CONFLICT || $voting->state === MembershipVoting::STATE_CONFLICT) {
            return null;
        }
        $record = $voting->record;
        $announced = $handshake->record;
        if ($announced !== null && $record !== null && [$announced->term, $announced->number] === [$record->term, $record->number]
            && $announced->toArray() !== $record->toArray()) {
            return null;
        }
        if ($announced !== null && ($record === null || [$announced->term, $announced->number] > [$record->term, $record->number])) {
            $voting = $handshake;
            $record = $announced;
        }
        $voters = $record?->voters ?? $voting->initialPairs ?? [];
        return ($record === null || $record->term <= $picture->leadership->term)
            && array_any($voters, static fn (VoterPair $pair): bool => $pair->nodeId === $owner->nodeId && $pair->fileId === $voting->fileId)
            ? $voting : null;
    }

    /**
     * @param PeerNodeSession $owner Session of the node that states its mode
     * @return ?MembershipPlacement What the node stated on this very session, null while its copy is missing or stale
     */
    public function freshPlacementOf(PeerNodeSession $owner): ?MembershipPlacement
    {
        $copy = $this->copies[$owner->nodeId] ?? null;
        $picture = $copy?->isFreshFor($owner) === true ? $copy->picture : null;

        return $picture instanceof MembershipPicture ? $picture->placement : null;
    }

    /** @return ?MembershipVoting The local fact shared by the membership picture and handshakes */
    public function localVoting(): ?MembershipVoting
    {
        /** @var MembershipPicture $picture */
        $picture = $this->publisher->currentPicture();
        return $picture->voting;
    }

    /**
     * @param MembershipVoting $voting New local fact projected from a confirmed save or a local conflict
     * @throws ClusterException When the voting fact cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishVoting(MembershipVoting $voting): void
    {
        if ($this->localVoting() != $voting) {
            $this->publish(new MembershipChange($voting));
        }
    }

    /**
     * @internal Continue election delivery after earlier voting facts have visited their recipients.
     * @param Closure(): void $send Delivers an election frame if its term and route are still current
     * @param ?PeerNodeSession $recipient Exact recipient of an addressed vote reply
     * @throws ClusterException When the deferred sender fails
     * @throws RandomException When session cleanup cannot obtain entropy
     */
    public function afterVotingPublication(Closure $send, ?PeerNodeSession $recipient = null): void
    {
        try {
            if ($recipient === null) {
                $this->publisher->afterCurrent(static function (): void {}, complete: $send);
            } else {
                $this->publisher->afterCurrent($send, recipient: $recipient);
            }
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not deliver consensus after membership for {$this->localNodeId}", previous: $failure);
        }
    }

    /**
     * @param PeerNodeSession $owner Session of the node that names the state of its browser entrance
     * @return ?BrowserEntranceState What the node named on this very session, null for a node without an entrance and
     *                               while its copy is missing or stale
     */
    public function freshBrowserEntranceOf(PeerNodeSession $owner): ?BrowserEntranceState
    {
        $copy = $this->copies[$owner->nodeId] ?? null;
        $picture = $copy?->isFreshFor($owner) === true ? $copy->picture : null;

        return $picture instanceof MembershipPicture ? $picture->browserEntrance?->state : null;
    }

    /** @param PeerNodeSession $source Session whose membership copy is to be retired by the transport */
    public function markStale(PeerNodeSession $source): void
    {
        ($this->copies[$source->nodeId] ?? null)?->markStale($source);
    }

    /**
     * @param PeerNodeSession $source Fresh session to receive the current picture and subsequent changes
     * @throws ClusterException When the snapshot cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function subscribe(PeerNodeSession $source): void
    {
        try {
            $this->publisher->subscribe($source);
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish membership to {$source->nodeId}: {$failure->getMessage()}", previous: $failure);
        }
    }

    /**
     * @param ?string $successor Master chosen to campaign on departure
     * @throws ClusterException When the membership departure cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishLeaving(?string $successor): void
    {
        $this->publish(new MembershipChange(new MembershipLeaving($successor)));
    }

    /**
     * @param int $term Current term of the local consensus coordinator
     * @param bool $leads Whether the coordinator leads in that term
     * @throws ClusterException When the membership change cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishLeadership(int $term, bool $leads): void
    {
        /** @var MembershipPicture $picture */
        $picture = $this->publisher->snapshot()->picture;
        $current = $picture->leadership;
        if ($current === null || ($current->term === $term && $current->leads === $leads)) {
            return;
        }
        $this->publish(new MembershipChange(new MembershipLeadershipClaim($term, $leads)));
    }

    /**
     * The node publishes here once it has written an ordered mode to its disk.
     *
     * @param NodePlacementMode $mode Placement mode the local node is in
     * @param int $revision Number of the change that set the mode
     * @throws ClusterException When the membership change cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishPlacement(NodePlacementMode $mode, int $revision): void
    {
        /** @var MembershipPicture $picture */
        $picture = $this->publisher->snapshot()->picture;
        $current = $picture->placement;
        if ($current->mode === $mode && $current->revision === $revision) {
            return;
        }
        $this->publish(new MembershipChange(new MembershipPlacement($mode, $revision)));
    }

    /**
     * A state already in the picture is not published again.
     *
     * @param BrowserEntranceState $state State of the local browser entrance
     * @throws ClusterException When the membership change cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishBrowserEntrance(BrowserEntranceState $state): void
    {
        /** @var MembershipPicture $picture */
        $picture = $this->publisher->snapshot()->picture;
        if ($picture->browserEntrance?->state === $state) {
            return;
        }
        $this->publish(new MembershipChange(new MembershipBrowserEntrance($state)));
    }

    /**
     * @param PeerNodeEntry $entry Entry received directly from its owner or the local registry
     * @throws ClusterException When the membership change cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function publishNode(PeerNodeEntry $entry): void
    {
        $previous = $this->firstHand[$entry->nodeId] ?? null;
        if ($previous !== null && $previous->name === $entry->name && $previous->role === $entry->role
            && $previous->capabilities === $entry->capabilities && $previous->address?->toString() === $entry->address?->toString()
            && $previous->start === $entry->start) {
            return;
        }
        $this->firstHand[$entry->nodeId] = $entry;
        $this->publish(new MembershipChange($entry));
    }

    /**
     * @param MembershipChange $change Local fact to publish at the next version
     * @throws ClusterException When the publisher or its sender fails
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    private function publish(MembershipChange $change): void
    {
        try {
            $this->publisher->change($change);
        } catch (RandomException $fatal) {
            throw $fatal;
        } catch (Throwable $failure) {
            throw new ClusterException("Could not publish membership for {$this->localNodeId}: {$failure->getMessage()}", previous: $failure);
        }
    }
}
