<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The window facts accepted by the leader for the target generation. */
final class FreezeWindow extends FreezePayload
{
    public const string FIELD_PASS_HASHES = FreezeWindowInitiator::FIELD_PASS_HASHES;
    public const string FIELD_ADMITTED_SESSION_TOKEN_HASHES = 'admittedSessionTokenHashes';
    public const string FIELD_CIRCLE = FreezeWindowInitiator::FIELD_CIRCLE;

    /** @var list<string> Accepted pass hashes */
    public readonly array $passHashes;

    /** @var list<string> Accepted session hashes */
    public readonly array $admittedSessionTokenHashes;

    /** @var array<string, true>|FreezeStringIndex Accepted codes indexed during reduction or receive */
    private readonly array|FreezeStringIndex $passes;

    /** @var array<string, true>|FreezeStringIndex Accepted code admissions indexed during reduction or receive */
    private readonly array|FreezeStringIndex $admissions;

    /**
     * @param list<string>|FreezeHashSet|FreezeWireStorage $passHashes Accepted passes or a prepared list from validated facts
     * @param list<string>|FreezeHashSet|FreezeWireStorage $admittedSessionTokenHashes Accepted sessions or a prepared list from validated facts
     * @param ?FreezeCircle $circle Accepted photograph if taken
     * @throws PeerTransportException When a hash set is invalid
     */
    public function __construct(
        array|FreezeHashSet|FreezeWireStorage $passHashes,
        array|FreezeHashSet|FreezeWireStorage $admittedSessionTokenHashes,
        public readonly ?FreezeCircle $circle,
    ) {
        $passes = $passHashes instanceof FreezeHashSet ? $passHashes->takeIndex() : [];
        $this->passHashes = $passHashes instanceof FreezeHashSet ? $passHashes->takeHashes() : self::uniqueHashes($passHashes, $passes);
        $this->passes = $passes;
        $admissions = $admittedSessionTokenHashes instanceof FreezeHashSet ? $admittedSessionTokenHashes->takeIndex() : [];
        $this->admittedSessionTokenHashes = $admittedSessionTokenHashes instanceof FreezeHashSet
            ? $admittedSessionTokenHashes->takeHashes() : self::uniqueHashes($admittedSessionTokenHashes, $admissions);
        $this->admissions = $admissions;
    }

    public function __destruct()
    {
        FreezePayloadRetirement::release(
            $this, $this->passHashes, $this->admittedSessionTokenHashes,
            is_array($this->passes) ? $this->passes : [], is_array($this->admissions) ? $this->admissions : [],
        );
    }

    /**
     * @param string $hash Code in a contribution for this verification window
     * @return Generator<int, int, mixed, bool> Paid membership lookup against the accepted codes
     */
    public function hasPass(string $hash): Generator
    {
        if ($this->passes instanceof FreezeStringIndex) {
            return yield from $this->passes->find($hash);
        }
        yield from FreezePayloadRetirement::portions(strlen($hash));

        return isset($this->passes[$hash]);
    }

    /**
     * @param string $hash Fixed-size code already proved on the admission cursor
     * @return bool Whether that code still belongs to this accepted window
     */
    public function hasShortPass(string $hash): bool
    {
        return strlen($hash) <= FreezePayloadRetirement::BYTES_PER_STEP
            && ($this->passes instanceof FreezeStringIndex ? $this->passes->contains($hash) : isset($this->passes[$hash]));
    }

    /**
     * @param string $hash Session considered for reassessment
     * @return bool Whether the accepted target includes its code admission
     */
    public function admits(string $hash): bool
    {
        return $this->admissions instanceof FreezeStringIndex ? $this->admissions->contains($hash) : isset($this->admissions[$hash]);
    }

    /** @return array<string, mixed> Accepted window facts on the wire */
    public function toArray(): array
    {
        return [
            self::FIELD_PASS_HASHES => $this->passHashes,
            self::FIELD_ADMITTED_SESSION_TOKEN_HASHES => $this->admittedSessionTokenHashes,
            self::FIELD_CIRCLE => $this->circle?->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded accepted window
     * @return static Restored accepted window
     * @throws PeerTransportException When the window is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $circle = self::requireNullableArray($data, self::FIELD_CIRCLE);
            return new static(
                self::requireArray($data, self::FIELD_PASS_HASHES),
                self::requireArray($data, self::FIELD_ADMITTED_SESSION_TOKEN_HASHES),
                $circle === null ? null : FreezeCircle::fromArray($circle),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
