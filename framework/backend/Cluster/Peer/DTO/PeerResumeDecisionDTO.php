<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** The acceptor decides whether the confirmed connection can take the session. */
final class PeerResumeDecisionDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_resume_decision';
    public const string FIELD_ACCEPTED = 'accepted';

    /**
     * @param string $sessionId Session named by the handshake
     * @param bool $accepted Whether the confirmed candidate can take the session
     * @throws PeerTransportException When the session id is invalid
     */
    public function __construct(public readonly string $sessionId, public readonly bool $accepted)
    {
        PeerHandshakeSession::validateId($sessionId);
    }

    /** @return PeerFrameDelivery Link-local handshake delivery */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /**
     * @param array<string, mixed> $data Decoded decision
     * @return static Restored decision
     * @throws PeerTransportException When a required field is absent or invalid
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(
                self::requireString($data, PeerResumeConfirmDTO::FIELD_SESSION_ID),
                self::requireBool($data, self::FIELD_ACCEPTED),
            );
        } catch (InvalidFormatException $failure) {
            throw new PeerTransportException($failure->getMessage(), previous: $failure);
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, mixed> Link-local decision */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            PeerResumeConfirmDTO::FIELD_SESSION_ID => $this->sessionId,
            self::FIELD_ACCEPTED => $this->accepted,
        ];
    }
}
