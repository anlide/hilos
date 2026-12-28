<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** The peer envelope supplies its own number and carries the worker's original deadline. */
final class PeerVisitClaimDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_visit_claim';

    /**
     * @param VisitClaimData $claim Dispatch on the requesting node
     * @param int $authorityTerm Leadership term being asked
     * @param ?int $deadlineAtMs Local cap for the outgoing transport envelope
     * @throws PeerTransportException When the dispatch lacks a cluster order
     */
    public function __construct(
        public readonly VisitClaimData $claim,
        public readonly int $authorityTerm,
        public readonly ?int $deadlineAtMs = null,
    ) {
        if ($claim->placementId === null || $authorityTerm < 0) {
            throw new PeerTransportException('Invalid visit placement or term');
        }
    }

    /** @return string Peer request type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery In order with the hosted facts for this agent */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, false, [PeerOrderGroup::Agent], VisitClaimData::DEADLINE_MS);
    }

    /** @return array<string, mixed> Claim under the addressed authority */
    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE] + $this->claim->toArray() + [self::FIELD_AUTHORITY_TERM => $this->authorityTerm];
    }

    /**
     * @param array<string, mixed> $data Received peer payload
     * @return static Request without the transport envelope
     * @throws PeerTransportException When the placement, dispatch or term is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(VisitClaimData::fromArray($data), self::readAuthorityTerm($data));
        } catch (InvalidFormatException $failure) {
            throw new PeerTransportException($failure->getMessage(), 0, $failure);
        }
    }
}
