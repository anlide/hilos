<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The state a master names for its own browser entrance. */
final class MembershipBrowserEntrance extends BaseDTO
{
    public const string FIELD_STATE = 'state';

    /** @param BrowserEntranceState $state State of the owner's entrance */
    public function __construct(public readonly BrowserEntranceState $state)
    {
    }

    /** @return array<string, mixed> Entrance field shared by a picture and a change */
    public function toArray(): array
    {
        return [self::FIELD_STATE => $this->state->value];
    }

    /**
     * @param array<string, mixed> $data Entrance field
     * @return static The owner's entrance
     * @throws InvalidFormatException When the state is missing or mistyped
     * @throws PeerTransportException When the state is unknown
     */
    public static function fromArray(array $data): static
    {
        return new static(BrowserEntranceState::tryFrom(self::requireString($data, self::FIELD_STATE))
            ?? throw new PeerTransportException('Unknown browser entrance state in membership'));
    }
}
