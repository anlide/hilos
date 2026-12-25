<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentFailureKey;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementRestartSink;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\PlacementVerdictSink;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/** Cancellation races shorter than a stand tick, driven without processes or wall-clock waits. */
final class ClusterPlacementCancellationTest extends TestCase
{
    protected function tearDown(): void
    {
        Hilos::$cluster = null;
        Logger::resetLogFile();
        parent::tearDown();
    }

    /** @return iterable<string, array{PlacementState, ?string}> Waiting states and optional history */
    public static function waitingRecords(): iterable
    {
        foreach ([PlacementState::Failed, PlacementState::Unplaced] as $state) {
            yield $state->value . ' without host' => [$state, null];
            yield $state->value . ' with history' => [$state, 'old'];
        }
    }

    /**
     * @param PlacementState $state Waiting state being canceled
     * @param ?string $previousNode Last attempted host
     */
    #[DataProvider('waitingRecords')]
    public function testWaitingCancellationNeedsNoAddresseeAndCannotRetry(PlacementState $state, ?string $previousNode): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::failed('render', '7', 'no worker'));
        $placement->registry()->put(new PlacementRecord(
            'render', '7', $previousNode, $state, 'no room', [PlacementRefusal::noOnlineNodes()],
        ));
        $placement->tick(1000.0);
        $mesh->sent = [];

        $placement->stopAgentOnNode('render', '7', null);
        $this->assertTombstone($placement);
        $this->assertSame([], $mesh->sent, 'Null never becomes a stop-frame addressee');
        $this->assertSame([], $placement->placementRefusals());
        $mesh->capabilities['leader'] = ['slots=10'];
        foreach ([1001.0, 1005.0, 1010.0, 1100.0] as $now) {
            $placement->noteNodeOnline('leader', $now);
            $placement->tick($now);
        }
        $this->assertSame([], $executor->executed);
        $this->assertSame([], $mesh->frames(PeerPlaceAgentDTO::class));
        $this->assertTombstone($placement);
    }

    /** @return iterable<string, array{string, bool}> Local/remote and placing/started */
    public static function liveRecords(): iterable
    {
        foreach (['leader', 'old'] as $node) {
            yield $node . ' placing' => [$node, true];
            yield $node . ' started' => [$node, false];
        }
    }

    /**
     * @param string $node Host being stopped
     * @param bool $placing Whether start has not finished
     */
    #[DataProvider('liveRecords')]
    public function testLiveCancellationSurvivesLocalCallbacksAndRemoteAcknowledgement(string $node, bool $placing): void
    {
        [$placement, $mesh, $executor, , $topics] = $this->leader();
        $executor->waiting = $placing;
        $placement->placeAgentOnNode('render', '7', $node);
        $order = $placement->registry()->get('render:7')->placementId;
        if (!$placing && $node !== 'leader') {
            FakePlacementMesh::status($placement, $node, PeerAgentStatusDTO::started('render', '7', 1));
        }
        $executor->onRevoke = function () use ($placement, $order): void {
            $this->assertTombstone($placement, 'leader', order: $order);
            $placement->noteAgentStopped('render', '7');
            $placement->noteAgentStartFailed('render', '7', 'canceled while waiting', placementId: $placement->localPlacementId('render:7'));
            $this->assertTombstone($placement, 'leader', order: $order);
        };
        $mesh->sent = [];

        $placement->stopAgentOnNode('render', '7', $node);

        if ($node === 'leader') {
            $this->assertSame([['render', '7']], $executor->revoked);
            $this->assertSame([], $mesh->frames(PeerStopAgentDTO::class));
        } else {
            $this->assertTombstone($placement, 'old', order: $order);
            $this->assertCount(1, $mesh->frames(PeerStopAgentDTO::class));
            FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '7'));
        }
        $this->assertTombstone($placement, order: $order);
        $initial = $topics->subscribe('asker');
        $this->assertInstanceOf(PeerTopicSnapshotDTO::class, $initial[0]);
        $this->assertInstanceOf(HostedAgentsPicture::class, $initial[0]->picture);
        $this->assertSame([], $initial[0]->picture->agents);
        $placement->tick(1100.0);
        $this->assertTombstone($placement, order: $order);
    }

    public function testCancellationAnswersOldLocalAndRemoteWaitersBeforeRevoke(): void
    {
        [$placement, $mesh, $executor, $sink] = $this->leader();
        $executor->waiting = true;
        $placement->placeAgentOnNode('render', '7', 'leader');
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->requirePlacement('render', '7');
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '7', 0));
        $executor->onRevoke = function () use ($placement, $mesh, $sink): void {
            $this->assertSame([['render', '7', 'failed: placement canceled']], $sink->notPlaced);
            $verdicts = $mesh->frames(PeerPlacementVerdictDTO::class);
            $this->assertCount(1, $verdicts);
            $this->assertSame(PlacementState::Failed, $verdicts[0]->state);
            $this->assertSame('placement canceled', $verdicts[0]->reason);
            $this->assertSame([], $verdicts[0]->refusals);
            $this->assertNull($verdicts[0]->nodeId);
            $placement->noteAgentStartFailed('render', '7', 'old start failed', placementId: $placement->localPlacementId('render:7'));
        };

        $placement->stopAgentOnNode('render', '7', 'leader');
        $placement->noteAgentStartFailed('render', '7', 'late failure', placementId: $placement->localPlacementId('render:7'));

        $this->assertTombstone($placement, order: $order);
        $this->assertCount(1, $sink->notPlaced);
        $this->assertCount(1, $mesh->frames(PeerPlacementVerdictDTO::class));
    }

    #[TestWith(['leader', true])]
    #[TestWith(['old', true])]
    #[TestWith(['old', false])]
    public function testTheAcceptedCancellationFinishesItsOtherPortsAfterAnError(string $node, bool $sinkThrows): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $executor->waiting = true;
        $placement->placeAgentOnNode('render', '7', $node);
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->requirePlacement('render', '7');
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '7', 0));
        $first = new RuntimeException('First cancellation port failed');
        $replies = [];
        $reply = static function (?string $host, ?string $reason) use (&$replies, $first, $sinkThrows): never {
            $replies[] = [$host, $reason];
            throw $sinkThrows ? new RuntimeException('Later operator reply failed') : $first;
        };
        if ($node === 'leader') {
            $placement->beginInPlaceRestart('render', '7', $reply);
        } else {
            $placement->restartElsewhere('render', '7', $node, 'new', reply: $reply);
        }
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(static function () use ($first, $sinkThrows): void {
            if ($sinkThrows) {
                throw $first;
            }
        });
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $mesh->sent = [];
        try {
            $placement->stopAgentOnNode('render', '7', $node);
            self::fail('Cancellation reports the first port error');
        } catch (RuntimeException $error) {
            self::assertSame($first, $error);
        }
        self::assertSame([[null, 'placement canceled']], $replies);
        self::assertSame('placement canceled', $mesh->outcomes[0][1]->reply->reason);
        if ($node === 'leader') {
            self::assertSame([['render', '7']], $executor->revoked);
        } else {
            $stops = $mesh->frames(PeerStopAgentDTO::class);
            self::assertCount(1, $stops);
            self::assertSame($order, $stops[0]->placementId);
            $placement->onAgentStatus($node, $stops[0]->stoppedStatus());
        }
        $this->assertTombstone($placement, order: $order);
    }

    public function testCancelingRebuildHeldDemandAnswersItAndDoesNotStartItWhenRebuildSettles(): void
    {
        [$placement, $mesh, , $sink] = $this->leader(settled: false);
        $placement->requirePlacement('render', '7');
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '7', 0));
        $placement->stopAgentOnNode('render', '7', null);
        FakePlacementMesh::hosted($placement, 'old', new HostedAgentsPicture([], null));
        FakePlacementMesh::hosted($placement, 'new', new HostedAgentsPicture([], null));
        $placement->tick(1100.0);

        $this->assertSame([['render', '7', 'failed: placement canceled']], $sink->notPlaced);
        $this->assertCount(1, $mesh->frames(PeerPlacementVerdictDTO::class));
        $this->assertSame([], $mesh->frames(PeerPlaceAgentDTO::class));
        $this->assertTombstone($placement);
    }

    public function testNewRequestWaitsForTheRightStopAndOldStatusesCannotEraseTheNewHost(): void
    {
        [$placement, $mesh] = $this->leader();
        $placement->placeAgentOnNode('render', '7', 'old');
        $order = $placement->registry()->get('render:7')->placementId;
        $mesh->receivePlacementRequest($placement, 'old-asker', new PeerPlacementRequestDTO('render', '7', 0));
        $placement->stopAgentOnNode('render', '7', 'old');
        $mesh->capabilities['old'] = [];
        $mesh->sent = [];

        $mesh->receivePlacementRequest($placement, 'new-asker', new PeerPlacementRequestDTO('render', '7', 0));
        FakePlacementMesh::status($placement, 'unrelated', PeerAgentStatusDTO::stopped('render', '7'));
        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::failed('render', '7', 'late failure'));
        $placement->tick(1001.0);
        $this->assertSame([], $mesh->frames(PeerPlaceAgentDTO::class));
        $this->assertSame([], $mesh->frames(PeerPlacementVerdictDTO::class));
        $this->assertTombstone($placement, 'old', order: $order);

        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '7'));
        $this->assertCount(1, $mesh->frames(PeerPlaceAgentDTO::class));
        $fresh = $placement->registry()->get('render:7');
        $this->assertSame('new', $fresh?->nodeId);
        $this->assertSame(PlacementState::Placing, $fresh?->state);

        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '7'));
        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::failed('render', '7', 'late failure'));
        $this->assertSame($fresh, $placement->registry()->get('render:7'));
        FakePlacementMesh::status($placement, 'new', PeerAgentStatusDTO::started('render', '7', 1));
        $verdicts = $mesh->frames(PeerPlacementVerdictDTO::class);
        $this->assertCount(1, $verdicts);
        $this->assertSame(PlacementState::Started, $verdicts[0]->state);
        $this->assertSame('new', $verdicts[0]->nodeId);
        $this->assertSame(['new-asker', $verdicts[0]], $mesh->sent[array_key_last($mesh->sent)]);
    }

    public function testNewWaitersGetAFailedVerdictIfNothingFitsAfterTheStopSettlesOnRejoin(): void
    {
        [$placement, $mesh, , , $topics] = $this->leader(rejoinStops: true);
        $placement->placeAgentOnNode('render', '7', 'old');
        $mesh->receivePlacementRequest($placement, 'same-asker', new PeerPlacementRequestDTO('render', '7', 0));
        $placement->stopAgentOnNode('render', '7', 'old');
        $mesh->receivePlacementRequest($placement, 'same-asker', new PeerPlacementRequestDTO('render', '7', 0));
        $mesh->capabilities = ['leader' => [], 'old' => [], 'new' => []];
        $placement->tick(1001.0);
        $topics->reconnect('old');
        $stops = $mesh->frames(PeerStopAgentDTO::class);
        self::assertCount(2, $stops);
        self::assertEquals($stops[0], $stops[1]);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 1002.0);
        FakePlacementMesh::hosted($placement, 'old', new HostedAgentsPicture([], null));
        $clock->setValue($placement, null);

        $verdicts = $mesh->frames(PeerPlacementVerdictDTO::class);
        $this->assertCount(2, $verdicts);
        $this->assertSame('placement canceled', $verdicts[0]->reason);
        $this->assertSame(PlacementState::Unplaced, $verdicts[1]->state);
        $this->assertNotEmpty($verdicts[1]->refusals);
        $this->assertSame(PlacementState::Unplaced, $placement->registry()->get('render:7')?->state);
        $waiting = $placement->registry()->get('render:7');
        $diagnosis = $placement->placementRefusals();
        $revision = $placement->registry()->revision();
        $placement->tick(1003.0);
        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '7'));
        $this->assertSame($waiting, $placement->registry()->get('render:7'));
        $this->assertSame($diagnosis, $placement->placementRefusals());
        $this->assertSame($revision, $placement->registry()->revision());
        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->tick(1006.999);
        $this->assertSame($waiting, $placement->registry()->get('render:7'));
        $placement->tick(1007.0);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:7')?->state);
        $this->assertSame([], $placement->placementRefusals());
    }

    public function testNamedPlacementWaitsForStopAndKeepsItsTargetWhenRequestsJoin(): void
    {
        [$placement, $mesh] = $this->leader();
        $placement->placeAgentOnNode('render', '7', 'old');
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->stopAgentOnNode('render', '7', 'old');
        $mesh->sent = [];
        $placement->placeAgentOnNode('render', '7', 'leader');
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '7', 0));
        $this->assertTombstone($placement, 'old', order: $order);
        $this->assertSame([], $mesh->sent);

        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '7'));
        $this->assertSame('leader', $placement->registry()->get('render:7')?->nodeId);
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:7')?->state);
    }

    public function testExplicitBestFitPlacementAlsoWaitsForStopAcknowledgement(): void
    {
        [$placement, $mesh] = $this->leader();
        $placement->placeAgentOnNode('render', '7', 'old');
        $placement->stopAgentOnNode('render', '7', 'old');
        $mesh->sent = [];
        $this->assertNull($placement->placeAgentOnBestNode('render', '7'));
        $this->assertSame([], $mesh->sent);
        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '7'));
        $this->assertCount(1, $mesh->frames(PeerPlaceAgentDTO::class));
        $this->assertSame(PlacementState::Placing, $placement->registry()->get('render:7')?->state);
    }

    public function testSynchronousLocalRevokeKeepsNewDemandSeparateFromCanceledWaiters(): void
    {
        [$placement, , $executor, $sink] = $this->leader();
        $placement->placeAgentOnNode('render', '7', 'leader');
        $executor->onRevoke = function () use ($placement, $executor): void {
            $placement->noteAgentStopped('render', '7');
            $placement->requirePlacement('render', '7');
            $placement->noteAgentStartFailed('render', '7', 'old failure', placementId: $placement->localPlacementId('render:7'));
            $this->assertCount(1, $executor->executed, 'New work waits until local revoke returns');
        };

        $placement->stopAgentOnNode('render', '7', 'leader');
        $placement->tick(1000.0);
        $this->assertSame([], $sink->notPlaced, 'The new waiter did not inherit the cancellation verdict');
        $this->assertSame(PlacementState::Placing, $placement->registry()->get('render:7')?->state);
    }

    public function testDifferentHostedOrdersGetExactStopsAndLateFailuresLeaveTheCancellationAlone(): void
    {
        [$placement, $mesh, , , $topics] = $this->leader();
        $placement->stopAgentOnNode('render', '7', null);
        $mesh->sent = [];
        $expected = [];
        foreach (['old', 'new'] as $node) {
            foreach ([1, 2] as $sequence) {
                $order = new PlacementId('leader', 0, $sequence);
                $topics->change($node, new HostedAgentsChange(new PeerPlacedAgentEntry('render', '7', $order, PlacementState::Started)));
                $placement->tick(1000.0);
                $expected[] = [$node, $order];
            }
            $topics->change($node, new HostedAgentsChange(new HostedAgentFailure(
                new HostedAgentFailureKey('render', '7', $order), 'late failure', 0, false,
            )));
            $placement->tick(1000.0);
        }
        $this->assertCount(4, $mesh->sent);
        $this->assertCount(4, $mesh->frames(PeerStopAgentDTO::class));
        $this->assertSame($expected, array_map(static fn (array $sent): array => [$sent[0], $sent[1]->placementId], $mesh->sent));
        $this->assertTombstone($placement);
        $this->assertSame([], $placement->placementRefusals());
    }

    public function testLateLocalStartIsRevokedWithoutRevivingTheCanceledRecord(): void
    {
        [$placement, , $executor] = $this->leader();
        $placement->stopAgentOnNode('render', '7', null);
        $placement->noteAgentStarted('render', '7', placementId: $placement->localPlacementId('render:7'));
        $this->assertSame([['render', '7']], $executor->revoked);
        $this->assertTombstone($placement);
    }

    public function testStartedCallbackInsideLocalRevokeCannotReviveCanceledWork(): void
    {
        [$placement, , $executor] = $this->leader();
        $executor->waiting = true;
        $placement->placeAgentOnNode('render', '7', 'leader');
        $order = $placement->registry()->get('render:7')->placementId;
        $executor->onRevoke = static function () use ($placement, $executor): void {
            $executor->onRevoke = null;
            $placement->noteAgentStarted('render', '7', placementId: $placement->localPlacementId('render:7'));
        };

        $placement->stopAgentOnNode('render', '7', 'leader');

        $this->assertSame([['render', '7'], ['render', '7']], $executor->revoked);
        $this->assertTombstone($placement, order: $order);
    }

    public function testLateStartsWhileAwaitingStopCannotAcknowledgeItOrReleaseDemand(): void
    {
        [$placement, $mesh, , , $topics] = $this->leader();
        $placement->placeAgentOnNode('render', '7', 'old');
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->stopAgentOnNode('render', '7', 'old');
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '7', 0));
        $mesh->sent = [];
        $picture = new HostedAgentsPicture([new PeerPlacedAgentEntry('render', '7', $order, PlacementState::Started)], null);
        $topics->hosted('old', $picture);
        $placement->tick(1000.0);
        $topics->hosted('old', $picture);
        $placement->tick(1000.0);
        $this->assertTombstone($placement, 'old', order: $order);
        $this->assertSame([], $mesh->frames(PeerStopAgentDTO::class));
        $this->assertSame([], $mesh->frames(PeerPlaceAgentDTO::class));
    }

    public function testCancellationDoesNotTurnATruthSourceRefusalIntoARestartableTombstone(): void
    {
        [$placement, $mesh] = $this->leader();
        $placement->registry()->put(new PlacementRecord('render', '7', 'old', PlacementState::Refused));
        $placement->stopAgentOnNode('render', '7', 'old');
        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '7'));
        $mesh->sent = [];
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '7', 0));
        $this->assertSame(PlacementState::Refused, $placement->registry()->get('render:7')?->state);
        $verdicts = $mesh->frames(PeerPlacementVerdictDTO::class);
        $this->assertCount(1, $verdicts);
        $this->assertSame(PlacementState::Refused, $verdicts[0]->state);
        $this->assertSame([], $mesh->frames(PeerPlaceAgentDTO::class));
    }

    public function testOnlyTheExactRejoinSnapshotCanConfirmAnUnknownStop(): void
    {
        [$placement, $mesh, , , $topics] = $this->leader(rejoinStops: true);
        $placement->placeAgentOnNode('render', '7', 'old');
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->stopAgentOnNode('render', '7', 'old');
        $stop = $mesh->frames(PeerStopAgentDTO::class)[0];
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Unknown));
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '7', 0));
        FakePlacementMesh::hosted($placement, 'old', new HostedAgentsPicture([], null));
        $this->assertTombstone($placement, 'old', order: $order);
        $mesh->sent = [];
        $placement->noteNodeOffline('old', 1001.0);
        $placement->noteNodeOnline('old', 1002.0);
        $previous = $topics->session('old');
        self::assertNotSame($previous, $topics->reconnect('old'));
        self::assertEquals([$stop], $mesh->frames(PeerStopAgentDTO::class));
        self::assertSame([], $mesh->frames(PeerPlaceAgentDTO::class));
        $report = new HostedAgentsPicture([], null);
        FakePlacementMesh::hosted($placement, 'new', $report);
        $this->assertTombstone($placement, 'old', order: $order);
        FakePlacementMesh::hosted($placement, 'old', $report);
        $this->assertSame(PlacementState::Placing, $placement->registry()->get('render:7')?->state);
        $this->assertCount(1, $mesh->frames(PeerPlaceAgentDTO::class));
    }

    public function testAStoppedHostReleasesOnlyTheLatestDemandAfterItsIsolationGrace(): void
    {
        foreach ([true, false] as $lossBeforeCancellation) {
            [$placement, $mesh] = $this->leader();
            $placement->placeAgentOnNode('render', '7', 'old');
            $order = $placement->registry()->get('render:7')->placementId;
            if ($lossBeforeCancellation) {
                $placement->noteNodeOffline('old', 1001.0);
            }
            $placement->stopAgentOnNode('render', '7', 'old');
            if (!$lossBeforeCancellation) {
                $placement->noteNodeOffline('old', 1001.0);
            }
            $placement->placeAgentOnNode('render', '7', 'leader');
            $placement->placeAgentOnNode('render', '7', 'new');
            $mesh->sent = [];

            $placement->tick(1008.0);
            $this->assertTombstone($placement, 'old', order: $order);
            $this->assertSame([], $mesh->frames(PeerPlaceAgentDTO::class));
            $placement->tick(1009.0);
            $this->assertSame('new', $placement->registry()->get('render:7')?->nodeId);
            $this->assertCount(1, $mesh->frames(PeerPlaceAgentDTO::class));
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanceledHostKeepsItsExactStopThroughANewDeparture(bool $sameTime): void
    {
        [$placement, $mesh] = $this->leader();
        $placement->placeAgentOnNode('render', '7', 'old');
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->stopAgentOnNode('render', '7', 'old');
        $placement->noteNodeOffline('old', 1001.0);
        $placement->placeAgentOnNode('render', '7', 'new');
        $leftAt = $sameTime ? 1001.0 : 1009.0;
        $placement->setHoldWake(static function (?string $id) use ($placement, $leftAt): void {
            if ($id === 'render:7' && $placement->registry()->get($id)?->nodeId === null) {
                $placement->setHoldWake(null);
                $placement->noteNodeOnline('old', $leftAt);
                $placement->noteNodeOffline('old', $leftAt);
            }
        });
        $duties = new ReflectionProperty($placement, 'failoverDeadlines');
        $first = $duties->getValue($placement)['render:7'];
        $mesh->sent = [];
        $placement->tick(1009.0);
        $second = $duties->getValue($placement)['render:7'] ?? null;
        self::assertNotNull($second);
        self::assertNotSame($first->departure, $second->departure);
        self::assertSame($first->stop, $second->stop);
        self::assertSame($leftAt + 8.0, $second->deadline);
        self::assertSame([], $mesh->frames(PeerPlaceAgentDTO::class));
        $this->assertTombstone($placement, 'old', $order);
        $placement->tick($leftAt + 8.0);
        self::assertSame('new', $placement->registry()->get('render:7')?->nodeId);
        self::assertCount(1, $mesh->frames(PeerPlaceAgentDTO::class));
    }

    public function testReturningBeforeGraceStillRequiresTheExactCanceledStop(): void
    {
        [$placement, $mesh, , , $topics] = $this->leader(rejoinStops: true);
        $placement->placeAgentOnNode('render', '7', 'old');
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->stopAgentOnNode('render', '7', 'old');
        $stop = $mesh->frames(PeerStopAgentDTO::class)[0];
        $placement->noteNodeOffline('old', 1001.0);
        $placement->placeAgentOnNode('render', '7', 'new');
        $placement->noteNodeOnline('old', 1008.0);
        $topics->reconnect('old');
        $topics->hosted('old', new HostedAgentsPicture([new PeerPlacedAgentEntry('render', '7', $order, PlacementState::Placing)], null));
        $placement->tick(1009.0);
        $this->assertTombstone($placement, 'old', order: $order);
        $this->assertEquals([$stop, $stop], $mesh->frames(PeerStopAgentDTO::class));
        $mesh->completeRequest($stop, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()), attempt: 1);
        $placement->tick(1009.0);
        $this->assertSame('new', $placement->registry()->get('render:7')?->nodeId);
    }

    public function testASecondCancellationDropsNewHeldDemandWithoutAcknowledgingTheOldStop(): void
    {
        [$placement, $mesh] = $this->leader();
        $placement->placeAgentOnNode('render', '7', 'old');
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->stopAgentOnNode('render', '7', 'old');
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '7', 0));
        $placement->stopAgentOnNode('render', '7', null);
        $this->assertTombstone($placement, 'old', order: $order);
        $mesh->sent = [];
        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '7'));
        $placement->tick(1100.0);
        $this->assertTombstone($placement, order: $order);
        $this->assertSame([], $mesh->frames(PeerPlaceAgentDTO::class));
    }

    public function testExplicitCancellationEndsAPendingRestartWithoutStartingItsTarget(): void
    {
        [$placement, $mesh, , $sink] = $this->leader();
        $placement->placeAgentOnNode('render', '7', 'old');
        $order = $placement->registry()->get('render:7')->placementId;
        $placement->restartElsewhere('render', '7', 'old', 'new');
        $placement->stopAgentOnNode('render', '7', 'old');
        $mesh->sent = [];
        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '7'));
        $this->assertTombstone($placement, order: $order);
        $this->assertSame([['render', '7', 'placement canceled']], $sink->notPlaced);
        $this->assertSame([], $mesh->sent);
    }

    public function testConfirmedTombstoneAllowsNewExplicitPlacementAndOrdinaryIdleStillForgets(): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $placement->stopAgentOnNode('render', '7', null);
        $placement->placeAgentOnNode('render', '7', 'leader');
        $this->assertSame(PlacementState::Started, $placement->registry()->get('render:7')?->state);
        $placement->noteAgentStopped('render', '7');
        $this->assertNull($placement->registry()->get('render:7'));
        $placement->placeAgentOnNode('render', '7', 'leader');
        $this->assertCount(2, $executor->executed);

        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::started('render', '8', 1));
        FakePlacementMesh::status($placement, 'old', PeerAgentStatusDTO::stopped('render', '8'));
        $this->assertNull($placement->registry()->get('render:8'));
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '8', 0));
        $this->assertSame(PlacementState::Placing, $placement->registry()->get('render:8')?->state);
    }

    public function testCancelingOneWaitDoesNotDisturbOtherRetryDeadlines(): void
    {
        [$placement, $mesh, $executor] = $this->leader();
        $placement->registry()->put(new PlacementRecord('render', '7', null, PlacementState::Failed, 'no worker'));
        $placement->registry()->put(new PlacementRecord('render', '8', null, PlacementState::Failed, 'no worker'));
        $placement->tick(1000.0);
        $placement->stopAgentOnNode('render', '7', null);
        $mesh->capabilities = ['leader' => ['slots=10']];
        $placement->tick(1004.999);
        $this->assertSame([], $executor->executed);
        $placement->tick(1005.0);
        $this->assertSame([['render', '8']], $executor->executed);
        $this->assertTombstone($placement);
    }

    /**
     * @param bool $settled Whether all node reports have arrived
     * @param bool $rejoinStops Whether the fixture opens the placement session cutoff
     * @return array{ClusterPlacement, CancellationMesh, CancellationExecutor, CancellationSink, PlacementTopicsFixture} Leader and isolated ports
     */
    private function leader(bool $settled = true, bool $rejoinStops = false): array
    {
        $mesh = new CancellationMesh();
        $executor = new CancellationExecutor();
        $sink = new CancellationSink();
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerPlacementVerdictSink($sink);
        $placement = new ClusterPlacement('leader', $mesh, $executor, restartSink: $sink);
        $topics = new PlacementTopicsFixture('leader', $placement, $rejoinStops);
        $placement->onBecameLeader(1000.0);
        if ($settled) {
            FakePlacementMesh::hosted($placement, 'old', new HostedAgentsPicture([], null));
            FakePlacementMesh::hosted($placement, 'new', new HostedAgentsPicture([], null));
            $placement->tick(1000.0);
        }
        $mesh->sent = [];
        return [$placement, $mesh, $executor, $sink, $topics];
    }

    /**
     * @param ClusterPlacement $placement Coordinator being checked
     * @param ?string $node Host still owed a stop, or null once acknowledged
     * @param ?PlacementId $order Exact order canceled, or null when there was none
     */
    private function assertTombstone(ClusterPlacement $placement, ?string $node = null, ?PlacementId $order = null): void
    {
        $this->assertEquals(
            new PlacementRecord('render', '7', $node, PlacementState::Stopped, placementId: $order),
            $placement->registry()->get('render:7'),
        );
    }
}

/** Mutable peer ports, with no transport or automatic replies. */
final class CancellationMesh implements PlacementMesh
{
    use PlacementRequestFixture;


    /** @var array<string, list<string>> Current advertised capacity */
    public array $capabilities = ['leader' => ['slots=10'], 'old' => ['slots=10'], 'new' => ['slots=10']];

    /** @var list<array{string, PeerDTO}> Addressed frames in send order */
    public array $sent = [];

    public function sendToNode(string $nodeId, PeerDTO $frame): bool
    {
        $this->sent[] = [$nodeId, $frame];
        return true;
    }

    public function broadcastToNodes(PeerDTO $frame): void
    {
    }

    public function nodeCapabilities(string $nodeId): ?array
    {
        return $this->capabilities[$nodeId] ?? null;
    }

    public function nodePlacementReading(string $nodeId): NodePlacementReading
    {
        return NodePlacementReading::Open;
    }

    public function onlineNodeIds(): array
    {
        return array_keys($this->capabilities);
    }

    public function afterRtWritesAnswered(Closure $then): void
    {
        $then();
    }

    /**
     * @template T of PeerDTO
     * @param class-string<T> $class Frame class to select
     * @return list<T> Frames of the requested class
     */
    public function frames(string $class): array
    {
        $frames = [];
        foreach ($this->sent as [, $frame]) {
            if ($frame instanceof $class) {
                $frames[] = $frame;
            }
        }
        return $frames;
    }
}

/** The revoke callback exposes the synchronous local race window. */
final class CancellationExecutor implements PlacementExecutor
{
    /** @var list<array{string, ?string}> Local starts */
    public array $executed = [];

    /** @var list<array{string, ?string}> Local revokes */
    public array $revoked = [];

    public bool $waiting = false;

    public ?Closure $onRevoke = null;

    public function requiredCapabilities(string $agentType, ?string $agentIndex): array
    {
        return [];
    }

    public function placementProfile(string $agentType, ?string $agentIndex): ResourceProfile
    {
        return ResourceProfile::none();
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     * @return ?int Fixture placement result
     */
    public function executePlacement(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): ?int
    {
        $this->executed[] = [$agentType, $agentIndex];
        return $this->waiting ? null : 1;
    }

    public function placedWorkerId(string $agentType, ?string $agentIndex): ?int
    {
        return $this->waiting ? null : 1;
    }

    public function busyUntilMs(string $agentType, ?string $agentIndex): ?int
    {
        return null;
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?Closure $stopped Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function revokePlacement(
        string $agentType,
        ?string $agentIndex,
        ?Closure $stopped = null,
        ?AgentStartSink $immediateStartSink = null,
    ): void
    {
        $this->revoked[] = [$agentType, $agentIndex];
        if ($this->onRevoke !== null) {
            ($this->onRevoke)();
        }
        $stopped?->__invoke();
    }
}

/** Captures both the local held-frame failure and a restart's final failure. */
final class CancellationSink implements PlacementVerdictSink, PlacementRestartSink
{
    /** @var list<array{string, ?string, string}> Negative results */
    public array $notPlaced = [];

    public function onAgentNotPlaced(
        string $agentType,
        ?string $agentIndex,
        string $reason,
        ?PlacementRecovery $recovery = null,
        ?Closure $current = null,
    ): void
    {
        $this->notPlaced[] = [$agentType, $agentIndex, $reason];
    }

    public function onRestartPlaced(string $agentType, ?string $agentIndex, string $nodeId): void
    {
    }

    public function onRestartNotPlaced(string $agentType, ?string $agentIndex, string $reason): void
    {
        $this->notPlaced[] = [$agentType, $agentIndex, $reason];
    }
}
