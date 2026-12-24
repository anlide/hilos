<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Core\Exception\InvalidFormatException;

/** The placement mode a node states about itself, with the revision that orders its changes. */
final class MembershipPlacement extends BaseDTO
{
    public const string FIELD_MODE = 'mode';
    public const string FIELD_REVISION = 'revision';

    /**
     * @param NodePlacementMode $mode Whether the owner is open to new placed work or blocked
     * @param int $revision Number of the change that set the mode, 0 before the first one
     */
    public function __construct(public readonly NodePlacementMode $mode, public readonly int $revision)
    {
    }

    /** @return array<string, mixed> Placement fields shared by a picture and a change */
    public function toArray(): array
    {
        return [self::FIELD_MODE => $this->mode->value, self::FIELD_REVISION => $this->revision];
    }

    /**
     * @param array<string, mixed> $data Placement fields
     * @return static The owner's placement mode
     * @throws InvalidFormatException When either field is missing or mistyped
     * @throws PeerTransportException When the mode is unknown or the revision is negative
     */
    public static function fromArray(array $data): static
    {
        $mode = NodePlacementMode::tryFrom(self::requireString($data, self::FIELD_MODE))
            ?? throw new PeerTransportException('Unknown placement mode in membership');
        $revision = self::requireInt($data, self::FIELD_REVISION);
        if ($revision < 0) {
            throw new PeerTransportException('Membership placement revision cannot be negative');
        }
        return new static($mode, $revision);
    }
}
