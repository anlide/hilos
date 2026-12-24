<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementModeStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The leader's order to change a node's placement mode and the node's answer to it. */
final class PeerPlacementModeDTOTest extends TestCase
{
    #[TestWith([NodePlacementMode::Blocked, 'blocked', 1])]
    #[TestWith([NodePlacementMode::Open, 'open', 4])]
    public function testOrderRoundTrips(NodePlacementMode $mode, string $wireMode, int $revision): void
    {
        $order = new PeerPlacementModeDTO($mode, $revision, 7);

        self::assertSame(
            ['type' => 'peer_placement_mode', 'mode' => $wireMode, 'revision' => $revision, 'authorityTerm' => 7],
            json_decode($order->toJson(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertEquals($order, PeerDTO::fromWire($order->toJson()));
    }

    public function testOrderFollowsEarlierWritesAndPlacementFrames(): void
    {
        self::assertEquals(
            new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: true, orderGroups: [PeerOrderGroup::Placement]),
            new PeerPlacementModeDTO(NodePlacementMode::Blocked, 1, 7)->frameDelivery(),
        );
    }

    public function testOrderTravelsInARequestEnvelope(): void
    {
        $order = new PeerPlacementModeDTO(NodePlacementMode::Blocked, 3, 7);
        $coordinates = new PeerRequestWire(17, 1_764_600_030_000);
        $line = $coordinates->line($order);

        self::assertEquals($order, PeerDTO::fromWire($line));
        self::assertEquals($coordinates, PeerRequestWire::envelopeOf(json_decode($line, true, flags: JSON_THROW_ON_ERROR)));
    }

    public function testOrderWithoutItsRequestCoordinatesIsIncomplete(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerRequestWire::envelopeOf(new PeerPlacementModeDTO(NodePlacementMode::Blocked, 3, 7)->toArray());
    }

    /** @param array<string, mixed> $fields Order fields as received */
    #[DataProvider('malformedOrders')]
    public function testMalformedOrderIsRefused(array $fields): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode(['type' => 'peer_placement_mode'] + $fields, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedOrders(): iterable
    {
        yield 'no mode' => [['revision' => 1, 'authorityTerm' => 7]];
        yield 'unknown mode' => [['mode' => 'closed', 'revision' => 1, 'authorityTerm' => 7]];
        yield 'mode of another type' => [['mode' => true, 'revision' => 1, 'authorityTerm' => 7]];
        yield 'no revision' => [['mode' => 'blocked', 'authorityTerm' => 7]];
        yield 'text revision' => [['mode' => 'blocked', 'revision' => '1', 'authorityTerm' => 7]];
        yield 'revision of a mode never changed' => [['mode' => 'blocked', 'revision' => 0, 'authorityTerm' => 7]];
        yield 'no term' => [['mode' => 'blocked', 'revision' => 1]];
        yield 'text term' => [['mode' => 'blocked', 'revision' => 1, 'authorityTerm' => '7']];
        yield 'negative term' => [['mode' => 'blocked', 'revision' => 1, 'authorityTerm' => -1]];
    }

    #[TestWith([NodePlacementMode::Blocked, 'blocked', 3])]
    #[TestWith([NodePlacementMode::Open, 'open', 0])]
    public function testStatusRoundTripsAsTheReplyOfACompletedRequest(NodePlacementMode $mode, string $wireMode, int $revision): void
    {
        $status = new PeerPlacementModeStatusDTO($mode, $revision);
        $outcome = new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: $status);

        self::assertSame([
            'type' => 'peer_request_outcome',
            'requestId' => 17,
            'outcome' => 'done',
            'reply' => ['type' => 'peer_placement_mode_status', 'mode' => $wireMode, 'revision' => $revision],
        ], json_decode($outcome->toJson(), true, flags: JSON_THROW_ON_ERROR));
        $parsed = PeerDTO::fromWire($outcome->toJson());
        self::assertInstanceOf(PeerRequestOutcomeDTO::class, $parsed);
        self::assertEquals($status, $parsed->reply);
        self::assertEquals($status, PeerDTO::fromWire($status->toJson()));
    }

    /** The node announces its mode in membership, which has the same group, so the leader applies that first. */
    public function testReplyKeepsItsPlaceBehindTheNodesOwnMembership(): void
    {
        $status = new PeerPlacementModeStatusDTO(NodePlacementMode::Blocked, 3);
        self::assertEquals(
            new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            $status->frameDelivery(),
        );

        $membership = PeerTestMembership::change(2, PeerTestMembership::open())->frameDelivery();
        $reply = new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: $status)->frameDelivery();
        self::assertSame($membership->orderGroups, $reply->orderGroups);
        self::assertSame($membership->lane, $reply->lane);
    }

    /** @param array<string, mixed> $fields Status fields as received */
    #[DataProvider('malformedStatuses')]
    public function testMalformedStatusRefusesTheWholeOutcome(array $fields): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            'type' => 'peer_request_outcome',
            'requestId' => 17,
            'outcome' => 'done',
            'reply' => ['type' => 'peer_placement_mode_status'] + $fields,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedStatuses(): iterable
    {
        yield 'no mode' => [['revision' => 1]];
        yield 'unknown mode' => [['mode' => 'closed', 'revision' => 1]];
        yield 'mode of another type' => [['mode' => 1, 'revision' => 1]];
        yield 'no revision' => [['mode' => 'open']];
        yield 'text revision' => [['mode' => 'open', 'revision' => '0']];
        yield 'negative revision' => [['mode' => 'open', 'revision' => -1]];
    }
}
