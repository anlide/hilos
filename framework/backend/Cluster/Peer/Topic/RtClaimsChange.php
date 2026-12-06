<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;

/** Replaces all claims previously asserted by this topic owner. */
final class RtClaimsChange extends BaseDTO implements PeerTopicChange
{
    public readonly RtClaimsPicture $picture;

    /** @param list<PeerRtClaimEntry> $claims All claims currently asserted by this node */
    public function __construct(public readonly array $claims)
    {
        $this->picture = new RtClaimsPicture($claims);
    }

    /** @return array<string, mixed> Replacement RT claims on the wire */
    public function toArray(): array
    {
        return [RtClaimsPicture::FIELD_CLAIMS => array_map(static fn (PeerRtClaimEntry $entry): array => $entry->toArray(), $this->claims)];
    }

    /**
     * @param array<string, mixed> $data Change from the owner
     * @return static Restored replacement claims
     * @throws PeerTransportException When the claim list or an entry is malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(RtClaimsPicture::readClaims($data));
    }
}
