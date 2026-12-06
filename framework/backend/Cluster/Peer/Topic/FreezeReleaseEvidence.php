<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;

/** The release evidence of one freeze decision, independent of its occupied target. */
final class FreezeReleaseEvidence
{
    /** @var array<string|int, int> Highest released ordinal per issuer */
    public array $through {
        get => FreezePayloadRetirement::copy($this->issuers);
    }

    /** @var list<string> Exact releases in their original wire order */
    public array $legacy {
        get => FreezePayloadRetirement::copy($this->legacyIds);
    }

    /** @var array<string|int, int> Owned issuer map */
    private readonly array $issuers;

    /** @var list<string> Owned list of exact legacy releases */
    private readonly array $legacyIds;

    /** @var array<string, true> Exact opaque generations with explicit release evidence */
    private readonly array $legacyMembers;

    /**
     * @param array<string|int, int> $through Highest released ordinal per issuer, with PHP's numeric key conversion
     * @param list<string> $legacy Explicitly released opaque identifiers
     * @throws PeerTransportException When the release evidence is invalid
     */
    public function __construct(array $through, array $legacy)
    {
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
        FreezePayloadRetirement::release($this, $this->issuers, $this->legacyIds, $this->legacyMembers);
    }

    /** @return bool Whether the decision carries explicit releases */
    public function hasReleases(): bool
    {
        return $this->issuers !== [] || $this->legacyIds !== [];
    }

    /**
     * @param string $freezeId Locally occupied generation
     * @return bool Whether the evidence explicitly releases this generation
     */
    public function allowsRelease(string $freezeId): bool
    {
        $generation = FreezeGeneration::parse($freezeId);
        if ($generation === null) {
            return isset($this->legacyMembers[$freezeId]);
        }
        return ($this->issuers[$generation['issuer']] ?? 0) >= $generation['ordinal'];
    }
}
