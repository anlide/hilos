<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandDTO;
use Hilos\Cluster\Peer\DTO\PeerLeaderCommandResultDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PeerLeaderCommandDTOTest extends TestCase
{
    /** The command preserves its exact target and the transport coordinates on the wire. */
    public function testCommandTravelsInARequestEnvelope(): void
    {
        $command = new PeerLeaderCommandDTO('Node-B', 7);
        $coordinates = new PeerRequestWire(17, 1_764_600_030_000);
        $line = $coordinates->line($command);
        $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([
            'type' => 'peer_leader_command',
            'requestId' => 17,
            'deadlineAtMs' => 1_764_600_030_000,
            'command' => 'cluster:cordon',
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
        ], $data);
        self::assertEquals($command, PeerDTO::fromWire($line));
        self::assertEquals($coordinates, PeerRequestWire::envelopeOf($data));
        self::assertEquals(
            new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            $command->frameDelivery(),
        );
    }

    /**
     * @param NodePlacementModeOutcome $outcome Command result and node view to serialize
     * @param array<string, mixed> $resultFields Expected wire fields for that result
     */
    #[TestWith([
        new NodePlacementModeOutcome(NodePlacementModeResult::Applied, null, NodePlacementMode::Blocked, 3, false),
        ['result' => 'applied', 'refusal' => null, 'mode' => 'blocked', 'revision' => 3, 'confirmed' => false],
    ])]
    #[TestWith([
        new NodePlacementModeOutcome(NodePlacementModeResult::Refused, NodePlacementModeRefusal::NoQuorum, NodePlacementMode::Open, 0, true),
        ['result' => 'refused', 'refusal' => 'no_quorum', 'mode' => 'open', 'revision' => 0, 'confirmed' => true],
    ])]
    #[TestWith([
        new NodePlacementModeOutcome(NodePlacementModeResult::Unknown, null, null, null, false),
        ['result' => 'unknown', 'refusal' => null, 'mode' => null, 'revision' => null, 'confirmed' => false],
    ])]
    public function testResultRoundTripsAsTheReplyOfACompletedRequest(NodePlacementModeOutcome $outcome, array $resultFields): void
    {
        $command = new PeerLeaderCommandDTO('Node-B', 7);
        $result = new PeerLeaderCommandResultDTO($command, $outcome);
        $completed = new PeerRequestOutcomeDTO(17, DeliveryOutcome::Done, reply: $result);

        self::assertSame([
            PeerDTO::TYPE => PeerRequestOutcomeDTO::MESSAGE_TYPE,
            PeerRequestOutcomeDTO::FIELD_REQUEST_ID => 17,
            PeerRequestOutcomeDTO::FIELD_OUTCOME => DeliveryOutcome::Done->value,
            PeerRequestOutcomeDTO::FIELD_REPLY => [
                'type' => 'peer_leader_command_result',
                'command' => 'cluster:cordon',
                'nodeId' => 'Node-B',
                'authorityTerm' => 7,
            ] + $resultFields,
        ], json_decode($completed->toJson(), true, flags: JSON_THROW_ON_ERROR));
        $decoded = PeerDTO::fromWire($completed->toJson());
        self::assertInstanceOf(PeerRequestOutcomeDTO::class, $decoded);
        self::assertInstanceOf(PeerLeaderCommandResultDTO::class, $decoded->reply);
        self::assertEquals($outcome, $decoded->reply->outcome);
        self::assertTrue($decoded->reply->matchesRequest($command));
        self::assertFalse($decoded->reply->matchesRequest(new PeerLeaderCommandDTO('node-b', 7)));
        self::assertFalse($decoded->reply->matchesRequest(new PeerLeaderCommandDTO('Node-B', 8)));
        self::assertFalse(PeerRequestWire::isApplicationRequest($decoded->reply->getType()));
        self::assertEquals(
            new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]),
            $decoded->reply->frameDelivery(),
        );
    }

    /**
     * @param array<string, mixed> $changes Malformed request fields
     * @param ?string $omittedField Request field to leave out
     */
    #[TestWith([['nodeId' => '']], 'empty node id')]
    #[TestWith([['nodeId' => 2]], 'numeric node id')]
    #[TestWith([['authorityTerm' => '7']], 'term supplied as text')]
    #[TestWith([['authorityTerm' => -1]], 'negative term')]
    #[TestWith([['command' => 'cluster:cordn']], 'misspelled command')]
    #[TestWith([[], 'deadlineAtMs'], 'deadline omitted')]
    #[TestWith([[], 'requestId'], 'request number omitted')]
    #[TestWith([['deadlineAtMs' => 0]], 'zero deadline')]
    public function testMalformedCommandIsRejected(array $changes, ?string $omittedField = null): void
    {
        $data = $changes + [
            'type' => 'peer_leader_command',
            'command' => 'cluster:cordon',
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
            'requestId' => 17,
            'deadlineAtMs' => 1_764_600_030_000,
        ];
        if ($omittedField !== null) {
            unset($data[$omittedField]);
        }

        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWireData($data, json_encode($data, JSON_THROW_ON_ERROR));
        PeerRequestWire::envelopeOf($data);
    }

    /**
     * @param array<string, mixed> $changes Malformed reply fields
     * @param ?string $omittedField Reply field to leave out
     */
    #[TestWith([['result' => 'pending']], 'unknown result')]
    #[TestWith([['result' => 'refused']], 'refusal without a reason')]
    #[TestWith([['refusal' => 'no_quorum']], 'applied with a refusal reason')]
    #[TestWith([['result' => 'refused', 'refusal' => 'pending']], 'unknown refusal reason')]
    #[TestWith([['mode' => 'pending']], 'unknown node mode')]
    #[TestWith([['revision' => -1]], 'negative revision')]
    #[TestWith([['revision' => '3']], 'revision supplied as text')]
    #[TestWith([['confirmed' => 1]], 'confirmation supplied as a number')]
    #[TestWith([['confirmed' => true, 'mode' => null]], 'confirmation without mode')]
    #[TestWith([['confirmed' => true, 'revision' => null]], 'confirmation without revision')]
    #[TestWith([[], 'refusal'], 'refusal field omitted')]
    #[TestWith([[], 'mode'], 'mode field omitted')]
    #[TestWith([[], 'revision'], 'revision field omitted')]
    public function testMalformedResultIsRejected(array $changes, ?string $omittedField = null): void
    {
        $reply = $changes + [
            'type' => 'peer_leader_command_result',
            'command' => 'cluster:cordon',
            'nodeId' => 'Node-B',
            'authorityTerm' => 7,
            'result' => 'applied',
            'refusal' => null,
            'mode' => 'blocked',
            'revision' => 3,
            'confirmed' => false,
        ];
        if ($omittedField !== null) {
            unset($reply[$omittedField]);
        }

        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerRequestOutcomeDTO::MESSAGE_TYPE,
            PeerRequestOutcomeDTO::FIELD_REQUEST_ID => 17,
            PeerRequestOutcomeDTO::FIELD_OUTCOME => DeliveryOutcome::Done->value,
            PeerRequestOutcomeDTO::FIELD_REPLY => $reply,
        ], JSON_THROW_ON_ERROR));
    }
}
