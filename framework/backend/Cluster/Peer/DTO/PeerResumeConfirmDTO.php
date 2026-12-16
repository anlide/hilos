<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** The dialer accepts the offered session on this connection. */
final class PeerResumeConfirmDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_resume_confirm';
    public const string FIELD_SESSION_ID = 'sessionId';

    /**
     * @param string $sessionId Session named by the handshake
     * @throws PeerTransportException When the session id is invalid
     */
    public function __construct(public readonly string $sessionId)
    {
        PeerHandshakeSession::validateId($sessionId);
    }

    /** @return PeerFrameDelivery Link-local handshake delivery */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Unguaranteed, PeerLane::Control, afterWrites: false, orderGroups: []);
    }

    /**
     * @param array<string, mixed> $data Decoded confirmation
     * @return static Restored confirmation
     * @throws PeerTransportException When a required field is absent or invalid
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(self::requireString($data, self::FIELD_SESSION_ID));
        } catch (InvalidFormatException $failure) {
            throw new PeerTransportException($failure->getMessage(), previous: $failure);
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, mixed> Link-local confirmation */
    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE, self::FIELD_SESSION_ID => $this->sessionId];
    }
}
