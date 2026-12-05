<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;

/** The accept keys of the browser connections on the topic owner's node. */
final class ConnectionsPicture extends BaseDTO implements PeerTopicPicture
{
    public const string FIELD_ACCEPT_KEYS = 'acceptKeys';

    /** @param list<string> $acceptKeys Connections held by the owner */
    public function __construct(public readonly array $acceptKeys)
    {
    }

    /**
     * @param PeerTopicChange $change Openings and closings since this picture
     * @return self Connections at the next version
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self
    {
        if (!$change instanceof ConnectionsChange) {
            throw new PeerTransportException('Connections picture requires a connections change');
        }

        $keys = array_unique([...$this->acceptKeys, ...$change->opened]);
        return new self(array_values(array_diff($keys, $change->closed)));
    }

    /** @return array<string, mixed> Complete connection picture */
    public function toArray(): array
    {
        return [self::FIELD_ACCEPT_KEYS => $this->acceptKeys];
    }

    /**
     * @param array<string, mixed> $data Complete picture from the owner
     * @return static Restored connection picture
     * @throws PeerTransportException When the accept keys cannot be read
     */
    public static function fromArray(array $data): static
    {
        return new static(PeerDTO::readAcceptKeys($data, self::FIELD_ACCEPT_KEYS, 'picture'));
    }
}
