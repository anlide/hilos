<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The verifier photograph, including a photograph with no people or sessions. */
final class FreezeCircle extends FreezePayload
{
    public const string FIELD_NAMED_COUNT = 'namedCount';
    public const string FIELD_SESSION_TOKEN_HASHES = 'sessionTokenHashes';

    /** @var list<string> Photographed session hashes */
    public readonly array $sessionTokenHashes;

    /** @var array<string, true>|FreezeStringIndex Membership prepared while validating the photograph */
    private readonly array|FreezeStringIndex $members;

    /**
     * @param int $namedCount Number of named verifiers
     * @param list<string>|FreezeWireStorage $sessionTokenHashes Sessions captured in the photograph
     * @throws PeerTransportException When the count or session set is invalid
     */
    public function __construct(public readonly int $namedCount, array|FreezeWireStorage $sessionTokenHashes)
    {
        if ($namedCount < 0) {
            throw new PeerTransportException('Freeze circle requires a nonnegative named count');
        }
        $members = [];
        $this->sessionTokenHashes = self::uniqueHashes($sessionTokenHashes, $members);
        $this->members = $members;
    }

    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->sessionTokenHashes, is_array($this->members) ? $this->members : []);
    }

    /**
     * @param string $hash Session considered for reassessment
     * @return bool Whether a named circle includes the session
     */
    public function admits(string $hash): bool
    {
        return $this->namedCount > 0
            && ($this->members instanceof FreezeStringIndex ? $this->members->contains($hash) : isset($this->members[$hash]));
    }

    /** @return array<string, mixed> Photograph on the wire */
    public function toArray(): array
    {
        return [
            self::FIELD_NAMED_COUNT => $this->namedCount,
            self::FIELD_SESSION_TOKEN_HASHES => $this->sessionTokenHashes,
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded photograph
     * @return static Restored photograph
     * @throws PeerTransportException When the photograph is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(
                self::requireInt($data, self::FIELD_NAMED_COUNT),
                self::requireArray($data, self::FIELD_SESSION_TOKEN_HASHES),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
