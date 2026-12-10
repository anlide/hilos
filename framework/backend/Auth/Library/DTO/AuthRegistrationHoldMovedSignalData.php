<?php

declare(strict_types=1);

namespace Hilos\Auth\Library\DTO;

use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/**
 * Users library → session holder: this session's registration hold now stands on THAT address (HIL-2560).
 *
 * A session holds one registration at a time, so the hold taken on a new address has already
 * evicted the older one by the time this frame is sent. What the eviction cannot do is tell the
 * tabs still standing on the older address, and those are the holder's: it sends them back to
 * the address field and lets go of what they waited on
 * ({@see AbstractSessionsLibraryAgent::AGENT_SIGNALS}).
 *
 * The payload states where the hold stands now - the session and the address - and names the
 * connection that asked, which is answered by its own action reply and is never told twice.
 */
final class AuthRegistrationHoldMovedSignalData extends BaseDTO implements SignalDataInterface
{
    /**
     * @param string $sessionToken Session token whose registration hold moved
     * @param string $identifier Normalized identifier the hold stands on now
     * @param string $initiatorAcceptKey Accept key of the connection that took the hold
     */
    public function __construct(
        public readonly string $sessionToken,
        public readonly string $identifier,
        public readonly string $initiatorAcceptKey,
    ) {
    }

    /**
     * Convert DTO to array for transport.
     *
     * @return array<string, mixed> DTO data as array
     */
    public function toArray(): array
    {
        return [
            'sessionToken' => $this->sessionToken,
            'identifier' => $this->identifier,
            'initiatorAcceptKey' => $this->initiatorAcceptKey,
        ];
    }

    /**
     * Create DTO from array.
     *
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When the payload names no session, no address, or no connection
     */
    public static function fromArray(array $data): static
    {
        return new static(
            sessionToken: self::requireString($data, 'sessionToken'),
            identifier: self::requireString($data, 'identifier'),
            initiatorAcceptKey: self::requireString($data, 'initiatorAcceptKey'),
        );
    }
}
