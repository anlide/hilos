<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;
use stdClass;

/** Authority at a term: one target together with all explicit release evidence. */
final class FreezeIntent extends FreezePayload
{
    public const string FIELD_TERM = 'term';
    public const string FIELD_TARGET = 'target';
    public const string FIELD_RELEASED_THROUGH = 'releasedThrough';
    public const string FIELD_RELEASED_LEGACY_IDS = 'releasedLegacyIds';

    /** @var array<string|int, int> Highest released ordinal for each issuer on the wire */
    public array $releasedThrough {
        get => $this->releases->through;
    }

    /** @var list<string> Exact opaque releases on the wire */
    public array $releasedLegacyIds {
        get => $this->releases->legacy;
    }

    public readonly FreezeReleaseEvidence $releases;

    public readonly FreezeIntentPosition $position;

    /**
     * @param int $term Positive term of the leadership claim
     * @param ?FreezeTarget $target Desired occupied generation, if any
     * @param array<string|int, int>|FreezeReleaseEvidence $releasedThrough Highest released ordinal per issuer or prepared evidence
     * @param list<string> $releasedLegacyIds Explicitly released opaque identifiers when supplying the issuer map
     * @throws PeerTransportException When the term or release evidence is invalid
     */
    public function __construct(
        public readonly int $term,
        public readonly ?FreezeTarget $target,
        array|FreezeReleaseEvidence $releasedThrough,
        array $releasedLegacyIds = [],
    ) {
        if ($term < 1) {
            throw new PeerTransportException('Freeze intent requires a positive term');
        }
        if ($releasedThrough instanceof FreezeReleaseEvidence && $releasedLegacyIds !== []) {
            throw new PeerTransportException('Freeze intent requires one source of release evidence');
        }
        $this->releases = $releasedThrough instanceof FreezeReleaseEvidence
            ? $releasedThrough : new FreezeReleaseEvidence($releasedThrough, $releasedLegacyIds);
        $this->position = new FreezeIntentPosition($term, $target?->descriptor->freezeId, $target?->descriptor->operation);
    }

    /**
     * @param string $freezeId Locally occupied generation
     * @return bool Whether this intent contains the explicit evidence needed to lift this generation
     */
    public function allowsRelease(string $freezeId): bool
    {
        return $this->releases->allowsRelease($freezeId);
    }

    /**
     * @param string $freezeId Generation for which an explicit release was decided
     * @param ?FreezeTarget $target Target to publish in the same intent
     * @return self Intent with the accumulated release evidence and the supplied target
     * @throws PeerTransportException When the generation is empty
     */
    public function withRelease(string $freezeId, ?FreezeTarget $target): self
    {
        $through = $this->releasedThrough;
        $legacy = $this->releasedLegacyIds;
        $generation = FreezeGeneration::parse($freezeId);
        if ($generation !== null) {
            $issuer = $generation['issuer'];
            $through[$issuer] = max($through[$issuer] ?? 0, $generation['ordinal']);
        } elseif (!in_array($freezeId, $legacy, true)) {
            $legacy[] = $freezeId;
        }
        return new self($this->term, $target, $through, $legacy);
    }

    /**
     * @param string $freezeId Occupied generation being explicitly released
     * @param Closure(Generator<int, ?int>): void $retire Owner of prepared collections
     * @return Generator<int, int, mixed, self> Paid preparation of this decision with the release
     * @throws PeerTransportException When the prepared collections are invalid
     */
    public function withPreparedRelease(string $freezeId, Closure $retire): Generator
    {
        $releases = yield from $this->releases->withRelease($freezeId, $retire);

        return $releases === $this->releases ? $this : new self($this->term, $this->target, $releases);
    }

    /**
     * @param self $previous Previously accepted evidence, including releases from older terms
     * @param Closure(Generator<int, ?int>): void $retire Owner of prepared evidence
     * @return Generator<int, int, mixed, self> Paid comparisons followed by this decision with both sets of explicit releases
     * @throws PeerTransportException When the combined evidence is invalid
     */
    public function withKnownReleases(self $previous, Closure $retire): Generator
    {
        $releases = yield from $this->releases->withKnownReleases($previous->releases, $retire);

        return $releases === $this->releases ? $this : new self($this->term, $this->target, $releases);
    }

    /** @return array<string, mixed> Target and release evidence on the wire */
    public function toArray(): array
    {
        return [
            self::FIELD_TERM => $this->term,
            self::FIELD_TARGET => $this->target?->toArray(),
            self::FIELD_RELEASED_THROUGH => (object) $this->releasedThrough,
            self::FIELD_RELEASED_LEGACY_IDS => $this->releasedLegacyIds,
        ];
    }

    /**
     * @param array<string, mixed> $data Intent as an associative array or reconstructed from JSON
     * @return static Restored target and release evidence
     * @throws PeerTransportException When the intent or release evidence is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $target = self::requireNullableArray($data, self::FIELD_TARGET);
            $through = $data[self::FIELD_RELEASED_THROUGH] ?? null;
            if (!$through instanceof stdClass && (!is_array($through) || ($through !== [] && array_is_list($through)))) {
                throw new PeerTransportException('Freeze releasedThrough requires a map of issuers to ordinals');
            }
            return new static(
                self::requireInt($data, self::FIELD_TERM),
                $target === null ? null : FreezeTarget::fromArray($target),
                (array) $through,
                self::requireArray($data, self::FIELD_RELEASED_LEGACY_IDS),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}
