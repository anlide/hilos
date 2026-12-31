<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Closure;
use Generator;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\RtClaimRefusalVersion;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Cluster\Peer\Topic\RtClaimsChange;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Cluster\RtClaimSink;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\AgentRestartDoor;
use Hilos\Core\Daemon\AgentRestarts;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalDispatchPhase;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Socket\Command\CommandReplyOrigins;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestManager;
use Hilos\TruthSource\RtClusterClaimRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionGenerator;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use WeakReference;

require_once dirname(__DIR__, 2) . '/DaemonManagerRtSyncPeerTest.php';

/** Complete ownership pictures across publication, writer replacement and leadership. */
final class PeerRtClaimsTopicTest extends TestCase
{
    private ScriptedPeerNetwork $network;
    private ?DaemonManagerRtSyncPeerTestManager $manager = null;
    private ?EventLoop $loop = null;
    private ?DaemonManagerRtSyncPeerTestManager $restartForwarder = null;
    /** @var array<string, list<PeerRequestOutcome>> Outcomes consumed on the restart sender */
    private array $restartOutcomes = [];
    private int $requestNowMs = 1000;
    private string $managerNode = 'b';
    private int $term = 0;

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        foreach (['a', 'b', 'c'] as $node) {
            $this->network->addNode($node, router: new SignalRouter(), requestNowMs: fn (): int => $this->requestNowMs);
        }
    }

    protected function tearDown(): void
    {
        if ($this->manager !== null && $this->loop !== null) {
            $this->network->within($this->managerNode, function (): void {
                new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($this->manager);
                new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->manager);
                $this->loop->close();
            });
        }
        $this->network->close();
    }

    public function testTheFirstKnownPictureCanBeEmptyAndTheLastClaimCanBeWithdrawn(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame([], $this->publications($pipe));

        $this->announce('a', []);
        $this->network->run();
        $snapshots = array_values(array_filter(array_map(PeerFreezeWireFixture::frame(...), $pipe->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO));
        self::assertSame(
            [PeerTopicName::Membership, PeerTopicName::Freeze, PeerTopicName::SourceInterest, PeerTopicName::RtClaims],
            array_column($snapshots, 'topic'),
        );
        self::assertSame(DeliveryClass::State, $snapshots[3]->frameDelivery()->deliveryClass);
        self::assertSame(PeerLane::Control, $snapshots[3]->frameDelivery()->lane);
        self::assertTrue($snapshots[3]->frameDelivery()->carriesAfter());

        $claim = new PeerRtClaimEntry('owner', 'owner', null, ['rows']);
        $this->announce('a', [$claim]);
        $this->announce('a', []);
        $this->network->run();
        self::assertEquals([
            new PeerTopicSnapshotDTO(PeerTopicName::RtClaims, 1, new RtClaimsPicture([])),
            new PeerTopicChangeDTO(PeerTopicName::RtClaims, 2, new RtClaimsChange([$claim])),
            new PeerTopicChangeDTO(PeerTopicName::RtClaims, 3, new RtClaimsChange([])),
        ], $this->publications($pipe));
    }

    public function testIncomingClaimsPublishTheIndexWithEachAcceptedPicture(): void
    {
        $this->attachJudge();
        $this->network->link('a', 'b');
        $this->network->run();
        $this->drainJudge();
        $server = $this->network->server('b');
        [$session] = $server->rtSnapshotSessions();
        $observed = [];
        $sink = $this->createStub(RtClaimSink::class);
        $sink->method('applyRemoteRtClaims')->willReturnCallback(static function () use ($server, $session, &$observed): void {
            $observed[] = $server->freshRtClaimPicture($session);
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtClaimSink($sink));
        $partial = array_map(static fn (int $number): string => 'partial-' . $number, range(1, 512));
        $this->announce('a', [new PeerRtClaimEntry('owner', 'owner', null, ['rows', ...$partial], $partial)]);
        $this->announce('a', [new PeerRtClaimEntry('owner', 'owner', null, ['labels'])]);
        $this->network->run();
        self::assertNull($server->freshRtClaimPicture($session));
        $this->advanceRefusalEffect();
        self::assertNull($server->freshRtClaimPicture($session));
        self::assertSame([], $observed);

        for ($batch = 0; $batch < 8 && count($observed) < 2; ++$batch) {
            $this->drainJudge();
        }
        self::assertSame([['rows' => true], ['labels' => true]], array_column($observed, 'repairCollections'));
        self::assertSame($observed[1], $server->freshRtClaimPicture($session));
    }

    public function testTheMissingChangeAndTheChangeWithoutAWriterReplayInOrder(): void
    {
        $accepted = [];
        $sink = $this->createStub(RtClaimSink::class);
        $sink->method('applyRemoteRtClaims')->willReturnCallback(
            static function (string $node, array $claims, ?SignalDispatch $origin, Closure $fresh) use (&$accepted): void {
                $accepted[] = [$claims, $fresh];
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtClaimSink($sink));
        $original = new PeerRtClaimEntry('original', 'owner', 'old', ['rows']);
        $inFlight = new PeerRtClaimEntry('in-flight', 'owner', 'next', ['rows']);
        $this->announce('a', [$original]);
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $id = $this->network->server('b')->sessionClaimFor('a')->id;

        $first->hold('a');
        $this->announce('a', [$inFlight]);
        $this->network->run();
        $first->cut();
        $this->network->run();
        $this->announce('a', []);
        self::assertEquals([[$original]], array_column($accepted, 0));

        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($id, $this->network->server('b')->sessionClaimFor('a')->id);
        self::assertEquals([
            new PeerTopicChangeDTO(PeerTopicName::RtClaims, 2, new RtClaimsChange([$inFlight])),
            new PeerTopicChangeDTO(PeerTopicName::RtClaims, 3, new RtClaimsChange([])),
        ], $this->publications($resumed));
        self::assertEquals([[$original], [$inFlight], []], array_column($accepted, 0));
        foreach ($accepted as [, $fresh]) {
            self::assertTrue($fresh(), 'A later version does not withdraw already accepted work');
        }

        $resumed->cut();
        $this->network->run();
        $this->network->outlast('b', 'a');
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($id, $this->network->server('b')->sessionClaimFor('a')->id);
        self::assertEquals([new PeerTopicSnapshotDTO(PeerTopicName::RtClaims, 3, new RtClaimsPicture([]))], $this->publications($fresh));
        self::assertFalse($accepted[2][1]());
        self::assertTrue($accepted[3][1]());
    }

    public function testElectionStartsWithLocalClaimsThenWithFreshPicturesInArrivalOrder(): void
    {
        $manager = $this->attachJudge();
        $this->network->within('b', static fn () => $manager->noteOwnAgent('local', ['local-rows']));
        $this->announce('c', [new PeerRtClaimEntry('c-owner', 'owner', 'c', ['peer-rows'])]);
        $this->announce('a', [new PeerRtClaimEntry('a-owner', 'owner', 'a', ['local-rows', 'peer-rows'])]);
        $this->network->link('c', 'b');
        $this->network->run();
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame([], $this->holdings());
        $release = $this->holdEffects();

        $this->elect();
        $this->announce('c', []);
        $this->network->run();
        $release();
        $this->drainJudge();

        self::assertSame(['b'], array_keys($this->holdings()),
            'The later release waits until the election has judged C against the local and previously accepted pictures');
        self::assertSame(2, $this->network->within('b', $manager->inspectRtReplicas(...))[ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS]);
    }

    public function testAnUnchangedScopeKeepsItsVersionButADifferentAgentReplacesThePicture(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $manager = $this->network->within('a', static fn (): DaemonManagerRtSyncPeerTestManager => new DaemonManagerRtSyncPeerTestManager());
        $server = $this->network->server('a');
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($manager, [$server]);
        $publish = new ReflectionMethod(DaemonManager::class, 'sendRtClaims');
        $this->network->within('a', static function () use ($manager, $server, $publish): void {
            $manager->noteOwnAgent('first', ['rows']);
            $publish->invoke($manager, $server);
            $manager->noteOwnAgent('first', ['rows']);
            $publish->invoke($manager, $server);
            $manager->noteOwnAgent('first', []);
            $manager->noteOwnAgent('second', ['rows']);
            $publish->invoke($manager, $server);
        });
        $this->network->run();

        self::assertEquals([
            new PeerTopicSnapshotDTO(PeerTopicName::RtClaims, 1, new RtClaimsPicture([new PeerRtClaimEntry('first', 'first', null, ['rows'])])),
            new PeerTopicChangeDTO(PeerTopicName::RtClaims, 2, new RtClaimsChange([new PeerRtClaimEntry('second', 'second', null, ['rows'])])),
        ], $this->publications($pipe));
    }

    public function testAGapWithdrawsJudgingRightsAndInvalidatesAlreadyQueuedWork(): void
    {
        $manager = $this->attachJudge();
        $this->elect();
        $this->announce('a', [new PeerRtClaimEntry('a-owner', 'owner', 'a', ['rows'])]);
        $this->network->link('a', 'b');
        $this->network->link('c', 'b');
        $this->network->run();
        $this->drainJudge();
        self::assertSame(['a'], array_keys($this->holdings()));

        $release = $this->holdEffects();
        $this->announce('a', [new PeerRtClaimEntry('a-owner', 'owner', 'a', ['rows', 'extra'])]);
        $this->network->run();
        // One topic version was missed while the numbered session itself remained consecutive.
        $this->network->within('a', function (): void {
            $writer = $this->network->server('a')->activeLinkSnapshot()['b'];
            $gap = new PeerTopicChangeDTO(PeerTopicName::RtClaims, 4, new RtClaimsChange([]));
            self::assertSame(PeerSendAdmission::Accepted, $writer->sendPackedFrame($gap, $gap->toJson()));
        });
        $this->network->run();
        self::assertSame([], $this->holdings(), 'The existing contribution is removed immediately on a topic gap');

        $this->announce('c', [new PeerRtClaimEntry('c-owner', 'owner', 'c', ['rows'])]);
        $this->network->run();
        $release();
        $this->drainJudge();
        self::assertSame(['c'], array_keys($this->holdings()));
        self::assertSame(0, $this->network->within('b', $manager->inspectRtReplicas(...))[ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS]);
    }

    public function testAnAddressedRefusalSurvivesTheCutAndAFreshSessionOfTheSameProcess(): void
    {
        $this->attachJudge();
        $received = [];
        $this->recordRefusalsOn('a', $received);
        $holder = $this->network->link('c', 'b');
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $this->elect();
        $firstId = $this->network->server('b')->sessionClaimFor('a')->id;
        $incumbent = new PeerRtClaimEntry('holder', 'holder', null, ['rows']);
        $challenger = new PeerRtClaimEntry('loser', 'loser', null, ['rows']);
        $this->announce('c', [$incumbent]);
        $this->network->run();
        $this->drainJudge();

        $first->hold('b');
        $this->announce('a', [$challenger]);
        $this->network->run();
        $this->drainJudge();
        $this->network->run();
        self::assertSame([], $received);
        $first->cut();
        $this->network->run();

        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($firstId, $this->network->server('b')->sessionClaimFor('a')->id);
        $refusal = new RtClaimRefusal('rows', [], 'loser', null, 'loser', 'c', 'holder', $this->term);
        self::assertEquals([$refusal], $received);
        self::assertEquals([new PeerTopicChangeDTO(PeerTopicName::RtClaimRefusals, 2, new RtClaimRefusalsChange([$refusal]))],
            $this->refusalFrames($resumed));
        self::assertEquals([new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 1, new RtClaimRefusalsPicture([]))],
            $this->refusalFrames($holder), 'The holder never receives the losing node’s refusal');

        $resumed->cut();
        $this->network->run();
        $this->network->outlast('b', 'a');
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        $this->drainJudge();
        self::assertNotSame($firstId, $this->network->server('b')->sessionClaimFor('a')->id);
        self::assertEquals([new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 2, new RtClaimRefusalsPicture([$refusal]))],
            $this->refusalFrames($fresh));
        self::assertEquals([$refusal], $received, 'A fresh session of the same process does not apply the refusal again');

        $this->network->restart('a');
        $restarted = [];
        $this->recordRefusalsOn('a', $restarted);
        $newProcess = $this->network->link('a', 'b');
        $this->network->run();
        self::assertEquals([new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 1, new RtClaimRefusalsPicture([]))],
            $this->refusalFrames($newProcess));
        self::assertSame([], $restarted);

        $this->announce('a', [$challenger]);
        $this->network->run();
        $this->drainJudge();
        $this->network->run();
        self::assertEquals([$refusal], $restarted, 'The new start can lose on its own report');

        // A gap withdraws the holder’s contribution. The old loser does not become an incumbent.
        $this->network->within('c', function (): void {
            $writer = $this->network->server('c')->activeLinkSnapshot()['b'];
            $gap = new PeerTopicChangeDTO(PeerTopicName::RtClaims, 3, new RtClaimsChange([]));
            self::assertSame(PeerSendAdmission::Accepted, $writer->sendPackedFrame($gap, $gap->toJson()));
        });
        $this->network->run();
        self::assertSame([], $this->holdings());
        self::assertEquals(new PeerTopicChangeDTO(PeerTopicName::RtClaimRefusals, 3, new RtClaimRefusalsChange([])),
            $this->refusalFrames($newProcess)[2]);

        $holder->cut();
        $this->network->run();
        $this->network->outlast('b', 'c');
        $this->network->link('c', 'b');
        $this->network->run();
        $this->drainJudge();
        $this->network->run();
        self::assertEquals([$refusal, $refusal], $restarted, 'The returning holding raises a new decision against the still-fresh claim');

        $this->elect();
        $this->drainJudge();
        // These are delayed facts from the previous term, already superseded by membership.
        $this->network->within('b', function () use ($refusal): void {
            $writer = $this->network->server('b')->activeLinkSnapshot()['a'];
            $old = new PeerTopicChangeDTO(PeerTopicName::RtClaimRefusals, 6, new RtClaimRefusalsChange([$refusal]));
            self::assertSame(PeerSendAdmission::Accepted, $writer->sendPackedFrame($old, $old->toJson()));
        });
        $this->network->run();
        self::assertEquals([$refusal, $refusal], $restarted);
    }

    #[TestWith(['async'])]
    #[TestWith(['sync'])]
    #[TestWith(['failure'])]
    public function testTheFollowerAppliesItsRefusalBeforeTheStopWhenConsensusCatchesUp(string $completion): void
    {
        $events = [];
        $finishStop = null;
        $leaderKnown = false;
        $server = $this->network->server('a');
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('revokePlacement')->willReturnCallback(static function (
            string $type, ?string $index, Closure $stopped,
        ) use (&$events, &$finishStop, $completion): void {
            $events[] = 'stop';
            if ($completion === 'async') {
                $finishStop = $stopped;
                return;
            }
            $stopped();
            if ($completion === 'failure') {
                throw new EventLoopException('Could not arm the remaining restart deadline');
            }
        });
        $placement = new ClusterPlacement('a', $server, $executor);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($server, $placement);
        $leadership = $this->createStubForIntersectionOfInterfaces([Leadership::class, ConsensusInspection::class]);
        $leadership->method('leaderId')->willReturnCallback(static function () use (&$leaderKnown): ?string {
            return $leaderKnown ? 'b' : null;
        });
        $leadership->method('term')->willReturn(1);
        $sink = $this->createStub(RtClaimSink::class);
        $sink->method('applyRtClaimRefusal')->willReturnCallback(static function (RtClaimRefusal $refusal) use (&$events): void {
            $events[] = ['refusal', $refusal->agentType];
        });
        $restart = new PeerAgentRestartDTO('restart', 'b', HilosAgentType::HILOS_ANALYTICS_JOURNAL, null, 'a', false);
        $door = $this->createMock(AgentRestartDoor::class);
        $door->expects(self::once())->method('requestPeerAgentRestart')->with($restart)->willReturnCallback(
            static function () use (&$events): void {
                $events[] = 'restart';
            },
        );
        new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($server, $door);
        $this->network->within('a', static function () use ($sink, $leadership): void {
            Hilos::$cluster->registerRtClaimSink($sink);
            Hilos::$cluster->registerLeadership($leadership);
        });
        $this->network->link('a', 'b');
        $this->network->run();

        $leader = $this->network->server('b');
        $outcomes = [];
        $stop = new PeerStopAgentDTO('loser', null, 1, 'stop');
        $this->network->within('b', static function () use ($leader, $stop, $restart, &$outcomes): void {
            $leader->publishLeadership(1, true);
            $leader->publishRtClaimRefusals('a', [
                new RtClaimRefusal('rows', [], 'loser', null, 'loser', 'c', 'holder', 1),
                new RtClaimRefusal('entries', [], $restart->agentType, null, $restart->agentType, 'c', 'holder', 1),
            ]);
            $leader->request('a', $stop, static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            });
            $leader->request('a', $restart, static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            });
        });
        $this->network->run();
        self::assertSame([], $events);
        self::assertSame([], $outcomes);

        $leaderKnown = true;
        $this->network->within('b', static fn () => $leader->sendToNode('a', new PeerHeartbeatDTO(1, 'b', true)));
        $this->network->run();
        self::assertSame([['refusal', 'loser'], ['refusal', $restart->agentType], 'stop', 'restart'], $events);
        $stopped = new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus());
        $restarted = new PeerRequestOutcome(DeliveryOutcome::Done);
        if ($completion !== 'async') {
            $stopOutcome = $completion === 'failure'
                ? new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed) : $stopped;
            self::assertEquals([$stopOutcome, $restarted], $outcomes);
            return;
        }
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $outcomes, 'Restart has handed off and Stop still awaits its executor');
        $this->network->within('a', $finishStop);
        $this->network->run();
        self::assertEquals([$restarted, $stopped], $outcomes);
    }

    public function testLeavingSettlesTheOldCallerAndTheWinningWriterRestoresTheAcceptedRefusal(): void
    {
        $applied = [];
        $this->attachRestartFollower($applied);
        $first = $this->network->link('b', 'a');
        $this->network->run();
        $follower = $this->network->server('a');
        $sessionId = $follower->sessionClaimFor('b')->id;
        $refusal = $this->publishRestartRefusal();
        $this->sendRestart('before-leave');
        $this->network->run();
        self::assertSame([], $applied);
        self::assertSame([], $this->restartReplies($first));

        $this->network->within('b', fn () => $this->network->server('b')->prepareShutdown());
        $this->network->run();
        $this->drainRestarts();
        self::assertSame([], $this->restartReplies($first));
        $this->assertRestartOutcome('before-leave', DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        self::assertSame([], $applied);
        self::assertSame([], $this->manager->workerServer->frameTypes());

        $resumed = $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame($sessionId, $follower->sessionClaimFor('b')->id);
        self::assertTrue($first->isCut());
        self::assertSame([], $this->refusalFrames($resumed));

        $this->sendRestart('after-return');
        $this->network->run();
        $this->drainRestarts();
        self::assertSame([], $this->restartReplies($resumed));
        $this->heartbeatFromLeader();
        $this->drainRestarts();
        self::assertEquals([$refusal], $applied);
        $replies = $this->restartReplies($resumed);
        self::assertSame(['after-return'], array_column($replies, 'correlationId'));

        $this->heartbeatFromLeader();
        $this->drainRestarts();
        self::assertEquals([$refusal], $applied);
    }

    #[TestWith([false], 'deadline registration fails')]
    #[TestWith([true], 'deadline reached during the hold')]
    public function testAHeldRestartReportsItsAdmissionFailureOnTheRequest(bool $expired): void
    {
        $applied = [];
        $this->attachRestartFollower($applied);
        $door = $this->createMock(AgentRestartDoor::class);
        $door->expects($expired ? self::never() : self::once())->method('requestPeerAgentRestart')
            ->willThrowException(new EventLoopException('Could not register the command deadline'));
        new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($this->network->server('a'), $door);
        $publisher = $this->network->link('b', 'a');
        $origin = $this->network->link('c', 'a');
        $this->network->run();
        $refusal = $this->publishRestartRefusal();
        $this->sendRestart('held', 'c');
        $this->network->run();
        $this->drainRestarts();
        self::assertSame([], $applied);
        self::assertSame([], $this->restartOutcomes);
        self::assertSame([], $this->restartOutcomeFrames($publisher));

        if ($expired) {
            $this->requestNowMs += PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
        }
        $this->heartbeatFromLeader();
        $this->drainRestarts();
        $outcome = $expired ? DeliveryOutcome::Expired : DeliveryOutcome::Refused;
        $reason = $expired ? null : DeliveryRefusalReason::HandlerFailed;
        $this->assertRestartOutcome('held', $outcome, $reason);
        self::assertEquals([new PeerRequestOutcomeDTO(1, $outcome, $reason)], $this->restartOutcomeFrames($publisher));
        self::assertEquals([$refusal], $applied);
        self::assertSame([], $this->restartReplies($origin));
        self::assertSame([], $this->manager->workerServer->frameTypes());
    }

    public function testAWithdrawalAcceptedBeforeLeavingAlsoAppliesToTheReturningWriter(): void
    {
        $applied = [];
        $appliedBeforeStop = [];
        $executor = $this->createMock(PlacementExecutor::class);
        $executor->expects(self::once())->method('revokePlacement')->willReturnCallback(static function () use (
            &$applied, &$appliedBeforeStop,
        ): void {
            $appliedBeforeStop = $applied;
        });
        $this->attachRestartFollower($applied, $executor);
        $first = $this->network->link('b', 'a');
        $this->network->run();
        $follower = $this->network->server('a');
        $sessionId = $follower->sessionClaimFor('b')->id;
        $refusal = $this->publishRestartRefusal();
        $this->network->run();
        $this->drainRestarts();

        $ids = [];
        foreach (range(1, 8) as $index) {
            $ids[] = $id = 'before-leave-' . $index;
            $this->sendRestart($id);
        }
        $this->heartbeatFromLeader();
        for ($step = 0; $step < 16 && $applied === []; $step++) {
            $this->advanceRefusalEffect();
        }
        self::assertEquals([$refusal], $applied);
        $held = $follower->activeLinkSnapshot()['b']->nodeSession();
        $pending = new ReflectionProperty(PeerServer::class, 'pendingRtClaimRefusals')->getValue($follower)[$held];
        $remaining = count($pending->orders);
        self::assertGreaterThan(0, $remaining);

        $this->network->within('b', function () use ($refusal): void {
            $leader = $this->network->server('b');
            $leader->publishRtClaimRefusals('a', []);
            $leader->publishRtClaimRefusals('a', [$refusal]);
            $leader->prepareShutdown();
        });
        $this->network->run();
        self::assertEquals([$refusal], $applied, 'The withdrawal and republication are still queued at leave');
        $resumed = $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame($sessionId, $follower->sessionClaimFor('b')->id);
        self::assertSame([], $this->refusalFrames($resumed));

        $this->sendRestart('after-return');
        $this->network->within('b', function () use ($refusal): void {
            $stop = new PeerStopAgentDTO($refusal->agentType, null, 1, 'stop-after-return');
            $this->network->server('b')->request('a', $stop, static function (): void {});
        });
        $this->heartbeatFromLeader();
        $this->drainRestarts();
        $replies = [...$this->restartReplies($first), ...$this->restartReplies($resumed)];
        self::assertSame([...array_slice($ids, 0, count($ids) - $remaining), 'after-return'], array_column($replies, 'correlationId'));
        foreach (array_slice($ids, -$remaining) as $id) {
            $this->assertRestartOutcome($id, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        }
        $this->assertRestartOutcome('after-return', DeliveryOutcome::Done);
        self::assertEquals([$refusal, $refusal], $applied);
        self::assertEquals([$refusal, $refusal], $appliedBeforeStop);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReleasedInPlaceRestartRepliesToTheOriginalSession(bool $originRestarts): void
    {
        $applied = [];
        $this->attachRestartFollower($applied);
        $publisher = $this->network->link('b', 'a');
        $first = $this->network->link('c', 'a');
        $this->network->run();
        $follower = $this->network->server('a');
        $originId = $follower->sessionClaimFor('c')->id;
        $publisherId = $follower->sessionClaimFor('b')->id;
        $refusal = $this->publishRestartRefusal();
        $this->sendRestart('policy-restart', 'c', inPlace: true);
        $this->network->run();
        $this->drainRestarts();
        self::assertSame([], $this->restartReplies($first));

        $publisher->cut();
        $this->network->run();
        $resumed = $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame($publisherId, $follower->sessionClaimFor('b')->id);
        self::assertSame([], $this->restartOutcomes);

        if ($originRestarts) {
            $this->network->restart('c');
            $this->network->run();
        }
        $replacement = $this->network->link('c', 'a');
        $this->network->run();
        if ($originRestarts) {
            self::assertNotSame($originId, $follower->sessionClaimFor('c')->id);
        } else {
            self::assertSame($originId, $follower->sessionClaimFor('c')->id);
        }

        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $appClass->setValue(null, PeerRtClaimsRestartApp::class);
        try {
            $this->heartbeatFromLeader();
            $this->drainRestarts();
            $this->network->within('c', function (): void {
                $restart = new PeerAgentRestartDTO('independent', 'c', 'replica', null, 'a', false);
                $this->network->server('c')->request('a', $restart, static function (): void {});
            });
            $this->network->run();
            $this->drainRestarts();
        } finally {
            $appClass->setValue(null, $previousApp);
        }
        self::assertEquals([$refusal], $applied);
        $this->assertRestartOutcome('policy-restart', DeliveryOutcome::Done);
        self::assertSame([], $this->restartOutcomeFrames($publisher));
        self::assertEquals([new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done)], $this->restartOutcomeFrames($resumed));
        self::assertSame([], $this->restartReplies($first));
        $replies = $this->restartReplies($replacement);
        self::assertSame($originRestarts ? ['independent'] : ['policy-restart', 'independent'], array_column($replies, 'correlationId'));
        if (!$originRestarts) {
            self::assertStringContainsString('is not running on node a', $replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
        }
        self::assertSame('Agent replica is not running on node a', end($replies)->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testTheReturningWriterDoesNotRepeatAnAlreadyAppliedDecision(): void
    {
        $applied = [];
        $this->attachRestartFollower($applied);
        $this->network->link('b', 'a');
        $this->network->run();
        $follower = $this->network->server('a');
        $sessionId = $follower->sessionClaimFor('b')->id;
        $refusal = $this->publishRestartRefusal();
        $this->heartbeatFromLeader();
        $this->drainRestarts();
        self::assertEquals([$refusal], $applied);

        $this->network->within('b', fn () => $this->network->server('b')->prepareShutdown());
        $this->network->run();
        $resumed = $this->network->link('b', 'a');
        $this->network->run();
        $this->heartbeatFromLeader();
        $this->drainRestarts();
        self::assertSame($sessionId, $follower->sessionClaimFor('b')->id);
        self::assertSame([], $this->refusalFrames($resumed));
        self::assertEquals([$refusal], $applied);
    }

    public function testAHandshakeTermFloorLetsAnOrdinaryRestartPassADelayedOlderRefusal(): void
    {
        $applied = [];
        $this->attachRestartFollower($applied);
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $this->publishRestartRefusal();
        $this->sendRestart('before-floor');
        $this->network->run();
        $this->drainRestarts();
        self::assertSame([], $this->restartReplies($first));

        $writer = $this->network->server('b')->activeLinkSnapshot()['a'];
        $first->hold('b');
        $this->network->within('b', static function () use ($writer): void {
            $writer->nodeSession()->rtSyncStream()->send(new RtSyncCreatedSignalData('rows', 'row', ['id' => 'row']), 'b');
        });
        $this->publishRestartRefusal(holder: 'next-holder');
        $this->sendRestart('after-floor');

        $this->network->within('c', function (): void {
            $this->installCoordinator('c', savedTerm: 1)->noteTermSeen(2, 'c');
        });
        $this->network->link('c', 'a');
        $this->network->run();
        self::assertSame(2, $this->network->server('a')->localKnownTerm());
        $this->drainRestarts();
        $first->release('b');
        $this->network->run();
        $this->drainRestarts();
        $replies = $this->restartReplies($first);
        self::assertSame(['after-floor'], array_column($replies, 'correlationId'));
        $this->assertRestartOutcome('before-floor', DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        $this->assertRestartOutcome('after-floor', DeliveryOutcome::Done);
        self::assertSame([], $applied);

        $refusal = $this->publishRestartRefusal(term: 2);
        $this->sendRestart('current-term');
        $this->network->run();
        $this->drainRestarts();
        self::assertEquals($replies, $this->restartReplies($first));
        $this->heartbeatFromLeader(2);
        $this->drainRestarts();
        self::assertEquals([$refusal], $applied);
        self::assertSame(['after-floor', 'current-term'], array_column($this->restartReplies($first), 'correlationId'));
        $this->assertRestartOutcome('current-term', DeliveryOutcome::Done);
    }

    public function testARefusalWithdrawalClosesOnlyTheRemainingRestartsInOrder(): void
    {
        $applied = [];
        $this->attachRestartFollower($applied);
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $refusal = $this->publishRestartRefusal();
        $this->network->run();
        $this->drainRestarts();
        $ids = [];
        foreach (range(1, 70) as $index) {
            $ids[] = $id = 'restart-' . $index;
            $this->sendRestart($id);
        }
        $this->network->run();
        $this->heartbeatFromLeader();
        self::assertSame([], $applied, 'Heartbeat schedules the accepted list and its dependent orders');

        $this->network->within('a', fn () => $this->manager->dispatch());
        $follower = $this->network->server('a');
        $held = $follower->activeLinkSnapshot()['b']->nodeSession();
        $pending = new ReflectionProperty(PeerServer::class, 'pendingRtClaimRefusals')->getValue($follower)[$held];
        $remaining = count($pending->orders);
        self::assertGreaterThan(0, $remaining);
        self::assertLessThan(count($ids), $remaining);
        self::assertEquals([$refusal], $applied);

        $this->sendRestart('later');
        $this->network->run();
        self::assertCount($remaining + 1, $pending->orders, 'The later order stays behind the retained prefix');
        $prefix = count($ids) - $remaining;
        $ids[] = 'later';

        $sourceObserved = [];
        $this->network->within('a', function () use (&$applied, &$sourceObserved): void {
            SignalDispatcherFixture::queue($this->manager, static function () use (&$applied, &$sourceObserved): Generator {
                $sourceObserved = $applied;
                yield;
            });
        });
        $this->network->within('b', function () use ($refusal): void {
            $leader = $this->network->server('b');
            $leader->publishRtClaimRefusals('a', []);
            $leader->publishRtClaimRefusals('a', [$refusal]);
        });
        $this->sendRestart('after-replacement');
        $this->network->run();
        $this->drainRestarts();
        $replies = $this->restartReplies($first);
        self::assertEquals([$refusal], $sourceObserved, 'The source sees only the earlier decision');
        self::assertSame([...array_slice($ids, 0, $prefix), 'after-replacement'], array_column($replies, 'correlationId'));
        foreach (array_slice($ids, 0, $prefix) as $id) {
            $this->assertRestartOutcome($id, DeliveryOutcome::Done);
        }
        foreach (array_slice($ids, $prefix) as $id) {
            $this->assertRestartOutcome($id, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        }
        self::assertSame([...$ids, 'after-replacement'], array_keys($this->restartOutcomes));
        $this->assertRestartOutcome('after-replacement', DeliveryOutcome::Done);
        self::assertEquals([$refusal, $refusal], $applied);
    }

    public function testRefusalPicturesPrepareAndReleaseInPortionsAfterThePublisherLeaves(): void
    {
        $applied = [];
        $this->attachRestartFollower($applied);
        $publisher = $this->network->link('b', 'a');
        $origin = $this->network->link('c', 'a');
        $this->network->run();

        $first = $this->publishRestartRefusal();
        $rows = [];
        foreach (range(1, 96) as $index) {
            $rows[] = new RtClaimRefusal('rows', ['original', 'replica'], 'loser', (string)$index, 'loser-' . $index, 'c', 'holder', 1);
        }
        $versions = [];
        foreach (['first', 'second', 'third'] as $holder) {
            $this->network->within('b', function () use ($first, $rows, $holder): void {
                $refusal = new RtClaimRefusal('rows', [], $first->agentType, null, $first->agentId, 'c', $holder, 1);
                $this->network->server('b')->publishRtClaimRefusals('a', [$refusal, ...$rows]);
            });
            $this->sendRestart($holder, 'c');
            $this->network->run();
            $versions[] = $this->receivedRefusalVersion();
            self::assertSame([], end($versions)->decisions, 'Transport receipt leaves preparation to the dispatcher');
        }

        $this->network->within('a', fn () => $this->manager->dispatch());
        self::assertGreaterThan(0, count($versions[0]->decisions));
        self::assertLessThan(count($rows), count($versions[0]->decisions));
        self::assertSame([], $applied);

        $this->network->within('b', fn () => $this->network->server('b')->prepareShutdown());
        $this->network->run();
        $publisher->cut();
        $this->network->run();
        $firstSize = count($rows) + 1;
        for ($portion = 0; $portion < 20 && count($versions[0]->picture->refusals) === $firstSize; $portion++) {
            $this->network->within('a', fn () => $this->manager->dispatch());
        }
        self::assertNotEmpty($versions[0]->picture->refusals, 'A portion keeps the unreleased part of the retired picture');
        self::assertLessThan($firstSize, count($versions[0]->picture->refusals));
        self::assertNotEmpty($versions[2]->picture->refusals, 'Later retired pictures still own their entries');

        $this->drainRestarts(64);
        foreach ($versions as $version) {
            self::assertSame([], $version->picture->refusals);
            self::assertSame([], $version->decisions);
        }
        self::assertSame([], $applied);
        self::assertSame([], $this->restartReplies($origin));
        $this->network->link('b', 'a');
        $this->network->run();
        self::assertSame(['first', 'second', 'third'], array_keys($this->restartOutcomes));
        foreach (['first', 'second', 'third'] as $id) {
            $this->assertRestartOutcome($id, DeliveryOutcome::Unknown);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCutKeepsTheOrdersAndTheSenderOwnsAnUnknown(bool $senderReachesOrigin): void
    {
        $applied = [];
        $this->attachRestartFollower($applied);
        $this->attachRestartForwarder();
        $publisher = $this->network->link('a', 'b');
        $origin = $this->network->link('a', 'c');
        $returnLink = $senderReachesOrigin ? $this->network->link('b', 'c') : null;
        $this->network->run();
        $follower = $this->network->server('a');
        $sessionId = $follower->sessionClaimFor('b')->id;
        $this->publishRestartRefusal();
        $this->sendRestart('publisher-caller');
        $this->sendRestart('separate-caller', 'c');
        $this->network->run();
        $held = $follower->activeLinkSnapshot()['b']->nodeSession();
        $pending = new ReflectionProperty(PeerServer::class, 'pendingRtClaimRefusals')->getValue($follower)[$held];
        self::assertCount(2, $pending->orders);

        $publisher->cut();
        $this->network->run();
        $this->drainRestarts();
        self::assertSame($sessionId, $follower->sessionClaimFor('b')->id);
        self::assertSame([], $this->restartReplies($origin));
        self::assertSame([], $this->restartOutcomes);
        self::assertSame([], $applied);
        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($sessionId, $follower->sessionClaimFor('b')->id);
        self::assertSame([], $this->restartOutcomes);
        $resumed->cut();
        $this->network->run();

        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        self::assertCount(2, $pending->orders, 'The close leaves physical removal to the refusal work owner');
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($sessionId, $follower->sessionClaimFor('b')->id);
        for ($step = 0; $step < 20 && count($pending->orders) === 2; ++$step) {
            $this->advanceRefusalEffect();
        }
        self::assertCount(1, $pending->orders);
        self::assertSame(2, $pending->orderIndex->successor(null), 'Retirement releases the original FIFO head first');
        $this->drainRestarts();
        self::assertSame([], $pending->orders);
        self::assertNull($pending->orderIndex->successor(null));
        self::assertSame([], $this->restartReplies($publisher));
        self::assertSame([], $this->restartReplies($fresh));
        self::assertSame([], $this->restartReplies($origin));
        self::assertSame([], $this->restartOutcomeFrames($publisher));
        self::assertSame([], $this->restartOutcomeFrames($resumed));
        self::assertSame([], $this->restartOutcomeFrames($fresh));
        self::assertSame(['publisher-caller', 'separate-caller'], array_keys($this->restartOutcomes));
        $this->assertRestartOutcome('publisher-caller', DeliveryOutcome::Unknown);
        $this->assertRestartOutcome('separate-caller', DeliveryOutcome::Unknown);
        if ($returnLink !== null) {
            $replies = $this->restartReplies($returnLink, 'b');
            self::assertSame(['separate-caller'], array_column($replies, 'correlationId'));
            self::assertStringContainsString('left before answering', $replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
        }
        self::assertSame([], $applied);
        self::assertSame([], $this->manager->workerServer->frameTypes());
    }

    #[TestWith([false, false, false, false])]
    #[TestWith([true, false, false, true])]
    #[TestWith([true, true, false, true])]
    #[TestWith([false, false, true, false])]
    #[TestWith([false, false, true, true])]
    public function testAnUnclassifiedInPlaceRestartSettlesWithTheOriginalCaller(
        bool $leaves, bool $ends, bool $newLeader, bool $senderReachesOrigin,
    ): void
    {
        $applied = [];
        $masters = $newLeader ? ['a', 'b', 'c', 'd'] : ['a', 'b', 'c'];
        $this->attachRestartFollower($applied, masters: $masters);
        $this->attachRestartForwarder();
        $publisher = $this->network->link('b', 'a');
        $origin = $this->network->link('c', 'a');
        $returnLink = $senderReachesOrigin ? $this->network->link('b', 'c') : null;
        if ($newLeader) {
            $this->network->addNode('d');
            $this->network->link('d', 'a');
        }
        $this->network->run();
        $this->heartbeatFromLeader();

        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $appClass->setValue(null, PeerRtClaimsRestartApp::class);
        try {
            $this->network->within('b', function (): void {
                $leader = $this->network->server('b');
                $leader->publishLeadership(1, true);
                $leader->publishRtClaimRefusals('a', [new RtClaimRefusal('rows', [], 'replica', null, 'replica', 'c', 'holder', 1)]);
            });
            $this->sendRestart('ordinary-in-place', 'c', inPlace: true);
            $this->network->run();
            self::assertFalse($this->receivedRefusalVersion()->prepared);
            self::assertSame([], $this->restartReplies($origin));
            $requests = array_values(array_filter($publisher->deliveredFrames('b'),
                static fn (string $line): bool => PeerDTO::fromWire($line) instanceof PeerAgentRestartDTO));
            self::assertCount(1, $requests);
            $wire = PeerRequestWire::envelopeOf(json_decode($requests[0], true, flags: JSON_THROW_ON_ERROR));
            self::assertNotNull($wire);

            if ($leaves) {
                $this->network->within('b', fn () => $this->network->server('b')->prepareShutdown());
                $this->network->run();
            }
            if ($ends) {
                $publisher->cut();
                $this->network->run();
                $this->network->link('b', 'a');
                $this->network->run();
            }
            if ($newLeader) {
                $this->network->within('d', fn () => $this->network->server('d')->sendToNode('a', new PeerHeartbeatDTO(2, 'd', true)));
                $this->network->run();
            }
            $this->drainRestarts();
            $replies = $this->restartReplies($origin);
            if ($leaves || $newLeader) {
                self::assertSame([], $replies);
                self::assertSame([], $this->manager->workerServer->frameTypes());
                if ($ends) {
                    self::assertSame([], $this->restartOutcomeFrames($publisher));
                    $this->assertRestartOutcome('ordinary-in-place', DeliveryOutcome::Unknown);
                } else {
                    $this->assertRestartOutcome('ordinary-in-place', DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
                    self::assertEquals([new PeerRequestOutcomeDTO($wire->requestId, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)],
                        $this->restartOutcomeFrames($publisher));
                }
                if ($returnLink !== null) {
                    $forwarded = $this->restartReplies($returnLink, 'b');
                    self::assertSame(['ordinary-in-place'], array_column($forwarded, 'correlationId'));
                    $expected = $ends ? 'left before answering' : 'does not take this restart';
                    self::assertStringContainsString($expected, $forwarded[0]->payload[CommandConstants::FIELD_MESSAGE]);
                }
            } else {
                $this->assertRestartOutcome('ordinary-in-place', DeliveryOutcome::Done);
                self::assertEquals([new PeerRequestOutcomeDTO($wire->requestId, DeliveryOutcome::Done)], $this->restartOutcomeFrames($publisher));
                self::assertSame(['ordinary-in-place'], array_column($replies, 'correlationId'));
                self::assertStringContainsString('is not running on node a', $replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
            }
            $this->drainRestarts();
            self::assertEquals($replies, $this->restartReplies($origin));
        } finally {
            $appClass->setValue(null, $previousApp);
        }
    }

    public function testLocalRefusalPrecedesALaterSourceAndRefusesItsOwnRestart(): void
    {
        $manager = $this->attachJudge();
        $this->network->link('a', 'b');
        $this->network->run();
        $this->elect();
        $leader = $this->network->server('b');
        $worker = $manager->workerServer;
        $bans = new ReflectionProperty(WorkerServer::class, 'rtClaimRefused');
        $revoked = [];
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('revokePlacement')->willReturnCallback(static function (string $type) use ($bans, $worker, &$revoked): void {
            self::assertArrayHasKey($type, $bans->getValue($worker));
            $revoked[] = $type;
        });
        $this->network->within('b', static function () use ($manager, $leader, $worker, $executor): void {
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue($manager, [$leader, $worker]);
            $placement = new ClusterPlacement('b', $leader, $executor);
            new ReflectionProperty(ClusterPlacement::class, 'isLeader')->setValue($placement, true);
            Hilos::$cluster->registerPlacement($placement);
        });
        $ids = array_map(static fn (int $index): string => 'row-' . $index, range(1, 130));
        $this->announce('a', [new PeerRtClaimEntry('holder', 'holder', null, ['rows'], keysByCollection: ['rows' => $ids])]);
        $this->network->run();
        $this->drainJudge();

        $release = $this->holdEffects();
        $this->announce('b', [new PeerRtClaimEntry('replica', 'replica', null, ['rows'], keysByCollection: ['rows' => $ids])]);
        $seen = [];
        $this->network->within('b', static function () use ($manager, $bans, $worker, &$revoked, &$seen): void {
            SignalDispatcherFixture::queue($manager, static function () use ($bans, $worker, &$revoked, &$seen): Generator {
                yield;
                $seen[] = [array_keys($bans->getValue($worker)), $revoked];
            });
        });
        $release();
        $latest = new ReflectionProperty(PeerServer::class, 'localRtClaimRefusalVersion');
        for ($step = 0; $step < 8 && $latest->getValue($leader) === null; ++$step) {
            $this->advanceRefusalEffect();
        }
        self::assertInstanceOf(RtClaimRefusalVersion::class, $latest->getValue($leader));
        self::assertSame([], $bans->getValue($worker));
        self::assertSame(['independent'], $this->tryLocalRestarts($leader));
        $this->drainJudge();
        self::assertSame([[['replica'], ['replica']]], $seen);
        $version = $latest->getValue($leader);
        self::assertSame($ids, $version->refusalAt(0)->stateIds);
        $registry = new ReflectionProperty(DaemonManager::class, 'rtClaimRegistry')->getValue($manager);
        self::assertTrue($registry->suppliesRefusals('b', $version->picture));
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false, true])]
    public function testLeavingAHoldingKeepsTheContinuousLocalDecisionAtItsFold(
        bool $xHasAnotherHolder, bool $secondLeaving, bool $cancelFold = false,
    ): void
    {
        $this->network->addNode('d', router: new SignalRouter());
        $manager = $this->attachJudge();
        $this->network->link('a', 'b');
        $this->network->link('d', 'b');
        if ($secondLeaving) {
            $this->network->link('c', 'b');
        }
        $this->network->run();
        $this->elect();
        $leader = $this->network->server('b');
        $worker = $manager->workerServer;
        $bans = new ReflectionProperty(WorkerServer::class, 'rtClaimRefused');
        $revoked = [];
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('revokePlacement')->willReturnCallback(static function (string $type) use ($bans, $worker, &$revoked): void {
            self::assertArrayHasKey($type, $bans->getValue($worker));
            $revoked[] = $type;
        });
        $this->network->within('b', static function () use ($manager, $leader, $worker, $executor): void {
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue($manager, [$leader, $worker]);
            $placement = new ClusterPlacement('b', $leader, $executor);
            new ReflectionProperty(ClusterPlacement::class, 'isLeader')->setValue($placement, true);
            Hilos::$cluster->registerPlacement($placement);
        });
        $this->announce('a', [new PeerRtClaimEntry('holder-a', 'holder-a', null, ['rows'], keysByCollection: ['rows' => ['a']])]);
        $keys = array_map(static fn (int $index): string => 'label-' . $index, range(1, 130));
        $holders = [new PeerRtClaimEntry('holder-y', 'holder-y', null, ['labels'], keysByCollection: ['labels' => $keys])];
        if ($xHasAnotherHolder) {
            $holders[] = new PeerRtClaimEntry('holder-d', 'holder-d', null, ['rows'], keysByCollection: ['rows' => ['d']]);
        }
        $this->announce('d', $holders);
        if ($secondLeaving) {
            $this->announce('c', [new PeerRtClaimEntry('holder-z', 'holder-z', null, ['other'])]);
        }
        $this->network->run();
        $this->drainJudge();

        $release = $this->holdEffects();
        $this->announce('b', [
            new PeerRtClaimEntry('x', 'x', null, ['rows'], keysByCollection: ['rows' => ['a', 'd']]),
            new PeerRtClaimEntry('y', 'y', null, ['labels'], keysByCollection: ['labels' => $keys]),
        ]);
        $seen = [];
        $this->network->within('b', static function () use ($manager, $bans, $worker, &$revoked, &$seen): void {
            SignalDispatcherFixture::queue($manager, static function () use ($bans, $worker, &$revoked, &$seen): Generator {
                yield;
                $seen[] = [array_keys($bans->getValue($worker)), $revoked];
            });
        });
        $release();
        $latest = new ReflectionProperty(PeerServer::class, 'localRtClaimRefusalVersion');
        for ($step = 0; $step < 8 && $latest->getValue($leader) === null; ++$step) {
            $this->advanceRefusalEffect();
        }
        self::assertInstanceOf(RtClaimRefusalVersion::class, $latest->getValue($leader));
        self::assertSame([], $bans->getValue($worker));
        $parent = array_first(SignalDispatcherFixture::owner($manager)->retainedState()->effects);
        $this->network->within('a', fn () => $this->network->server('a')->prepareShutdown());
        $this->network->run();
        self::assertInstanceOf(SignalDispatch::class, $parent);
        if ($cancelFold) {
            $this->network->within('b', $parent->cancel(...));
            self::assertSame(SignalDispatchPhase::Canceled, $parent->phase);
            self::assertTrue($this->network->within('b', fn (): bool => $leader->localRtClaimRefusesRestart('y', null)));
            self::assertSame([], $revoked);
            $this->drainJudge();
            self::assertSame([[[], []]], $seen);
            self::assertSame(['y'], $revoked, 'The independent withdrawal can apply the unattempted decision');
            return;
        }
        $preparation = null;
        for ($step = 0; $step < 8 && $preparation === null && $parent->hasWork(); ++$step) {
            $this->advanceRefusalEffect();
            $preparation = $this->activeRefusalCursor($parent, 'decisionKey');
        }
        self::assertNotNull($preparation, 'Key preparation has started with the next effect already queued');
        unset($preparation);
        for ($step = 0; $step < count($keys) + 16 && $revoked === []; ++$step) {
            if ($secondLeaving && $step === intdiv(count($keys), 2)) {
                $this->network->within('c', fn () => $this->network->server('c')->prepareShutdown());
                $this->network->run();
                $this->network->within('b', fn () => $manager->forgetRemoteRtClaims('c'));
            }
            $this->advanceRefusalEffect();
            self::assertSame([], $seen);
        }
        self::assertSame(['y'], $revoked, 'Late withdrawals add no comparison of the unchanged Y before the next effect');
        $this->drainJudge();

        self::assertSame([[['y'], ['y']]], $seen);
        self::assertSame($xHasAnotherHolder ? ['y', 'x'] : ['y'], $revoked);
        $stats = $this->network->within('b', $manager->inspectRtReplicas(...));
        self::assertSame($xHasAnotherHolder ? 2 : 1, $stats[ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS]);
    }

    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, false, true])]
    public function testReplacingALocalPictureKeepsItsRetirementWhenTheFoldEndsEarly(
        bool $failBeforeContinuation, bool $remoteFirst, bool $remoteHoldsLabels = false,
    ): void
    {
        $manager = $this->attachJudge();
        $this->network->link('a', 'b');
        $this->network->link('c', 'b');
        $this->network->run();
        $this->elect();
        $leader = $this->network->server('b');
        $keys = array_map(static fn (int $index): string => 'row-' . $index, range(1, 130));
        $this->announce('a', [new PeerRtClaimEntry('holder', 'holder', null, $remoteHoldsLabels ? ['rows'] : ['labels', 'rows'])]);
        $remoteHolder = new PeerRtClaimEntry('remote-holder', 'remote-holder', null, ['remote-rows']);
        $this->announce('b', [$remoteHolder]);
        $holderOfLabels = new PeerRtClaimEntry('holder-labels', 'holder-labels', null, ['labels']);
        if ($remoteHoldsLabels) {
            $this->announce('c', [$holderOfLabels]);
        }
        $this->network->run();
        $this->drainJudge();
        $localClaims = [
            $remoteHolder,
            new PeerRtClaimEntry('local-labels', 'local-labels', null, ['labels']),
            new PeerRtClaimEntry('local-rows', 'local-rows', null, ['rows'], keysByCollection: ['rows' => $keys]),
        ];
        $remoteClaims = [new PeerRtClaimEntry('remote', 'remote', null, ['remote-rows'])];
        if ($remoteHoldsLabels) {
            $remoteClaims[] = $holderOfLabels;
        }
        $reports = ['b' => $localClaims, 'c' => $remoteClaims];
        foreach ($remoteFirst ? array_reverse($reports, true) : $reports as $node => $claims) {
            $this->announce($node, $claims);
            $this->network->run();
            $this->drainJudge();
        }
        $registry = new ReflectionProperty(DaemonManager::class, 'rtClaimRegistry')->getValue($manager);
        $recipients = new ReflectionProperty(RtClusterClaimRegistry::class, 'rejectedByNode')->getValue($registry);
        self::assertSame($remoteFirst ? ['c', 'b'] : ['b', 'c'], array_keys($recipients));
        $latest = new ReflectionProperty(PeerServer::class, 'localRtClaimRefusalVersion');
        $prior = $latest->getValue($leader);
        self::assertTrue($prior->localEffectsComplete);
        $labelDecision = WeakReference::create($prior->refusalAt(0));
        $rowDecision = WeakReference::create($prior->refusalAt(1));
        self::assertSame($keys, $rowDecision->get()->stateIds);
        unset($prior);

        $replacement = new PeerRtClaimEntry(
            'replacement-rows', $remoteHoldsLabels ? 'replica' : 'local-rows', null, ['rows'], keysByCollection: ['rows' => $keys],
        );
        $stopped = [];
        if ($remoteHoldsLabels) {
            $executor = $this->createStub(PlacementExecutor::class);
            $executor->method('revokePlacement')->willReturnCallback(static function (string $type) use (&$stopped): void {
                $stopped[] = $type;
            });
            $this->installRefusalExecutor($manager, $leader, $executor);
        }
        $release = $this->holdEffects();
        $this->announce('b', [
            new PeerRtClaimEntry('new-remote-holder', 'new-remote-holder', null, ['remote-rows']),
            new PeerRtClaimEntry(
                $remoteHoldsLabels ? 'replacement-labels' : 'replica', $remoteHoldsLabels ? 'local-labels' : 'replica', null, ['labels'],
            ),
            $replacement,
        ]);
        $this->network->run();
        $release();
        $this->advanceRefusalEffect();
        $state = SignalDispatcherFixture::owner($manager)->retainedState();
        $parent = reset($state->effects);
        self::assertInstanceOf(SignalDispatch::class, $parent);
        if ($failBeforeContinuation) {
            // Arrange a full resend window and a snapshot still open on the ordinary close port.
            $closeFailure = new RuntimeException('RT snapshot cleanup failed');
            $recipient = $leader->activeLinkSnapshot()['c']->nodeSession();
            $leader->setRtSyncStreamWake(static function () use ($closeFailure): never {
                throw $closeFailure;
            });
            new ReflectionProperty($recipient, 'rtSyncStream')->setValue($recipient, null);
            $stream = $recipient->rtSyncStream();
            $snapshot = new ReflectionClass(RtSyncStreamSnapshot::class)->newInstanceWithoutConstructor();
            new ReflectionMethod($snapshot, '__construct')->invoke(
                $snapshot, 1, 'rows', 1, RtSnapshotScope::whole(), 'c', false, null, [], null, null,
            );
            new ReflectionProperty(RtSyncStreamChannel::class, 'receiving')->setValue($stream, $snapshot);
            new ReflectionProperty(PeerSession::class, 'resendBytes')->setValue($recipient->session, PeerSession::RESEND_LIMIT_BYTES);
            new ReflectionProperty(PeerSession::class, 'waitingBytes')->setValue($recipient->session, PeerSession::RESEND_LIMIT_BYTES);
            $raised = null;
            try {
                for ($step = 0; $step < 8 && $parent->hasWork(); ++$step) {
                    $this->advanceRefusalEffect();
                }
            } catch (ClusterException $failure) {
                $raised = $failure;
                while ($raised->getPrevious() !== null) {
                    $raised = $raised->getPrevious();
                }
            }
            self::assertSame(PeerSessionEndReason::ResendBufferFull, $recipient->session->endReason());
            self::assertSame($closeFailure, $raised);
            self::assertSame(SignalDispatchPhase::Failed, $parent->phase);
            $version = $latest->getValue($leader);
            self::assertTrue($registry->suppliesRefusals('b', $version->picture));
            self::assertFalse($version->prepared);
            self::assertSame(['independent'], $this->tryLocalRestarts($leader), 'The current picture already covers replica');
            if ($remoteHoldsLabels) {
                self::assertSame('replacement-rows', $version->refusalAt(0)->agentId);
                self::assertSame([], $stopped);
            }
            if ($remoteFirst) {
                $latestLabel = WeakReference::create($version->refusalAt(0));
                $latestRow = WeakReference::create($version->refusalAt(1));
            }
            unset($version);
            self::assertNotNull($rowDecision->get(), 'The retired row decision survives the failed parent');
            if ($remoteFirst) {
                $this->elect();
                self::assertNotNull($latestRow->get(), 'The latest row decision survives clearing the old term');
            }
        } else {
            $cursor = null;
            for ($step = 0; $step < 2 * count($keys) && $cursor === null; ++$step) {
                $this->advanceRefusalEffect();
                $reading = $this->activeRefusalCursor($parent, 'releaseStateIds');
                if ($reading !== null) {
                    $cursor = WeakReference::create($reading);
                    unset($reading);
                }
            }
            self::assertNotNull($cursor?->get());
            self::assertNull($rowDecision->get(), 'The row decision has handed its keys to the cursor');
            for ($step = 0; $step < 3; ++$step) {
                $this->advanceRefusalEffect();
            }
            $this->network->within('b', $parent->cancel(...));
            self::assertSame(SignalDispatchPhase::Canceled, $parent->phase);
            self::assertNotNull($cursor->get(), 'Cancellation keeps the already advanced cursor');
        }
        self::assertFalse($parent->hasWork());
        self::assertNotNull($labelDecision->get(), 'Retirement still owns the other decision');
        if ($failBeforeContinuation && $remoteFirst) {
            $this->assertPortionedRetirement($latestRow, $latestLabel, count($keys), 1);
        }
        $this->assertPortionedRetirement($rowDecision, $labelDecision, count($keys), $failBeforeContinuation ? 1 : 4);
        $this->drainJudge();
        self::assertNull($labelDecision->get());
        self::assertNull($rowDecision->get());
        if ($failBeforeContinuation && $remoteFirst) {
            self::assertNull($latestLabel->get());
            self::assertNull($latestRow->get());
        } else {
            $version = $latest->getValue($leader);
            self::assertTrue($version->localEffectsComplete, 'A later replacement owns the retirement of the current list');
            self::assertTrue($registry->suppliesRefusals('b', $version->picture));
            self::assertSame($keys, $version->refusalAt($remoteHoldsLabels ? 0 : 1)->stateIds);
        }
        $stats = $this->network->within('b', $manager->inspectRtReplicas(...));
        $expectedRefusals = $remoteHoldsLabels ? 3 : ($failBeforeContinuation && $remoteFirst ? 2 : 4);
        self::assertSame($expectedRefusals, $stats[ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS]);
        if ($remoteHoldsLabels) {
            self::assertSame(['replica'], $stopped, 'The surviving decision applies at the independent withdrawal');
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAStopFailurePreservesItsAdmissionBoundary(bool $afterHandoff): void
    {
        $manager = $this->attachJudge();
        $this->network->link('a', 'b');
        $this->network->link('c', 'b');
        $this->network->run();
        $this->elect();
        $this->announce('a', [new PeerRtClaimEntry('holder', 'holder', null, ['rows'])]);
        $this->announce('c', [new PeerRtClaimEntry('other-holder', 'other-holder', null, ['labels'])]);
        $this->network->run();
        $this->drainJudge();

        $leader = $this->network->server('b');
        $failure = new EventLoopException('Stop port could not wake');
        $completion = null;
        $stops = [];
        $bans = new ReflectionProperty(WorkerServer::class, 'rtClaimRefused');
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('revokePlacement')->willReturnCallback(static function (
            string $type, ?string $index, Closure $stopped,
        ) use ($manager, $bans, $failure, $afterHandoff, &$stops, &$completion): void {
            self::assertArrayHasKey($type, $bans->getValue($manager->workerServer));
            $stops[] = $type;
            if ($afterHandoff && $completion === null) {
                $completion = $stopped;
                throw $failure;
            }
            $stopped();
        });
        $placement = $this->installRefusalExecutor($manager, $leader, $executor);
        if (!$afterHandoff) {
            $placement->setHoldWake(static function (?string $agentId) use ($failure): void {
                if ($agentId === 'replica') {
                    throw $failure;
                }
            });
        }
        $release = $this->holdEffects();
        $this->announce('b', [new PeerRtClaimEntry('replica', 'replica', null, ['rows'])]);
        $this->network->run();
        $release();
        $this->advanceRefusalEffect();
        $parent = array_first(SignalDispatcherFixture::owner($manager)->retainedState()->effects);
        try {
            for ($step = 0; $step < 16 && $parent->hasWork(); ++$step) {
                $this->advanceRefusalEffect();
            }
            self::fail('The ordinary Stop port failure should escape the claim position');
        } catch (EventLoopException $raised) {
            self::assertSame($failure, $raised);
        }
        self::assertSame(SignalDispatchPhase::Failed, $parent->phase);
        self::assertSame($afterHandoff, $placement->hasPendingLocalStop('replica'));
        self::assertSame($afterHandoff ? ['replica'] : [], $stops);
        $placement->setHoldWake(null);

        $this->network->within('c', fn () => $this->network->server('c')->prepareShutdown());
        $this->network->run();
        $this->drainJudge();
        self::assertSame(['replica'], $stops);
        $stats = $this->network->within('b', $manager->inspectRtReplicas(...));
        self::assertSame(1, $stats[ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS], 'The confirmed sink is used once');
        if ($afterHandoff) {
            self::assertTrue($placement->hasPendingLocalStop('replica'));
            $this->network->within('b', $completion);
        }
        self::assertFalse($placement->hasPendingLocalStop('replica'));
    }

    #[TestWith(['unchanged'])]
    #[TestWith(['new-term'])]
    #[TestWith(['holder-returns'])]
    #[TestWith(['withdraw-inside-sink'])]
    #[TestWith(['canceled'])]
    public function testAComparisonUsesItsAdmittedPredecessor(string $change): void
    {
        $manager = $this->attachJudge();
        $holderLink = $this->network->link('a', 'b');
        $lateLink = $this->network->link('c', 'b');
        $this->network->run();
        $this->elect();
        $keys = array_map(static fn (int $index): string => 'row-' . $index, range(1, 130));
        $this->announce('a', [new PeerRtClaimEntry('holder', 'holder', null, ['rows'], keysByCollection: ['rows' => $keys])]);
        $this->announce('c', [new PeerRtClaimEntry('other-holder', 'other-holder', null, ['labels'])]);
        $this->network->run();
        $this->drainJudge();

        $leader = $this->network->server('b');
        $sinks = [];
        $stops = [];
        $sink = $this->createStub(RtClaimSink::class);
        $sink->method('applyRemoteRtClaims')->willReturnCallback($manager->applyRemoteRtClaims(...));
        $sink->method('forgetRemoteRtClaims')->willReturnCallback($manager->forgetRemoteRtClaims(...));
        $sink->method('applyRtClaimRefusal')->willReturnCallback(static function (RtClaimRefusal $refusal) use (
            $manager, &$sinks, $change,
        ): void {
            $manager->applyRtClaimRefusal($refusal);
            $sinks[] = $refusal->agentId;
            if ($change === 'withdraw-inside-sink') {
                $manager->forgetRemoteRtClaims('a');
            }
        });
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('revokePlacement')->willReturnCallback(static function (string $type) use (&$stops, &$sinks): void {
            self::assertSame([$type], $sinks);
            $stops[] = $type;
        });
        $this->installRefusalExecutor($manager, $leader, $executor);
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtClaimSink($sink));

        $release = $this->holdEffects();
        $this->announce('b', [new PeerRtClaimEntry('replica', 'replica', null, ['rows'], keysByCollection: ['rows' => $keys])]);
        $this->network->run();
        $release();
        $this->advanceRefusalEffect();
        $prior = array_first(SignalDispatcherFixture::owner($manager)->retainedState()->effects);
        for ($step = 0; $step < 8 && !$this->network->within('b', fn (): bool => $leader->localRtClaimRefusesRestart('replica', null)); ++$step) {
            $this->advanceRefusalEffect();
        }
        self::assertTrue($this->network->within('b', fn (): bool => $leader->localRtClaimRefusesRestart('replica', null)));
        $this->network->within('b', $prior->cancel(...));
        self::assertSame(SignalDispatchPhase::Canceled, $prior->phase);

        $release = $this->holdEffects();
        $this->announce('b', [new PeerRtClaimEntry(
            'replica', 'replica', null, ['rows'], keysByCollection: ['rows' => [...$keys, 'outside-holder']],
        )]);
        $this->network->run();
        $seen = [];
        $this->network->within('b', static function () use ($manager, &$sinks, &$stops, &$seen): void {
            SignalDispatcherFixture::queue($manager, static function () use (&$sinks, &$stops, &$seen): Generator {
                yield;
                $seen[] = [$sinks, $stops];
            });
        });
        $release();

        $comparison = null;
        $state = SignalDispatcherFixture::owner($manager)->retainedState();
        for ($step = 0; $step < count($keys) + 32 && $comparison === null; ++$step) {
            $parent = array_first($state->effects);
            $this->advanceRefusalEffect();
            $comparison = $this->activeRefusalCursor($parent, 'compareInSteps');
        }
        self::assertNotNull($comparison, 'A changed claim basis enters one known row comparison');
        for ($step = 1; $step < count($keys); ++$step) {
            if ($step === intdiv(count($keys), 2)) {
                $this->network->within('c', fn () => $this->network->server('c')->prepareShutdown());
                $this->network->run();
                $lateLink->cut();
                $this->network->run();
                $this->network->within('b', fn () => $manager->forgetRemoteRtClaims('c'));
            }
            if ($change === 'canceled' && $step === count($keys) - 1) {
                $this->network->within('b', $parent->cancel(...));
                self::assertSame(SignalDispatchPhase::Canceled, $parent->phase);
                break;
            }
            $this->advanceRefusalEffect();
            self::assertSame($comparison, $this->activeRefusalCursor($parent, 'compareInSteps'));
            self::assertSame([], $sinks);
            self::assertSame([], $seen);
        }
        unset($comparison);
        if ($change === 'new-term') {
            $this->network->within('b', function () use ($manager, $leader): void {
                $manager->onLostLeadership($this->term);
                $leader->publishLeadership(++$this->term, false);
            });
        } elseif ($change === 'holder-returns') {
            $this->network->within('a', function (): void {
                $writer = $this->network->server('a')->activeLinkSnapshot()['b'];
                $gap = new PeerTopicChangeDTO(PeerTopicName::RtClaims, 3, new RtClaimsChange([]));
                self::assertSame(PeerSendAdmission::Accepted, $writer->sendPackedFrame($gap, $gap->toJson()));
            });
            $this->network->run();
            self::assertFalse($this->network->within('b', fn (): bool => $leader->localRtClaimRefusesRestart('replica', null)));
            $holderLink->cut();
            $this->network->run();
            $this->network->outlast('b', 'a');
            $this->network->link('a', 'b');
            $this->network->run();
        } elseif ($change !== 'canceled') {
            $this->advanceRefusalEffect();
            $this->advanceRefusalEffect();
            self::assertSame([], $seen);
            self::assertSame(['replica'], $sinks, 'Late departures add no comparisons before the already queued effect');
        }
        $this->drainJudge();
        if (in_array($change, ['new-term', 'holder-returns', 'canceled'], true)) {
            self::assertSame([[[], []]], $seen);
            self::assertSame($change === 'new-term' ? [] : ['replica'], $sinks);
            self::assertSame($change === 'new-term' ? [] : ['replica'], $stops);
        } else {
            $withdrawInsideSink = $change === 'withdraw-inside-sink';
            self::assertSame([[['replica'], $withdrawInsideSink ? [] : ['replica']]], $seen);
            self::assertSame($withdrawInsideSink ? [] : ['replica'], $stops);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRetiringOneLocalDecisionSpendsItsKeyBudget(bool $newTerm): void
    {
        $this->attachJudge();
        $this->network->link('a', 'b');
        $this->network->run();
        $this->elect();
        $ids = array_map(static fn (int $index): string => 'row-' . $index, range(1, 130));
        $this->announce('a', [new PeerRtClaimEntry('holder', 'holder', null, ['rows'], keysByCollection: ['rows' => $ids])]);
        $this->network->run();
        $this->drainJudge();
        $this->announce('b', [new PeerRtClaimEntry('replica', 'replica', null, ['rows'], keysByCollection: ['rows' => $ids])]);
        $leader = $this->network->server('b');
        $latest = new ReflectionProperty(PeerServer::class, 'localRtClaimRefusalVersion');
        for ($step = 0; $step < 8 && $latest->getValue($leader) === null; ++$step) {
            $this->advanceRefusalEffect();
        }
        $version = $latest->getValue($leader);
        self::assertInstanceOf(RtClaimRefusalVersion::class, $version);
        self::assertFalse($version->prepared);
        if ($newTerm) {
            $this->elect();
        } else {
            $this->network->within('a', fn () => $this->network->server('a')->prepareShutdown());
            $this->network->run();
        }
        $release = $this->advanceRefusalEffect();
        if (!$newTerm) {
            for ($step = 0; $step < 2 * count($ids) && (!$version->prepared || $version->decisions !== []); ++$step) {
                $release = $this->advanceRefusalEffect();
            }
        }
        self::assertSame(!$newTerm, $version->prepared);
        self::assertSame([], $version->decisions);
        for ($key = 0; $key < count($ids); ++$key) {
            self::assertSame($release, $this->advanceRefusalEffect(), 'Retiring the intersection still spends a step on each key');
        }
        $this->drainJudge();
        self::assertNull($version->picture);
        self::assertSame([], $version->decisions);
        $stats = $this->network->within('b', $this->manager->inspectRtReplicas(...));
        self::assertSame(0, $stats[ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, true])]
    public function testAHolderLeavingWithdrawsTheLocalLeadersHistoryInPortions(bool $draining, bool $replaceDuringDrain = false): void
    {
        $manager = $this->attachJudge();
        $this->network->link('a', 'b');
        $this->network->run();
        $this->elect();
        $leader = $this->network->server('b');
        $worker = $manager->workerServer;
        $bans = new ReflectionProperty(WorkerServer::class, 'rtClaimRefused');
        $stopped = [];
        $executor = $this->createMock(PlacementExecutor::class);
        $executor->method('revokePlacement')->willReturnCallback(static function (string $type, ?string $index) use (
            $bans, $worker, &$stopped,
        ): void {
            $agentId = $type . ':' . $index;
            self::assertArrayHasKey($agentId, $bans->getValue($worker), 'The start ban precedes the dependent stop');
            $stopped[] = $agentId;
        });
        $this->network->within('b', static function () use ($manager, $leader, $worker, $executor): void {
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue($manager, [$leader, $worker]);
            $placement = new ClusterPlacement('b', $leader, $executor);
            new ReflectionProperty(ClusterPlacement::class, 'isLeader')->setValue($placement, true);
            Hilos::$cluster->registerPlacement($placement);
        });
        $this->announce('a', [new PeerRtClaimEntry('holder', 'holder', null, ['rows'])]);
        $this->network->run();
        $this->drainJudge();
        $claims = [];
        $keys = array_map(static fn (int $index): string => 'row-' . $index, range(1, 130));
        foreach (range(1, 96) as $index) {
            $claims[] = new PeerRtClaimEntry(
                'local:' . $index, 'local', (string)$index, ['rows'], keysByCollection: $index === 96 ? ['rows' => $keys] : [],
            );
        }
        $this->announce('b', $claims);
        $this->drainJudge();
        self::assertSame(array_column($claims, 'agentId'), $stopped);
        $history = new ReflectionProperty(PeerServer::class, 'appliedRtClaimRefusals')->getValue($leader);
        $positions = new ReflectionProperty($history, 'positions');
        self::assertCount(count($claims), $positions->getValue($history));

        if ($draining) {
            $latest = new ReflectionProperty(PeerServer::class, 'localRtClaimRefusalVersion');
            $version = $latest->getValue($leader);
            $large = WeakReference::create($version->refusalAt(count($claims) - 1));
            $sibling = WeakReference::create($version->refusalAt(count($claims) - 2));
            $picture = WeakReference::create($version->picture);
            unset($version);
            $this->network->within('b', static function () use ($manager, $leader): void {
                $manager->handleShutdown();
                $leader->prepareShutdown();
            });
            if ($replaceDuringDrain) {
                $this->network->within('a', fn () => $this->network->server('a')->prepareShutdown());
                $this->network->run();
                self::assertTrue($latest->getValue($leader)->picture->isEmpty());
                self::assertNotNull($large->get());
                $this->assertPortionedRetirement($large, $sibling, count($keys), 1);
                self::assertNull($picture->get());
            }
            $this->network->within('b', function () use ($manager, $leader): void {
                $manager->onLostLeadership($this->term);
                $leader->publishLeadership(++$this->term, false);
            });
            self::assertFalse($manager->acceptsSignalWork());
            self::assertNull(new ReflectionProperty(PeerServer::class, 'appliedRtClaimRefusals')->getValue($leader));
            self::assertNull(new ReflectionProperty(PeerServer::class, 'localRtClaimRefusalVersion')->getValue($leader));
            self::assertFalse($this->network->within('b', fn (): bool => $leader->localRtClaimRefusesRestart('local', '96')));
        } else {
            $this->network->within('a', fn () => $this->network->server('a')->prepareShutdown());
            $this->network->run();
        }
        if ($draining) {
            $remaining = count($positions->getValue($history));
            self::assertGreaterThan(1, $remaining, 'Detached keys survive the first cleanup portion');
            for ($step = 0; $step < 4 * count($claims) && count($positions->getValue($history)) === $remaining; ++$step) {
                $this->advanceRefusalEffect();
            }
            self::assertCount($remaining - 1, $positions->getValue($history));
            if (!$replaceDuringDrain) {
                self::assertNotNull($large->get());
                $this->assertPortionedRetirement($large, $sibling, count($keys), 1);
                self::assertNull($picture->get());
            }
        } else {
            self::assertCount(count($claims), $positions->getValue($history), 'Leaving only queues the history withdrawal');
            $this->network->within('b', $manager->dispatch(...));
            self::assertNotEmpty($positions->getValue($history));
            self::assertLessThan(count($claims), count($positions->getValue($history)));
        }
        $this->drainJudge();
        self::assertSame([], $positions->getValue($history));
        self::assertSame(array_column($claims, 'agentId'), $stopped);
        self::assertSame(array_column($claims, 'agentId'), array_keys($bans->getValue($worker)));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSupersededLocalRefusalsCannotApply(bool $newTerm): void
    {
        $manager = $this->attachJudge();
        $this->network->link('a', 'b');
        $this->network->run();
        $this->elect();
        $this->announce('a', [new PeerRtClaimEntry('holder', 'holder', null, ['rows'])]);
        $this->network->run();
        $this->drainJudge();
        $release = $this->holdEffects();
        $this->announce('b', [new PeerRtClaimEntry('local', 'local', null, ['rows'])]);
        $release();

        $leader = $this->network->server('b');
        $latest = new ReflectionProperty(PeerServer::class, 'localRtClaimRefusalVersion');
        for ($step = 0; $step < 8 && $latest->getValue($leader) === null; ++$step) {
            $this->advanceRefusalEffect();
        }
        $version = $latest->getValue($leader);
        self::assertInstanceOf(RtClaimRefusalVersion::class, $version);
        self::assertFalse($version->prepared);
        if ($newTerm) {
            $this->elect();
        } else {
            $this->network->within('a', fn () => $this->network->server('a')->prepareShutdown());
            $this->network->run();
        }
        $this->drainJudge();
        self::assertSame([], $version->decisions);
        $stats = $this->network->within('b', $manager->inspectRtReplicas(...));
        self::assertSame(0, $stats[ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRetiringOneReceivedDecisionSpendsItsKeyBudget(bool $applyBeforeLeaving): void
    {
        $applied = [];
        $this->attachRestartFollower($applied);
        $this->network->within('a', fn () => Hilos::$cluster->registerRtClaimSink($this->manager));
        $publisher = $this->network->link('b', 'a');
        $origin = $this->network->link('c', 'a');
        $this->network->run();
        $this->heartbeatFromLeader();
        $ids = array_map(static fn (int $index): string => 'row-' . $index, range(1, 130));
        $this->network->within('b', function () use ($ids): void {
            $registry = new RtClusterClaimRegistry();
            $holder = new PeerRtClaimEntry('holder', 'holder', null, ['rows'], keysByCollection: ['rows' => [...$ids, 'other']]);
            $registry->fold('c', [$holder], 1);
            $type = HilosAgentType::HILOS_ANALYTICS_JOURNAL;
            $loser = new PeerRtClaimEntry($type, $type, null, ['rows'], keysByCollection: ['rows' => $ids]);
            $refusals = $registry->fold('a', [$loser], 1);
            self::assertSame($ids, $refusals[0]->stateIds);
            $leader = $this->network->server('b');
            $leader->publishLeadership(1, true);
            $leader->publishRtClaimRefusals('a', $refusals);
        });
        $this->sendRestart('large-intersection', 'c');
        $this->network->run();
        $version = $this->receivedRefusalVersion();
        $retainedKeys = $version->picture->refusals[0]->stateIds;
        self::assertFalse($version->prepared);
        if ($applyBeforeLeaving) {
            $this->drainRestarts();
            $stats = $this->network->within('a', $this->manager->inspectRtReplicas(...));
            self::assertSame(1, $stats[ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS]);
        }

        $this->network->within('b', fn () => $this->network->server('b')->prepareShutdown());
        $this->network->run();
        $publisher->cut();
        $this->network->run();
        $release = $this->advanceRefusalEffect();
        for ($step = 1; $step < 2 * count($ids) && $version->picture->refusals !== []; ++$step) {
            $release = $this->advanceRefusalEffect();
        }
        self::assertSame([], $version->picture->refusals);
        for ($key = 0; $key < count($ids); ++$key) {
            self::assertSame($release, $this->advanceRefusalEffect(), 'The retired entry still owns one step per key');
        }
        $this->drainRestarts();
        self::assertSame([], $version->decisions);
        self::assertSame($applyBeforeLeaving, $version->prepared);
        self::assertSame($ids, $retainedKeys);
        $this->network->link('b', 'a');
        $this->network->run();
        $this->assertRestartOutcome('large-intersection', $applyBeforeLeaving ? DeliveryOutcome::Done : DeliveryOutcome::Unknown);
        self::assertSame($applyBeforeLeaving ? ['large-intersection'] : [], array_column($this->restartReplies($origin), 'correlationId'));
    }

    public function testBothAgentsWaitForTheRefusalBehindAnRtWriteWhileTheSessionHasNoWriter(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $leader = $this->network->server('b');
        $held = $leader->activeLinkSnapshot()['a']->nodeSession();
        $stream = $held->rtSyncStream();
        $first->cut();
        $this->network->run();
        self::assertNull($held->writer());
        $report = [
            new RtClaimRefusal('rows', [], 'first', null, 'first', 'c', 'holder', 1),
            new RtClaimRefusal('rows', [], 'other', '2', 'other:2', 'c', 'holder', 1),
        ];
        $stop = new PeerStopAgentDTO('first', null, 1, 'stop');
        $restart = new PeerAgentRestartDTO('restart', 'b', 'other', '2', 'a', true);

        $this->network->within('b', function () use ($leader, $held, $stream, $report, $stop, $restart): void {
            $stream->send(new RtSyncCreatedSignalData('rows', 'row', ['id' => 'row']), 'b');
            $before = $held->session->counters()->sent;
            $leader->publishLeadership(1, true);
            $leader->publishRtClaimRefusals('a', $report);
            $leader->request('a', $stop, static function (): void {});
            $leader->request('a', $restart, static function (): void {});
            self::assertSame($before + 5, $held->session->counters()->sent);
        });

        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        $inOrder = [];
        foreach ($resumed->deliveredFrames('b') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerRtSyncStreamDTO) {
                continue;
            } elseif ($frame instanceof PeerStopAgentDTO || $frame instanceof PeerAgentRestartDTO) {
                self::assertNotNull(PeerRequestWire::envelopeOf(json_decode($line, true, flags: JSON_THROW_ON_ERROR)));
                $inOrder[] = $frame;
            } elseif ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO) {
                $inOrder[] = $frame->topic;
            }
        }
        self::assertEquals([PeerTopicName::Membership, PeerTopicName::RtClaimRefusals,
            PeerTopicName::RtClaimRefusals, $stop, $restart], $inOrder);
    }

    public function testAMissedRefusalLeavesItsStopForPlacementToReplayAfterTheFreshPicture(): void
    {
        $leader = $this->network->server('b');
        $placement = new ClusterPlacement('b', $leader, $this->createStub(PlacementExecutor::class));
        $leader->registerHostedAgentsTopic($placement, rejoinStops: true);
        $leader->registerPlacementViewTopic($placement);
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $held = $leader->activeLinkSnapshot()['a']->nodeSession();
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($leader, $placement);
        new ReflectionProperty(ClusterPlacement::class, 'isLeader')->setValue($placement, true);
        new ReflectionProperty(ClusterPlacement::class, 'leaderTerm')->setValue($placement, 1);
        $refusal = new RtClaimRefusal('rows', [], 'loser', null, 'loser', 'c', 'holder', 1);
        $first->cut();
        $this->network->run();
        $this->network->within('b', function () use ($leader, $held, $placement, $refusal): void {
            $leader->publishLeadership(1, true);
            $sendStop = $leader->rtClaimRefusalStopRoute('a');
            $leader->publishRtClaimRefusals('a', [$refusal]);
            $placement->refusePlacement('loser', null, 'a', sendRefusedStop: $sendStop);
            $leader->refuseTopicAdmission($held);
            self::assertSame(PeerSessionEndReason::TopicAdmissionRefused, $held->session->endReason());
        });

        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        $delivery = array_values(array_filter(array_map(PeerDTO::fromWire(...), $fresh->deliveredFrames('b')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO
                || ($frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::RtClaimRefusals)));
        self::assertCount(2, $delivery);
        self::assertEquals(new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 2, new RtClaimRefusalsPicture([$refusal])), $delivery[0]);
        self::assertInstanceOf(PeerStopAgentDTO::class, $delivery[1]);
        self::assertSame('loser', $delivery[1]->agentType);
        $stops = array_values(array_filter($fresh->deliveredFrames('b'),
            static fn (string $wire): bool => PeerDTO::fromWire($wire) instanceof PeerStopAgentDTO));
        self::assertNotNull(PeerRequestWire::envelopeOf(json_decode($stops[0], true, flags: JSON_THROW_ON_ERROR)));
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false, true])]
    #[TestWith([false, true, true])]
    #[TestWith([true, true, true])]
    public function testANumberedRefusalStopKeepsItsPositionAcrossTheCut(
        bool $loseAuthority, bool $hostedPicture, bool $namedMove = false,
    ): void {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $leader = $this->network->server('b');
        $held = $leader->activeLinkSnapshot()['a']->nodeSession();
        $leader->setRtSyncStreamWake(static function (): void {});
        $placement = new ClusterPlacement('b', $leader, $this->createStub(PlacementExecutor::class));
        $leader->registerHostedAgentsTopic($placement, rejoinStops: true);
        $leader->registerPlacementViewTopic($placement);
        $placement->openHostedStopSession($held);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($leader, $placement);
        new ReflectionProperty(ClusterPlacement::class, 'isLeader')->setValue($placement, true);
        new ReflectionProperty(ClusterPlacement::class, 'leaderTerm')->setValue($placement, 1);
        $agent = $namedMove ? HilosAgentType::HILOS_ANALYTICS_JOURNAL : 'loser';
        $order = $namedMove ? new PlacementId('b', 1, 1) : null;
        if ($order !== null) {
            $this->network->within('b', static function () use ($placement, $agent, $order): void {
                $placement->registry()->put(new PlacementRecord($agent, null, 'a', PlacementState::Started, placementId: $order));
                $placement->restartElsewhere($agent, null, 'a', 'c', direct: true);
            });
            $this->network->run();
            $ordinary = array_values(array_filter($first->deliveredFrames('b'),
                static fn (string $wire): bool => ScriptedPeerTransport::frameType($wire) === PeerStopAgentDTO::MESSAGE_TYPE));
            self::assertCount(1, $ordinary);
            $wire = PeerRequestWire::envelopeOf(json_decode($ordinary[0], true, flags: JSON_THROW_ON_ERROR));
            self::assertNotNull($wire);
            $outcomes = array_values(array_filter(array_map(PeerDTO::fromWire(...), $first->deliveredFrames('a')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO));
            self::assertEquals([new PeerRequestOutcomeDTO($wire->requestId, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)],
                $outcomes);
        }
        $refusal = new RtClaimRefusal('rows', [], $agent, null, $agent, 'c', 'holder', 1);
        $first->cut();
        $this->network->run();
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $appClass->setValue(null, PeerRtClaimsRestartApp::class);
        try {
            $this->network->within('b', static function () use ($leader, $held, $placement, $refusal, $agent): void {
                $held->rtSyncStream()->send(new RtSyncCreatedSignalData('rows', 'row', ['id' => 'row']), 'b');
                $leader->publishLeadership(1, true);
                $route = $leader->rtClaimRefusalStopRoute('a');
                $leader->publishRtClaimRefusals('a', [$refusal]);
                $placement->refusePlacement($agent, null, 'a', sendRefusedStop: $route);
            });
        } finally {
            $appClass->setValue(null, $previousApp);
        }
        $stops = new ReflectionProperty(ClusterPlacement::class, 'peerStops');
        $stop = $stops->getValue($placement)[$agent];
        $initialAttempt = $stop->sendAttempt;
        self::assertTrue($stop->sent);

        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $leader->activeLinkSnapshot()['a']->nodeSession());
        self::assertSame($initialAttempt, $stop->sendAttempt, 'The new writer keeps the original numbered Stop');
        if ($hostedPicture) {
            $rejoinAttempt = $stop->sendAttempt;
            $this->network->within('a', fn () => $this->network->server('a')->sendToNode(
                'b', new PeerTopicSnapshotDTO(
                    PeerTopicName::HostedAgents, 1, new HostedAgentsPicture([new PeerPlacedAgentEntry($agent, null, placementId: $order)], null),
                ),
            ));
            $this->network->run();
            self::assertSame($rejoinAttempt, $stop->sendAttempt, 'The hosted snapshot preserves the Stop already queued');
            if ($namedMove) {
                $reportAttempt = $stop->sendAttempt;
                $this->network->within('b', fn () => $placement->restartElsewhere($agent, null, 'a', 'c', direct: true));
                self::assertSame($reportAttempt, $stop->sendAttempt, 'The move leaves the guarded report attempt in place');
            }
        }
        $sentWhileWaiting = $stop->sent;
        $this->network->within('b', function () use ($held, $placement, $loseAuthority): void {
            if ($loseAuthority) {
                $placement->onLostLeadership();
            }
            $held->rtSyncStream()->pump(new RtWorkBudget());
        });
        $this->network->run();
        $delivered = [];
        foreach (array_map(PeerDTO::fromWire(...), $resumed->deliveredFrames('b')) as $frame) {
            if ($frame instanceof PeerStopAgentDTO) {
                $delivered[] = $frame;
            } elseif (($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                && $frame->topic === PeerTopicName::RtClaimRefusals) {
                $delivered[] = $frame->topic;
            }
        }
        $stops = array_keys(array_filter($delivered, static fn (PeerStopAgentDTO|PeerTopicName $item): bool => $item instanceof PeerStopAgentDTO));
        self::assertCount(1, $stops);
        self::assertContains(PeerTopicName::RtClaimRefusals, array_slice($delivered, 0, $stops[0]));
        self::assertEquals($stop->order, $delivered[$stops[0]]);
        if ($namedMove) {
            $dependent = array_values(array_filter($resumed->deliveredFrames('b'),
                static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerStopAgentDTO::MESSAGE_TYPE));
            $retry = PeerRequestWire::envelopeOf(json_decode($dependent[0], true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($wire->requestId + 1, $retry->requestId);
        }
        self::assertTrue($sentWhileWaiting);
    }

    #[TestWith(['fresh'])]
    #[TestWith(['resumed'])]
    #[TestWith(['written'])]
    #[TestWith(['superseded'])]
    #[TestWith(['no route'])]
    #[TestWith(['lost authority'])]
    #[TestWith(['new start'])]
    public function testANodeRefusalStopKeepsItsDutyAcrossTheSessionOutcome(string $change): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $leader = $this->network->server('b');
        $old = $leader->activeLinkSnapshot()['a']->nodeSession();
        $placement = new ClusterPlacement('b', $leader, $this->createStub(PlacementExecutor::class));
        $leader->registerHostedAgentsTopic($placement, rejoinStops: true);
        $leader->registerPlacementViewTopic($placement);
        $placement->openHostedStopSession($old);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($leader, $placement);
        new ReflectionProperty(ClusterPlacement::class, 'isLeader')->setValue($placement, true);
        new ReflectionProperty(ClusterPlacement::class, 'leaderTerm')->setValue($placement, 1);
        $agent = 'replica';
        $refusal = new RtClaimRefusal('rows', [], $agent, null, $agent, 'c', 'holder', 1);
        if ($change === 'written') {
            $first->hold('b');
        } else {
            $first->cut();
            $this->network->run();
            self::assertNull($old->writer());
        }
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $appClass->setValue(null, PeerRtClaimsRestartApp::class);
        $loop = new EventLoop();
        try {
            $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($leader);
            $open = new ReflectionProperty($requests, 'open');
            $this->network->within('b', static function () use ($leader, $placement, $refusal, $agent): void {
                $leader->publishLeadership(1, true);
                $route = $leader->rtClaimRefusalStopRoute('a');
                $leader->publishRtClaimRefusals('a', [$refusal]);
                $placement->refusePlacement($agent, null, 'a', sendRefusedStop: $route);
            });
            $stop = new ReflectionProperty(ClusterPlacement::class, 'peerStops')->getValue($placement)[$agent];
            $initialAttempt = $stop->sendAttempt;
            self::assertTrue($stop->sent);
            $position = $old->session->counters()->sent;
            $originalRequests = $open->getValue($requests)[spl_object_id($old)];
            self::assertCount(1, $originalRequests);
            $original = reset($originalRequests);
            self::assertSame($position, $original->sequence);
            self::assertFalse($old->session->hasReceipt($position));
            if ($change === 'written') {
                $this->network->run();
                self::assertSame($position, $old->session->writtenThrough());
                $first->cut();
                $this->network->run();
            } else {
                self::assertLessThan($position, $old->session->writtenThrough());
            }

            $this->network->within('b', fn () => $leader->attachEventLoop($loop));
            $cleanup = new ReflectionProperty($placement, 'peerCleanup')->getValue($placement);
            // Freeze bootstrap, the old request outcome and rejoin replay have separate owners.
            $requests->bind(null);
            $cleanup->bind(null);
            if ($change === 'new start') {
                $this->network->restart('a');
            } elseif ($change !== 'resumed') {
                $this->network->outlast('a', 'b');
            }
            if ($change === 'no route') {
                $this->network->outlast('b', 'a');
                $requests->bind($loop);
                $this->network->within('b', $loop->tick(...));
                $requests->bind(null);
                self::assertFalse($requests->hasPending());
                self::assertFalse($stop->sent);
                self::assertSame($initialAttempt, $stop->sendAttempt);
            }

            $fresh = $this->network->link('a', 'b');
            $held = $this->finishStopRoute($leader, $loop);
            self::assertSame($change === 'resumed', $held === $old);
            self::assertSame($change === 'resumed', $held->id === $old->id);
            self::assertSame($change !== 'new start', $held->remoteStart === $old->remoteStart);
            self::assertFalse(array_any(array_map(PeerDTO::fromWire(...), $fresh->deliveredFrames('a')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::HostedAgents));
            if ($change !== 'no route') {
                self::assertSame($initialAttempt, $stop->sendAttempt, 'Handshake has not drained the old request outcome');
                self::assertTrue($stop->sent);
            }
            if ($change !== 'resumed' && $change !== 'no route') {
                self::assertArrayNotHasKey(spl_object_id($old), $open->getValue($requests));
                self::assertTrue($requests->hasPending());
            }
            if ($change === 'superseded') {
                $this->network->within('b', fn () => $placement->refusePlacement(
                    $agent, null, 'a', sendRefusedStop: $leader->rtClaimRefusalStopRoute('a'),
                ));
                self::assertSame($initialAttempt + 1, $stop->sendAttempt);
            } elseif ($change === 'lost authority') {
                $this->network->within('b', $placement->onLostLeadership(...));
            }
            $beforeOutcome = $stop->sendAttempt;
            $requests->bind($loop);
            $this->drainStopWire($held, $loop);
            self::assertFalse($requests->hasPending());
            self::assertSame($beforeOutcome, $stop->sendAttempt);
            $cleanup->bind($loop);
            $this->drainStopWire($held, $loop);

            $frames = array_values(array_filter(array_map(PeerDTO::fromWire(...), $fresh->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO
                    || ($frame instanceof PeerTopicSnapshotDTO
                        && in_array($frame->topic, [PeerTopicName::RtClaimRefusals, PeerTopicName::HostedAgents], true))));
            $expected = in_array($change, ['lost authority', 'new start'], true) ? [] : [$stop->order];
            $stops = array_filter($frames, static fn (PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO);
            self::assertEquals($expected, array_values($stops));
            $order = match ($change) {
                'resumed' => [PeerTopicName::RtClaimRefusals, PeerStopAgentDTO::MESSAGE_TYPE, PeerTopicName::HostedAgents],
                'lost authority', 'new start' => [PeerTopicName::RtClaimRefusals, PeerTopicName::HostedAgents],
                default => [PeerTopicName::RtClaimRefusals, PeerTopicName::HostedAgents, PeerStopAgentDTO::MESSAGE_TYPE],
            };
            self::assertSame($order, array_map(
                static fn (PeerTopicSnapshotDTO|PeerStopAgentDTO $frame): PeerTopicName|string =>
                    $frame instanceof PeerTopicSnapshotDTO ? $frame->topic : $frame->getType(),
                $frames,
            ));
            $replayed = in_array($change, ['fresh', 'written', 'no route', 'new start'], true);
            self::assertSame($beforeOutcome + ($replayed ? 1 : 0), $stop->sendAttempt);
            self::assertSame($change !== 'new start', $stop->sent);
            if ($stops !== []) {
                $wire = array_find($fresh->deliveredFrames('b'),
                    static fn (string $line): bool => PeerDTO::fromWire($line) instanceof PeerStopAgentDTO);
                $data = json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
                $request = PeerRequestWire::envelopeOf($data);
                if ($change === 'resumed') {
                    self::assertSame($original->id, $request->requestId);
                    self::assertSame($position, $data[PeerSessionWire::FIELD_SEQUENCE]);
                } else {
                    self::assertNotSame($original->id, $request->requestId);
                    self::assertSame(7, $data[PeerSessionWire::FIELD_SEQUENCE]);
                    self::assertSame($held, $stop->positionedSession->get());
                }
            }
        } finally {
            $this->network->within('b', $leader->detachEventLoop(...));
            $loop->close();
            $appClass->setValue(null, $previousApp);
        }
    }

    #[TestWith(['same session'])]
    #[TestWith(['new writer'])]
    #[TestWith(['new session'])]
    #[TestWith(['callback first'])]
    #[TestWith(['superseded'])]
    #[TestWith(['new start'])]
    public function testAnExpiredRefusalStopKeepsItsExactOrder(string $change): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $leader = $this->network->server('b');
        $held = $leader->activeLinkSnapshot()['a']->nodeSession();
        $placement = new ClusterPlacement('b', $leader, $this->createStub(PlacementExecutor::class));
        $leader->registerHostedAgentsTopic($placement, rejoinStops: true);
        $leader->registerPlacementViewTopic($placement);
        $placement->openHostedStopSession($held);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($leader, $placement);
        new ReflectionProperty(ClusterPlacement::class, 'isLeader')->setValue($placement, true);
        new ReflectionProperty(ClusterPlacement::class, 'leaderTerm')->setValue($placement, 1);
        $refusal = new RtClaimRefusal('rows', [], 'replica', null, 'replica', 'c', 'holder', 1);
        $pipe->hold('b');
        $this->network->within('b', static function () use ($leader, $placement, $refusal): void {
            $leader->publishLeadership(1, true);
            $route = $leader->rtClaimRefusalStopRoute('a');
            $leader->publishRtClaimRefusals('a', [$refusal]);
            $placement->refusePlacement('replica', null, 'a', sendRefusedStop: $route);
        });
        $this->network->run();
        $loop = new EventLoop();
        $this->requestNowMs += PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
        try {
            $this->network->within('b', fn () => $leader->attachEventLoop($loop));
            $pipe->release('b');
            $this->network->run();
            $stop = new ReflectionProperty(ClusterPlacement::class, 'peerStops')->getValue($placement)['replica'];
            $stops = array_values(array_filter($pipe->deliveredFrames('b'),
                static fn (string $wire): bool => PeerDTO::fromWire($wire) instanceof PeerStopAgentDTO));
            self::assertCount(1, $stops, 'The callback has not run');
            self::assertSame($held->session->counters()->sent, $held->session->writtenThrough());
            $first = PeerRequestWire::envelopeOf(json_decode($stops[0], true, flags: JSON_THROW_ON_ERROR));
            $outcomes = array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('a')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO));
            self::assertSame($first->requestId, $outcomes[0]->requestId);
            self::assertSame(DeliveryOutcome::Expired, $outcomes[0]->outcome);

            if ($change === 'superseded') {
                $requests = new ReflectionProperty($leader, 'requests')->getValue($leader);
                $cleanup = new ReflectionProperty($placement, 'peerCleanup')->getValue($placement);
                $batches = new ReflectionProperty($requests, 'batches')->getValue($requests);
                $open = new ReflectionProperty($requests, 'open');
                self::assertArrayNotHasKey($first->requestId, $open->getValue($requests)[spl_object_id($held)] ?? []);
                self::assertTrue($requests->hasPending());
                self::assertCount(1, $batches);
                $expired = $batches->bottom();
                $initialAttempt = $stop->sendAttempt;
                $order = $stop->order;
                self::assertTrue($stop->sent);
                self::assertSame($held, $stop->positionedSession->get());

                // Keep the accepted outcome and the rejoin visits pending across fresh bootstrap.
                $requests->bind(null);
                $cleanup->bind(null);
            }
            $route = $pipe;
            if ($change !== 'same session') {
                $pipe->cut();
                $this->network->run();
                if ($change === 'new start') {
                    $this->network->restart('a');
                } elseif ($change !== 'new writer') {
                    $this->network->outlast('a', 'b');
                    if ($change === 'callback first') {
                        $this->network->outlast('b', 'a');
                        $this->network->within('b', $loop->tick(...));
                        self::assertFalse($stop->sent);
                    }
                }
                $route = $this->network->link('a', 'b');
                $this->network->run();
                for ($turn = 0; $turn < 64 && $leader->workingFreezeSession('a') === null; ++$turn) {
                    $this->network->within('b', $loop->tick(...));
                    $this->network->run();
                }
                $current = $leader->workingFreezeSession('a');
                self::assertNotNull($current);
                self::assertSame($change === 'new writer', $held === $current);
                self::assertSame($change !== 'new start', $held->remoteStart === $current->remoteStart);
            }
            if ($change === 'superseded') {
                self::assertTrue($cleanup->hasPending());
                $route->hold('a');
                $this->network->within('b', fn () => $placement->refusePlacement(
                    'replica', null, 'a', sendRefusedStop: $leader->rtClaimRefusalStopRoute('a'),
                ));
                self::assertSame($stop, new ReflectionProperty($placement, 'peerStops')->getValue($placement)['replica']);
                self::assertSame($order, $stop->order);
                self::assertSame($initialAttempt + 1, $stop->sendAttempt);
                for ($turn = 0; $turn < 64 && !$stop->sent; ++$turn) {
                    $this->network->within('b', $loop->tick(...));
                    $this->network->run();
                }
                self::assertTrue($stop->sent);
                $positioned = $stop->positionedSession;
                self::assertSame($current, $positioned->get());
                $replacementRequests = $open->getValue($requests)[spl_object_id($current)];
                self::assertCount(1, $replacementRequests);
                $replacement = reset($replacementRequests);
                self::assertNotSame($first->requestId, $replacement->id);
                $replacementPosition = $replacement->sequence;
                self::assertNotNull($replacementPosition);
                self::assertCount(1, $batches);
                self::assertSame($expired, $batches->bottom());

                $requests->bind($loop);
                for ($turn = 0; $turn < 64 && $requests->hasPending(); ++$turn) {
                    $this->network->within('b', $loop->tick(...));
                }
                self::assertFalse($requests->hasPending());
                self::assertTrue($stop->sent);
                self::assertSame($initialAttempt + 1, $stop->sendAttempt);
                self::assertSame($positioned, $stop->positionedSession);
                self::assertSame($order, $stop->order);
                self::assertSame($replacement, $open->getValue($requests)[spl_object_id($current)][$replacement->id]);
                self::assertSame($replacementPosition, $replacement->sequence);
                self::assertTrue($cleanup->hasPending());
                $cleanup->bind($loop);
                $route->release('a');
            }
            $writer = $leader->workingFreezeSession('a')->writer();
            for ($turn = 0; $turn < 64 && ($loop->hasReadyWork() || $writer->hasPendingWrite()); ++$turn) {
                $this->network->within('b', $loop->tick(...));
                $this->network->run();
            }
            self::assertFalse($loop->hasReadyWork());
            self::assertFalse($writer->hasPendingWrite());
            if ($change === 'new start') {
                self::assertFalse($stop->sent);
            }
            $this->network->run();
            $retries = array_values(array_filter($route->deliveredFrames('b'),
                static fn (string $wire): bool => PeerDTO::fromWire($wire) instanceof PeerStopAgentDTO));
            if ($change === 'same session') {
                self::assertSame($stops[0], array_shift($retries));
            }
            self::assertCount($change === 'new start' ? 0 : 1, $retries);
            if ($retries !== []) {
                self::assertEquals($stop->order, PeerDTO::fromWire($retries[0]));
                $repeat = PeerRequestWire::envelopeOf(json_decode($retries[0], true, flags: JSON_THROW_ON_ERROR));
                self::assertNotSame($first->requestId, $repeat->requestId);
                if ($change === 'superseded') {
                    self::assertFalse($cleanup->hasPending());
                    self::assertEquals($order, PeerDTO::fromWire($retries[0]));
                    self::assertSame($replacement->id, $repeat->requestId);
                    $sequence = json_decode($retries[0], true, flags: JSON_THROW_ON_ERROR)[PeerSessionWire::FIELD_SEQUENCE];
                    self::assertSame($replacementPosition, $sequence);
                }
                if (in_array($change, ['new session', 'callback first', 'superseded'], true)) {
                    $ordered = array_values(array_filter(array_map(PeerDTO::fromWire(...), $route->deliveredFrames('b')),
                        static fn (PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO
                            || ($frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::RtClaimRefusals)));
                    self::assertInstanceOf(PeerTopicSnapshotDTO::class, $ordered[0]);
                    self::assertEquals($stop->order, $ordered[1]);
                }
            }
        } finally {
            $this->network->within('b', $leader->detachEventLoop(...));
            $loop->close();
        }
    }

    public function testAHostedSnapshotLeavesThePositionedRefusalStopToItsReply(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $leader = $this->network->server('b');
        $old = $leader->activeLinkSnapshot()['a']->nodeSession();
        $placementPort = new ReflectionProperty(PeerServer::class, 'placement');
        $placement = new ClusterPlacement('b', $leader, $this->createStub(PlacementExecutor::class));
        $placementPort->setValue($leader, $placement);
        $leader->registerHostedAgentsTopic($placement, rejoinStops: true);
        $leader->registerPlacementViewTopic($placement);
        $placement->openHostedStopSession($old);
        new ReflectionProperty(ClusterPlacement::class, 'isLeader')->setValue($placement, true);
        new ReflectionProperty(ClusterPlacement::class, 'leaderTerm')->setValue($placement, 1);
        $agent = HilosAgentType::HILOS_ANALYTICS_JOURNAL;
        $record = new PlacementRecord($agent, null, 'a', PlacementState::Started, placementId: new PlacementId('b', 1, 1));
        $refusal = new RtClaimRefusal('rows', [], $agent, null, $agent, 'c', 'holder', 1);
        $first->cut();
        $this->network->run();
        $loop = new EventLoop();
        try {
            $this->network->within('b', static function () use ($leader, $placement, $agent, $record, $refusal, $loop): void {
                $leader->attachEventLoop($loop);
                $leader->publishLeadership(1, true);
                $placement->registry()->put($record);
                $route = $leader->rtClaimRefusalStopRoute('a');
                $leader->publishRtClaimRefusals('a', [$refusal]);
                $placement->refusePlacement($agent, null, 'a', sendRefusedStop: $route);
            });
            $stops = new ReflectionProperty(ClusterPlacement::class, 'peerStops');
            $stop = $stops->getValue($placement)[$agent];
            self::assertTrue($stop->sent);
            self::assertLessThan($old->session->counters()->sent, $old->session->writtenThrough());
            $attempt = $stop->sendAttempt;
            $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($leader);
            $open = new ReflectionProperty($requests, 'open');
            $originalRequests = $open->getValue($requests)[spl_object_id($old)];
            self::assertCount(1, $originalRequests);
            $original = reset($originalRequests);
            self::assertSame($old->session->counters()->sent, $original->sequence);
            $cleanup = new ReflectionProperty($placement, 'peerCleanup')->getValue($placement);
            $requests->bind(null);
            $cleanup->bind(null);
            $this->network->outlast('a', 'b');
            $fresh = $this->network->link('a', 'b');
            $current = $this->finishStopRoute($leader, $loop);
            self::assertNotSame($old, $current);
            self::assertSame($old->remoteStart, $current->remoteStart);
            self::assertTrue($requests->hasPending());
            self::assertSame($attempt, $stop->sendAttempt);
            $snapshot = array_find(array_map(PeerDTO::fromWire(...), $fresh->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::HostedAgents);
            self::assertInstanceOf(PeerTopicSnapshotDTO::class, $snapshot);
            $follower = $this->network->server('a');
            $executor = $this->createStub(PlacementExecutor::class);
            $executor->method('revokePlacement')->willReturnCallback(
                static fn (string $type, ?string $index, ?Closure $stopped) => $stopped?->__invoke(),
            );
            $host = new ClusterPlacement('a', $follower, $executor);
            new ReflectionProperty(ClusterPlacement::class, 'hosted')->setValue($host, [$agent => $record]);
            $this->network->within('a', fn () => new ReflectionMethod(ClusterPlacement::class, 'answerTo')->invoke($host, 'b', 1));
            $placementPort->setValue($follower, $host);
            $hosted = new PeerTopicSnapshotDTO(PeerTopicName::HostedAgents, 1, new HostedAgentsPicture([
                new PeerPlacedAgentEntry($agent, null, placementId: $record->placementId),
            ], null));
            $fresh->hold('a');
            $requests->bind($loop);
            $this->drainStopWire($current, $loop);
            self::assertFalse($requests->hasPending());
            self::assertSame($attempt, $stop->sendAttempt);
            $requests->bind(null);
            $cleanup->bind($loop);
            $this->drainStopWire($current, $loop);
            self::assertSame($attempt + 1, $stop->sendAttempt);
            self::assertTrue($stop->sent);
            self::assertSame($current, $stop->positionedSession->get());
            $positioned = $stop->sendAttempt;
            $fresh->release('a');
            $this->network->run();
            $publicationOrder = array_values(array_filter(array_map(PeerDTO::fromWire(...), $fresh->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerStopAgentDTO
                    || ($frame instanceof PeerTopicSnapshotDTO
                        && in_array($frame->topic, [PeerTopicName::RtClaimRefusals, PeerTopicName::HostedAgents], true))));
            self::assertCount(3, $publicationOrder);
            self::assertInstanceOf(PeerTopicSnapshotDTO::class, $publicationOrder[0]);
            self::assertSame(PeerTopicName::RtClaimRefusals, $publicationOrder[0]->topic);
            self::assertEquals($snapshot, $publicationOrder[1]);
            self::assertEquals($stop->order, $publicationOrder[2]);
            $sent = array_values(array_filter($fresh->deliveredFrames('b'),
                static fn (string $wire): bool => PeerDTO::fromWire($wire) instanceof PeerStopAgentDTO));
            self::assertCount(1, $sent);
            $request = PeerRequestWire::envelopeOf(json_decode($sent[0], true, flags: JSON_THROW_ON_ERROR));
            self::assertNotSame($original->id, $request->requestId);
            $done = array_find(array_map(PeerDTO::fromWire(...), $fresh->deliveredFrames('a')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO && $frame->requestId === $request->requestId);
            self::assertEquals(new PeerRequestOutcomeDTO($request->requestId, DeliveryOutcome::Done, reply: $stop->order->stoppedStatus()), $done);
            self::assertSame($stop, $stops->getValue($placement)[$agent]);
            self::assertTrue($requests->hasPending());
            self::assertArrayNotHasKey($request->requestId, $open->getValue($requests)[spl_object_id($current)] ?? []);

            $fresh->hold('b');
            $this->network->within('a', fn () => $follower->sendToNode('b', $hosted));
            $this->drainStopWire($current, $loop);
            self::assertEquals($hosted->picture, $current->placementTopic(PeerTopicName::HostedAgents)->freshPicture());
            self::assertSame($stop, $stops->getValue($placement)[$agent]);
            self::assertTrue($requests->hasPending());
            self::assertSame(5, $current->session->receivedThrough());
            $requests->bind($loop);
            $this->network->run();
            $this->network->within('b', $loop->tick(...));
            self::assertArrayNotHasKey($agent, $stops->getValue($placement));
            self::assertSame($positioned, $stop->sendAttempt);
            self::assertSame(PlacementState::Refused, $placement->registry()->get($agent)?->state);
        } finally {
            $this->network->within('b', $leader->detachEventLoop(...));
            $loop->close();
        }
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false, 'publication'], 'an ordinary Stop still awaiting publication')]
    #[TestWith([false, false, 'expiry'], 'a numbered ordinary Stop expires before handoff')]
    public function testAPolicyStopWaitsForItsRefusalAndCurrentAuthority(
        bool $learnOrder, bool $loseAuthority, ?string $ordinaryWait = null,
    ): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $leader = $this->network->server('b');
        $held = $leader->activeLinkSnapshot()['a']->nodeSession();
        $leader->setRtSyncStreamWake(static function (): void {});
        $placement = new ClusterPlacement('b', $leader, $this->createStub(PlacementExecutor::class));
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($leader, $placement);
        $publisher = $leader->registerHostedAgentsTopic($placement, rejoinStops: true);
        $leader->registerPlacementViewTopic($placement);
        $placement->openHostedStopSession($held);
        $this->network->within('b', static function () use ($placement, $leader, $held, $ordinaryWait): void {
            $leader->publishLeadership(2, true);
            $placement->onBecameLeader(hrtime(true) / 1e9, 2);
            if ($ordinaryWait === 'publication') {
                $leader->startPlacementTopic($held, PeerTopicName::HostedAgents);
            }
        });
        $this->network->run();
        $agent = HilosAgentType::HILOS_ANALYTICS_JOURNAL;
        $order = new PlacementId('b', 1, 1);
        $refusal = new RtClaimRefusal('rows', [], $agent, null, $agent, 'c', 'holder', 2);
        $follower = $this->network->server('a');
        $incoming = $follower->activeLinkSnapshot()['b']->nodeSession();
        $executor = new FakePlacementExecutor();
        $host = new ClusterPlacement('a', $follower, $executor);
        $record = new PlacementRecord($agent, null, 'a', PlacementState::Started, placementId: $order);
        new ReflectionProperty(ClusterPlacement::class, 'hosted')->setValue($host, [$agent => $record]);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($follower, $host);
        $this->network->within('a', static fn () => new ReflectionMethod(ClusterPlacement::class, 'answerTo')->invoke($host, 'b', 2));
        $stops = new ReflectionProperty(ClusterPlacement::class, 'peerStops');
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $appClass->setValue(null, PeerRtClaimsRestartApp::class);
        try {
            $this->network->within('b', static function () use ($held): void {
                $held->rtSyncStream()->send(new RtSyncCreatedSignalData('rows', 'row', ['id' => 'row']), 'b');
            });
            $position = $held->session->counters()->sent;
            $publication = null;
            if (!$learnOrder) {
                $this->network->within('b', static function () use ($leader, $agent, $order): void {
                    $status = PeerAgentStatusDTO::started($agent, null, 1, $order, 2);
                    $leader->sendToNode('a', new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $status));
                });
                $this->network->run();
                $position = $held->session->counters()->sent;
                if ($ordinaryWait === 'publication') {
                    $publication = $this->network->within('b', static fn () => $leader->captureBroadcastDelivery(
                        static fn () => $publisher->publish(
                            new HostedAgentsChange(new HostedAgentRemoval($agent, null, null)), [PeerLink::orderAgentId($agent, null)],
                        ),
                    ));
                }
                $this->network->within('b', static function () use ($placement, $agent, $record): void {
                    $placement->registry()->put($record);
                    $placement->restartElsewhere($agent, null, 'a', 'c', direct: true);
                });
                $ordinary = $stops->getValue($placement)[$agent];
                $ordinaryAttempt = $ordinary->sendAttempt;
                self::assertSame($position + ($publication === null ? 1 : 0), $held->session->counters()->sent);
            }
            $this->network->within('b', static function () use ($leader, $placement, $refusal, $agent): void {
                $route = $leader->rtClaimRefusalStopRoute('a');
                $leader->publishRtClaimRefusals('a', [$refusal]);
                $placement->refusePlacement($agent, null, 'a', sendRefusedStop: $route);
            });
            if ($publication !== null) {
                $loop = new EventLoop();
                try {
                    $this->network->within('b', static function () use ($leader, $loop, $publication): void {
                        $leader->attachEventLoop($loop);
                        foreach ($publication as $_) {
                        }
                        $loop->tick();
                    });
                    $this->network->run();
                } finally {
                    $this->network->within('b', $leader->detachEventLoop(...));
                    $loop->close();
                }
            }
            if ($learnOrder) {
                self::assertNull($placement->registry()->get($agent)?->placementId);
                self::assertArrayNotHasKey($agent, $stops->getValue($placement));
                $this->network->within('a', fn () => $this->network->server('a')->sendToNode(
                    'b', new PeerTopicSnapshotDTO(
                        PeerTopicName::HostedAgents, 1, new HostedAgentsPicture([new PeerPlacedAgentEntry($agent, null, placementId: $order)], null),
                    ),
                ));
                $this->network->run();
                $this->network->within('b', static fn () => $placement->tick(1000.0));
            }
            $this->network->run();
            $refused = $placement->registry()->get($agent);
            self::assertSame(PlacementState::Refused, $refused?->state);
            self::assertEquals($order, $refused->placementId);
            $stop = $stops->getValue($placement)[$agent];
            self::assertSame($ordinary ?? $stop, $stop);
            self::assertTrue($stop->sent);

            $ordered = static fn (): array => array_values(array_filter(
                array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $pipe->deliveredFrames('b')),
                static fn (array $header): bool => $header[PeerDTO::TYPE] === PeerStopAgentDTO::MESSAGE_TYPE
                    || ($header[PeerDTO::TYPE] === PeerTopicChangeDTO::MESSAGE_TYPE
                        && $header[PeerTopicChangeDTO::FIELD_TOPIC] === PeerTopicName::RtClaimRefusals->value),
            ));
            $outcomes = static fn (): array => array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('a')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO));
            $dependentFirst = $learnOrder || $publication !== null;
            $types = $dependentFirst ? [PeerTopicChangeDTO::MESSAGE_TYPE, PeerStopAgentDTO::MESSAGE_TYPE]
                : [PeerStopAgentDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE];
            $beforeRt = $ordered();
            self::assertSame($types, array_column($beforeRt, PeerDTO::TYPE));
            $firstStop = $beforeRt[$dependentFirst ? 1 : 0];
            $first = PeerRequestWire::envelopeOf($firstStop);
            self::assertNotNull($first);
            self::assertSame($dependentFirst && !$learnOrder ? 2 : 1, $first->requestId);
            self::assertSame($dependentFirst ? $position + 2 + ($publication !== null ? 1 : 0) : $position + 1,
                $firstStop[PeerSessionWire::FIELD_SEQUENCE]);
            self::assertSame(1, $firstStop[PeerSessionWire::FIELD_AFTER]);
            self::assertSame($stop->order->stopId, $firstStop[PeerStopAgentDTO::FIELD_STOP_ID]);
            self::assertSame($order->toArray(), $firstStop[PeerStopAgentDTO::FIELD_PLACEMENT_ID]);
            if (!$dependentFirst) {
                self::assertSame($ordinaryAttempt, $stop->sendAttempt);
            }
            self::assertSame(0, $incoming->rtSyncStream()->incomingCompletedThrough());
            self::assertSame([], $executor->revoked);
            self::assertSame([], $outcomes());

            if ($loseAuthority) {
                $this->network->within('b', static function () use ($leader, $placement): void {
                    $placement->onLostLeadership();
                    $leader->publishLeadership(2, false);
                });
                $this->network->run();
                self::assertFalse($this->network->within('a', static fn () => $host->acceptsLeaderCommand('b', 2)));
                self::assertSame(0, $incoming->rtSyncStream()->incomingCompletedThrough());
                self::assertSame([], $executor->revoked);
            } elseif ($ordinaryWait === 'expiry') {
                $this->requestNowMs = $first->deadlineAtMs;
            }
            $this->network->within('b', static fn () => $held->rtSyncStream()->pump(new RtWorkBudget()));
            $this->network->run();
            self::assertSame(1, $incoming->rtSyncStream()->incomingCompletedThrough());
            if ($loseAuthority) {
                self::assertSame([], $executor->revoked);
                self::assertEquals([new PeerRequestOutcomeDTO($first->requestId, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)],
                    $outcomes());
                return;
            }
            if ($ordinaryWait === 'expiry') {
                $afterRt = $ordered();
                self::assertSame([...$types, PeerStopAgentDTO::MESSAGE_TYPE], array_column($afterRt, PeerDTO::TYPE));
                $retry = PeerRequestWire::envelopeOf($afterRt[2]);
                self::assertSame($first->requestId + 1, $retry->requestId);
                self::assertGreaterThan($first->deadlineAtMs, $retry->deadlineAtMs);
                self::assertSame($stop->order->stopId, $afterRt[2][PeerStopAgentDTO::FIELD_STOP_ID]);
                self::assertEquals([
                    new PeerRequestOutcomeDTO($first->requestId, DeliveryOutcome::Expired),
                    new PeerRequestOutcomeDTO($retry->requestId, DeliveryOutcome::Done, reply: $stop->order->stoppedStatus()),
                ], $outcomes());
            } else {
                self::assertSame($beforeRt, $ordered());
                self::assertEquals([new PeerRequestOutcomeDTO($first->requestId, DeliveryOutcome::Done, reply: $stop->order->stoppedStatus())],
                    $outcomes());
            }
            self::assertSame([[$agent, null]], $executor->revoked);
            self::assertArrayNotHasKey($agent, $stops->getValue($placement));
        } finally {
            $appClass->setValue(null, $previousApp);
        }
    }

    #[TestWith([false], 'same declared Stop')]
    #[TestWith([true], 'next placement retires an old Stop')]
    public function testARejoinOnlyReplaysCurrentRefusalStops(bool $replace): void
    {
        $leader = $this->network->server('b');
        $placement = new ClusterPlacement('b', $leader, $this->createStub(PlacementExecutor::class));
        $leader->registerHostedAgentsTopic($placement, rejoinStops: true);
        $leader->registerPlacementViewTopic($placement);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($leader, $placement);
        $this->network->within('b', static function () use ($leader, $placement): void {
            $leader->publishLeadership(1, true);
            $placement->onBecameLeader(1000.0, 1);
        });
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $old = $leader->activeLinkSnapshot()['a']->nodeSession();
        $pipe->cut();
        $this->network->run();

        $order = new PlacementId('b', 1, 1);
        $refusal = new RtClaimRefusal('rows', [], 'replica', null, 'replica', 'c', 'holder', 1);
        $this->network->within('b', static function () use ($leader, $placement, $order, $refusal): void {
            $placement->registry()->put(new PlacementRecord('replica', null, 'a', PlacementState::Started, placementId: $order));
            $route = $leader->rtClaimRefusalStopRoute('a');
            $leader->publishRtClaimRefusals('a', [$refusal]);
            $placement->refusePlacement('replica', null, 'a', sendRefusedStop: $route);
        });
        $pending = new ReflectionProperty(ClusterPlacement::class, 'peerStops');
        $stop = $pending->getValue($placement)['replica'];
        self::assertTrue($stop->sent);
        self::assertLessThan($old->session->counters()->sent, $old->session->writtenThrough());

        if ($replace) {
            $replacement = new PlacementId('b', 1, 2);
            $placement->registry()->put(new PlacementRecord('replica', null, 'b', PlacementState::Started, placementId: $replacement));
            self::assertArrayNotHasKey('replica', $pending->getValue($placement));
        }
        $this->network->outlast('a', 'b');
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($old, $leader->activeLinkSnapshot()['a']->nodeSession());
        $ordered = array_values(array_filter($fresh->deliveredFrames('b'), static function (string $wire): bool {
            $frame = PeerDTO::fromWire($wire);
            return $frame instanceof PeerStopAgentDTO
                || ($frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::RtClaimRefusals);
        }));
        self::assertCount($replace ? 1 : 2, $ordered);
        self::assertEquals(
            new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 2, new RtClaimRefusalsPicture([$refusal])),
            PeerDTO::fromWire($ordered[0]),
        );
        if (!$replace) {
            self::assertEquals($stop->order, PeerDTO::fromWire($ordered[1]));
            self::assertNotNull(PeerRequestWire::envelopeOf(json_decode($ordered[1], true, flags: JSON_THROW_ON_ERROR)));
            self::assertSame($stop, $pending->getValue($placement)['replica']);
        }
    }

    /**
     * @param PeerServer $leader Leader with the deferred Stop work parked
     * @param EventLoop $loop Leader's native dispatch loop
     * @return PeerNodeSession Exact route after both sides have accepted the bootstrap
     */
    private function finishStopRoute(PeerServer $leader, EventLoop $loop): PeerNodeSession
    {
        $this->network->run();
        $follower = $this->network->server('a');
        for ($turn = 0; $turn < 64; ++$turn) {
            $held = $leader->workingFreezeSession('a');
            $other = $follower->workingFreezeSession('b');
            if ($held !== null && $other !== null
                && $leader->freezePicture($held) !== null && $follower->freezePicture($other) !== null
                && $held->session->counters()->acknowledged === $other->session->receivedThrough()
                && $other->session->counters()->acknowledged === $held->session->receivedThrough()
                && !$loop->hasReadyWork()) {
                self::assertSame($held->writer(), $leader->activeLinkSnapshot()['a']);
                return $held;
            }
            $this->network->within('b', $loop->tick(...));
            $this->network->run();
        }
        self::fail('The selected Stop route must complete its bootstrap');
    }

    /**
     * @param PeerNodeSession $held Exact working Stop route
     * @param EventLoop $loop Leader's native dispatch loop
     */
    private function drainStopWire(PeerNodeSession $held, EventLoop $loop): void
    {
        $this->network->run();
        $writer = $held->writer();
        for ($turn = 0; $turn < 64 && ($loop->hasReadyWork() || $writer->hasPendingWrite()); ++$turn) {
            $this->network->within('b', $loop->tick(...));
            $this->network->run();
        }
        self::assertFalse($loop->hasReadyWork());
        self::assertFalse($writer->hasPendingWrite());
    }

    /**
     * @param list<RtClaimRefusal> $applied Decisions applied by the follower
     * @param ?PlacementExecutor $executor Optional observer of ordinary Stop execution
     * @param list<string> $masters Consensus voters in this scenario
     */
    private function attachRestartFollower(array &$applied, ?PlacementExecutor $executor = null, array $masters = ['a', 'b', 'c']): void
    {
        $server = $this->network->server('a');
        $router = $this->network->within('a', static fn () => Hilos::$sr);
        $this->managerNode = 'a';
        $this->network->within('a', function () use ($server, $router, &$applied, $executor, $masters): void {
            $this->manager = new DaemonManagerRtSyncPeerTestManager();
            Hilos::$sr = $router;
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue($this->manager, [$server, $this->manager->workerServer]);
            new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($server, $this->manager);
            Hilos::$cluster->registerMembershipObserver($this->manager);
            $placement = new ClusterPlacement('a', $server, $executor ?? $this->createStub(PlacementExecutor::class));
            new ReflectionProperty(PeerServer::class, 'placement')->setValue($server, $placement);
            Hilos::$cluster->registerPlacement($placement);
            $this->installCoordinator('a', $masters);
            $sink = $this->createStub(RtClaimSink::class);
            $sink->method('applyRtClaimRefusal')->willReturnCallback(static function (RtClaimRefusal $refusal) use (&$applied): void {
                $applied[] = $refusal;
            });
            Hilos::$cluster->registerRtClaimSink($sink);
            $this->loop = new EventLoop();
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $this->loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->manager);
        });
    }

    /**
     * @param list<string> $masters Consensus voters in this scenario
     * @param int $savedTerm Term already on disk for this fixture
     */
    private function installCoordinator(string $node, array $masters = ['a', 'b', 'c'], int $savedTerm = 0): ClusterCoordinator
    {
        $server = $this->network->server($node);
        $coordinator = PeerTestVoting::coordinator(
            new ClusterConsensusConfig($node, $masters, intdiv(count($masters), 2) + 1, 1000, 1000, 100),
            $server,
            $this->createStub(LeadershipObserver::class),
            savedTerm: $savedTerm,
        );
        Hilos::$cluster->registerLeadership($coordinator);
        new ReflectionProperty(PeerServer::class, 'coordinator')->setValue($server, $coordinator);
        return $coordinator;
    }

    private function publishRestartRefusal(int $term = 1, string $holder = 'holder'): RtClaimRefusal
    {
        $type = HilosAgentType::HILOS_ANALYTICS_JOURNAL;
        $refusal = new RtClaimRefusal('rows', [], $type, null, $type, 'c', $holder, $term);
        $this->network->within('b', function () use ($refusal, $term): void {
            $leader = $this->network->server('b');
            $leader->publishLeadership($term, true);
            $leader->publishRtClaimRefusals('a', [$refusal]);
        });
        return $refusal;
    }

    private function sendRestart(string $id, string $origin = 'b', bool $inPlace = false): void
    {
        $this->network->within('b', function () use ($id, $origin, $inPlace): void {
            $frame = new PeerAgentRestartDTO($id, $origin, HilosAgentType::HILOS_ANALYTICS_JOURNAL, null, 'a', $inPlace);
            $this->network->server('b')->request('a', $frame, function (PeerRequestOutcome $outcome) use ($id, $frame): void {
                $this->restartOutcomes[$id][] = $outcome;
                if ($this->restartForwarder !== null) {
                    $restarts = new ReflectionProperty(DaemonManager::class, 'agentRestarts')->getValue($this->restartForwarder);
                    new ReflectionMethod(AgentRestarts::class, 'onForwardOutcome')->invoke($restarts, $frame, 'a', 'b', false, $outcome);
                }
            });
        });
    }

    private function attachRestartForwarder(): void
    {
        $this->network->within('b', function (): void {
            $router = Hilos::$sr;
            $this->restartForwarder = new DaemonManagerRtSyncPeerTestManager();
            Hilos::$sr = $router;
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue(
                $this->restartForwarder, [$this->network->server('b'), $this->restartForwarder->workerServer],
            );
        });
    }

    private function assertRestartOutcome(string $id, DeliveryOutcome $outcome, ?DeliveryRefusalReason $reason = null): void
    {
        self::assertEquals([new PeerRequestOutcome($outcome, $reason)], $this->restartOutcomes[$id] ?? [], $id);
    }

    private function heartbeatFromLeader(int $term = 1): void
    {
        $this->network->within('b', fn () => $this->network->server('b')->sendToNode('a', new PeerHeartbeatDTO($term, 'b', true)));
        $this->network->run();
    }

    private function advanceRefusalEffect(): int
    {
        return $this->network->within($this->managerNode, function (): int {
            $dispatcher = SignalDispatcherFixture::owner($this->manager);
            $state = new ReflectionMethod(SignalDispatcher::class, 'signalDispatchState')->invoke($dispatcher);
            $id = key($state->effects);
            self::assertNotNull($id);
            new ReflectionMethod(SignalDispatcher::class, 'advanceSignalEffect')->invoke($dispatcher, $id);
            return $id;
        });
    }

    private function activeRefusalCursor(SignalDispatch $parent, string $method): ?Generator
    {
        $continuations = new ReflectionProperty(SignalDispatch::class, 'continuations')->getValue($parent);
        $work = $continuations?->bottom();
        if ($work === null) {
            return null;
        }
        $reading = new ReflectionGenerator($work)->getExecutingGenerator();
        return new ReflectionGenerator($reading)->getFunction()->getName() === $method ? $reading : null;
    }

    /**
     * @param WeakReference<RtClaimRefusal> $rowDecision Decision whose keys are released first
     * @param WeakReference<RtClaimRefusal> $sibling Later decision in retirement order
     */
    private function assertPortionedRetirement(WeakReference $rowDecision, WeakReference $sibling, int $keys, int $released): void
    {
        for ($step = 0; $step < 4 * $keys && $rowDecision->get() !== null; ++$step) {
            $this->advanceRefusalEffect();
        }
        self::assertTrue($rowDecision->get() === null, 'Retirement has reached the row keys');
        for ($step = $released; $step < $keys; ++$step) {
            $this->advanceRefusalEffect();
            self::assertNotNull($sibling->get(), 'Each resumed step still owes the rest of the row keys');
        }
    }

    /** @return list<string> Requests that reached local worker IPC */
    private function tryLocalRestarts(PeerServer $leader): array
    {
        $agents = $this->createStub(AgentManagerDaemon::class);
        $agents->method('hasAgent')->willReturn(true);
        $agents->method('isAgentStarted')->willReturn(true);
        $restartWorker = $this->createStub(WorkerServer::class);
        $restartWorker->method('placedWorkerId')->willReturn(1);
        $restarted = [];
        $restartWorker->method('restartAgentHere')->willReturnCallback(static function (string $type) use (&$restarted): void {
            $restarted[] = $type;
        });
        $restarts = new AgentRestarts($agents, static fn () => $restartWorker, new CommandReplyOrigins(), static fn () => $leader);
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $appClass->setValue(null, PeerRtClaimsRestartApp::class);
        try {
            $this->network->within('b', static function () use ($restarts): void {
                foreach (['replica', 'independent'] as $type) {
                    $restarts->request(new CommandRequestDTO($type, 'agent:restart', [CommandConstants::FIELD_AGENT_TYPE => $type]));
                }
            });
        } finally {
            $appClass->setValue(null, $previousApp);
        }
        return $restarted;
    }

    private function receivedRefusalVersion(): RtClaimRefusalVersion
    {
        $follower = $this->network->server('a');
        $held = $follower->activeLinkSnapshot()['b']->nodeSession();
        return new ReflectionProperty(PeerServer::class, 'rtClaimRefusalVersions')->getValue($follower)[$held];
    }

    private function drainRestarts(int $portions = 16): void
    {
        $this->network->within('a', function () use ($portions): void {
            for ($portion = 0; $portion < $portions; ++$portion) {
                $this->manager->dispatch();
            }
        });
        $this->network->run();
        if ($this->restartForwarder !== null) {
            $this->network->within('b', $this->restartForwarder->dispatch(...));
            $this->network->run();
        }
    }

    /** @return list<PeerRequestOutcomeDTO> Exact numbered outcomes sent by the executing node */
    private function restartOutcomeFrames(ScriptedPeerPipe $pipe): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO));
    }

    /** @return list<CommandReplyDTO> Exact command results written to the origin's transport */
    private function restartReplies(ScriptedPeerPipe $pipe, string $sender = 'a'): array
    {
        $replies = [];
        foreach ($pipe->deliveredFrames($sender) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerCommandReplyDTO) {
                $replies[] = $frame->signal->data;
            }
        }
        return $replies;
    }

    /**
     * @param string $node Recipient with the placement authority check installed
     * @param list<RtClaimRefusal> $record Filled as the sink applies each decision
     */
    private function recordRefusalsOn(string $node, array &$record): void
    {
        $sink = $this->createStub(RtClaimSink::class);
        $sink->method('applyRtClaimRefusal')->willReturnCallback(static function (RtClaimRefusal $refusal) use (&$record): void {
            $record[] = $refusal;
        });
        $leadership = $this->createStubForIntersectionOfInterfaces([Leadership::class, ConsensusInspection::class]);
        $leadership->method('leaderId')->willReturn('b');
        $leadership->method('term')->willReturnCallback(fn (): int => $this->term);
        $placement = new ClusterPlacement($node, $this->network->server($node), $this->createStub(PlacementExecutor::class));
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($this->network->server($node), $placement);
        $this->network->within($node, static function () use ($sink, $leadership): void {
            Hilos::$cluster->registerRtClaimSink($sink);
            Hilos::$cluster->registerLeadership($leadership);
        });
    }

    /**
     * @param ScriptedPeerPipe $pipe Session traffic from the leader to this one recipient
     * @return list<PeerTopicSnapshotDTO|PeerTopicChangeDTO> Addressed publications, in order
     */
    private function refusalFrames(ScriptedPeerPipe $pipe): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('b')),
            static fn (PeerDTO $frame): bool => ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                && $frame->topic === PeerTopicName::RtClaimRefusals));
    }

    /** @param list<PeerRtClaimEntry> $claims Complete local publication */
    private function announce(string $node, array $claims): void
    {
        $this->network->within($node, fn () => $this->network->server($node)->announceRtClaims($claims));
    }

    /** @return list<PeerTopicSnapshotDTO|PeerTopicChangeDTO> Publications from A carried by this pipe */
    private function publications(ScriptedPeerPipe $pipe): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                && $frame->topic === PeerTopicName::RtClaims));
    }

    private function attachJudge(): DaemonManagerRtSyncPeerTestManager
    {
        $leadership = $this->createStubForIntersectionOfInterfaces([Leadership::class, ConsensusInspection::class]);
        $leadership->method('amLeader')->willReturnCallback(fn (): bool => $this->term > 0);
        $leadership->method('term')->willReturnCallback(fn (): int => $this->term);
        return $this->network->within('b', function () use ($leadership): DaemonManagerRtSyncPeerTestManager {
            $this->manager = new DaemonManagerRtSyncPeerTestManager();
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue($this->manager, [$this->network->server('b')]);
            $this->loop = new EventLoop();
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->manager, $this->loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->manager);
            Hilos::$cluster->registerLeadership($leadership);
            Hilos::$cluster->registerRtClaimSink($this->manager);
            return $this->manager;
        });
    }

    private function installRefusalExecutor(
        DaemonManagerRtSyncPeerTestManager $manager, PeerServer $leader, PlacementExecutor $executor,
    ): ClusterPlacement {
        return $this->network->within('b', static function () use ($manager, $leader, $executor): ClusterPlacement {
            new ReflectionProperty(DaemonManager::class, 'servers')->setValue($manager, [$leader, $manager->workerServer]);
            $placement = new ClusterPlacement('b', $leader, $executor);
            new ReflectionProperty(ClusterPlacement::class, 'isLeader')->setValue($placement, true);
            Hilos::$cluster->registerPlacement($placement);
            return $placement;
        });
    }

    private function elect(): void
    {
        ++$this->term;
        $this->network->within('b', function (): void {
            $this->network->server('b')->publishLeadership($this->term, true);
            $this->manager->onBecameLeader($this->term);
        });
        $this->network->run();
    }

    /** @return array<string, list<PeerRtClaimEntry>> Claims that survived judging */
    private function holdings(): array
    {
        $registry = new ReflectionProperty(DaemonManager::class, 'rtClaimRegistry')->getValue($this->manager);
        return new ReflectionProperty(RtClusterClaimRegistry::class, 'byNode')->getValue($registry);
    }

    /** @return Closure(): void Releases the effect ahead of the claims work */
    private function holdEffects(): Closure
    {
        $held = true;
        $this->network->within('b', function () use (&$held): void {
            SignalDispatcherFixture::queue($this->manager, static function () use (&$held): Generator {
                while ($held) {
                    yield;
                }
            });
        });
        return static function () use (&$held): void {
            $held = false;
        };
    }

    private function drainJudge(): void
    {
        $this->network->within('b', function (): void {
            for ($portion = 0; $portion < 16; ++$portion) {
                $this->manager->dispatch();
            }
        });
        $this->network->run();
    }
    /** @param string $stage Progress of a normal Restart request when its output port fails */
    #[TestWith(['before numbering'])]
    #[TestWith(['before offer'])]
    #[TestWith(['after offer'])]
    #[TestWith(['answered after resume'])]
    public function testRestartRequestSettlesOnItsOriginalPositionAfterAnAdmissionFailure(string $stage): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $leader = $this->network->server('b');
        $held = $leader->activeLinkSnapshot()['a']->nodeSession();
        $session = $held->session;
        $position = $session->nextPosition();
        $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($leader);
        $id = new ReflectionProperty($requests, 'lastId')->getValue($requests) + 1;
        $open = new ReflectionProperty($requests, 'open');
        $failure = new InvalidArgumentException('Restart output port failed');
        if ($stage === 'before numbering') {
            $leader->setPeerRefusalFactory(static function (PeerDTO $frame) use ($failure): ?Closure {
                if ($frame instanceof PeerAgentRestartDTO) {
                    throw $failure;
                }
                return null;
            });
        } else {
            $port = new ReflectionProperty(PeerSession::class, 'offer');
            $offer = $port->getValue($session);
            $port->setValue($session, static function (
                PeerSession $session, int $first, int $last, int $bytes, bool $paced, ?PeerPayloadSpan $span,
            ) use ($port, $offer, $failure, $stage): never {
                $port->setValue($session, $offer);
                if ($stage !== 'before offer') {
                    $offer($session, $first, $last, $bytes, $paced, $span);
                }
                throw $failure;
            });
        }

        $name = 'restart-once';
        $this->sendRestart($name);
        if ($stage === 'before numbering') {
            self::assertSame($position, $session->nextPosition());
            self::assertSame([], $open->getValue($requests)[spl_object_id($held)] ?? []);
            $this->network->run();
            $this->assertRestartOutcome($name, DeliveryOutcome::NotDelivered);
            return;
        }

        self::assertNull($held->writer());
        self::assertSame($position + 1, $session->nextPosition());
        self::assertSame($stage === 'before offer' ? $position - 1 : $position, $session->writtenThrough());
        $pending = $open->getValue($requests)[spl_object_id($held)];
        self::assertSame([$id], array_keys($pending));
        self::assertSame($position, $pending[$id]->sequence);
        self::assertSame([], $this->restartOutcomes[$name] ?? []);
        if ($stage === 'answered after resume') {
            $resumed = $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame($held, $leader->activeLinkSnapshot()['a']->nodeSession());
            $lines = array_values(array_filter($resumed->deliveredFrames('b'), static fn (string $line): bool =>
                PeerDTO::fromWire($line) instanceof PeerAgentRestartDTO));
            self::assertCount(1, $lines);
            $wire = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($position, $wire[PeerSessionWire::FIELD_SEQUENCE]);
            self::assertSame($id, PeerRequestWire::envelopeOf($wire)->requestId);
            self::assertEquals(
                [new PeerRequestOutcomeDTO($id, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)],
                $this->restartOutcomeFrames($resumed),
            );
            $this->assertRestartOutcome($name, DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
        } else {
            $this->network->within('b', static fn () => $session->end(PeerSessionEndReason::Silence));
            $this->network->run();
            $this->assertRestartOutcome($name, $stage === 'before offer' ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Unknown);
        }
        self::assertSame([], $open->getValue($requests)[spl_object_id($held)] ?? []);
    }

}


/** Agent declarations used on the executing node of the restart scenarios. */
abstract class PeerRtClaimsRestartApp extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_ANALYTICS_JOURNAL => [AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY],
        'replica' => [AgentRegistryKey::SCOPE => AgentScope::NODE],
        'independent' => [AgentRegistryKey::SCOPE => AgentScope::NODE],
    ];
}
