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
    case HostedAgents = 'hosted_agents';
    case PlacementView = 'placement_view';

    /** @return bool Whether a gap can be recovered on the current session */
    public function supportsResync(): bool
    {
        return $this === self::HostedAgents || $this === self::PlacementView;
    }

    /** @return string Receive order key for successive versions of the topic in one session */
    public function orderKey(): string
    {
        return 'topic:' . $this->value;
    }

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
            self::HostedAgents => HostedAgentsPicture::class,
            self::PlacementView => PlacementViewPicture::class,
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
            self::HostedAgents => HostedAgentsChange::class,
            self::PlacementView => PlacementViewChange::class,
        };
    }

    /**
     * @param PeerTopicPicture|PeerTopicChange|null $body Body selecting any content-dependent delivery
     * @return PeerFrameDelivery Session delivery for the topic publication
     */
    public function frameDelivery(PeerTopicPicture|PeerTopicChange|null $body = null): PeerFrameDelivery
    {
        return new PeerFrameDelivery(
            DeliveryClass::State,
            PeerLane::Control,
            afterWrites: match ($this) {
                self::RtClaims, self::RtClaimRefusals, self::HostedAgents => true,
                self::BrowserConnections => match (true) {
                    $body instanceof ConnectionsPicture => $body->carriesReassessment(),
                    $body instanceof ConnectionsChange => $body->carriesReassessment(),
                    default => false,
                },
                self::Membership, self::Freeze, self::SourceInterest, self::PlacementView => false,
            },
            orderGroups: $this->orderGroups(),
        );
    }

    /** @return list<PeerOrderGroup> Ordering shared with frames that depend on this topic */
    public function orderGroups(): array
    {
        return match ($this) {
            self::Membership => [PeerOrderGroup::Placement],
            self::Freeze => [PeerOrderGroup::ProtectedMode],
            self::RtClaimRefusals, self::HostedAgents => [PeerOrderGroup::Agent],
            self::BrowserConnections, self::RtClaims, self::SourceInterest, self::PlacementView => [],
        };
    }
}
