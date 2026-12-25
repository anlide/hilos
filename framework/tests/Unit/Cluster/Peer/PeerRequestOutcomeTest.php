<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Closure;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentFailureKey;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopicSession;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Topic\PlacementViewChange;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeEnableDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestWorkingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\PlacementVerdictSink;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Core\Daemon\AgentRestartDoor;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\Exception\EventLoopPollException;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Runtime\State\Item\HilosSessionRotation;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;
use Hilos\Tests\Unit\Cluster\Placement\RestartTestSink;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use WeakReference;

/** Peer request decisions cross the real numbered sessions on the scripted network. */
final class PeerRequestOutcomeTest extends TestCase
{
    use MembershipLeadershipFixture;

    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private int $senderMs = 100_000;
    private int $receiverMs = 100_000;
    /** @var list<PeerRequestOutcome> Decisions in sender callback order */
    private array $outcomes = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a', requestNowMs: fn (): int => $this->senderMs);
        $this->network->addNode('b', requestNowMs: fn (): int => $this->receiverMs);
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    private function ask(string $nodeId = 'b', int $term = 7): void
    {
        $this->sendRequest(new PeerPlacementRequestDTO('render', '9', $term), $nodeId);
    }

    /**
     * @param PeerDTO $frame Request payload
     * @param string $nodeId Receiving node
     * @param string $sender Asking node
     * @param ?Closure(int): PeerSendAdmission $onWorking Return path for work notices
     */
    private function sendRequest(PeerDTO $frame, string $nodeId = 'b', string $sender = 'a', ?Closure $onWorking = null): void
    {
        $this->network->within($sender, fn () => $this->network->server($sender)->request(
            $nodeId, $frame,
            function (PeerRequestOutcome $outcome): void {
                $this->outcomes[] = $outcome;
            },
            onWorking: $onWorking,
        ));
    }

    private function senderTimer(PeerServer $server): EventLoopTimer
    {
        $requests = new ReflectionProperty($server, 'requests')->getValue($server);
        $timer = new ReflectionProperty($requests, 'timer')->getValue($requests);
        self::assertInstanceOf(EventLoopTimer::class, $timer);
        return $timer;
    }

    private function requestExpiryMs(int $wireDeadlineMs): int
    {
        return $wireDeadlineMs + 65_000
            + Hilos::$env[EnvConstants::CLUSTER_CLOCK_SKEW_THRESHOLD_MS]->int()
            + Hilos::$env[EnvConstants::CLUSTER_LINK_TIMEOUT_MS]->int();
    }

    private function placement(?PlacementExecutor $executor = null, string $node = 'b', ?PlacementMesh $mesh = null): ClusterPlacement
    {
        if ($executor === null) {
            $executor = $this->createStub(PlacementExecutor::class);
            $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        }
        $placement = new ClusterPlacement($node, $mesh ?? $this->createStub(PlacementMesh::class), $executor);
        $this->network->within($node, static function () use ($placement): void {
            $placement->onBecameLeader(1000.0, 7);
            $placement->tick(1000.0);
        });
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($this->network->server($node), $placement);
        return $placement;
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDoneCarriesTheVerdictAfterImmediateOrDeferredPlacement(bool $deferred): void
    {
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', $deferred ? PlacementState::Placing : PlacementState::Started));
        $this->ask();
        self::assertSame([], $this->outcomes);
        $this->network->run();
        if ($deferred) {
            self::assertSame([], $this->outcomes);
            $this->network->within('b', fn () => $placement->onAgentStatus('host', PeerAgentStatusDTO::started('render', '9', 1)));
            $this->network->run();
        }
        self::assertEquals([new PeerRequestOutcome(
            DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7),
        )], $this->outcomes);
    }

    /** A placement verdict can take its original session's position after the loop is replaced. */
    public function testQueuedPlacementVerdictSurvivesEventLoopRebinding(): void
    {
        $placement = $this->placement();
        $record = new PlacementRecord('render', '9', 'host', PlacementState::Started);
        $placement->registry()->put($record);
        $server = $this->network->server('b');
        $session = $this->session('b', 'a');
        $firstLoop = new EventLoop();
        $nextLoop = new EventLoop();
        try {
            $this->network->within('b', fn () => $server->attachEventLoop($firstLoop));
            $release = $this->holdHostedSnapshot($session);
            $before = count($this->pipe->deliveredFrames('b'));
            $this->ask();
            $this->network->run();
            self::assertSame([], $this->outcomes);
            self::assertCount(1, $session->deferredReplies);
            self::assertSame(1, $this->pendingHostedTurns($session));

            $this->network->within('b', fn () => $server->attachEventLoop($nextLoop));
            self::assertSame($session, $this->session('b', 'a'));
            self::assertSame($record, $placement->registry()->get('render:9'));
            self::assertSame(1, $this->pendingHostedTurns($session));
            $this->network->within('b', $release);
            $this->network->within('b', $nextLoop->tick(...));
            $this->network->run();

            self::assertEquals([new PeerRequestOutcome(
                DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7),
            )], $this->outcomes);
            self::assertCount(0, $session->deferredReplies);
            self::assertSame(0, $this->pendingHostedTurns($session));
            $types = array_map(ScriptedPeerTransport::frameType(...), array_slice($this->pipe->deliveredFrames('b'), $before));
            self::assertSame([PeerTopicSnapshotDTO::MESSAGE_TYPE, PeerRequestOutcomeDTO::MESSAGE_TYPE], array_values(array_filter(
                $types, static fn (?string $type): bool => in_array($type, [PeerTopicSnapshotDTO::MESSAGE_TYPE, PeerRequestOutcomeDTO::MESSAGE_TYPE]),
            )));
        } finally {
            $this->network->within('b', $server->detachEventLoop(...));
            $firstLoop->close();
            $nextLoop->close();
        }
    }

    public function testQueuedPlacementVerdictUsesTheRestoredReservation(): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['host']);
        $placement = $this->placement(mesh: $mesh);
        $server = $this->network->server('b');
        $session = $this->session('b', 'a');
        $loop = new EventLoop();
        try {
            $this->network->within('b', fn () => $server->attachEventLoop($loop));
            $release = $this->holdHostedSnapshot($session);
            $before = $session->session->counters()->sent;
            $this->network->within('b', fn () => $placement->placeAgentOnNode('render', '9', 'host'));
            $first = $mesh->sent[0][1];
            self::assertInstanceOf(PeerPlaceAgentDTO::class, $first);
            $this->ask();
            $this->network->run();
            self::assertCount(1, $session->deferredReplies);
            self::assertSame(0, $this->pendingHostedTurns($session));

            $started = PeerAgentStatusDTO::started('render', '9', 1, $first->placementId, 7, workerStarted: true);
            $this->network->within('b', fn () => $mesh->completeRequest($first, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $started)));
            $record = $placement->registry()->get('render:9');
            self::assertSame(PlacementState::Started, $record?->state);
            self::assertSame(1, $this->pendingHostedTurns($session));
            self::assertSame($before, $session->session->counters()->sent);

            $this->network->within('b', fn () => $placement->placeAgentOnNode('render', '9', 'host'));
            $second = $mesh->sent[1][1];
            self::assertInstanceOf(PeerPlaceAgentDTO::class, $second);
            self::assertSame($second->placementId, $placement->registry()->get('render:9')?->placementId);
            $this->network->within('b', fn () => $mesh->completeRequest($second, new PeerRequestOutcome(DeliveryOutcome::Expired)));
            self::assertSame($record, $placement->registry()->get('render:9'));
            self::assertSame($session, $this->session('b', 'a'));
            self::assertSame(1, $this->pendingHostedTurns($session));
            self::assertCount(1, $session->deferredReplies);
            self::assertSame($before, $session->session->counters()->sent);
            self::assertSame([], $this->outcomes);

            $this->network->within('b', $release);
            $this->network->within('b', $loop->tick(...));
            $this->network->run();

            self::assertEquals([new PeerRequestOutcome(
                DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7),
            )], $this->outcomes);
            self::assertSame($before + 2, $session->session->counters()->sent);
            self::assertSame(0, $this->pendingHostedTurns($session));
            self::assertCount(0, $session->deferredReplies);
        } finally {
            $this->network->within('b', $server->detachEventLoop(...));
            $loop->close();
        }
    }

    /**
     * @param bool $hostDeparts Whether numbering first rejects the offers before the host returns
     */
    #[TestWith([false], 'the offers are still current')]
    #[TestWith([true], 'the host returns after the offers are declined')]
    public function testRepeatedPlacementOffersShareOnePendingTurnPerRequest(bool $hostDeparts): void
    {
        $placement = $this->placement();
        $record = new PlacementRecord('render', '9', 'host', PlacementState::Started);
        $placement->registry()->put($record);
        $server = $this->network->server('b');
        $session = $this->session('b', 'a');
        $loop = new EventLoop();
        try {
            $this->network->within('b', fn () => $server->attachEventLoop($loop));
            $release = $this->holdHostedSnapshot($session);
            $firstPosition = $session->session->counters()->sent;
            $answers = [];
            foreach (['first', 'second'] as $index => $request) {
                $this->network->within('a', function () use ($request, &$answers): void {
                    $this->network->server('a')->request('b', new PeerPlacementRequestDTO('render', '9', 7),
                        static function (PeerRequestOutcome $outcome) use ($request, &$answers): void {
                            $answers[$request][] = $outcome;
                        });
                });
                $this->network->run();
                self::assertSame([], $answers);
                self::assertCount($index + 1, $session->deferredReplies);
                self::assertSame($index + 1, $this->pendingHostedTurns($session));
                self::assertSame($firstPosition, $session->session->counters()->sent);
            }

            if ($hostDeparts) {
                $this->network->within('b', fn () => $placement->noteNodeOffline('host', 1001.0));
            }
            $this->network->within('b', $release);
            $this->network->within('b', $loop->tick(...));
            if ($hostDeparts) {
                self::assertSame($firstPosition + 1, $session->session->counters()->sent);
                self::assertSame(0, $this->pendingHostedTurns($session));
                self::assertCount(2, $session->deferredReplies);
                self::assertSame($record, $placement->registry()->get('render:9'));
                $this->network->within('b', fn () => $placement->noteNodeOnline('host', 1001.2));
            }
            $this->network->run();

            $placed = new PeerRequestOutcome(
                DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7),
            );
            self::assertEquals(['first' => [$placed], 'second' => [$placed]], $answers);
            self::assertSame($firstPosition + 3, $session->session->counters()->sent);
            self::assertCount(0, $session->deferredReplies);
            self::assertSame(0, $this->pendingHostedTurns($session));
        } finally {
            $this->network->within('b', $server->detachEventLoop(...));
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFinalPlacementDiagnosisAnswersTheLiveSession(bool $claimRefused): void
    {
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $this->ask();
        $this->network->run();
        self::assertSame([], $this->outcomes);
        $this->network->within('b', static function () use ($placement, $claimRefused): void {
            if ($claimRefused) {
                $placement->refusePlacement('render', '9', 'host');
            } else {
                $placement->noteNodeOffline('host', 1000.0);
                $placement->tick(1100.0);
            }
        });
        $this->network->run();
        self::assertCount(1, $this->outcomes);
        $outcome = $this->outcomes[0];
        self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
        self::assertSame($claimRefused ? PlacementState::Refused : PlacementState::Unplaced, $outcome->reply->state);
        self::assertSame($claimRefused ? 'the agent was refused an RT claim another node already holds' : 'no online node to place the agent on',
            $outcome->reply->reason);
        self::assertSame(7, $outcome->reply->authorityTerm);
        self::assertFalse($this->pipe->isCut());
    }

    public function testStoppedPlacementServesOnlyDemandFromSurvivingSessions(): void
    {
        $this->network->addNode('c', requestNowMs: static fn (): int => 100_000);
        $survivingPipe = $this->network->link('c', 'b');
        $this->network->run();
        $placement = $this->placement();
        $placing = new PlacementRecord('render', '9', 'host', PlacementState::Placing);
        $placement->registry()->put($placing);
        $surviving = [];
        $this->network->within('c', function () use (&$surviving): void {
            $this->network->server('c')->request('b', new PeerPlacementRequestDTO('render', '9', 7),
                static function (PeerRequestOutcome $outcome) use (&$surviving): void {
                    $surviving[] = $outcome;
                });
        });
        $stop = fn () => $placement->onAgentStatus('host', PeerAgentStatusDTO::stopped('render', '9'));
        $this->endAskingSession();
        $session = $this->session('b', 'c');
        $survivingPipe->cut();
        $this->network->run();
        $this->network->link('c', 'b');
        $this->network->run();
        self::assertSame($session, $this->session('b', 'c'));
        $this->network->link('a', 'b');
        $this->network->run();
        $this->endAskingSession();
        $this->network->within('b', $stop);
        $this->network->run();
        self::assertCount(1, $surviving);
        self::assertSame(DeliveryOutcome::Done, $surviving[0]->outcome);
        self::assertSame(PlacementState::Unplaced, $surviving[0]->reply->state);

        $placement->registry()->put($placing);
        $this->network->link('a', 'b');
        $this->network->run();
        $this->endAskingSession();
        $this->network->within('b', $stop);
        $this->network->run();
        self::assertNull($placement->registry()->get('render:9'));
        self::assertCount(1, $surviving);
    }

    private function endAskingSession(): void
    {
        $this->ask();
        $this->ask();
        $this->network->run();
        $ended = $this->session('b', 'a');
        self::assertCount(2, $ended->deferredReplies);
        $this->network->within('b', static fn () => $ended->session->end(PeerSessionEndReason::PeerEnded));
        $this->network->run();
        self::assertCount(0, $ended->deferredReplies);
    }

    public function testWrongTermRefusesWithoutBreakingTheSession(): void
    {
        $this->placement();
        $this->ask(term: 8);
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $this->outcomes);
        self::assertFalse($this->pipe->isCut());
    }

    public function testPlaceWithoutAReceiverReturnsNotLeader(): void
    {
        $this->sendRequest(new PeerPlaceAgentDTO('render', '9', new PlacementId('a', 7, 1)));
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $this->outcomes);
    }

    public function testAPlaceAcceptedBeforeItsDeadlineWaitsForItsWorker(): void
    {
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = true;
        $host = $this->placeHost($executor);
        $order = new PlacementId('a', 7, 2);
        $this->sendRequest(new PeerPlaceAgentDTO('render', '9', $order));
        $this->network->run();
        self::assertCount(1, $this->session('b', 'a')->deferredReplies);
        self::assertSame([], $this->outcomes);

        $old = new PlacementId('a', 7, 1);
        $this->sendRequest(new PeerPlaceAgentDTO('render', '9', $old));
        $this->network->run();
        $superseded = PeerAgentStatusDTO::failed('render', '9', 'superseded by a newer order', placementId: $old, authorityTerm: 7);
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done, reply: $superseded)], $this->outcomes);
        self::assertSame([['render', '9']], $executor->executed);

        $this->receiverMs += PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS;
        $executor->seatedWorkerId = 1;
        $this->network->within('b', static fn () => $host->noteAgentStarted('render', '9', placementId: $order));
        $this->network->run();
        $started = PeerAgentStatusDTO::started('render', '9', 1, $order, 7, workerStarted: true);
        self::assertCount(2, $this->outcomes);
        self::assertEquals(new PeerRequestOutcome(DeliveryOutcome::Done, reply: $started), $this->outcomes[1]);
        self::assertCount(0, $this->session('b', 'a')->deferredReplies);
    }

    public function testPlaceReplyWithdrawalKeepsTheOrderAndItsLaterHostedWorkerProof(): void
    {
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = true;
        $host = $this->placeHost($executor);
        $this->startHostedFacts('b', 'a', $host);
        $order = new PlacementId('a', 7, 1);
        $this->sendRequest(new PeerPlaceAgentDTO('render', '9', $order));
        $this->network->run();
        $receiver = $this->session('b', 'a');
        $sender = $this->session('a', 'b');
        self::assertCount(1, $receiver->deferredReplies);
        $this->pipe->cut();
        $this->network->run();
        $this->network->within('b', static fn () => $receiver->session->end(PeerSessionEndReason::PeerEnded));
        $this->network->within('a', static fn () => $sender->session->end(PeerSessionEndReason::Silence));
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        self::assertCount(0, $receiver->deferredReplies);
        self::assertSame($order->sequence, $host->localPlacementId('render:9')?->sequence);

        $executor->seatedWorkerId = 1;
        $this->network->within('b', static function () use ($host, $order): void {
            self::assertTrue($host->isLocalPlacementCurrent('render:9', $order));
            $host->noteAgentStarted('render', '9', placementId: $order);
        });
        $this->network->run();
        $frames = $fresh->deliveredFrames('b');
        $facts = array_values(array_filter(array_map(PeerDTO::fromWire(...), $frames),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicChangeDTO && $frame->change instanceof HostedAgentsChange));
        self::assertCount(1, $facts);
        self::assertEquals(new PeerPlacedAgentEntry('render', '9', $order, PlacementState::Started, workerStarted: true),
            $facts[0]->change->value);
        self::assertNotContains(PeerRequestOutcomeDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $frames));
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
    }

    public function testWorkerProofReadAfterADoneFrameKeepsTheRestartSettledWhenTheCallbackRuns(): void
    {
        $sender = $this->network->server('a');
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $mesh->method('onlineNodeIds')->willReturn(['a', 'b']);
        $mesh->method('afterRtWritesAnswered')->willReturnCallback(static fn (Closure $then) => $then());
        $mesh->method('request')->willReturnCallback($sender->request(...));
        $executor = new FakePlacementExecutor();
        $sink = new RestartTestSink();
        $leader = new ClusterPlacement('a', $mesh, $executor, restartSink: $sink);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($sender, $leader);
        $host = $this->placeHost(new FakePlacementExecutor());
        $this->startHostedFacts('a', 'b', $leader);
        $this->startHostedFacts('b', 'a', $host);
        $this->completeRtBeforeHostedProof();
        $this->pipe->hold('b');
        $this->network->within('a', static function () use ($leader): void {
            $leader->onBecameLeader(1000.0, 7);
            $leader->tick(1000.0);
            $leader->placeAgentOnNode('render', '9', 'a');
            $leader->restartElsewhere('render', '9', 'a', 'b');
        });
        $this->network->run();
        $this->network->within('a', static fn () => $leader->tick(1000.0));
        $this->network->run();
        $record = $leader->registry()->get('render:9');
        self::assertSame(PlacementState::Placing, $record?->state);
        self::assertSame('b', $record->nodeId);
        self::assertSame([], $sink->placed);

        $this->network->within('b', static fn () => $host->noteAgentStarted('render', '9', placementId: $record->placementId));
        $this->network->run();
        $this->pipe->release('b');
        $link = $this->session('a', 'b')->link();
        self::assertNotNull($link);
        $this->network->within('a', $link->read(...));
        $this->network->within('a', static fn () => $leader->tick(1000.0));
        self::assertTrue($leader->registry()->get('render:9')?->workerStarted);
        self::assertSame([['render', '9', 'b']], $sink->placed);

        $this->network->run();
        self::assertTrue($leader->registry()->get('render:9')?->workerStarted);
        self::assertSame([['render', '9', 'b']], $sink->placed);
        self::assertSame([], $sink->notPlaced);
        $proof = array_values(array_filter($this->pipe->deliveredFrames('b'), static function (string $line): bool {
            $frame = PeerDTO::fromWire($line);
            return $frame instanceof PeerRequestOutcomeDTO
                || ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof HostedAgentsChange
                    && $frame->change->value instanceof PeerPlacedAgentEntry && $frame->change->value->workerStarted);
        }));
        self::assertSame([PeerRequestOutcomeDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE],
            array_map(ScriptedPeerTransport::frameType(...), $proof));
        self::assertSame(1, json_decode($proof[1], true, flags: JSON_THROW_ON_ERROR)[PeerSessionWire::FIELD_AFTER]);
    }

    /** @param ClusterPlacement $placement Owner of the author picture in the linked fixture */
    private function startHostedFacts(string $node, string $peer, ClusterPlacement $placement): void
    {
        $server = $this->network->server($node);
        $this->network->within($node, function () use ($node, $peer, $placement, $server): void {
            $server->registerHostedAgentsTopic($placement);
            $server->startPlacementTopic($this->session($node, $peer), PeerTopicName::HostedAgents);
        });
        $this->network->run();
    }

    /** Gives the following hosted proof a real completed RT position. */
    private function completeRtBeforeHostedProof(): void
    {
        $stream = $this->session('b', 'a')->rtSyncStream();
        $this->network->within('b', static fn () => $stream->send(new RtSyncCreatedSignalData('orders', 'before-proof', []), 'b'));
        $this->network->run();
        self::assertSame(1, $this->session('a', 'b')->rtSyncStream()->incomingCompletedThrough());
    }

    #[TestWith([PlacementState::Stopped, true])]
    #[TestWith([PlacementState::Stopped, false])]
    #[TestWith([PlacementState::Failed, true])]
    #[TestWith([PlacementState::Failed, false])]
    #[TestWith([PlacementState::Failed, true, true])]
    #[TestWith([PlacementState::Failed, false, true])]
    #[TestWith([PlacementState::Stopped, true, true])]
    #[TestWith([PlacementState::Stopped, false, true])]
    public function testTheDepartingSessionCanFinishThePreviousOrderAcrossQueuedExpiry(
        PlacementState $terminal,
        bool $terminalFirst,
        bool $independent = false,
    ): void {
        $sender = $this->network->server('a');
        $receiver = $this->network->server('b');
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $mesh->method('onlineNodeIds')->willReturn(['a', 'b']);
        $mesh->method('request')->willReturnCallback($sender->request(...));
        $leader = new ClusterPlacement('a', $mesh, new FakePlacementExecutor());
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($sender, $leader);
        $rtSettled = null;
        new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.0);
        $host = $this->placeHost(new FakePlacementExecutor(), static function (Closure $then) use (&$rtSettled): void {
            $rtSettled = $then;
        });
        $this->startHostedFacts('a', 'b', $leader);
        $this->startHostedFacts('b', 'a', $host);
        $this->completeRtBeforeHostedProof();
        $sender->registerPlacementViewTopic($leader);
        $this->network->within('a', static function () use ($leader): void {
            $leader->onBecameLeader(1000.0, 7);
            $leader->tick(1000.0);
            $leader->placeAgentOnNode('render', '9', 'b');
        });
        $this->network->run();
        $previous = $leader->registry()->get('render:9');
        self::assertSame(PlacementState::Started, $previous->state);

        $this->receiverMs += PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS + 1;
        $this->network->within('a', static fn () => $leader->placeAgentOnNode('render', '9', 'b'));
        $pending = $leader->registry()->get('render:9');
        self::assertNotEquals($previous->placementId, $pending->placementId);
        $capacity = $leader->registry()->capacityReleaseRevision();
        if ($independent) {
            $this->network->within('b', static fn () => $host->noteAgentStarted('render', '9', placementId: $previous->placementId));
            $this->network->within('b', $receiver->onTick(...));
        }
        $this->network->within('a', $this->session('a', 'b')->link()->write(...));
        $this->network->within('b', $receiver->onTick(...));
        $this->network->within('b', $receiver->prepareShutdown(...));
        $this->network->within('b', $this->session('b', 'a')->link()->write(...));
        $read = $this->session('a', 'b')->link()->read(...);
        $this->network->within('a', $read);
        self::assertSame(['b'], $this->network->membership('a')->left);
        self::assertNull($this->session('a', 'b')->session->endReason());
        $this->network->within('a', static fn () => $leader->noteNodeOffline('b', 1000.0));
        self::assertSame($pending, $leader->registry()->get('render:9'));
        $deadlines = new ReflectionProperty($leader, 'failoverDeadlines');
        $grace = $deadlines->getValue($leader)['render:9'];
        if (!$terminalFirst) {
            $this->network->within('a', $sender->onTick(...));
        }

        $write = $this->session('b', 'a')->link()->write(...);
        $beforeProof = count($this->pipe->deliveredFrames('b'));
        if ($terminal === PlacementState::Stopped) {
            $workerSettled = null;
            $this->network->within('b', static function () use ($host, &$workerSettled): void {
                $host->noteAgentStopped('render', '9', static function (Closure $then) use (&$workerSettled): void {
                    $workerSettled = $then;
                });
            });
            self::assertNull($rtSettled);
            self::assertNotNull($workerSettled);
            $this->network->within('b', $write);
            $this->network->within('a', $read);
            self::assertSame($capacity, $leader->registry()->capacityReleaseRevision());
            $this->network->within('b', $workerSettled);
            self::assertNotNull($rtSettled);
            $this->network->within('b', $rtSettled);
        } else {
            $this->network->within('b', static fn () =>
                $host->noteAgentStartFailed('render', '9', 'worker unavailable', placementId: $previous->placementId));
        }
        $this->network->within('b', $receiver->onTick(...));
        $this->network->within('b', $write);
        $this->network->within('a', $read);
        $this->network->within('a', $sender->onTick(...));
        $this->network->within('a', static fn () => $leader->tick(1000.0));
        $proof = array_filter(array_slice($this->pipe->deliveredFrames('b'), $beforeProof), static function (string $line): bool {
            $frame = PeerDTO::fromWire($line);
            return $frame instanceof PeerTopicChangeDTO && $frame->change instanceof HostedAgentsChange;
        });
        self::assertNotEmpty($proof);
        foreach ($proof as $line) {
            self::assertSame(1, json_decode($line, true, flags: JSON_THROW_ON_ERROR)[PeerSessionWire::FIELD_AFTER]);
        }
        $result = $leader->registry()->get('render:9');
        self::assertNotNull($result);
        if ($independent && $terminal === PlacementState::Stopped) {
            self::assertSame(PlacementState::Started, $result->state);
            self::assertEquals($previous->placementId, $result->placementId);
            self::assertTrue($result->workerStarted);
            self::assertSame($capacity, $leader->registry()->capacityReleaseRevision());
            self::assertSame($grace, $deadlines->getValue($leader)['render:9']);
            self::assertSame([], new ReflectionProperty($leader, 'retryAt')->getValue($leader));
            return;
        }
        self::assertSame(PlacementState::Failed, $result->state);
        self::assertEquals($independent ? $previous->placementId : $pending->placementId, $result->placementId);
        self::assertSame($independent ? 'worker unavailable' : "placement request expired on node 'b'", $result->reason);
        self::assertSame($capacity + 1, $leader->registry()->capacityReleaseRevision());
        self::assertSame($result, $leader->placementSnapshot()?->records[0]);
        self::assertSame(['render:9' => 1005.0], new ReflectionProperty($leader, 'retryAt')->getValue($leader));
    }

    #[TestWith([false], 'executor refuses after publication')]
    #[TestWith([true], 'worker reports an empty reason')]
    public function testTheHostedFailureSettlesTheOpenPlaceAndItsRequesterOnce(bool $workerReport): void
    {
        $sender = $this->network->server('a');
        $receiver = $this->network->server('b');
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturnMap([['a', []], ['b', ['slots=10']]]);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $mesh->method('onlineNodeIds')->willReturn(['a', 'b']);
        $mesh->method('request')->willReturnCallback($sender->request(...));
        $leader = new ClusterPlacement('a', $mesh, new FakePlacementExecutor());
        new ReflectionProperty($leader, 'tickNow')->setValue($leader, 1000.0);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($sender, $leader);
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = $workerReport;
        $executor->failWith = $workerReport ? null : new NoSuitableWorkerException('regular', false);
        $host = $this->placeHost($executor);
        $this->startHostedFacts('a', 'b', $leader);
        $this->startHostedFacts('b', 'a', $host);
        $sender->registerPlacementViewTopic($leader);
        $receiver->registerPlacementViewTopic($host);
        $this->network->within('a', function () use ($sender, $leader): void {
            $sender->startPlacementTopic($this->session('a', 'b'), PeerTopicName::PlacementView);
            $leader->onBecameLeader(1000.0, 7);
            $leader->tick(1000.0);
        });
        $this->network->run();
        $this->sendRequest(new PeerPlacementRequestDTO('render', '9', 7), 'a', 'b');
        $this->network->run();
        if ($workerReport) {
            self::assertSame([], $this->outcomes);
            $order = $leader->registry()->get('render:9');
            self::assertSame(PlacementState::Placing, $order?->state);
            $report = WorkerAgentStartFailedDTO::fromArray(new WorkerAgentStartFailedDTO('render:9', 'render', '9')->toArray());
            $this->network->within('b', static fn () =>
                $host->noteAgentStartFailed('render', '9', $report->reason, placementId: $order->placementId));
            $this->network->run();
        }

        $reason = $workerReport ? $report->reason : $executor->failWith->getMessage();
        $failed = $leader->registry()->get('render:9');
        self::assertSame(PlacementState::Failed, $failed?->state);
        self::assertSame($reason, $failed->reason);
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::notPlaced(
            'render', '9', PlacementState::Failed, $workerReport ? 'the node reported a failed placement' : $reason, [],
        )->withAuthorityTerm(7))], $this->outcomes);
        $retry = new ReflectionProperty($leader, 'retryAt');
        self::assertSame(['render:9' => 1005.0], $retry->getValue($leader));

        $this->network->within('a', static fn () => $leader->tick(1000.0));
        $this->network->run();
        $this->network->within('b', static fn () => $host->tick(1000.0));
        $this->network->run();
        self::assertSame([], $host->hostedAgentsPicture()->failures());
        self::assertSame($failed, $leader->registry()->get('render:9'));
        self::assertSame(['render:9' => 1005.0], $retry->getValue($leader));
        $frames = array_values(array_filter(array_map(PeerDTO::fromWire(...), $this->pipe->deliveredFrames('b')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicChangeDTO && $frame->change instanceof HostedAgentsChange
                && $frame->change->agentKey() === 'render:9' || $frame instanceof PeerRequestOutcomeDTO));
        self::assertCount(4, $frames);
        self::assertInstanceOf(PeerPlacedAgentEntry::class, $frames[0]->change->value);
        self::assertInstanceOf(HostedAgentFailure::class, $frames[1]->change->value);
        self::assertEquals(PeerAgentStatusDTO::failed('render', '9', $reason, placementId: $failed->placementId, authorityTerm: 7),
            $frames[2]->reply);
        self::assertEquals($frames[1]->change->value->key, $frames[3]->change->value);
    }

    #[TestWith([true], 'the executor refuses to prepare the replacement')]
    #[TestWith([false], 'the replacement is published and the executor refuses its start')]
    public function testTheFailedReplacementRespectsThePreviousWorkersStop(bool $early): void
    {
        $executor = new FakePlacementExecutor();
        $host = $this->placeHost($executor, static fn (Closure $settled) => $settled());
        $this->startHostedFacts('b', 'a', $host);
        $previous = new PlacementId('a', 7, 1);
        $this->sendRequest(new PeerPlaceAgentDTO('render', '9', $previous));
        $this->network->run();
        self::assertCount(1, $this->outcomes);

        $executor->holdStopped = true;
        $failure = $early ? new InvalidFormatException('the worker could not accept its stop') : new NoSuitableWorkerException('regular', false);
        if ($early) {
            $executor->raiseAfterRevoke = $failure;
        } else {
            $executor->failWith = $failure;
        }
        $replacement = new PlacementId('a', 7, 2);
        $this->sendRequest(new PeerPlaceAgentDTO('render', '9', $replacement));
        $this->network->run();
        self::assertCount(1, $executor->heldStopped);
        self::assertSame([], $host->hostedAgentsPicture()->failures());
        self::assertEquals($early ? $previous : $replacement,
            $host->hostedAgentsPicture()->entriesByOrderKey()['render:9']->placementId);
        self::assertCount($early ? 2 : 1, $this->outcomes);

        $this->network->within('b', $executor->releaseStopped(...));
        $this->network->run();
        self::assertSame([], $host->hostedAgentsPicture()->agents);
        $fact = new HostedAgentFailure(new HostedAgentFailureKey('render', '9', $replacement), $failure->getMessage(), 7, false);
        self::assertEquals($early ? [] : [$fact], $host->hostedAgentsPicture()->failures());
        self::assertCount(2, $this->outcomes);
        self::assertEquals(PeerAgentStatusDTO::failed(
            'render', '9', $failure->getMessage(), placementId: $replacement, authorityTerm: 7,
        ), $this->outcomes[1]->reply);
    }

    public function testARepeatedHostedSnapshotRestoresTheLostWorkerFailureOnce(): void
    {
        $sender = $this->network->server('a');
        $receiver = $this->network->server('b');
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $mesh->method('onlineNodeIds')->willReturn(['a', 'b']);
        $mesh->method('request')->willReturnCallback($sender->request(...));
        $leader = new ClusterPlacement('a', $mesh, new FakePlacementExecutor());
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($sender, $leader);
        $host = $this->placeHost(new FakePlacementExecutor());
        $this->startHostedFacts('a', 'b', $leader);
        $this->startHostedFacts('b', 'a', $host);
        $sender->registerPlacementViewTopic($leader);
        $this->network->within('a', static function () use ($leader): void {
            $leader->onBecameLeader(1000.0, 7);
            $leader->tick(1000.0);
            $leader->placeAgentOnNode('render', '9', 'b');
        });
        $this->network->run();
        $order = $leader->registry()->get('render:9');
        self::assertSame(PlacementState::Started, $order->state);
        self::assertFalse($order->workerStarted);

        $this->receiverMs += PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS + 1;
        $this->network->within('a', static fn () => $leader->placeAgentOnNode('render', '9', 'b'));
        self::assertNotEquals($order->placementId, $leader->registry()->get('render:9')->placementId);
        $this->network->run();
        self::assertEquals($order->placementId, $leader->registry()->get('render:9')->placementId);

        $missed = $this->network->within('b', static fn () => $receiver->captureBroadcastDelivery(
            static function () use ($host, $order): void {
                $host->noteAgentStarted('render', '9', placementId: $order->placementId);
                $host->noteAgentStartFailed('render', '9', 'worker unavailable', placementId: $order->placementId);
            },
        ));
        self::assertFalse($leader->registry()->get('render:9')->workerStarted);
        self::assertTrue($host->hostedAgentsPicture()->failures()[0]->workerStarted);

        $held = $this->session('a', 'b');
        $retry = new ReflectionProperty($leader, 'retryAt');
        $delivery = $this->session('b', 'a')->placementTopic(PeerTopicName::HostedAgents);
        $loop = new EventLoop();
        $delivery->bind($loop);
        $repair = function () use ($sender, $loop): void {
            $this->network->within('a', static fn () => $sender->sendToNode('b', new PeerTopicResyncDTO(PeerTopicName::HostedAgents)));
            $this->network->run();
            $this->network->within('b', $loop->tick(...));
            $this->network->run();
        };
        $repair();
        $failed = $leader->registry()->get('render:9');
        self::assertSame(PlacementState::Failed, $failed->state);
        self::assertEquals($order->placementId, $failed->placementId);
        self::assertSame('worker unavailable', $failed->reason);
        $retryAt = $retry->getValue($leader);
        self::assertSame(['render:9'], array_keys($retryAt));
        $capacity = $leader->registry()->capacityReleaseRevision();

        $repair();
        $delivery->bind(null);
        $loop->close();
        $this->network->within('b', static function () use ($missed): void {
            foreach ($missed as $visit) {
                // Both delayed changes arrive after the covering snapshot.
            }
        });
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame($failed, $leader->registry()->get('render:9'));
        self::assertSame($retryAt, $retry->getValue($leader));
        self::assertSame($capacity, $leader->registry()->capacityReleaseRevision());
        $replies = array_filter(array_map(PeerDTO::fromWire(...), $this->pipe->deliveredFrames('b')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO && $frame->reply instanceof PeerAgentStatusDTO);
        self::assertCount(1, $replies);
        self::assertEquals($order->placementId, reset($replies)->reply->placementId);
    }

    #[TestWith([false], 'same diagnosis')]
    #[TestWith([true], 'replacement confirms its worker')]
    public function testTheHostedFailureWaitsForTheAuthoritativeView(bool $replaced): void
    {
        $sender = $this->network->server('a');
        $receiver = $this->network->server('b');
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = true;
        $host = $this->placeHost($executor);
        $this->startHostedFacts('b', 'a', $host);
        $receiver->registerPlacementViewTopic($host);
        $original = $sender->registerPlacementTopic(PeerTopicName::PlacementView, new PlacementViewPicture(null), static function (): void {});
        $this->network->within('a', fn () => $sender->startPlacementTopic($this->session('a', 'b'), PeerTopicName::PlacementView));
        $this->network->run();

        $order = new PlacementId('a', 7, 1);
        $this->sendRequest(new PeerPlaceAgentDTO('render', '9', $order));
        $this->network->run();
        self::assertSame([], $this->outcomes);
        $this->network->within('b', static fn () => $host->noteAgentStartFailed('render', '9', 'worker unavailable', placementId: $order));
        $this->network->run();
        $expected = PeerAgentStatusDTO::failed('render', '9', 'worker unavailable', placementId: $order, authorityTerm: 7);
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done, reply: $expected)], $this->outcomes);
        $failure = $host->hostedAgentsPicture()->failures()[0];
        self::assertInstanceOf(HostedAgentFailure::class, $failure);
        self::assertEquals($order, $failure->key->placementId);
        $replacement = new PlacementId('a', 7, 2);
        $waiting = new PlacementRecord('render', '9', 'a', PlacementState::Placing, placementId: $replacement);
        $result = $replaced
            ? new PlacementRecord('render', '9', 'a', PlacementState::Started, placementId: $replacement, workerStarted: true)
            : new PlacementRecord('render', '9', 'b', PlacementState::Failed, 'worker unavailable', placementId: $order);

        foreach ([$waiting, $result, $result] as $i => $record) {
            $view = new PlacementView('a', [], new PlacementSnapshot('a', 7, $i + 1, [$record]));
            $this->network->within('a', static fn () => $original->publish(new PlacementViewChange(new PlacementViewPicture($view))));
            $this->network->run();
            $this->network->within('b', static fn () => $host->tick(1000.0));
            self::assertSame($i === 0 ? [$failure] : [], $host->hostedAgentsPicture()->failures());
        }

        $this->network->run();
        $clears = array_filter(array_map(PeerDTO::fromWire(...), $this->pipe->deliveredFrames('b')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicChangeDTO && $frame->change instanceof HostedAgentsChange
                && $frame->change->value instanceof HostedAgentFailureKey);
        self::assertCount(1, $clears);
        self::assertEquals($failure->key, reset($clears)->change->value);
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done, reply: $expected)], $this->outcomes);
    }

    public function testCancelDuringPublicationQueuesOnlyTheExactStop(): void
    {
        $sender = $this->network->server('a');
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $mesh->method('request')->willReturnCallback($sender->request(...));
        $leader = new ClusterPlacement('a', $mesh, new FakePlacementExecutor());
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($sender, $leader);
        $executor = new FakePlacementExecutor();
        $this->placeHost($executor, static function (Closure $then): void { $then(); });
        $order = null;
        $leader->setHoldWake(static function (?string $agentId) use ($leader, &$order): void {
            if ($agentId === 'render:9' && $leader->registry()->get($agentId)?->state === PlacementState::Placing) {
                $order = $leader->registry()->get($agentId)->placementId;
                $leader->stopAgentOnNode('render', '9', 'b');
            }
        });
        $this->network->within('a', static function () use ($leader): void {
            $leader->onBecameLeader(1000.0, 7);
            $leader->tick(1000.0);
            $leader->placeAgentOnNode('render', '9', 'b');
        });
        $this->network->run();

        $types = array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames('a'));
        $commands = [PeerStopAgentDTO::MESSAGE_TYPE, PeerPlaceAgentDTO::MESSAGE_TYPE];
        self::assertSame([PeerStopAgentDTO::MESSAGE_TYPE], array_values(array_intersect($types, $commands)));
        self::assertNotNull($order);
        self::assertSame($order, $leader->registry()->get('render:9')?->placementId);
        self::assertSame(PlacementState::Stopped, $leader->registry()->get('render:9')?->state);
        self::assertSame([], $executor->executed);
    }

    private function placeHost(FakePlacementExecutor $executor, ?Closure $afterRtWritesAnswered = null): ClusterPlacement
    {
        $server = $this->network->server('b');
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $mesh->method('sendToNode')->willReturnCallback($server->sendToNode(...));
        if ($afterRtWritesAnswered !== null) {
            $mesh->method('afterRtWritesAnswered')->willReturnCallback($afterRtWritesAnswered);
        }
        $placement = new ClusterPlacement('b', $mesh, $executor);
        $this->network->within('a', fn () => $this->network->server('a')->publishLeadership(7, true));
        $this->network->within('b', fn () => $this->observeMaster('a', 7));
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($server, $placement);
        $this->network->run();
        return $placement;
    }

    #[TestWith([false], 'one session')]
    #[TestWith([true], 'session ends between replies')]
    public function testRepeatedStopJoinsTheWorkerAndRtBarriers(bool $replaceSession): void
    {
        $this->network->within('a', fn () => $this->network->server('a')->publishLeadership(7, true));
        $this->network->run();
        $mesh = new FakePlacementMesh(['b' => ['slots=10']], linked: ['a']);
        $mesh->holdRtWritesAnswered = true;
        $executor = new FakePlacementExecutor(workerId: 5);
        $executor->holdStopped = true;
        $placement = new ClusterPlacement('b', $mesh, $executor);
        $id = new PlacementId('a', 7, 1);
        $this->network->within('b', function () use ($placement, $id): void {
            $this->observeMaster('a', 7);
            PlaceRequestFixture::receive($placement, 'a', new PeerPlaceAgentDTO('render', '9', $id));
        });
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($this->network->server('b'), $placement);
        $stop = new PeerStopAgentDTO('render', '9', 7, 'stop-nine', $id);
        $this->sendRequest($stop);
        $this->sendRequest($stop);
        $this->network->run();
        $receiving = $this->session('b', 'a');
        self::assertCount(2, $receiving->deferredReplies);
        self::assertSame([['render', '9']], $executor->revoked);
        self::assertSame([], $this->outcomes);

        $this->network->within('b', $executor->releaseStopped(...));
        self::assertCount(1, $mesh->heldRtWritesAnswered);
        self::assertTrue($placement->hasPendingLocalStop('render:9'));
        $expected = [];
        if ($replaceSession) {
            $sending = $this->session('a', 'b');
            $this->pipe->cut();
            $this->network->run();
            $this->network->within('b', static function () use ($placement, $receiving): void {
                $receiving->session->end(PeerSessionEndReason::PeerEnded);
                $placement->noteNodeOffline('a', 1000.0);
            });
            $this->network->within('a', static fn () => $sending->session->end(PeerSessionEndReason::Silence));
            $this->network->run();
            self::assertCount(0, $receiving->deferredReplies);
            $expected = [new PeerRequestOutcome(DeliveryOutcome::Unknown), new PeerRequestOutcome(DeliveryOutcome::Unknown)];
            $this->network->link('a', 'b');
            $this->network->run();
            $this->network->within('b', static fn () => $placement->noteNodeOnline('a', 1000.1));
            self::assertNotSame($receiving, $this->session('b', 'a'));
            self::assertTrue($this->network->within('b', static fn () => $placement->acceptsLeaderCommand('a', 7)));
            self::assertTrue($placement->hasPendingLocalStop('render:9'));
        }

        $this->sendRequest($stop);
        $this->network->run();
        $live = $this->session('b', 'a');
        $replies = $replaceSession ? 1 : 3;
        self::assertEquals($expected, $this->outcomes);
        self::assertCount($replies, $live->deferredReplies);
        $this->network->within('b', $mesh->releaseRtWritesAnswered(...));
        $this->network->run();
        $done = new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus());
        $expected = [...$expected, ...array_fill(0, $replies, $done)];
        self::assertEquals($expected, $this->outcomes);
        self::assertCount(0, $live->deferredReplies);
        self::assertFalse($placement->hasPendingLocalStop('render:9'));

        $this->sendRequest($stop);
        $this->network->run();
        self::assertEquals([...$expected, $done], $this->outcomes);
        self::assertSame([['render', '9']], $executor->revoked);
    }

    public function testStopOfAnEarlierAssignmentAnswersWithoutRevokingTheCurrentOne(): void
    {
        $mesh = new FakePlacementMesh(['b' => ['slots=10']], linked: ['a']);
        $executor = new FakePlacementExecutor(workerId: 5);
        $placement = new ClusterPlacement('b', $mesh, $executor);
        $current = new PlacementId('a', 7, 2);
        $this->network->within('b', static fn () => PlaceRequestFixture::receive($placement, 'a', new PeerPlaceAgentDTO('render', '9', $current)));
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($this->network->server('b'), $placement);

        $stop = new PeerStopAgentDTO('render', '9', 7, 'stop-earlier', new PlacementId('a', 7, 1));
        $this->sendRequest($stop);
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus())], $this->outcomes);
        self::assertSame($current, $placement->localPlacementId('render:9'));
        self::assertSame([], $executor->revoked);
    }

    public function testHandlerFailureIsLoggedAndASecondRequestUsesTheSameSession(): void
    {
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('requiredCapabilities')->willThrowException(new EventLoopException('placement timer unavailable'));
        $this->placement($executor);
        $log = tempnam(sys_get_temp_dir(), 'peer-request');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->ask();
            $this->ask(term: 8);
            $this->network->run();
            self::assertEquals([
                new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
                new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader),
            ], $this->outcomes);
            self::assertStringContainsString('Peer request handler failed: placement timer unavailable', (string)file_get_contents($log));
            self::assertFalse($this->pipe->isCut());
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
    }

    #[TestWith(['start'])]
    #[TestWith(['poll'])]
    #[TestWith(['cancel'])]
    #[TestWith(['foreign'])]
    #[TestWith(['start', true])]
    public function testReboundPlacementFailureReturnsThePreparedReplyToTheInitialHandler(string $cause, bool $departed = false): void
    {
        if ($departed) {
            $this->network->addNode('c', requestNowMs: static fn (): int => 100_000);
            $this->network->link('c', 'b');
            $this->network->run();
        }
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        $executor->method('requiredCapabilities')->willReturnCallback(
            static fn (string $type, string $index): array => $index === '10' ? ['gpu'] : [],
        );
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('onlineNodeIds')->willReturn(['b']);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $placement = $this->placement($executor, mesh: $mesh);
        $firstLoop = new EventLoop();
        $arms = 0;
        $nextLoop = TimerRegistrationFixture::loop(static function () use (&$arms): void {
            if (++$arms === 1) {
                throw new RuntimeException('Retry timer temporarily unavailable');
            }
        });
        $failure = $cause === 'poll' ? new EventLoopPollException('Placement loop stopped polling')
            : new EventLoopException('Local start could not be scheduled');
        $order = null;
        $executor->method('executePlacement')->willReturnCallback(static function () use ($placement, $nextLoop, $cause, $failure, &$order): never {
            $order = $placement->registry()->get('render:9')->placementId;
            $placement->attachEventLoop($nextLoop);
            if ($cause === 'foreign') {
                $placement->placeAgentOnBestNode('render', '10');
                self::fail('The other address must raise its own retry registration error');
            }
            if ($cause === 'cancel') {
                $placement->stopAgentOnNode('render', '9', null);
            }
            throw $failure;
        });
        try {
            $placement->attachEventLoop($firstLoop);
            $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
            $this->ask();
            $this->network->run();
            $session = $this->session('b', 'a');
            self::assertCount(1, $session->deferredReplies);
            self::assertSame([], $this->outcomes);
            $placement->registry()->forget('render:9');

            if ($departed) {
                $this->network->within('b', static fn () => $session->session->end(PeerSessionEndReason::PeerEnded));
                $this->network->run();
                self::assertCount(0, $session->deferredReplies);
                $this->outcomes = [];
            }
            $this->sendRequest(new PeerPlacementRequestDTO('render', '9', 7), sender: $departed ? 'c' : 'a');
            $this->network->run();
            $handlerFailed = new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
            if ($cause === 'foreign') {
                self::assertEquals([$handlerFailed], $this->outcomes);
                self::assertSame(PlacementState::Unplaced, $placement->registry()->get('render:10')?->state);
                self::assertCount(1, $session->deferredReplies);
                return;
            }
            $reason = $cause === 'cancel' ? 'placement canceled' : $failure->getMessage();
            $typed = new PeerRequestOutcome(DeliveryOutcome::Done, reply:
                PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Failed, $reason)->withAuthorityTerm(7));
            self::assertEquals($departed ? [$typed] : [$typed, $cause === 'poll' ? $handlerFailed : $typed], $this->outcomes);
            $failed = $placement->registry()->get('render:9');
            self::assertSame($order, $failed?->placementId);
            self::assertSame($cause === 'cancel' ? PlacementState::Stopped : PlacementState::Failed, $failed->state);
            self::assertSame($cause === 'cancel' ? null : $reason, $failed->reason);
            self::assertSame($cause === 'cancel' ? 0 : 2, $arms);
            self::assertCount(0, $session->deferredReplies);
        } finally {
            $placement->detachEventLoop();
            $nextLoop->close();
            $firstLoop->close();
        }
    }

    #[TestWith([false, 'started'])]
    #[TestWith([true, 'started'])]
    #[TestWith([false, 'failed'])]
    #[TestWith([true, 'failed'])]
    #[TestWith([true, 'leadership loss'])]
    #[TestWith([true, 'departure'])]
    #[TestWith([true, 'leadership loss during arm'])]
    public function testTheInitialHandlerLeavesItsLiveRequestWithTheReplacement(bool $failFirstArm, string $next): void
    {
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('onlineNodeIds')->willReturn(['b']);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $placement = $this->placement($executor, mesh: $mesh);
        $loop = new EventLoop();
        $arms = 0;
        $nextLoop = TimerRegistrationFixture::loop(static function () use ($placement, $failFirstArm, $next, &$arms): void {
            if (++$arms === 1 && $failFirstArm) {
                if ($next === 'leadership loss during arm') {
                    $placement->onLostLeadership();
                }
                throw new RuntimeException('Retry timer temporarily unavailable');
            }
        });
        $executor->method('executePlacement')->willReturnCallback(static function () use ($placement, $nextLoop): never {
            $placement->attachEventLoop($nextLoop);
            throw new EventLoopException('Local start could not be scheduled');
        });
        $session = $this->session('b', 'a');
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($next === 'leadership loss during arm' ? $this->never() : $this->once())->method('onAgentNotPlaced')->willReturnCallback(
            static function (string $type, string $index, string $reason, mixed $recovery, Closure $guard) use (
                $placement, $session, $next,
            ): void {
                self::assertTrue($guard());
                if ($next === 'leadership loss') {
                    $placement->onLostLeadership();
                } else {
                    if ($next === 'departure') {
                        $session->session->end(PeerSessionEndReason::PeerEnded);
                    }
                    $placement->placeAgentOnNode($type, $index, 'host');
                }
                self::assertFalse($guard());
            },
        );
        try {
            $placement->attachEventLoop($loop);
            $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
            $this->network->within('b', static function () use ($placement, $sink): void {
                Hilos::$cluster->registerPlacementVerdictSink($sink);
                $placement->requirePlacement('render', '9');
                $placement->registry()->forget('render:9');
            });

            $this->ask();
            $this->network->run();
            if (in_array($next, ['leadership loss', 'leadership loss during arm', 'departure'], true)) {
                self::assertCount(0, $session->deferredReplies);
                if ($next !== 'departure') {
                    self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $this->outcomes);
                }
                return;
            }

            self::assertCount(1, $session->deferredReplies);
            self::assertSame([], $this->outcomes);
            $order = $placement->registry()->get('render:9');
            self::assertSame('host', $order?->nodeId);
            self::assertSame(PlacementState::Placing, $order->state);
            $status = $next === 'started'
                ? PeerAgentStatusDTO::started('render', '9', 3, $order->placementId, 7, workerStarted: true)
                : PeerAgentStatusDTO::failed('render', '9', 'replacement unavailable', placementId: $order->placementId, authorityTerm: 7);
            $this->network->within('b', static fn () => $placement->onAgentStatus('host', $status));
            $this->network->run();
            $verdict = $next === 'started'
                ? PeerPlacementVerdictDTO::placed('render', '9', 'host')
                : PeerPlacementVerdictDTO::notPlaced('render', '9', PlacementState::Failed, 'replacement unavailable');
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict->withAuthorityTerm(7))], $this->outcomes);
            self::assertCount(0, $session->deferredReplies);
        } finally {
            $placement->detachEventLoop();
            $nextLoop->close();
            $loop->close();
        }
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testTheInitialWaitingRegistrationReturnsWithItsAcceptedDisposition(bool $due, bool $losesAuthority): void
    {
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('onlineNodeIds')->willReturn(['b']);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $placement = $this->placement(mesh: $mesh);
        $loop = new EventLoop();
        $arms = 0;
        $registration = TimerRegistrationFixture::loop(static function () use (&$arms): void {
            if (++$arms === 1) {
                throw new RuntimeException('Retry timer temporarily unavailable');
            }
        });
        $clock = new ReflectionProperty($placement, 'tickNow');
        $session = $this->session('b', 'a');
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($this->once())->method('onAgentNotPlaced')->willReturnCallback(static function () use (
            $placement, $losesAuthority,
        ): void {
            if ($losesAuthority) {
                $placement->onLostLeadership();
            } else {
                $placement->placeAgentOnNode('render', '9', 'host');
            }
        });
        try {
            $placement->attachEventLoop($loop);
            $clock->setValue($placement, 10.0);
            $this->network->within('b', static function () use ($placement, $sink, $due): void {
                Hilos::$cluster->registerPlacementVerdictSink($sink);
                $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
                $placement->requirePlacement('render', '9');
                $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Failed, 'worker unavailable'));
                if ($due) {
                    $placement->dispatchReady();
                }
            });
            $clock->setValue($placement, $due ? 15.0 : 10.0);
            new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $registration);
            $this->ask();
            $this->network->run();
            if ($losesAuthority) {
                self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $this->outcomes);
                self::assertCount(0, $session->deferredReplies);
                return;
            }
            self::assertSame([], $this->outcomes);
            self::assertCount(1, $session->deferredReplies);
            $current = $placement->registry()->get('render:9');
            $this->network->within('b', static fn () => $placement->onAgentStatus(
                'host', PeerAgentStatusDTO::started('render', '9', 1, $current->placementId, 7, workerStarted: true),
            ));
            $this->network->run();
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done,
                reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7))], $this->outcomes);
            self::assertCount(0, $session->deferredReplies);
        } finally {
            $placement->detachEventLoop();
            $registration->close();
            $loop->close();
        }
    }

    #[TestWith(['local sink'])]
    #[TestWith(['publication'])]
    #[TestWith(['refused'])]
    #[TestWith(['withdrawal'])]
    #[TestWith(['leadership loss'])]
    public function testCancellationSeparatesThePreviousPeerWaitersFromNewDemand(string $change): void
    {
        $this->network->addNode('c', requestNowMs: static fn (): int => 100_000);
        $this->network->link('c', 'b');
        $this->network->run();
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $this->network->within('b', static fn () => $placement->requirePlacement('render', '9'));
        $this->ask();
        $this->sendRequest(new PeerPlacementRequestDTO('render', '9', 7), sender: 'c');
        $this->network->run();
        $a = $this->session('b', 'a');
        $c = $this->session('b', 'c');
        self::assertCount(1, $a->deferredReplies);
        self::assertCount(1, $c->deferredReplies);

        if ($change === 'refused') {
            $placement->registry()->put(new PlacementRecord('render', '9', null, PlacementState::Refused));
        }
        $guard = null;
        $newDemand = function () use ($placement, $change): void {
            if ($change === 'withdrawal') {
                $c = $this->session('b', 'c');
                $c->session->end(PeerSessionEndReason::PeerEnded);
            }
            $placement->placeAgentOnBestNode('render', '9');
            $this->ask();
        };
        $sink = $this->createMock(PlacementVerdictSink::class);
        $sink->expects($change === 'publication' ? $this->never() : $this->once())->method('onAgentNotPlaced')->willReturnCallback(
            static function (string $type, string $index, string $reason, mixed $recovery, Closure $current) use (
                $placement, $change, $newDemand, &$guard,
            ): void {
                self::assertSame('failed: placement canceled', $reason);
                self::assertTrue($current());
                $guard = $current;
                if ($change === 'leadership loss') {
                    $placement->onLostLeadership();
                } else {
                    $newDemand();
                }
            },
        );
        $this->network->within('b', static function () use ($placement, $sink, $newDemand, $change): void {
            Hilos::$cluster->registerPlacementVerdictSink($sink);
            if ($change === 'publication') {
                $placement->setHoldWake(static function (?string $agentId) use ($placement, $newDemand): void {
                    if ($agentId === 'render:9' && $placement->registry()->get($agentId)?->state === PlacementState::Stopped) {
                        $placement->setHoldWake(null);
                        $newDemand();
                    }
                });
            }
            $placement->stopAgentOnNode('render', '9', null);
        });
        $this->network->run();
        self::assertCount(0, $a->deferredReplies);
        self::assertCount(0, $c->deferredReplies);
        if ($change === 'leadership loss') {
            self::assertFalse($guard());
            $notLeader = new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader);
            self::assertEquals([$notLeader, $notLeader], $this->outcomes);
            return;
        }

        $canceled = array_filter($this->outcomes, static fn (PeerRequestOutcome $outcome): bool =>
            $outcome->reply instanceof PeerPlacementVerdictDTO && $outcome->reply->reason === 'placement canceled');
        self::assertCount($change === 'withdrawal' ? 1 : 2, $canceled);
        $current = array_values(array_filter($this->outcomes, static fn (PeerRequestOutcome $outcome): bool =>
            $outcome->reply instanceof PeerPlacementVerdictDTO && $outcome->reply->reason !== 'placement canceled'));
        self::assertCount(1, $current);
        self::assertSame($change === 'refused' ? PlacementState::Refused : PlacementState::Unplaced, $current[0]->reply->state);
        if ($guard !== null && $change !== 'refused') {
            self::assertFalse($guard());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testThrowAfterPreparingTheReplyPublishesOnlyHandlerFailed(bool $defer): void
    {
        $session = $this->session('b', 'a');
        $sent = $session->session->counters()->sent;
        $calls = [];
        $this->network->within('b', function () use ($session, $sent, $defer, &$calls): void {
            $this->network->server('b')->receiveRequest($session, new PeerRequestWire(15, $this->receiverMs + 1),
                static function (PeerRequestReply $reply) use ($defer, $session, $sent, &$calls): void {
                    if ($defer) {
                        $reply->defer();
                    }
                    $reply->done(PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7));
                    $calls[] = $session->session->counters()->sent - $sent;
                    throw new EventLoopException('placement timer unavailable');
                });
        });
        self::assertSame([0], $calls);
        $this->network->run();
        $outcomes = array_filter($this->pipe->deliveredFrames('b'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE);
        self::assertCount(1, $outcomes);
        self::assertEquals(new PeerRequestOutcomeDTO(15, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
            PeerRequestOutcomeDTO::fromArray(json_decode(reset($outcomes), true, flags: JSON_THROW_ON_ERROR)));
    }

    public function testReceiverExpiresAHeldRequestExactlyAtItsDeadlineBeforePlacement(): void
    {
        $executor = $this->createMock(PlacementExecutor::class);
        $executor->expects(self::never())->method('requiredCapabilities');
        $placement = $this->placement($executor);
        $this->pipe->hold('a');
        $this->ask();
        $this->network->run();
        $this->receiverMs += 30_000;
        self::assertSame([], $this->outcomes);
        $this->pipe->release('a');
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Expired)], $this->outcomes);
        self::assertNull($placement->registry()->get('render:9'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheRestartDoorRunsOnlyBeforeThePeerDeadline(bool $atDeadline): void
    {
        $this->placement();
        $frame = new PeerAgentRestartDTO('restart', 'a', 'reader', null, 'b', false);
        $door = $this->createMock(AgentRestartDoor::class);
        $door->expects($atDeadline ? self::never() : self::once())->method('requestPeerAgentRestart')->with(self::equalTo($frame));
        new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($this->network->server('b'), $door);
        $this->pipe->hold('a');
        $this->sendRequest($frame);
        $this->network->run();
        $this->receiverMs += PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS - ($atDeadline ? 0 : 1);
        self::assertSame([], $this->outcomes);
        $this->pipe->release('a');
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome($atDeadline ? DeliveryOutcome::Expired : DeliveryOutcome::Done)], $this->outcomes);
        self::assertFalse($this->pipe->isCut());
    }

    public function testInPlaceRestartFollowsTheReceiversCurrentLeader(): void
    {
        $this->placement();
        $frame = new PeerAgentRestartDTO('restart', 'console', 'reader', null, 'b', true);
        $door = $this->createMock(AgentRestartDoor::class);
        $door->expects(self::once())->method('requestPeerAgentRestart')->with(self::equalTo($frame));
        new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($this->network->server('b'), $door);
        $this->network->within('b', fn () => $this->observeMaster('a', 7));
        $this->pipe->hold('a');
        $this->sendRequest($frame);
        $this->network->run();
        $this->network->within('b', fn () => $this->observeMaster('c', 8));
        $this->pipe->release('a');
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $this->outcomes);

        $this->network->within('b', fn () => $this->observeMaster('a', 9));
        $this->sendRequest($frame);
        $this->network->run();
        self::assertEquals([
            new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader),
            new PeerRequestOutcome(DeliveryOutcome::Done),
        ], $this->outcomes);
        self::assertFalse($this->pipe->isCut());
    }

    public function testRestartWithoutADoorGetsAnExplicitRefusal(): void
    {
        $frame = new PeerAgentRestartDTO('restart', 'a', 'reader', null, 'b', false);
        $this->sendRequest($frame);
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $this->outcomes);

        $this->placement();
        $this->sendRequest($frame);
        $this->network->run();
        self::assertEquals([
            new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader),
            new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
        ], $this->outcomes);
        self::assertFalse($this->pipe->isCut());
    }

    public function testMissingSessionAndDisconnectedUnwrittenRequestFinishOnALaterTurn(): void
    {
        $this->ask('missing');
        self::assertSame([], $this->outcomes);
        $this->network->run();
        $held = $this->session('a', 'b');
        $this->pipe->cut();
        $this->network->run();
        $this->ask();
        self::assertCount(1, $this->outcomes);
        $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        self::assertCount(1, $this->outcomes);
        $this->network->run();
        self::assertEquals(array_fill(0, 2, new PeerRequestOutcome(DeliveryOutcome::NotDelivered)), $this->outcomes);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheSenderUsesTheEarlierWireDeadlineAndLogsTheLateAnswer(bool $native): void
    {
        $this->network->addNode('c', NodeRole::Slave, requestNowMs: fn (): int => $this->senderMs);
        $pipe = $this->network->link('c', 'b');
        $this->network->run();
        $server = $this->network->server('c');
        $held = $this->session('c', 'b');
        $leadership = new MembershipLeadership();
        $leadership->refresh(['b' => new MembershipLeadershipClaim(7, true)]);
        new ReflectionProperty($server, 'membershipLeadership')->setValue($server, $leadership);
        $loop = $native ? new EventLoop() : null;
        $log = tempnam(sys_get_temp_dir(), 'peer-request');
        self::assertIsString($log);
        $skewKey = EnvConstants::CLUSTER_CLOCK_SKEW_THRESHOLD_MS->name;
        $previousSkew = getenv($skewKey);
        Logger::setLogFile($log);
        try {
            putenv($skewKey . '=417');
            if ($loop !== null) {
                $this->network->within('c', fn () => $server->attachEventLoop($loop));
            }
            $pipe->hold('b');
            $callerDeadlineMs = $this->senderMs + 2_000;
            $data = new ProtectedModeEnableSignalData('manual_maintenance', null, null, 'index', null, 'c');
            $this->network->within('c', fn () => $server->sendEnable(
                $held, 7, $data, function (PeerRequestOutcome $outcome): void {
                    $this->outcomes[] = $outcome;
                }, $callerDeadlineMs,
            ));
            $this->network->run();
            $requests = array_values(array_filter($pipe->deliveredFrames('c'), static fn (string $line): bool =>
                ScriptedPeerTransport::frameType($line) === PeerProtectedModeEnableDTO::MESSAGE_TYPE));
            self::assertCount(1, $requests);
            $wire = PeerRequestWire::envelopeOf(json_decode($requests[0], true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($callerDeadlineMs, $wire->deadlineAtMs);
            self::assertSame(60_000, Hilos::$env[EnvConstants::CLUSTER_LINK_TIMEOUT_MS]->int());
            self::assertSame(417, Hilos::$env[EnvConstants::CLUSTER_CLOCK_SKEW_THRESHOLD_MS]->int());
            $expiresAtMs = $this->requestExpiryMs($wire->deadlineAtMs);
            $timer = $loop === null ? null : $this->senderTimer($server);
            $tick = $loop === null ? $server->onTick(...) : $loop->tick(...);

            $this->senderMs = $expiresAtMs - 1;
            $timer?->armAt(0.0);
            $this->network->within('c', $tick);
            self::assertSame([], $this->outcomes);
            self::assertStringNotContainsString('Peer request deadline elapsed', (string)file_get_contents($log));

            $this->senderMs = $expiresAtMs;
            $timer?->armAt(0.0);
            $this->network->within('c', $tick);
            self::assertSame([], $this->outcomes);
            $this->network->within('c', $tick);
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
            self::assertSame($held, $this->session('c', 'b'));

            $pipe->release('b');
            $this->network->run();
            $this->network->within('c', $tick);
            $terminals = array_values(array_filter($pipe->deliveredFrames('b'), static fn (string $line): bool =>
                ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE));
            self::assertCount(1, $terminals);
            $terminal = PeerRequestOutcomeDTO::fromWire($terminals[0]);
            self::assertSame($wire->requestId, $terminal->requestId);
            $lines = (string)file_get_contents($log);
            self::assertSame(1, substr_count($lines, 'Peer request deadline elapsed'));
            self::assertMatchesRegularExpression('/(?:\[ERROR\]|ERROR:) Peer request deadline elapsed/', $lines);
            self::assertStringContainsString('Peer request deadline elapsed ' . json_encode([
                'nodeId' => 'b', 'requestId' => $wire->requestId, 'expiresAtMs' => $expiresAtMs,
            ], JSON_THROW_ON_ERROR), $lines);
            self::assertSame(1, substr_count($lines, 'Late or unmatched peer request outcome'));
            self::assertStringContainsString('Late or unmatched peer request outcome ' . json_encode([
                'nodeId' => 'b', 'requestId' => $wire->requestId, 'outcome' => $terminal->outcome->value,
            ], JSON_THROW_ON_ERROR), $lines);
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
        } finally {
            $server->detachEventLoop();
            $loop?->close();
            putenv($previousSkew === false ? $skewKey : $skewKey . '=' . $previousSkew);
            Logger::resetLogFile();
            unlink($log);
        }
    }

    /** @param int $offsetMs Sender clock relative to the wait limit */
    #[TestWith([-1], 'before expiry')]
    #[TestWith([0], 'at expiry')]
    #[TestWith([1], 'after expiry')]
    public function testTheSenderChecksExpiryWhenItReadsTheTerminal(int $offsetMs): void
    {
        [$wire, $reply] = $this->openDeferredSignal();
        $expiresAtMs = $this->requestExpiryMs($wire->deadlineAtMs);
        $log = tempnam(sys_get_temp_dir(), 'peer-request');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->pipe->hold('b');
            $this->network->within('b', $reply->done(...));
            $this->network->run();
            self::assertSame([], $this->outcomes);

            $this->senderMs = $expiresAtMs + $offsetMs;
            $this->pipe->release('b');
            $this->network->run();

            $lines = (string)file_get_contents($log);
            if ($offsetMs < 0) {
                self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $this->outcomes);
                self::assertStringNotContainsString('Peer request deadline elapsed', $lines);
                self::assertStringNotContainsString('Late or unmatched peer request outcome', $lines);
                return;
            }
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
            self::assertSame(1, substr_count($lines, 'Peer request deadline elapsed'));
            self::assertMatchesRegularExpression('/(?:\[ERROR\]|ERROR:) Peer request deadline elapsed/', $lines);
            self::assertStringContainsString('Peer request deadline elapsed ' . json_encode([
                'nodeId' => 'b', 'requestId' => $wire->requestId, 'expiresAtMs' => $expiresAtMs,
            ], JSON_THROW_ON_ERROR), $lines);
            self::assertSame(1, substr_count($lines, 'Late or unmatched peer request outcome'));
            self::assertStringContainsString('Late or unmatched peer request outcome ' . json_encode([
                'nodeId' => 'b', 'requestId' => $wire->requestId, 'outcome' => DeliveryOutcome::Done->value,
            ], JSON_THROW_ON_ERROR), $lines);
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
    }

    /** @param bool $atExpiry Whether the work notice arrives exactly at the wait limit */
    #[TestWith([false], 'before expiry')]
    #[TestWith([true], 'at expiry')]
    public function testTheSenderChecksExpiryBeforeApplyingWorking(bool $atExpiry): void
    {
        $relayed = [];
        [$wire, $reply] = $this->openDeferredSignal(onWorking: static function (int $until) use (&$relayed): PeerSendAdmission {
            $relayed[] = $until;
            return PeerSendAdmission::Accepted;
        });
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $requests = new ReflectionProperty($server, 'requests')->getValue($server);
        $open = new ReflectionProperty($requests, 'open');
        $record = $open->getValue($requests)[spl_object_id($held)][$wire->requestId];
        $initialExpiry = $this->requestExpiryMs($wire->deadlineAtMs);
        $until = $initialExpiry;
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $this->pipe->hold('b');
            self::assertSame(PeerSendAdmission::Accepted, $this->network->within('b', fn () => $reply->working($until)));
            $this->network->run();
            $this->senderMs = $atExpiry ? $initialExpiry : $initialExpiry - 1;
            $this->pipe->release('b');
            $this->network->run();
            self::assertSame([], $this->outcomes);
            self::assertSame(!$atExpiry, $requests->isOpen($held, $record));
            self::assertSame($atExpiry ? null : $until, $record->workingUntil);
            self::assertSame($atExpiry ? $initialExpiry : $until + 65_000, $record->expiresAtMs);
            self::assertSame($atExpiry ? [] : [$until], $relayed);

            $this->network->within('a', $loop->tick(...));
            self::assertEquals($atExpiry ? [new PeerRequestOutcome(DeliveryOutcome::Unknown)] : [], $this->outcomes);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testWorkingReordersTheSenderDeadlinesWhileRtIsStopped(): void
    {
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $remote = $this->session('b', 'a');
        $requests = new ReflectionProperty($server, 'requests')->getValue($server);
        $open = new ReflectionProperty($requests, 'open');
        $armedAtMs = new ReflectionProperty($requests, 'armedAtMs');
        $key = spl_object_id($held);
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            [$signal, $reply] = $this->openDeferredSignal();
            $placement = $this->placement();
            $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
            $this->senderMs += 10_000;
            $this->ask();
            $this->network->run();
            $other = $this->outgoingRequest(PeerPlacementRequestDTO::MESSAGE_TYPE);
            $signalRecord = $open->getValue($requests)[$key][$signal->requestId];
            $otherRecord = $open->getValue($requests)[$key][$other->requestId];
            $initial = $this->requestExpiryMs($signal->deadlineAtMs);
            $otherExpiry = $this->requestExpiryMs($other->deadlineAtMs);
            self::assertSame($initial, $armedAtMs->getValue($requests));

            $this->network->server('b')->setRtSyncStreamWake(static function (): void {});
            $remote->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'row', []), 'b');
            $short = $initial - 65_000 - 1;
            $this->sendWorking(new PeerRequestWorkingDTO($signal->requestId, $short));
            self::assertSame($short, $signalRecord->workingUntil);
            self::assertSame($initial, $signalRecord->expiresAtMs);
            $this->sendWorking(new PeerRequestWorkingDTO($signal->requestId, $short - 1));
            self::assertSame($short, $signalRecord->workingUntil);
            self::assertSame($initial, $armedAtMs->getValue($requests));

            $until = $otherExpiry - 65_000 + 1_000;
            $working = new PeerRequestWorkingDTO($signal->requestId, $until);
            $position = $remote->session->nextPosition();
            $offset = count($this->pipe->deliveredFrames('b'));
            $this->sendWorking($working);
            $lines = array_slice($this->pipe->deliveredFrames('b'), $offset);
            $line = array_find($lines, static fn (string $line): bool =>
                ScriptedPeerTransport::frameType($line) === PeerRequestWorkingDTO::MESSAGE_TYPE);
            self::assertNotNull($line);
            self::assertEquals($working, PeerDTO::fromWire($line));
            $fields = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($position, PeerSessionWire::envelopeOf($fields, $line)->sequence);
            self::assertArrayNotHasKey(PeerSessionWire::FIELD_AFTER, $fields);
            self::assertTrue($remote->session->hasReceipt($position));
            self::assertSame(0, $held->rtSyncStream()->incomingCompletedThrough());
            self::assertSame($until + 65_000, $signalRecord->expiresAtMs);
            self::assertSame($otherExpiry, $armedAtMs->getValue($requests));

            $this->sendWorking($working);
            self::assertSame($until, $signalRecord->workingUntil);
            self::assertSame($until + 65_000, $signalRecord->expiresAtMs);
            $this->sendWorking(new PeerRequestWorkingDTO($other->requestId, $until + 1_000));
            self::assertNull($otherRecord->workingUntil);
            self::assertSame($otherExpiry, $otherRecord->expiresAtMs);

            $freshUntil = $until + 2_000;
            $this->sendWorking(new PeerRequestWorkingDTO($signal->requestId, $freshUntil));
            self::assertSame($freshUntil, $signalRecord->workingUntil);
            self::assertSame($freshUntil + 65_000, $signalRecord->expiresAtMs);
            self::assertSame($otherExpiry, $armedAtMs->getValue($requests));
            $this->senderMs = $initial;
            $this->senderTimer($server)->armAt(0.0);
            $this->network->within('a', $loop->tick(...));
            self::assertSame([], $this->outcomes);

            $this->network->within('b', $reply->done(...));
            $this->network->run();
            $this->network->within('a', $loop->tick(...));
            $terminals = array_values(array_filter($this->pipe->deliveredFrames('b'), static fn (string $line): bool =>
                ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE));
            self::assertCount(1, $terminals);
            self::assertEquals(new PeerRequestOutcomeDTO($signal->requestId, DeliveryOutcome::Done), PeerDTO::fromWire($terminals[0]));
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $this->outcomes);
            self::assertArrayNotHasKey($signal->requestId, $open->getValue($requests)[$key]);
            $this->sendWorking(new PeerRequestWorkingDTO($signal->requestId, $freshUntil + 1_000));
            $this->network->within('a', $loop->tick(...));
            self::assertArrayNotHasKey($signal->requestId, $open->getValue($requests)[$key]);
            self::assertSame($freshUntil, $signalRecord->workingUntil);
            self::assertSame($otherExpiry, $armedAtMs->getValue($requests));
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $this->outcomes);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testWorkingCrossesAWriterCutAndEndsWithItsSession(): void
    {
        [$wire] = $this->openDeferredSignal();
        $held = $this->session('a', 'b');
        $remote = $this->session('b', 'a');
        $writer = $held->writer();
        $server = $this->network->server('a');
        $requests = new ReflectionProperty($server, 'requests')->getValue($server);
        $open = new ReflectionProperty($requests, 'open');
        $record = $open->getValue($requests)[spl_object_id($held)][$wire->requestId];
        $firstUntil = $this->requestExpiryMs($wire->deadlineAtMs);
        $this->sendWorking(new PeerRequestWorkingDTO($wire->requestId, $firstUntil));
        self::assertSame($firstUntil + 65_000, $record->expiresAtMs);

        $this->network->addNode('c');
        $this->network->link('a', 'c');
        $this->network->run();
        $other = $this->session('c', 'a');
        $otherPosition = $other->session->nextPosition();
        $this->sendWorking(new PeerRequestWorkingDTO($wire->requestId, $firstUntil + 1_000), 'c');
        self::assertTrue($other->session->hasReceipt($otherPosition));
        self::assertSame($firstUntil, $record->workingUntil);
        self::assertSame($firstUntil + 65_000, $record->expiresAtMs);

        $this->pipe->cut();
        $this->network->run();
        self::assertNull($held->writer());
        self::assertNull($remote->writer());

        $working = new PeerRequestWorkingDTO($wire->requestId, PHP_INT_MAX);
        $position = $remote->session->nextPosition();
        $this->sendWorking($working);
        self::assertSame($position, $remote->session->counters()->sent);
        self::assertSame($firstUntil, $record->workingUntil);

        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotSame($writer, $held->writer());
        self::assertTrue($remote->session->hasReceipt($position));
        self::assertSame(PHP_INT_MAX, $record->workingUntil);
        self::assertSame(PHP_INT_MAX, $record->expiresAtMs);
        self::assertSame([], $this->outcomes);

        $resumed->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($held, $this->session('a', 'b'));
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);

        $this->sendWorking($working);
        self::assertContains(PeerRequestWorkingDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $fresh->deliveredFrames('b')));
        self::assertSame([], $open->getValue($requests));
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
    }

    /** @param bool $resume Whether the position is taken while the session awaits a replacement writer */
    #[TestWith([false], 'current writer')]
    #[TestWith([true], 'next writer of the same session')]
    public function testWorkingFromTheReplyExtendsTheSignalWaitBeforeItsTerminalOutcome(bool $resume): void
    {
        [$wire, $reply] = $this->openDeferredSignal(started: false);
        $held = $this->session('b', 'a');
        $writer = $held->writer();
        $position = $held->session->nextPosition();
        $initialExpiry = $this->requestExpiryMs($wire->deadlineAtMs);
        $until = $initialExpiry;
        self::assertSame([], $this->outcomes);
        self::assertSame(PeerSendAdmission::Refused, $this->network->within('b', fn () => $reply->working($until)));
        self::assertSame($position, $held->session->nextPosition());
        self::assertTrue($reply->isPendingDeferred());
        $this->network->within('b', $reply->finishSignalWait(...));

        $pipe = $this->pipe;
        if ($resume) {
            $pipe->cut();
            $this->network->run();
            self::assertNull($held->writer());
        }
        self::assertSame(PeerSendAdmission::Accepted, $this->network->within('b', fn () => $reply->working($until)));
        self::assertSame($position, $held->session->counters()->sent);
        self::assertTrue($reply->isPendingDeferred());
        if ($resume) {
            $pipe = $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame($held, $this->session('b', 'a'));
            self::assertNotSame($writer, $held->writer());
        }
        $this->network->run();
        self::assertTrue($held->session->hasReceipt($position));

        $this->senderMs = $initialExpiry;
        $this->network->run();
        self::assertSame([], $this->outcomes);
        $this->network->within('b', $reply->done(...));
        self::assertFalse($reply->isPendingDeferred());
        self::assertSame(PeerSendAdmission::Refused, $this->network->within('b', fn () => $reply->working($until + 1_000)));
        $this->network->run();

        $lines = array_values(array_filter($pipe->deliveredFrames('b'), static fn (string $line): bool => in_array(
            ScriptedPeerTransport::frameType($line), [PeerRequestWorkingDTO::MESSAGE_TYPE, PeerRequestOutcomeDTO::MESSAGE_TYPE], true,
        )));
        self::assertEquals([
            new PeerRequestWorkingDTO($wire->requestId, $until),
            new PeerRequestOutcomeDTO($wire->requestId, DeliveryOutcome::Done),
        ], array_map(PeerDTO::fromWire(...), $lines));
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $this->outcomes);
    }

    public function testWorkingFromAnOpenReplyCannotFollowANewSession(): void
    {
        [$wire, $reply] = $this->openDeferredSignal();
        $held = $this->session('b', 'a');
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        $this->network->link('a', 'b');
        $this->network->run();
        $fresh = $this->session('b', 'a');
        self::assertNotSame($held, $fresh);
        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertTrue($reply->isPendingDeferred());
        $lastPosition = $fresh->session->counters()->sent;
        $until = $this->requestExpiryMs($wire->deadlineAtMs);

        self::assertSame(PeerSendAdmission::Refused, $this->network->within('b', fn () => $reply->working($until)));
        self::assertTrue($reply->isPendingDeferred());
        self::assertSame($lastPosition, $fresh->session->counters()->sent);
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
    }

    /**
     * @param bool $started Whether the worker's first transport byte has been written
     * @param ?Closure(int): PeerSendAdmission $onWorking Return path for work notices
     * @return array{PeerRequestWire, PeerRequestReply} Open confirmed signal and the receiver's deferred answer
     */
    private function openDeferredSignal(bool $started = true, ?Closure $onWorking = null): array
    {
        $reply = null;
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
            static function (
                string $agent, ?string $index, SignalDTO $signal, bool $relay, bool $upload, PeerRequestReply $answer,
            ) use (&$reply, $started): void {
                $reply = $answer;
                $answer->admitSignal();
                if ($started) {
                    $answer->finishSignalWait();
                }
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new SignalData());
        $this->sendRequest(new PeerSignalDTO('a', 'b', 'reader', '5', $signal), onWorking: $onWorking);
        $this->network->run();
        self::assertInstanceOf(PeerRequestReply::class, $reply);
        return [$this->outgoingRequest(PeerSignalDTO::MESSAGE_TYPE), $reply];
    }

    /**
     * @param string $type Frame being read from the original A-to-B connection
     * @return PeerRequestWire Request number and chosen deadline from the wire
     */
    private function outgoingRequest(string $type): PeerRequestWire
    {
        $line = array_find($this->pipe->deliveredFrames('a'), static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === $type);
        self::assertNotNull($line);
        $request = PeerRequestWire::envelopeOf(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
        self::assertNotNull($request);
        return $request;
    }

    /**
     * @param PeerRequestWorkingDTO $working Notice sent over the scripted peer transport
     * @param string $from Node whose session carries the notice
     */
    private function sendWorking(PeerRequestWorkingDTO $working, string $from = 'b'): void
    {
        self::assertTrue($this->network->within($from, fn () => $this->network->server($from)->sendToNode('a', $working)));
        $this->network->run();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheNextSessionKeepsItsWakeWhenTheHeadAnswersOrEnds(bool $end): void
    {
        $this->network->addNode('c');
        $other = $this->network->link('a', 'c');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $placement = $this->placement();
            $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
            $this->ask();
            $this->network->run();
            $waiters = new ReflectionProperty($placement, 'placementVerdictWaiters')->getValue($placement)['render:9'];
            [, $reply] = reset($waiters);
            $timer = $this->senderTimer($server);
            $head = $timer->getDeadline();
            self::assertNotNull($head);
            $this->senderMs += 10_000;
            $other->hold('c');
            $this->ask('c');
            $this->network->run();
            self::assertSame($head, $timer->getDeadline());

            if ($end) {
                $writer = $held->writer();
                $this->pipe->cut();
                $this->network->run();
                $this->network->link('a', 'b');
                $this->network->run();
                self::assertSame($held, $this->session('a', 'b'));
                self::assertNotSame($writer, $held->writer());
                self::assertSame($head, $timer->getDeadline());
                $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
            } else {
                $this->network->within('b', $reply->done(...));
                $this->network->run();
            }
            self::assertGreaterThan($head, $timer->getDeadline());
            $this->network->within('a', $loop->tick(...));
            self::assertSame([$end ? DeliveryOutcome::Unknown : DeliveryOutcome::Done], array_column($this->outcomes, 'outcome'));

            $other->release('c');
            $this->network->run();
            $this->network->within('a', $loop->tick(...));
            self::assertNull($timer->getDeadline());
            self::assertCount(2, $this->outcomes);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testTheSenderExpiresAnAcceptedTurnBeforeItTakesASequence(): void
    {
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $before = $held->session->counters()->sent;
        $publish = null;
        $this->network->within('a', function () use ($server, $held, &$publish): void {
            $held->writeAfterFreezePublication(
                static function (): void {}, ['render:9'], false,
                afterWindowInput: static function (Closure $attach) use (&$publish): void {
                    $publish = $attach;
                },
            );
            $server->request('b', new PeerPlacementRequestDTO('render', '9', 7), function (PeerRequestOutcome $outcome): void {
                $this->outcomes[] = $outcome;
            }, mayAdmit: static fn (): bool => false);
        });
        self::assertSame($before, $held->session->counters()->sent);
        self::assertSame([], $this->outcomes);

        $this->senderMs = $this->requestExpiryMs($this->senderMs + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS);
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
        $this->network->within('a', $publish);
        $this->network->run();
        self::assertSame($before, $held->session->counters()->sent);
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheSenderLeavesAnotherPortionAfterExpiryOrSessionEnd(bool $end): void
    {
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $this->pipe->cut();
        $this->network->run();
        $loop = new EventLoop();
        $log = tempnam(sys_get_temp_dir(), 'peer-request');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            for ($i = 0; $i <= PeerPayloadSpan::BLOCK_FRAMES; ++$i) {
                $this->ask();
            }
            $timer = $this->senderTimer($server);
            self::assertNotNull($timer->getDeadline());
            if ($end) {
                $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
                self::assertNull($timer->getDeadline());
            } else {
                $this->senderMs = $this->requestExpiryMs($this->senderMs + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS);
                $timer->armAt(0.0);
                $this->network->within('a', $loop->tick(...));
                self::assertSame([], $this->outcomes);
                self::assertSame(PeerPayloadSpan::BLOCK_FRAMES, substr_count((string)file_get_contents($log), 'Peer request deadline elapsed'));
            }
            $this->network->within('a', $loop->tick(...));
            self::assertCount(PeerPayloadSpan::BLOCK_FRAMES, $this->outcomes);
            $this->network->within('a', $loop->tick(...));
            $expected = new PeerRequestOutcome($end ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Unknown);
            self::assertEquals(array_fill(0, PeerPayloadSpan::BLOCK_FRAMES + 1, $expected), $this->outcomes);
            self::assertNull($timer->getDeadline());
        } finally {
            $server->detachEventLoop();
            $loop->close();
            Logger::resetLogFile();
            unlink($log);
        }
    }

    /** @param bool $retire Whether retirement drains the remaining batch */
    #[TestWith([false], 'next portion')]
    #[TestWith([true], 'retirement')]
    public function testEndingTheSessionReleasesWorkingRelaysInPortions(bool $retire): void
    {
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $count = PeerPayloadSpan::BLOCK_FRAMES + 1;
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::exactly($count))->method('deliverSignalToAgent')->willReturnCallback(
            static function (string $agent, ?string $index, SignalDTO $signal, bool $relay, bool $upload, PeerRequestReply $answer): void {
                $answer->admitSignal();
                $answer->finishSignalWait();
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new SignalData());
        $proofs = [];
        for ($i = 0; $i < $count; ++$i) {
            $relay = new stdClass();
            $proofs[] = WeakReference::create($relay);
            $this->sendRequest(
                new PeerSignalDTO('a', 'b', 'reader', '5', $signal),
                onWorking: static function (int $until) use ($relay): PeerSendAdmission {
                    $relay->until = $until;
                    return PeerSendAdmission::Accepted;
                },
            );
            unset($relay);
        }
        $this->network->run();
        self::assertTrue($held->session->hasReceipt($held->session->counters()->sent));
        self::assertSame([], $this->outcomes);
        $live = static fn (WeakReference $proof): bool => $proof->get() !== null;
        self::assertCount($count, array_filter($proofs, $live));

        $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        self::assertCount($count, array_filter($proofs, $live));
        self::assertSame([], $this->outcomes);
        $this->network->within('a', $server->onTick(...));
        self::assertSame([PeerPayloadSpan::BLOCK_FRAMES], array_keys(array_filter($proofs, $live)));
        self::assertCount(PeerPayloadSpan::BLOCK_FRAMES, $this->outcomes);

        $this->network->within('a', $retire ? $server->finishPeerCleanup(...) : $server->onTick(...));
        self::assertSame([], array_filter($proofs, $live));
        self::assertCount($retire ? PeerPayloadSpan::BLOCK_FRAMES : $count, $this->outcomes);
    }

    public function testARefusedTimerRegistrationSettlesItsHeadAndRearmsTheNextRequest(): void
    {
        $server = $this->network->server('a');
        $requests = new ReflectionProperty($server, 'requests')->getValue($server);
        $arms = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$arms): void {
            if (++$arms === 1) {
                throw new RuntimeException('Request timer temporarily unavailable');
            }
        });
        $log = tempnam(sys_get_temp_dir(), 'peer-request');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->pipe->hold('b');
            $this->ask();
            $this->senderMs += 10_000;
            $this->ask();
            $requests->bind($loop);
            $timer = $this->senderTimer($server);
            self::assertSame(1, $arms);
            self::assertNull($timer->getDeadline());
            self::assertSame([], $this->outcomes);
            $this->network->within('a', $loop->tick(...));
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
            self::assertNotNull($timer->getDeadline());
            self::assertSame(1, substr_count((string)file_get_contents($log), 'Could not arm peer request deadline'));

            $this->pipe->release('b');
            $this->network->run();
            $this->network->within('a', $loop->tick(...));
            self::assertSame([DeliveryOutcome::Unknown, DeliveryOutcome::Refused], array_column($this->outcomes, 'outcome'));
            self::assertNull($timer->getDeadline());
        } finally {
            $requests->bind(null);
            $loop->close();
            Logger::resetLogFile();
            unlink($log);
        }
    }

    public function testADeadlineAtTheIntegerLimitUsesABoundedNativeWake(): void
    {
        $server = $this->network->server('a');
        $loop = new EventLoop();
        $log = tempnam(sys_get_temp_dir(), 'peer-request');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->pipe->hold('b');
            $this->senderMs = PHP_INT_MAX - 1;
            $this->ask();
            $this->network->run();
            $outgoing = array_values(array_filter($this->pipe->deliveredFrames('a'), static fn (string $line): bool =>
                ScriptedPeerTransport::frameType($line) === PeerPlacementRequestDTO::MESSAGE_TYPE));
            self::assertCount(1, $outgoing);
            $wire = PeerRequestWire::envelopeOf(json_decode($outgoing[0], true, flags: JSON_THROW_ON_ERROR));
            self::assertSame(PHP_INT_MAX, $wire->deadlineAtMs);
            $this->senderMs = $this->receiverMs;
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $timer = $this->senderTimer($server);
            $wake = $timer->getDeadline();
            self::assertNotNull($wake);
            $now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
            self::assertLessThanOrEqual(TimeConstants::SECONDS_PER_DAY, $wake - $now);
            self::assertSame([], $this->outcomes);

            $this->senderMs = PHP_INT_MAX;
            $timer->armAt(0.0);
            $this->network->within('a', $loop->tick(...));
            $this->network->within('a', $loop->tick(...));
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
            self::assertNull($timer->getDeadline());
        } finally {
            $server->detachEventLoop();
            $loop->close();
            Logger::resetLogFile();
            unlink($log);
        }
    }

    public function testTheSenderCancelsTheWakeOnRefusalAndRetirementAndRearmsOnBind(): void
    {
        $server = $this->network->server('a');
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $timer = $this->senderTimer($server);
            $this->network->within('a', function () use ($server): void {
                $server->request('b', new PeerPlacementRequestDTO('render', '9', 7), function (PeerRequestOutcome $outcome): void {
                    $this->outcomes[] = $outcome;
                }, mayAdmit: static fn (): bool => false);
            });
            self::assertNull($timer->getDeadline());
            $this->network->within('a', $loop->tick(...));
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $this->outcomes);

            $this->pipe->hold('b');
            $this->ask();
            self::assertNotNull($timer->getDeadline());
            $server->detachEventLoop();
            self::assertNull($timer->getDeadline());
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $rebound = $this->senderTimer($server);
            self::assertNotSame($timer, $rebound);
            self::assertNotNull($rebound->getDeadline());
            $this->network->within('a', $server->finishPeerCleanup(...));
            self::assertNull($rebound->getDeadline());
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $this->outcomes);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testNativeLoopDeliversOnlyOnePortionOfSenderCallbacksPerTurn(): void
    {
        $server = $this->network->server('a');
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            for ($i = 0; $i <= PeerPayloadSpan::BLOCK_FRAMES; ++$i) {
                $this->ask('missing');
            }
            self::assertSame([], $this->outcomes);
            $this->network->within('a', $loop->tick(...));
            self::assertCount(PeerPayloadSpan::BLOCK_FRAMES, $this->outcomes);
            $this->network->within('a', $loop->tick(...));
            $expected = array_fill(0, PeerPayloadSpan::BLOCK_FRAMES + 1, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            self::assertEquals($expected, $this->outcomes);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testNativeLoopContinuesSenderCallbacksAfterEntropyRefusal(): void
    {
        $server = $this->network->server('a');
        $loop = new EventLoop();
        $entropyFailure = new RandomException('Peer outcome entropy source unavailable');
        $expected = new PeerRequestOutcome(DeliveryOutcome::NotDelivered);
        try {
            $this->network->within('a', function () use ($server, $loop, $entropyFailure): void {
                $server->attachEventLoop($loop);
                $server->request(
                    'missing',
                    new PeerPlacementRequestDTO('render', '9', 7),
                    function (PeerRequestOutcome $outcome) use ($entropyFailure): void {
                        $this->outcomes[] = $outcome;
                        throw $entropyFailure;
                    },
                );
            });
            $this->ask('missing');
            self::assertSame([], $this->outcomes);

            try {
                $this->network->within('a', $loop->tick(...));
                self::fail('The native loop must propagate the entropy refusal');
            } catch (RandomException $failure) {
                self::assertSame($entropyFailure, $failure);
            }
            self::assertEquals([$expected], $this->outcomes);
            self::assertFalse($server->isReadyToShutdown());

            $this->network->within('a', $loop->tick(...));
            self::assertEquals([$expected, $expected], $this->outcomes);
            self::assertTrue($server->isReadyToShutdown());
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testEndingTheAskingSessionReleasesPlacementProofsInPortions(): void
    {
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $placement = new ClusterPlacement('a', $server, $this->createStub(PlacementExecutor::class));
        $loop = new EventLoop();
        $proofs = [];
        $closed = [];
        $placement->setRetryWake(static function (string $agentId) use (&$closed): void {
            $closed[] = $agentId;
        });
        try {
            $this->network->within('a', function () use ($placement, $server, $loop, $held, &$proofs): void {
                $this->observeMaster('b', 7);
                $placement->enableHostedStopRejoin();
                $placement->recognizeHostedPlacementLeader('b', 7);
                $server->attachEventLoop($loop);
                $order = new PlacementId('b', 7, 1);
                for ($i = 0; $i <= 2 * PeerPayloadSpan::BLOCK_FRAMES; ++$i) {
                    $basis = $placement->requirePlacement('policy', 'idle-' . $i, admittedOrder: $order);
                    self::assertNotNull($basis);
                    $proofs['policy:idle-' . $i] = WeakReference::create($basis);
                }
                unset($basis);
                $now = hrtime(true) / 1e9;
                foreach ([10.0, 20.0] as $elapsed) {
                    $placement->tick($now + $elapsed);
                    self::assertNull($placement->onDemandRetryAt('policy:idle-0'));
                    self::assertNull($placement->requirePlacement('policy', 'idle-0', admittedOrder: $order));
                }
                $held->session->end(PeerSessionEndReason::Silence);
            });
            $live = static fn (WeakReference $proof): bool => $proof->get() !== null;
            self::assertCount(2 * PeerPayloadSpan::BLOCK_FRAMES + 1, array_filter($proofs, $live));
            self::assertSame([], $closed);
            foreach ([PeerPayloadSpan::BLOCK_FRAMES + 1, 1, 0] as $remaining) {
                $this->network->within('a', $loop->tick(...));
                self::assertCount($remaining, array_filter($proofs, $live));
                self::assertSame(array_slice(array_keys($proofs), 0, count($proofs) - $remaining), $closed);
                self::assertSame(array_slice(array_keys($proofs), count($closed)), array_keys(array_filter($proofs, $live)));
            }
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testSuccessfulReturnSuppliesAnEmptyAnswerUnlessDeferred(): void
    {
        $outcomes = [];
        $send = static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };
        $deferred = new PeerRequestReply($send);
        $deferred->defer();
        $deferred->returned();
        self::assertSame([], $outcomes);
        new PeerRequestReply($send)->returned();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $outcomes);
        $deferred->refuse(DeliveryRefusalReason::NotLeader);
        self::assertEquals(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader), $outcomes[1]);
    }

    public function testWrittenUnacknowledgedRequestIsUnknownAfterSessionEnd(): void
    {
        $held = $this->session('a', 'b');
        $this->pipe->hold('a');
        $this->ask();
        $this->network->run();
        self::assertGreaterThan($held->session->counters()->acknowledged, $held->session->writtenThrough());
        $this->pipe->cut();
        $this->network->run();
        $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAcknowledgedRequestIsUnknownWhenItsAnswerIsLostOrStillDeferred(bool $loseAnswer): void
    {
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $this->ask();
        $this->network->run();
        $held = $this->session('a', 'b');
        self::assertSame($held->session->counters()->sent, $held->session->counters()->acknowledged);
        self::assertSame([], $this->outcomes);
        if ($loseAnswer) {
            $this->pipe->hold('b');
            $this->network->within('b', fn () => $placement->onAgentStatus('host', PeerAgentStatusDTO::started('render', '9', 1)));
            $this->network->run();
        }
        $this->pipe->cut();
        $this->network->run();
        $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($held, $this->session('a', 'b'));
        $this->network->within('b', $placement->onLostLeadership(...));
        $this->network->run();
        self::assertNotContains(PeerRequestOutcomeDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $fresh->deliveredFrames('b')));
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
    }

    public function testSecondAnswerProducesOnlyOneOutcome(): void
    {
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $this->ask();
        $this->network->run();
        $group = new ReflectionProperty(ClusterPlacement::class, 'placementVerdictWaiters')->getValue($placement)['render:9'];
        [, $reply] = reset($group);
        $log = tempnam(sys_get_temp_dir(), 'peer-request');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->network->within('b', static function () use ($reply): void {
                $reply->done();
                $reply->refuse(DeliveryRefusalReason::NotLeader);
            });
            $this->network->run();
            self::assertStringContainsString('Ignoring a second answer to a peer request', (string)file_get_contents($log));
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $this->outcomes);
        $types = array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames('b'));
        self::assertSame(1, array_count_values($types)[PeerRequestOutcomeDTO::MESSAGE_TYPE]);
    }

    #[TestWith(['connected'])]
    #[TestWith(['resume'])]
    #[TestWith(['end'])]
    public function testRtWritesAndEarlierAgentStatusPrecedeTheVerdictAndTheFollowingRequest(string $ending): void
    {
        $server = $this->network->server('b');
        $held = $this->session('b', 'a');
        $server->setRtSyncStreamWake(static function (): void {});
        $stream = $held->rtSyncStream();
        $received = [];
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('captureRtSyncReceipt')->willReturnCallback(static fn (string $node) =>
            new RtReplicaOriginMap()->captureConfirmation($node, new RtNodeSourceMap()));
        $sink->method('applyRemoteRtSync')->willReturnCallback(
            static function (string $node, string $type, SignalDTO $signal) use (&$received): void {
                $received[] = $signal->data->stateId;
                RtSyncStreamSettle::settle($signal->data, true);
            },
        );
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Started));
        $before = $held->session->counters()->sent;
        $sender = $this->session('a', 'b');
        $this->pipe->hold('b');
        $stream->send(new RtSyncDeletedSignalData(HilosSessionRotation::RT_COLLECTION, 'first'), 'b');
        $this->network->within('b', static fn () => $stream->pump(new RtWorkBudget()));
        $this->network->run();
        self::assertFalse($stream->isWriting());
        self::assertSame([], $received);
        $stream->send(new RtSyncDeletedSignalData(HilosSessionRotation::RT_COLLECTION, 'second'), 'b');
        $order = new PlacementId('a', 7, 1);
        $status = new PeerRequestOutcomeDTO(7, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started('render', '9', 1, $order, 7));
        $this->network->within('b', static fn () => $server->sendToNode('a', $status));
        $this->network->within('a', function () use (&$received): void {
            $this->network->server('a')->request('b', new PeerPlacementRequestDTO('render', '9', 7),
                function (PeerRequestOutcome $outcome) use (&$received): void {
                    $received[] = $outcome->outcome;
                    $this->outcomes[] = $outcome;
                });
        });
        $this->network->run();
        $reverse = [];
        $writer = $held->writer();
        if ($ending === 'end') {
            new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($writer, 0);
        }
        $this->network->within('b', static function () use ($server, &$reverse): void {
            $server->request('a', new PeerPlacementRequestDTO('render', '9', 7),
                static function (PeerRequestOutcome $outcome) use (&$reverse): void {
                    $reverse[] = $outcome;
                });
        });
        $positions = [$before + 1, $before + 2, $before + 3];
        self::assertSame($positions[2], $held->session->counters()->sent);
        $retained = new ReflectionProperty(PeerSession::class, 'outstanding')->getValue($held->session);
        self::assertSame(3, $retained->frames);
        $payloads = array_map(static fn (int $offset): array => json_decode($retained->payload($offset), true, flags: JSON_THROW_ON_ERROR),
            [0, 1, 2]);
        $types = [PeerRequestOutcomeDTO::MESSAGE_TYPE, PeerRequestOutcomeDTO::MESSAGE_TYPE, PeerPlacementRequestDTO::MESSAGE_TYPE];
        self::assertSame($types, array_column($payloads, PeerDTO::TYPE));
        self::assertSame(2, $payloads[0][PeerSessionWire::FIELD_AFTER]);
        self::assertEquals($status, PeerDTO::fromWire($retained->payload(0)));
        self::assertSame([], $this->outcomes);
        self::assertSame([], $reverse);
        if ($ending === 'end') {
            self::assertSame($positions[1], $held->session->writtenThrough());
            self::assertSame($sender->session->counters()->sent, $sender->session->writtenThrough());
        }
        if ($ending === 'connected') {
            $this->pipe->release('b');
            $this->network->run();
        } else {
            $this->pipe->cut();
            $this->network->run();
            self::assertSame($positions[2], $held->session->counters()->sent);
            self::assertSame([], $this->outcomes);
            self::assertSame([], $reverse);
            if ($ending === 'end') {
                $this->network->within('b', fn () => $held->session->end(PeerSessionEndReason::Silence));
                $this->network->within('a', fn () => $sender->session->end(PeerSessionEndReason::Silence));
            }
            $this->pipe = $this->network->link('a', 'b');
            $this->network->run();
            if ($ending === 'end') {
                self::assertNotSame($held, $this->session('b', 'a'));
                self::assertNotSame($sender, $this->session('a', 'b'));
                self::assertSame([DeliveryOutcome::Unknown], $received);
                self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
                self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $reverse);
                foreach (['a', 'b'] as $side) {
                    $seen = array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames($side));
                    self::assertNotContains(PeerRequestOutcomeDTO::MESSAGE_TYPE, $seen);
                    self::assertNotContains(PeerPlacementRequestDTO::MESSAGE_TYPE, $seen);
                }
                return;
            }
            self::assertSame($held, $this->session('b', 'a'));
            self::assertSame($sender, $this->session('a', 'b'));
            $bootstrap = array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames('b'));
            self::assertNotContains(PeerTopicSnapshotDTO::MESSAGE_TYPE, $bootstrap);
        }
        $numbered = array_values(array_filter(
            array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $this->pipe->deliveredFrames('b')),
            static fn (array $header): bool => in_array($header[PeerDTO::TYPE], $types, true),
        ));
        self::assertSame($positions, array_column($numbered, PeerSessionWire::FIELD_SEQUENCE));
        foreach ($numbered as $offset => $header) {
            unset($header[PeerSessionWire::FIELD_SEQUENCE], $header[PeerSessionWire::FIELD_ACKNOWLEDGED]);
            self::assertSame($payloads[$offset], $header);
        }
        self::assertSame($positions[2], $sender->session->receivedThrough());
        self::assertLessThan(2, $sender->rtSyncStream()->incomingCompletedThrough());
        self::assertSame(['first'], $received);
        self::assertSame([], $this->outcomes);
        self::assertSame([], $reverse);
        $this->network->within('b', static fn () => $stream->pump(new RtWorkBudget()));
        $this->network->run();
        self::assertSame(['first', 'second', DeliveryOutcome::Done], $received);
        $ordered = [PeerRtSyncStreamDTO::MESSAGE_TYPE, ...$types, PeerRtSyncStreamDTO::MESSAGE_TYPE];
        $seen = array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames('b'));
        self::assertSame($ordered, array_values(array_intersect($seen, $ordered)));
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done,
            reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7))], $this->outcomes);
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $reverse);
    }


    public function testTheIncomingAfterDeadlineExpiresAndReleasesAGroupWhileRtIsStopped(): void
    {
        $executor = new FakePlacementExecutor();
        $this->placeHost($executor);
        $sender = $this->session('a', 'b');
        $receiver = $this->session('b', 'a');
        $server = $this->network->server('b');
        $loop = new EventLoop();
        try {
            $this->network->within('b', fn () => $server->attachEventLoop($loop));
            $this->network->server('a')->setRtSyncStreamWake(static function (): void {});
            $stream = $sender->rtSyncStream();
            $stream->send(new RtSyncDeletedSignalData(HilosSessionRotation::RT_COLLECTION, 'before placement'), 'a');

            // Simulate control already staged while the first RT operation has yet to reach the receiver.
            $frame = new PeerPlaceAgentDTO('render', '9', new PlacementId('a', 7, 1));
            $wire = new PeerRequestWire(19, $this->receiverMs + 1_000);
            $payload = PeerSessionWire::packAfter($wire->line($frame), $frame->frameDelivery(), $stream->outgoingRevision());
            $sequence = $sender->session->nextPosition();
            $this->network->within('a', static fn () => $sender->session->send($payload, $frame->getType()));

            $restart = new PeerAgentRestartDTO('restart', 'a', 'render', '9', 'b', false);
            $door = $this->createMock(AgentRestartDoor::class);
            $door->expects(self::once())->method('requestPeerAgentRestart')->with(self::equalTo($restart));
            new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($server, $door);
            $this->sendRequest($restart);
            $this->network->run();

            self::assertTrue($sender->session->hasReceipt($sequence));
            self::assertSame([], $this->outcomes);
            $deadlines = $server->incomingRequestDeadlines();
            $timer = new ReflectionProperty($deadlines, 'timer')->getValue($deadlines);
            self::assertNotNull($timer->getDeadline());
            $this->receiverMs = $wire->deadlineAtMs;
            $timer->armAt(0.0);
            $this->network->within('b', $loop->tick(...));
            $this->network->within('b', $loop->tick(...));
            $this->network->run();

            $outcomes = array_values(array_filter($this->pipe->deliveredFrames('b'), static fn (string $line): bool =>
                ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE));
            self::assertCount(2, $outcomes);
            self::assertEquals(new PeerRequestOutcomeDTO($wire->requestId, DeliveryOutcome::Expired), PeerDTO::fromWire($outcomes[0]));
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $this->outcomes);
            self::assertSame([], $executor->executed);
            self::assertSame(0, $receiver->rtSyncStream()->incomingCompletedThrough());
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRequestWaitingBehindAnAgentVerdictResumesOrSettlesAtSessionEnd(bool $resume): void
    {
        $held = $this->session('a', 'b');
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $stream = $held->link()->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $status = new PeerRequestOutcomeDTO(7, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started('render', '9', 1));
        self::assertTrue($this->network->within('a', static fn () => $server->sendToNode('b', $status)));
        $placement = $this->placement(node: 'a');
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Started));
        $before = $held->session->counters()->sent;
        $reverse = [];
        $this->network->within('b', function () use (&$reverse): void {
            $this->network->server('b')->request('a', new PeerPlacementRequestDTO('render', '9', 7),
                static function (PeerRequestOutcome $outcome) use (&$reverse): void {
                    $reverse[] = $outcome;
                });
        });
        $this->network->run();
        self::assertSame([], $reverse);
        $this->ask();
        self::assertSame($before + 2, $held->session->counters()->sent);
        $this->network->run();
        $reader = $this->session('b', 'a');
        $outcomes = array_values(array_filter($this->pipe->deliveredFrames('a'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE));
        self::assertCount(2, $outcomes);
        self::assertEquals($status, PeerDTO::fromWire($outcomes[0]));
        self::assertSame(1, json_decode($outcomes[0], true, flags: JSON_THROW_ON_ERROR)[PeerSessionWire::FIELD_AFTER]);
        self::assertSame(0, $reader->rtSyncStream()->incomingCompletedThrough());
        self::assertSame([], $this->outcomes);
        self::assertSame([], $reverse);
        if ($resume) {
            $this->pipe->cut();
            $this->network->run();
            $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame($held, $this->session('a', 'b'));
            $this->network->within('a', static fn () => $stream->pump(new RtWorkBudget()));
        } else {
            $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        }
        $this->network->run();
        if ($resume) {
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $this->outcomes);
            self::assertEquals([new PeerRequestOutcome(
                DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7),
            )], $reverse);
        } else {
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
            $this->network->within('b', static fn () => $reader->session->end(PeerSessionEndReason::Silence));
            $this->network->run();
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $reverse);
        }
    }

    /**
     * @param PeerNodeSession $session Requester's live session on the placement leader
     * @return Closure(): void Releases the earlier hosted publication for the requested address
     */
    private function holdHostedSnapshot(PeerNodeSession $session): Closure
    {
        $server = $this->network->server('b');
        $picture = new HostedAgentsPicture([new PeerPlacedAgentEntry('render', '9')], null);
        $release = null;
        $this->network->within('b', static function () use ($server, $session, $picture, &$release): void {
            $server->registerPlacementTopic(
                PeerTopicName::HostedAgents,
                $picture,
                static function (): void {},
                snapshotKeys: static fn (): array => $picture->entriesByOrderKey(),
                snapshotBarrier: static function (PeerNodeSession $recipient, Closure $send) use ($session, &$release): void {
                    self::assertSame($session, $recipient);
                    $release = $send;
                },
            );
            $server->startPlacementTopic($session, PeerTopicName::HostedAgents);
        });
        self::assertInstanceOf(Closure::class, $release);
        return $release;
    }

    /**
     * @param PeerNodeSession $session Session whose hosted publication can hold the replies
     * @return int Control turns awaiting a hosted position
     */
    private function pendingHostedTurns(PeerNodeSession $session): int
    {
        $topic = $session->placementTopic(PeerTopicName::HostedAgents);
        return count(new ReflectionProperty(PeerPlacementTopicSession::class, 'dependents')->getValue($topic));
    }
}
