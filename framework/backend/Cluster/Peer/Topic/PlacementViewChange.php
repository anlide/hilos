<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;

/** Replaces the complete placement view, including clearing it. */
final class PlacementViewChange extends PlacementTopicPayload implements PeerTopicChange
{
    /** @param PlacementViewPicture $picture New complete picture */
    public function __construct(public readonly PlacementViewPicture $picture)
    {
    }

    /**
     * @param array<string, mixed> $data Replacement picture from the topic owner
     * @return static Restored replacement
     * @throws PeerTransportException When the required nullable view is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(PlacementViewPicture::fromArray($data));
    }

    /** @return array<string, mixed> The replacement view or explicit null */
    public function toArray(): array
    {
        return $this->picture->toArray();
    }
}
