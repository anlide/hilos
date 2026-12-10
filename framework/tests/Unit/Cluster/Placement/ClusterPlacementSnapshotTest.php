<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentFailureKey;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopic;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Topic\PlacementViewChange;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementCapabilityRequirements;
use Hilos\Cluster\Placement\PlacementPolicy;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Hilos;
use Hilos\Utils\Logger;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/** Complete snapshots, fenced mirrors and inheritance through the real rebuild barrier. */
final class ClusterPlacementSnapshotTest extends TestCase
{
    use MembershipLeadershipFixture;

    private ?ClusterContext $previousCluster;

    private string $boundAppClass;

    protected function setUp(): void
    {
        $this->previousCluster = Hilos::$cluster;
        Hilos::$cluster = null;
        $this->boundAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PlacementTestHilos::class);
    }

    protected function tearDown(): void
    {
        Hilos::$cluster = $this->previousCluster;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->boundAppClass);
        parent::tearDown();
    }

    #[TestWith(['started'])]
    #[TestWith(['placing'])]
    #[TestWith(['empty'])]
    #[TestWith(['departed'])]
    #[TestWith(['departed-while-p-unknown'])]
    public function testElectionPlacesAnIndependentAddressWhilePriorHostsOfAnotherAreUncertain(string $resolution): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $mesh = new FakePlacementMesh(['leader' => ['slots=10']], linked: ['requester'], online: ['leader', 'p']);
            $executor = new FakePlacementExecutor();
            $placement = new ClusterPlacement('leader', $mesh, $executor);
            $this->activateHostedPlacement($network, $placement);
            $this->hostedPicture($network, 'p', PeerTopicSnapshotDTO::FIRST_VERSION);
            $placement->onBecameLeader(900.0, 7);
            $placement->placeAgentOnNode('render', 'B', 'leader');
            $placement->stopAgentOnNode('render', 'B', 'leader');

            // This process issued and stopped B locally while it exclusively held the preceding authority.
            // Q joined before the new election, so A could have a previous host on either peer.
            $mesh->online[] = 'q';
            $network->link('q', 'leader');
            $network->run();
            $placement->onLostLeadership();
            $placement->onBecameLeader(1000.0, 8);
            $placement->placeAgentOnNode('render', 'A', 'leader');
            $placement->placeAgentOnNode('render', 'B', 'leader');
            self::assertSame([['render', 'B'], ['render', 'B']], $executor->executed);
            self::assertSame([], $mesh->broadcast);
            self::assertNull($placement->placementSnapshot());

            $oldOrder = new PlacementId('previous', 7, 1);
            if ($resolution === 'departed' || $resolution === 'departed-while-p-unknown') {
                if ($resolution === 'departed-while-p-unknown') {
                    $this->sendHostedFrame($network, 'p', new PeerTopicChangeDTO(
                        PeerTopicName::HostedAgents, 3,
                        new HostedAgentsChange(new PlacementSnapshot('previous', 7, 1, [])),
                    ));
                }
                $placement->noteNodeOffline('q', 1001.0);
                $placement->tick(1008.999);
                self::assertSame([['render', 'B'], ['render', 'B']], $executor->executed);
                $placement->tick(1009.0);
                if ($resolution === 'departed-while-p-unknown') {
                    self::assertSame([['render', 'B'], ['render', 'B']], $executor->executed);
                    $this->hostedPicture($network, 'p', 3);
                }
            } else {
                $entries = $resolution === 'empty' ? [] : [
                    new PeerPlacedAgentEntry(
                        'render', 'A', $oldOrder, $resolution === 'started' ? PlacementState::Started : PlacementState::Placing,
                        workerStarted: $resolution === 'started',
                    ),
                ];
                $this->hostedPicture($network, 'q', PeerTopicSnapshotDTO::FIRST_VERSION, $entries);
                $placement->tick(1001.0);
            }
            $placement->tick(1010.0);
            if ($resolution === 'started' || $resolution === 'placing') {
                self::assertSame([['render', 'B'], ['render', 'B']], $executor->executed);
                self::assertSame('q', $placement->registry()->get('render:A')?->nodeId);
                self::assertEquals($oldOrder, $placement->registry()->get('render:A')?->placementId);
                self::assertEquals($resolution === 'started' ? $oldOrder : null, $placement->confirmedWorkerOrder('render:A', 'q'));
                if ($resolution === 'started') {
                    $this->sendHostedFrame($network, 'q', new PeerTopicChangeDTO(
                        PeerTopicName::HostedAgents, 2,
                        new HostedAgentsChange(new PeerPlacedAgentEntry('render', 'A', $oldOrder, PlacementState::Placing)),
                    ));
                    $placement->tick(1010.5);
                    self::assertSame(PlacementState::Placing, $placement->registry()->get('render:A')?->state);
                    self::assertNull($placement->confirmedWorkerOrder('render:A', 'q'));
                }
                $this->sendHostedFrame($network, 'q', new PeerTopicChangeDTO(
                    PeerTopicName::HostedAgents, 4,
                    new HostedAgentsChange(new PlacementSnapshot('previous', 7, 1, [])),
                ));
                self::assertNull($placement->confirmedWorkerOrder('render:A', 'q'));
                $placement->tick(1011.0);
                self::assertEquals($oldOrder, $placement->registry()->get('render:A')?->placementId);
            } else {
                self::assertSame([['render', 'B'], ['render', 'B'], ['render', 'A']], $executor->executed);
            }
        } finally {
            $network->close();
        }
    }

    #[TestWith([true, false, false], 'exact live start lacks the required tag')]
    #[TestWith([false, false, false], 'the current requirement has no immutable declaration')]
    #[TestWith([true, true, false], 'the retained report contradicts exclusion')]
    #[TestWith([true, false, true], 'the start changes before deferred peer admission')]
    #[TestWith([true, false, false, true], 'the current session has no working writer')]
    public function testANewLeaderRequiresExactEvidenceToExcludeAFormerHost(
        bool $declared, bool $positive, bool $restartBeforeAdmission, bool $cutWriter = false,
    ): void {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('leader');
            $network->addNode('p');
            $network->addNode('q', capabilities: ['render']);
            $mesh = new FakePlacementMesh(
                ['leader' => ['render', 'slots=10'], 'p' => [], 'q' => ['render', 'slots=10']],
                linked: ['q'], online: ['leader', 'p', 'q'],
            );
            $executor = $this->createMock(PlacementCapabilityRequirements::class);
            $executor->method('requiredCapabilities')->willReturnCallback(static fn (string $type, ?string $index): array =>
                $index === 'B' ? ['render'] : []);
            $executor->method('fixedRequiredCapabilities')->willReturnCallback(static fn (string $type, ?string $index): array =>
                $declared && $index === 'B' ? ['render'] : []);
            $executor->method('placementProfile')->willReturn(ResourceProfile::none());
            $startsLocally = $declared && !$positive && !$restartBeforeAdmission && !$cutWriter;
            $start = $executor->expects($startsLocally ? self::once() : self::never())->method('executePlacement');
            if ($startsLocally) {
                $start->with('render', 'B')->willReturn(1);
            }
            $placement = new ClusterPlacement('leader', $mesh, $executor);
            $network->server('leader')->registerHostedAgentsTopic($placement);
            $writerLink = $network->link('p', 'leader');
            $network->link('q', 'leader');
            $network->run();

            $oldA = new PlacementId('previous', 7, 1);
            $a = new PeerPlacedAgentEntry('render', 'A', $oldA, PlacementState::Started, workerStarted: true);
            $entries = $positive
                ? [$a, new PeerPlacedAgentEntry('render', 'B', new PlacementId('previous', 7, 2), PlacementState::Started, workerStarted: true)]
                : [$a];
            $this->hostedPicture($network, 'p', PeerTopicSnapshotDTO::FIRST_VERSION, $entries);
            $this->hostedPicture($network, 'q', PeerTopicSnapshotDTO::FIRST_VERSION);
            $source = $this->topicSession($network, 'leader', 'p');
            $topic = $source->placementTopic(PeerTopicName::HostedAgents);
            self::assertInstanceOf(HostedAgentsPicture::class, $topic?->freshPicture());
            $this->sendHostedFrame($network, 'p', new PeerTopicChangeDTO(
                PeerTopicName::HostedAgents, 3,
                new HostedAgentsChange(new PlacementSnapshot('previous', 7, 1, [])),
            ));
            self::assertNull($topic->freshPicture());
            self::assertSame($source, $this->topicSession($network, 'leader', 'p'));
            self::assertNotNull($source->writer());
            if ($cutWriter) {
                $writerLink->cut();
                $network->run();
                self::assertSame($source, $this->topicSession($network, 'leader', 'p'));
                self::assertNull($source->writer());
            }

            $placement->onBecameLeader(1000.0, 8);
            $placement->placeAgentOnNode('render', 'A', 'leader');
            $mesh->holdPlaceAdmission = $restartBeforeAdmission;
            $placement->placeAgentOnNode('render', 'B', $restartBeforeAdmission ? 'q' : 'leader');
            self::assertNull($placement->registry()->get('render:A'));

            if ($restartBeforeAdmission) {
                self::assertSame(PlacementState::Placing, $placement->registry()->get('render:B')?->state);
                $network->restart('p', capabilities: ['render']);
                $network->link('p', 'leader');
                $network->run();
                $replacement = $this->topicSession($network, 'leader', 'p');
                self::assertNotSame($source->remoteStart, $replacement->remoteStart);
                self::assertTrue($replacement->writer()?->remoteIdentity()?->hasCapability('render'));
                $mesh->releasePlaceAdmissions();
                self::assertSame([], $mesh->sent);
                self::assertNull($placement->registry()->get('render:B'));
                $this->hostedPicture($network, 'p', PeerTopicSnapshotDTO::FIRST_VERSION, [$a]);
                $placement->tick(1001.0);
                $mesh->releasePlaceAdmissions();
                self::assertCount(1, $mesh->sent);
                self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[0][1]);
                self::assertSame('B', $mesh->sent[0][1]->agentIndex);
            } else {
                self::assertSame($startsLocally ? 'leader' : null, $placement->registry()->get('render:B')?->nodeId);
                self::assertSame([], $mesh->sent);
            }
            self::assertSame([], $placement->placementRefusals());
        } finally {
            $network->close();
        }
    }

    public function testHostedWakeChecksMissingCopyAndCanceledDemandAgain(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $mesh = new FakePlacementMesh(['leader' => ['slots=10']], linked: ['p', 'q'], online: ['leader', 'p', 'q']);
            $executor = new FakePlacementExecutor();
            $placement = new ClusterPlacement('leader', $mesh, $executor);
            $this->activateHostedPlacement($network, $placement);
            $network->link('q', 'leader');
            $network->run();
            $this->hostedPicture($network, 'p', PeerTopicSnapshotDTO::FIRST_VERSION);
            $placement->onBecameLeader(1000.0, 8);
            $placement->placeAgentOnNode('render', 'latest', 'p');
            $placement->placeAgentOnNode('render', 'latest', 'leader');
            $placement->requirePlacement('render', 'canceled');

            $this->hostedPicture($network, 'q', PeerTopicSnapshotDTO::FIRST_VERSION);
            $this->sendHostedFrame($network, 'q', new PeerTopicChangeDTO(
                PeerTopicName::HostedAgents, 3,
                new HostedAgentsChange(new PlacementSnapshot('previous', 7, 1, [])),
            ));
            $placement->tick(1001.0);
            self::assertSame([], $executor->executed);
            self::assertSame([], $mesh->sent);

            $this->hostedPicture($network, 'q', 3);
            $placement->stopAgentOnNode('render', 'canceled', null);
            $placement->tick(1002.0);
            self::assertSame([['render', 'latest']], $executor->executed);
            self::assertSame([], $mesh->sent);
        } finally {
            $network->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testHostedWakeRechecksAuthorityAndDemandDuringSelection(bool $newTerm): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'p']);
            $executor = new FakePlacementExecutor();
            $policy = $this->createMock(PlacementPolicy::class);
            $placement = new ClusterPlacement('leader', $mesh, $executor, policy: $policy);
            $policy->expects(self::once())->method('selectNode')->willReturnCallback(function () use ($placement, $newTerm): string {
                if ($newTerm) {
                    $placement->onLostLeadership();
                    $placement->onBecameLeader(1001.0, 9);
                } else {
                    $placement->stopAgentOnNode('render', 'canceled', null);
                }
                return 'leader';
            });
            $this->activateHostedPlacement($network, $placement);
            $placement->onBecameLeader(1000.0, 8);
            $placement->requirePlacement('render', 'canceled');
            $this->hostedPicture($network, 'p', PeerTopicSnapshotDTO::FIRST_VERSION);

            $placement->tick(1001.0);
            self::assertSame([], $executor->executed);
            self::assertSame($newTerm ? null : PlacementState::Stopped, $placement->registry()->get('render:canceled')?->state);
        } finally {
            $network->close();
        }
    }

    public function testEmptyOnlineReadDoesNotExcludeUnseenFormerHosts(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: []);
            $executor = new FakePlacementExecutor();
            $placement = new ClusterPlacement('leader', $mesh, $executor);
            $this->activateHostedPlacement($network, $placement);
            $this->hostedPicture($network, 'p', PeerTopicSnapshotDTO::FIRST_VERSION);
            $placement->onBecameLeader(1000.0, 8);
            $placement->placeAgentOnNode('render', 'waiting', 'leader');
            $placement->tick(1001.0);
            self::assertSame([], $executor->executed);
            self::assertSame([], $placement->placementRefusals());

            $mesh->online = ['leader', 'p'];
            $placement->noteNodeOnline('p', 1002.0);
            $placement->tick(1002.0);
            self::assertSame([['render', 'waiting']], $executor->executed);
        } finally {
            $network->close();
        }
    }

    #[TestWith([false], 'gap')]
    #[TestWith([true], 'new recovery before admission')]
    public function testDeferredPlaceRechecksTheCurrentCopyAtThePeerAdmissionTurn(bool $withRecovery): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $mesh = new FakePlacementMesh(['p' => ['slots=10']], linked: ['p'], online: ['leader', 'p']);
            $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
            $this->activateHostedPlacement($network, $placement);
            $this->hostedPicture($network, 'p', PeerTopicSnapshotDTO::FIRST_VERSION);
            $placement->onBecameLeader(1000.0, 8);
            $mesh->holdPlaceAdmission = true;
            $placement->placeAgentOnNode('render', 'deferred', 'p');
            self::assertSame(PlacementState::Placing, $placement->registry()->get('render:deferred')?->state);

            if ($withRecovery) {
                $canceled = new PlacementRecord('render', 'deferred', 'p', PlacementState::Stopped, placementId: new PlacementId('previous', 7, 1));
                $donor = new PlacementSnapshot('previous', 7, 1, [$canceled]);
                $this->sendHostedFrame($network, 'p', new PeerTopicChangeDTO(PeerTopicName::HostedAgents, 2, new HostedAgentsChange($donor)));
                $placement->tick(1001.0);
                self::assertEquals($canceled, $placement->placementSnapshot()?->record('render:deferred'));
                $mesh->releasePlaceAdmissions();
                self::assertSame([], $mesh->sent);
                self::assertEquals($canceled, $placement->registry()->get('render:deferred'));
                return;
            }

            $this->sendHostedFrame($network, 'p', new PeerTopicChangeDTO(
                PeerTopicName::HostedAgents, 3,
                new HostedAgentsChange(new PlacementSnapshot('previous', 7, 1, [])),
            ));
            $mesh->releasePlaceAdmissions();
            self::assertSame([], $mesh->sent);
            self::assertNull($placement->registry()->get('render:deferred'));
            self::assertSame([], $placement->placementRefusals());

            $this->hostedPicture($network, 'p', 3);
            $placement->tick(1001.0);
            $placement->tick(1002.0);
            self::assertCount(1, $mesh->sent);
            self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[0][1]);
            self::assertSame('deferred', $mesh->sent[0][1]->agentIndex);
        } finally {
            $network->close();
        }
    }

    public function testLocalStopHoldsOnlyItsOwnAddress(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'p']);
            $executor = new FakePlacementExecutor();
            $placement = new ClusterPlacement('leader', $mesh, $executor);
            $this->activateHostedPlacement($network, $placement);
            $this->hostedPicture($network, 'p', PeerTopicSnapshotDTO::FIRST_VERSION);
            $placement->onBecameLeader(1000.0, 8);
            $placement->placeAgentOnNode('render', 'stopping', 'leader');
            $executor->holdStopped = true;
            $placement->stopAgentOnNode('render', 'stopping', 'leader');

            $placement->placeAgentOnNode('render', 'stopping', 'leader');
            $placement->placeAgentOnNode('render', 'independent', 'leader');
            $placement->tick(1001.0);
            self::assertSame([['render', 'stopping'], ['render', 'independent']], $executor->executed);
            $executor->releaseStopped();
            $placement->tick(1002.0);
            self::assertSame([['render', 'stopping'], ['render', 'independent'], ['render', 'stopping']], $executor->executed);
        } finally {
            $network->close();
        }
    }

    public function testHistoricalHostRetainsItsOriginalFailoverGraceAndSuppliesNoWorkerProof(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'p', 'q']);
            $executor = new FakePlacementExecutor();
            $placement = new ClusterPlacement('leader', $mesh, $executor);
            $this->activateHostedPlacement($network, $placement);
            $network->link('q', 'leader');
            $network->run();

            $order = new PlacementId('previous', 7, 1);
            $history = new PlacementSnapshot('previous', 7, 2, [
                new PlacementRecord('render', 'known', 'q', PlacementState::Started, placementId: $order, workerStarted: true),
            ]);
            $this->hostedPicture($network, 'p', PeerTopicSnapshotDTO::FIRST_VERSION, recovery: $history);
            $placement->noteNodeOffline('q', 995.0);
            $mesh->online = ['leader', 'p'];
            $placement->onBecameLeader(1000.0, 8);
            self::assertSame('q', $placement->registry()->get('render:known')?->nodeId);
            self::assertNull($placement->confirmedWorkerOrder('render:known', 'q'));
            $placement->tick(1002.999);
            self::assertSame([], $executor->executed);
            $placement->tick(1003.0);
            self::assertSame([['render', 'known']], $executor->executed);
        } finally {
            $network->close();
        }
    }

    public function testLateDonorRepairsUnsettledHistoryAfterTheNewOriginalAndOrder(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'p', 'q']);
            $executor = new FakePlacementExecutor();
            $placement = new ClusterPlacement('leader', $mesh, $executor);
            $view = $this->activateHostedPlacement($network, $placement);
            $oldOrder = new PlacementId('previous', 7, 1);
            $liveOrder = new PlacementId('previous', 7, 2);
            $expired = new PlacementRecord('render', 'expired', 'q', PlacementState::Started, placementId: $oldOrder, workerStarted: true);
            $obsolete = new PlacementRecord('render', 'obsolete', null, PlacementState::Failed, 'earlier waiting work');
            $live = new PlacementRecord('render', 'live', 'p', PlacementState::Placing, placementId: $liveOrder);
            $this->hostedPicture($network, 'p', 1, [new PeerPlacedAgentEntry('render', 'live', $liveOrder, PlacementState::Placing)],
                new PlacementSnapshot('previous', 7, 10, [$expired, $obsolete, $live]));
            $placement->noteNodeOffline('q', 995.0);
            $mesh->online = ['leader', 'p'];
            $placement->onBecameLeader(1000.0, 8);
            $placement->tick(1000.0);
            self::assertSame('q', $placement->placementSnapshot()?->record('render:expired')?->nodeId);
            self::assertNull($placement->locate('render', 'expired')->nodeId);
            self::assertArrayNotHasKey('q', $view->snapshot()->picture->view->agents);
            self::assertSame('p', $placement->locate('render', 'live')->nodeId);

            $placement->tick(1003.0);
            $newOrder = $placement->localPlacementId('render:expired');
            self::assertNotNull($newOrder);
            self::assertSame(8, $newOrder->term);
            self::assertSame([['render', 'expired']], $executor->executed);

            $waiting = new PlacementRecord('render', 'waiting', null, PlacementState::Failed, 'later diagnosis');
            $canceled = new PlacementRecord('render', 'canceled', null, PlacementState::Stopped);
            $late = new PlacementSnapshot('previous', 7, 11, [$expired, $waiting, $canceled]);
            $this->sendHostedFrame($network, 'p', new PeerTopicChangeDTO(PeerTopicName::HostedAgents, 2, new HostedAgentsChange($late)));
            $placement->noteAgentStarted('render', 'expired', placementId: $newOrder);
            $placement->tick(1003.1);
            self::assertSame($newOrder, $placement->confirmedWorkerOrder('render:expired', 'leader'));
            self::assertSame(PlacementState::Started, $placement->registry()->get('render:expired')?->state);
            self::assertEquals($waiting, $placement->registry()->get('render:waiting'));
            self::assertEquals($canceled, $placement->registry()->get('render:canceled'));
            self::assertNull($placement->registry()->get('render:obsolete'));
            self::assertEquals($live, $placement->registry()->get('render:live'));
            self::assertSame([], $executor->revoked);
            self::assertSame(8, $placement->placementSnapshot()?->term);

            $placement->tick(1008.1);
            self::assertSame([['render', 'expired'], ['render', 'waiting']], $executor->executed);
            self::assertSame($newOrder, $placement->confirmedWorkerOrder('render:expired', 'leader'));
            self::assertEquals($canceled, $placement->registry()->get('render:canceled'));
        } finally {
            $network->close();
        }
    }

    public function testOneHostedVersionServesTheSameRecoveryToTwoRecipientsWithoutRelayingTheNextView(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $placement = new ClusterPlacement('leader', new FakePlacementMesh([], online: ['leader', 'p', 'q']), new FakePlacementExecutor());
            $view = $this->activateHostedPlacement($network, $placement);
            $network->link('q', 'leader');
            $network->run();
            $history = new PlacementSnapshot('previous', 7, 10, []);
            $this->hostedPicture($network, 'p', 1, recovery: $history);
            $placement->onBecameLeader(1000.0, 8);
            $before = $view->currentVersion();
            $placement->tick(1000.0);
            self::assertSame($before, $view->currentVersion());
            self::assertNull($view->snapshot()->picture->view);
            $this->hostedPicture($network, 'q', 1);
            $placement->tick(1000.1);
            self::assertGreaterThan($before, $view->currentVersion());
            $initialOriginal = $placement->placementSnapshot();
            self::assertSame(8, $initialOriginal?->term);
            $received = [];
            foreach (['reader-a', 'reader-b'] as $peer) {
                $network->addNode($peer);
                $network->server($peer)->registerPlacementTopic(
                    PeerTopicName::HostedAgents,
                    new HostedAgentsPicture([], null),
                    static function (PeerNodeSession $source, ?HostedAgentsPicture $picture, int $version) use (&$received, $peer): void {
                        $received[$peer][] = [$version, $picture?->recoverySnapshot];
                    },
                );
            }
            foreach (['reader-a', 'reader-b'] as $peer) {
                $network->link($peer, 'leader');
                $network->run();
            }
            self::assertCount(1, $received['reader-a']);
            self::assertEquals($received['reader-a'], $received['reader-b']);
            self::assertEquals($initialOriginal, $received['reader-a'][0][1]);
            $before = $view->currentVersion();
            $placement->registry()->put(new PlacementRecord('render', 'waiting', null, PlacementState::Failed, 'worker unavailable'));
            $placement->tick(1000.2);
            $network->run();
            self::assertGreaterThan($before, $view->currentVersion());
            self::assertCount(1, $received['reader-a']);
            self::assertCount(1, $received['reader-b']);
        } finally {
            $network->close();
        }
    }

    public function testDiagnosisTombstoneDeletionAndEmptyRegistryPublishWithoutAddressChanges(): void
    {
        $mesh = new FakePlacementMesh([], online: ['leader']);
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $placement);
        $placement->onBecameLeader(1000.0, 7);
        $failed = new PlacementRecord('render', '9', null, PlacementState::Failed, 'first failure');
        $placement->registry()->put($failed);
        $placement->tick(1000.0);
        $first = $topics->original->snapshot()->picture->view;
        self::assertSame([], $first->agents);
        self::assertSame(7, $first->placementSnapshot->term);
        self::assertEquals([$failed], $first->placementSnapshot->records);

        $diagnosed = new PlacementRecord('render', '9', null, PlacementState::Failed, 'second failure', [
            PlacementRefusal::noDeclaredCapacity('node-b'),
        ]);
        $placement->registry()->put($diagnosed);
        $placement->tick(1000.1);
        $second = $topics->original->snapshot()->picture->view;
        self::assertSame([], $second->agents);
        self::assertGreaterThan($first->placementSnapshot->revision, $second->placementSnapshot->revision);
        self::assertEquals([$diagnosed], $second->placementSnapshot->records);
        self::assertSame('first failure', $first->placementSnapshot->records[0]->reason, 'Earlier versions are immutable');

        $placement->stopAgentOnNode('render', '9', null);
        $placement->tick(1000.2);
        $third = $topics->original->snapshot()->picture->view;
        self::assertSame([], $third->agents);
        self::assertSame(PlacementState::Stopped, $third->placementSnapshot->records[0]->state);

        $placement->registry()->forget('render:9');
        $placement->tick(1000.3);
        $fourth = $topics->original->snapshot()->picture->view;
        self::assertSame([], $fourth->agents);
        self::assertSame([], $fourth->placementSnapshot->records);
        self::assertGreaterThan($third->placementSnapshot->revision, $fourth->placementSnapshot->revision);
        $version = $topics->original->snapshot()->version;
        $placement->tick(1000.4);
        self::assertSame($version, $topics->original->snapshot()->version, 'An unchanged revision stays silent');
        [$hosted, $view] = $topics->subscribe('newcomer');
        self::assertSame(PeerTopicName::PlacementView, $view->topic);
        self::assertEquals($fourth, $view->picture->view, 'A quiet handshake carries the same complete empty version');
    }

    public function testAnUnresolvedFormerHostCannotProduceAnAuthoritativeEmptyView(): void
    {
        $mesh = new FakePlacementMesh([], online: ['node-b']);
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $placement);
        $placement->onBecameLeader(1000.0, 7);
        $placement->tick(1000.0);
        [, $view] = $topics->subscribe('newcomer');
        self::assertNull($view->picture->view);
        self::assertNull($placement->placementSnapshot());

        $topics->hosted('node-b', new HostedAgentsPicture([], null));
        self::assertNull($placement->placementSnapshot());
        $placement->tick(1000.1);
        self::assertSame([], $topics->original->snapshot()->picture->view->placementSnapshot->records);
    }

    public function testTheFirstAuthoritativeViewIncludesTheWholePictureAfterAnUnresolvedEmptyTurn(): void
    {
        $mesh = new FakePlacementMesh([], linked: ['node-b'], online: ['leader', 'node-b']);
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $placement);
        $loop = new EventLoop();
        $placement->attachEventLoop($loop);
        try {
            $placement->onBecameLeader(1000.0, 7);
            [, $initial] = $topics->subscribe('reader');
            $loop->tick();
            $placement->dispatchReady();
            self::assertNull($initial->picture->view);
            self::assertNull($topics->original->snapshot()->picture->view);
            self::assertNull($placement->placementSnapshot());

            $addresses = range(1, 96);
            $entries = array_map(static fn (int $index): PeerPlacedAgentEntry =>
                new PeerPlacedAgentEntry('render', (string)$index, state: PlacementState::Started), $addresses);
            $topics->hosted('node-b', new HostedAgentsPicture($entries, null));
            for ($turn = 0; $turn < 24 && $placement->locate('render', '1')->nodeId === null; ++$turn) {
                $loop->tick();
                $placement->dispatchReady();
            }
            self::assertSame('node-b', $placement->locate('render', '1')->nodeId);
            self::assertNull($placement->locate('render', '96')->nodeId);
            self::assertNull($topics->original->snapshot()->picture->view?->leaderNodeId);

            for ($turn = 0; $turn < 24 && $placement->hasReadyWork(); ++$turn) {
                $loop->tick();
                $placement->dispatchReady();
            }
            $views = array_values(array_filter($topics->frames('reader'), static fn (PeerDTO $frame): bool =>
                $frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::PlacementView));
            self::assertCount(1, $views);
            $view = $views[0]->change->picture->view;
            self::assertEqualsCanonicalizing(array_map(strval(...), $addresses), array_column($view->agents['node-b'], 'agentIndex'));
            self::assertSame('node-b', $placement->locate('render', '96')->nodeId);
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    public function testLosingLeadershipRetainsTheLatestOriginalBeforeClearingAndStopsRetries(): void
    {
        $mesh = new FakePlacementMesh([], online: ['leader']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $placement->onBecameLeader(1000.0, 7);
        $placement->tick(1000.0);
        $waiting = new PlacementRecord('render', '9', null, PlacementState::Failed, 'last edit before loss');
        $placement->registry()->put($waiting);
        $placement->tick(1000.1);
        $placement->onLostLeadership();
        $retained = $placement->placementSnapshot();
        self::assertSame([$waiting], $retained?->records);
        self::assertSame(7, $retained?->term);
        self::assertSame([], $placement->registry()->all());
        $placement->tick(2000.0);
        self::assertSame([], $executor->executed);
        self::assertSame($retained, $placement->placementSnapshot());
        self::assertSame($retained, $placement->placementSnapshot(), 'Reads do not consume the retained copy');
        self::assertNull($topics->original->snapshot()->picture->view, 'The former leader withdraws its original');

        $mesh->online = ['node-b'];
        $placement->onBecameLeader(2000.0, 8);
        self::assertSame($retained, $placement->placementSnapshot(), 'A rebuilding leader keeps its previous complete version');
        $placement->onLostLeadership();
        self::assertSame($retained, $placement->placementSnapshot(), 'Losing an unfinished term preserves the complete copy');
    }

    /** @return iterable<string, array{PlacementState, bool}> Peer outcomes on followers and former leaders */
    public static function latePeerOutcomes(): iterable
    {
        foreach ([PlacementState::Started, PlacementState::Failed, PlacementState::Stopped] as $state) {
            yield $state->value . ' on follower' => [$state, false];
            yield $state->value . ' after loss' => [$state, true];
        }
    }

    /**
     * @param PlacementState $state Late status of the old instance
     * @param bool $led Whether this node previously owned the original
     */
    #[DataProvider('latePeerOutcomes')]
    public function testNonLeaderPeerOutcomesCannotWriteOriginalOrReplaceMirrorRouting(PlacementState $state, bool $led): void
    {
        $mesh = new FakePlacementMesh(['follower' => ['slots=10']]);
        $placement = new ClusterPlacement('follower', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('follower', $placement);
        $mesh->receivePlaceRequest($placement, 'old', new PeerPlaceAgentDTO('render', 'actual', new PlacementId('old', 0, 1)));
        if ($led) {
            $placement->onBecameLeader(1000.0, 7);
            $placement->onLostLeadership();
        }
        $this->observeMaster('next', 8);
        PlacementTopicsFixture::recognize($placement, 'next', 8);
        $view = new PlacementView('next', ['fresh-host' => [new PeerPlacedAgentEntry('render', '9')]], new PlacementSnapshot(
            'next', 8, 1, [new PlacementRecord('render', '9', 'fresh-host', PlacementState::Started)],
        ));
        $topics->view('next', $view);
        $placement->tick(0.0);
        $mesh->sent = [];
        $revision = $placement->registry()->revision();

        FakePlacementMesh::status($placement, 'old', match ($state) {
            PlacementState::Started => PeerAgentStatusDTO::started('render', '9', 1),
            PlacementState::Failed => PeerAgentStatusDTO::failed('render', '9', 'late failure'),
            default => PeerAgentStatusDTO::stopped('render', '9'),
        });

        self::assertSame([], $placement->registry()->all());
        self::assertSame($revision, $placement->registry()->revision());
        self::assertSame([], $placement->placementRefusals());
        self::assertSame([], new ReflectionProperty(ClusterPlacement::class, 'lastPlacementRefusals')->getValue($placement));
        self::assertSame([], new ReflectionProperty(ClusterPlacement::class, 'retryAt')->getValue($placement));
        self::assertSame([], new ReflectionProperty(ClusterPlacement::class, 'retryTriggers')->getValue($placement));
        self::assertSame($view->placementSnapshot, $placement->placementSnapshot());
        self::assertSame('fresh-host', $placement->locate('render', '9')->nodeId);
        self::assertSame([], $mesh->sent);
        $placement->tick(2000.0);
        self::assertSame(['render:actual'], array_keys($placement->hostedAgentsPicture()->entriesByOrderKey()));
    }

    /** @return iterable<string, array{bool, bool}> Local completion and current-leader knowledge */
    public static function lateLocalOutcomes(): iterable
    {
        yield 'started with leader' => [false, true];
        yield 'failed with leader' => [true, true];
        yield 'started before leader known' => [false, false];
        yield 'failed before leader known' => [true, false];
    }

    /**
     * @param bool $failed Whether the local worker failed to start
     * @param bool $leaderKnown Whether a successor has already queried this node
     */
    #[DataProvider('lateLocalOutcomes')]
    public function testLocalDeferredOutcomeAfterLossKeepsHostedFactsSeparateFromOriginal(bool $failed, bool $leaderKnown): void
    {
        $mesh = new FakePlacementMesh(['follower' => ['slots=10']], online: ['follower']);
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = true;
        $placement = new ClusterPlacement('follower', $mesh, $executor);
        $topics = new PlacementTopicsFixture('follower', $placement);
        $placement->onBecameLeader(1000.0, 7);
        $placement->placeAgentOnNode('render', '9', 'follower');
        self::assertSame(PlacementState::Placing, $placement->registry()->get('render:9')?->state);
        $order = $placement->localPlacementId('render:9');
        $placement->onLostLeadership();
        $retained = $placement->placementSnapshot();
        if ($leaderKnown) {
            $this->observeMaster('next', 8);
            PlacementTopicsFixture::recognize($placement, 'next', 8);
            $view = new PlacementView('next', ['fresh-host' => [new PeerPlacedAgentEntry('render', '9')]], new PlacementSnapshot(
                'next', 8, 1, [new PlacementRecord('render', '9', 'fresh-host', PlacementState::Started)],
            ));
            $topics->view('next', $view);
            $placement->tick(0.0);
            $retained = $view->placementSnapshot;
        }
        $mesh->sent = [];
        $revision = $placement->registry()->revision();
        $executor->seatedWorkerId = -3;
        for ($repeat = 0; $repeat < 2; $repeat++) {
            if ($failed) {
                $placement->noteAgentStartFailed('render', '9', 'late local failure', placementId: $placement->localPlacementId('render:9'));
            } else {
                $placement->noteAgentStarted('render', '9', placementId: $placement->localPlacementId('render:9'));
            }
        }

        self::assertSame([], $placement->registry()->all());
        self::assertSame($revision, $placement->registry()->revision());
        self::assertSame([], $placement->placementRefusals());
        self::assertSame([], new ReflectionProperty(ClusterPlacement::class, 'lastPlacementRefusals')->getValue($placement));
        self::assertSame([], new ReflectionProperty(ClusterPlacement::class, 'retryAt')->getValue($placement));
        self::assertSame([], new ReflectionProperty(ClusterPlacement::class, 'retryTriggers')->getValue($placement));
        self::assertSame($retained, $placement->placementSnapshot());
        if ($leaderKnown) {
            self::assertSame('fresh-host', $placement->locate('render', '9')->nodeId);
        }
        self::assertSame([], $mesh->sent);
        $placement->tick(2000.0);
        self::assertCount(1, $executor->executed, 'No follower retry is armed');
        $hosted = $placement->hostedAgentsPicture();
        if ($failed) {
            self::assertSame([], $hosted->agents);
        } else {
            self::assertSame($order, $hosted->agents[0]->placementId);
            self::assertTrue($hosted->agents[0]->workerStarted);
        }
        $placement->noteAgentStopped('render', '9');
        self::assertSame([], $placement->hostedAgentsPicture()->agents);
    }

    public function testSlaveConfirmsEarlyViewFromMembershipAndReportsHostedAgentsBesideItsMirror(): void
    {
        $mesh = new FakePlacementMesh(['follower' => ['slots=10']]);
        $placement = new ClusterPlacement('follower', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('follower', $placement);
        $view = $this->view('leader', 7, 5, [new PlacementRecord('render', '9', null, PlacementState::Unplaced, 'no room')]);
        $topics->view('leader', $view);
        $placement->tick(0.0);
        self::assertNull($placement->placementSnapshot(), 'The frame cannot name its own authority');
        $this->observeMaster('leader', 7);
        $placement->tick(1000.0);
        self::assertSame($view->placementSnapshot, $placement->placementSnapshot(), 'The early view is not lost');
        self::assertSame([], $placement->registry()->all(), 'A mirror never writes the original');

        $mesh->receivePlaceRequest($placement, 'leader', new PeerPlaceAgentDTO('render', 'actual', new PlacementId('leader', 7, 1)));
        foreach (['leader', 'other'] as $peer) {
            [$hosted, $mirror] = $topics->subscribe($peer);
            self::assertSame(PeerTopicName::HostedAgents, $hosted->topic);
            self::assertEquals($view->placementSnapshot, $hosted->picture->recoverySnapshot);
            self::assertSame('actual', $hosted->picture->agents[0]->agentIndex);
            self::assertNull($mirror->picture->view);
        }
        $this->observeMaster('leader', 7, false);
        $placement->onPlacementRelease('leader', 1000.0);
        self::assertNull($placement->knownLeaderId());
        self::assertSame($view->placementSnapshot, $placement->placementSnapshot(), 'No current leader does not erase history');
        $placement->tick(2000.0);
        [$hosted] = $topics->subscribe('newcomer');
        self::assertSame([], $hosted->picture->agents, 'Self-fence withdraws the real hosted set');
        self::assertEquals($view->placementSnapshot, $hosted->picture->recoverySnapshot);
    }

    public function testMasterWaitsForConsensusToConfirmAnEarlyFrameWithoutASecondPublication(): void
    {
        $authority = $this->masterAuthority(null, 6);
        $network = new ScriptedPeerNetwork();
        try {
            $placement = new ClusterPlacement('leader', new FakePlacementMesh([]), new FakePlacementExecutor());
            $this->activateHostedPlacement($network, $placement);
            $network->link('q', 'leader');
            $network->run();
            $current = new PlacementView('p', [], new PlacementSnapshot('p', 7, 6, []));
            $future = new PlacementView('q', [], new PlacementSnapshot('q', 8, 1, []));
            $this->sendHostedFrame($network, 'p', new PeerTopicSnapshotDTO(
                PeerTopicName::PlacementView, PeerTopicSnapshotDTO::FIRST_VERSION, new PlacementViewPicture($current),
            ));
            $this->sendHostedFrame($network, 'q', new PeerTopicSnapshotDTO(
                PeerTopicName::PlacementView, PeerTopicSnapshotDTO::FIRST_VERSION, new PlacementViewPicture($future),
            ));
            $placement->tick(1000.0);
            self::assertNull($placement->placementSnapshot());
            $authority->leader = 'p';
            $authority->currentTerm = 7;
            $placement->reconcileAuthority();
            $placement->tick(1000.1);
            self::assertEquals($current->placementSnapshot, $placement->placementSnapshot());
            self::assertSame([], $placement->registry()->all());
            $authority->leader = 'q';
            $authority->currentTerm = 8;
            $placement->reconcileAuthority();
            $placement->tick(1000.2);
            self::assertEquals($future->placementSnapshot, $placement->placementSnapshot());
        } finally {
            $network->close();
        }
    }

    public function testPlacementMirrorRepairsTheSameRevisionAndIgnoresTheFormerPublisher(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $authority = $this->masterAuthority('p', 7);
            $placement = new ClusterPlacement('leader', new FakePlacementMesh([]), new FakePlacementExecutor());
            $this->activateHostedPlacement($network, $placement);
            $pipe = $network->link('q', 'leader');
            $network->run();
            $prior = new PlacementViewPicture(new PlacementView('p', [], new PlacementSnapshot('p', 7, 5, [])));
            $this->sendHostedFrame($network, 'p', new PeerTopicSnapshotDTO(PeerTopicName::PlacementView, 1, $prior));
            $placement->tick(1000.0);

            $order = new PlacementId('q', 8, 1);
            $record = new PlacementRecord('render', '9', '2', PlacementState::Started, placementId: $order, workerStarted: true);
            $current = new PlacementViewPicture(new PlacementView(
                'q', ['2' => [new PeerPlacedAgentEntry('render', '9')]], new PlacementSnapshot('q', 8, 6, [$record]),
            ));
            $this->sendHostedFrame($network, 'q', new PeerTopicSnapshotDTO(PeerTopicName::PlacementView, 1, $current));
            $authority->leader = 'q';
            $authority->currentTerm = 8;
            $placement->tick(1000.1);
            self::assertSame('2', $placement->locate('render', '9')->nodeId);
            self::assertEquals($order, $placement->confirmedWorkerOrder('render:9', '2'));

            $this->sendHostedFrame($network, 'p', new PeerTopicChangeDTO(
                PeerTopicName::PlacementView, 2, new PlacementViewChange(new PlacementViewPicture(null)),
            ));
            $network->restart('p');
            $network->run();
            $placement->tick(1000.2);
            self::assertSame('2', $placement->locate('render', '9')->nodeId);

            $this->sendHostedFrame($network, 'q', new PeerTopicChangeDTO(PeerTopicName::PlacementView, 3, new PlacementViewChange($current)));
            self::assertNull($placement->locate('render', '9')->nodeId);
            self::assertNull($placement->confirmedWorkerOrder('render:9', '2'));
            self::assertEquals($current->view->placementSnapshot, $placement->placementSnapshot());
            $this->sendHostedFrame($network, 'q', new PeerTopicSnapshotDTO(PeerTopicName::PlacementView, 3, $current));
            $placement->tick(1000.3);
            self::assertSame('2', $placement->locate('render', '9')->nodeId);
            self::assertEquals($order, $placement->confirmedWorkerOrder('render:9', '2'));

            $older = new PlacementViewPicture(new PlacementView('q', [], new PlacementSnapshot('q', 8, 5, [])));
            $this->sendHostedFrame($network, 'q', new PeerTopicChangeDTO(PeerTopicName::PlacementView, 4, new PlacementViewChange($older)));
            $placement->tick(1000.4);
            self::assertSame('2', $placement->locate('render', '9')->nodeId);
            $this->sendHostedFrame($network, 'q', new PeerTopicChangeDTO(
                PeerTopicName::PlacementView, 5, new PlacementViewChange(new PlacementViewPicture(null)),
            ));
            $placement->tick(1000.5);
            self::assertNull($placement->locate('render', '9')->nodeId);
            self::assertEquals($current->view->placementSnapshot, $placement->placementSnapshot());

            $oldSession = $this->topicSession($network, 'leader', 'q');
            $pipe->cut();
            $network->run();
            $network->outlast('leader', 'q');
            $network->outlast('q', 'leader');
            $network->link('q', 'leader');
            $network->run();
            self::assertNotSame($oldSession, $this->topicSession($network, 'leader', 'q'));
            $this->sendHostedFrame($network, 'q', new PeerTopicSnapshotDTO(PeerTopicName::PlacementView, 1, $current));
            $placement->tick(1000.6);
            self::assertSame('2', $placement->locate('render', '9')->nodeId);
            self::assertEquals($order, $placement->confirmedWorkerOrder('render:9', '2'));
        } finally {
            $network->close();
        }
    }

    public function testAFutureCandidateDoesNotBlockTheCurrentConfirmedLeaderAndSurvivesUntilItsTerm(): void
    {
        $authority = $this->masterAuthority('leader', 7);
        $placement = new ClusterPlacement('follower', new FakePlacementMesh([]), new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('follower', $placement);
        $future = $this->view('next-leader', 8, 1);
        $topics->view('next-leader', $future);
        $placement->tick(0.0);
        self::assertNull($placement->placementSnapshot());
        $current = $this->view('leader', 7, 5);
        $topics->view('leader', $current);
        $placement->tick(0.0);
        self::assertSame($current->placementSnapshot, $placement->placementSnapshot());
        $authority->leader = 'next-leader';
        $authority->currentTerm = 8;
        $placement->tick(1000.0);
        self::assertSame($future->placementSnapshot, $placement->placementSnapshot());
    }

    public function testRecoveryReadsOnlyTheCurrentLeadersAcceptedCompleteView(): void
    {
        $authority = $this->masterAuthority('leader', 7);
        $placement = new ClusterPlacement('follower', new FakePlacementMesh([]), new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('follower', $placement);
        $recovery = new PlacementRecovery(new PlacementId('leader', 7, 1));
        $current = new PlacementRecord('render', '9', 'node-b', PlacementState::Started,
            placementId: new PlacementId('leader', 7, 2), workerStarted: true);
        $topics->view('leader', $this->view('leader', 7, 1, [$current]));
        $placement->tick(0.0);
        self::assertSame('node-b', $placement->startedPlacementRecovery('render:9', $recovery)?->nodeId);

        $next = new PlacementRecord('render', '9', 'node-c', PlacementState::Started,
            placementId: new PlacementId('next', 8, 1), workerStarted: true);
        $candidate = $this->view('next', 8, 1, [$next]);
        $topics->view('next', $candidate);
        $placement->tick(0.0);
        self::assertSame('node-b', $placement->startedPlacementRecovery('render:9', $recovery)?->nodeId);

        $authority->leader = 'next';
        $authority->currentTerm = 8;
        self::assertNull($placement->startedPlacementRecovery('render:9', $recovery));
        $placement->tick(1000.0);
        self::assertSame('node-c', $placement->startedPlacementRecovery('render:9', $recovery)?->nodeId);
    }

    public function testACompleteViewCannotRelayPastAnAlreadyKnownLaterLocalRetry(): void
    {
        $this->masterAuthority('leader', 7);
        $placement = new ClusterPlacement('follower', new FakePlacementMesh(['follower' => ['slots=10']]), new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('follower', $placement);
        $original = new PlacementId('leader', 7, 1);
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('render', '9', $original));
        $placement->beginLocalPlacementRecovery('render:9', $original);
        $recovery = $placement->placementRecovery('render:9');
        self::assertInstanceOf(PlacementRecovery::class, $recovery);
        $placement->noteAgentStartFailed('render', '9', 'replay failed', placementId: $original);

        $earlierRemote = new PlacementRecord('render', '9', 'node-b', PlacementState::Started,
            placementId: new PlacementId('leader', 7, 2), workerStarted: true);
        $topics->view('leader', $this->view('leader', 7, 1, [$earlierRemote]));
        $placement->tick(0.0);
        self::assertSame('node-b', $placement->startedPlacementRecovery('render:9', $recovery)?->nodeId);

        $localRetry = new PlacementId('leader', 7, 3);
        PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('render', '9', $localRetry));
        self::assertNull($placement->startedPlacementRecovery('render:9', $recovery));
        $placement->noteAgentStartFailed('render', '9', 'local retry failed', placementId: $localRetry);
        self::assertNull($placement->startedPlacementRecovery('render:9', $recovery));
        self::assertSame($original, $recovery->origin);

        $latest = new PlacementRecord('render', '9', 'node-c', PlacementState::Started,
            placementId: new PlacementId('leader', 7, 4), workerStarted: true);
        $topics->view('leader', $this->view('leader', 7, 2, [$latest]));
        $placement->tick(0.0);
        self::assertSame('node-c', $placement->startedPlacementRecovery('render:9', $recovery)?->nodeId);
    }

    public function testMasterRejectsWrongSourceAndStaleTermsAndNeverRollsBackRevisions(): void
    {
        $this->masterAuthority('leader', 8);
        $placement = new ClusterPlacement('follower', new FakePlacementMesh([]), new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('follower', $placement);
        $topics->view('relay', $this->view('leader', 8, 99));
        $placement->tick(0.0);
        $topics->view('other', $this->view('other', 8, 99));
        $placement->tick(0.0);
        self::assertNull($placement->placementSnapshot());
        $placement->tick(1000.0);
        $accepted = $this->view('leader', 8, 5);
        $topics->view('leader', $accepted);
        $placement->tick(0.0);
        self::assertSame($accepted->placementSnapshot, $placement->placementSnapshot());
        $topics->view('leader', $this->view('leader', 7, 999));
        $placement->tick(0.0);
        $topics->view('leader', $this->view('leader', 8, 4));
        $placement->tick(0.0);
        $topics->view('leader', $this->view('leader', 8, 5));
        $placement->tick(0.0);
        $topics->view('other', $this->view('other', 8, 999));
        $placement->tick(0.0);
        self::assertSame($accepted->placementSnapshot, $placement->placementSnapshot());
        $freshEmpty = $this->view('leader', 8, 6);
        $topics->view('leader', $freshEmpty);
        $placement->tick(0.0);
        self::assertSame($freshEmpty->placementSnapshot, $placement->placementSnapshot());
    }

    public function testSlaveRequiresItsKnownLeaderAndFencesTermsAcrossLeaderChanges(): void
    {
        $placement = new ClusterPlacement('follower', new FakePlacementMesh([]), new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('follower', $placement);
        $this->observeMaster('leader', 7);
        PlacementTopicsFixture::recognize($placement, 'leader', 7);
        $accepted = $this->view('leader', 7, 10);
        $topics->view('leader', $accepted);
        $placement->tick(0.0);
        $topics->view('leader', $this->view('leader', 7, 9));
        $placement->tick(0.0);
        $this->observeMaster('new-leader', 8);
        PlacementTopicsFixture::recognize($placement, 'new-leader', 8);
        $topics->view('new-leader', $this->view('new-leader', 6, 999));
        $placement->tick(0.0);
        $topics->view('new-leader', $this->view('new-leader', 7, 999));
        $placement->tick(0.0);
        self::assertSame($accepted->placementSnapshot, $placement->placementSnapshot());
        $newTerm = $this->view('new-leader', 8, 1);
        $topics->view('new-leader', $newTerm);
        $placement->tick(0.0);
        self::assertSame($newTerm->placementSnapshot, $placement->placementSnapshot(), 'Revision ordering is local to one term');
        $topics->view('leader', $this->view('leader', 7, 9999));
        $placement->tick(0.0);
        self::assertSame($newTerm->placementSnapshot, $placement->placementSnapshot());
    }

    public function testRecoverySnapshotRecordsAreNeverMistakenForTheSendersHostedSet(): void
    {
        $placement = new ClusterPlacement('leader', new FakePlacementMesh([], online: ['node-b']), new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $placement);
        $placement->onBecameLeader(1000.0, 8);
        $snapshot = new PlacementSnapshot('old-leader', 7, 5, [
            new PlacementRecord('render', 'old', 'old-host', PlacementState::Started),
            new PlacementRecord('render', 'waiting', null, PlacementState::Failed, 'no room'),
        ]);
        $topics->hosted('node-b', new HostedAgentsPicture([new PeerPlacedAgentEntry('render', 'actual')], $snapshot));
        self::assertSame([], $placement->registry()->all(), 'Live evidence and history both wait for their addressed pass');
        $placement->tick(1000.0);
        self::assertSame('node-b', $placement->registry()->get('render:actual')?->nodeId);
        self::assertSame(PlacementState::Unplaced, $placement->registry()->get('render:old')?->state);
        self::assertSame($snapshot->records[1], $placement->registry()->get('render:waiting'));
    }

    #[TestWith([false], 'failure delta before a donor is available')]
    #[TestWith([true], 'failure and recovery from the same snapshot')]
    public function testTheDonorRecoversAnExactHostedFailureBeforeReconcilingAbsence(bool $together): void
    {
        $mesh = new FakePlacementMesh([], online: ['leader', 'host', 'donor']);
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $placement);
        $placement->onBecameLeader(1000.0, 8);

        $failed = new PlacementId('old-leader', 7, 1);
        $canceled = new PlacementId('old-leader', 7, 2);
        $replaced = new PlacementId('old-leader', 7, 3);
        $replacement = new PlacementId('old-leader', 7, 4);
        $current = new PeerPlacedAgentEntry('render', 'new', $replacement, PlacementState::Started, workerStarted: true);
        $snapshot = new PlacementSnapshot('old-leader', 7, 5, [
            new PlacementRecord('render', '9', 'host', PlacementState::Placing, placementId: $failed),
            new PlacementRecord('render', 'canceled', 'host', PlacementState::Stopped, placementId: $canceled),
            new PlacementRecord('render', 'new', 'host', PlacementState::Started, placementId: $replacement, workerStarted: true),
        ]);
        $failures = [
            new HostedAgentFailure(new HostedAgentFailureKey('render', '9', $failed), 'worker unavailable', 8, false),
            new HostedAgentFailure(new HostedAgentFailureKey('render', 'canceled', $canceled), 'canceled while starting', 8, false),
            new HostedAgentFailure(new HostedAgentFailureKey('render', 'new', $replaced), 'previous start failed', 8, false),
        ];
        if ($together) {
            $topics->hosted('host', new HostedAgentsPicture([$current], $snapshot, $failures));
        } else {
            $topics->hosted('host', new HostedAgentsPicture([$current], null));
            foreach ($failures as $failure) {
                $topics->change('host', new HostedAgentsChange($failure));
            }
            $placement->tick(1000.0);
            self::assertNull($placement->registry()->get('render:9'));
            $topics->hosted('donor', new HostedAgentsPicture([], $snapshot));
        }

        $placement->tick(1000.0);
        $record = $placement->registry()->get('render:9');
        self::assertSame(PlacementState::Failed, $record?->state);
        self::assertEquals($failed, $record->placementId);
        self::assertSame('worker unavailable', $record->reason);
        self::assertSame(PlacementState::Stopped, $placement->registry()->get('render:canceled')?->state);
        self::assertEquals($replacement, $placement->confirmedWorkerOrder('render:new', 'host'));
        $retry = new ReflectionProperty($placement, 'retryAt');
        self::assertSame(['render:9' => 1005.0], $retry->getValue($placement));

        $topics->hosted('host', new HostedAgentsPicture([$current], $together ? $snapshot : null, $failures));
        $placement->tick(1000.1);
        self::assertSame($record, $placement->registry()->get('render:9'));
        self::assertSame(['render:9' => 1005.0], $retry->getValue($placement));
    }

    /** @return iterable<string, array{PlacementState, ?string}> Both waits, with nullable and historical hosts */
    public static function waitingRecords(): iterable
    {
        foreach ([PlacementState::Failed, PlacementState::Unplaced] as $state) {
            yield $state->value . ' without host' => [$state, null];
            yield $state->value . ' with history' => [$state, 'previous-host'];
        }
    }

    /**
     * @param PlacementState $state Waiting state to inherit
     * @param ?string $host Historical attempted node
     */
    #[DataProvider('waitingRecords')]
    public function testWaitingDiagnosisAndScheduleRecoverWithoutAnotherRequest(PlacementState $state, ?string $host): void
    {
        $mesh = new FakePlacementMesh(['leader' => []], online: ['leader', 'donor']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $record = new PlacementRecord('render', 'subject', $host, $state, 'old diagnosis', [PlacementRefusal::noDeclaredCapacity('leader')]);
        $snapshot = new PlacementSnapshot('previous', 7, 99, [
            new PlacementRecord('render', 'first', null, PlacementState::Unplaced, 'first'),
            $record,
        ]);
        $placement->onBecameLeader(1000.0, 8);
        $topics->hosted('donor', new HostedAgentsPicture([], $snapshot));
        self::assertSame([], $placement->registry()->all());
        $placement->tick(1000.0);
        self::assertSame($record, $placement->registry()->get('render:subject'));
        $diagnosis = $placement->placementRefusals()[1];
        self::assertSame('old diagnosis', $diagnosis->reason);
        self::assertSame($record->refusals, $diagnosis->refusals);

        $mesh->capabilities['leader'] = ['slots=10'];
        $placement->registry()->put(new PlacementRecord('other', null, 'leader', PlacementState::Started));
        $placement->registry()->forget('other');
        $placement->noteNodeOnline('leader', 1001.0);
        $placement->tick(1001.0);
        if ($state === PlacementState::Failed) {
            self::assertSame([['render', 'first']], $executor->executed, 'Join and released capacity cannot shorten Failed pause');
            $placement->tick(1004.999);
            self::assertSame($record, $placement->registry()->get('render:subject'));
            $placement->tick(1005.0);
        }
        self::assertSame(PlacementState::Started, $placement->registry()->get('render:subject')?->state);
        $placement->tick(1010.0);
        self::assertSame(2, count($executor->executed), 'Each inherited intent starts once');
    }

    public function testLocalRetainedQueueSurvivesQuorumLossAndAnUnfinishedTerm(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $placement->onBecameLeader(1000.0, 7);
        $record = new PlacementRecord('render', 'waiting', null, PlacementState::Failed, 'no worker');
        $placement->registry()->put($record);
        $placement->noteQuorumLost(1000.1);
        $retained = $placement->placementSnapshot();
        $mesh->online = ['missing'];
        $placement->onBecameLeader(1001.0, 8);
        $placement->tick(1010.0);
        self::assertSame([], $executor->executed);
        self::assertSame($retained, $placement->placementSnapshot());
        $newer = new PlacementSnapshot('leader', 7, 100, [$record]);
        $topics->hosted('donor', new HostedAgentsPicture([], $newer));
        $placement->onLostLeadership();
        self::assertSame($newer, $placement->placementSnapshot(), 'An unfinished rebuild retains its freshest complete donor');
        $mesh->online = ['leader'];
        $placement->onBecameLeader(1020.0, 9);
        self::assertSame($newer, $placement->placementSnapshot());
        $placement->tick(1020.0);
        self::assertSame($record, $placement->registry()->get('render:waiting'));
        $placement->tick(1024.999);
        self::assertSame([], $executor->executed);
        $placement->tick(1025.0);
        self::assertSame([['render', 'waiting']], $executor->executed);
    }

    public function testConfirmedHostsAreAdoptedWhileMissingIntentWaitsForTheFullGrace(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'donor']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor, failoverGraceMs: 8000);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $placement->noteNodeOffline('absent', 1000.0);
        $placement->onBecameLeader(1001.0, 8);
        $snapshot = new PlacementSnapshot('previous', 7, 5, [
            new PlacementRecord('render', 'live', 'absent', PlacementState::Started),
            new PlacementRecord('render', 'placing', 'absent', PlacementState::Placing),
            new PlacementRecord('render', 'started', 'absent', PlacementState::Started),
            new PlacementRecord('render', 'refused', 'absent', PlacementState::Refused),
        ]);
        $topics->hosted('donor', new HostedAgentsPicture([new PeerPlacedAgentEntry('render', 'live')], $snapshot));
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', 'live', 8));
        self::assertSame([], $mesh->sent, 'Even an old live record cannot answer before inheritance');
        self::assertNull($placement->placeAgentOnBestNode('render', 'live'));
        $placement->placeAgentOnNode('render', 'live', 'leader');
        $placement->tick(1007.999);
        self::assertSame([], $executor->executed);
        self::assertSame(PlacementState::Placing, $placement->registry()->get('render:placing')?->state);
        self::assertNull($placement->locate('render', 'placing')->nodeId);
        $placement->tick(1008.0);
        self::assertSame('donor', $placement->registry()->get('render:live')?->nodeId);
        self::assertSame([['render', 'placing']], $executor->executed, 'Only one inherited missing instance is retried per tick');
        self::assertSame(PlacementState::Unplaced, $placement->registry()->get('render:started')?->state);
        self::assertNull($placement->registry()->get('render:refused'), 'A new term re-evaluates Refused through ordinary declaration');
        $placement->tick(1008.0);
        self::assertSame([['render', 'placing'], ['render', 'started']], $executor->executed);
    }

    /** @return iterable<string, array{bool}> Both donor arrival orders */
    public static function donorOrders(): iterable
    {
        yield 'old first' => [false];
        yield 'new first' => [true];
    }

    /** @param bool $newFirst Whether the fresher complete copy arrives first */
    #[DataProvider('donorOrders')]
    public function testFreshEmptyCopyDeletesAllOlderWaitingAndCancellationIntent(bool $newFirst): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['first', 'last']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $old = new PlacementSnapshot('previous', 7, 100, [
            new PlacementRecord('render', 'waiting', null, PlacementState::Unplaced, 'no room'),
            new PlacementRecord('render', 'canceled', null, PlacementState::Stopped),
        ]);
        $empty = new PlacementSnapshot('previous', 7, 101, []);
        $placement->onBecameLeader(1000.0, 8);
        $topics->hosted('first', new HostedAgentsPicture([], $newFirst ? $empty : $old));
        $topics->hosted('last', new HostedAgentsPicture(
            [new PeerPlacedAgentEntry('render', 'actual')], $newFirst ? $old : $empty,
        ));
        $placement->tick(1000.0);
        self::assertSame(
            ['render:actual'],
            array_map(static fn(PlacementRecord $record): string => $record->agentId(), $placement->registry()->all()),
        );
        self::assertSame([], $executor->executed, 'No union with older waiting intent');
        $topics->hosted('late', new HostedAgentsPicture([], $old));
        $placement->tick(1100.0);
        self::assertNull($placement->registry()->get('render:waiting'));
        self::assertNull($placement->registry()->get('render:canceled'));
    }

    /** @param bool $newFirst Whether the tombstone donor precedes the live report */
    #[DataProvider('donorOrders')]
    public function testInheritedCancellationSuppressesLiveReportsAndHoldsNewDemandUntilStopAck(bool $newFirst): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], linked: ['host'], online: ['leader', 'donor', 'host']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $canceled = new PlacementSnapshot('previous', 7, 11, [new PlacementRecord('render', '9', 'host', PlacementState::Stopped)]);
        $old = new PlacementSnapshot('previous', 7, 10, [new PlacementRecord('render', '9', 'host', PlacementState::Started)]);
        $placement->onBecameLeader(1000.0, 8);
        if ($newFirst) {
            $topics->hosted('donor', new HostedAgentsPicture([], $canceled));
        }
        $topics->hosted('host', new HostedAgentsPicture([new PeerPlacedAgentEntry('render', '9')], $old));
        if (!$newFirst) {
            $topics->hosted('donor', new HostedAgentsPicture([], $canceled));
        }
        $mesh->receivePlacementRequest($placement, 'new-asker', new PeerPlacementRequestDTO('render', '9', 8));
        self::assertSame([], $executor->executed);
        $placement->tick(1000.0);
        self::assertSame(PlacementState::Stopped, $placement->registry()->get('render:9')?->state);
        self::assertSame('host', $placement->registry()->get('render:9')?->nodeId);
        self::assertCount(1, array_filter($mesh->sent, static fn(array $sent): bool => $sent[1] instanceof PeerStopAgentDTO));
        self::assertSame([], $executor->executed);
        FakePlacementMesh::status($placement, 'other', PeerAgentStatusDTO::stopped('render', '9'));
        FakePlacementMesh::status($placement, 'host', PeerAgentStatusDTO::failed('render', '9', 'late failure'));
        FakePlacementMesh::status($placement, 'host', PeerAgentStatusDTO::started('render', '9', 1));
        self::assertSame([], $executor->executed);
        FakePlacementMesh::status($placement, 'host', PeerAgentStatusDTO::stopped('render', '9'));
        self::assertSame([['render', '9']], $executor->executed);
        FakePlacementMesh::status($placement, 'host', PeerAgentStatusDTO::stopped('render', '9'));
        self::assertSame('leader', $placement->registry()->get('render:9')?->nodeId);
        $placement->noteAgentStopped('render', '9');
        self::assertNull($placement->registry()->get('render:9'), 'Normal idle stop still forgets the inherited replacement');
    }

    public function testConfirmedTombstoneStaysSuppressedWithoutAHostUntilExplicitDemand(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'donor']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $tombstone = new PlacementRecord('render', '9', null, PlacementState::Stopped);
        $placement->onBecameLeader(1000.0, 8);
        $topics->hosted('donor', new HostedAgentsPicture([], new PlacementSnapshot('previous', 7, 11, [$tombstone])));
        $placement->tick(1000.0);
        $placement->tick(1100.0);
        self::assertEquals($tombstone, $placement->registry()->get('render:9'));
        self::assertSame([], $executor->executed);
        FakePlacementMesh::status($placement, 'host', PeerAgentStatusDTO::started('render', '9', 1));
        self::assertEquals($tombstone, $placement->registry()->get('render:9'));
        self::assertInstanceOf(PeerStopAgentDTO::class, $mesh->sent[0][1]);
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '9', 8));
        self::assertSame([['render', '9']], $executor->executed);
    }

    public function testDonorsOrderByTermThenRevisionAndLogSameTermLeaderConflicts(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'hil446-');
        Logger::setLogFile($log);
        try {
            $placement = new ClusterPlacement('leader', new FakePlacementMesh([], online: ['last']), new FakePlacementExecutor());
            $topics = new PlacementTopicsFixture('leader', $placement);
            $placement->onBecameLeader(1000.0, 9);
            $topics->hosted('donor', new HostedAgentsPicture([], new PlacementSnapshot('ancient', 6, 999, [])));
            $chosen = new PlacementSnapshot('previous', 7, 10, [new PlacementRecord('render', '9', null, PlacementState::Failed, 'chosen')]);
            $topics->hosted('relay', new HostedAgentsPicture([], $chosen));
            $topics->hosted('other', new HostedAgentsPicture([], new PlacementSnapshot('conflict', 7, 999, [])));
            $topics->hosted('other', new HostedAgentsPicture([], new PlacementSnapshot('previous', 7, 9, [])));
            $topics->hosted('last', new HostedAgentsPicture([], new PlacementSnapshot('future', 10, 999, [])));
            self::assertSame($chosen, $placement->placementSnapshot());
            $placement->tick(1000.0);
            self::assertSame($chosen->records, $placement->registry()->all());
            self::assertStringContainsString('Conflicting placement snapshot leaders', file_get_contents($log));
            self::assertSame(['render:9' => 1005.0], new ReflectionProperty($placement, 'retryAt')->getValue($placement));
            $placement->tick(1005.0);
            self::assertStringContainsString("Placement retry: 'render:9' trigger=new_leader", file_get_contents($log));
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
    }

    public function testOnlyTheCurrentHostedSessionCanAdoptAnOrderAndSupplyWorkerProof(): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['host'], online: ['leader', 'host']);
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $placement);
        $id = new PlacementId('old-leader', 7, 11);
        $pending = new PeerPlacedAgentEntry('render', '9', $id, PlacementState::Placing);
        $started = new PeerPlacedAgentEntry('render', '9', $id, PlacementState::Started, workerStarted: true);
        $topics->hosted('host', new HostedAgentsPicture([], null));
        $retired = $topics->retire('host');
        $placement->onBecameLeader(1000.0, 8);
        $mesh->receivePlacementRequest($placement, 'caller', new PeerPlacementRequestDTO('render', '9', 8));

        $retired->receive(new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, 2, new HostedAgentsPicture([$started], null)));
        $placement->tick(1000.1);
        self::assertNull($placement->registry()->get('render:9'));
        self::assertSame([], $mesh->sent);

        $topics->hosted('host', new HostedAgentsPicture([$pending], null));
        $placement->tick(1000.2);
        $record = $placement->registry()->get('render:9');
        self::assertSame(PlacementState::Placing, $record?->state);
        self::assertEquals($id, $record->placementId);
        self::assertFalse($record->workerStarted);
        self::assertSame([], $mesh->sent);

        $topics->hosted('host', new HostedAgentsPicture([$started], null));
        $placement->tick(1000.3);
        self::assertEquals($id, $placement->confirmedWorkerOrder('render:9', 'host'));
        self::assertSame(PlacementState::Started, $placement->registry()->get('render:9')?->state);
    }

    public function testSameTermRestartIssuesAboveAnOrderThatSurvivedOnAnotherNode(): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['host'], online: ['host']);
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $placement);
        $surviving = new PlacementId('leader', 7, PHP_INT_MAX - 10);
        $placement->onBecameLeader(1000.0, 7);
        $topics->hosted('host', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '9', $surviving, PlacementState::Started, workerStarted: true),
        ], null));
        $placement->tick(1000.0);
        $placement->tick(1000.0);
        $live = $placement->placementSnapshot()?->records[0];
        self::assertTrue($surviving->equals($live?->placementId));
        self::assertTrue($live->workerStarted);
        $placement->placeAgentOnNode('render', 'new', 'host');
        $next = $placement->registry()->get('render:new');
        self::assertGreaterThan($surviving->sequence, $next?->placementId?->sequence);
        self::assertFalse($next->workerStarted);
    }

    public function testUnplacedDonorKeepsTheFloorForAReplayHeldOnItsFormerHost(): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['host'], online: ['host']);
        $leader = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $leader);
        $leader->onBecameLeader(1000.0, 7);
        $topics->hosted('host', new HostedAgentsPicture([], null));
        $leader->tick(1000.0);
        new ReflectionProperty(ClusterPlacement::class, 'placementSequence')->setValue($leader, PHP_INT_MAX - 20);
        $leader->placeAgentOnNode('render', '9', 'host');
        $order = $leader->registry()->get('render:9')->placementId;
        $recovery = new PlacementRecovery($order);
        $leader->onAgentStatus('host', PeerAgentStatusDTO::failed('render', '9', 'failed replay', placementId: $order, authorityTerm: 7));
        $mesh->online = [];
        $due = new ReflectionProperty(ClusterPlacement::class, 'retryAt')->getValue($leader)['render:9'];
        $leader->tick($due);
        $leader->tick($due);
        $donor = $leader->placementSnapshot();
        self::assertSame(PlacementState::Unplaced, $donor?->records[0]->state);

        $newMesh = new FakePlacementMesh(['leader' => ['slots=10']], linked: ['host'], online: ['leader', 'host']);
        $restarted = new ClusterPlacement('leader', $newMesh, new FakePlacementExecutor());
        $restartedTopics = new PlacementTopicsFixture('leader', $restarted);
        $restarted->onBecameLeader(1020.0, 7);
        $restartedTopics->hosted('host', new HostedAgentsPicture([], $donor));
        $restarted->tick(1020.0);
        $provisional = $restarted->registry()->get('render:9');
        self::assertFalse($provisional->workerStarted);
        $restarted->noteAgentStarted('render', '9', placementId: $provisional->placementId);
        $restarted->tick(1020.1);
        $restarted->tick(1020.1);
        $view = $restartedTopics->original->snapshot()->picture->view;
        $started = $view->placementSnapshot->records[0];
        self::assertTrue($started->workerStarted);
        self::assertTrue($recovery->precedesRemoteOrder($started->placementId), 'The real new start advances the order known to the source');

        $follower = new ClusterPlacement('host', new FakePlacementMesh([], linked: ['leader']), new FakePlacementExecutor());
        $followerTopics = new PlacementTopicsFixture('host', $follower);
        $this->observeMaster('leader', 7);
        PlacementTopicsFixture::recognize($follower, 'leader', 7);
        $followerTopics->view('leader', $view);
        $follower->tick(1000.0);
        self::assertSame('leader', $follower->startedPlacementRecovery('render:9', $recovery)?->nodeId);
    }

    public function testRestartedSoleMasterPublishesAboveItsOldSameTermRevisionIncludingEmptyState(): void
    {
        $mesh = new FakePlacementMesh([], online: ['slave']);
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $placement);
        $old = new PlacementSnapshot('leader', 7, 900, []);
        $placement->onBecameLeader(1000.0, 7);
        $topics->hosted('slave', new HostedAgentsPicture([], $old));
        $placement->tick(1000.0);
        $first = $placement->placementSnapshot();
        self::assertGreaterThan(900, $first?->revision);
        self::assertSame([], $first?->records);
        self::assertEquals($first, $placement->placementSnapshot(), 'Inspect leaves the version unchanged');
        $version = $topics->original->snapshot()->version;
        $placement->tick(1000.1);
        self::assertSame($version, $topics->original->snapshot()->version, 'Unchanged ticks are silent above the revision floor');
        $placement->stopAgentOnNode('render', '9', null);
        $placement->tick(1000.2);
        self::assertSame($first->revision + 1, $placement->placementSnapshot()?->revision);
        $placement->registry()->forget('render:9');
        $placement->tick(1000.3);
        self::assertSame($first->revision + 2, $placement->placementSnapshot()?->revision);
        $placement->onLostLeadership();
        $mesh->online = ['leader'];
        $placement->onBecameLeader(1001.0, 8);
        $placement->tick(1001.0);
        self::assertSame(8, $placement->placementSnapshot()?->term);
        self::assertLessThan(900, $placement->placementSnapshot()?->revision, 'Revision floors never replace term ordering');
    }

    public function testAnEmptyHostReportConfirmsInheritedCancellationBeforeReleasingHeldNamedDemand(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'host', 'donor']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $snapshot = new PlacementSnapshot('previous', 7, 10, [new PlacementRecord('render', '9', 'host', PlacementState::Stopped)]);
        $placement->onBecameLeader(1000.0, 8);
        $placement->placeAgentOnNode('render', '9', 'leader');
        $topics->hosted('host', new HostedAgentsPicture([], null));
        $topics->hosted('donor', new HostedAgentsPicture([], $snapshot));
        self::assertSame([], $executor->executed, 'The named door also waits after the final report');
        $placement->tick(1000.0);
        self::assertSame([['render', '9']], $executor->executed);
        self::assertSame(PlacementState::Started, $placement->registry()->get('render:9')?->state);
        self::assertSame('leader', $placement->registry()->get('render:9')?->nodeId);
    }

    public function testInheritedStopSurvivesARejoinUntilANewRequest(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], linked: ['host'], online: ['leader', 'host']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $snapshot = new PlacementSnapshot('previous', 7, 10, [new PlacementRecord('render', '9', null, PlacementState::Stopped)]);
        $placement->onBecameLeader(1000.0, 8);
        $topics->hosted('host', new HostedAgentsPicture([new PeerPlacedAgentEntry('render', '9')], $snapshot));
        $placement->tick(1000.0);
        $topics->retire('host');
        $topics->hosted('host', new HostedAgentsPicture([], null));
        $placement->tick(1000.1);
        self::assertSame(PlacementState::Stopped, $placement->registry()->get('render:9')?->state);
        self::assertNull($placement->registry()->get('render:9')?->nodeId);
        $placement->tick(1100.0);
        self::assertSame([], $executor->executed);
        $mesh->receivePlacementRequest($placement, 'asker', new PeerPlacementRequestDTO('render', '9', 8));
        self::assertSame([['render', '9']], $executor->executed);
    }

    #[TestWith([null])]
    #[TestWith(['rebind'])]
    #[TestWith(['failure'])]
    #[TestWith(['replacement'])]
    #[TestWith(['rebind-before-executor'])]
    #[TestWith(['replacement-before-executor'])]
    #[TestWith(['authority-before-executor'])]
    public function testInheritedCancellationRevokesTheNewLeadersOwnHostedInstance(?string $duringPublication): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'donor']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $order = new PlacementId('previous', 7, 1);
        $mesh->receivePlaceRequest($placement, 'previous', new PeerPlaceAgentDTO('render', '9', $order));
        $snapshot = new PlacementSnapshot('previous', 7, 10, [
            new PlacementRecord('render', '9', 'leader', PlacementState::Stopped, placementId: $order),
        ]);
        $executor->holdStopped = true;
        $mesh->holdRtWritesAnswered = true;
        $placement->onBecameLeader(1000.0, 8);
        $topics->hosted('donor', new HostedAgentsPicture([], $snapshot));
        $loop = new EventLoop();
        $failure = new RuntimeException('Imported tombstone notification failed');
        if ($duringPublication === 'failure') {
            $executor->raiseAfterRevoke = new InvalidFormatException('Worker did not confirm the Stop inline');
        }
        $next = new PlacementId('next', 9, 1);
        $replace = static function () use ($placement, $mesh, $next): void {
            $placement->onLostLeadership();
            $mesh->receivePlaceRequest($placement, 'next', new PeerPlaceAgentDTO('render', '9', $next));
        };
        $placement->setHoldWake(static function (?string $id) use (
            $placement, $loop, $failure, $replace, $duringPublication, $order,
        ): void {
            if ($id !== 'render:9' || $placement->registry()->get($id)?->state !== PlacementState::Stopped) {
                return;
            }
            $placement->setHoldWake(null);
            if ($duringPublication === 'rebind') {
                $placement->attachEventLoop($loop);
            } elseif ($duringPublication === 'failure') {
                throw $failure;
            } elseif ($duringPublication === 'replacement') {
                $replace();
            } elseif (in_array($duringPublication, ['rebind-before-executor', 'replacement-before-executor', 'authority-before-executor'], true)) {
                // Deliver recovery at the publication boundary so its cancellation supplies the next synchronous wake.
                new ReflectionProperty($placement, 'placementRecoveries')->setValue($placement, [$id => new PlacementRecovery($order)]);
                $placement->setHoldWake(static function (?string $id) use ($placement, $loop, $replace, $duringPublication): void {
                    if ($id === 'render:9') {
                        $placement->setHoldWake(null);
                        if ($duringPublication === 'rebind-before-executor') {
                            $placement->attachEventLoop($loop);
                        } elseif ($duringPublication === 'authority-before-executor') {
                            $placement->onLostLeadership();
                        } else {
                            $replace();
                        }
                    }
                });
            }
        });
        try {
            try {
                $placement->tick(1000.0);
                self::assertNotSame('failure', $duringPublication);
            } catch (RuntimeException $raised) {
                self::assertSame($failure, $raised);
            }
            if ($duringPublication === 'authority-before-executor') {
                self::assertSame([], $executor->revoked);
                self::assertSame($order, $placement->localPlacementId('render:9'));
                self::assertFalse($placement->hasPendingLocalStop('render:9'));
                return;
            }
            $revokes = [['render', '9']];
            self::assertSame($revokes, $executor->revoked);
            if ($duringPublication === 'replacement' || $duringPublication === 'replacement-before-executor') {
                // The new Place owns its replacement stop. The importer owes no second revoke.
                $executor->releaseStopped();
                $mesh->releaseRtWritesAnswered();
                self::assertSame($next, $placement->localPlacementId('render:9'));
                self::assertSame($revokes, $executor->revoked);
                self::assertFalse($placement->hasPendingLocalStop('render:9'));
                return;
            }
            if ($duringPublication === 'rebind' || $duringPublication === 'rebind-before-executor') {
                self::assertTrue($placement->hasPendingLocalStop('render:9'));
            }
            self::assertSame(PlacementState::Stopped, $placement->registry()->get('render:9')?->state);
            self::assertSame('leader', $placement->registry()->get('render:9')?->nodeId);
            $executor->releaseStopped();
            self::assertSame('leader', $placement->registry()->get('render:9')?->nodeId);
            $mesh->releaseRtWritesAnswered();
            self::assertNull($placement->registry()->get('render:9')?->nodeId);
            self::assertSame([], $placement->placementRefusals());
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    /**
     * @param PlacementState $terminal Prior authority's terminal decision
     * @param PlacementState $reported Host's accepted state under the new query
     * @param bool $sameOrder Whether the host still has the canceled assignment
     * @param bool $idlessDonor Whether the donor's terminal predates any assignment
     */
    #[DataProvider('terminalDonorOrders')]
    public function testTerminalDonorOnlyRevokesTheAssignmentItNames(
        PlacementState $terminal, PlacementState $reported, bool $sameOrder, bool $idlessDonor = false,
    ): void {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10'], 'host' => ['slots=10']], linked: ['host'], online: ['host']);
        $placement = new ClusterPlacement('leader', $mesh, new FakePlacementExecutor());
        $topics = new PlacementTopicsFixture('leader', $placement);
        $old = $idlessDonor ? null : new PlacementId('leader', 7, 1);
        $order = $sameOrder ? $old : new PlacementId('leader', 7, 2);
        $donor = new PlacementSnapshot('leader', 7, 10, [
            new PlacementRecord('render', '9', 'host', $terminal, placementId: $old),
        ]);
        $placement->onBecameLeader(1000.0, 7);
        $topics->hosted('host', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', '9', $order, $reported, $reported === PlacementState::Started),
        ], $donor));
        $placement->tick(1000.0);
        $record = $placement->registry()->get('render:9');
        self::assertSame($order, $record->placementId);
        self::assertSame($sameOrder ? $terminal : $reported, $record->state);
        self::assertSame($sameOrder ? 1 : 0, count(array_filter(array_column($mesh->sent, 1),
            static fn(PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO)));
    }

    public static function terminalDonorOrders(): iterable
    {
        foreach ([PlacementState::Stopped, PlacementState::Refused] as $terminal) {
            foreach ([PlacementState::Placing, PlacementState::Started] as $reported) {
                yield "{$terminal->value} versus {$reported->value}, older order" => [$terminal, $reported, false];
                yield "{$terminal->value} versus {$reported->value}, same order" => [$terminal, $reported, true];
                yield "{$terminal->value} versus {$reported->value}, no donor order" => [$terminal, $reported, false, true];
            }
        }
        yield 'unmanaged cancellation' => [PlacementState::Stopped, PlacementState::Started, true, true];
    }

    public function testHeldNamedDemandCannotLiftANewTruthSourceRefusal(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'donor']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $placement->onBecameLeader(1000.0, 8);
        $placement->placeAgentOnNode('render', '9', 'leader');
        $placement->refusePlacement('render', '9', 'leader');
        $topics->hosted('donor', new HostedAgentsPicture([], null));
        $placement->tick(1000.0);
        self::assertSame([], $executor->executed);
        self::assertSame(PlacementState::Refused, $placement->registry()->get('render:9')?->state);
    }

    public function testSameTermRestartRecoversIntentAndRefusedWithoutTreatingEitherAsAHost(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']], online: ['leader', 'slave']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('leader', $mesh, $executor);
        $topics = new PlacementTopicsFixture('leader', $placement);
        $snapshot = new PlacementSnapshot('leader', 7, 900, [
            new PlacementRecord('render', '9', null, PlacementState::Failed, 'old failure'),
            new PlacementRecord('render', 'refused', 'leader', PlacementState::Refused),
        ]);
        $placement->onBecameLeader(1000.0, 7);
        $topics->hosted('slave', new HostedAgentsPicture([new PeerPlacedAgentEntry('render', 'refused')], $snapshot));
        $placement->tick(1000.0);
        self::assertSame($snapshot->records, $placement->registry()->all());
        self::assertGreaterThan(900, $placement->placementSnapshot()?->revision);
        [$nodeId, $stop] = $mesh->sent[0];
        self::assertSame('slave', $nodeId);
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        self::assertSame('render', $stop->agentType);
        self::assertSame('refused', $stop->agentIndex);
        self::assertSame(7, $stop->authorityTerm);
        $placement->tick(1005.0);
        self::assertSame([['render', '9']], $executor->executed, 'Refused never enters automatic retry, including after restart');
        $placement->onLostLeadership();
        $placement->onBecameLeader(1010.0, 8);
        $topics->hosted('slave', new HostedAgentsPicture([], null));
        $placement->tick(1010.0);
        self::assertNull($placement->registry()->get('render:refused'), 'Only the new term releases the old refusal');
    }

    /**
     * @param ScriptedPeerNetwork $network Transport with real exact sessions and no sockets
     * @param ClusterPlacement $placement Placement using the same binding as the protocol cutover
     * @return PeerPlacementTopic Registered publisher of the complete original
     */
    private function activateHostedPlacement(ScriptedPeerNetwork $network, ClusterPlacement $placement): PeerPlacementTopic
    {
        foreach (['leader', 'p', 'q'] as $node) {
            $network->addNode($node);
        }
        $network->server('leader')->registerHostedAgentsTopic($placement);
        $view = $network->server('leader')->registerPlacementViewTopic($placement);
        $network->link('p', 'leader');
        $network->run();
        return $view;
    }

    /**
     * @param ScriptedPeerNetwork $network Transport containing the snapshot source
     * @param string $nodeId Author of the live picture
     * @param int $version Complete version sent on this session
     * @param list<PeerPlacedAgentEntry> $entries Facts known by its author now
     * @param ?PlacementSnapshot $recovery Earlier confirmed registry
     */
    private function hostedPicture(
        ScriptedPeerNetwork $network, string $nodeId, int $version, array $entries = [], ?PlacementSnapshot $recovery = null,
    ): void {
        $this->sendHostedFrame($network, $nodeId,
            new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, $version, new HostedAgentsPicture($entries, $recovery)));
    }

    /**
     * @param ScriptedPeerNetwork $network Transport containing the exact source
     * @param string $nodeId Source publishing the version
     * @param PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame Placement topic version arriving on the existing session
     */
    private function sendHostedFrame(ScriptedPeerNetwork $network, string $nodeId, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame): void
    {
        self::assertTrue($network->within($nodeId, fn () => $network->server($nodeId)->sendToNode('leader', $frame)));
        $network->run();
    }

    /**
     * @param ScriptedPeerNetwork $network Transport with a connected source
     * @param string $node Owner of the session
     * @param string $peer Other side of the session
     * @return PeerNodeSession Exact current session
     */
    private function topicSession(ScriptedPeerNetwork $network, string $node, string $peer): PeerNodeSession
    {
        $server = $network->server($node);
        return new ReflectionProperty($server, 'sessions')->getValue($server)[$peer];
    }

    /**
     * @param string $leader Leader that stamped the complete version
     * @param int $term Consensus term
     * @param int $revision Registry version
     * @param list<PlacementRecord> $records Full tracked intent
     * @return PlacementView Complete version with its live address projection
     */
    private function view(string $leader, int $term, int $revision, array $records = []): PlacementView
    {
        $agents = [];
        foreach ($records as $record) {
            if ($record->nodeId !== null && $record->state->hostsAgent()) {
                $agents[$record->nodeId][] = new PeerPlacedAgentEntry($record->agentType, $record->agentIndex,
                    $record->placementId, $record->state, $record->workerStarted);
            }
        }
        return new PlacementView($leader, $agents, new PlacementSnapshot($leader, $term, $revision, $records));
    }

    /**
     * @param ?string $leader Known consensus leader
     * @param int $term Known consensus term
     * @return SnapshotTestLeadership Mutable consensus knowledge
     */
    private function masterAuthority(?string $leader, int $term): SnapshotTestLeadership
    {
        $authority = new SnapshotTestLeadership($leader, $term);
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership($authority);

        return $authority;
    }
}

/** Master consensus knowledge advanced independently of arriving placement frames. */
final class SnapshotTestLeadership implements Leadership, ConsensusInspection
{
    /**
     * @param ?string $leader Known leader
     * @param int $currentTerm Known term
     */
    public function __construct(public ?string $leader, public int $currentTerm)
    {
    }

    /** @return bool This fixture follows */
    public function amLeader(): bool
    {
        return false;
    }

    /** @return ?string Current known leader */
    public function leaderId(): ?string
    {
        return $this->leader;
    }

    /** @return bool A known leader has a ready browser entrance */
    public function leaderWebSocketOpen(): bool
    {
        return $this->leader !== null;
    }

    /** @return bool A known leader implies a quorum in this fixture */
    public function hasQuorum(): bool
    {
        return $this->leader !== null;
    }

    /** @return int Current known term */
    public function term(): int
    {
        return $this->currentTerm;
    }

    /** @return ConsensusRole Follower role */
    public function consensusRole(): ConsensusRole
    {
        return ConsensusRole::Follower;
    }

    /** @return int Visible master count */
    public function onlineMasterCount(): int
    {
        return 3;
    }

    /** @return int Static master count */
    public function masterSetSize(): int
    {
        return 3;
    }

    /** @return int Majority size */
    public function quorumSize(): int
    {
        return 2;
    }
}
