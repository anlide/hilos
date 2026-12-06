<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** Hashed access rights from the leader's slave catch-up snapshot. */
final class FreezeWindowSnapshot extends FreezePayload
{
    public const string FIELD_PASS_HASHES = 'passHashes';
    public const string FIELD_ADMITTED_SESSION_TOKEN_HASHES = 'admittedSessionTokenHashes';
    public const string FIELD_CIRCLE_NAMED_COUNT = 'circleNamedCount';
    public const string FIELD_CIRCLE_SESSION_TOKEN_HASHES = 'circleSessionTokenHashes';

    /** @var list<string> Minted pass hashes */
    public array $passHashes {
        get => FreezePayloadRetirement::copy($this->passes);
    }

    /** @var list<string> Admitted browser session hashes */
    public array $admittedSessionTokenHashes {
        get => FreezePayloadRetirement::copy($this->admissions);
    }

    /** @var list<string> Existing circle session hashes */
    public array $circleSessionTokenHashes {
        get => FreezePayloadRetirement::copy($this->circle);
    }

    /** @var list<string> Owned list of passes */
    private readonly array $passes;

    /** @var list<string> Owned list of admissions */
    private readonly array $admissions;

    /** @var list<string> Owned list of circle sessions */
    private readonly array $circle;

    /**
     * @param list<string> $passHashes Minted pass hashes
     * @param list<string> $admittedSessionTokenHashes Admitted browser session hashes
     * @param int $circleNamedCount People named by the existing photograph
     * @param list<string> $circleSessionTokenHashes Existing circle session hashes
     * @throws PeerTransportException When the count or hash lists are invalid
     */
    public function __construct(
        array $passHashes,
        array $admittedSessionTokenHashes,
        public readonly int $circleNamedCount,
        array $circleSessionTokenHashes,
    ) {
        if ($circleNamedCount < 0) {
            throw new PeerTransportException('Freeze window requires a nonnegative circle count');
        }
        $this->passes = self::ownHashes($passHashes);
        $this->admissions = self::ownHashes($admittedSessionTokenHashes);
        $this->circle = self::ownHashes($circleSessionTokenHashes);
    }

    /** Hands the three rights lists to their owner for paid retirement. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->passes, $this->admissions, $this->circle);
    }

    /** @return bool Whether the slave snapshot proves a photograph exists */
    public function hasCircleEvidence(): bool
    {
        return $this->circleNamedCount > 0 || $this->circle !== [];
    }

    /** @return array<string, mixed> Window rights on the wire */
    public function toArray(): array
    {
        return [
            self::FIELD_PASS_HASHES => $this->passHashes,
            self::FIELD_ADMITTED_SESSION_TOKEN_HASHES => $this->admittedSessionTokenHashes,
            self::FIELD_CIRCLE_NAMED_COUNT => $this->circleNamedCount,
            self::FIELD_CIRCLE_SESSION_TOKEN_HASHES => $this->circleSessionTokenHashes,
        ];
    }

    /**
     * @param array<string, mixed> $data Leader's slave catch-up rights
     * @return static Restored window snapshot
     * @throws PeerTransportException When a count or hash list is missing or invalid
     */
    public static function fromArray(array $data): static
    {
        try {
            return new static(
                self::requireArray($data, self::FIELD_PASS_HASHES),
                self::requireArray($data, self::FIELD_ADMITTED_SESSION_TOKEN_HASHES),
                self::requireInt($data, self::FIELD_CIRCLE_NAMED_COUNT),
                self::requireArray($data, self::FIELD_CIRCLE_SESSION_TOKEN_HASHES),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }

    /**
     * @param array<array-key, mixed> $hashes Native list of rights
     * @return list<string> Validated list with its own storage
     * @throws PeerTransportException When the list or a hash is invalid
     */
    private static function ownHashes(array $hashes): array
    {
        if (!array_is_list($hashes)) {
            throw new PeerTransportException('Freeze window requires lists of nonempty hashes');
        }
        $owned = [];
        foreach ($hashes as $hash) {
            if (!is_string($hash) || trim($hash) === '') {
                throw new PeerTransportException('Freeze window requires lists of nonempty hashes');
            }
            $owned[] = $hash;
        }
        return $owned;
    }
}
