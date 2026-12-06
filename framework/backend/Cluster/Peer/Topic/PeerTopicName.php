<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Socket\DeliveryClass;

/** A versioned picture published by a node to its peers. */
enum PeerTopicName: string
{
    case Membership = 'membership';
    case Freeze = 'freeze';
    case BrowserConnections = 'browser_connections';
    case RtClaims = 'rt_claims';
    case RtClaimRefusals = 'rt_claim_refusals';
    case SourceInterest = 'source_interest';

    /** @return class-string<PeerTopicPicture> The picture type on this topic */
    public function pictureClass(): string
    {
        return match ($this) {
            self::Membership => MembershipPicture::class,
            self::Freeze => FreezePicture::class,
            self::BrowserConnections => ConnectionsPicture::class,
            self::RtClaims => RtClaimsPicture::class,
            self::RtClaimRefusals => RtClaimRefusalsPicture::class,
            self::SourceInterest => SourceInterestPicture::class,
        };
    }

    /** @return class-string<PeerTopicChange> The change type on this topic */
    public function changeClass(): string
    {
        return match ($this) {
            self::Membership => MembershipChange::class,
            self::Freeze => FreezeChange::class,
            self::BrowserConnections => ConnectionsChange::class,
            self::RtClaims => RtClaimsChange::class,
            self::RtClaimRefusals => RtClaimRefusalsChange::class,
            self::SourceInterest => SourceInterestChange::class,
        };
    }

    /** @return PeerFrameDelivery Session delivery shared by a topic's snapshots and changes */
    public function frameDelivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(
            DeliveryClass::State,
            PeerLane::Control,
            afterWrites: $this === self::RtClaims || $this === self::RtClaimRefusals,
            orderGroups: $this->orderGroups(),
        );
    }

    /** @return list<PeerOrderGroup> Ordering shared with frames that depend on this topic */
    public function orderGroups(): array
    {
        return match ($this) {
            self::Membership => [PeerOrderGroup::Placement],
            self::Freeze => [PeerOrderGroup::ProtectedMode],
            self::RtClaimRefusals => [PeerOrderGroup::Agent],
            self::BrowserConnections, self::RtClaims, self::SourceInterest => [],
        };
    }
}
