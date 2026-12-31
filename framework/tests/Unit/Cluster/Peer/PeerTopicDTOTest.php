<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsOrders;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezeCircle;
use Hilos\Cluster\Peer\Topic\FreezeGeneration;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeProgress;
use Hilos\Cluster\Peer\Topic\FreezeProgressSeen;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
use Hilos\Cluster\Peer\Topic\FreezeWindowAdmission;
use Hilos\Cluster\Peer\Topic\FreezeWindowInitiator;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentFailureKey;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\MembershipBrowserEntrance;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Cluster\Peer\Topic\MembershipPlacement;
use Hilos\Cluster\Peer\Topic\PeerTopicChange;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PeerTopicPicture;
use Hilos\Cluster\Peer\Topic\PlacementViewChange;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimsChange;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Cluster\Peer\Topic\SourceInterestPicture;
use Hilos\Cluster\Peer\Topic\SourceInterestChange;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\DeliveryClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

final class PeerTopicDTOTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>, ?string}> Order arguments and exact receipt fields */
    public static function connectionOrderBodies(): iterable
    {
        yield 'old close' => ['close', [], null];
        yield 'old leave' => ['leaveGroups', ['throughMembershipGeneration' => 1], null];
        yield 'old reassessment' => ['reassessConnection', [], null];
        yield 'release one page delivery' => ['releasePage', [
            'agentId' => 'owner:cart', 'page' => 'cart', 'deliveryId' => 'open-1',
        ], null];
        yield 'join with family' => ['joinGroup', [
            'membershipGeneration' => 2, 'group' => 'cart:a', 'params' => ['unit' => 'kg'], 'family' => 'cart',
        ], 'applied'];
        yield 'revocation of an unfinished join' => ['revokeGroupJoin', [
            'membershipGeneration' => 2, 'group' => 'cart:a', 'groupJoinAttemptId' => 'pending-join',
        ], 'applied'];
        yield 'cancellation at the original agent master' => ['cancelGroupAdmission', [
            'membershipGeneration' => 2, 'groupJoinAttemptId' => 'pending-join',
        ], 'applied'];
        yield 'update' => ['updateGroup', [
            'membershipGeneration' => 2, 'group' => 'cart:a', 'params' => [], 'groupOperationId' => 'pending-update',
        ], 'stale'];
        yield 'leave family' => ['leaveGroupFamily', ['membershipGeneration' => 2, 'family' => 'cart'], 'absent'];
        yield 'compare empty target' => ['compareGroupFamily', ['membershipGeneration' => 2, 'family' => 'cart'], 'empty'];
        foreach (['same', 'different'] as $result) {
            yield "compare {$result}" => ['compareGroupFamily', [
                'membershipGeneration' => 2, 'group' => 'cart:a', 'family' => 'cart',
            ], $result];
        }
    }

    /**
     * @param array<string, mixed> $arguments Flat operation fields from the publisher
     */
    #[DataProvider('connectionOrderBodies')]
    public function testConnectionOrdersAndReceiptsKeepTheirExactTopicWire(string $kind, array $arguments, ?string $outcome): void
    {
        $orderWire = ['id' => 3, 'to' => 'socket', 'toStart' => 'socket-start', 'kind' => $kind, 'acceptKey' => 'tab'] + $arguments;
        $receiptWire = ['originNodeId' => 'admission', 'originStart' => 'admission-start', 'id' => 3]
            + ($outcome === null ? [] : ['groupResult' => $outcome]);
        $order = ConnectionsOrder::fromArray($orderWire);
        $receipt = ConnectionsApplied::fromArray($receiptWire);
        self::assertSame($orderWire, $order->toArray());
        self::assertSame($receiptWire, $receipt->toArray());
        self::assertTrue($order->kind->acceptsGroupResult($receipt->groupResult));
        $pictured = new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([], [$order], [$receipt]));
        $changed = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange(
            [], [], putOrders: [$order], putApplied: [$receipt],
        ));
        foreach ([$pictured, $changed] as $frame) {
            self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
            self::assertEquals(new PeerFrameDelivery(
                DeliveryClass::State,
                PeerLane::Control,
                afterWrites: $kind === 'reassessConnection',
                orderGroups: [],
            ), $frame->frameDelivery());
        }
    }

    public function testAJoinOrderChargesItsGroupAndParamsAndRequiresThemOnTheWire(): void
    {
        $fields = [
            'id' => 3, 'to' => 'socket', 'toStart' => 'socket-start', 'kind' => 'joinGroup', 'acceptKey' => 'tab',
            'membershipGeneration' => 2, 'group' => 'cart:a', 'params' => ['unit' => 'kg'],
        ];
        $order = ConnectionsOrder::fromArray($fields);
        $withoutParams = ConnectionsOrder::fromArray(array_replace($fields, ['params' => []]));
        self::assertSame(strlen('unitkg'), $order->usefulBytes() - $withoutParams->usefulBytes());
        unset($fields['params']);
        $this->expectException(PeerTransportException::class);
        ConnectionsOrder::fromArray($fields);
    }

    public function testTheObservedReleaseChargesItsPageDeliveryAndKeepsItsMeaning(): void
    {
        $fields = [
            'id' => 3, 'to' => 'agent', 'toStart' => 'agent-start', 'kind' => 'releasePage', 'acceptKey' => 'tab',
            'agentId' => 'owner:été', 'page' => 'cart', 'deliveryId' => 'open-1',
        ];
        $order = ConnectionsOrder::fromArray($fields);
        $bytes = strlen(implode('', $fields));
        self::assertSame($bytes, $order->usefulBytes());

        $local = new PeerNodeEntry('agent', 'Agent', NodeRole::Master, [], null);
        $server = new PeerServer('127.0.0.1', 0, $local->toIdentity(), [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $publisher = new PeerNodeSession($server, 'socket', 'session', 'socket-start', static function (): void {});
        $orders = new ConnectionsOrders('agent');
        $orders->beginPublisher($publisher);
        $observation = $orders->prepareObservation($publisher, new ConnectionsPicture([], [$order]));
        self::assertSame([0, $bytes], iterator_to_array($observation, false));
        $orders->observe($publisher, $observation->getReturn());

        $repeated = new ConnectionsChange([], [], putOrders: [ConnectionsOrder::fromArray($fields)]);
        $observation = $orders->prepareObservation($publisher, $repeated, freeze: false);
        iterator_to_array($observation);
        self::assertSame($order, $observation->getReturn()->local->get($order->id));

        foreach (['agentId' => 'owner:other', 'page' => 'detail', 'deliveryId' => 'open-2'] as $field => $value) {
            $changed = ConnectionsOrder::fromArray(array_replace($fields, [$field => $value]));
            try {
                iterator_to_array($orders->prepareObservation($publisher, new ConnectionsChange([], [], putOrders: [$changed]), freeze: false));
                self::fail("A repeated page release changed its {$field}");
            } catch (PeerTransportException $failure) {
                self::assertSame('Connections order 3 changed meaning or returned', $failure->getMessage());
            }
        }
    }

    public function testADeferredOrderCannotBeAcknowledgedAsComplete(): void
    {
        self::assertFalse(ConnectionsOrderKind::UpdateGroup->acceptsGroupResult(null));
        self::assertFalse(ConnectionsOrderKind::CompareGroupFamily->acceptsGroupResult(ConnectionOrderResult::Applied));
        self::assertFalse(ConnectionsOrderKind::LeaveGroups->acceptsGroupResult(ConnectionOrderResult::Applied));
        $this->expectException(PeerTransportException::class);
        ConnectionsApplied::fromArray(['originNodeId' => 'admission', 'originStart' => 'admission-start', 'id' => 3, 'groupResult' => 'deferred']);
    }

    public function testSnapshotCarriesTheCurrentVersionAndTheCompletePicture(): void
    {
        $node = new PeerNodeEntry('b', 'Bee', NodeRole::Slave, [], null);
        $placement = new MembershipPlacement(NodePlacementMode::Blocked, 3);
        $voting = PeerTestVoting::forRole('a');
        $entrance = new MembershipBrowserEntrance(BrowserEntranceState::Open);
        $picture = new MembershipPicture(
            [$node], new MembershipLeadershipClaim(0, false), new MembershipLeaving(null), $placement, $voting, $entrance,
        );
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::Membership, 9, $picture);
        $wire = json_decode($frame->toJson(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'type' => 'peer_topic_snapshot',
            'topic' => 'membership',
            'version' => 9,
            'picture' => [
                'nodes' => [$node->toArray()],
                'leadership' => ['term' => 0, 'leads' => false],
                'leaving' => ['successor' => null],
                'placement' => ['mode' => 'blocked', 'revision' => 3],
                'browserEntrance' => ['state' => 'open'],
                'voting' => [
                    'fileId' => $voting->fileId, 'initialVoters' => ['a'], 'state' => 'initial',
                    'initialPairs' => [['nodeId' => 'a', 'fileId' => $voting->fileId]], 'record' => null, 'quorumSize' => 1,
                ],
            ],
        ], $wire);
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
    }

    public function testSlaveSnapshotCanHaveNeitherLeadershipNorDepartureNorBrowserEntrance(): void
    {
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1, new MembershipPicture([], null, null, PeerTestMembership::open(), null));
        self::assertSame(
            [
                'nodes' => [],
                'leadership' => null,
                'leaving' => null,
                'placement' => ['mode' => 'open', 'revision' => 0],
                'browserEntrance' => null,
                'voting' => null,
            ],
            $frame->toArray()['picture'],
        );
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
    }

    /** @return iterable<string, array{MembershipChange, array<string, mixed>}> */
    public static function changeKinds(): iterable
    {
        $node = new PeerNodeEntry('b', 'Bee', NodeRole::Slave, [], null);
        yield 'node' => [new MembershipChange($node), ['kind' => 'node', 'node' => $node->toArray()]];
        yield 'leadership' => [new MembershipChange(new MembershipLeadershipClaim(2, true)), ['kind' => 'leadership', 'term' => 2, 'leads' => true]];
        yield 'leaving' => [new MembershipChange(new MembershipLeaving('b')), ['kind' => 'leaving', 'successor' => 'b']];
        yield 'leaving without successor' => [new MembershipChange(new MembershipLeaving(null)), ['kind' => 'leaving', 'successor' => null]];
        yield 'placement block' => [
            new MembershipChange(new MembershipPlacement(NodePlacementMode::Blocked, 3)),
            ['kind' => 'placement', 'mode' => 'blocked', 'revision' => 3],
        ];
        $voting = MembershipVoting::fromLocal(PeerTestVoting::local('a', currentTerm: 2), ['a']);
        yield 'voting' => [
            new MembershipChange($voting),
            ['kind' => 'voting', 'voting' => [
                'fileId' => $voting->fileId, 'initialVoters' => ['a'], 'state' => 'active',
                'initialPairs' => [['nodeId' => 'a', 'fileId' => $voting->fileId]], 'record' => null, 'quorumSize' => 1,
            ]],
        ];
        yield 'placement never changed' => [
            new MembershipChange(new MembershipPlacement(NodePlacementMode::Open, 0)),
            ['kind' => 'placement', 'mode' => 'open', 'revision' => 0],
        ];
        yield 'browser entrance before readiness' => [
            new MembershipChange(new MembershipBrowserEntrance(BrowserEntranceState::Starting)),
            ['kind' => 'browser_entrance', 'state' => 'starting'],
        ];
        yield 'browser entrance open' => [
            new MembershipChange(new MembershipBrowserEntrance(BrowserEntranceState::Open)),
            ['kind' => 'browser_entrance', 'state' => 'open'],
        ];
        yield 'browser entrance withdrawn with browsers left' => [
            new MembershipChange(new MembershipBrowserEntrance(BrowserEntranceState::Leaving)),
            ['kind' => 'browser_entrance', 'state' => 'leaving'],
        ];
        yield 'browser entrance withdrawn' => [
            new MembershipChange(new MembershipBrowserEntrance(BrowserEntranceState::Closed)),
            ['kind' => 'browser_entrance', 'state' => 'closed'],
        ];
    }

    #[DataProvider('changeKinds')]
    public function testChangeWire(MembershipChange $change, array $expected): void
    {
        $frame = new PeerTopicChangeDTO(PeerTopicName::Membership, 2, $change);
        $wire = json_decode($frame->toJson(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['type' => 'peer_topic_change', 'topic' => 'membership', 'version' => 2, 'change' => $expected], $wire);
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
    }

    public function testBothFramesDeclareStateAndTakeTheirOrderFromTheTopic(): void
    {
        $snapshot = new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1, new MembershipPicture([], null, null, PeerTestMembership::open(), null));
        $change = new PeerTopicChangeDTO(PeerTopicName::Membership, 2, new MembershipChange(new MembershipLeaving(null)));
        foreach ([$snapshot, $change] as $frame) {
            self::assertEquals(new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, false, []), $frame::delivery());
            self::assertEquals(
                new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, false, [PeerOrderGroup::Placement]),
                $frame->frameDelivery(),
            );
            self::assertTrue($frame->frameDelivery()->isNumbered());
            self::assertFalse($frame->frameDelivery()->carriesAfter());
        }
    }

    public function testWindowInputReplacesOnlyItsOwnFact(): void
    {
        $intent = new FreezeIntent(3, null, [], []);
        $applied = new FreezeApplied('f1:issuer:2', ProtectedModeRuntime::PHASE_VERIFYING, true);
        $before = new FreezePicture($intent, $applied);
        $input = new FreezeWindowInput(
            'f1:issuer:2',
            new FreezeWindowInitiator('backup', null, true, false, ['pass-a', 'pass-b'], new FreezeCircle(0, []), new FreezeProgress(4, null)),
            [new FreezeWindowAdmission('pass-a', 'session-a'), new FreezeWindowAdmission('pass-a', 'session-b')],
        );
        $change = new FreezeChange('windowInput', $input);
        self::assertSame([
            'kind' => 'windowInput',
            'value' => [
                'freezeId' => 'f1:issuer:2',
                'initiator' => [
                    'agentType' => 'backup',
                    'agentIndex' => null,
                    'verify' => true,
                    'refreeze' => false,
                    'passHashes' => ['pass-a', 'pass-b'],
                    'circle' => ['namedCount' => 0, 'sessionTokenHashes' => []],
                    'progress' => ['seq' => 4, 'epoch' => null],
                ],
                'admissions' => [
                    ['passHash' => 'pass-a', 'sessionTokenHash' => 'session-a'],
                    ['passHash' => 'pass-a', 'sessionTokenHash' => 'session-b'],
                ],
            ],
        ], $change->toArray());
        $withInput = $before->withChange(FreezeChange::fromJson($change->toJson()));
        self::assertSame($intent, $withInput->intent);
        self::assertSame($applied, $withInput->applied);
        self::assertEquals($input, $withInput->windowInput);
        $withoutIntent = $withInput->withChange(new FreezeChange(FreezeChange::KIND_INTENT, null));
        self::assertSame($withInput->windowInput, $withoutIntent->windowInput);
        self::assertSame($applied, $withoutIntent->applied);
        $withoutApplied = $withInput->withChange(new FreezeChange(FreezeChange::KIND_APPLIED, null));
        self::assertSame($withInput->windowInput, $withoutApplied->windowInput);
        self::assertSame($intent, $withoutApplied->intent);
        $clear = FreezeChange::fromArray(['kind' => 'windowInput', 'value' => null]);
        self::assertEquals($before, $withInput->withChange($clear));
    }

    public function testWindowInputKeepsAbsentFactsNull(): void
    {
        $input = new FreezeWindowInput('f1:issuer:2', null, []);
        self::assertSame(['freezeId' => 'f1:issuer:2', 'initiator' => null, 'admissions' => []], $input->toArray());
        self::assertEquals($input, FreezeWindowInput::fromJson($input->toJson()));

        $initiator = new FreezeWindowInitiator('backup', 7, false, true, [], null, null);
        self::assertEquals($initiator, FreezeWindowInitiator::fromJson($initiator->toJson()));
    }

    public function testFreezeWindowInputTravelsInTheNumberedChangeAndSnapshot(): void
    {
        $input = new FreezeWindowInput('f1:issuer:2', null, [new FreezeWindowAdmission('pass', 'session')]);
        $picture = new FreezePicture(null, null, $input);
        $snapshot = new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 3, $picture);
        $change = new PeerTopicChangeDTO(PeerTopicName::Freeze, 3, new FreezeChange(FreezeChange::KIND_WINDOW_INPUT, $input));

        self::assertEquals($snapshot, PeerDTO::fromWire($snapshot->toJson()));
        self::assertEquals($change, PeerDTO::fromWire($change->toJson()));
        self::assertEquals($snapshot->frameDelivery(), $change->frameDelivery());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testWindowInputRefusesARepeatedAdmission(bool $fromArray): void
    {
        $admission = new FreezeWindowAdmission('pass-a', 'session-a');
        $input = new FreezeWindowInput('f1:issuer:2', null, [$admission]);
        $this->expectException(PeerTransportException::class);
        if ($fromArray) {
            FreezeWindowInput::fromArray([...$input->toArray(), 'admissions' => [$admission->toArray(), $admission->toArray()]]);
            return;
        }
        new FreezeWindowInput($input->freezeId, null, [$admission, $admission]);
    }

    public function testWindowInputRequiresAValueThatMatchesTheReplacementKind(): void
    {
        $this->expectException(PeerTransportException::class);
        new FreezeChange(FreezeChange::KIND_WINDOW_INPUT, new FreezeIntent(3, null, [], []));
    }

    #[TestWith([[1], 1])]
    #[TestWith([['session-a', 'session-a'], 1])]
    #[TestWith([[], -1])]
    public function testCircleRefusesInvalidCountOrSessionSet(array $hashes, int $count): void
    {
        $this->expectException(PeerTransportException::class);
        new FreezeCircle($count, $hashes);
    }

    #[TestWith([['seq' => 0, 'epoch' => null]])]
    #[TestWith([['seq' => '1', 'epoch' => null]])]
    #[TestWith([['seq' => 1, 'epoch' => false]])]
    #[TestWith([['seq' => 1]])]
    public function testWindowProgressRequiresAnExplicitEpochAndAPositiveIntegerSequence(array $payload): void
    {
        $this->expectException(PeerTransportException::class);
        FreezeProgress::fromArray($payload);
    }

    #[TestWith(['activating', false, null])]
    #[TestWith(['active', true, [
        'passHashes' => [], 'admittedSessionTokenHashes' => [], 'circle' => ['namedCount' => 0, 'sessionTokenHashes' => []],
    ]])]
    #[TestWith(['verifying', true, ['passHashes' => [], 'admittedSessionTokenHashes' => [], 'circle' => null]])]
    public function testTargetRoundTripsAcceptedWindowAndProgress(string $phase, bool $barrierClosed, ?array $window): void
    {
        $data = [
            'phase' => $phase,
            'entryMode' => ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            'barrierClosed' => $barrierClosed,
            'barrierNodeIds' => ['leader'],
            'descriptor' => self::freezeDescriptor()->toArray(),
            'window' => $window,
            'progressEpoch' => 'epoch-a',
            'progressSeen' => [
                ['nodeId' => 'source-a', 'start' => 'run-a', 'seq' => 3],
                ['nodeId' => 'source-a', 'start' => 'run-b', 'seq' => 1],
                ['nodeId' => 'source-b', 'start' => 'run-a', 'seq' => 2],
            ],
        ];
        $target = FreezeTarget::fromArray($data);
        self::assertSame($data, $target->toArray());
        self::assertSame($window['circle'] ?? null, $target->window?->circle?->toArray());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTargetRefusesTwoPositionsForOneSourceRun(bool $fromArray): void
    {
        $position = new FreezeProgressSeen('node-a', 'run-a', 1);
        $later = new FreezeProgressSeen('node-a', 'run-a', 2);
        $window = new FreezeWindow([], [], null);
        $target = new FreezeTarget('verifying', ProtectedModeRuntime::ENTRY_MODE_FREEZE, true, ['node-a'], self::freezeDescriptor(), $window);
        $this->expectException(PeerTransportException::class);
        if ($fromArray) {
            FreezeTarget::fromArray([...$target->toArray(), 'progressSeen' => [$position->toArray(), $later->toArray()]]);
            return;
        }
        new FreezeTarget(
            'verifying', ProtectedModeRuntime::ENTRY_MODE_FREEZE, true, ['node-a'], self::freezeDescriptor(),
            $window, progressSeen: [$position, $later],
        );
    }

    public function testActivatingTargetRefusesAnAcceptedWindow(): void
    {
        $target = new FreezeTarget('activating', ProtectedModeRuntime::ENTRY_MODE_FREEZE, false, ['node-a'], self::freezeDescriptor(), null);
        $this->expectException(PeerTransportException::class);
        FreezeTarget::fromArray([...$target->toArray(), 'window' => new FreezeWindow([], [], null)->toArray()]);
    }

    public function testVerifyingTargetRequiresAnExplicitAcceptedWindow(): void
    {
        $target = new FreezeTarget(
            'verifying', ProtectedModeRuntime::ENTRY_MODE_FREEZE, true, ['node-a'], self::freezeDescriptor(), new FreezeWindow([], [], null),
        );
        $data = $target->toArray();
        $this->expectException(PeerTransportException::class);
        FreezeTarget::fromArray([...$data, 'window' => null, 'progressEpoch' => null, 'progressSeen' => []]);
    }

    public function testAcceptedWindowRefusesRepeatedPasses(): void
    {
        $this->expectException(PeerTransportException::class);
        FreezeWindow::fromArray(['passHashes' => ['pass-a', 'pass-a'], 'admittedSessionTokenHashes' => [], 'circle' => null]);
    }

    public function testFreezeSnapshotCarriesTheTargetBarrierAndWindow(): void
    {
        $descriptor = self::freezeDescriptor()->withFreezeAttemptId('attempt-a');
        $window = new FreezeWindow(['pass-hash'], ['admitted-hash'], new FreezeCircle(1, ['circle-hash']));
        $target = new FreezeTarget('verifying', 'freeze', true, ['leader', 'follower'], $descriptor, $window);
        $intent = new FreezeIntent(3, $target, ['issuer' => 1], ['legacy-round']);
        $applied = new FreezeApplied('f1:issuer:2', 'verifying', false);
        $frame = new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 9, new FreezePicture($intent, $applied));
        self::assertSame([
            'type' => 'peer_topic_snapshot',
            'topic' => 'freeze',
            'version' => 9,
            'picture' => [
                'intent' => [
                    'term' => 3,
                    'target' => [
                        'phase' => 'verifying',
                        'entryMode' => 'freeze',
                        'barrierClosed' => true,
                        'barrierNodeIds' => ['leader', 'follower'],
                        'descriptor' => [
                            'operation' => 'restore',
                            'initiatorAgentType' => 'backup',
                            'initiatorAgentIndex' => 7,
                            'initiatorNodeId' => 'operator-node',
                            'initiatorSessionTokenHash' => 'operator-hash',
                            'freezeId' => 'f1:issuer:2',
                            'freezeAttemptId' => 'attempt-a',
                        ],
                        'window' => [
                            'passHashes' => ['pass-hash'],
                            'admittedSessionTokenHashes' => ['admitted-hash'],
                            'circle' => ['namedCount' => 1, 'sessionTokenHashes' => ['circle-hash']],
                        ],
                        'progressEpoch' => null,
                        'progressSeen' => [],
                    ],
                    'releasedThrough' => ['issuer' => 1],
                    'releasedLegacyIds' => ['legacy-round'],
                ],
                'applied' => ['freezeId' => 'f1:issuer:2', 'phase' => 'verifying', 'barrierReady' => false],
                'windowInput' => null,
            ],
        ], json_decode($frame->toJson(), true, flags: JSON_THROW_ON_ERROR));
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
        self::assertEquals($frame, PeerTopicSnapshotDTO::fromArray($frame->toArray()));
        self::assertEquals($frame, PeerTopicSnapshotDTO::fromJson($frame->toJson()));
        self::assertEquals(
            new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, false, [PeerOrderGroup::ProtectedMode]),
            $frame->frameDelivery(),
        );

        $legacy = $frame->toArray();
        unset($legacy['picture']['intent']['target']['descriptor']['freezeAttemptId']);
        self::assertNull(PeerTopicSnapshotDTO::fromArray($legacy)->picture->intent->target->descriptor->freezeAttemptId);
    }

    public function testFreezeChangesCarryOneTypedFactOrItsExplicitRemoval(): void
    {
        $target = new FreezeTarget('verifying', 'verification_window', false, [], self::freezeDescriptor(), new FreezeWindow([], [], null));
        $intent = new FreezeIntent(3, $target, [], []);
        $applied = new FreezeApplied('f1:issuer:2', 'verifying', true);
        $inactive = new FreezeApplied('f1:issuer:2', 'inactive', false);
        foreach ([
            new FreezeChange('intent', $intent),
            new FreezeChange('applied', $applied),
            new FreezeChange('applied', $inactive),
            new FreezeChange('intent', null),
            new FreezeChange('applied', null),
        ] as $change) {
            $frame = new PeerTopicChangeDTO(PeerTopicName::Freeze, 2, $change);
            self::assertEquals(
                ['type' => 'peer_topic_change', 'topic' => 'freeze', 'version' => 2,
                    'change' => ['kind' => $change->kind, 'value' => $change->value?->toArray()]],
                $frame->toArray(),
            );
            self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
            self::assertEquals($frame, PeerTopicChangeDTO::fromJson($frame->toJson()));
            self::assertEquals($frame, PeerTopicChangeDTO::fromArray($frame->toArray()));
            self::assertEquals(
                new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, false, [PeerOrderGroup::ProtectedMode]),
                $frame->frameDelivery(),
            );
        }
    }

    #[TestWith([false, []])]
    #[TestWith([false, [2]])]
    #[TestWith([true, []])]
    #[TestWith([true, [2]])]
    public function testFreezeEnvelopeRequiresTheReleaseMapToBeAJsonObject(bool $snapshot, array $list): void
    {
        $intent = new FreezeIntent(4, null, [], []);
        $frame = $snapshot
            ? new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, new FreezePicture($intent, null))
            : new PeerTopicChangeDTO(PeerTopicName::Freeze, 2, new FreezeChange('intent', $intent));
        $wire = json_decode($frame->toJson(), flags: JSON_THROW_ON_ERROR);
        $wireIntent = $snapshot ? $wire->picture->intent : $wire->change->value;
        self::assertInstanceOf(stdClass::class, $wireIntent->releasedThrough);
        self::assertSame([], (array) $wireIntent->releasedThrough);

        $wireIntent->releasedThrough = $list;
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($wire, JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{
     *     PeerTopicName, PeerTopicPicture|PeerTopicChange, string, array<string, mixed>, bool, list<PeerOrderGroup>
     * }> New topic bodies and their wire and delivery contracts
     */
    public static function topicBodies(): iterable
    {
        yield 'empty source interest snapshot' => [
            PeerTopicName::SourceInterest, new SourceInterestPicture([], []), 'source_interest',
            ['rtCollections' => [], 'dbCollections' => []], false, [],
        ];
        yield 'source interest replacement' => [
            PeerTopicName::SourceInterest, new SourceInterestChange(new SourceInterestPicture(['rows', '0'], ['rows'])), 'source_interest',
            ['rtCollections' => ['rows', '0'], 'dbCollections' => ['rows']], false, [],
        ];
        yield 'connections snapshot' => [
            PeerTopicName::BrowserConnections, new ConnectionsPicture(['tab-a']), 'browser_connections',
            ['acceptKeys' => ['tab-a'], 'orders' => [], 'applied' => []], false, [],
        ];
        yield 'connections change' => [
            PeerTopicName::BrowserConnections, new ConnectionsChange(['tab-b'], ['tab-a']), 'browser_connections',
            ['opened' => ['tab-b'], 'closed' => ['tab-a'], 'putOrders' => [], 'removeOrders' => [], 'putApplied' => [], 'removeApplied' => []],
            false, [],
        ];

        $claim = new PeerRtClaimEntry('owner:a', 'owner', 'a', ['singletons', 'rows'], ['singletons'], ['rows' => ['row-a']]);
        $claims = ['claims' => [[
            'agentId' => 'owner:a',
            'agentType' => 'owner',
            'agentIndex' => 'a',
            'collectionKeys' => ['singletons', 'rows'],
            'partialCollectionKeys' => ['singletons'],
            'keysByCollection' => ['rows' => ['row-a']],
        ]]];
        yield 'RT claims snapshot' => [PeerTopicName::RtClaims, new RtClaimsPicture([$claim]), 'rt_claims', $claims, true, []];
        yield 'RT claims change' => [PeerTopicName::RtClaims, new RtClaimsChange([$claim]), 'rt_claims', $claims, true, []];

        $refusal = new RtClaimRefusal('rows', ['row-a'], 'owner', 'a', 'owner:a', 'holder', 'owner:b', 4);
        $refusals = ['refusals' => [[
            'collectionKey' => 'rows',
            'stateIds' => ['row-a'],
            'agentType' => 'owner',
            'agentIndex' => 'a',
            'agentId' => 'owner:a',
            'holderNodeId' => 'holder',
            'holderAgentId' => 'owner:b',
            'authorityTerm' => 4,
        ]]];
        yield 'RT claim refusals snapshot' => [
            PeerTopicName::RtClaimRefusals, new RtClaimRefusalsPicture([$refusal]), 'rt_claim_refusals', $refusals, true, [PeerOrderGroup::Agent],
        ];
        yield 'RT claim refusals change' => [
            PeerTopicName::RtClaimRefusals, new RtClaimRefusalsChange([$refusal]), 'rt_claim_refusals', $refusals, true, [PeerOrderGroup::Agent],
        ];

        $id = new PlacementId('leader', 7, 2);
        $entry = new PeerPlacedAgentEntry('render', 'a', $id, PlacementState::Started, workerStarted: true);
        $entryWire = [
            PeerPlacedAgentEntry::FIELD_AGENT_TYPE => 'render',
            PeerPlacedAgentEntry::FIELD_AGENT_INDEX => 'a',
            PeerPlacedAgentEntry::FIELD_PLACEMENT_ID => $id->toArray(),
            PeerPlacedAgentEntry::FIELD_STATE => PlacementState::Started->value,
            PeerPlacedAgentEntry::FIELD_WORKER_STARTED => true,
        ];
        $recovery = new PlacementSnapshot('leader', 7, 4, []);
        $agentOrder = [PeerOrderGroup::Agent];
        yield 'empty hosted agents snapshot' => [
            PeerTopicName::HostedAgents, new HostedAgentsPicture([], null), 'hosted_agents',
            ['agents' => [], 'failures' => [], 'recoverySnapshot' => null], true, $agentOrder,
        ];
        yield 'hosted agents snapshot with recovery' => [
            PeerTopicName::HostedAgents, new HostedAgentsPicture([$entry], $recovery), 'hosted_agents',
            ['agents' => [$entryWire], 'failures' => [], 'recoverySnapshot' => $recovery->toArray()], true, $agentOrder,
        ];
        yield 'hosted agent upsert' => [
            PeerTopicName::HostedAgents, new HostedAgentsChange($entry), 'hosted_agents',
            ['upsert' => $entryWire], true, $agentOrder,
        ];
        $generation = '0123456789abcdef0123456789abcdef';
        $confirmed = new PeerPlacedAgentEntry('render', 'a', $id, PlacementState::Started, true, $generation);
        $confirmedWire = $entryWire + ['pageMirrorGeneration' => $generation];
        yield 'hosted snapshot with mirror generation' => [
            PeerTopicName::HostedAgents, new HostedAgentsPicture([$confirmed], null), 'hosted_agents',
            ['agents' => [$confirmedWire], 'failures' => [], 'recoverySnapshot' => null], true, $agentOrder,
        ];
        yield 'hosted upsert with mirror generation' => [
            PeerTopicName::HostedAgents, new HostedAgentsChange($confirmed), 'hosted_agents',
            ['upsert' => $confirmedWire], true, $agentOrder,
        ];
        yield 'hosted agent removal' => [
            PeerTopicName::HostedAgents, new HostedAgentsChange(new HostedAgentRemoval('render', null, null)), 'hosted_agents',
            ['remove' => [
                PeerPlacedAgentEntry::FIELD_AGENT_TYPE => 'render',
                PeerPlacedAgentEntry::FIELD_AGENT_INDEX => null,
                PeerPlacedAgentEntry::FIELD_PLACEMENT_ID => null,
            ]], true, $agentOrder,
        ];
        yield 'hosted agent removal with order identity' => [
            PeerTopicName::HostedAgents, new HostedAgentsChange(new HostedAgentRemoval('render', 'a', $id)), 'hosted_agents',
            ['remove' => [
                PeerPlacedAgentEntry::FIELD_AGENT_TYPE => 'render',
                PeerPlacedAgentEntry::FIELD_AGENT_INDEX => 'a',
                PeerPlacedAgentEntry::FIELD_PLACEMENT_ID => $id->toArray(),
            ]], true, $agentOrder,
        ];
        $failureKey = new HostedAgentFailureKey('render', 'a', new PlacementId('leader', 7, 1));
        $failureKeyWire = ['agentType' => 'render', 'agentIndex' => 'a', 'placementId' => ['leaderNodeId' => 'leader', 'term' => 7, 'sequence' => 1]];
        $failure = new HostedAgentFailure($failureKey, 'worker unavailable', 8, true);
        $failureWire = $failureKeyWire + ['reason' => 'worker unavailable', 'authorityTerm' => 8, 'workerStarted' => true];
        yield 'replacement alongside failure of the previous order' => [
            PeerTopicName::HostedAgents, new HostedAgentsPicture([$entry], $recovery, [$failure]), 'hosted_agents',
            ['agents' => [$entryWire], 'failures' => [$failureWire], 'recoverySnapshot' => $recovery->toArray()], true, $agentOrder,
        ];
        yield 'hosted agent failure' => [
            PeerTopicName::HostedAgents, new HostedAgentsChange($failure), 'hosted_agents', ['failed' => $failureWire], true, $agentOrder,
        ];
        yield 'clear hosted agent failure' => [
            PeerTopicName::HostedAgents, new HostedAgentsChange($failureKey), 'hosted_agents', ['clearFailure' => $failureKeyWire], true, $agentOrder,
        ];
        yield 'hosted agents recovery replacement' => [
            PeerTopicName::HostedAgents, new HostedAgentsChange($recovery), 'hosted_agents',
            ['recoverySnapshot' => $recovery->toArray()], true, $agentOrder,
        ];
        $noView = new PlacementViewPicture(null);
        yield 'no placement view snapshot' => [PeerTopicName::PlacementView, $noView, 'placement_view', ['view' => null], false, []];
        yield 'placement view cleared' => [
            PeerTopicName::PlacementView, new PlacementViewChange($noView), 'placement_view', ['view' => null], false, [],
        ];
    }

    public function testHostedFailureAndItsClearOnlyChangeTheirExactOrder(): void
    {
        $agent = new PeerPlacedAgentEntry('render', 'a', new PlacementId('leader', 7, 2), PlacementState::Started, workerStarted: true);
        $old = new HostedAgentFailure(new HostedAgentFailureKey('render', 'a', new PlacementId('leader', 7, 1)), 'old worker failed', 7, true);
        $current = new HostedAgentFailure(new HostedAgentFailureKey('render', 'a', $agent->placementId), 'current worker failed', 7, true);
        $picture = new HostedAgentsPicture([$agent], null);

        $picture = $picture->withChange(new HostedAgentsChange($old));
        self::assertSame([$agent], $picture->agents);
        self::assertSame([$old], $picture->failures());
        $picture = $picture->withChange(new HostedAgentsChange($current));
        self::assertSame([], $picture->agents);
        self::assertSame([$old, $current], $picture->failures());
        $picture = $picture->withChange(new HostedAgentsChange($old->key));
        self::assertSame([$current], $picture->failures());
        self::assertEquals($picture, $picture->withChange(new HostedAgentsChange($old->key)));
    }

    #[TestWith(['{"agents":[],"recoverySnapshot":null}'])]
    #[TestWith(['{"agents":[],"failures":{},"recoverySnapshot":null}'])]
    #[TestWith(['{"agents":[],"failures":[[]],"recoverySnapshot":null}'])]
    public function testHostedSnapshotRequiresAnExplicitListOfFailures(string $body): void
    {
        $this->expectException(PeerTransportException::class);
        HostedAgentsPicture::fromJson($body);
    }

    #[TestWith(['failed', 'placementId'])]
    #[TestWith(['failed', 'reason'])]
    #[TestWith(['failed', 'authorityTerm'])]
    #[TestWith(['failed', 'workerStarted'])]
    #[TestWith(['clearFailure', 'placementId'])]
    public function testHostedFailureChangesRequireTheExactOrderAndDiagnosticFields(string $kind, string $missing): void
    {
        $failure = new HostedAgentFailure(
            new HostedAgentFailureKey('render', null, new PlacementId('leader', 7, 1)), 'worker unavailable', 7, false,
        );
        $wire = ($kind === 'failed' ? $failure : $failure->key)->toArray();
        unset($wire[$missing]);
        $this->expectException(PeerTransportException::class);
        HostedAgentsChange::fromArray([$kind => $wire]);
    }

    public function testSourceInterestNormalizesEachCollectionListInReportOrder(): void
    {
        $picture = SourceInterestPicture::fromArray([
            'rtCollections' => ['rows', '', 17, '0', 'rows', 'connections'],
            'dbCollections' => ['rows', '0'],
        ]);
        self::assertSame(['rows', '0', 'connections'], $picture->rtCollections);
        self::assertSame(['rows', '0'], $picture->dbCollections);
    }

    #[TestWith([['dbCollections' => []]])]
    #[TestWith([['rtCollections' => [], 'dbCollections' => ['name' => 'rows']]])]
    public function testSourceInterestNeedsBothCompleteLists(array $picture): void
    {
        $this->expectException(PeerTransportException::class);
        SourceInterestPicture::fromArray($picture);
    }

    #[TestWith([PeerTopicName::HostedAgents, 'hosted_agents'])]
    #[TestWith([PeerTopicName::PlacementView, 'placement_view'])]
    public function testPlacementTopicResyncUsesNumberedReliableControl(PeerTopicName $topic, string $wireTopic): void
    {
        $frame = new PeerTopicResyncDTO($topic);
        self::assertSame(['type' => 'peer_topic_resync', 'topic' => $wireTopic], $frame->toArray());
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
        self::assertEquals(new PeerFrameDelivery(DeliveryClass::Reliable, PeerLane::Control, false, []), $frame->frameDelivery());
        self::assertTrue($frame->frameDelivery()->isNumbered());
        self::assertFalse(PeerRequestWire::isApplicationRequest($frame->getType()));
    }

    #[TestWith([[]])]
    #[TestWith([[PeerTopicResyncDTO::FIELD_TOPIC => PeerTopicName::Membership->value]])]
    public function testResyncRequiresAnEligibleTopic(array $data): void
    {
        $this->expectException(PeerTransportException::class);
        PeerTopicResyncDTO::fromArray($data);
    }

    /**
     * @param array<string, mixed> $expected Expected body fields
     * @param list<PeerOrderGroup> $groups Expected order groups
     */
    #[DataProvider('topicBodies')]
    public function testTopicBodyAndDeliveryMatchTheEnvelope(
        PeerTopicName $topic,
        PeerTopicPicture|PeerTopicChange $body,
        string $wireTopic,
        array $expected,
        bool $afterWrites,
        array $groups,
    ): void {
        if ($body instanceof PeerTopicPicture) {
            $frame = new PeerTopicSnapshotDTO($topic, 1, $body);
            $wire = ['type' => 'peer_topic_snapshot', 'topic' => $wireTopic, 'version' => 1, 'picture' => $expected];
            $bodyField = PeerTopicSnapshotDTO::FIELD_PICTURE;
            $otherBody = new MembershipPicture([], null, null, PeerTestMembership::open(), null);
        } else {
            $frame = new PeerTopicChangeDTO($topic, 2, $body);
            $wire = ['type' => 'peer_topic_change', 'topic' => $wireTopic, 'version' => 2, 'change' => $expected];
            $bodyField = PeerTopicChangeDTO::FIELD_CHANGE;
            $otherBody = new MembershipChange(new MembershipLeaving(null));
        }

        self::assertSame($wire, json_decode($frame->toJson(), true, flags: JSON_THROW_ON_ERROR));
        self::assertEquals($frame, PeerDTO::fromWire($frame->toJson()));
        self::assertEquals(new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, $afterWrites, $groups), $frame->frameDelivery());
        self::assertSame($afterWrites, $frame->frameDelivery()->carriesAfter());

        $frameClass = $frame::class;
        try {
            new $frameClass($topic, $frame->version, $otherBody);
            self::fail('A membership body belongs to a different topic');
        } catch (PeerTransportException $failure) {
            self::assertStringContainsString($wireTopic, $failure->getMessage());
        }

        $wire[$bodyField] = $otherBody->toArray();
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($wire, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{bool, array<string, mixed>}> Mistakes in each hosted envelope */
    public static function invalidHostedGenerations(): iterable
    {
        $generation = '0123456789abcdef0123456789abcdef';
        $confirmed = [
            PeerPlacedAgentEntry::FIELD_PLACEMENT_ID => (new PlacementId('leader', 7, 2))->toArray(),
            PeerPlacedAgentEntry::FIELD_STATE => PlacementState::Started->value,
            PeerPlacedAgentEntry::FIELD_WORKER_STARTED => true,
        ];
        $mistakes = [
            'explicit null' => ['pageMirrorGeneration' => null] + $confirmed,
            'number' => ['pageMirrorGeneration' => 123] + $confirmed,
            'short identifier' => ['pageMirrorGeneration' => substr($generation, 0, -1)] + $confirmed,
            'uppercase identifier' => ['pageMirrorGeneration' => strtoupper($generation)] + $confirmed,
            'identifier with trailing newline' => ['pageMirrorGeneration' => $generation . "\n"] + $confirmed,
            'no order' => ['pageMirrorGeneration' => $generation] + array_diff_key($confirmed, [PeerPlacedAgentEntry::FIELD_PLACEMENT_ID => true]),
            'no hosted state' => ['pageMirrorGeneration' => $generation] + array_diff_key($confirmed, [PeerPlacedAgentEntry::FIELD_STATE => true]),
            'placing' => ['pageMirrorGeneration' => $generation, PeerPlacedAgentEntry::FIELD_STATE => PlacementState::Placing->value]
                + array_diff_key($confirmed, [PeerPlacedAgentEntry::FIELD_WORKER_STARTED => true]),
            'no worker report' => ['pageMirrorGeneration' => $generation, PeerPlacedAgentEntry::FIELD_WORKER_STARTED => false] + $confirmed,
        ];
        foreach ($mistakes as $name => $entry) {
            yield "snapshot with {$name}" => [true, $entry];
            yield "upsert with {$name}" => [false, $entry];
        }
    }

    /** @param array<string, mixed> $proof Hosted order and generation as sent by the peer */
    #[DataProvider('invalidHostedGenerations')]
    public function testHostedTopicsRejectInvalidPageMirrorGenerations(bool $snapshot, array $proof): void
    {
        $entry = [PeerPlacedAgentEntry::FIELD_AGENT_TYPE => 'render', PeerPlacedAgentEntry::FIELD_AGENT_INDEX => 'a'] + $proof;
        $wire = $snapshot
            ? ['type' => 'peer_topic_snapshot', 'picture' => ['agents' => [$entry], 'failures' => [], 'recoverySnapshot' => null]]
            : ['type' => 'peer_topic_change', 'change' => ['upsert' => $entry]];

        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode($wire + ['topic' => 'hosted_agents', 'version' => 1], JSON_THROW_ON_ERROR));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTypedTopicEnvelopeRefusesAnotherTopicsPayload(bool $snapshot): void
    {
        $this->expectException(PeerTransportException::class);
        if ($snapshot) {
            new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1, new FreezePicture(null, null));
        } else {
            new PeerTopicChangeDTO(PeerTopicName::Freeze, 2, new MembershipChange(new MembershipLeaving(null)));
        }
    }

    #[TestWith([['phase' => 'active']])]
    #[TestWith([['phase' => 'activating', 'barrierClosed' => true, 'barrierNodeIds' => ['leader']]])]
    #[TestWith([['entryMode' => 'freeze', 'barrierNodeIds' => ['leader']]])]
    #[TestWith([['entryMode' => 'freeze', 'barrierClosed' => true]])]
    #[TestWith([['barrierNodeIds' => ['node', 'node']]])]
    #[TestWith([['barrierNodeIds' => ['']]])]
    #[TestWith([['barrierNodeIds' => null]])]
    public function testFreezeTargetRejectsAnInvalidPhaseOrBarrier(array $fields): void
    {
        $target = new FreezeTarget('verifying', 'verification_window', false, [], self::freezeDescriptor(), new FreezeWindow([], [], null));
        $this->expectException(PeerTransportException::class);
        FreezeTarget::fromArray([...$target->toArray(), ...$fields]);
    }

    public function testFreezeTargetRequiresAnExplicitBarrierListEvenWithoutPeers(): void
    {
        $target = new FreezeTarget('verifying', 'verification_window', false, [], self::freezeDescriptor(), new FreezeWindow([], [], null));
        $payload = $target->toArray();
        unset($payload['barrierNodeIds']);
        $this->expectException(PeerTransportException::class);
        FreezeTarget::fromArray($payload);
    }

    #[TestWith([['circle' => ['namedCount' => -1, 'sessionTokenHashes' => []]]])]
    #[TestWith([['admittedSessionTokenHashes' => ['']]])]
    #[TestWith([['circle' => ['namedCount' => 1, 'sessionTokenHashes' => ['first' => 'circle-hash']]]])]
    public function testFreezeWindowRequiresAValidCountAndHashLists(array $fields): void
    {
        $window = new FreezeWindow([], [], null);
        $this->expectException(PeerTransportException::class);
        FreezeWindow::fromArray([...$window->toArray(), ...$fields]);
    }

    #[TestWith([['kind' => 'applied', 'value' => ['term' => 1, 'target' => null, 'releasedThrough' => [], 'releasedLegacyIds' => []]]])]
    #[TestWith([['kind' => 'intent']])]
    #[TestWith([['kind' => 'applied', 'value' => ['freezeId' => 'legacy-round', 'phase' => 'inactive', 'barrierReady' => true]]])]
    #[TestWith([['kind' => 'intent', 'value' => ['term' => 0, 'target' => null, 'releasedThrough' => [], 'releasedLegacyIds' => []]]])]
    public function testFreezeChangeRequiresACompleteFactOfTheDeclaredKind(array $payload): void
    {
        $this->expectException(PeerTransportException::class);
        PeerTopicChangeDTO::fromArray(['topic' => 'freeze', 'version' => 2, 'change' => $payload]);
    }

    public function testFreezeReleaseMapCanCarryAnIssuerWithANumericName(): void
    {
        $intent = FreezeIntent::fromJson('{"term":1,"target":null,"releasedThrough":{"0":2},"releasedLegacyIds":[]}');
        self::assertTrue($intent->allowsRelease('f1:0:1'));
        self::assertFalse($intent->allowsRelease('f1:0:3'));
        self::assertStringContainsString('"releasedThrough":{"0":2}', $intent->toJson());
    }

    public function testFreezeReleaseEvidenceCoversEarlierRoundsOfOnlyTheSameIssuer(): void
    {
        $issuer = new FreezeGeneration();
        $first = $issuer->nextId();
        $second = $issuer->nextId();
        $later = $issuer->nextId();
        $other = new FreezeGeneration()->nextId();
        self::assertSame(1, FreezeGeneration::parse($first)['ordinal']);
        self::assertSame(2, FreezeGeneration::parse($second)['ordinal']);
        self::assertSame(FreezeGeneration::parse($first)['issuer'], FreezeGeneration::parse($second)['issuer']);

        $initial = new FreezeIntent(3, null, [], []);
        self::assertFalse($initial->allowsRelease($first));
        $intent = $initial->withRelease($second, null)->withRelease($first, null)->withRelease('legacy-round', null);
        $restored = FreezeIntent::fromJson($intent->toJson());
        self::assertCount(1, $restored->releasedThrough);
        self::assertTrue($restored->allowsRelease($first));
        self::assertTrue($restored->allowsRelease($second));
        self::assertFalse($restored->allowsRelease($later));
        self::assertFalse($restored->allowsRelease($other));
        self::assertTrue($restored->allowsRelease('legacy-round'));
        self::assertFalse($restored->allowsRelease('legacy-round-2'));
    }

    #[TestWith(['members', 1])]
    #[TestWith(['membership', 0])]
    #[TestWith(['membership', '1'])]
    public function testSnapshotRequiresAKnownTopicAndPositiveIntegerVersion(string $topic, int|string $version): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            'type' => PeerTopicSnapshotDTO::MESSAGE_TYPE, 'topic' => $topic, 'version' => $version,
            'picture' => [
                'nodes' => [], 'leadership' => null, 'leaving' => null, 'placement' => ['mode' => 'open', 'revision' => 0],
                'browserEntrance' => null, 'voting' => null,
            ],
        ], JSON_THROW_ON_ERROR));
    }

    #[TestWith(['members', 2, ['kind' => 'leaving', 'successor' => null]])]
    #[TestWith(['membership', 1, ['kind' => 'leaving', 'successor' => null]])]
    #[TestWith(['membership', 2, ['kind' => 'voting', 'voting' => null]])]
    #[TestWith(['membership', 2, ['kind' => 'roster']])]
    #[TestWith(['membership', 2, ['kind' => 'leadership', 'term' => 1]])]
    #[TestWith(['membership', 2, ['kind' => 'leaving']])]
    #[TestWith(['membership', 2, ['kind' => 'placement', 'revision' => 1]])]
    #[TestWith(['membership', 2, ['kind' => 'placement', 'mode' => 'closed', 'revision' => 1]])]
    #[TestWith(['membership', 2, ['kind' => 'placement', 'mode' => 'blocked']])]
    #[TestWith(['membership', 2, ['kind' => 'placement', 'mode' => 'blocked', 'revision' => '1']])]
    #[TestWith(['membership', 2, ['kind' => 'placement', 'mode' => 'blocked', 'revision' => -1]])]
    #[TestWith(['membership', 2, ['kind' => 'browser_entrance']])]
    #[TestWith(['membership', 2, ['kind' => 'browser_entrance', 'state' => null]])]
    #[TestWith(['membership', 2, ['kind' => 'browser_entrance', 'state' => 'blocked']])]
    public function testChangeRequiresAKnownTopicVersionAndTypedFact(string $topic, int $version, array $change): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            'type' => PeerTopicChangeDTO::MESSAGE_TYPE, 'topic' => $topic, 'version' => $version, 'change' => $change,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Each picture is whole but for the one fact its case names.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function incompletePictures(): iterable
    {
        $whole = [
            'nodes' => [], 'leadership' => null, 'leaving' => null, 'placement' => ['mode' => 'open', 'revision' => 0],
            'browserEntrance' => null, 'voting' => null,
        ];
        yield 'node that is no entry' => [['nodes' => ['b']] + $whole];
        yield 'leadership flag as a number' => [['leadership' => ['term' => 0, 'leads' => 0]] + $whole];
        yield 'no word of a departure' => [array_diff_key($whole, ['leaving' => true])];
        yield 'no placement' => [array_diff_key($whole, ['placement' => true])];
        yield 'empty placement' => [['placement' => null] + $whole];
        yield 'unknown placement mode' => [['placement' => ['mode' => 'closed', 'revision' => 0]] + $whole];
        yield 'placement mode as a flag' => [['placement' => ['mode' => true, 'revision' => 0]] + $whole];
        yield 'placement without a revision' => [['placement' => ['mode' => 'open']] + $whole];
        yield 'placement revision as a string' => [['placement' => ['mode' => 'open', 'revision' => '0']] + $whole];
        yield 'negative placement revision' => [['placement' => ['mode' => 'open', 'revision' => -1]] + $whole];
        yield 'no word of a browser entrance' => [array_diff_key($whole, ['browserEntrance' => true])];
        yield 'browser entrance as a bare state' => [['browserEntrance' => 'open'] + $whole];
        yield 'browser entrance without a state' => [['browserEntrance' => []] + $whole];
        yield 'unknown browser entrance state' => [['browserEntrance' => ['state' => 'blocked']] + $whole];
        yield 'no word of voting' => [array_diff_key($whole, ['voting' => true])];
    }

    #[DataProvider('incompletePictures')]
    public function testIncompletePictureIsRefusedAsAWhole(array $picture): void
    {
        $this->expectException(PeerTransportException::class);
        PeerDTO::fromWire(json_encode([
            'type' => PeerTopicSnapshotDTO::MESSAGE_TYPE, 'topic' => 'membership', 'version' => 1, 'picture' => $picture,
        ], JSON_THROW_ON_ERROR));
    }

    public function testNodeEntryRoundTrips(): void
    {
        $entry = new PeerNodeEntry(
            'node-b', 'Node node-b', NodeRole::Slave, ['cpu'], PeerAddress::fromString('10.0.0.2:9000'), 'peer-start',
        );

        $restored = PeerNodeEntry::fromArray($entry->toArray());

        $this->assertSame('node-b', $restored->nodeId);
        $this->assertSame('Node node-b', $restored->name);
        $this->assertSame(NodeRole::Slave, $restored->role);
        $this->assertSame(['cpu'], $restored->capabilities);
        $this->assertSame('10.0.0.2:9000', $restored->address?->toString());
        $this->assertSame('peer-start', $restored->start);
    }

    /**
     * An entry carries membership and no liveness (HIL-1059): a node takes liveness only from its
     * own link, so there is nothing a neighbour could hand over.
     */
    public function testNodeEntryCarriesNoLiveness(): void
    {
        $entry = new PeerNodeEntry('node-b', 'Node node-b', NodeRole::Slave, ['cpu'], PeerAddress::fromString('10.0.0.2:9000'));

        $this->assertArrayNotHasKey('online', $entry->toArray());
        $this->assertSame(
            [
                PeerNodeEntry::FIELD_NODE_ID,
                PeerNodeEntry::FIELD_NODE_NAME,
                PeerNodeEntry::FIELD_NODE_ROLE,
                PeerNodeEntry::FIELD_NODE_CAPABILITIES,
                PeerNodeEntry::FIELD_ADDRESS,
                PeerNodeEntry::FIELD_START,
            ],
            array_keys($entry->toArray()),
        );
    }

    public function testNodeEntryBridgesNodeAndIdentity(): void
    {
        $node = ClusterNode::fromIdentity(
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, ['gpu-local'], PeerAddress::fromString('10.0.0.1:8095')),
            true,
            100.0,
        );

        $entry = PeerNodeEntry::fromNode($node);
        $this->assertSame('node-a', $entry->nodeId);
        $this->assertSame('Node node-a', $entry->name);
        $this->assertArrayNotHasKey('online', $entry->toArray(), 'The registry\'s liveness stays with the registry');

        $identity = $entry->toIdentity();
        $this->assertSame('node-a', $identity->nodeId);
        $this->assertSame('Node node-a', $identity->name);
        $this->assertSame(NodeRole::Master, $identity->role);
        $this->assertSame($entry->toArray(), PeerNodeEntry::fromIdentity($identity)->toArray());
        $this->assertSame('10.0.0.1:8095', $identity->address?->toString());
    }

    /** @return iterable<string, array{array<string, mixed>}> Absent, blank or mistyped names */
    public static function invalidNames(): iterable
    {
        yield 'absent' => [[]];
        yield 'empty' => [['name' => '']];
        yield 'whitespace' => [['name' => '   ']];
        yield 'number' => [['name' => 42]];
        yield 'null' => [['name' => null]];
    }

    /** @param array<string, mixed> $nameFields Broken name field */
    #[DataProvider('invalidNames')]
    public function testNodeEntryRejectsInvalidNames(array $nameFields): void
    {
        $payload = new PeerNodeEntry('node-a', 'Node A', NodeRole::Master, [], null)->toArray();
        unset($payload[PeerNodeEntry::FIELD_NODE_NAME]);
        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('name');

        PeerNodeEntry::fromArray([...$payload, ...$nameFields]);
    }

    public function testNodeEntryRejectsInvalidRole(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerNodeEntry::fromArray([
            PeerNodeEntry::FIELD_NODE_ID => 'node-b',
            PeerNodeEntry::FIELD_NODE_NAME => 'Node B',
            PeerNodeEntry::FIELD_NODE_ROLE => 'overlord',
        ]);
    }

    private static function freezeDescriptor(): ProtectedModeQuiesceData
    {
        return new ProtectedModeQuiesceData('restore', 'backup', 7, 'operator-node', 'operator-hash', 'f1:issuer:2');
    }
}
