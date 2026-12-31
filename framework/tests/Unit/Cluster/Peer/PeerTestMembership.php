<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\MembershipBrowserEntrance;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\MembershipPlacement;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\NodePlacementMode;

/** Versioned membership frames for a simulated peer. */
final class PeerTestMembership
{
    /**
     * @param list<PeerNodeEntry> $nodes Node entries present at the start of the session
     * @param ?MembershipLeadershipClaim $leadership Initial claim of the simulated peer
     * @param ?string $master Master publishing the topic, or null for a slave
     * @param int $version Number the publisher assigned to the picture
     * @return PeerTopicSnapshotDTO Complete picture offered by the peer
     */
    public static function snapshot(
        array $nodes = [], ?MembershipLeadershipClaim $leadership = null, ?string $master = null, int $version = 1,
    ): PeerTopicSnapshotDTO {
        $voting = $master === null ? null : PeerTestVoting::forRole($master);
        return new PeerTopicSnapshotDTO(PeerTopicName::Membership, $version, new MembershipPicture($nodes, $leadership, null, self::open(), $voting));
    }

    /** @return MembershipPlacement Placement mode of a peer nobody has blocked yet */
    public static function open(): MembershipPlacement
    {
        return new MembershipPlacement(NodePlacementMode::Open, 0);
    }

    /**
     * @param int $version Version assigned by the simulated peer
     * @param PeerNodeEntry|MembershipLeadershipClaim|MembershipLeaving|MembershipPlacement|MembershipBrowserEntrance|MembershipVoting $value New fact
     * @return PeerTopicChangeDTO Numbered membership change
     */
    public static function change(
        int $version,
        PeerNodeEntry|MembershipLeadershipClaim|MembershipLeaving|MembershipPlacement|MembershipBrowserEntrance|MembershipVoting $value,
    ): PeerTopicChangeDTO {
        return new PeerTopicChangeDTO(PeerTopicName::Membership, $version, new MembershipChange($value));
    }
}
