<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;

/** The release evidence of one freeze decision, independent of its occupied target. */
final class FreezeReleaseEvidence
{
    /** @var array<string|int, int> Highest released ordinal per issuer */
    public array $through {
        get => iterator_to_array($this->issuerOrdinals());
    }

    /** @var list<string> Exact releases in their original wire order */
    public array $legacy {
        get => FreezePayloadRetirement::copy($this->legacyIds);
    }

    /** @var array<string|int, int>|FreezeIssuerHistory Owned issuer map */
    private readonly array|FreezeIssuerHistory $issuers;

    /** @var list<string> Owned list of exact legacy releases */
    private readonly array $legacyIds;

    /** @var array<string, true>|FreezeStringIndex Exact opaque generations with explicit release evidence */
    private readonly array|FreezeStringIndex $legacyMembers;

    /**
     * @param array<string|int, int>|FreezeWireStorage $through Highest released ordinal per issuer, with PHP's numeric key conversion
     * @param list<string>|FreezeWireStorage $legacy Explicitly released opaque identifiers
     * @throws PeerTransportException When the release evidence is invalid
     */
    public function __construct(array|FreezeWireStorage $through, array|FreezeWireStorage $legacy)
    {
        if ($through instanceof FreezeWireStorage || $legacy instanceof FreezeWireStorage) {
            if (!$through instanceof FreezeWireStorage || !$legacy instanceof FreezeWireStorage) {
                throw new PeerTransportException('Freeze releases require both prepared collections');
            }
            $this->issuers = $through->takeIssuers();
            $this->legacyIds = $legacy->takeItems(FreezeWireShape::ReleaseIds);
            $this->legacyMembers = $legacy->takeIndex(FreezeWireShape::ReleaseIds);
            return;
        }
        $issuers = [];
        foreach ($through as $issuer => $ordinal) {
            if (!FreezeGeneration::isIssuer((string) $issuer) || !is_int($ordinal) || $ordinal < 1) {
                throw new PeerTransportException('Freeze releasedThrough requires issuers and positive ordinals');
            }
            $issuers[$issuer] = $ordinal;
        }
        if (!array_is_list($legacy)) {
            throw new PeerTransportException('Freeze releasedLegacyIds requires a list of nonempty identifiers');
        }
        $ids = [];
        $members = [];
        foreach ($legacy as $id) {
            if (!is_string($id) || trim($id) === '') {
                throw new PeerTransportException('Freeze releasedLegacyIds requires a list of nonempty identifiers');
            }
            $ids[] = $id;
            $members[$id] = true;
        }
        $this->issuers = $issuers;
        $this->legacyIds = $ids;
        $this->legacyMembers = $members;
    }

    /** Hands historical storage to the retirement owner after the last reader leaves. */
    public function __destruct()
    {
        FreezePayloadRetirement::release(
            $this, is_array($this->issuers) ? $this->issuers : [], $this->legacyIds, is_array($this->legacyMembers) ? $this->legacyMembers : [],
        );
    }

    /** @return bool Whether the decision carries explicit releases */
    public function hasReleases(): bool
    {
        return $this->legacyIds !== [] || ($this->issuers instanceof FreezeIssuerHistory ? $this->issuers->hasOrdinals() : $this->issuers !== []);
    }

    /** @return Generator<string|int, int> The pinned issuer map in publication order */
    public function issuerOrdinals(): Generator
    {
        yield from $this->issuers instanceof FreezeIssuerHistory ? $this->issuers->ordinals() : $this->issuers;
    }

    /** @return Generator<int, string> The pinned opaque releases in publication order */
    public function legacyGenerations(): Generator
    {
        yield from $this->legacyIds;
    }

    /**
     * @param string $freezeId Occupied generation being explicitly released
     * @param Closure(Generator<int, ?int>): void $retire Owner of prepared collections
     * @return Generator<int, int, mixed, self> Paid preparation preserving existing release positions
     * @throws PeerTransportException When the prepared collections are invalid
     */
    public function withRelease(string $freezeId, Closure $retire): Generator
    {
        $generation = yield from FreezeGeneration::parsePrepared($freezeId);
        if ($generation === null) {
            $found = $this->legacyMembers instanceof FreezeStringIndex
                ? (yield from $this->legacyMembers->find($freezeId))
                : (yield from $this->provesRelease($freezeId));
            if ($found) {
                return $this;
            }
        } elseif ((yield from $this->issuerOrdinal($generation['issuer'])) >= $generation['ordinal']) {
            return $this;
        }

        $ordinals = (function () use ($generation): Generator {
            yield from $this->issuerOrdinals();
            if ($generation !== null) {
                yield $generation['issuer'] => $generation['ordinal'];
            }
        })();
        $ids = (function () use ($generation, $freezeId): Generator {
            yield from $this->legacyGenerations();
            if ($generation === null) {
                yield $freezeId;
            }
        })();

        return yield from $this->prepare($ordinals, $ids, $retire);
    }

    /**
     * @param self $previous Previously accepted releases
     * @param Closure(Generator<int, ?int>): void $retire Owner of prepared collections
     * @return Generator<int, int, mixed, self> Paid comparisons and a merged history if anything was missing
     * @throws PeerTransportException When the prepared collections are invalid
     */
    public function withKnownReleases(self $previous, Closure $retire): Generator
    {
        if ($previous === $this || !$previous->hasReleases()) {
            return $this;
        }
        if (!$this->hasReleases()) {
            return $previous;
        }
        if (yield from $previous->covers($this)) {
            return $previous;
        }
        if (yield from $this->covers($previous)) {
            return $this;
        }

        return yield from $this->merge($previous, $retire);
    }

    /**
     * @param self $other History whose evidence may already be included
     * @return Generator<int, int, mixed, bool> Paid membership checks and their result
     */
    private function covers(self $other): Generator
    {
        foreach ($other->issuerOrdinals() as $issuer => $ordinal) {
            if ((yield from $this->issuerOrdinal((string) $issuer)) < $ordinal) {
                return false;
            }
        }
        foreach ($other->legacyGenerations() as $id) {
            if ($this->legacyMembers instanceof FreezeStringIndex) {
                if (!(yield from $this->legacyMembers->find($id))) {
                    return false;
                }
            } else {
                yield from FreezePayloadRetirement::portions(strlen($id));
                if (!isset($this->legacyMembers[$id])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param string $freezeId Locally occupied generation
     * @return bool Whether the evidence explicitly releases this generation
     */
    public function allowsRelease(string $freezeId): bool
    {
        $generation = FreezeGeneration::parse($freezeId);
        if ($generation === null) {
            return $this->hasLegacyRelease($freezeId);
        }
        $lookup = $this->issuerOrdinal($generation['issuer']);
        foreach ($lookup as $_) {
        }

        return $lookup->getReturn() >= $generation['ordinal'];
    }

    /**
     * @param string $freezeId Observed generation checked by the replacement cursor
     * @return Generator<int, int, mixed, bool> Paid release lookup and exact verdict
     */
    public function provesRelease(string $freezeId): Generator
    {
        $generation = yield from FreezeGeneration::parsePrepared($freezeId);
        if ($generation !== null) {
            return (yield from $this->issuerOrdinal($generation['issuer'])) >= $generation['ordinal'];
        }
        if ($this->legacyMembers instanceof FreezeStringIndex) {
            return yield from $this->legacyMembers->find($freezeId);
        }
        yield from FreezePayloadRetirement::portions(strlen($freezeId));

        return isset($this->legacyMembers[$freezeId]);
    }

    /**
     * @param string $id Opaque generation to find in the received or locally prepared history
     * @return bool Whether that exact identifier was released
     */
    private function hasLegacyRelease(string $id): bool
    {
        return $this->legacyMembers instanceof FreezeStringIndex ? $this->legacyMembers->contains($id) : isset($this->legacyMembers[$id]);
    }

    /**
     * @param string $issuer Validated issuer whose released-through ordinal is needed
     * @return Generator<int, int, mixed, int> Paid lookup and the stored ordinal, or zero when absent
     */
    private function issuerOrdinal(string $issuer): Generator
    {
        if ($this->issuers instanceof FreezeIssuerHistory) {
            return yield from $this->issuers->ordinal($issuer);
        }
        yield from FreezePayloadRetirement::portions(strlen($issuer));

        return $this->issuers[$issuer] ?? 0;
    }

    /**
     * @param self $previous Historical proof with at least one fact absent from the incoming history
     * @param Closure(Generator<int, ?int>): void $retire Owner of the assembled or abandoned collections
     * @return Generator<int, int, mixed, self> Both histories, in incoming order followed by newly carried facts
     * @throws PeerTransportException When the prepared collections are invalid
     */
    private function merge(self $previous, Closure $retire): Generator
    {
        $ordinals = (function () use ($previous): Generator {
            yield from $this->issuerOrdinals();
            yield from $previous->issuerOrdinals();
        })();
        $ids = (function () use ($previous): Generator {
            yield from $this->legacyGenerations();
            yield from $previous->legacyGenerations();
        })();

        return yield from $this->prepare($ordinals, $ids, $retire);
    }

    /**
     * @param iterable<string|int, int> $ordinals Prepared issuer keys with their bounds, in original order
     * @param iterable<string> $ids Prepared opaque generation identifiers, in original order
     * @param Closure(Generator<int, ?int>): void $retire Owner of prepared collections
     * @return Generator<int, int, mixed, self> Paid construction of the published history and indexes
     * @throws PeerTransportException When the prepared collections are invalid
     */
    private function prepare(iterable $ordinals, iterable $ids, Closure $retire): Generator
    {
        $issuers = [];
        $longIssuers = null;
        $legacy = [];
        $members = new FreezeStringIndex($retire);
        try {
            foreach ($ordinals as $issuer => $ordinal) {
                $key = (string) $issuer;
                if ($longIssuers === null && strlen($key) > FreezePayloadRetirement::BYTES_PER_STEP) {
                    $longIssuers = new FreezeIssuerHistory($issuers, $retire);
                    $issuers = [];
                }
                if ($longIssuers === null) {
                    yield strlen($key);
                    $issuers[$issuer] = max($issuers[$issuer] ?? 0, $ordinal);
                } else {
                    yield from $longIssuers->include($key, $ordinal);
                }
            }
            foreach ($ids as $id) {
                if (!(yield from $members->include($id))) {
                    $legacy[] = $id;
                }
            }
            $through = new FreezeWireStorage(FreezeWireShape::Issuers, $longIssuers ?? $issuers, [], $retire);
            $exact = new FreezeWireStorage(FreezeWireShape::ReleaseIds, $legacy, $members->takePrepared(), $retire);
            $issuers = $legacy = [];
            $merged = new self($through, $exact);
            FreezePayloadRetirement::bind($merged, $retire);

            return $merged;
        } finally {
            if ($issuers !== [] || $legacy !== []) {
                FreezePayloadRetirement::release($this, $issuers, $legacy);
            }
        }
    }
}
