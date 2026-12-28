<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Topic\PlacementViewChange;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Placement\NodeDrainStopCondition;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRefusalCode;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Socket\DeliveryOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Unit tests for the agent-placement peer frames (HIL-179).
 *
 * Each frame round-trips through the shared {@see PeerDTO::fromWire()} dispatch so a
 * frame serialized on one node parses back to the same concrete DTO on another. The failed
 * status and the not-placed verdict carry the gate's structured refusals (HIL-447), which must
 * survive the wire whole and be refused in any form the writer never produces.
 */
final class PeerPlacementDTOTest extends TestCase
{
    public function testAgentRestartFrameRoundTripsWithoutChangingItsReturnAddress(): void
    {
        $frame = new PeerAgentRestartDTO('command-7', 'origin', 'chat', '42', 'host', true);
        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerAgentRestartDTO::class, $parsed);
        $this->assertSame($frame->toArray(), $parsed->toArray());
    }

    public function testAgentRestartFrameRejectsAMissingInPlaceFlag(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerAgentRestartDTO::fromArray([
            PeerAgentRestartDTO::FIELD_CORRELATION_ID => 'command-7',
            PeerAgentRestartDTO::FIELD_ORIGIN_NODE_ID => 'origin',
            PeerAgentRestartDTO::FIELD_AGENT_TYPE => 'chat',
            PeerAgentRestartDTO::FIELD_AGENT_INDEX => null,
            PeerAgentRestartDTO::FIELD_NODE_ID => null,
        ]);
    }

    public function testProtocolVersionBumpedForPlacementFrames(): void
    {
        // The placement-verdict frame extends the peer channel, so the version moved to at least 7.
        $this->assertGreaterThanOrEqual(7, PeerProtocol::VERSION);
    }

    public function testPlaceAgentFrameRoundTrips(): void
    {
        $frame = new PeerPlaceAgentDTO('chat', '42', new PlacementId('leader', 7, 1));
        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerPlaceAgentDTO::class, $parsed);
        $this->assertSame('chat', $parsed->agentType);
        $this->assertSame('42', $parsed->agentIndex);
        $this->assertEquals($frame->placementId, $parsed->placementId);
    }

    public function testPlaceAgentFrameKeepsANullIndexForSingletons(): void
    {
        $parsed = PeerDTO::fromWire(new PeerPlaceAgentDTO('moderator', null, new PlacementId('leader', 7, 1))->toJson());

        $this->assertInstanceOf(PeerPlaceAgentDTO::class, $parsed);
        $this->assertNull($parsed->agentIndex);
    }

    /** The order of a planned move that returns the agent names the order its source stopped. */
    public function testPlaceAgentFrameCarriesTheOrderItRestores(): void
    {
        $restores = new PlacementId('leader', 7, 1);
        $parsed = PeerDTO::fromWire(new PeerPlaceAgentDTO('chat', '42', new PlacementId('leader', 7, 3), $restores)->toJson());

        $this->assertInstanceOf(PeerPlaceAgentDTO::class, $parsed);
        $this->assertEquals(new PlacementId('leader', 7, 3), $parsed->placementId);
        $this->assertEquals($restores, $parsed->restores);
    }

    /** Any other order has no such field at all, so it reads the way it did before the field existed. */
    public function testPlaceAgentFrameOmitsTheRestoredOrderOfAnOrdinaryOrder(): void
    {
        $frame = new PeerPlaceAgentDTO('chat', '42', new PlacementId('leader', 7, 1));

        $this->assertArrayNotHasKey(PeerPlaceAgentDTO::FIELD_RESTORES, $frame->toArray());
        $parsed = PeerDTO::fromWire($frame->toJson());
        $this->assertInstanceOf(PeerPlaceAgentDTO::class, $parsed);
        $this->assertNull($parsed->restores);
    }

    /** A sender that wrote the field without an order identity in it made a mistake the receiver does not guess around. */
    public function testPlaceAgentFrameRejectsARestoredOrderItCannotRead(): void
    {
        $wire = new PeerPlaceAgentDTO('chat', '42', new PlacementId('leader', 7, 1))->toArray();
        $wire[PeerPlaceAgentDTO::FIELD_RESTORES] = null;

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Placement id is not an object');
        PeerPlaceAgentDTO::fromArray($wire);
    }

    public function testPlaceAgentFrameRejectsAMissingType(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerPlaceAgentDTO::fromArray([PeerPlaceAgentDTO::TYPE => PeerPlaceAgentDTO::MESSAGE_TYPE]);
    }

    public function testStopAgentFrameRoundTrips(): void
    {
        $parsed = PeerDTO::fromWire(new PeerStopAgentDTO('bot', 'b1', 8, 'stop', new PlacementId('leader', 7, 1))->toJson());

        $this->assertInstanceOf(PeerStopAgentDTO::class, $parsed);
        $this->assertSame('bot', $parsed->agentType);
        $this->assertSame('b1', $parsed->agentIndex);
    }

    public function testStartedStatusRoundTripsWithWorkerId(): void
    {
        $parsed = $this->roundTripStatus(PeerAgentStatusDTO::started('chat', '7', -3));

        $this->assertInstanceOf(PeerAgentStatusDTO::class, $parsed);
        $this->assertSame(PlacementState::Started, $parsed->state);
        $this->assertSame(-3, $parsed->workerId);
        $this->assertNull($parsed->error);
    }

    public function testDoneOutcomeStillCarriesATypedPlacementStatus(): void
    {
        $id = new PlacementId('leader', 7, 2);
        $status = PeerAgentStatusDTO::started('chat', '7', 3, $id, 7, workerStarted: true);
        $stop = new PeerStopAgentDTO('chat', '7', 7, 'stop-id', $id);
        foreach ([$status, $stop->stoppedStatus()] as $reply) {
            $frame = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $reply);
            $parsed = PeerDTO::fromWire($frame->toJson());

            self::assertInstanceOf(PeerRequestOutcomeDTO::class, $parsed);
            self::assertEquals($reply, $parsed->reply);
            self::assertEquals($frame->frameDelivery(), $parsed->frameDelivery());
            self::assertTrue($parsed->frameDelivery()->afterWrites);
            self::assertSame([PeerOrderGroup::Agent], $parsed->frameDelivery()->orderGroups);
        }
    }

    public function testAnUnwrappedPlacementStatusIsNotAPeerFrame(): void
    {
        $copy = PeerAgentStatusDTO::started('chat', '7', 3, new PlacementId('leader', 7, 2), 7);
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire($copy->toJson());
    }

    public function testFailedStatusRoundTripsWithReason(): void
    {
        $parsed = $this->roundTripStatus(PeerAgentStatusDTO::failed('chat', null, 'no worker'));

        $this->assertInstanceOf(PeerAgentStatusDTO::class, $parsed);
        $this->assertSame(PlacementState::Failed, $parsed->state);
        $this->assertNull($parsed->workerId);
        $this->assertSame('no worker', $parsed->error);
    }

    public function testAgentStatusRejectsAnInvalidState(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerAgentStatusDTO::fromArray([
            PeerAgentStatusDTO::TYPE => PeerAgentStatusDTO::MESSAGE_TYPE,
            PeerAgentStatusDTO::FIELD_AGENT_TYPE => 'chat',
            PeerAgentStatusDTO::FIELD_STATE => 'exploded',
        ]);
    }

    public function testAPlacedVerdictRoundTripsWithTheNodeId(): void
    {
        $verdict = PeerPlacementVerdictDTO::placed('chat', '7', 'node-b')
            ->withAuthorityTerm(8);
        $parsed = PeerDTO::fromWire($verdict->toJson());

        $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $parsed);
        $this->assertSame(PlacementState::Started, $parsed->state);
        $this->assertSame('node-b', $parsed->nodeId);
        $this->assertNull($parsed->reason);
        $this->assertSame('chat', $parsed->agentType);
        $this->assertSame('7', $parsed->agentIndex);
    }

    public function testANotPlacedVerdictRoundTripsWithTheReason(): void
    {
        $parsed = PeerDTO::fromWire(
            PeerPlacementVerdictDTO::notPlaced('chat', null, PlacementState::Unplaced, 'no capable node')
                ->withAuthorityTerm(8)->toJson(),
        );

        $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $parsed);
        $this->assertSame(PlacementState::Unplaced, $parsed->state);
        $this->assertNull($parsed->nodeId);
        $this->assertSame('no capable node', $parsed->reason);
        $this->assertNull($parsed->agentIndex);
    }

    public function testAPlacementVerdictRejectsAnInvalidState(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerPlacementVerdictDTO::fromArray([
            PeerPlacementVerdictDTO::TYPE => PeerPlacementVerdictDTO::MESSAGE_TYPE,
            PeerPlacementVerdictDTO::FIELD_AGENT_TYPE => 'chat',
            PeerPlacementVerdictDTO::FIELD_AUTHORITY_TERM => 8,

            PeerPlacementVerdictDTO::FIELD_STATE => 'placing',
        ]);
    }

    public function testAPlacedVerdictRejectsAMissingNodeId(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerPlacementVerdictDTO::fromArray([
            PeerPlacementVerdictDTO::TYPE => PeerPlacementVerdictDTO::MESSAGE_TYPE,
            PeerPlacementVerdictDTO::FIELD_AGENT_TYPE => 'chat',
            PeerPlacementVerdictDTO::FIELD_AUTHORITY_TERM => 8,

            PeerPlacementVerdictDTO::FIELD_STATE => PlacementState::Started->value,
            PeerPlacementVerdictDTO::FIELD_REFUSALS => [],
        ]);
    }

    public function testANotPlacedVerdictRejectsAMissingReason(): void
    {
        $this->expectException(PeerTransportException::class);
        PeerPlacementVerdictDTO::fromArray([
            PeerPlacementVerdictDTO::TYPE => PeerPlacementVerdictDTO::MESSAGE_TYPE,
            PeerPlacementVerdictDTO::FIELD_AGENT_TYPE => 'chat',
            PeerPlacementVerdictDTO::FIELD_AUTHORITY_TERM => 8,

            PeerPlacementVerdictDTO::FIELD_STATE => PlacementState::Failed->value,
            PeerPlacementVerdictDTO::FIELD_REFUSALS => [],
        ]);
    }

    /**
     * One refusal of every code, as the gate and the coordinator build them (HIL-447).
     *
     * @return array<string, array{PlacementRefusal}> Refusals keyed by code
     */
    public static function everyRefusalCode(): array
    {
        return [
            'placement_blocked' => [PlacementRefusal::placementBlocked('s1')],
            'placement_mode_unknown' => [PlacementRefusal::placementModeUnknown('s2')],
            'missing_capabilities' => [PlacementRefusal::unmetCapabilities('s1', ['gpu', 'ssd'])],
            'no_declared_capacity' => [PlacementRefusal::noDeclaredCapacity('m1')],
            'insufficient_capacity' => [PlacementRefusal::insufficientCapacity('s2', [
                'ram' => ['cost' => 2.0, 'free' => 0.5],
                'slots' => ['cost' => 1.0, 'free' => -1.0],
            ])],
            'no_online_nodes' => [PlacementRefusal::noOnlineNodes()],
        ];
    }

    #[DataProvider('everyRefusalCode')]
    public function testAFailedStatusCarriesEachRefusalAcrossTheWire(PlacementRefusal $refusal): void
    {
        $frame = PeerAgentStatusDTO::failed('worker', '7', 'refused', [$refusal]);
        $parsed = $this->roundTripStatus($frame);

        $this->assertInstanceOf(PeerAgentStatusDTO::class, $parsed);
        $this->assertSame('refused', $parsed->error, 'The text stays the one a person reads');
        $this->assertCount(1, $parsed->refusals);
        $this->assertTrue($refusal->equals($parsed->refusals[0]), 'The structure survives the wire whole');
        $this->assertSame($frame->toJson(), $parsed->toJson());
    }

    #[DataProvider('everyRefusalCode')]
    public function testANotPlacedVerdictCarriesEachRefusalAcrossTheWire(PlacementRefusal $refusal): void
    {
        $other = PlacementRefusal::noDeclaredCapacity('a0');
        $frame = PeerPlacementVerdictDTO::notPlaced('worker', null, PlacementState::Unplaced, 'no node', [$other, $refusal])
            ->withAuthorityTerm(8);
        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerPlacementVerdictDTO::class, $parsed);
        $this->assertSame('no node', $parsed->reason);
        $this->assertCount(2, $parsed->refusals, 'Every node refusal travels, not one of them');
        $this->assertTrue($other->equals($parsed->refusals[0]));
        $this->assertTrue($refusal->equals($parsed->refusals[1]));
        $this->assertSame($frame->toJson(), $parsed->toJson());
    }

    public function testARefusalOnTheWireKeepsShortfallsAnObjectAndCapabilitiesAList(): void
    {
        $this->assertSame(
            '{"nodeId":"m1","reasonCode":"no_declared_capacity","missingCapabilities":[],"shortfalls":{}}',
            json_encode(PlacementRefusal::noDeclaredCapacity('m1')->toArray()),
        );
        $this->assertSame(
            '{"nodeId":"s1","reasonCode":"placement_blocked","missingCapabilities":[],"shortfalls":{}}',
            json_encode(PlacementRefusal::placementBlocked('s1')->toArray()),
        );
        $this->assertSame(
            '{"nodeId":"s1","reasonCode":"placement_mode_unknown","missingCapabilities":[],"shortfalls":{}}',
            json_encode(PlacementRefusal::placementModeUnknown('s1')->toArray()),
        );
        $this->assertSame(
            '{"nodeId":null,"reasonCode":"no_online_nodes","missingCapabilities":[],"shortfalls":{}}',
            json_encode(PlacementRefusal::noOnlineNodes()->toArray()),
        );
    }

    public function testTheContractExampleReadsWithIntegerAmounts(): void
    {
        $refusal = PlacementRefusal::fromArray(json_decode(
            '{"nodeId":"s1","reasonCode":"insufficient_capacity","missingCapabilities":[],"shortfalls":{"slots":{"cost":1,"free":0}}}',
            true,
        ));

        $this->assertSame('s1', $refusal->nodeId);
        $this->assertSame(PlacementRefusalCode::InsufficientCapacity, $refusal->reasonCode);
        $this->assertSame(['slots' => ['cost' => 1.0, 'free' => 0.0]], $refusal->shortfalls);
        $this->assertTrue($refusal->equals(PlacementRefusal::insufficientCapacity('s1', ['slots' => ['cost' => 1.0, 'free' => 0.0]])));
    }

    public function testSuccessfulFramesCarryAnEmptyRefusalList(): void
    {
        foreach ([
            PeerAgentStatusDTO::started('worker', '7', 3),
            PeerAgentStatusDTO::stopped('worker', '7'),
            PeerAgentStatusDTO::failed('worker', '7', 'no worker'),
            PeerPlacementVerdictDTO::placed('worker', '7', 's1')
                ->withAuthorityTerm(8),
        ] as $frame) {
            $wire = json_decode($frame->toJson(), true);
            $this->assertArrayHasKey('refusals', $wire, 'The key is always written');
            $this->assertSame([], $wire['refusals']);
            $parsed = $frame instanceof PeerAgentStatusDTO ? $this->roundTripStatus($frame) : PeerDTO::fromWire($frame->toJson());
            $this->assertSame([], $parsed->refusals);
        }
    }

    public function testAStatusWithoutTheRefusalsKeyIsRefused(): void
    {
        $wire = PeerAgentStatusDTO::failed('worker', '7', 'no worker')->toArray();
        unset($wire[PeerAgentStatusDTO::FIELD_REFUSALS]);

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage("Peer agent-status frame is missing the 'refusals' list");
        PeerAgentStatusDTO::fromArray($wire);
    }

    public function testAVerdictWithoutTheRefusalsKeyIsRefused(): void
    {
        $wire = PeerPlacementVerdictDTO::notPlaced('worker', '7', PlacementState::Failed, 'no worker')
            ->withAuthorityTerm(8)->toArray();
        unset($wire[PeerPlacementVerdictDTO::FIELD_REFUSALS]);

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage("Peer placement-verdict frame is missing the 'refusals' list");
        PeerPlacementVerdictDTO::fromArray($wire);
    }

    public function testAStartedStatusWithRefusalsIsRefused(): void
    {
        $wire = PeerAgentStatusDTO::started('worker', '7', 3)->toArray();
        $wire[PeerAgentStatusDTO::FIELD_REFUSALS] = [$this->wireRefusal(PlacementRefusal::noDeclaredCapacity('s1'))];

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage("Peer agent-status frame carries refusals in state 'started'");
        PeerAgentStatusDTO::fromArray($wire);
    }

    public function testAStoppedStatusWithRefusalsIsRefused(): void
    {
        $wire = PeerAgentStatusDTO::stopped('worker', '7')->toArray();
        $wire[PeerAgentStatusDTO::FIELD_REFUSALS] = [$this->wireRefusal(PlacementRefusal::noDeclaredCapacity('s1'))];

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage("Peer agent-status frame carries refusals in state 'stopped'");
        PeerAgentStatusDTO::fromArray($wire);
    }

    public function testAPlacedVerdictWithRefusalsIsRefused(): void
    {
        $wire = PeerPlacementVerdictDTO::placed('worker', '7', 's1')
            ->withAuthorityTerm(8)->toArray();
        $wire[PeerPlacementVerdictDTO::FIELD_REFUSALS] = [$this->wireRefusal(PlacementRefusal::noOnlineNodes())];

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Peer placement-verdict frame carries refusals on a placed verdict');
        PeerPlacementVerdictDTO::fromArray($wire);
    }

    /**
     * Refusal forms the writer never produces, each beside the message it is refused with.
     *
     * @return array<string, array{mixed, string}> Raw refusals list and expected message part
     */
    public static function malformedRefusals(): array
    {
        $refusal = static fn(array $override): array => array_merge([
            'nodeId' => 's1',
            'reasonCode' => 'insufficient_capacity',
            'missingCapabilities' => [],
            'shortfalls' => ['slots' => ['cost' => 1, 'free' => 0]],
        ], $override);
        $withoutNode = $refusal([]);
        unset($withoutNode['nodeId']);

        return [
            'refusals as a map' => [['first' => $refusal([])], "missing the 'refusals' list"],
            'refusals as a string' => ['none', "missing the 'refusals' list"],
            'a refusal that is not an object' => [['insufficient_capacity'], 'refusal that is not an object'],
            'unknown code' => [[$refusal(['reasonCode' => 'too_busy'])], "unknown reason code 'too_busy'"],
            'code of another type' => [[$refusal(['reasonCode' => 3])], "unknown reason code 'int'"],
            'no node id key' => [[$withoutNode], 'missing the node id'],
            'blank node id' => [[$refusal(['nodeId' => ' '])], "'insufficient_capacity' names no node"],
            'null node id on a node code' => [[$refusal(['nodeId' => null])], "'insufficient_capacity' names no node"],
            'a node on no online nodes' => [
                [$refusal(['reasonCode' => 'no_online_nodes', 'shortfalls' => []])],
                'with no online nodes names a node',
            ],
            'capabilities as a map' => [[$refusal(['missingCapabilities' => ['a' => 'gpu']])], 'are not a list'],
            'a blank capability' => [
                [$refusal(['reasonCode' => 'missing_capabilities', 'missingCapabilities' => [''], 'shortfalls' => []])],
                'not a tag',
            ],
            'missing capabilities with none named' => [
                [$refusal(['reasonCode' => 'missing_capabilities', 'shortfalls' => []])],
                'does not fit its missing capabilities',
            ],
            'capabilities on a capacity refusal' => [
                [$refusal(['missingCapabilities' => ['gpu']])],
                'does not fit its missing capabilities',
            ],
            'insufficient capacity with no shortfall' => [[$refusal(['shortfalls' => []])], 'does not fit its shortfalls'],
            'shortfalls on no declared capacity' => [
                [$refusal(['reasonCode' => 'no_declared_capacity'])],
                'does not fit its shortfalls',
            ],
            'capabilities on a blocked node' => [
                [$refusal(['reasonCode' => 'placement_blocked', 'missingCapabilities' => ['gpu'], 'shortfalls' => []])],
                "'placement_blocked' does not fit its missing capabilities",
            ],
            'shortfalls on a blocked node' => [
                [$refusal(['reasonCode' => 'placement_blocked'])],
                "'placement_blocked' does not fit its shortfalls",
            ],
            'a blocked node not named' => [
                [$refusal(['nodeId' => null, 'reasonCode' => 'placement_blocked', 'shortfalls' => []])],
                "'placement_blocked' names no node",
            ],
            'capabilities on an unknown placement mode' => [
                [$refusal(['reasonCode' => 'placement_mode_unknown', 'missingCapabilities' => ['gpu'], 'shortfalls' => []])],
                "'placement_mode_unknown' does not fit its missing capabilities",
            ],
            'shortfalls on an unknown placement mode' => [
                [$refusal(['reasonCode' => 'placement_mode_unknown'])],
                "'placement_mode_unknown' does not fit its shortfalls",
            ],
            'a node of unknown placement mode not named' => [
                [$refusal(['nodeId' => null, 'reasonCode' => 'placement_mode_unknown', 'shortfalls' => []])],
                "'placement_mode_unknown' names no node",
            ],
            'shortfalls as a list' => [[$refusal(['shortfalls' => [['cost' => 1, 'free' => 0]]])], 'not a map by resource'],
            'shortfalls missing' => [[$refusal(['shortfalls' => null])], 'not a map by resource'],
            'a shortfall without free' => [[$refusal(['shortfalls' => ['slots' => ['cost' => 1]]])], "shortfall 'slots'"],
            'a shortfall cost as text' => [
                [$refusal(['shortfalls' => ['slots' => ['cost' => '1', 'free' => 0]]])],
                "shortfall 'slots'",
            ],
        ];
    }

    #[DataProvider('malformedRefusals')]
    public function testAFailedStatusRefusesMalformedRefusals(mixed $refusals, string $message): void
    {
        $wire = PeerAgentStatusDTO::failed('worker', '7', 'refused')->toArray();
        $wire[PeerAgentStatusDTO::FIELD_REFUSALS] = $refusals;

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage($message);
        PeerDTO::fromWire(json_encode([
            PeerDTO::TYPE => PeerRequestOutcomeDTO::MESSAGE_TYPE,
            PeerRequestOutcomeDTO::FIELD_REQUEST_ID => 1,
            PeerRequestOutcomeDTO::FIELD_OUTCOME => DeliveryOutcome::Done->value,
            PeerRequestOutcomeDTO::FIELD_REPLY => $wire,
        ], JSON_THROW_ON_ERROR));
    }

    #[DataProvider('malformedRefusals')]
    public function testANotPlacedVerdictRefusesMalformedRefusals(mixed $refusals, string $message): void
    {
        $wire = PeerPlacementVerdictDTO::notPlaced('worker', '7', PlacementState::Unplaced, 'no node')
            ->withAuthorityTerm(8)->toArray();
        $wire[PeerPlacementVerdictDTO::FIELD_REFUSALS] = $refusals;

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage($message);
        PeerDTO::fromWire(json_encode($wire));
    }

    public function testExplicitStopsRoundTripTheirOwnCoordinates(): void
    {
        $id = new PlacementId('old-leader', 7, 1);
        $stop = new PeerStopAgentDTO('render', '9', 8, 'stop', $id);
        $ordinary = new PeerStopAgentDTO('per_node', null, 8, 'ordinary-stop');
        $refusal = new RtClaimRefusal('render', [], 'render', '9', 'render:9', 'host', 'holder', 8);
        $picture = new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 1, new RtClaimRefusalsPicture([$refusal]));
        foreach ([$stop, $ordinary, $picture] as $frame) {
            self::assertSame($frame->toArray(), PeerDTO::fromWire($frame->toJson())->toArray());
        }
        foreach ([$stop, $ordinary] as $order) {
            $reply = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $order->stoppedStatus());
            self::assertEquals($reply, PeerDTO::fromWire($reply->toJson()));
        }
        self::assertArrayNotHasKey(PeerStopAgentDTO::FIELD_PLACEMENT_ID, $ordinary->toArray());
        self::assertArrayNotHasKey(PeerAgentStatusDTO::FIELD_PLACEMENT_ID, $ordinary->stoppedStatus()->toArray());
    }

    /** Only a planned Stop says so; a host reads the silence as an ordinary one. */
    public function testOnlyAPlannedStopCarriesItsMark(): void
    {
        $planned = new PeerStopAgentDTO('render', '9', 8, 'stop', new PlacementId('leader', 7, 1), planned: true);
        $ordinary = new PeerStopAgentDTO('render', '9', 8, 'stop', new PlacementId('leader', 7, 1));

        self::assertTrue($planned->toArray()['planned']);
        self::assertArrayNotHasKey('planned', $ordinary->toArray());
        self::assertArrayNotHasKey('drain', $planned->toArray());
        self::assertArrayNotHasKey('drain', $ordinary->toArray());
        self::assertEquals($planned, PeerDTO::fromWire($planned->toJson()));
        self::assertEquals($ordinary, PeerDTO::fromWire($ordinary->toJson()));
        self::assertFalse(PeerStopAgentDTO::fromArray(['planned' => false] + $ordinary->toArray())->planned);
    }

    public function testDrainStopRoundTripsTheConfirmedRecordCoordinates(): void
    {
        $id = new PlacementId('leader', 7, 1);
        $stop = new PeerStopAgentDTO('render', '9', 8, 'stop', $id, planned: true, drain: new NodeDrainStopCondition('process', 2, 5));

        self::assertSame(['start' => 'process', 'revision' => 2, 'version' => 5], $stop->toArray()['drain']);
        self::assertEquals($stop, PeerDTO::fromWire($stop->toJson()));
    }

    /**
     * @param array<string, mixed> $condition Coordinates supplied by the caller
     * @param bool $planned Whether the caller marked the stop as planned
     * @param bool $withPlacement Whether the caller supplied an exact order
     */
    #[TestWith([['start' => 'process', 'revision' => 2], true, true])]
    #[TestWith([['start' => 'process', 'revision' => 2, 'version' => '5'], true, true])]
    #[TestWith([['start' => '', 'revision' => 2, 'version' => 5], true, true])]
    #[TestWith([['start' => 'process', 'revision' => 0, 'version' => 5], true, true])]
    #[TestWith([['start' => 'process', 'revision' => 2, 'version' => 0], true, true])]
    #[TestWith([['start' => 'process', 'revision' => 2, 'version' => 5], false, true])]
    #[TestWith([['start' => 'process', 'revision' => 2, 'version' => 5], true, false])]
    public function testDrainStopRequiresACompleteConditionOnAPlannedExactOrder(array $condition, bool $planned, bool $withPlacement): void
    {
        $stop = new PeerStopAgentDTO('render', '9', 8, 'stop', $withPlacement ? new PlacementId('leader', 7, 1) : null, $planned);
        $this->expectException(PeerTransportException::class);
        PeerStopAgentDTO::fromArray($stop->toArray() + ['drain' => $condition]);
    }

    /** @return iterable<string, array{PeerDTO, string, mixed}> Invalid new coordinates and incompatible combinations */
    public static function invalidPlacementCoordinates(): iterable
    {
        $id = new PlacementId('leader', 7, 1);
        $stop = new PeerStopAgentDTO('render', '9', 8, 'stop', $id);
        $request = new PeerPlacementRequestDTO('render', '9', 8);
        $verdict = PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm($request->authorityTerm);
        yield 'stop with string term' => [$stop, PeerStopAgentDTO::FIELD_AUTHORITY_TERM, '8'];
        yield 'stop with negative term' => [$stop, PeerStopAgentDTO::FIELD_AUTHORITY_TERM, -1];
        yield 'stop with empty correlation' => [$stop, PeerStopAgentDTO::FIELD_STOP_ID, ''];
        yield 'stop with null order' => [$stop, PeerStopAgentDTO::FIELD_PLACEMENT_ID, null];
        yield 'stop with null planned mark' => [$stop, PeerStopAgentDTO::FIELD_PLANNED, null];
        yield 'stop with numeric planned mark' => [$stop, PeerStopAgentDTO::FIELD_PLANNED, 1];
        yield 'receipt with null stop id' => [$stop->stoppedStatus(), PeerAgentStatusDTO::FIELD_STOP_ID, null];
        yield 'receipt with null term' => [$stop->stoppedStatus(), PeerAgentStatusDTO::FIELD_AUTHORITY_TERM, null];
        yield 'receipt with worker proof' => [$stop->stoppedStatus(), PeerAgentStatusDTO::FIELD_WORKER_STARTED, false];
        yield 'spontaneous stop carrying only term' => [PeerAgentStatusDTO::stopped('render', '9'), PeerAgentStatusDTO::FIELD_AUTHORITY_TERM, 8];
        yield 'started with stop id' => [PeerAgentStatusDTO::started('render', '9', 2, $id, 8), PeerAgentStatusDTO::FIELD_STOP_ID, 'stop'];
        yield 'request with null term' => [$request, PeerPlacementRequestDTO::FIELD_AUTHORITY_TERM, null];
        yield 'verdict with missing authority' => [$verdict, PeerPlacementVerdictDTO::FIELD_AUTHORITY_TERM, null];
    }

    #[DataProvider('invalidPlacementCoordinates')]
    public function testPlacementFramesRejectInvalidCoordinates(PeerDTO $frame, string $field, mixed $value): void
    {
        $wire = $frame->toArray();
        $wire[$field] = $value;
        $this->expectException(PeerTransportException::class);
        $frame::fromArray($wire);
    }

    public function testAnRtRefusalPictureRejectsAFloatTerm(): void
    {
        $refusal = new RtClaimRefusal('render', [], 'render', '9', 'render:9', 'host', 'holder', 8);
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 1, new RtClaimRefusalsPicture([$refusal]));
        $wire = $frame->toArray();
        $wire[PeerTopicSnapshotDTO::FIELD_PICTURE][RtClaimRefusalsPicture::FIELD_REFUSALS][0][RtClaimRefusal::FIELD_AUTHORITY_TERM] = 8.0;

        $this->expectException(PeerTransportException::class);
        PeerTopicSnapshotDTO::fromArray($wire);
    }

    public function testHostedSnapshotRoundTripsEveryHostedAgent(): void
    {
        $picture = new HostedAgentsPicture([
            new PeerPlacedAgentEntry('chat', '1'),
            new PeerPlacedAgentEntry('moderator', null),
        ], null);
        $parsed = PeerDTO::fromWire(new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, 1, $picture)->toJson());

        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $parsed);
        self::assertEquals($picture, $parsed->picture);
    }

    public function testPlacementViewRoundTripsEveryNodesAgents(): void
    {
        $view = new PlacementView('leader', [
            'node-b' => [new PeerPlacedAgentEntry('chat', '1')],
            'node-c' => [new PeerPlacedAgentEntry('moderator', null), new PeerPlacedAgentEntry('render', '9')],
        ], new PlacementSnapshot('leader', 7, 9, []));
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::PlacementView, 1, new PlacementViewPicture($view));
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
    }

    public function testAPlacementViewRejectsABlankNodeId(): void
    {
        $view = new PlacementView('leader', ['' => [new PeerPlacedAgentEntry('chat', '1')]], new PlacementSnapshot('leader', 7, 1, []));
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(new PeerTopicSnapshotDTO(PeerTopicName::PlacementView, 1, new PlacementViewPicture($view))->toJson());
    }

    public function testAPlacementViewRejectsAMissingLeaderId(): void
    {
        $view = new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 1, []));
        $data = new PeerTopicSnapshotDTO(PeerTopicName::PlacementView, 1, new PlacementViewPicture($view))->toArray();
        unset($data[PeerTopicSnapshotDTO::FIELD_PICTURE][PlacementViewPicture::FIELD_VIEW][PlacementView::FIELD_LEADER_NODE_ID]);
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testCompleteSnapshotsRoundTripInBothPeerFramesBesideTheLiveProjection(): void
    {
        $snapshot = new PlacementSnapshot('leader', 7, 19, [
            new PlacementRecord('render', 'placing', 'node-b', PlacementState::Placing),
            new PlacementRecord('render', 'started', 'node-c', PlacementState::Started),
            new PlacementRecord('render', 'failed', null, PlacementState::Failed, 'start failed'),
            new PlacementRecord('render', 'waiting', null, PlacementState::Unplaced, 'no room', [
                PlacementRefusal::noDeclaredCapacity('node-b'),
            ]),
            new PlacementRecord('render', 'canceled', null, PlacementState::Stopped),
            new PlacementRecord('render', 'refused', 'node-b', PlacementState::Refused),
        ]);
        $view = new PlacementView('leader', ['node-b' => [new PeerPlacedAgentEntry('render', 'placing')]], $snapshot);
        $state = new PlacementViewPicture($view);
        $hosted = new HostedAgentsPicture([new PeerPlacedAgentEntry('render', 'actual')], $snapshot);
        foreach ([new PeerTopicSnapshotDTO(PeerTopicName::PlacementView, 1, $state),
            new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, 1, $hosted)] as $frame) {
            self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
        }
    }

    public function testTheHostedPictureDistinguishesNullRecoveryFromAnEmptyCopy(): void
    {
        $noCopy = new HostedAgentsPicture([], null);
        self::assertArrayHasKey(HostedAgentsPicture::FIELD_RECOVERY_SNAPSHOT, $noCopy->toArray());
        self::assertNull(HostedAgentsPicture::fromArray($noCopy->toArray())->recoverySnapshot);
        $empty = new PlacementSnapshot('leader', 7, 20, []);
        $parsed = HostedAgentsPicture::fromArray(new HostedAgentsPicture([], $empty)->toArray());
        self::assertEquals($empty, $parsed->recoverySnapshot);
        self::assertSame([], $parsed->recoverySnapshot->records);
    }

    public function testHostedFactsRetainTheOrderAndSeparateWorkerProofFromTheAddress(): void
    {
        $id = new PlacementId('original', 4, 2);
        $snapshot = new PlacementSnapshot('leader', 5, 1, [
            new PlacementRecord('render', '4', 'host', PlacementState::Started, placementId: $id, workerStarted: true),
        ]);
        $picture = new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '4', $id, PlacementState::Started, true),
            new PeerPlacedAgentEntry('render', '5', new PlacementId('leader', 5, 4), PlacementState::Placing),
        ], $snapshot);
        $parsed = PeerDTO::fromWire(new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, 1, $picture)->toJson())->picture;
        self::assertEquals($picture, $parsed);
        self::assertTrue($parsed->agents[0]->workerStarted);
        self::assertFalse($parsed->agents[1]->workerStarted);
        self::assertTrue($parsed->recoverySnapshot->records[0]->workerStarted);
    }

    #[DataProvider('malformedPlacementAuthority')]
    public function testMalformedPlacementAuthorityIsRejected(string $dto, array $wire): void
    {
        $this->expectException(PeerTransportException::class);
        $dto::fromArray($wire);
    }

    /** @return iterable<string, array{class-string, array<string, mixed>}> Invalid placement fields */
    public static function malformedPlacementAuthority(): iterable
    {
        $id = new PlacementId('leader', 4, 2);
        $order = new PeerPlaceAgentDTO('render', '4', $id)->toArray();
        yield 'missing order' => [PeerPlaceAgentDTO::class, array_diff_key($order, [PeerPlaceAgentDTO::FIELD_PLACEMENT_ID => true])];
        foreach ([PlacementId::FIELD_LEADER_NODE_ID => '', PlacementId::FIELD_TERM => '4', PlacementId::FIELD_SEQUENCE => 0] as $key => $bad) {
            $wire = $order;
            $wire[PeerPlaceAgentDTO::FIELD_PLACEMENT_ID][$key] = $bad;
            yield $key => [PeerPlaceAgentDTO::class, $wire];
        }
        $started = PeerAgentStatusDTO::started('render', '4', 8, $id, 4)->toArray();
        unset($started[PeerAgentStatusDTO::FIELD_AUTHORITY_TERM]);
        yield 'unpaired status identity' => [PeerAgentStatusDTO::class, $started];
        yield 'worker flag on failure' => [PeerAgentStatusDTO::class,
            PeerAgentStatusDTO::failed('render', '4', 'refused', placementId: $id, authorityTerm: 4)->toArray()
                + [PeerAgentStatusDTO::FIELD_WORKER_STARTED => false]];
        yield 'invalid hosted state' => [
            PeerPlacedAgentEntry::class, new PeerPlacedAgentEntry('render', '4', $id, PlacementState::Failed)->toArray(),
        ];
        yield 'proof for a pending record' => [PlacementRecord::class,
            new PlacementRecord('render', '4', 'host', PlacementState::Placing, placementId: $id)->toArray()
                + [PlacementRecord::FIELD_WORKER_STARTED => true]];
        yield 'invalid proof type' => [PlacementRecord::class,
            new PlacementRecord('render', '4', 'host', PlacementState::Started, placementId: $id)->toArray()
                + [PlacementRecord::FIELD_WORKER_STARTED => 'true']];
    }

    #[DataProvider('malformedSnapshotPayloads')]
    public function testMalformedSnapshotsRejectTheEntireViewAndHostedPicture(mixed $rawSnapshot): void
    {
        $snapshot = new PlacementSnapshot('leader', 7, 1, []);
        $view = new PlacementView('leader', [], $snapshot)->toArray();
        $view[PlacementView::FIELD_PLACEMENT_SNAPSHOT] = $rawSnapshot;
        $hosted = new HostedAgentsPicture([], $snapshot)->toArray();
        $hosted[HostedAgentsPicture::FIELD_RECOVERY_SNAPSHOT] = $rawSnapshot;
        foreach ([static fn () => PlacementView::fromArray($view), static fn () => HostedAgentsPicture::fromArray($hosted)] as $read) {
            try {
                $read();
                self::fail('A malformed full snapshot must reject the entire picture');
            } catch (PeerTransportException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** @return iterable<string, array{mixed}> Invalid complete snapshot payloads */
    public static function malformedSnapshotPayloads(): iterable
    {
        yield 'scalar' => [true];
        yield 'missing metadata' => [[]];
        yield 'negative term' => [['leaderNodeId' => 'leader', 'term' => -1, 'revision' => 1, 'records' => []]];
        yield 'noninteger revision' => [['leaderNodeId' => 'leader', 'term' => 7, 'revision' => '1', 'records' => []]];
        $snapshot = new PlacementSnapshot('leader', 7, 1, [new PlacementRecord('render', '9', null, PlacementState::Unplaced)]);
        $malformed = $snapshot->toArray();
        unset($malformed[PlacementSnapshot::FIELD_RECORDS][0][PlacementRecord::FIELD_NODE_ID]);
        yield 'malformed record' => [$malformed];
        $duplicate = $snapshot->toArray();
        $duplicate[PlacementSnapshot::FIELD_RECORDS][] = $duplicate[PlacementSnapshot::FIELD_RECORDS][0];
        yield 'duplicate record' => [$duplicate];
        $partial = $snapshot->toArray();
        $partial[PlacementSnapshot::FIELD_RECORDS][] = ['agentType' => 'broken'];
        yield 'valid record followed by malformed one' => [$partial];
    }

    public function testAViewRejectsANullSnapshot(): void
    {
        $wire = new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 1, []))->toArray();
        $wire[PlacementView::FIELD_PLACEMENT_SNAPSHOT] = null;
        $this->expectException(PeerTransportException::class);
        PlacementView::fromArray($wire);
    }

    public function testAViewRejectsANestedLeaderMismatch(): void
    {
        $wire = new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 1, []))->toArray();
        $wire[PlacementView::FIELD_PLACEMENT_SNAPSHOT][PlacementSnapshot::FIELD_LEADER_NODE_ID] = 'other';
        $this->expectException(PeerTransportException::class);
        PlacementView::fromArray($wire);
    }

    public function testHostedChangesApplyToTheCurrentInstance(): void
    {
        $old = new PeerPlacedAgentEntry('render', 'a', new PlacementId('leader', 7, 1), PlacementState::Placing);
        $current = new PeerPlacedAgentEntry('render', 'a', new PlacementId('leader', 7, 2), PlacementState::Started, workerStarted: true);
        $singleton = new PeerPlacedAgentEntry('clock', null);
        $recovery = new PlacementSnapshot('leader', 7, 3, []);
        $picture = new HostedAgentsPicture([$singleton], null);

        $picture = $picture->withChange(new HostedAgentsChange($old));
        self::assertSame([$singleton, $old], $picture->agents);
        $picture = $picture->withChange(new HostedAgentsChange($recovery))->withChange(new HostedAgentsChange($current));
        self::assertSame([$singleton, $current], $picture->agents);
        self::assertSame($recovery, $picture->recoverySnapshot);

        foreach ([
            new HostedAgentRemoval('render', 'a', $old->placementId),
            new HostedAgentRemoval('render', 'b', $current->placementId),
            new HostedAgentRemoval('render', 'a', null),
            new HostedAgentRemoval('clock', null, $current->placementId),
        ] as $wrong) {
            self::assertSame($picture, $picture->withChange(new HostedAgentsChange($wrong)));
        }

        $match = new HostedAgentRemoval('render', 'a', new PlacementId('leader', 7, 2));
        $picture = $picture->withChange(new HostedAgentsChange($match));
        self::assertSame([$singleton], $picture->agents);
        $picture = $picture->withChange(new HostedAgentsChange(new HostedAgentRemoval('clock', null, null)));
        self::assertSame([], $picture->agents);
        self::assertSame($recovery, $picture->recoverySnapshot);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testPlacementTopicViewUsesAnObjectForNumericAndEmptyNodeMaps(bool $snapshot): void
    {
        $registry = new PlacementSnapshot('0', 7, 3, [new PlacementRecord('render', 'a', null, PlacementState::Unplaced)]);
        $agents = ['0' => [new PeerPlacedAgentEntry('clock', null)], '1' => []];
        foreach ([$agents, []] as $nodeMap) {
            $picture = new PlacementViewPicture(new PlacementView('0', $nodeMap, $registry));
            $topic = PeerTopicName::PlacementView;
            $frame = $snapshot
                ? new PeerTopicSnapshotDTO($topic, 1, $picture)
                : new PeerTopicChangeDTO($topic, 2, new PlacementViewChange($picture));
            $field = $snapshot ? PeerTopicSnapshotDTO::FIELD_PICTURE : PeerTopicChangeDTO::FIELD_CHANGE;
            $wire = json_decode($frame->toJson(), flags: JSON_THROW_ON_ERROR);
            $wireAgents = $wire->{$field}->{PlacementViewPicture::FIELD_VIEW}->{PlacementView::FIELD_AGENTS};
            self::assertInstanceOf(stdClass::class, $wireAgents);
            self::assertSame(array_keys($nodeMap), array_keys((array) $wireAgents));
            self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
            self::assertEquals($frame, $frame::fromArray($frame->toArray()));
        }
    }

    public function testPlacementTopicViewReplacesTheWholePictureAndCanClearIt(): void
    {
        $registry = new PlacementSnapshot('leader', 7, 3, []);
        $initial = new PlacementViewPicture(new PlacementView('leader', ['host' => [new PeerPlacedAgentEntry('clock', null)]], $registry));
        $empty = new PlacementViewPicture(new PlacementView('leader', [], $registry));
        $cleared = new PlacementViewPicture(null);
        self::assertSame($empty, $initial->withChange(new PlacementViewChange($empty)));
        self::assertSame($cleared, $empty->withChange(new PlacementViewChange($cleared)));
    }

    /** @param array<string, mixed> $body Incomplete picture or change */
    #[DataProvider('malformedPlacementTopicBodies')]
    public function testPlacementTopicRefusesAnIncompleteOrWronglyShapedBody(PeerTopicName $topic, bool $snapshot, array $body): void
    {
        $wire = [
            PeerDTO::TYPE => $snapshot ? PeerTopicSnapshotDTO::MESSAGE_TYPE : PeerTopicChangeDTO::MESSAGE_TYPE,
            PeerTopicSnapshotDTO::FIELD_TOPIC => $topic->value,
            PeerTopicSnapshotDTO::FIELD_VERSION => $snapshot ? 1 : 2,
            ($snapshot ? PeerTopicSnapshotDTO::FIELD_PICTURE : PeerTopicChangeDTO::FIELD_CHANGE) => $body,
        ];
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($wire, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{PeerTopicName, bool, array<string, mixed>}> Incomplete or wrongly shaped bodies */
    public static function malformedPlacementTopicBodies(): iterable
    {
        $hosted = PeerTopicName::HostedAgents;
        yield 'missing recovery key' => [$hosted, true, ['agents' => []]];
        yield 'hosted agents written as a numbered object' => [
            $hosted, true, ['agents' => (object) [new PeerPlacedAgentEntry('clock', null)->toArray()], 'recoverySnapshot' => null],
        ];
        yield 'hosted list with incomplete entry' => [$hosted, true, ['agents' => [['agentIndex' => 'a']], 'recoverySnapshot' => null]];
        yield 'no hosted operation' => [$hosted, false, []];
        yield 'two hosted operations' => [$hosted, false, [
            'upsert' => new PeerPlacedAgentEntry('clock', null)->toArray(),
            'remove' => new HostedAgentRemoval('clock', null, null)->toArray(),
        ]];
        yield 'null recovery change' => [$hosted, false, ['recoverySnapshot' => null]];
        yield 'removal missing the order key' => [$hosted, false, ['remove' => ['agentType' => 'clock', 'agentIndex' => null]]];

        $placement = PeerTopicName::PlacementView;
        yield 'snapshot omits the view' => [$placement, true, ['leaderNodeId' => 'leader']];
        yield 'change omits the view' => [$placement, false, ['leaderNodeId' => 'leader']];
        $view = new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 3, []))->toArray();
        $view[PlacementView::FIELD_AGENTS] = [];
        yield 'empty placement map written as a list' => [$placement, true, ['view' => $view]];
        $view[PlacementView::FIELD_AGENTS] = (object) ['host' => (object) []];
        yield 'node entries written as an object' => [$placement, false, ['view' => $view]];
        $view[PlacementView::FIELD_AGENTS] = (object) [];
        $view[PlacementView::FIELD_LEADER_NODE_ID] = 'other';
        yield 'view names another leader than the registry' => [$placement, true, ['view' => $view]];
    }

    /**
     * Renders a refusal the way a frame read off the wire holds it: decoded JSON, not objects.
     *
     * @param PlacementRefusal $refusal Refusal to render
     * @return array<string, mixed> Decoded refusal payload
     */
    private function wireRefusal(PlacementRefusal $refusal): array
    {
        return json_decode(json_encode($refusal->toArray(), JSON_THROW_ON_ERROR), true);
    }

    private function roundTripStatus(PeerAgentStatusDTO $status): PeerAgentStatusDTO
    {
        $frame = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $status);
        $decoded = PeerDTO::fromWire($frame->toJson());
        self::assertInstanceOf(PeerRequestOutcomeDTO::class, $decoded);
        self::assertInstanceOf(PeerAgentStatusDTO::class, $decoded->reply);
        return $decoded->reply;
    }

}
