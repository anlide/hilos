<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;

/** The complete picture a topic owner publishes at one version. */
interface PeerTopicPicture
{
    /**
     * @param PeerTopicChange $change Next change for this picture's topic
     * @return self Complete picture after the change
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self;

    /** @return array<string, mixed> Complete picture on the wire */
    public function toArray(): array;

    /**
     * @param array<string, mixed> $data Complete picture from the owner
     * @return static Restored picture
     * @throws PeerTransportException When the picture does not match the topic's format
     */
    public static function fromArray(array $data): static;
}
