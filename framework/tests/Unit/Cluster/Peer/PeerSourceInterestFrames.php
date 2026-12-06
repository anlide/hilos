<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\SourceInterestChange;
use Hilos\Cluster\Peer\Topic\SourceInterestPicture;

/** Reader topic frames for peers driven by hand. */
final class PeerSourceInterestFrames
{
    /** @param list<string> $rt RT interest
     * @param list<string> $db DB interest
     */
    public static function snapshot(array $rt, array $db, int $version = 1): PeerTopicSnapshotDTO
    {
        return new PeerTopicSnapshotDTO(PeerTopicName::SourceInterest, $version, new SourceInterestPicture($rt, $db));
    }

    /** @param list<string> $rt RT interest
     * @param list<string> $db DB interest
     */
    public static function change(array $rt, array $db, int $version): PeerTopicChangeDTO
    {
        return new PeerTopicChangeDTO(PeerTopicName::SourceInterest, $version, new SourceInterestChange(new SourceInterestPicture($rt, $db)));
    }

    /** @param list<string> $rt RT interest
     * @param list<string> $db DB interest
     */
    public static function publish(PeerServer $peer, array $rt, array $db): void
    {
        $peer->announceSourceInterest(new SourceInterestPicture($rt, $db), static fn () => null, static fn () => null);
    }
}
