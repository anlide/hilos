<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use PHPUnit\Framework\Assert;

/** Restores the logical publication for tests of the facts carried by captured wire positions. */
final class PeerFreezeWireFixture
{
    /**
     * @param PeerFreezePartDTO $last Last part of the observed publication
     * @param string $bytes Complete inner JSON captured by the test
     * @return PeerTopicSnapshotDTO|PeerTopicChangeDTO Observed logical publication
     */
    public static function publication(PeerFreezePartDTO $last, string $bytes): PeerTopicSnapshotDTO|PeerTopicChangeDTO
    {
        Assert::assertTrue($last->last);
        return $last->kind === PeerFreezePartDTO::SNAPSHOT
            ? new PeerTopicSnapshotDTO(PeerTopicName::Freeze, $last->version, FreezePicture::fromJson($bytes))
            : new PeerTopicChangeDTO(PeerTopicName::Freeze, $last->version, FreezeChange::fromJson($bytes));
    }

    /**
     * @param string $wire Complete wire line
     * @return PeerDTO Frame, with a single-part freeze publication restored
     */
    public static function frame(string $wire): PeerDTO
    {
        $frame = PeerDTO::fromWire($wire);
        if ($frame instanceof PeerFreezePartDTO) {
            Assert::assertSame(0, $frame->part);
            return self::publication($frame, $frame->bytes());
        }
        return $frame;
    }
}
