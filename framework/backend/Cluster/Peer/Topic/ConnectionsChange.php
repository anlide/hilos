<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;

/** Connections the topic owner gained and lost at one version. */
final class ConnectionsChange extends BaseDTO implements PeerTopicChange
{
    public const string FIELD_OPENED = 'opened';
    public const string FIELD_CLOSED = 'closed';

    /**
     * @param list<string> $opened Newly held accept keys
     * @param list<string> $closed Accept keys the owner no longer holds
     */
    public function __construct(public readonly array $opened, public readonly array $closed)
    {
    }

    /** @return array<string, mixed> Change to the owner's connection picture */
    public function toArray(): array
    {
        return [self::FIELD_OPENED => $this->opened, self::FIELD_CLOSED => $this->closed];
    }

    /**
     * @param array<string, mixed> $data Change from the owner
     * @return static Restored connection change
     * @throws PeerTransportException When the opened or closed keys cannot be read
     */
    public static function fromArray(array $data): static
    {
        return new static(
            PeerDTO::readAcceptKeys($data, self::FIELD_OPENED, 'change'),
            PeerDTO::readAcceptKeys($data, self::FIELD_CLOSED, 'change'),
        );
    }
}
