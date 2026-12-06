<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Socket\DeliveryClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PeerSourceInterestAnsweredDTOTest extends TestCase
{
    #[TestWith([[]])]
    #[TestWith([['rows', '0']])]
    public function testVersionAnswerCarriesTheCollectionsItCouldNotServe(array $refused): void
    {
        $frame = PeerSourceInterestAnsweredDTO::forVersion('node-a', 3, $refused);
        self::assertSame(['type' => 'peer_source_interest_answered', 'nodeId' => 'node-a', 'version' => 3, 'refusedCollections' => $refused],
            $frame->toArray());
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
        self::assertEquals(new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, true, []), $frame->frameDelivery());
        self::assertTrue(PeerLink::readsBehindRtWrites($frame));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRepairAnswerCarriesItsOwnPositionAndOutcome(bool $refused): void
    {
        $frame = PeerSourceInterestAnsweredDTO::forRepair('node-a', 4, $refused);
        self::assertSame(['type' => 'peer_source_interest_answered', 'nodeId' => 'node-a', 'repairId' => 4, 'refused' => $refused],
            $frame->toArray());
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
        self::assertEquals(new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, true, []), $frame->frameDelivery());
        self::assertTrue(PeerLink::readsBehindRtWrites($frame));
    }

    #[TestWith([['version' => 2]])]
    #[TestWith([['version' => 0, 'refusedCollections' => []]])]
    #[TestWith([['repairId' => 0, 'refused' => false]])]
    #[TestWith([['repairId' => 2]])]
    #[TestWith([['version' => 2, 'refusedCollections' => [], 'repairId' => 3, 'refused' => false]])]
    public function testIncompleteOrMixedAnswersAreRefused(array $fields): void
    {
        $this->expectException(PeerTransportException::class);
        PeerSourceInterestAnsweredDTO::fromArray(['nodeId' => 'node-a'] + $fields);
    }

    public function testRequestCarriesTheRepairPosition(): void
    {
        $request = new PeerRtSnapshotRequestDTO('node-a', 'rows', 4);
        self::assertSame(['type' => 'peer_rt_snapshot_request', 'nodeId' => 'node-a', 'collectionKey' => 'rows', 'repairId' => 4],
            $request->toArray());
        self::assertEquals($request, PeerDTO::fromWire($request->toJson()));
        self::assertEquals(new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, false, []), $request->frameDelivery());
    }

    #[TestWith([[]])]
    #[TestWith([['repairId' => 0]])]
    public function testARequestNeedsAPositiveRepairPosition(array $fields): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRtSnapshotRequestDTO::fromArray(['nodeId' => 'node-a', 'collectionKey' => 'rows'] + $fields);
    }
}
