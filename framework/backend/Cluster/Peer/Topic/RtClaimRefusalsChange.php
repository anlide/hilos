<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;

/** Replaces the leader's previous set of RT claim refusals for this recipient. */
final class RtClaimRefusalsChange extends BaseDTO implements PeerTopicChange
{
    public readonly RtClaimRefusalsPicture $picture;

    /** @var list<RtClaimRefusal> Complete replacement, owned by the picture */
    public array $refusals {
        get => $this->picture->refusals;
    }

    /** @param list<RtClaimRefusal> $refusals All current refusals for this recipient */
    public function __construct(array $refusals)
    {
        $this->picture = new RtClaimRefusalsPicture($refusals);
    }

    /** @return array<string, mixed> Replacement refusals on the wire */
    public function toArray(): array
    {
        return $this->picture->toArray();
    }

    /**
     * @param array<string, mixed> $data Change from the leader
     * @return static Restored replacement refusals
     * @throws PeerTransportException When the refusal list or an entry is malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(RtClaimRefusalsPicture::readRefusals($data));
    }
}
