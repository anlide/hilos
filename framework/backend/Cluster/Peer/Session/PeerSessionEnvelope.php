<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Hilos\Core\Exception\InvalidArgumentException;

/** A numbered peer payload or a standalone acknowledgment of received payloads. */
final class PeerSessionEnvelope
{
    /**
     * @param ?int $sequence Payload position in the sender's session, null for a standalone acknowledgment
     * @param int $acknowledged Last position the sender has received from its peer
     * @param ?string $payload Bytes carried at this position, null for a standalone acknowledgment
     */
    private function __construct(
        public readonly ?int $sequence,
        public readonly int $acknowledged,
        public readonly ?string $payload,
    ) {
    }

    /**
     * @param int $sequence Payload position, starting at one
     * @param int $acknowledged Last received position, zero before the first receipt
     * @param string $payload Bytes for the receiving session's owner
     * @return self Numbered payload with the sender's current acknowledgment
     * @throws InvalidArgumentException If either position is outside its range
     */
    public static function numbered(int $sequence, int $acknowledged, string $payload): self
    {
        if ($sequence < 1 || $acknowledged < 0) {
            throw new InvalidArgumentException("Invalid peer session positions (sequence {$sequence}, acknowledged {$acknowledged})");
        }
        return new self($sequence, $acknowledged, $payload);
    }

    /**
     * @param int $acknowledged Last received position, starting at one
     * @return self Standalone acknowledgment
     * @throws InvalidArgumentException If the position does not acknowledge a payload
     */
    public static function acknowledgement(int $acknowledged): self
    {
        if ($acknowledged < 1) {
            throw new InvalidArgumentException("Invalid standalone peer acknowledgment {$acknowledged}");
        }
        return new self(null, $acknowledged, null);
    }

    /** @return bool Whether this envelope carries only an acknowledgment */
    public function isAcknowledgementOnly(): bool
    {
        return $this->sequence === null;
    }
}
