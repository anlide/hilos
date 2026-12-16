<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;

/** Session identity and last accepted position exchanged during a peer handshake. */
final readonly class PeerHandshakeSession
{
    /** @var string Wire key for the session id */
    public const string FIELD_ID = 'id';

    /** @var string Wire key for the receive cursor */
    public const string FIELD_RECEIVED_THROUGH = 'receivedThrough';

    /**
     * @param string $id Sixteen hexadecimal digits identifying the session
     * @param int $receivedThrough Last accepted position, zero before the first payload
     * @throws PeerTransportException When the session id or receive position is invalid
     */
    public function __construct(public string $id, public int $receivedThrough)
    {
        self::validateId($id);
        if ($receivedThrough < 0) {
            throw new PeerTransportException('Peer handshake session receivedThrough must be nonnegative');
        }
    }

    /**
     * @param string $id Wire session identifier
     * @throws PeerTransportException When the identifier is not sixteen hexadecimal digits
     */
    public static function validateId(string $id): void
    {
        if (preg_match('/\A[0-9a-fA-F]{16}\z/', $id) !== 1) {
            throw new PeerTransportException('Peer handshake session id must contain exactly 16 hexadecimal digits');
        }
    }

    /** @return array<string, mixed> Session fields carried by the handshake */
    public function toArray(): array
    {
        return [self::FIELD_ID => $this->id, self::FIELD_RECEIVED_THROUGH => $this->receivedThrough];
    }

    /**
     * @param array<string, mixed> $data Decoded session fields
     * @return self Restored handshake session
     * @throws PeerTransportException When either field is missing or malformed
     */
    public static function fromArray(array $data): self
    {
        $id = $data[self::FIELD_ID] ?? null;
        $receivedThrough = $data[self::FIELD_RECEIVED_THROUGH] ?? null;
        if (!is_string($id) || !is_int($receivedThrough)) {
            throw new PeerTransportException('Peer handshake session requires a string id and integer receivedThrough');
        }

        return new self($id, $receivedThrough);
    }
}
