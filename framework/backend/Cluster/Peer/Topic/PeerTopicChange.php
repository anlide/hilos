<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;

/** The change a topic owner publishes between two consecutive versions. */
interface PeerTopicChange
{
    /** @return array<string, mixed> Topic change on the wire */
    public function toArray(): array;

    /**
     * @param array<string, mixed> $data Change from the owner
     * @return static Restored change
     * @throws PeerTransportException When the change does not match the topic's format
     */
    public static function fromArray(array $data): static;
}
