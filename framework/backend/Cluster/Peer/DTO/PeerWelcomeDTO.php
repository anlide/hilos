<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Socket\DeliveryClass;

/**
 * Handshake frame the accepting node sends back to acknowledge a hello.
 *
 * It carries the accepting node's verdict on the link, decided on the hello: whether the link becomes the working
 * one of the node session. A refusal still carries a session offer and the acceptor's byte limits.
 */
final class PeerWelcomeDTO extends PeerHandshakeDTO
{
    /** @var string Wire message type for the welcome frame */
    public const string MESSAGE_TYPE = 'peer_welcome';

    /** @var string Payload key: whether the link becomes the working one */
    public const string FIELD_KEEP_NEW = 'keepNew';

    /**
     * @param int $protocolVersion Sender peer wire-protocol version
     * @param string $nodeId Sender self-declared node id
     * @param string $name Sender readable node name
     * @param NodeRole $role Sender self-declared role
     * @param list<string> $capabilities Sender declared capability tags
     * @param array<string, string> $markers Sender markers, one value per kind ({@see PeerMarkers})
     * @param string $start Sender's master process start
     * @param PeerHandshakeLimits $limits Sender's effective transport byte limits
     * @param bool $keepNew Whether the accepting node keeps this link as the working one
     * @param ?MembershipVoting $voting Sender voter fact, null for a slave
     * @param ?PeerAddress $address Sender advertised address, or null when none is advertised
     * @param int $knownTerm Highest leader term the sender knows, or zero when it knows none
     * @param ?PeerHandshakeSession $session Session the accepting node offers
     */
    public function __construct(
        int $protocolVersion,
        string $nodeId,
        string $name,
        NodeRole $role,
        array $capabilities,
        array $markers,
        string $start,
        PeerHandshakeLimits $limits,
        public readonly bool $keepNew,
        ?MembershipVoting $voting,
        ?PeerAddress $address = null,
        int $knownTerm = 0,
        ?PeerHandshakeSession $session = null,
    ) {
        parent::__construct(
            $protocolVersion, $nodeId, $name, $role, $capabilities, $markers, $start, $limits, $voting, $address, $knownTerm, $session,
        );
    }

    /**
     * Returns the wire message type of this frame.
     *
     * @return string Message type
     */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /**
     * @return PeerFrameDelivery Delivery of the welcome frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /**
     * Serializes the welcome to its wire array.
     *
     * @return array<string, mixed> Frame payload
     */
    public function toArray(): array
    {
        return [...parent::toArray(), self::FIELD_KEEP_NEW => $this->keepNew];
    }

    /** @return bool Always true: a welcome names the session the accepting node offers, a refusal too */
    protected static function sessionRequired(): bool
    {
        return true;
    }

    /**
     * Builds the welcome from the shared fields and reads its verdict, which the frame cannot go without.
     *
     * @param array<string, mixed> $data Frame payload
     * @param int $protocolVersion Sender peer wire-protocol version
     * @param string $nodeId Sender self-declared node id
     * @param string $name Sender readable node name
     * @param NodeRole $role Sender self-declared role
     * @param list<string> $capabilities Sender declared capability tags
     * @param array<string, string> $markers Sender markers, one value per kind
     * @param string $start Sender's master process start
     * @param PeerHandshakeLimits $limits Sender's effective transport byte limits
     * @param ?MembershipVoting $voting Sender voter fact, null for a slave
     * @param ?PeerAddress $address Sender advertised address, or null when none is advertised
     * @param int $knownTerm Highest leader term the sender knows, or zero when it knows none
     * @param ?PeerHandshakeSession $session Session the accepting node offers
     * @return static Restored welcome
     * @throws PeerTransportException When the verdict is missing or not a boolean
     */
    protected static function restore(
        array $data,
        int $protocolVersion,
        string $nodeId,
        string $name,
        NodeRole $role,
        array $capabilities,
        array $markers,
        string $start,
        PeerHandshakeLimits $limits,
        ?MembershipVoting $voting,
        ?PeerAddress $address,
        int $knownTerm,
        ?PeerHandshakeSession $session,
    ): static {
        $keepNew = $data[self::FIELD_KEEP_NEW] ?? null;
        if (!is_bool($keepNew)) {
            throw new PeerTransportException('Peer welcome requires a boolean keepNew');
        }

        return new static(
            $protocolVersion, $nodeId, $name, $role, $capabilities, $markers, $start, $limits, $keepNew, $voting, $address, $knownTerm, $session,
        );
    }
}
