<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;

/** Replaces both collection lists together. */
final class SourceInterestChange extends BaseDTO implements PeerTopicChange
{
    /** @param SourceInterestPicture $picture New complete reader interest */
    public function __construct(public readonly SourceInterestPicture $picture)
    {
    }

    /** @return array<string, mixed> Both replacement lists on the wire */
    public function toArray(): array
    {
        return $this->picture->toArray();
    }

    /**
     * @param array<string, mixed> $data Replacement lists from the owner
     * @return static Restored change
     * @throws PeerTransportException When either collection list is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(SourceInterestPicture::fromArray($data));
    }
}
