<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentFailureKey;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use Closure;
use ErrorException;
use Generator;
use Hilos\Cluster\AgentSignalMesh;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestWorkingDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Request\PeerPendingRequest;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequests;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Request\PeerSignalDeadlines;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementDuty;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\StandaloneLeadership;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\AgentSignalHold;
use Hilos\Core\Daemon\AgentSignalHolds;
use Hilos\Core\Daemon\DaemonDeparture;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\MasterHeartbeat;
use Hilos\Core\Daemon\ParkedAgentSignal;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalDispatchPhase;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\Destination\Destination;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\Destination\UnknownAgentDestination;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\UnconfirmedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestSession;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerPipe;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerTransport;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Tests\Unit\Cluster\Placement\SnapshotTestLeadership;
use Hilos\Utils\LogLevel;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Random\RandomException;
use ReflectionProperty;
use RuntimeException;
use Socket;
use WeakReference;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;

require_once __DIR__ . '/DaemonManagerHeldAgentSignalTest.php';
require_once __DIR__ . '/WorkerServerSilentWorkerTest.php';

/** Master dispatch carries an addressed delivery from the originating agent through its last peer hop. */
final class DaemonManagerPeerSignalOutcomeTest extends TestCase
{
    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private EventLoop $loop;
    private SilentWorkerDeliveryMaster $master;
    private SilentWorkerServer $workers;
    private SilentWorkerClient $client;
    private Socket $workerEnd;
    private int $senderTimeMs = 100_000;
    /** @var class-string<Hilos> Application whose registry preceded this fixture */
    private string $previousApp;

    protected function setUp(): void
    {
        $this->previousApp = Hilos::appClass();
        $this->network = new ScriptedPeerNetwork();
        Hilos::$env = new class extends EnvAccessor {
            public function effectiveValueFor(string $key): mixed
            {
                return $key === EnvConstants::DAEMON_LOG_FILE->name
                    ? sys_get_temp_dir() . '/daemon.log' : parent::effectiveValueFor($key);
            }
        };
        $this->loop = new EventLoop();
        $roster = new SilentWorkerRoster();
        $this->workers = new SilentWorkerServer('localhost', 0, 'worker.php', '.', $roster);
        $this->master = new SilentWorkerDeliveryMaster($roster, $this->loop, $this->workers);
        $this->network->addNode('a', requestNowMs: fn (): int => $this->senderTimeMs);
        $this->network->addNode('b', router: Hilos::$sr, requestNowMs: fn (): int => $this->workers->signalTimeMs);
        $this->network->within('b', function (): void {
            Hilos::$cluster->registerLeadership(new StandaloneLeadership());
            Hilos::$cluster->registerAgentSignalSink($this->master);
        });
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();

        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$socket, $this->workerEnd] = $pair;
        socket_set_nonblock($socket);
        socket_set_nonblock($this->workerEnd);
        $this->client = new SilentWorkerClient($socket, $roster, $this->workers);
        $this->workers->acceptWorker($this->client);
        $this->report($this->workers->launchChild(false)->registration);
        self::assertTrue($this->client->isRegistered());
    }

    protected function tearDown(): void
    {
        new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
        $this->client->close();
        socket_close($this->workerEnd);
        $this->loop->close();
        $this->network->close();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        parent::tearDown();
    }

    /**
     * @param DeliveryOutcome $outcome Worker verdict for the released signal
     * @param ?DeliveryRefusalReason $reason Reason carried by a refusal
     */
    #[TestWith([DeliveryOutcome::Done, null])]
    #[TestWith([DeliveryOutcome::Expired, null])]
    #[TestWith([DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed])]
    public function testRequestWaitsThroughStartAndAnswersOnceOnTheWorkerReport(DeliveryOutcome $outcome, ?DeliveryRefusalReason $reason): void
    {
        $this->request(17);
        self::assertSame([], $this->outcomes());
        $this->report(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        self::assertSame(130_000, $message->deadlineAtMs);
        self::assertNull($message->peerReply);
        self::assertSame([], $this->outcomes());

        $report = new WorkerAgentSignalOutcomeDTO($message->deliveryId, $outcome, $reason);
        $this->report($report, $report);
        self::assertEquals([new PeerRequestOutcomeDTO(17, $outcome, $reason)], $this->outcomes());
    }

    public function testBusyRefusesBeforeWritingWithTheWorkersDeclaredEnd(): void
    {
        $this->startHost();
        $this->client->epochUs = 100_000_000;
        $this->report(new WorkerLongOperationDTO('hosted', 'copy', 35));

        $this->request(18);
        self::assertEquals([
            new PeerRequestOutcomeDTO(18, DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, until: 135_000),
        ], $this->outcomes());
        self::assertSame([], $this->agentMessages());
    }

    /** @param bool $notPlaced Whether placement or worker startup ends the wait */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testEarlyRefusalSettlesOnlyRequestsHeldForThatAgent(bool $notPlaced): void
    {
        $this->request(21);
        $this->request(22, agent: 'neighbor');
        $this->request(23);
        self::assertSame([], $this->outcomes());

        if ($notPlaced) {
            $this->network->within('b', fn () => $this->master->onAgentNotPlaced('hosted', null, 'unplaced: no capable node'));
        } else {
            $this->report(new WorkerAgentStartFailedDTO('hosted', 'hosted', reason: 'unavailable'));
        }
        $this->dispatch();
        $reason = $notPlaced ? DeliveryRefusalReason::NoAgent : DeliveryRefusalReason::StartRefused;
        self::assertEquals([
            new PeerRequestOutcomeDTO(21, DeliveryOutcome::Refused, $reason),
            new PeerRequestOutcomeDTO(23, DeliveryOutcome::Refused, $reason),
        ], $this->outcomes());
        $this->report(new WorkerAgentStartedDTO('neighbor', 'neighbor'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        self::assertSame('neighbor', $message->agentId);
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([
            new PeerRequestOutcomeDTO(21, DeliveryOutcome::Refused, $reason),
            new PeerRequestOutcomeDTO(23, DeliveryOutcome::Refused, $reason),
            new PeerRequestOutcomeDTO(22, DeliveryOutcome::Done),
        ], $this->outcomes());
    }

    public function testTheDeadlineAndAddressAreCheckedBeforeLocalDelivery(): void
    {
        $this->request(25, deadline: 100_000);
        $this->request(26, target: 'elsewhere');
        self::assertEquals([
            new PeerRequestOutcomeDTO(25, DeliveryOutcome::Expired),
            new PeerRequestOutcomeDTO(26, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent),
        ], $this->outcomes());
        self::assertFalse($this->master->getAgentManagerDaemon()->hasAgent('hosted'));
    }

    /** @param bool $cut Whether a replacement writer resumes the same peer session before expiry */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testNearestPeerDeadlineWithdrawsOnlyItsPlacementHold(bool $cut): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $this->bindPolicyPlacement($mesh);
        $server = $this->network->server('b');
        $this->network->within('b', fn () => $server->attachEventLoop($this->loop));
        $sender = $this->network->server('a');
        $writer = $server->activeLinkSnapshot()['a'];
        $reader = $sender->activeLinkSnapshot()['b'];
        $session = $writer->nodeSession();
        $senderSession = $reader->nodeSession();
        $prefix = $session->session->admittedThrough();
        $wireStart = count($this->pipe->deliveredFrames('b'));

        $holds = $this->master->agentSignalHolds();
        $deadlines = new ReflectionProperty(PeerServer::class, 'signalDeadlines')->getValue($server);
        $armedAt = new ReflectionProperty(PeerSignalDeadlines::class, 'armedAt');
        $this->request(80, 'policy', deadline: 109_000);
        $laterHold = $holds->get($holds->getWatermark());
        self::assertNotNull($laterHold);
        $timer = $this->peerSignalTimer();
        $later = $timer->getDeadline();
        self::assertNotNull($later);
        self::assertSame(109_000, $armedAt->getValue($deadlines));
        $this->request(81, 'policy', deadline: 101_000);
        $earlierHold = $holds->getWatermark();
        $earlier = $timer->getDeadline();
        self::assertSame($timer, $this->peerSignalTimer());
        self::assertLessThan($later, $earlier);
        self::assertSame(101_000, $armedAt->getValue($deadlines));
        self::assertCount(1, $mesh->sent);
        self::assertSame(2, $holds->getParkedCount());

        if ($cut) {
            $this->pipe->cut();
            $this->network->run();
            $this->pipe = $this->network->link('a', 'b');
            $this->network->run();
            self::assertNotSame($writer, $server->activeLinkSnapshot()['a']);
            $writer = $server->activeLinkSnapshot()['a'];
            $reader = $sender->activeLinkSnapshot()['b'];
            self::assertSame($session, $writer->nodeSession());
            self::assertSame($senderSession, $reader->nodeSession());
            $wireStart = 0;
        }
        self::assertSame($writer, $session->writer());
        self::assertSame($this->pipe->endFor('b'), $writer->getSocket());
        self::assertSame($this->pipe->endFor('a'), $reader->getSocket());
        self::assertSame($timer, $this->peerSignalTimer());
        self::assertSame($earlier, $timer->getDeadline());

        self::assertSame($prefix, $session->session->admittedThrough());
        self::assertSame($prefix, $senderSession->session->receivedThrough());
        $this->workers->signalTimeMs = 101_000;
        $timer->armAt(0.0);
        $this->network->within('b', $this->loop->tick(...));
        $expired = new PeerRequestOutcomeDTO(81, DeliveryOutcome::Expired);
        self::assertSame(1, $holds->getParkedCount());
        self::assertNull($holds->get($earlierHold));
        self::assertSame($laterHold, $holds->get($laterHold->id));
        self::assertSame($timer, $this->peerSignalTimer());
        self::assertNotNull($timer->getDeadline());
        self::assertSame(109_000, $armedAt->getValue($deadlines));
        self::assertSame($prefix + 1, $session->session->admittedThrough());
        self::assertSame($prefix, $senderSession->session->receivedThrough());
        self::assertEquals([[$prefix + 1, $expired]], $this->drainPlacementDeadlineWire($writer, $reader, $wireStart));
        self::assertSame($prefix + 1, $senderSession->session->receivedThrough());

        $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[0][1],
            PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
        $this->dispatch();
        self::assertSame(0, $holds->getParkedCount());
        self::assertNull($timer->getDeadline());
        self::assertNull($armedAt->getValue($deadlines));
        self::assertSame($prefix + 2, $session->session->admittedThrough());
        self::assertEquals([
            [$prefix + 1, $expired],
            [$prefix + 2, new PeerRequestOutcomeDTO(80, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)],
        ], $this->drainPlacementDeadlineWire($writer, $reader, $wireStart));
        self::assertSame($prefix + 2, $senderSession->session->receivedThrough());
        self::assertSame([], $this->agentMessages());
    }

    public function testExpiryReleasesThePayloadOfASuspendedRepark(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        $server = $this->network->server('b');
        $this->network->within('b', fn () => $server->attachEventLoop($this->loop));
        $this->request(81, 'policy');
        $holds = $this->master->agentSignalHolds();
        $id = $holds->getWatermark();
        $payload = WeakReference::create($holds->get($id)->getSignal()->data);
        $this->request(82, 'policy', deadline: 109_000);
        $neighbor = $holds->getWatermark();
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $release = $this->network->within('b', function () use ($holds, $id, $dispatcher, $placement, $mesh): SignalDispatch {
            $dispatcher->queueSignalEffect(static function (): Generator { yield; }, null);
            $mesh->answerRequest($mesh->sent[0][1], PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host'));
            $placement->requirePlacement('policy', null);
            $mesh->answerRequest($mesh->sent[1][1], PeerPlacementVerdictDTO::placed('policy', null, 'other'));
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 1, [])));
            $holds->release($id);
            new ReflectionMethod(SignalDispatcher::class, 'advanceReleasedSignal')->invoke($dispatcher, $this->workers, null);
            $release = $dispatcher->signalDispatchState()->released;
            for ($step = 0; $step < 64 && $release->hasWork() && !$holds->get($id)->isParked(); ++$step) {
                $dispatcher->runSignalPortion($release, 1);
            }
            self::assertNotNull($release->reparkPlacementAsk);
            return $release;
        });
        $this->workers->signalTimeMs = 101_000;
        $this->peerSignalTimer()->armAt(0.0);
        $this->network->within('b', $this->loop->tick(...));
        $expired = new PeerRequestOutcomeDTO(81, DeliveryOutcome::Expired);
        self::assertEquals([$expired], $this->outcomes());
        self::assertSame([$neighbor], iterator_to_array($holds->agentCandidates('policy'), false));
        self::assertNull($payload->get(), 'The old release can still be waiting for its next portion');
        $this->network->within('b', static fn () => $dispatcher->runSignalPortion($release, 64));
        self::assertCount(2, $mesh->sent, 'The expired release cannot spend another ask');
        $this->dispatch();
        self::assertCount(3, $mesh->sent, 'The surviving peer still needs placement');
        self::assertSame([], $this->agentMessages());
        self::assertEquals([$expired], $this->outcomes());
        self::assertTrue($holds->get($neighbor)->isParked());
    }

    public function testExpiryReleasesThePayloadWhileDiscoveryAwaitsLocalStop(): void
    {
        $mesh = new FakePlacementMesh(['b' => ['slots=10']], linked: ['leader']);
        $placement = $this->bindPolicyPlacement($mesh);
        $server = $this->network->server('b');
        $this->network->within('b', function () use ($server, $placement): void {
            $server->attachEventLoop($this->loop);
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, new PlacementId('leader', 7, 1)));
        });
        $this->report(new WorkerAgentStartedDTO('policy', 'policy'));
        $mesh->holdRtWritesAnswered = true;
        $this->report(new WorkerAgentStoppedDTO('policy'));
        $this->dispatch();
        self::assertTrue($placement->hasPendingLocalStop('policy'));
        $this->request(81, 'policy');
        $holds = $this->master->agentSignalHolds();
        $hold = $holds->get($holds->getWatermark());
        self::assertTrue($hold->awaitingLocalStop);
        $payload = WeakReference::create($hold->getSignal()->data);
        $probe = $this->network->within('b', function (): Generator {
            $wake = new ReflectionProperty(WorkerServer::class, 'agentHoldWake')->getValue($this->workers);
            $wake('policy');
            $state = SignalDispatcherFixture::owner($this->master)->signalDispatchState();
            $probe = $state->agentDiscoveries['progress:agent:policy']();
            unset($state->agentDiscoveries['progress:agent:policy']);
            $probe->next();
            return $probe;
        });
        self::assertTrue($probe->valid());
        $sent = count($mesh->sent);
        $this->workers->signalTimeMs = 101_000;
        $this->peerSignalTimer()->armAt(0.0);
        $this->network->within('b', $this->loop->tick(...));
        self::assertFalse($holds->hasAgentCandidates('policy'));
        $expired = new PeerRequestOutcomeDTO(81, DeliveryOutcome::Expired);
        self::assertEquals([$expired], $this->outcomes());
        self::assertNull($payload->get());
        $this->network->within('b', $probe->next(...));
        $this->dispatch();
        self::assertCount($sent, $mesh->sent);
        self::assertSame([], $this->agentMessages());
        self::assertEquals([$expired], $this->outcomes());
    }

    public function testAnUnstartedRefusalReleasesItsReceiptWhileItsCoverageCheckSurvives(): void
    {
        $this->request(81);
        $id = $this->master->agentSignalHolds()->getWatermark();
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $earlier = $dispatcher->placementRefusalCandidates('hosted', static fn (): bool => false, null);
        $current = static fn (): bool => true;
        $guard = WeakReference::create($current);
        $effect = $dispatcher->placementRefusalCandidates('hosted', $current, null, $coverage);
        $scan = $coverage->permits($id);
        self::assertTrue($scan->valid(), 'The earlier receipt takes one step');
        $later = $dispatcher->placementRefusalCandidates('hosted', static fn (): bool => true, null);
        unset($earlier);
        $scan->next();
        self::assertFalse($scan->valid());
        self::assertTrue($scan->getReturn(), 'The later receipt is beyond this effect’s prefix');

        unset($effect, $current);
        self::assertNull($guard->get());
        $scan = $coverage->permits($id);
        self::assertFalse($scan->valid());
        self::assertFalse($scan->getReturn(), 'The canceled effect cannot use its cached permission');
        self::assertSame([$id], iterator_to_array($later, false));
    }

    /** @param int $history Earlier admissions on the same live hold */
    #[TestWith([3])]
    #[TestWith([127])]
    public function testTheReceiptTreePaysOnlyForRemainingAdmissions(int $history): void
    {
        $this->request(81);
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $id = $dispatcher->agentSignalHolds()->getWatermark();
        $addresses = new ReflectionProperty(SignalDispatcher::class, 'placementRefusals')->getValue($dispatcher);
        $effects = [];
        $visited = [];
        for ($number = 1; $number <= $history; ++$number) {
            $effects[$number] = $dispatcher->placementRefusalCandidates('hosted', static function () use (&$visited, $number): bool {
                $visited[] = $number;
                return false;
            }, null);
        }
        $index = $addresses->get('hosted');
        $entries = new ReflectionProperty($index, 'receipts')->getValue($index);
        $root = new ReflectionProperty($entries, 'root');
        self::assertLessThanOrEqual(2 * ceil(log($history + 1, 2)), $root->getValue($entries)->height);
        // Drop the interior registrations first. The two remaining guards must still match their original numbers.
        for ($number = 2; $number < $history; ++$number) {
            unset($effects[$number]);
        }
        self::assertSame(2, $root->getValue($entries)->height);
        $scan = $dispatcher->placementRefusalCheck('hosted')->permits($id);
        self::assertTrue($scan->valid());
        self::assertSame([1], $visited);
        unset($effects[1]);
        $scan->next();
        self::assertSame([1, $history], $visited);
        self::assertSame(1, $root->getValue($entries)->height);
        unset($effects[$history]);
        self::assertNull($root->getValue($entries));
        $scan->next();
        self::assertTrue($scan->getReturn());

        $next = $dispatcher->placementRefusalCandidates('hosted', static fn (): bool => true, null);
        self::assertSame($history + 1, $index->lastAdmission);
        self::assertSame(1, $root->getValue($entries)->height);
        self::assertSame([$id], iterator_to_array($next, false));
        self::assertNull($root->getValue($entries));
    }

    /** @param int $history Addresses whose last physical hold leaves before the binding changes */
    #[TestWith([2])]
    #[TestWith([65])]
    public function testAReboundAddressReleasesOldGuardsOneAtATime(int $history): void
    {
        $this->request(81);
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $holds = $dispatcher->agentSignalHolds();
        $id = $holds->getWatermark();
        $signal = $holds->get($id)->getSignal();
        $addresses = new ReflectionProperty(SignalDispatcher::class, 'placementRefusals')->getValue($dispatcher);
        $root = new ReflectionProperty($addresses, 'root');
        $held = [];
        for ($i = 0; $i < $history; ++$i) {
            $address = "policy:room-{$i}";
            $held[] = $holds->add(new ParkedAgentSignal($signal, $address, 0.0, false))->id;
            $effect = $dispatcher->placementRefusalCandidates($address, static fn (): bool => true, null);
            unset($effect);
        }
        $tail = array_pop($held);
        foreach ($held as $holdId) {
            $holds->settle($holdId);
        }
        self::assertSame(1, $root->getValue($addresses)->height);
        $next = $holds->add(new ParkedAgentSignal($signal, 'policy:next', 0.0, false))->id;
        $effect = $dispatcher->placementRefusalCandidates('policy:next', static fn (): bool => true, null);
        self::assertSame(2, $root->getValue($addresses)->height);
        $holds->settle($tail);
        self::assertSame(1, $root->getValue($addresses)->height);
        unset($effect);
        $holds->settle($next);
        self::assertNull($root->getValue($addresses));

        $old = [];
        $guards = [];
        for ($i = 0; $i < 3; ++$i) {
            $guard = static fn (): bool => $i >= 0;
            $guards[] = WeakReference::create($guard);
            $old[] = $dispatcher->placementRefusalCandidates('hosted', $guard, null, $oldCheck);
        }
        unset($guard);
        self::assertSame(1, $root->getValue($addresses)->height);
        $dispatcher->detachEventLoop();
        self::assertNull($root->getValue($addresses));
        $permission = $oldCheck->permits($id);
        self::assertFalse($permission->valid());
        self::assertFalse($permission->getReturn());
        $fresh = $dispatcher->placementRefusalCandidates('hosted', static fn (): bool => true, null, $freshCheck);
        self::assertSame(1, $addresses->get('hosted')->lastAdmission);
        $cleanup = new ReflectionProperty(SignalDispatcher::class, 'placementRefusalCleanup')->getValue($dispatcher);
        $budget = new ReflectionProperty($cleanup, 'remaining');
        $count = static fn (): int => count(array_filter($guards, static fn (WeakReference $guard): bool => $guard->get() !== null));
        self::assertSame(3, $count());
        // One address leaf transfers its original receipt index. No guard is released in that step.
        $budget->setValue($cleanup, 1);
        self::assertNull($cleanup->runPortion(newTurn: false));
        self::assertSame(3, $count());
        unset($old[0]);
        self::assertNull($guards[0]->get());
        self::assertSame(2, $count());
        foreach ([1, 0] as $remaining) {
            $budget->setValue($cleanup, 1);
            self::assertNull($cleanup->runPortion(newTurn: false));
            self::assertSame($remaining, $count());
        }
        self::assertFalse($cleanup->hasPending());
        unset($old);
        $permission = $freshCheck->permits($id);
        self::assertFalse($permission->valid());
        self::assertTrue($permission->getReturn());
        self::assertSame([$id], iterator_to_array($fresh, false));
    }

    public function testAnExceptionInAStartedRefusalRetiresOnlyThatRegistration(): void
    {
        $this->request(81);
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $id = $dispatcher->agentSignalHolds()->getWatermark();
        $failure = new RuntimeException('Guard failed');
        $first = $dispatcher->placementRefusalCandidates('hosted', static fn () => throw $failure, null);
        $guard = static fn (): bool => $id > 0;
        $reference = WeakReference::create($guard);
        $work = $dispatcher->placementRefusalCandidates('hosted', $guard, null, $check);
        unset($guard);
        try {
            $work->valid();
            self::fail('The started scan owes its guard failure to dispatch');
        } catch (RuntimeException $raised) {
            self::assertSame($failure, $raised);
        }
        self::assertNull($reference->get());
        $permission = $check->permits($id);
        self::assertFalse($permission->valid());
        self::assertFalse($permission->getReturn());
        self::assertSame([$id], iterator_to_array($first, false));
    }

    public function testAnOrdinaryPlacementCallbackPropagatesItsOriginalException(): void
    {
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new AgentSignalData(new SignalData([])));
        $cause = new RuntimeException('Placement callback failed');
        try {
            $dispatcher->parkSignalAgent(null, $signal, 'policy', $this->workers, awaitingPlacement: true,
                requestPlacement: static fn () => throw $cause);
            self::fail('The ordinary caller must receive the placement failure');
        } catch (RuntimeException $failure) {
            self::assertSame($cause, $failure);
        }
    }

    /**
     * @param bool $busy Whether the worker's declaration parked the line in the recovery FIFO
     * @param bool $writeFirst Whether socket readiness observes the due deadline before its timer runs
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function testPeerDeadlineRevokesAnUnwrittenWorkerPosition(bool $busy, bool $writeFirst): void
    {
        $this->startHost();
        $this->network->within('b', fn () => $this->network->server('b')->attachEventLoop($this->loop));
        if ($busy) {
            $this->client->epochUs = 100_000_000;
            $this->report(new WorkerLongOperationDTO('hosted', 'copy', 2));
        }
        $this->request(82, deadline: 110_000);
        $this->request(83);
        $timer = $this->peerSignalTimer();
        $this->workers->signalTimeMs = 101_000;
        if ($writeFirst) {
            $messages = $this->agentMessages();
            self::assertSame(['note-82'], array_map(static fn ($message) => $message->signal->signalName->getName(), $messages));
            $live = $messages[0];
        } else {
            $timer->armAt(0.0);
            $this->network->within('b', $this->loop->tick(...));
            self::assertEquals([new PeerRequestOutcomeDTO(83, DeliveryOutcome::Expired)], $this->outcomes());
            if ($busy) {
                $this->workers->signalTimeMs = 103_000;
                $this->report(new WorkerPongDTO());
                $this->dispatch();
            }
            $live = $this->readAgentMessage();
            self::assertSame('note-82', $live->signal->signalName->getName());
        }
        self::assertNull($timer->getDeadline());
        $this->workers->signalTimeMs = 112_000;
        $this->network->within('b', $this->loop->tick(...));
        $this->report(new WorkerAgentSignalOutcomeDTO($live->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([
            new PeerRequestOutcomeDTO(83, DeliveryOutcome::Expired), new PeerRequestOutcomeDTO(82, DeliveryOutcome::Done),
        ], $this->outcomes());
        self::assertSame([], $this->agentMessages());
    }

    public function testFirstWorkerByteKeepsTheWorkerOutcomeAfterThePeerDeadline(): void
    {
        $this->startHost();
        self::assertSame([], $this->agentMessages());
        $server = $this->network->server('b');
        $this->network->within('b', fn () => $server->attachEventLoop($this->loop));
        $this->request(86);
        $timer = $this->peerSignalTimer();
        $this->client->writeLimit = 0;
        $this->network->within('b', $this->client->write(...));
        self::assertNotNull($timer->getDeadline());
        $this->client->writeLimit = 1;
        $this->network->within('b', $this->client->write(...));
        $prefix = socket_read($this->workerEnd, 8192);
        self::assertSame('{', $prefix);
        self::assertNull($timer->getDeadline());
        $this->workers->signalTimeMs = 101_000;
        $this->network->within('b', $this->loop->tick(...));
        $this->client->writeLimit = null;
        $this->network->within('b', $this->client->write(...));
        $message = WorkerDTO::factoryWorkerDTO($prefix . trim(socket_read($this->workerEnd, 8192)));
        self::assertInstanceOf(DaemonAgentMessageDTO::class, $message);
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Refused, DeliveryRefusalReason::AgentStopped));
        self::assertEquals([new PeerRequestOutcomeDTO(86, DeliveryOutcome::Refused, DeliveryRefusalReason::AgentStopped)], $this->outcomes());
    }

    public function testWorkingUsesTheRegisteredIpcAndTheFirstWrittenByte(): void
    {
        $this->startHost();
        $this->network->within('b', fn () => $this->workers->requestStart('neighbor'));
        $this->report(new WorkerAgentStartedDTO('neighbor', 'neighbor'));
        self::assertSame([], $this->agentMessages());

        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[0]);
        socket_set_nonblock($pair[1]);
        $other = new SilentWorkerClient($pair[0], $this->master->getAgentManagerDaemon(), $this->workers);
        try {
            $this->workers->acceptWorker($other);
            socket_write($pair[1], $this->workers->launchChild(false)->registration->toJson() . "\n");
            $this->network->within('b', $other->read(...));
            self::assertTrue($other->isRegistered());
            $this->network->within('b', fn () => $this->workers->requestStart('foreign'));
            socket_write($pair[1], new WorkerAgentStartedDTO('foreign', 'foreign')->toJson() . "\n");
            $this->network->within('b', $other->read(...));
            $this->request(101, 'foreign', deadline: 120_000);
            $this->network->within('b', $other->write(...));
            $foreignInput = socket_read($pair[1], 8192);
            self::assertIsString($foreignInput);
            self::assertStringContainsString('note-101', $foreignInput);

            $this->request(102, deadline: 120_000);
            $answered = $this->readAgentMessage();
            $this->report(new WorkerAgentSignalOutcomeDTO($answered->deliveryId, DeliveryOutcome::Done));
            $local = new SignalDTO(new SignalSource(SignalSource::AGENT, 'neighbor'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('local'), new AgentSignalData(new SignalData()));
            $this->network->within('b', fn () => $this->workers->sendSignalToAgent('hosted', null, new DaemonAgentMessageDTO('hosted', $local)));
            self::assertNotNull($this->readAgentMessage()->deliveryId);
            $this->request(103, deadline: 120_000);
            $this->readAgentMessage();
            $this->request(104, 'neighbor', deadline: 120_000);
            $this->request(105, deadline: 120_000);
            $this->client->writeLimit = 0;
            $this->network->within('b', $this->client->write(...));
            self::assertFalse(socket_read($this->workerEnd, 8192));
            $this->client->writeLimit = 1;
            $this->network->within('b', $this->client->write(...));
            self::assertSame('{', socket_read($this->workerEnd, 8192));

            $this->client->epochUs = 100_000_000;
            $this->network->within('b', fn () => new ReflectionMethod(DaemonManager::class, 'registerClientSocket')
                ->invoke($this->master, $this->workers, $this->client));
            $this->report(new WorkerLongOperationDTO('hosted', 'copy', 2));
            $this->network->within('b', $this->loop->tick(...));
            self::assertEquals([new PeerRequestWorkingDTO(103, 102_000), new PeerRequestWorkingDTO(104, 102_000)], $this->workingNotices());
            self::assertEquals([new PeerRequestOutcomeDTO(102, DeliveryOutcome::Done)], $this->outcomes());
        } finally {
            $this->client->detachEventLoop();
            $this->network->within('b', fn () => $this->workers->dropClient($other));
            socket_close($pair[1]);
        }
    }

    public function testWorkingContinuationUsesEachDeclarationsOwnFirstByteTail(): void
    {
        $this->startHost();
        $this->network->within('b', fn () => $this->workers->requestStart('neighbor'));
        $this->report(new WorkerAgentStartedDTO('neighbor', 'neighbor'));
        self::assertSame([], $this->agentMessages());

        foreach (range(111, 127) as $id) {
            $this->request($id, deadline: 130_000);
        }
        $started = $this->agentMessages();
        self::assertCount(17, $started);

        $this->request(128, 'neighbor', deadline: 130_000);
        $this->request(129, deadline: 130_000);
        $this->request(130, deadline: 130_000);
        // The first address's guarded line returns to recovery while the other address keeps its buffered prefix.
        $this->client->epochUs = 100_000_000;
        $this->report(new WorkerLongOperationDTO('neighbor', 'prepare', 1));
        $this->network->within('b', $this->client->onTick(...));
        $this->network->within('b', $this->client->onTick(...));
        $preparation = array_map(static fn (int $id): PeerRequestWorkingDTO => new PeerRequestWorkingDTO($id, 101_000), range(111, 127));
        self::assertEquals($preparation, $this->workingNotices());
        self::assertSame([], $this->agentMessages());
        $this->report(new WorkerPongDTO());
        $lastStarted = $this->agentMessages();
        self::assertSame(['note-129', 'note-130'],
            array_map(static fn (DaemonAgentMessageDTO $message): string => $message->signal->signalName->getName(), $lastStarted));

        $this->report(new WorkerLongOperationDTO('hosted', 'copy', 2));
        $this->network->within('b', $this->client->onTick(...));
        $firstPortion = array_map(static fn (int $id): PeerRequestWorkingDTO => new PeerRequestWorkingDTO($id, 102_000), range(111, 126));
        self::assertEquals([...$preparation, ...$firstPortion], $this->workingNotices());

        $this->report(new WorkerPongDTO(), new WorkerAgentSignalOutcomeDTO($started[16]->deliveryId, DeliveryOutcome::Done));
        $this->dispatch();
        $late = $this->readAgentMessage();
        self::assertSame('note-128', $late->signal->signalName->getName());
        self::assertGreaterThan($started[16]->deliveryId, $late->deliveryId);
        self::assertLessThan($lastStarted[0]->deliveryId, $late->deliveryId);
        $this->client->epochUs = 101_000_000;
        $this->report(new WorkerLongOperationDTO('neighbor', 'copy', 4));

        $this->network->within('b', fn () => new ReflectionMethod(DaemonManager::class, 'registerClientSocket')
            ->invoke($this->master, $this->workers, $this->client));
        try {
            $this->drainReadySignals();
            $second = array_map(static fn (int $id): PeerRequestWorkingDTO => new PeerRequestWorkingDTO($id, 105_000),
                [...range(111, 126), 128, 129, 130]);
            self::assertEquals([...$preparation, ...$firstPortion,
                new PeerRequestWorkingDTO(129, 102_000), new PeerRequestWorkingDTO(130, 102_000), ...$second], $this->workingNotices());
            self::assertEquals([new PeerRequestOutcomeDTO(127, DeliveryOutcome::Done)], $this->outcomes());
        } finally {
            $this->client->detachEventLoop();
        }
    }

    public function testWorkingOfferFailureLeavesTheTerminalAndTheRestOfThePortionRunnable(): void
    {
        $this->startHost();
        $terminals = [];
        $reply = new PeerRequestReply(
            static function (PeerRequestOutcome $outcome) use (&$terminals): void {
                $terminals[] = $outcome;
            },
            sendWorking: static fn () => throw new RuntimeException('Working offer failed'),
        );
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('first'), new AgentSignalData(new SignalData()));
        $this->network->within('b', fn () => $reply->handle(
            fn () => $this->workers->sendSignalToAgent('hosted', null, new DaemonAgentMessageDTO('hosted', $signal, peerReply: $reply)),
        ));
        $first = $this->readAgentMessage();
        $this->request(131, deadline: 120_000);
        $second = $this->readAgentMessage();

        $this->client->epochUs = 100_000_000;
        $this->report(new WorkerLongOperationDTO('hosted', 'copy', 2));
        $this->network->within('b', $this->client->onTick(...));

        self::assertEquals([new PeerRequestWorkingDTO(131, 102_000)], $this->workingNotices());
        self::assertSame([], $terminals);
        self::assertTrue($reply->isPendingDeferred());
        $this->report(new WorkerAgentSignalOutcomeDTO($first->deliveryId, DeliveryOutcome::Done),
            new WorkerAgentSignalOutcomeDTO($second->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $terminals);
        self::assertEquals([new PeerRequestOutcomeDTO(131, DeliveryOutcome::Done)], $this->outcomes());
    }

    public function testWorkerWorkingKeepsTheSenderWaitingForTheReportOrWorkerLoss(): void
    {
        $this->startHost();
        $outcomes = [];
        $deliveries = [];
        foreach (['reports', 'lost'] as $name) {
            $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'origin'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName($name), new AgentSignalData(new SignalData()));
            $this->network->within('a', function () use ($signal, $name, &$outcomes): void {
                $this->network->server('a')->sendSignalToNode('b', 'hosted', null, $signal,
                    onOutcome: static function (PeerRequestOutcome $outcome) use ($name, &$outcomes): void {
                        $outcomes[$name][] = $outcome;
                    });
            });
            $this->network->run();
            $this->dispatch();
            $deliveries[$name] = $this->readAgentMessage();
        }
        $wire = [];
        foreach ($this->pipe->deliveredFrames('a') as $line) {
            if (ScriptedPeerTransport::frameType($line) === PeerSignalDTO::MESSAGE_TYPE) {
                $request = PeerRequestWire::envelopeOf(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
                self::assertNotNull($request);
                $wire[] = $request;
            }
        }
        self::assertCount(2, $wire);
        $initialExpiry = $wire[0]->deadlineAtMs
            + (MasterHeartbeat::STALE_SECONDS + MasterHeartbeat::STOP_GRACE_SECONDS) * TimeConstants::MS_PER_SECOND
            + Hilos::$env[EnvConstants::CLUSTER_CLOCK_SKEW_THRESHOLD_MS]->int()
            + Hilos::$env[EnvConstants::CLUSTER_LINK_TIMEOUT_MS]->int();

        $this->client->epochUs = 100_000_000;
        $this->report(new WorkerLongOperationDTO('hosted', 'copy', 150));
        $this->network->within('b', $this->client->onTick(...));
        $working = [new PeerRequestWorkingDTO($wire[0]->requestId, 250_000), new PeerRequestWorkingDTO($wire[1]->requestId, 250_000)];
        self::assertEquals($working, $this->workingNotices());
        $this->senderTimeMs = (int)$initialExpiry;
        $this->network->run();
        self::assertSame([], $outcomes);

        $this->report(new WorkerAgentSignalOutcomeDTO($deliveries['reports']->deliveryId, DeliveryOutcome::Done));
        $this->network->run();
        self::assertEquals(['reports' => [new PeerRequestOutcome(DeliveryOutcome::Done)]], $outcomes);

        $this->senderTimeMs = $this->workers->signalTimeMs = 250_001;
        $this->network->run();
        self::assertArrayNotHasKey('lost', $outcomes);
        // The link is lost with another declaration still queued on it.
        $this->client->epochUs = 250_001_000;
        $this->report(new WorkerLongOperationDTO('hosted', 'finish', 4));
        $this->network->within('b', fn () => $this->workers->dropClient($this->client));
        $this->network->within('b', $this->client->onTick(...));
        $this->dispatch();
        self::assertEquals($working, $this->workingNotices());
        self::assertEquals([
            'reports' => [new PeerRequestOutcome(DeliveryOutcome::Done)], 'lost' => [new PeerRequestOutcome(DeliveryOutcome::Unknown)],
        ], $outcomes);
    }

    public function testDuePeerHoldsYieldBetweenPortions(): void
    {
        $server = $this->network->server('b');
        $this->network->within('b', fn () => $server->attachEventLoop($this->loop));
        for ($id = 1; $id <= 65; ++$id) {
            $this->request($id);
        }
        $holds = $this->master->agentSignalHolds();
        self::assertSame(65, $holds->getParkedCount());
        $this->workers->signalTimeMs = 101_000;
        $timer = $this->peerSignalTimer();
        $timer->armAt(0.0);
        $this->network->within('b', $this->loop->tick(...));
        self::assertSame(1, $holds->getParkedCount());
        $this->network->within('b', $this->loop->tick(...));
        self::assertSame(0, $holds->getParkedCount());
        self::assertNull($timer->getDeadline());
        $outcomes = $this->outcomes();
        self::assertSame(range(1, 65), array_column($outcomes, 'requestId'));
        self::assertSame(array_fill(0, 65, DeliveryOutcome::Expired), array_column($outcomes, 'outcome'));
    }

    /** @param bool $settled Whether the original worker start ends while registration is in progress */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedPeerDeadlineRegistrationRefusesOnlyTheEarlierSignal(bool $settled): void
    {
        $this->request(84, 'neighbor', deadline: 109_000);
        $attempts = 0;
        $loop = TimerRegistrationFixture::loop(function () use (&$attempts, $settled): void {
            if (++$attempts === 1) {
                if ($settled) {
                    $this->report(new WorkerAgentStartFailedDTO('hosted', 'hosted', reason: 'unavailable'));
                    $this->dispatch();
                }
                throw new RuntimeException('Peer deadline registration unavailable');
            }
        });
        $this->request(85);
        $server = $this->network->server('b');
        try {
            $this->network->within('b', static fn () => $server->attachEventLoop($loop));
            $this->network->within('b', $loop->tick(...));
            $reason = $settled ? DeliveryRefusalReason::StartRefused : DeliveryRefusalReason::HandlerFailed;
            $failed = new PeerRequestOutcomeDTO(85, DeliveryOutcome::Refused, $reason);
            self::assertEquals([$failed], $this->outcomes());
            self::assertSame(2, $attempts);
            $this->report(new WorkerAgentStartedDTO('neighbor', 'neighbor'));
            $this->dispatch();
            $live = $this->readAgentMessage();
            self::assertSame('note-84', $live->signal->signalName->getName());
            $this->report(new WorkerAgentSignalOutcomeDTO($live->deliveryId, DeliveryOutcome::Done));
            self::assertEquals([$failed, new PeerRequestOutcomeDTO(84, DeliveryOutcome::Done)], $this->outcomes());
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testUnwrittenExpiredAdmissionAndLostWrittenRequestHaveDistinctOutcomes(): void
    {
        $this->startHost();
        $this->request(31);
        $this->readAgentMessage();
        $this->request(32, deadline: 140_000);
        $this->workers->signalTimeMs = 130_000;
        self::assertSame([], $this->agentMessages());
        $this->workers->dropClient($this->client);
        $this->dispatch();

        self::assertEquals([
            new PeerRequestOutcomeDTO(32, DeliveryOutcome::NotDelivered),
            new PeerRequestOutcomeDTO(31, DeliveryOutcome::Unknown),
        ], $this->outcomes());
    }

    public function testIpcRetryKeepsItsOriginalNumberDeadlineAndPeerAnswer(): void
    {
        $this->startHost();
        $this->request(33, deadline: 110_000);
        $this->client->epochUs = 100_000_000;
        $this->report(new WorkerLongOperationDTO('hosted', 'copy', 2));
        // This write flushes the registration and start prefix. The withdrawn direct line is still buffered.
        self::assertSame([], $this->agentMessages());
        $this->dispatch();
        self::assertSame([], $this->outcomes());

        $this->workers->signalTimeMs = 103_000;
        $this->report(new WorkerPongDTO());
        $this->dispatch();
        $message = $this->readAgentMessage();
        self::assertSame(1, $message->deliveryId);
        self::assertSame(130_000, $message->deadlineAtMs);
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertSame([], $this->agentMessages());
        self::assertEquals([new PeerRequestOutcomeDTO(33, DeliveryOutcome::Done)], $this->outcomes());
    }

    /** @param bool $started Whether the worker has already reported the agent started */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testFullAddressRefusesAtHoldOrIpcAdmission(bool $started): void
    {
        if ($started) {
            $this->startHost();
        }
        $holds = $this->master->agentSignalHolds();
        $slots = [];
        for ($i = 0; $i < AgentSignalHolds::MAX_HELD_PER_AGENT; ++$i) {
            $slots[] = $holds->reserveSlot('hosted');
        }
        try {
            $this->request(34);
            self::assertEquals([new PeerRequestOutcomeDTO(34, DeliveryOutcome::Refused, DeliveryRefusalReason::HoldFull)], $this->outcomes());
            self::assertSame([], $this->agentMessages());
        } finally {
            foreach ($slots as $slot) {
                $slot->release();
            }
        }
    }

    public function testAgentSignalHoldLimitFromEnvAppliesToDispatcherAndWorkerServer(): void
    {
        $previousEnv = Hilos::$env;
        $previousRouter = Hilos::$sr;
        putenv(EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT->name . '=3');
        Hilos::$env = new class extends EnvAccessor {
            public function effectiveValueFor(string $key): mixed
            {
                return $key === EnvConstants::DAEMON_LOG_FILE->name
                    ? sys_get_temp_dir() . '/daemon.log' : parent::effectiveValueFor($key);
            }
        };

        $dispatcherSockets = [];
        $fallbackSockets = [];
        $dispatcherClient = null;
        $fallbackClient = null;
        try {
            $roster = new SilentWorkerRoster();
            $workers = new SilentWorkerServer('localhost', 0, 'worker.php', '.', $roster);
            $master = new SilentWorkerDeliveryMaster($roster, null, $workers);
            self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $dispatcherSockets));
            socket_set_nonblock($dispatcherSockets[0]);
            socket_set_nonblock($dispatcherSockets[1]);
            $dispatcherClient = new SilentWorkerClient($dispatcherSockets[0], $roster, $workers);
            $workers->acceptWorker($dispatcherClient);
            socket_write($dispatcherSockets[1], $workers->launchChild(false)->registration->toJson() . "\n");
            $this->network->within('b', $dispatcherClient->read(...));
            self::assertTrue($dispatcherClient->isRegistered());

            $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($master));
            $this->request(40, dispatch: false);
            $this->request(41, dispatch: false);
            $this->request(42, dispatch: false);
            $this->network->within('b', $master->dispatch(...));
            self::assertSame([], $this->outcomes());
            self::assertTrue($master->agentSignalHolds()->isFull('hosted'));

            $this->request(43, dispatch: false);
            $this->network->within('b', $master->dispatch(...));
            self::assertEquals(
                [new PeerRequestOutcomeDTO(43, DeliveryOutcome::Refused, DeliveryRefusalReason::HoldFull)],
                $this->outcomes(),
            );

            $fallbackRoster = new SilentWorkerRoster();
            $fallbackWorkers = new SilentWorkerServer('localhost', 0, 'worker.php', '.', $fallbackRoster);
            $refusals = [];
            $fallbackWorkers->setAgentSignalOutcomeSink(static function (
                DeliveryOutcome $outcome,
                ?DeliveryRefusal $refusal,
            ) use (&$refusals): void {
                $refusals[] = [$outcome, $refusal?->reason];
            });
            self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $fallbackSockets));
            socket_set_nonblock($fallbackSockets[0]);
            socket_set_nonblock($fallbackSockets[1]);
            $fallbackClient = new SilentWorkerClient($fallbackSockets[0], $fallbackRoster, $fallbackWorkers);
            $fallbackWorkers->acceptWorker($fallbackClient);
            socket_write($fallbackSockets[1], $fallbackWorkers->launchChild(false)->registration->toJson() . "\n");
            $this->network->within('b', $fallbackClient->read(...));
            self::assertTrue($fallbackClient->isRegistered());
            $this->network->within('b', static fn () => $fallbackWorkers->requestStart('hosted'));
            socket_write($fallbackSockets[1], new WorkerAgentStartedDTO('hosted', 'hosted')->toJson() . "\n");
            $this->network->within('b', $fallbackClient->read(...));
            self::assertTrue($fallbackRoster->isAgentStarted('hosted'));

            $signal = new SignalDTO(
                new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('fallback-limit'),
                new AgentSignalData(new SignalData(['text' => 'hello'])),
            );
            $this->network->within('b', static function () use ($fallbackWorkers, $signal): void {
                for ($slot = 0; $slot < 3; ++$slot) {
                    $fallbackWorkers->sendSignalToAgent('hosted', null, new DaemonAgentMessageDTO('hosted', $signal));
                }
            });
            self::assertSame([], $refusals);

            $this->network->within('b', static fn () => $fallbackWorkers->sendSignalToAgent(
                'hosted',
                null,
                new DaemonAgentMessageDTO('hosted', $signal),
            ));
            self::assertSame([[DeliveryOutcome::Refused, DeliveryRefusalReason::HoldFull]], $refusals);
        } finally {
            $this->network->within('b', fn () => Hilos::$cluster->registerAgentSignalSink($this->master));
            $dispatcherClient?->close();
            $fallbackClient?->close();
            if (isset($dispatcherSockets[1])) {
                socket_close($dispatcherSockets[1]);
            }
            if (isset($fallbackSockets[1])) {
                socket_close($fallbackSockets[1]);
            }
            Hilos::$sr = $previousRouter;
            Hilos::$env = $previousEnv;
        }
    }

    public function testHeldLocalDeliveryEndsWhenPlacementNamesAnotherNode(): void
    {
        $this->request(35);
        $placement = $this->createStub(WorkerPlacement::class);
        $placement->method('locate')->willReturn(AgentLocation::onNode('c'));
        $this->network->within('b', static fn () => Hilos::$cluster->registerWorkerPlacement($placement));
        $this->report(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->dispatch();
        self::assertEquals([new PeerRequestOutcomeDTO(35, DeliveryOutcome::NotDelivered)], $this->outcomes());
        self::assertSame([], $this->agentMessages());
    }

    public function testWorkerAdmissionSkippedDuringShutdownReturnsNotDelivered(): void
    {
        $this->workers->refuseRtClaim('hosted', null);
        new ReflectionProperty(DaemonManager::class, 'shouldExit')->setValue($this->master, true);
        $this->request(36);
        self::assertEquals([new PeerRequestOutcomeDTO(36, DeliveryOutcome::NotDelivered)], $this->outcomes());
        self::assertSame([], $this->agentMessages());
    }

    public function testAThrowDuringReleaseRefusesTheDeferredRequest(): void
    {
        $manager = new HeldAgentSignalTestManager();
        $manager->workerServer->observeDelivery = static function (): void {
            throw new RuntimeException('worker delivery failed');
        };
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($manager));
        $agent = HeldAgentSignalTestRouter::COLD_AGENT;
        $this->request(38, agent: $agent);
        self::assertSame([], $this->outcomes());
        $this->network->within('b', static function () use ($manager, $agent): void {
            $manager->reportStarted($agent);
            $manager->drainQueue();
        });
        self::assertEquals([new PeerRequestOutcomeDTO(38, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)], $this->outcomes());
    }

    /**
     * @param bool $held Whether the signal has to wait for its addressee to start
     * @param bool $admitted Whether the IPC took the message before delivery threw
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testAThrowDuringLocalDeliveryAnswersTheSendingWorkerOnce(bool $held, bool $admitted): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $started = new WorkerAgentStartedDTO('healthy', 'healthy');
        if (!$held) {
            $this->network->within('b', fn () => $this->workers->requestStart('healthy'));
            $this->report($started);
            $this->dispatch();
        }
        $this->network->within('b', static fn () => $sender->queue('independent', new AgentSignalData(new SignalData()), reportDone: true));
        if ($held) {
            $this->dispatch();
            self::assertSame(1, $this->master->agentSignalHolds()->getParkedCount());
            $this->report($started);
        }
        $failure = new RuntimeException('worker delivery failed');
        if ($admitted) {
            $this->master->afterAgentDelivery = static fn () => throw $failure;
        } else {
            $this->master->beforeAgentDelivery = static fn () => throw $failure;
        }
        try {
            $this->dispatch();
            self::fail('The dispatch must propagate the original delivery failure');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        $this->dispatch();
        if ($admitted) {
            self::assertSame([], $sender->frames());
            $message = $this->readAgentMessage();
            $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        }
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(
            LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1, $admitted ? DeliveryOutcome::Done : DeliveryOutcome::NotDelivered,
        )], $sender->frames());
        self::assertSame([], $this->agentMessages());
        self::assertSame(0, $this->master->agentSignalHolds()->getParkedCount());
    }

    /**
     * @param bool $arrayCallback Whether the project opts into the eager destination callback
     * @param bool $namedNode Whether the route also names a node in the payload
     * @param bool $contributor Whether the project contributor fails after the framework has resolved the agent
     */
    #[TestWith([false, false, false])]
    #[TestWith([true, false, false])]
    #[TestWith([false, true, false])]
    #[TestWith([true, true, false])]
    #[TestWith([false, false, true])]
    #[TestWith([true, false, true])]
    #[TestWith([false, true, true])]
    #[TestWith([true, true, true])]
    public function testInitialPlacementFailureAnswersTheIndexedSend(bool $arrayCallback, bool $namedNode, bool $contributor): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $name = $namedNode ? 'node-note' : 'indexed-note';
        $mesh = $this->createMock(AgentSignalMesh::class);
        $mesh->expects(self::never())->method('sendSignalToNode');
        $this->master->mesh = $mesh;
        $cause = new EnvException('Placement configuration temporarily unavailable');
        $this->network->within('b', function () use ($sender, $name, $cause, $arrayCallback, $namedNode, $contributor): void {
            $router = $arrayCallback ? new class extends IndexedSendTestRouter {
                protected const bool USE_DESTINATION_CALLBACK = true;
            } : new IndexedSendTestRouter();
            $router->failure = $contributor ? $cause : null;
            Hilos::$sr = $router;
            $placement = $this->createStub(WorkerPlacement::class);
            $placement->method('locate')->willReturnCallback(static fn (string $type, ?string $index): AgentLocation =>
                $index === 'kitchen' && !$namedNode && !$contributor ? throw $cause : AgentLocation::here());
            Hilos::$cluster->registerWorkerPlacement($placement);
            $sender->queue($name, new AgentSignalData(new SignalData(['room' => 'kitchen', 'node' => 'a'])), throughWire: true);
            $sender->queue('independent', new AgentSignalData(new SignalData()), reportDone: true);
            $env = Hilos::$env;
            try {
                if ($namedNode && !$contributor) {
                    $read = $this->createStub(EnvAccessor::class);
                    $read->method('offsetGet')->willReturnCallback(static fn ($key) =>
                        $key === EnvConstants::CLUSTER_ENABLED ? throw $cause : $env[$key]);
                    Hilos::$env = $read;
                }
                $this->master->dispatch();
                self::fail('The master guard must see the lookup failure');
            } catch (EnvException $caught) {
                self::assertSame($cause, $caught);
            } finally {
                Hilos::$env = $env;
            }
            $this->master->dispatch();
        });
        self::assertFalse($this->master->agentSignalHolds()->hasAgentCandidates('healthy:kitchen'));
        self::assertSame([], $this->agentMessages());
        $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        self::assertSame('independent', $message->signal->signalName->getName());
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, $name, 'healthy:kitchen', 1, DeliveryOutcome::NotDelivered),
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 2, DeliveryOutcome::Done),
        ], $sender->frames());
    }

    /** @param bool $arrayCallback Whether the project selects the eager destination callback */
    #[TestWith([false, 'indexed-note'])]
    #[TestWith([true, 'indexed-note'])]
    #[TestWith([false, 'node-note'])]
    #[TestWith([true, 'node-note'])]
    public function testInterruptedIndexLookupAndEmptyRouteReturnDistinctOutcomes(bool $arrayCallback, string $name): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', function () use ($sender, $arrayCallback, $name): void {
            Hilos::$sr = $arrayCallback ? new class extends IndexedSendTestRouter {
                protected const bool USE_DESTINATION_CALLBACK = true;
            } : new IndexedSendTestRouter();
            $payload = new SignalPackingTestPayload(['room' => 'kitchen', 'node' => 'a']);
            $sender->queue($name, new AgentSignalData($payload));
            $sender->queue($name, new AgentSignalData(new SignalData()), throughWire: true);
            $sender->queue('independent', new AgentSignalData(new SignalData()), reportDone: true);
            $payload->packingFrame = true;
            try {
                $this->master->dispatch();
                self::fail('The master guard must see the interrupted index lookup');
            } catch (RuntimeException $caught) {
                self::assertSame('Payload serialization unavailable', $caught->getMessage());
            }
            $this->master->dispatch();
        });
        self::assertSame([], $this->agentMessages());
        $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        self::assertSame('independent', $message->signal->signalName->getName());
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, $name, null, 1, DeliveryOutcome::NotDelivered),
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, $name, null, 2, DeliveryOutcome::Refused,
                new DeliveryRefusal(DeliveryRefusalReason::NoAgent)),
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 3, DeliveryOutcome::Done),
        ], $sender->frames());
    }

    /** @param string $name Declared route selecting the indexed agent by placement or by named node */
    #[TestWith(['indexed-note'])]
    #[TestWith(['node-note'])]
    public function testCallbackFailureAfterParentReturnsTheAddressOfTheResolvedAgent(string $name): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', function () use ($sender, $name): void {
            Hilos::$sr = new class extends IndexedSendTestRouter {
                protected const bool USE_DESTINATION_CALLBACK = true;

                public function getDestinations(SignalDTO $signal): array
                {
                    $destinations = parent::getDestinations($signal);
                    if ($destinations !== []) {
                        throw new EnvException('Project route unavailable');
                    }
                    return $destinations;
                }
            };
            $sender->queue($name, new AgentSignalData(new SignalData(['room' => 'kitchen', 'node' => 'a'])), throughWire: true);
            $sender->queue($name, new AgentSignalData(new SignalData()), throughWire: true);
            try {
                $this->master->dispatch();
                self::fail('The project must finish its lookup before delivery starts');
            } catch (EnvException $caught) {
                self::assertSame('Project route unavailable', $caught->getMessage());
            }
            $this->master->dispatch();
        });
        self::assertSame([], $this->agentMessages());
        self::assertEquals([
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, $name, 'healthy:kitchen', 1, DeliveryOutcome::NotDelivered),
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, $name, null, 2, DeliveryOutcome::Refused,
                new DeliveryRefusal(DeliveryRefusalReason::NoAgent)),
        ], $sender->frames());
    }

    /** @param bool $packingFails Whether preparing the replacement browser delivery throws */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testRecoveredBrowserRouteDropsTheFailedAgentAddressBeforePacking(bool $packingFails): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', function () use ($sender, $packingFails): void {
            $router = new class extends IndexedSendTestRouter {
                protected const bool USE_DESTINATION_CALLBACK = true;

                public function getDestinations(SignalDTO $signal): array
                {
                    try {
                        return parent::getDestinations($signal);
                    } catch (EnvException) {
                        return [new WebSocketDestination('kitchen-tab')];
                    }
                }
            };
            $router->failure = new EnvException('Contributor temporarily unavailable');
            Hilos::$sr = $router;
            $sender->queue('indexed-note', new AgentSignalData(new SignalPackingTestPayload(['room' => 'kitchen'])), throughWire: true);
            $dispatcher = SignalDispatcherFixture::owner($this->master);
            $state = $dispatcher->signalDispatchState();
            $browser = $this->createStub(WebSocketServer::class);
            $advance = new ReflectionMethod($dispatcher, 'advanceOrdinarySignal');
            do {
                $advance->invoke($dispatcher, $this->workers, $browser, null, null, null);
            } while ($state->active?->destinations === null);
            $dispatch = $state->active;
            $signal = $dispatch->getSignal();
            self::assertEquals(new WebSocketDestination('kitchen-tab'), $dispatch->destinations->current());
            self::assertNull($signal->localSend->placing);
            $signal->data->data->packingFrame = $packingFails;
            try {
                $dispatcher->runSignalPortion($dispatch, 64);
                self::assertFalse($packingFails);
            } catch (RuntimeException $caught) {
                self::assertTrue($packingFails);
                self::assertSame('Payload serialization unavailable', $caught->getMessage());
            }
            self::assertEquals([new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'indexed-note', null, 1,
                $packingFails ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Refused,
                $packingFails ? null : new DeliveryRefusal(DeliveryRefusalReason::NoAgent))], $sender->frames());
        });
    }

    /**
     * @param bool $browserFirst Whether the browser precedes the agent in the project's result
     * @param bool $packingFails Whether browser frame preparation fails
     * @param bool $held Whether a start hold takes the agent delivery before the browser fails
     */
    #[TestWith([true, true, false])]
    #[TestWith([false, true, false])]
    #[TestWith([false, true, true])]
    #[TestWith([true, false, false])]
    public function testMixedCallbackKeepsTheOutcomeWithTheOutstandingAgent(bool $browserFirst, bool $packingFails, bool $held): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $started = new WorkerAgentStartedDTO('healthy', 'healthy');
        if (!$held) {
            $this->network->within('b', fn () => $this->workers->requestStart('healthy'));
            $this->report($started);
            $this->dispatch();
        }
        $this->network->within('b', function () use ($sender, $browserFirst, $packingFails): void {
            Hilos::$sr = new class($browserFirst) extends IndexedSendTestRouter {
                protected const bool USE_DESTINATION_CALLBACK = true;

                public function __construct(private readonly bool $browserFirst)
                {
                    parent::__construct();
                }

                public function getDestinations(SignalDTO $signal): array
                {
                    $agent = new AgentDestination('healthy');
                    $tab = new WebSocketDestination('kitchen-tab');
                    return $this->browserFirst ? [$tab, $agent] : [$agent, $tab];
                }
            };
            $sender->queue('independent', new AgentSignalData(new SignalPackingTestPayload()), reportDone: true, throughWire: true);
            $signal = Hilos::$sr->getNextQueuedSignal();
            $browser = $this->createMock(WebSocketServer::class);
            $browser->expects($packingFails ? self::never() : self::once())->method('clientTarget')->with('kitchen-tab');
            $dispatcher = SignalDispatcherFixture::owner($this->master);
            $dispatch = $dispatcher->createSignalDispatch($signal, false, $this->workers, $browser, null, null, null);
            $payload = $signal->data->data;
            $payload->packingFrame = $browserFirst && $packingFails;
            $this->master->afterAgentDelivery = static function () use ($payload, $packingFails): void {
                $payload->packingFrame = $packingFails;
            };
            try {
                $dispatcher->runSignalPortion($dispatch, 64);
                self::assertFalse($packingFails);
            } catch (RuntimeException $caught) {
                self::assertTrue($packingFails);
                self::assertSame('Payload serialization unavailable', $caught->getMessage());
            } finally {
                $payload->packingFrame = false;
                $this->master->afterAgentDelivery = null;
            }
            self::assertFalse($dispatch->hasWork());
        });
        if ($browserFirst && $packingFails) {
            self::assertSame([], $this->agentMessages());
            $outcome = DeliveryOutcome::NotDelivered;
        } else {
            self::assertSame([], $sender->frames());
            if ($held) {
                self::assertSame(1, $this->master->agentSignalHolds()->getParkedCount());
                $this->report($started);
                $this->dispatch();
            }
            $message = $this->readAgentMessage();
            $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
            $outcome = DeliveryOutcome::Done;
        }
        $this->network->within('b', function () use ($sender): void {
            $this->master->getAgentManagerDaemon()->bindSignalDispatcher(SignalDispatcherFixture::owner($this->master), Hilos::$sr);
            $sender->queue('independent', new AgentSignalData(new SignalData()), reportDone: true);
        });
        $this->dispatch();
        $next = $this->readAgentMessage();
        $this->report(new WorkerAgentSignalOutcomeDTO($next->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1, $outcome),
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 2, DeliveryOutcome::Done),
        ], $sender->frames());
    }

    /** @param bool $arrayCallback Whether the project supplies the eager route */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testNewRouteLookupStartsWithoutThePreviousFailedAddress(bool $arrayCallback): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', static function () use ($sender, $arrayCallback): void {
            $router = $arrayCallback ? new class extends IndexedSendTestRouter {
                protected const bool USE_DESTINATION_CALLBACK = true;
            } : new IndexedSendTestRouter();
            Hilos::$sr = $router;
            $router->failure = $cause = new EnvException('Contributor temporarily unavailable');
            $sender->queue('indexed-note', new AgentSignalData(new SignalPackingTestPayload(['room' => 'kitchen'])));
            $signal = $router->getNextQueuedSignal();
            try {
                $router->destinationCandidates($signal);
                self::fail('The contributor must fail after resolving the indexed agent');
            } catch (EnvException $caught) {
                self::assertSame($cause, $caught);
                self::assertEquals(new AgentDestination('healthy', 'kitchen'), $signal->localSend->placing);
            }
            $signal->data->data->packingFrame = true;
            $retry = $arrayCallback ? $router->getDestinations(...) : $router->destinationCandidates(...);
            try {
                $retry($signal);
                self::fail('The retry must read the index from the payload again');
            } catch (RuntimeException $caught) {
                self::assertSame('Payload serialization unavailable', $caught->getMessage());
                self::assertNull($signal->localSend->placing);
            }
        });
    }

    /** @param bool $repark Whether the failing ask belongs to a released hold with the same id */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLocalPlacementRequestFailsBeforeTheLeaderTakesIt(bool $repark): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $holds = $this->master->agentSignalHolds();
        if ($repark) {
            $unknown = $this->createStub(WorkerPlacement::class);
            $unknown->method('locate')->willReturn(AgentLocation::unknown());
            $this->network->within('b', static fn () => Hilos::$cluster->registerWorkerPlacement($unknown));
            $this->network->within('b', static fn () => $sender->queue('routed-policy', new AgentSignalData(new SignalData())));
            $this->dispatch();
            self::assertSame(1, $holds->getParkedCount());
            $holds->release($holds->getWatermark());
        }
        $mesh = $this->createMock(PlacementMesh::class);
        $mesh->expects(self::once())->method('request')->willThrowException(new EventLoopException('Placement request unavailable'));
        $this->bindPolicyPlacement($mesh);
        if (!$repark) {
            $this->network->within('b', static fn () => $sender->queue('routed-policy', new AgentSignalData(new SignalData())));
        }
        $this->dispatch();
        self::assertFalse($holds->hasAgentCandidates('policy'));
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(
            LocalSignalRefusalTestSender::ID, 'routed-policy', 'policy', 1, DeliveryOutcome::NotDelivered,
        )], $sender->frames());
    }

    /**
     * @param bool $predecessor Whether a later delivery visits the original wait before the timer's discovery
     * @param bool $progressFirst Whether an unconfirmed update is first in the same address queue
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testLocalPlacementRetryKeepsItsOwnHoldWhenTheMeshCannotTakeTheRequest(bool $predecessor, bool $progressFirst): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $mesh = $this->createMock(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $attempt = 0;
        $mesh->expects(self::exactly(3))->method('request')->willReturnCallback(
            static function (string $node, PeerPlacementRequestDTO $request, Closure $answer) use (&$attempt): void {
                switch (++$attempt) {
                    case 1:
                        $answer(new PeerRequestOutcome(DeliveryOutcome::Unknown));
                        return;
                    case 2:
                        throw new EventLoopException('Placement request temporarily unavailable');
                    default:
                        $verdict = PeerPlacementVerdictDTO::placed('policy', null, 'b')->withAuthorityTerm(7);
                        $answer(new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict));
                }
            });
        $placement = $this->bindPolicyPlacement($mesh);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $queue = fn () => $this->network->within('b', static fn () =>
            $sender->queue('routed-policy', new AgentSignalData(new SignalData()), reportDone: true));
        if ($progressFirst) {
            $this->network->within('b', static fn () => $sender->queue('routed-policy', new AgentSignalData(new SilentWorkerProgress('progress')),
                throughWire: true, delivery: SignalDelivery::Unconfirmed));
        }
        $queue();
        $this->dispatch();
        $holds = $this->master->agentSignalHolds();
        $waiting = $progressFirst ? [1, 2] : [1];
        self::assertSame($waiting, iterator_to_array($holds->agentCandidates('policy'), false));
        $clock->setValue($placement, $placement->onDemandRetryAt('policy'));
        if ($predecessor) {
            $queue();
            $waiting[] = $progressFirst ? 3 : 2;
        } else {
            $this->network->within('b', $this->loop->tick(...));
        }
        $this->dispatch();
        self::assertSame(2, $attempt);
        self::assertSame([], $sender->frames());
        self::assertSame($waiting, iterator_to_array($holds->agentCandidates('policy'), false));
        if (!$predecessor) {
            $queue();
            $this->dispatch();
        }
        self::assertSame(20.0, $placement->onDemandRetryAt('policy'));
        $clock->setValue($placement, 20.0);
        $this->network->within('b', $this->loop->tick(...));
        $this->dispatch();
        $this->network->within('b', static fn () =>
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, new PlacementId('leader', 7, 1))));
        $this->report(new WorkerAgentStartedDTO('policy', 'policy'));
        $this->dispatch();
        if ($progressFirst) {
            $progress = $this->readAgentMessage();
            self::assertNull($progress->deliveryId);
            self::assertEquals(new SilentWorkerProgress('progress'), $progress->signal->data->data);
            $this->dispatch();
        }
        $first = $this->readAgentMessage();
        $this->report(new WorkerAgentSignalOutcomeDTO($first->deliveryId, DeliveryOutcome::Expired));
        $this->dispatch();
        $second = $this->readAgentMessage();
        $this->report(new WorkerAgentSignalOutcomeDTO($second->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'routed-policy', 'policy',
                $progressFirst ? 2 : 1, DeliveryOutcome::Expired),
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'routed-policy', 'policy',
                $progressFirst ? 3 : 2, DeliveryOutcome::Done),
        ], $sender->frames());
        self::assertFalse($holds->hasAgentCandidates('policy'));
    }

    /** @param bool $inNotification Whether the failure occurs inside the positive verdict's placement notification */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheAcceptedPlacementVerdictKeepsTheLocalHoldAfterTheAskThrows(bool $inNotification): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $mesh = $this->createMock(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $placement = $this->bindPolicyPlacement($mesh);
        $mesh->expects(self::once())->method('request')->willReturnCallback(
            static function (string $node, PeerPlacementRequestDTO $request, Closure $answer) use ($inNotification, $placement): void {
                if ($inNotification) {
                    $wake = new ReflectionProperty($placement, 'holdWake')->getValue($placement);
                    $placement->setHoldWake(static function (?string $agentId) use ($placement, $wake): void {
                        $placement->setHoldWake($wake);
                        $wake($agentId);
                        throw new EventLoopException('Placement notification interrupted after queuing discovery');
                    });
                }
                $verdict = PeerPlacementVerdictDTO::placed('policy', null, 'b')->withAuthorityTerm(7);
                $answer(new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict));
                if (!$inNotification) {
                    throw new EventLoopException('Placement transport failed after accepting the verdict');
                }
            });
        $this->network->within('b', static fn () => $sender->queue('routed-policy', new AgentSignalData(new SignalData()), reportDone: true));
        $this->dispatch();
        self::assertSame([], $sender->frames());
        self::assertTrue($this->master->agentSignalHolds()->hasAgentCandidates('policy'));
        $this->network->within('b', static fn () =>
            PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, new PlacementId('leader', 7, 1))));
        $this->report(new WorkerAgentStartedDTO('policy', 'policy'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(
            LocalSignalRefusalTestSender::ID, 'routed-policy', 'policy', 1, DeliveryOutcome::Done,
        )], $sender->frames());
        self::assertFalse($this->master->agentSignalHolds()->hasAgentCandidates('policy'));
    }

    /** @param bool $startPending Whether a worker already owes this address its start report */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLocalHoldNotificationFailureRespectsThePendingStart(bool $startPending): void
    {
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $changed = new ReflectionProperty(AgentSignalHolds::class, 'changed')->getValue($this->master->agentSignalHolds());
        $holds = new AgentSignalHolds(static function (AgentSignalHold $hold, ?int $next) use ($changed): void {
            $changed($hold, $next);
            if ($hold->isParked() && $hold->parked->signal->localSend?->sendId === 2) {
                throw new EventLoopException('Hold notification unavailable');
            }
        });
        new ReflectionProperty(SignalDispatcher::class, 'agentSignalHolds')->setValue($dispatcher, $holds);
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $placement = $this->createStub(WorkerPlacement::class);
        $placement->method('locate')->willReturnCallback(static fn ($type, $index): AgentLocation =>
            $index === 'kitchen' ? AgentLocation::unknown() : AgentLocation::here());
        $this->network->within('b', static function () use ($sender, $placement, $startPending): void {
            Hilos::$cluster->registerWorkerPlacement($placement);
            $sender->queue('independent', new AgentSignalData(new SignalData()), reportDone: true);
            $sender->queue($startPending ? 'independent' : 'indexed-note',
                new AgentSignalData(new SignalData(['room' => 'kitchen'])), reportDone: true);
        });
        $this->dispatch();
        self::assertSame($startPending ? [1, 2] : [1], iterator_to_array($holds->agentCandidates('healthy'), false));
        self::assertFalse($holds->hasAgentCandidates('healthy:kitchen'));
        $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $this->dispatch();
        $messages = [];
        while ($this->client->hasPendingWrite()) {
            array_push($messages, ...$this->agentMessages());
        }
        self::assertCount($startPending ? 2 : 1, $messages);
        foreach ($messages as $message) {
            $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        }
        $first = new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1, DeliveryOutcome::Done);
        self::assertEquals($startPending
            ? [$first, new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 2, DeliveryOutcome::Done)]
            : [new DaemonAgentSignalOutcomeDTO(
                LocalSignalRefusalTestSender::ID, 'indexed-note', 'healthy:kitchen', 2, DeliveryOutcome::NotDelivered,
            ), $first],
            $sender->frames());
    }

    /** @param bool $predecessor Whether a newer send initiates the visit to the older holds */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testPlacementProbeFailureSettlesOnlyItsOriginalHold(bool $predecessor): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $available = false;
        $lookups = 0;
        $placement = $this->createStub(WorkerPlacement::class);
        $placement->method('locate')->willReturnCallback(static function () use (&$lookups, &$available, $predecessor): AgentLocation {
            if (!$available) {
                return AgentLocation::unknown();
            }
            if (++$lookups === ($predecessor ? 2 : 1)) {
                throw new EnvException('Placement temporarily unavailable');
            }
            return AgentLocation::here();
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerWorkerPlacement($placement));
        $queue = fn () => $this->network->within('b', static fn () =>
            $sender->queue('indexed-note', new AgentSignalData(new SignalData(['room' => 'kitchen'])), reportDone: true));
        $queue();
        $queue();
        $this->dispatch();
        $holds = $this->master->agentSignalHolds();
        self::assertSame(2, $holds->getParkedCount());
        $available = true;
        if ($predecessor) {
            $queue();
        } else {
            SignalDispatcherFixture::owner($this->master)->notePlacementFact('healthy:kitchen');
        }
        $this->dispatch();
        $this->report(new WorkerAgentStartedDTO('healthy:kitchen', 'healthy', 'kitchen'));
        $this->dispatch();
        $messages = $this->agentMessages();
        while ($this->client->hasPendingWrite()) {
            array_push($messages, ...$this->agentMessages());
        }
        self::assertCount($predecessor ? 2 : 1, $messages);
        foreach ($messages as $message) {
            $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        }
        $expected = [
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'indexed-note', 'healthy:kitchen', 1, DeliveryOutcome::NotDelivered),
            new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'indexed-note', 'healthy:kitchen', 2, DeliveryOutcome::Done),
        ];
        if ($predecessor) {
            $expected[] = new DaemonAgentSignalOutcomeDTO(
                LocalSignalRefusalTestSender::ID, 'indexed-note', 'healthy:kitchen', 3, DeliveryOutcome::Done,
            );
        }
        self::assertEquals($expected, $sender->frames());
        self::assertFalse($holds->hasAgentCandidates('healthy:kitchen'));
    }

    /**
     * @param bool $recovery Whether the busy worker puts the send into its recovery FIFO
     * @param bool $peer Whether the result goes to the originating peer session
     * @param bool $admitted Whether the worker transport accepted the send before the failure
     */
    #[TestWith([false, false, false])]
    #[TestWith([false, true, false])]
    #[TestWith([false, false, true])]
    #[TestWith([true, false, true])]
    #[TestWith([false, true, true])]
    #[TestWith([true, true, true])]
    public function testFrameworkExceptionRespectsWorkerAdmission(bool $recovery, bool $peer, bool $admitted): void
    {
        $this->network->within('b', fn () => $this->workers->requestStart('healthy'));
        $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $this->dispatch();
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        if ($recovery) {
            $this->client->epochUs = 100_000_000;
            $this->report(new WorkerLongOperationDTO('healthy', 'copy', 2));
        }
        $this->workers->atSignalAdmission = static function (bool $after) use ($admitted): void {
            if ($after === $admitted) {
                throw new EventLoopException('Worker notification failed');
            }
        };
        if ($peer) {
            $this->request(36, 'healthy', deadline: 120_000);
        } else {
            $this->network->within('b', static fn () => $sender->queue('independent', new AgentSignalData(new SignalData()), reportDone: true));
            $this->dispatch();
        }
        if ($admitted) {
            self::assertSame([], $sender->frames());
            self::assertSame([], $this->outcomes());
            if ($recovery) {
                $this->workers->signalTimeMs = 103_000;
                $this->report(new WorkerPongDTO());
                $this->dispatch();
            }
            $message = $this->readAgentMessage();
            $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        }
        $outcome = $admitted ? DeliveryOutcome::Done : DeliveryOutcome::NotDelivered;
        self::assertEquals($peer ? [new PeerRequestOutcomeDTO(36, $outcome)] : [], $this->outcomes());
        self::assertEquals($peer ? [] : [new DaemonAgentSignalOutcomeDTO(
            LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1, $outcome,
        )], $sender->frames());
        self::assertSame([], $this->agentMessages());
    }

    /** @param bool $attached Whether a dispatch cursor or the synchronous peer handler makes the delivery */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testPeerCallerFailureAfterIpcAdmissionLeavesTheReplyWithTheWorker(bool $attached): void
    {
        $this->startHost();
        if (!$attached) {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
        }
        $this->workers->atSignalAdmission = static function (bool $after): void {
            if ($after) {
                throw new RuntimeException('Worker notification failed after the IPC write was queued');
            }
        };
        $this->request(38);
        self::assertSame([], $this->outcomes());
        $message = $this->readAgentMessage();
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([new PeerRequestOutcomeDTO(38, DeliveryOutcome::Done)], $this->outcomes());
    }

    public function testPeerPackingFailureSettlesBeforeTheSessionEnds(): void
    {
        $this->network->registerMaster('b', $this->master);
        $this->placeOnNode('a');
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->master->beforeAgentDelivery = static function (SignalDTO $signal): void {
            self::assertInstanceOf(SignalPackingTestPayload::class, $signal->data->data);
            $signal->data->data->packingFrame = true;
        };
        $this->network->within('b', static fn () =>
            $sender->queue('independent', new AgentSignalData(new SignalPackingTestPayload()), throughWire: true));
        $this->dispatch();
        $this->network->run();
        $failed = new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1, DeliveryOutcome::NotDelivered);
        self::assertEquals([$failed], $sender->frames());
        $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($this->network->server('b'));
        self::assertSame([], new ReflectionProperty($requests, 'open')->getValue($requests));

        $this->master->beforeAgentDelivery = null;
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
            static fn ($agent, $index, $signal, $relay, $upload, PeerRequestReply $reply) => $reply->done());
        $this->network->within('a', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $this->network->within('b', static fn () => $sender->queue('independent', new AgentSignalData(new SignalData()), reportDone: true));
        $this->dispatch();
        $this->network->run();
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('b', 'a');
        $this->network->run();
        self::assertEquals([$failed, new DaemonAgentSignalOutcomeDTO(
            LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 2, DeliveryOutcome::Done,
        )], $sender->frames());
    }

    /** @param string $phase State of the original send when shutdown takes ownership of it */
    #[TestWith(['blocked'])]
    #[TestWith(['released'])]
    #[TestWith(['active'])]
    public function testGracefulShutdownReturnsHeldOutcomesBeforeWorkerIpcCloses(string $phase): void
    {
        $this->network->within('b', fn () => $this->workers->requestStart('healthy'));
        $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $policy = $this->bindPolicyPlacement($mesh);
        $placement = $this->createStub(WorkerPlacement::class);
        $placement->method('locate')->willReturnCallback(static fn ($type, $index): AgentLocation =>
            $type === 'healthy' ? AgentLocation::here() : $policy->locate($type, $index));
        $this->network->within('b', static fn () => Hilos::$cluster->registerWorkerPlacement($placement));
        $this->master->mesh = $this->network->server('b');
        $frame = static fn (int $id, string $signal): WorkerAgentMessageDTO => new WorkerAgentMessageDTO('healthy', new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'healthy'), new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName($signal),
            new AgentSignalData(new SignalData()),
        ), $id, true);
        $this->report($frame(1, 'routed-policy'), $frame(2, 'independent'));
        $this->dispatch();
        $accepted = $this->readAgentMessage();
        self::assertSame('independent', $accepted->signal->signalName->getName());

        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        $departed = new SilentWorkerClient($pair[0], $this->master->getAgentManagerDaemon(), $this->workers);
        $this->workers->acceptWorker($departed);
        try {
            $this->network->within('b', fn () => $this->master->getAgentManagerDaemon()->handleAgentMessage($frame(3, 'routed-policy'), $departed));
            $this->dispatch();
            $this->workers->dropClient($departed);
        } finally {
            socket_close($pair[1]);
        }
        $holds = $this->master->agentSignalHolds();
        self::assertSame(2, $holds->getParkedCount());
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $late = new ReflectionProperty(SignalDispatcher::class, 'placementHoldWake')->getValue($dispatcher);
        $id = $holds->agentCandidates('policy')->current();
        if ($phase !== 'blocked') {
            $holds->release($id);
        }
        if ($phase === 'active') {
            $release = new ReflectionMethod($dispatcher, 'createReleasedAgentDispatch')->invoke($dispatcher, $holds->get($id), $this->workers,
                $this->network->server('b'));
            $dispatcher->signalDispatchState()->released = $release;
            $holds->begin($id, $release);
        }
        $this->loop->createReadyWork(function () use ($mesh, $policy, $dispatcher, $holds, $id): void {
            self::assertTrue($dispatcher->hasPendingShutdownHolds());
            $mesh->answerRequest($mesh->sent[0][1], PeerPlacementVerdictDTO::placed('policy', null, 'a'));
            self::assertEquals(AgentLocation::onNode('a'), $policy->locate('policy', null));
            // Give the addressed fact and any active release their turns ahead of the shutdown walk.
            $state = $dispatcher->signalDispatchState();
            $discover = array_pop($state->agentDiscoveries);
            iterator_to_array($discover());
            if (($active = $holds->get($id)?->dispatch) !== null) {
                $dispatcher->runSignalPortion($active, 64);
            }
        })->markReady();
        $this->network->within('b', fn () => $this->workers->attachEventLoop($this->loop));
        $this->network->within('b', fn () =>
            new ReflectionMethod(DaemonManager::class, 'registerClientSocket')->invoke($this->master, $this->workers, $this->client));
        $turn = fn () => $this->network->within('b', fn () =>
            new ReflectionMethod(DaemonManager::class, 'runGuardedIteration')->invoke($this->master, microtime(true)));
        $this->master->handleShutdown();
        $warnings = $this->logDuring($turn);
        self::assertFalse($holds->hasAgentCandidates('policy'));
        $this->network->run();
        self::assertNotContains(PeerSignalDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames('b')));
        $lost = new DaemonAgentSignalOutcomeDTO('healthy', 'routed-policy', 'policy', 3, DeliveryOutcome::NotDelivered);
        self::assertCount(1, $warnings);
        self::assertStringEndsWith($lost->describe(), $warnings[0]);
        self::assertSame(['shutdown'], $this->workers->children[0]->signals);
        $turn();
        $expected = new DaemonAgentSignalOutcomeDTO('healthy', 'routed-policy', 'policy', 1, DeliveryOutcome::NotDelivered);
        self::assertSame($expected->toJson() . "\n", socket_read($this->workerEnd, 8192));
        $this->report(new WorkerAgentSignalOutcomeDTO($accepted->deliveryId, DeliveryOutcome::Done));
        $turn();
        $done = new DaemonAgentSignalOutcomeDTO('healthy', 'independent', 'healthy', 2, DeliveryOutcome::Done);
        self::assertSame($done->toJson() . "\n", socket_read($this->workerEnd, 8192));
        $running = new ReflectionMethod(DaemonManager::class, 'shouldContinueRunning');
        self::assertTrue($running->invoke($this->master));
        socket_shutdown($this->workerEnd, 1);
        $child = $this->workers->children[0];
        $child->running = false;
        ($child->observeChild)();
        for ($step = 0; $step < 10 && $running->invoke($this->master); ++$step) {
            $turn();
        }
        self::assertTrue($this->workers->isReadyToShutdown());
        self::assertFalse($running->invoke($this->master));
        $this->network->within('b', fn () => new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($this->master));
        self::assertNull($this->client->getSocket());
        $steps = $dispatcher->steps;
        $late('policy');
        $turn();
        self::assertSame($steps, $dispatcher->steps);
        self::assertSame('', socket_read($this->workerEnd, 8192));
    }

    /**
     * @param bool $departing Whether final retirement closes the ingress IPC before discarding the cursor
     * @param string $phase Ordinary dispatch boundary at which the master stops
     */
    #[TestWith([false, 'admission'])]
    #[TestWith([true, 'admission'])]
    #[TestWith([false, 'prepared'])]
    #[TestWith([true, 'prepared'])]
    #[TestWith([false, 'visited'])]
    public function testFinalShutdownAnswersAnOrdinaryActiveSend(bool $departing, string $phase): void
    {
        $this->dispatch();
        $this->agentMessages();
        $this->report(new WorkerAgentMessageDTO('hosted:3', new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'hosted', '3'), new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('indexed-note'),
            new AgentSignalData(new SignalData(['room' => 'kitchen'])),
        ), 37));
        $this->network->within('b', function () use ($phase): void {
            $dispatcher = SignalDispatcherFixture::owner($this->master);
            $state = $dispatcher->signalDispatchState();
            $advance = new ReflectionMethod($dispatcher, 'advanceOrdinarySignal');
            $advance->invoke($dispatcher, $this->workers, null, null, null, null);
            self::assertSame(37, $state->active?->getSignal()?->localSend?->sendId);
            if ($phase === 'prepared') {
                while ($state->active !== null && $state->active->destinations === null) {
                    $advance->invoke($dispatcher, $this->workers, null, null, null, null);
                }
                self::assertNotNull($state->active?->destinations);
                self::assertNull($state->active->physical);
                self::assertSame([], $state->active->agentsDelivered);
            } elseif ($phase === 'visited') {
                while ($state->active !== null && $state->active->agentsDelivered === []) {
                    $advance->invoke($dispatcher, $this->workers, null, null, null, null);
                }
                self::assertNotNull($state->active);
            } else {
                self::assertNull($state->active->destinations);
            }
        });
        $warnings = $this->logDuring(fn () => $this->network->within('b', fn () =>
            new ReflectionMethod(DaemonManager::class, $departing ? 'retireNativeOwners' : 'discardSignalDispatch')->invoke($this->master)));
        $outcome = new DaemonAgentSignalOutcomeDTO('hosted:3', 'indexed-note', $phase === 'admission' ? null : 'healthy:kitchen', 37,
            DeliveryOutcome::NotDelivered);
        if ($departing) {
            self::assertSame('', socket_read($this->workerEnd, 8192));
            self::assertCount(1, $warnings);
            self::assertMatchesRegularExpression('/WARNING.*\[sendId=37\] \[agentId=hosted:3\] ' . preg_quote($outcome->describe(), '/') . '$/',
                $warnings[0]);
        } else {
            self::assertSame([], $warnings);
            $this->client->write();
            self::assertSame($outcome->toJson() . "\n", socket_read($this->workerEnd, 8192));
            self::assertFalse($this->client->hasPendingWrite());
        }
    }

    /**
     * @param bool $callback Whether the project replaces the route or adds a contributor
     * @param bool $departing Whether the original worker has left before the first visit
     * @param bool $packingFails Whether preparing the first browser delivery interrupts the route
     */
    #[TestWith([false, false, true])]
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function testPreparedRouteKnowsItsFirstAgentBeforeAnyVisit(bool $callback, bool $departing, bool $packingFails = false): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', function () use ($sender, $callback, $departing, $packingFails): void {
            $router = $callback ? new WorkerOutcomeCallbackRouter() : new WorkerOutcomeRouteRouter();
            $router->targets = [new WebSocketDestination('kitchen-tab'), new AgentDestination('healthy', 'pantry'),
                new AgentDestination('healthy', 'pantry'), new RemoteAgentDestination('a', 'healthy', 'pantry'), new AgentDestination('hosted')];
            Hilos::$sr = $router;
            $sender->queue('fanout', new AgentSignalData(new SignalPackingTestPayload()), throughWire: true);
            $dispatcher = SignalDispatcherFixture::owner($this->master);
            $state = $dispatcher->signalDispatchState();
            $browser = $this->createStub(WebSocketServer::class);
            $advance = new ReflectionMethod($dispatcher, 'advanceOrdinarySignal');
            do {
                $advance->invoke($dispatcher, $this->workers, $browser, null, null, null);
            } while ($state->active?->destinations === null);
            self::assertSame([], $state->active->agentsDelivered);
            if ($departing) {
                $this->master->getAgentManagerDaemon()->getAgent(LocalSignalRefusalTestSender::ID)->getWorkerClient()->markShouldClose();
            }
            if ($packingFails) {
                $state->active->getSignal()->data->data->packingFrame = true;
                try {
                    $dispatcher->runSignalPortion($state->active, 64);
                    self::fail('The browser should reach the failing encoder');
                } catch (RuntimeException $raised) {
                    self::assertSame('Payload serialization unavailable', $raised->getMessage());
                }
            }
            $warnings = $this->logDuring($dispatcher->discardState(...));
            $frame = new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'fanout', 'healthy:pantry', 1, DeliveryOutcome::NotDelivered);
            if ($departing) {
                self::assertCount(1, $warnings);
                self::assertStringContainsString('[sendId=1] [agentId=' . LocalSignalRefusalTestSender::ID . '] ' . $frame->describe(), $warnings[0]);
                self::assertSame([], $sender->frames());
            } else {
                self::assertSame([], $warnings);
                self::assertEquals([$frame], $sender->frames());
            }
        });
    }

    public function testFinalDiscardTakesOnlyTheNumberedSendsInsideEachCapturedTail(): void
    {
        $this->dispatch();
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', function () use ($sender): void {
            $dispatcher = SignalDispatcherFixture::owner($this->master);
            $old = Hilos::$sr;
            $sender->queue('first', new AgentSignalData(new SignalData()), throughWire: true);
            $advance = new ReflectionMethod($dispatcher, 'advanceOrdinarySignal');
            $advance->invoke($dispatcher, $this->workers, null, null, null, null);
            $sender->queue('retired', new AgentSignalData(new SignalData()), throughWire: true);
            $new = Hilos::$sr = new IndexedSendTestRouter();
            $this->master->getAgentManagerDaemon()->bindSignalDispatcher($dispatcher, $new);
            Hilos::$sr = $old;
            $sender->queue('later', new AgentSignalData(new SignalData()), throughWire: true);
            Hilos::$sr = $new;
            $sender->queue('current', new AgentSignalData(new SignalData()), throughWire: true);
            $dispatcher->discardState();
            $frames = $sender->frames();
            usort($frames, static fn ($a, $b): int => $a->sendId <=> $b->sendId);
            self::assertEquals([
                new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'first', null, 1, DeliveryOutcome::NotDelivered),
                new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'retired', null, 2, DeliveryOutcome::NotDelivered),
                new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'current', null, 4, DeliveryOutcome::NotDelivered),
            ], $frames);
            self::assertFalse($new->hasQueuedSignals());
            self::assertSame('later', $old->getNextQueuedSignal()->signalName->getName());
            self::assertFalse($old->hasQueuedSignals());
        });
    }

    /**
     * @param string $first First addressed attempt
     * @param string $second Later attempt, whose report may arrive first
     * @param bool $held Whether the first local agent needs a start hold
     */
    #[TestWith(['healthy', 'hosted', false], 'two workers report in reverse order')]
    #[TestWith(['healthy', 'hosted', true], 'held first agent reports after the second worker')]
    #[TestWith(['healthy', 'unreachable', true], 'refused peer port after a startup hold')]
    #[TestWith(['healthy', 'absent', false], 'deferred peer refusal after worker acceptance')]
    #[TestWith(['absent', 'healthy', false], 'deferred peer refusal before worker acceptance')]
    #[TestWith(['full', 'healthy', false], 'worker refuses before another worker accepts')]
    #[TestWith(['healthy', 'full', true], 'worker refuses after another agent parks')]
    #[TestWith(['healthy', 'full-hold', false], 'startup hold refuses after another worker accepts')]
    #[TestWith(['full', 'absent', false], 'no accepted candidate keeps the first refusal')]
    #[TestWith(['absent', 'full', false], 'first refusal arrives on the peer callback turn')]
    public function testOnlyTheFirstAcceptedAttemptCanReport(string $first, string $second, bool $held): void
    {
        $this->network->registerMaster('b', $this->master);
        $slots = [];
        foreach (array_unique([$first, $second]) as $agent) {
            $remote = in_array($agent, ['unreachable', 'absent'], true);
            if (!$remote) {
                $this->network->within('b', fn () => $this->workers->requestStart($agent));
            }
            if (!$remote && $agent !== 'full-hold' && !($held && $agent === $first)) {
                $this->report(new WorkerAgentStartedDTO($agent, $agent));
                $this->dispatch();
                self::assertTrue($this->master->getAgentManagerDaemon()->isAgentStarted($agent));
            }
            if ($agent === 'full' || $agent === 'full-hold') {
                for ($i = 0; $i < AgentSignalHolds::MAX_HELD_PER_AGENT; ++$i) {
                    $slots[] = $this->master->agentSignalHolds()->reserveSlot($agent);
                }
            }
        }
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        try {
            $this->network->within('b', function () use ($sender, $first, $second): void {
                $router = Hilos::$sr = new WorkerOutcomeCallbackRouter();
                if ($second === 'unreachable') {
                    $mesh = $this->createMock(AgentSignalMesh::class);
                    $mesh->expects(self::once())->method('sendSignalToNode')->willReturn(false);
                    $this->master->mesh = $mesh;
                }
                foreach ([$first, $second] as $agent) {
                    $router->targets[] = in_array($agent, ['unreachable', 'absent'], true)
                        ? new RemoteAgentDestination('missing', $agent) : new AgentDestination($agent);
                }
                $sender->queue('fanout', new AgentSignalData(new SignalData()), reportDone: true, throughWire: true);
                $this->master->dispatch();
            });
            $replacement = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon(), workerIndex: 24);
            $this->network->run();
            $messages = [];
            while ($this->client->hasPendingWrite()) {
                array_push($messages, ...$this->agentMessages());
            }
            if ($held) {
                $this->report(new WorkerAgentStartedDTO($first, $first));
                $this->dispatch();
                $messages[] = $this->readAgentMessage();
            }
            $byAgent = array_column($messages, 'deliveryId', 'agentId');
            $delivered = array_values(array_intersect([$first, $second], ['healthy', 'hosted']));
            self::assertEqualsCanonicalizing($delivered, array_keys($byAgent));
            foreach (array_reverse($delivered) as $agent) {
                self::assertSame([], $sender->frames());
                $this->report(new WorkerAgentSignalOutcomeDTO($byAgent[$agent], DeliveryOutcome::Done));
            }
            $winner = $delivered[0] ?? $first;
            $outcome = $delivered !== [] ? DeliveryOutcome::Done : ($first === 'absent' ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Refused);
            self::assertEquals([new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'fanout', $winner, 1, $outcome,
                $outcome === DeliveryOutcome::Refused ? new DeliveryRefusal(DeliveryRefusalReason::HoldFull) : null)], $sender->frames());
            self::assertSame([], $replacement->frames());
        } finally {
            foreach ($slots as $slot) {
                $slot->release();
            }
        }
    }

    public function testSecondPlacementFailureLeavesTheFirstStartupHoldInCharge(): void
    {
        $this->network->within('b', fn () => $this->workers->requestStart('healthy'));
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', function () use ($sender): void {
            $router = Hilos::$sr = new WorkerOutcomeRouteRouter();
            $router->targets = [new AgentDestination('healthy'), new AgentDestination('hosted')];
            $placement = $this->createStub(WorkerPlacement::class);
            $placement->method('locate')->willReturnCallback(static fn (string $agent): AgentLocation =>
                $agent === 'hosted' ? throw new EnvException('Second placement unavailable') : AgentLocation::here());
            Hilos::$cluster->registerWorkerPlacement($placement);
            $sender->queue('fanout', new AgentSignalData(new SignalData()), reportDone: true, throughWire: true);
            try {
                $this->master->dispatch();
                self::fail('The second placement must reach the dispatch guard');
            } catch (EnvException $raised) {
                self::assertSame('Second placement unavailable', $raised->getMessage());
            }
        });
        self::assertSame([], $sender->frames());
        self::assertTrue($this->master->agentSignalHolds()->hasAgentCandidates('healthy'));
        $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'fanout', 'healthy', 1, DeliveryOutcome::Done)],
            $sender->frames());
    }

    /** @param bool $reportDone Whether the original worker requests a success report */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTwoAcceptedDeliveriesToTheSameAddressKeepTheirSeparateReports(bool $reportDone): void
    {
        $this->startHost();
        $this->dispatch();
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', function () use ($sender, $reportDone): void {
            $router = Hilos::$sr = new WorkerOutcomeCallbackRouter();
            $router->targets = [new AgentDestination('hosted'), new AgentDestination('hosted')];
            $sender->queue('fanout', new AgentSignalData(new SignalData()), $reportDone, throughWire: true);
            $this->master->dispatch();
        });
        $messages = [];
        while ($this->client->hasPendingWrite()) {
            array_push($messages, ...$this->agentMessages());
        }
        self::assertSame(['hosted', 'hosted'], array_column($messages, 'agentId'));
        self::assertNotSame($messages[0]->deliveryId, $messages[1]->deliveryId);
        $this->report(new WorkerAgentSignalOutcomeDTO($messages[1]->deliveryId, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
        self::assertSame([], $sender->frames());
        $this->report(new WorkerAgentSignalOutcomeDTO($messages[0]->deliveryId, DeliveryOutcome::Done));
        $done = new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'fanout', 'hosted', 1, DeliveryOutcome::Done);
        self::assertEquals($reportDone ? [$done] : [], $sender->frames());
        self::assertSame(['refused', 'done'], array_column($this->workers->outcomes, 3));
    }

    public function testTheReparkedFirstAttemptKeepsTheOutcomeWhileTheSecondWorkerReports(): void
    {
        $this->startHost();
        $this->dispatch();
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $holds = $this->master->agentSignalHolds();
        $placement = $this->createStub(WorkerPlacement::class);
        $placement->method('locate')->willReturnCallback(static fn (string $agent): AgentLocation =>
            $agent === 'policy' ? AgentLocation::unknown() : AgentLocation::here());
        $this->network->within('b', function () use ($sender, $placement): void {
            Hilos::$cluster->registerWorkerPlacement($placement);
            $router = Hilos::$sr = new WorkerOutcomeRouteRouter();
            $router->targets = [new AgentDestination('policy'), new AgentDestination('hosted')];
            $sender->queue('fanout', new AgentSignalData(new SignalData()), reportDone: true, throughWire: true);
            $this->master->dispatch();
        });
        self::assertSame(1, $holds->getParkedCount());
        $id = $holds->getWatermark();
        $original = $holds->get($id)->parked;
        $holds->release($id);
        $this->dispatch();
        self::assertTrue($holds->get($id)->isParked());
        self::assertNotSame($original, $holds->get($id)->parked);
        $message = $this->readAgentMessage();
        self::assertSame('hosted', $message->agentId);
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertSame([], $sender->frames());
        $this->network->within('b', fn () => SignalDispatcherFixture::owner($this->master)->discard());
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'fanout', 'policy', 1, DeliveryOutcome::NotDelivered)],
            $sender->frames());
    }

    /** @param string $failure Stage at which the second agent fails */
    #[TestWith(['admission'])]
    #[TestWith(['start'])]
    #[TestWith(['shutdown'])]
    #[TestWith(['shutdown-hold'])]
    #[TestWith(['packing'])]
    #[TestWith(['freeze-absent'])]
    #[TestWith(['freeze-unlinked'])]
    public function testTheSecondFailureCannotPublishForAnAcceptedHold(string $failure): void
    {
        $this->network->within('b', fn () => $this->workers->requestStart('healthy'));
        if ($failure === 'packing' || $failure === 'admission') {
            $this->startHost();
            $this->dispatch();
        }
        if ($failure === 'start' || $failure === 'shutdown') {
            $this->workers->refuseRtClaim('hosted', null);
        }
        if ($failure === 'freeze-unlinked') {
            $roster = $this->master->getAgentManagerDaemon();
            $roster->addAgent('hosted', $this->createStub(AgentDaemonInterface::class), $this->client->getWorkerIndex(), false);
        }
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', function () use ($sender, $failure): void {
            $router = Hilos::$sr = new WorkerOutcomeRouteRouter();
            $router->targets = [new AgentDestination('healthy'), $failure === 'shutdown-hold'
                ? new UnknownAgentDestination('hosted') : new AgentDestination('hosted')];
            $this->master->dispatch();
            $dispatcher = SignalDispatcherFixture::owner($this->master);
            $state = $dispatcher->signalDispatchState();
            $sender->queue('fanout', new AgentSignalData(new SignalPackingTestPayload()), reportDone: true, throughWire: true);
            $advance = new ReflectionMethod($dispatcher, 'advanceOrdinarySignal');
            while (!$this->master->agentSignalHolds()->hasAgentCandidates('healthy')) {
                $advance->invoke($dispatcher, $this->workers, null, null, null, null);
                self::assertNotNull($state->active);
            }
            self::assertSame([], $sender->frames());
            if ($failure === 'shutdown') {
                new ReflectionProperty(DaemonManager::class, 'shouldExit')->setValue($this->master, true);
            } elseif ($failure === 'shutdown-hold') {
                $dispatcher->beginShutdown();
            } elseif ($failure === 'admission') {
                $this->workers->atSignalAdmission = static fn () => throw new EventLoopException('Second IPC unavailable');
            } elseif ($failure === 'packing') {
                $state->active->getSignal()->data->data->packingFrame = true;
            } elseif (str_starts_with($failure, 'freeze-')) {
                Hilos::$rt = new class extends RtContext {
                    public function configure(): void
                    {
                    }
                };
                Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
                    StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_ACTIVE,
                    StateProtectedModeRuntime::initiatorAgentType => 'healthy',
                    StateProtectedModeRuntime::passHashes => [],
                    StateProtectedModeRuntime::admittedSessionTokenHashes => [],
                    StateProtectedModeRuntime::circleSessionTokenHashes => [],
                    StateProtectedModeRuntime::circleNamedCount => 0,
                    StateProtectedModeRuntime::circlePhotographed => false,
                    StateProtectedModeRuntime::enteredFromBrowser => false,
                ]));
            }
            $payload = $state->active->getSignal()->data->data;
            try {
                while ($state->active !== null) {
                    $advance->invoke($dispatcher, $this->workers, null, null, null, null);
                }
            } finally {
                $payload->packingFrame = false;
                $this->workers->atSignalAdmission = null;
                new ReflectionProperty(DaemonManager::class, 'shouldExit')->setValue($this->master, false);
            }
        });
        self::assertSame([], $sender->frames());
        if ($failure === 'shutdown-hold') {
            $this->dispatch();
            $outcome = DeliveryOutcome::NotDelivered;
        } else {
            $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
            $this->dispatch();
            $message = $this->readAgentMessage();
            self::assertSame('healthy', $message->agentId);
            $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
            $outcome = DeliveryOutcome::Done;
        }
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'fanout', 'healthy', 1, $outcome)], $sender->frames());
    }

    /** @param string $stage Last fact known by the transport at final departure */
    #[TestWith(['local-written'])]
    #[TestWith(['local-unwritten'])]
    #[TestWith(['local-recovery'])]
    #[TestWith(['peer-written'])]
    #[TestWith(['peer-unwritten'])]
    #[TestWith(['peer-decided'])]
    public function testFinalDepartureReportsTheLastTransportFact(string $stage): void
    {
        $this->dispatch();
        if (str_starts_with($stage, 'peer')) {
            $this->network->registerMaster('b', $this->master);
            $this->placeOnNode('a');
            $this->pipe->hold('b');
            if ($stage === 'peer-unwritten') {
                $this->pipe->cut();
                $this->network->run();
            }
        } else {
            $this->network->within('b', fn () => $this->workers->requestStart('healthy'));
            $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
            $this->agentMessages();
            if ($stage === 'local-recovery') {
                $this->client->epochUs = 100_000_000;
                $this->report(new WorkerLongOperationDTO('healthy', 'copy', 2));
            }
        }
        $this->report(new WorkerAgentMessageDTO('hosted:3', new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'hosted', '3'), new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('independent'),
            new AgentSignalData(new SignalData()),
        ), 37, true));
        $this->dispatch();
        if ($stage === 'local-written') {
            $message = $this->readAgentMessage();
            self::assertNotNull($message->deliveryId);
        } elseif ($stage === 'peer-decided') {
            $server = $this->network->server('b');
            $session = new ReflectionProperty(PeerServer::class, 'sessions')->getValue($server)['a'];
            $answer = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, until: 140_000);
            $server->receiveRequestOutcome($session, $answer);
        }
        $warnings = $this->logDuring(fn () => $this->network->within('b', fn () =>
            new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($this->master)));
        $outcome = match ($stage) {
            'local-written', 'peer-written' => DeliveryOutcome::Unknown,
            'peer-decided' => DeliveryOutcome::Refused,
            default => DeliveryOutcome::NotDelivered,
        };
        $frame = new DaemonAgentSignalOutcomeDTO('hosted:3', 'independent', 'healthy', 37, $outcome,
            $stage === 'peer-decided' ? new DeliveryRefusal(DeliveryRefusalReason::Busy, 140_000) : null);
        $reports = array_values(array_filter($warnings, static fn (string $line): bool => str_contains($line, '[sendId=')));
        self::assertCount(1, $reports);
        self::assertMatchesRegularExpression('/WARNING.*\[sendId=37\] \[agentId=hosted:3\] ' . preg_quote($frame->describe(), '/') . '$/',
            $reports[0]);
    }

    /** @param int $failedAppends Number of consecutive outcome writes the log cannot accept */
    #[TestWith([1])]
    #[TestWith([2])]
    public function testPeerRetirementFinishesOpenSendsAfterADecidedOutcomeCannotBeLogged(int $failedAppends): void
    {
        $this->dispatch();
        $this->network->registerMaster('b', $this->master);
        $this->placeOnNode('a');
        $this->pipe->hold('b');
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'hosted', '3'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('independent'), new AgentSignalData(new SignalData()));
        $lastId = 37 + $failedAppends;
        foreach (range(37, $lastId) as $id) {
            $this->report(new WorkerAgentMessageDTO('hosted:3', $signal, $id, true));
        }
        $this->dispatch();
        $server = $this->network->server('b');
        $sessions = new ReflectionProperty(PeerServer::class, 'sessions');
        $session = $sessions->getValue($server)['a'];
        $server->receiveRequestOutcome($session, new PeerRequestOutcomeDTO(1, DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, until: 140_000));
        $warnings = $this->logDuring(function () use ($failedAppends, $sessions, $server): void {
            $workingLog = new ReflectionProperty(Logger::class, 'logFile')->getValue();
            Logger::setLogFile(__FILE__ . '/peer.log');
            $errors = [];
            set_error_handler(static function (
                int $severity, string $message, string $file, int $line,
            ) use (&$errors, $failedAppends, $workingLog): void {
                self::assertStringContainsString('file_put_contents', $message);
                $error = new ErrorException($message, 0, $severity, $file, $line);
                $errors[] = $error;
                if (count($errors) === $failedAppends) {
                    Logger::setLogFile($workingLog);
                }
                throw $error;
            }, E_WARNING);
            try {
                $this->network->within('b', fn () => new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($this->master));
                self::fail('Expected the first outcome append failure');
            } catch (ErrorException $failure) {
                self::assertSame($errors[0], $failure);
            } finally {
                restore_error_handler();
            }
            self::assertCount($failedAppends, $errors);
            self::assertSame([], $sessions->getValue($server));
            $this->network->within('b', $server->finishPeerCleanup(...));
        });
        self::assertCount(1, $warnings);
        self::assertMatchesRegularExpression("/WARNING.*\[sendId={$lastId}\] \[agentId=hosted:3\] Signal independent to healthy: unknown$/",
            $warnings[0]);
    }

    /** @param bool $held Whether a placement hold or the destination worker takes the send */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testDiscardingTheOrdinaryCursorAfterHandoffLeavesTheOutcomeWithItsOwner(bool $held): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        if ($held) {
            $unknown = $this->createStub(WorkerPlacement::class);
            $unknown->method('locate')->willReturn(AgentLocation::unknown());
            $this->network->within('b', static fn () => Hilos::$cluster->registerWorkerPlacement($unknown));
        } else {
            $this->network->within('b', fn () => $this->workers->requestStart('healthy'));
            $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
        }
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $this->network->within('b', function () use ($sender, $dispatcher): void {
            Hilos::$sr = new class extends IndexedSendTestRouter {
                protected function additionalDestinations(SignalDTO $signal): array
                {
                    return [new WebSocketDestination('kitchen-tab')];
                }
            };
            $this->master->dispatch();
            $sender->queue('independent', new AgentSignalData(new SignalData()), reportDone: true);
            $state = $dispatcher->signalDispatchState();
            $advance = new ReflectionMethod($dispatcher, 'advanceOrdinarySignal');
            do {
                $advance->invoke($dispatcher, $this->workers, null, null, null, null);
                self::assertNotNull($state->active);
            } while ($state->active->phase !== SignalDispatchPhase::Terminal);
            $dispatcher->discardState();
        });
        self::assertSame([], $sender->frames());
        if ($held) {
            $this->network->within('b', $dispatcher->discard(...));
        } else {
            $message = $this->readAgentMessage();
            $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        }
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1,
            $held ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Done)], $sender->frames());
    }

    /** @param string $phase State of the original hold when the shutdown ceiling is reached */
    #[TestWith(['blocked'])]
    #[TestWith(['released'])]
    #[TestWith(['active'])]
    public function testFinalShutdownAnswersAnUnwrittenPlacementHold(string $phase): void
    {
        $unknown = $this->createStub(WorkerPlacement::class);
        $unknown->method('locate')->willReturn(AgentLocation::unknown());
        $this->network->within('b', static fn () => Hilos::$cluster->registerWorkerPlacement($unknown));
        $this->report(new WorkerAgentMessageDTO('healthy', new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'healthy'), new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('indexed-note'),
            new AgentSignalData(new SignalData(['room' => 'kitchen'])),
        ), 1, true));
        $this->dispatch();
        $holds = $this->master->agentSignalHolds();
        self::assertSame(1, $holds->getParkedCount());
        $id = $holds->getWatermark();
        if ($phase !== 'blocked') {
            $holds->release($id);
        }
        if ($phase === 'active') {
            $dispatcher = SignalDispatcherFixture::owner($this->master);
            $release = new ReflectionMethod($dispatcher, 'createReleasedAgentDispatch')->invoke($dispatcher, $holds->get($id), $this->workers, null);
            $dispatcher->signalDispatchState()->released = $release;
            $holds->begin($id, $release);
        }
        $this->master->handleShutdown();
        new ReflectionProperty(DaemonManager::class, 'shutdownStartTime')->setValue($this->master, microtime(true));
        $this->network->within('b', fn () => new ReflectionMethod(DaemonManager::class, 'initiateShutdown')->invoke($this->master));
        self::assertTrue(SignalDispatcherFixture::owner($this->master)->hasPendingShutdownHolds());
        new ReflectionProperty(DaemonManager::class, 'shutdownDeadline')->setValue($this->master, 0.0);
        self::assertFalse(new ReflectionMethod(DaemonManager::class, 'shouldContinueRunning')->invoke($this->master));
        $warnings = $this->logDuring(fn () => $this->network->within('b', fn () =>
            new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($this->master)));
        self::assertFalse($holds->hasAgentCandidates('healthy:kitchen'));
        self::assertNull($this->client->getSocket());
        self::assertSame('', socket_read($this->workerEnd, 8192));
        $outcome = new DaemonAgentSignalOutcomeDTO('healthy', 'indexed-note', 'healthy:kitchen', 1, DeliveryOutcome::NotDelivered);
        self::assertCount(1, $warnings);
        self::assertStringEndsWith($outcome->describe(), $warnings[0]);
    }

    /** @param bool $insideWorkerSelection Whether the exception reaches the local delivery catch */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAThrowAfterParkingLeavesTheSendingWorkerWaitingForRelease(bool $insideWorkerSelection): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', static fn () => $sender->queue('independent', new AgentSignalData(new SignalData()), reportDone: true));
        if ($insideWorkerSelection) {
            $this->master->afterSignalPark = static fn () => throw new EventLoopException('Worker selection interrupted after parking');
            $this->dispatch();
            $this->master->afterSignalPark = null;
        } else {
            $failure = new RuntimeException('worker delivery interrupted after parking');
            $this->master->afterAgentDelivery = static fn () => throw $failure;
            try {
                $this->dispatch();
                self::fail('The dispatch must propagate the original delivery failure');
            } catch (RuntimeException $caught) {
                self::assertSame($failure, $caught);
            }
        }
        self::assertSame(1, $this->master->agentSignalHolds()->getParkedCount());
        self::assertSame([], $sender->frames());
        $this->master->afterAgentDelivery = null;
        $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(
            LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1, DeliveryOutcome::Done,
        )], $sender->frames());
        self::assertSame(0, $this->master->agentSignalHolds()->getParkedCount());
    }

    /** @param bool $release Whether the notification fails while parking a released hold again */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedHoldNotificationRefusesOnlyTheSignalBeingParked(bool $release): void
    {
        $dispatcher = new ReflectionProperty(DaemonManager::class, 'signalDispatcher')->getValue($this->master);
        $changed = new ReflectionProperty(AgentSignalHolds::class, 'changed')->getValue($this->master->agentSignalHolds());
        $failNextPark = false;
        $holds = new AgentSignalHolds(static function (AgentSignalHold $hold, ?int $next) use ($changed, &$failNextPark): void {
            $changed($hold, $next);
            if ($failNextPark && $hold->isParked() && $hold->getSignal()->signalName->getName() === 'note-45') {
                $failNextPark = false;
                throw new EventLoopException('Could not arm the placement retry timer');
            }
        });
        new ReflectionProperty(SignalDispatcher::class, 'agentSignalHolds')->setValue($dispatcher, $holds);
        if ($release) {
            $this->request(45);
            $first = $holds->getWatermark();
        }
        $this->request(46);
        $neighbor = $holds->getWatermark();
        self::assertSame([], $this->outcomes());

        $failNextPark = true;
        if ($release) {
            $holds->release($first);
            $this->dispatch();
        } else {
            $this->request(45);
        }
        self::assertFalse($failNextPark);
        $refused = new PeerRequestOutcomeDTO(45, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
        self::assertEquals([$refused], $this->outcomes());
        self::assertSame([$neighbor], iterator_to_array($holds->agentCandidates('hosted'), false));
        self::assertSame(1, $holds->getParkedCount());

        $this->report(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        self::assertSame('note-46', $message->signal->signalName->getName());
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertEquals([$refused, new PeerRequestOutcomeDTO(46, DeliveryOutcome::Done)], $this->outcomes());
    }

    /** @param string $entry Admission, repark or the older hold visited before repark */
    #[TestWith(['admission'])]
    #[TestWith(['repark'])]
    #[TestWith(['predecessor'])]
    public function testPlacementAskFailureRetiresOnlyItsOwnPeerSignal(string $entry): void
    {
        $mesh = $this->createMock(PlacementMesh::class);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $attempts = [];
        $mesh->expects(self::exactly(4))->method('request')
            ->with('a', new PeerPlacementRequestDTO('policy', null, 7), self::isInstanceOf(Closure::class))
            ->willReturnCallback(static function (string $node, PeerPlacementRequestDTO $request, Closure $onOutcome) use (&$attempts): void {
                $attempts[] = $onOutcome;
                if (in_array(count($attempts), [2, 3], true)) {
                    throw new EventLoopException('Placement request could not be scheduled');
                }
            });
        $placement = $this->bindPolicyPlacement($mesh, new SnapshotTestLeadership('a', 7));
        $clock = new ReflectionProperty(ClusterPlacement::class, 'tickNow');
        $clock->setValue($placement, 10.0);
        $holds = $this->master->agentSignalHolds();
        if ($entry === 'repark') {
            $this->request(41, 'policy');
            $first = $holds->getWatermark();
        }
        $this->request(42, 'policy');
        $neighbor = $holds->getWatermark();
        if ($entry === 'predecessor') {
            $this->request(41, 'policy');
            $first = $holds->getWatermark();
        }
        self::assertCount(1, $attempts);
        $this->network->within('b', static fn () => $attempts[0](new PeerRequestOutcome(DeliveryOutcome::NotDelivered)));
        self::assertSame(15.0, $placement->onDemandRetryAt('policy'));

        $clock->setValue($placement, 15.0);
        if ($entry !== 'admission') {
            $holds->release($first);
            $this->dispatch();
        } else {
            $this->request(41, 'policy');
        }
        $refused = new PeerRequestOutcomeDTO(41, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
        self::assertEquals([$refused], $this->outcomes());
        self::assertSame([$neighbor], iterator_to_array($holds->agentCandidates('policy'), false));
        self::assertCount(2, $attempts);
        self::assertSame(20.0, $placement->onDemandRetryAt('policy'));

        $clock->setValue($placement, 20.0);
        $this->network->within('b', $this->loop->tick(...));
        $this->dispatch();
        self::assertCount(3, $attempts);
        self::assertSame(25.0, $placement->onDemandRetryAt('policy'));
        $this->dispatch();
        $this->dispatch();
        self::assertCount(3, $attempts);

        $clock->setValue($placement, 25.0);
        $this->network->within('b', $this->loop->tick(...));
        $this->dispatch();
        self::assertCount(4, $attempts);
        $this->network->within('b', static function () use ($attempts, $placement): void {
            $attempts[1](new PeerRequestOutcome(DeliveryOutcome::Expired));
            self::assertNull($placement->onDemandRetryAt('policy'));
            $verdict = PeerPlacementVerdictDTO::placed('policy', null, 'b')->withAuthorityTerm(7);
            $attempts[3](new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict));
            self::assertEquals(AgentLocation::here(), $placement->locate('policy', null));
            PlaceRequestFixture::receive($placement, 'a', new PeerPlaceAgentDTO('policy', null, new PlacementId('a', 7, 1)));
        });
        $this->report(new WorkerAgentStartedDTO('policy', 'policy'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        self::assertSame('note-42', $message->signal->signalName->getName());
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        $this->dispatch();
        self::assertSame([], $this->agentMessages());
        self::assertEquals([$refused, new PeerRequestOutcomeDTO(42, DeliveryOutcome::Done)], $this->outcomes());
        self::assertFalse($holds->hasAgentCandidates('policy'));
    }

    /** @param bool $ordinary Whether a direct placement caller or shared discovery opens the failed ask */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedSendKeepsItsAddressDueAndDiscoveryContinues(bool $ordinary): void
    {
        $asks = [];
        $failure = new EventLoopException('Placement request could not be scheduled');
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('request')->willReturnCallback(static function (string $node, PeerPlacementRequestDTO $request, Closure $answer)
            use (&$asks, $failure): void {
            $asks[$request->agentIndex ?? 'first'][] = $answer;
            if ($request->agentIndex === null && count($asks['first']) === 2) {
                throw $failure;
            }
        });
        $placement = $this->bindPolicyPlacement($mesh);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $this->request(61, 'policy');
        $this->request(62, 'policy', index: 'room');
        $this->network->within('b', static function () use ($asks): void {
            $asks['first'][0](new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            $asks['room'][0](new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        });
        $clock->setValue($placement, 15.0);
        if ($ordinary) {
            try {
                $this->network->within('b', static fn () => $placement->requirePlacement('policy', null));
                self::fail('The direct caller must receive its own send failure');
            } catch (EventLoopException $caught) {
                self::assertSame($failure, $caught);
            }
        } else {
            $this->network->within('b', static fn () => $placement->noteNodeOnline('available', 15.0));
        }
        $this->dispatch();
        self::assertCount(2, $asks['first']);
        self::assertCount(2, $asks['room']);
        self::assertSame(20.0, $placement->onDemandRetryAt('policy'));
        $clock->setValue($placement, 20.0);
        $this->network->within('b', $this->loop->tick(...));
        $this->dispatch();
        self::assertCount(3, $asks['first']);
        self::assertCount(2, $asks['room']);
        $this->network->within('b', static function () use ($asks): void {
            $verdict = PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'no host')->withAuthorityTerm(7);
            $asks['room'][1](new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict));
        });
        $this->dispatch();
        self::assertEquals([new PeerRequestOutcomeDTO(62, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $this->outcomes());
    }

    /** @param ?PlacementState $state Exact verdict before the send throws, or a pause after an unanswered request */
    #[TestWith([PlacementState::Started])]
    #[TestWith([PlacementState::Unplaced])]
    #[TestWith([null])]
    public function testTheOutcomeAcceptedDuringSendKeepsThePeerWait(?PlacementState $state): void
    {
        $mesh = $this->createMock(PlacementMesh::class);
        $mesh->expects(self::once())->method('request')->willReturnCallback(
            static function (string $node, PeerPlacementRequestDTO $ask, Closure $answer) use ($state): void {
                $verdict = match ($state) {
                    PlacementState::Started => PeerPlacementVerdictDTO::placed('policy', null, 'other'),
                    PlacementState::Unplaced => PeerPlacementVerdictDTO::notPlaced('policy', null, $state, 'no host'),
                    default => null,
                };
                $answer($verdict === null ? new PeerRequestOutcome(DeliveryOutcome::NotDelivered)
                    : new PeerRequestOutcome(DeliveryOutcome::Done, reply: $verdict->withAuthorityTerm(7)));
                throw new EventLoopException('Placement send failed after its outcome');
            },
        );
        $placement = $this->bindPolicyPlacement($mesh);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $this->request(63, 'policy');
        $this->dispatch();
        self::assertEquals(match ($state) {
            PlacementState::Started => [new PeerRequestOutcomeDTO(63, DeliveryOutcome::NotDelivered)],
            PlacementState::Unplaced => [new PeerRequestOutcomeDTO(63, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)],
            default => [],
        }, $this->outcomes());
        self::assertSame($state === null ? 15.0 : null, $placement->onDemandRetryAt('policy'));
        self::assertSame($state === null ? 1 : 0, $this->master->agentSignalHolds()->getParkedCount());
    }

    /** @param bool $started Whether an actual worker start takes ownership before the finite refusal runs */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnUnarmedPlacementPauseTerminatesOnlyTheUnclaimedPeerWait(bool $started): void
    {
        $mesh = new FakePlacementMesh(['b' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        $this->request(51, 'policy');
        self::assertCount(1, $mesh->sent);
        $timer = $this->loop->createTimer(static function (): void {});
        $timer->close();
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers')->setValue($dispatcher, ['policy' => $timer]);

        $this->network->within('b', static fn () =>
            $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered)));
        self::assertSame([], $this->outcomes());
        if ($started) {
            $this->network->within('b', static function () use ($placement): void {
                $order = new PlacementId('leader', 7, 1);
                PlaceRequestFixture::receive($placement, 'leader', new PeerPlaceAgentDTO('policy', null, $order));
                $record = new PlacementRecord('policy', null, 'b', PlacementState::Placing, placementId: $order);
                PlacementTopicsFixture::receiveView($placement, 'leader',
                    new PlacementView('leader', ['b' => [new PeerPlacedAgentEntry('policy', null)]],
                    new PlacementSnapshot('leader', 7, 1, [$record])));
            });
            $this->report(new WorkerAgentStartedDTO('policy', 'policy'));
        }
        $this->dispatch();
        if ($started) {
            $message = $this->readAgentMessage();
            self::assertSame('note-51', $message->signal->signalName->getName());
            $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        }
        $expected = $started ? new PeerRequestOutcomeDTO(51, DeliveryOutcome::Done)
            : new PeerRequestOutcomeDTO(51, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
        self::assertEquals([$expected], $this->outcomes());
        self::assertFalse($this->master->agentSignalHolds()->hasAgentCandidates('policy'));
        self::assertSame([], $this->agentMessages());
    }

    /** @param bool $withPeers Whether the failed pause also has an earlier and a later peer */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnUnarmedPausePreservesAnEarlierPlacementRefusal(bool $withPeers): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $this->queuePolicySubscription('first-tab');
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        if ($withPeers) {
            $this->request(73, 'policy', deadline: 140_000);
            // The later peer's envelope precedes the verdict effect, but its hold has not been admitted yet.
            $dispatcher->queueSignalEffect(static function (): Generator { yield; }, null);
            $this->request(74, 'policy', deadline: 140_000, dispatch: false);
        }
        $preceding = $dispatcher->signalDispatchState()->effects;
        self::assertCount(1, $mesh->sent);
        $this->network->within('b', static function () use ($mesh, $placement, $preceding, $dispatcher): void {
            $mesh->answerRequest($mesh->sent[0][1], PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host'));
            $placement->requirePlacement('policy', null);
            foreach ($preceding as $effect) {
                $dispatcher->runSignalPortion($effect, 64);
                self::assertFalse($effect->hasWork());
            }
        });
        self::assertSame($withPeers ? 3 : 1, $this->master->agentSignalHolds()->getParkedCount());
        self::assertCount(2, $mesh->sent);
        $timer = $this->loop->createTimer(static function (): void {});
        $timer->close();
        new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers')->setValue($dispatcher, ['policy' => $timer]);
        $this->network->within('b', static fn () =>
            $mesh->completeRequest($mesh->sent[1][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered)));
        $recover = array_pop($dispatcher->signalDispatchState()->agentDiscoveries);
        $clock->setValue($placement, 15.0);
        $this->workers->signalTimeMs = 105_000;
        $this->network->within('b', static fn () => iterator_to_array($recover()));

        $outcomes = $withPeers ? [new PeerRequestOutcomeDTO(74, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)] : [];
        self::assertEquals($outcomes, $this->outcomes());
        self::assertSame([], $this->master->unreachableTabs);
        self::assertCount(2, $mesh->sent);
        $this->drainReadySignals();
        if ($withPeers) {
            $outcomes[] = new PeerRequestOutcomeDTO(73, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent);
        }
        self::assertEquals($outcomes, $this->outcomes());
        self::assertSame(['first-tab'], $this->master->unreachableTabs);
        self::assertCount(2, $mesh->sent);
        self::assertFalse($this->master->agentSignalHolds()->hasAgentCandidates('policy'));
    }

    public function testRepeatedRegistrationFailuresDuringSettlementLeaveTheOtherAddressDue(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $this->network->within('b', static function (): void {
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName('policy-page'), new WebSocketPageSubscribeSignalDTO('tab', 'policy-page'));
        });
        $this->dispatch();
        $this->request(71, 'policy');
        $this->request(72, 'policy');
        $this->request(73, 'policy', index: 'room');
        self::assertCount(2, $mesh->sent);
        $unknown = new PeerRequestOutcome(DeliveryOutcome::Unknown);
        $this->network->within('b', static fn () => $mesh->completeRequest($mesh->sent[1][1], $unknown));
        $clock->setValue($placement, 11.0);

        $registrations = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$registrations): void {
            ++$registrations;
            throw new RuntimeException('Held signal timer unavailable');
        });
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $binding = new ReflectionProperty(SignalDispatcher::class, 'eventLoop');
        $binding->setValue($dispatcher, $loop);
        try {
            $this->network->within('b', static fn () => $mesh->completeRequest($mesh->sent[0][1], $unknown));
            self::assertSame(1, $registrations);
            $clock->setValue($placement, 15.0);
            $this->network->within('b', $this->loop->tick(...));
            $this->dispatch();
            self::assertSame(2, $registrations);
        } finally {
            $binding->setValue($dispatcher, $this->loop);
            $loop->close();
        }
        $refusals = [new PeerRequestOutcomeDTO(71, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
            new PeerRequestOutcomeDTO(72, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)];
        self::assertEquals($refusals, $this->outcomes());
        self::assertSame(1, $this->master->agentSignalHolds()->getParkedCount());
        self::assertFalse($this->master->agentSignalHolds()->awaitsPeerPlacement('policy'));
        self::assertFalse($this->master->agentSignalHolds()->awaitsPlacement('policy'));
        self::assertSame(['policy-page'], $this->master->unreachable);
        self::assertCount(3, $mesh->sent);
        self::assertEquals(new PeerPlacementRequestDTO('policy', 'room', 7), $mesh->sent[2][1]);
        $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[2][1],
            PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'no host')));
        $this->dispatch();
        $refusals[] = new PeerRequestOutcomeDTO(73, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent);
        self::assertEquals($refusals, $this->outcomes());
        self::assertSame(0, $this->master->agentSignalHolds()->getParkedCount());
    }

    /** @param string $source Entrance that owns the ordinary subscription's next discovery */
    #[TestWith(['outcome'])]
    #[TestWith(['no leader'])]
    #[TestWith(['rebind'])]
    #[TestWith(['already due'])]
    #[TestWith(['direct'])]
    #[TestWith(['persistent'])]
    public function testAnOrdinarySubscriptionRetriesFromItsOriginalPause(string $source): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $authority = new SnapshotTestLeadership($source === 'no leader' ? null : 'leader', 7);
        $placement = $this->bindPolicyPlacement($mesh, $authority);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $attempts = 0;
        $cause = new RuntimeException('Held signal timer unavailable');
        $loop = TimerRegistrationFixture::loop(static function () use (&$attempts, $source, $cause): void {
            if (++$attempts <= ($source === 'persistent' ? 2 : 1)) {
                throw $cause;
            }
        });
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $binding = new ReflectionProperty(SignalDispatcher::class, 'eventLoop');
        try {
            if ($source === 'no leader') {
                $binding->setValue($dispatcher, $loop);
            }
            $this->network->within('b', static function (): void {
                Hilos::$sr->queueSignal(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                    new SignalName('policy-page'), new WebSocketPageSubscribeSignalDTO('tab', 'policy-page'));
            });
            $this->dispatch();
            if ($source !== 'no leader') {
                if ($source !== 'rebind') {
                    $binding->setValue($dispatcher, $loop);
                }
                if ($source === 'direct') {
                    $authority->leader = null;
                    try {
                        $this->network->within('b', static fn () => $placement->requirePlacement('policy', null));
                        self::fail('The direct caller must receive the original registration error');
                    } catch (EventLoopException $error) {
                        self::assertSame($cause, $error->getPrevious());
                    }
                } else {
                    $this->network->within('b', static fn () =>
                        $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown)));
                }
                if ($source === 'rebind') {
                    $this->network->within('b', function () use ($dispatcher, $loop): void {
                        $agents = new ReflectionProperty(DaemonManager::class, 'agentManagerDaemon')->getValue($this->master);
                        $dispatcher->attachEventLoop($loop, $this->workers, $agents, null);
                    });
                }
                if ($source === 'already due') {
                    $clock->setValue($placement, 15.0);
                }
                $this->dispatch();
            }
            if ($source === 'persistent') {
                self::assertSame(2, $attempts);
                self::assertSame(['policy-page'], $this->master->unreachable);
                self::assertSame(0, $this->master->agentSignalHolds()->getParkedCount());
                self::assertCount(1, $mesh->sent);
                return;
            }
            $authority->leader = 'leader';
            if ($source !== 'already due') {
                self::assertSame(2, $attempts);
                $timers = new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers')->getValue($dispatcher);
                self::assertSame(15.0, $timers['policy']->getDeadline());
                $clock->setValue($placement, 15.0);
                $this->network->within('b', $loop->tick(...));
                $this->dispatch();
            }
            self::assertCount($source === 'no leader' ? 1 : 2, $mesh->sent);
            $ask = $mesh->sent[array_key_last($mesh->sent)][1];
            $this->network->within('b', static fn () => $mesh->answerRequest($ask,
                PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
            $this->dispatch();
            self::assertSame(['policy-page'], $this->master->unreachable);
            self::assertSame(0, $this->master->agentSignalHolds()->getParkedCount());
        } finally {
            $binding->setValue($dispatcher, $this->loop);
            $loop->close();
        }
    }

    public function testALatePeerWaitGetsItsOwnFailureWalkForTheSameUnarmedPause(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $this->request(74, 'policy');
        $attempts = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$attempts): void {
            ++$attempts;
            throw new RuntimeException('Held signal timer unavailable');
        });
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $binding = new ReflectionProperty(SignalDispatcher::class, 'eventLoop');
        $binding->setValue($dispatcher, $loop);
        try {
            $this->network->within('b', static fn () =>
                $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown)));
            $this->request(75, 'policy', dispatch: false);
            self::assertSame(2, $attempts);
            self::assertSame([], $this->outcomes());
            $this->dispatch();
            self::assertEquals([new PeerRequestOutcomeDTO(74, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
                new PeerRequestOutcomeDTO(75, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)], $this->outcomes());
            self::assertSame(0, $this->master->agentSignalHolds()->getParkedCount());
            self::assertSame(2, $attempts);
        } finally {
            $binding->setValue($dispatcher, $this->loop);
            $loop->close();
        }
    }

    /** @param bool $leaderKnown Whether consensus can address the new leader as soon as its query arrives */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testRecognizedLeadershipTakesThePeerWaitBeforeTheFailedTimerWalk(bool $leaderKnown): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $authority = new SnapshotTestLeadership('leader', 7);
        $placement = $this->bindPolicyPlacement($mesh, $authority);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $this->request(77, 'policy');
        $attempts = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$attempts): void {
            if (++$attempts === 1) {
                throw new RuntimeException('Held signal timer unavailable');
            }
        });
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $binding = new ReflectionProperty(SignalDispatcher::class, 'eventLoop');
        $binding->setValue($dispatcher, $loop);
        try {
            $this->network->within('b', static function () use ($mesh, $authority, $placement, $leaderKnown): void {
                $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
                $old = $placement->onDemandPause('policy');
                $authority->leader = $leaderKnown ? 'next' : null;
                $authority->currentTerm = 8;
                PlacementTopicsFixture::recognize($placement, 'next', 8);
                self::assertNotNull($old);
                self::assertSame($old, $placement->onDemandPause('policy'));
            });
            $this->dispatch();
            self::assertSame([], $this->outcomes());
            if (!$leaderKnown) {
                self::assertCount(1, $mesh->sent);
                self::assertSame(2, $attempts);
                $authority->leader = 'next';
                $clock->setValue($placement, 15.0);
                $this->network->within('b', $loop->tick(...));
                $this->dispatch();
            }
            self::assertCount(2, $mesh->sent);
            self::assertEquals(['next', new PeerPlacementRequestDTO('policy', null, 8)], $mesh->sent[1]);
            $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[1][1],
                PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
            $this->dispatch();
            self::assertEquals([new PeerRequestOutcomeDTO(77, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $this->outcomes());
            self::assertFalse($this->master->agentSignalHolds()->hasAgentCandidates('policy'));
        } finally {
            $binding->setValue($dispatcher, $this->loop);
            $loop->close();
        }
    }

    public function testAnAddressedFactSupersedesOnlyItsOwnFailedRegistration(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $this->request(80, 'policy');
        $this->request(81, 'policy', index: 'room');
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $binding = new ReflectionProperty(SignalDispatcher::class, 'eventLoop');
        $loop = TimerRegistrationFixture::loop(static function (): void {
            throw new RuntimeException('Held signal timer unavailable');
        });
        $binding->setValue($dispatcher, $loop);
        try {
            $this->network->within('b', static function () use ($mesh, $dispatcher): void {
                $unknown = new PeerRequestOutcome(DeliveryOutcome::Unknown);
                $mesh->completeRequest($mesh->sent[0][1], $unknown);
                $mesh->completeRequest($mesh->sent[1][1], $unknown);
                $dispatcher->notePlacementFact('policy');
            });
            $this->drainReadySignals();
            $room = new PeerRequestOutcomeDTO(81, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
            self::assertEquals([$room], $this->outcomes());
            self::assertCount(3, $mesh->sent);
            self::assertEquals(['leader', new PeerPlacementRequestDTO('policy', null, 7)], $mesh->sent[2]);
            $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[2][1],
                PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
            $this->drainReadySignals();
            self::assertEquals([$room, new PeerRequestOutcomeDTO(80, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $this->outcomes());
        } finally {
            $binding->setValue($dispatcher, $this->loop);
            $loop->close();
        }
    }

    public function testANewLeaderTakesTheRemainingOrdinaryWaitsBetweenRefusalPortions(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $authority = new SnapshotTestLeadership('leader', 7);
        $placement = $this->bindPolicyPlacement($mesh, $authority);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $holds = $this->master->agentSignalHolds();
        $original = [];
        for ($tab = 1; $tab <= 32; ++$tab) {
            $this->queuePolicySubscription("tab-{$tab}");
            $original[] = $holds->getWatermark();
        }
        $this->request(78, 'policy', index: 'room');
        $loop = TimerRegistrationFixture::loop(static function (): void {
            throw new RuntimeException('Held signal timer unavailable');
        });
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $binding = new ReflectionProperty(SignalDispatcher::class, 'eventLoop');
        $binding->setValue($dispatcher, $loop);
        try {
            $this->network->within('b', static fn () => $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown)));
            for ($turn = 0; $turn < 16 && $this->master->unreachable === []; ++$turn) {
                $this->dispatch();
            }
            $settled = count($this->master->unreachable);
            self::assertGreaterThan(0, $settled);
            self::assertLessThan(count($original), $settled);
            $remaining = array_slice($original, $settled);
            self::assertSame($remaining, iterator_to_array($holds->agentCandidates('policy'), false));
            $this->network->within('b', static function () use ($authority, $placement): void {
                $authority->leader = 'next';
                $authority->currentTerm = 8;
                PlacementTopicsFixture::recognize($placement, 'next', 8);
            });
            $this->drainReadySignals();
            self::assertSame($remaining, iterator_to_array($holds->agentCandidates('policy'), false));
            self::assertCount(4, $mesh->sent);
            self::assertEquals(['next', new PeerPlacementRequestDTO('policy', null, 8)], $mesh->sent[2]);
            self::assertEquals(['next', new PeerPlacementRequestDTO('policy', 'room', 8)], $mesh->sent[3]);
            $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[3][1],
                PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'room unavailable')));
            $this->dispatch();
            self::assertEquals([new PeerRequestOutcomeDTO(78, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $this->outcomes());
            self::assertSame($remaining, iterator_to_array($holds->agentCandidates('policy'), false));
            $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[2][1],
                PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
            $this->drainReadySignals();
            self::assertSame(array_fill(0, count($original), 'policy-page'), $this->master->unreachable);
            self::assertSame(0, $holds->getParkedCount());
        } finally {
            $binding->setValue($dispatcher, $this->loop);
            $loop->close();
        }
    }

    /**
     * @param bool $keepOrdinary Whether one of the original callers is still waiting
     * @param bool $due Whether the pause elapses while the old walk is suspended
     * @param bool $neighborAsk Whether another POLICY address asks while the due pause still has a peer to settle
     * @param bool $closeAfterNeighborAsk Whether one of two remaining tabs closes after that other ask
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([true, true, true])]
    #[TestWith([true, true, true, true])]
    public function testTheFailedTimerWalkMustStillOwnAnOrdinaryWaitToRetry(
        bool $keepOrdinary, bool $due, bool $neighborAsk = false, bool $closeAfterNeighborAsk = false,
    ): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $holds = $this->master->agentSignalHolds();
        if ($keepOrdinary && $due) {
            $this->network->within('b', fn () => $this->network->server('b')->attachEventLoop($this->loop));
            $this->request(89, 'node_replica', deadline: 140_000);
        }
        $original = [];
        for ($tab = 1; $tab <= 8; ++$tab) {
            $this->queuePolicySubscription("tab-{$tab}");
            $original[] = $holds->getWatermark();
        }
        $attempts = [];
        $loop = TimerRegistrationFixture::loop(static function () use ($holds, &$attempts): void {
            $attempts[] = iterator_to_array($holds->agentCandidates('policy'), false);
            if (count($attempts) <= 2) {
                throw new RuntimeException('Held signal timer unavailable');
            }
        });
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $binding = new ReflectionProperty(SignalDispatcher::class, 'eventLoop');
        $binding->setValue($dispatcher, $loop);
        try {
            $this->network->within('b', static fn () => $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown)));
            $this->dispatch();
            self::assertNotNull($dispatcher->signalDispatchState()->agentProbe);
            self::assertSame([$original], $attempts);
            $this->request(79, 'policy', deadline: 140_000, dispatch: false);
            $late = $holds->getWatermark();
            $both = [...$original, $late];
            self::assertSame([$original, $both], $attempts);
            if ($due && !$closeAfterNeighborAsk) {
                $clock->setValue($placement, 15.0);
            }
            $firstClosingTab = $closeAfterNeighborAsk ? 3 : ($keepOrdinary ? 2 : 1);
            for ($tab = $firstClosingTab; $tab <= 8; ++$tab) {
                iterator_to_array($holds->cancelConnection("tab-{$tab}"));
            }
            if ($neighborAsk) {
                if ($closeAfterNeighborAsk) {
                    self::assertSame([$original[0], $original[1], $late], iterator_to_array($holds->agentCandidates('policy'), false));
                    self::assertSame($late, $holds->getWatermark());
                    $clock->setValue($placement, 15.0);
                }
                $this->workers->signalTimeMs = 105_000;
                $this->request(90, 'policy', deadline: 140_000, dispatch: false, index: 'room');
                self::assertCount(2, $mesh->sent);
                self::assertEquals(['leader', new PeerPlacementRequestDTO('policy', 'room', 7)], $mesh->sent[1]);
                self::assertSame([], $this->outcomes());
                if ($closeAfterNeighborAsk) {
                    self::assertGreaterThan($late, $holds->getWatermark());
                    iterator_to_array($holds->cancelConnection('tab-2'));
                }
            }
            $this->drainReadySignals();
            $reason = $keepOrdinary && !$due ? DeliveryRefusalReason::NoAgent : DeliveryRefusalReason::HandlerFailed;
            $expected = [new PeerRequestOutcomeDTO(79, DeliveryOutcome::Refused, $reason)];
            self::assertEquals($keepOrdinary && !$due ? [] : $expected, $this->outcomes());
            if ($keepOrdinary) {
                if ($due) {
                    self::assertSame([$original, $both], $attempts);
                } else {
                    self::assertSame([$original, $both, [$original[0], $late]], $attempts);
                }
                $clock->setValue($placement, 15.0);
                $this->network->within('b', $loop->tick(...));
                $this->dispatch();
                $retry = $neighborAsk ? 2 : 1;
                self::assertCount($retry + 1, $mesh->sent);
                self::assertEquals(['leader', new PeerPlacementRequestDTO('policy', null, 7)], $mesh->sent[$retry]);
                $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[$retry][1],
                    PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
                $this->dispatch();
                self::assertSame(['policy-page'], $this->master->unreachable);
            } else {
                self::assertSame([$original, $both], $attempts);
                self::assertCount(1, $mesh->sent);
                self::assertSame([], $this->master->unreachable);
            }
            self::assertEquals($expected, $this->outcomes());
            if ($neighborAsk) {
                $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[1][1],
                    PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'room unavailable')));
                $this->dispatch();
                $expected[] = new PeerRequestOutcomeDTO(90, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent);
                self::assertEquals($expected, $this->outcomes());
            }
            if ($keepOrdinary && $due) {
                self::assertSame(1, $holds->getParkedCount());
                $this->report(new WorkerAgentStartedDTO('node_replica', 'node_replica'));
                $this->dispatch();
                $message = $this->readAgentMessage();
                self::assertSame('note-89', $message->signal->signalName->getName());
                $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
                $expected[] = new PeerRequestOutcomeDTO(89, DeliveryOutcome::Done);
                self::assertEquals($expected, $this->outcomes());
            }
            self::assertSame(0, $holds->getParkedCount());
        } finally {
            $binding->setValue($dispatcher, $this->loop);
            $loop->close();
        }
    }

    public function testTheOrdinaryRetrySurvivesWithdrawalOfTheLatePeer(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $this->network->within('b', fn () => $this->network->server('b')->attachEventLoop($this->loop));
        $this->queuePolicySubscription('tab');
        $loop = TimerRegistrationFixture::loop(static function (): void {
            throw new RuntimeException('Held signal timer unavailable');
        });
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $binding = new ReflectionProperty(SignalDispatcher::class, 'eventLoop');
        $binding->setValue($dispatcher, $loop);
        try {
            $this->network->within('b', static fn () => $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown)));
            $this->request(79, 'policy', deadline: 101_000, dispatch: false);
            $clock->setValue($placement, 15.0);
            $this->request(90, 'policy', deadline: 140_000, dispatch: false, index: 'room');
            self::assertEquals(['leader', new PeerPlacementRequestDTO('policy', 'room', 7)], $mesh->sent[1]);

            $this->workers->signalTimeMs = 101_000;
            $this->peerSignalTimer()->armAt(0.0);
            $this->network->within('b', $this->loop->tick(...));
            $expired = new PeerRequestOutcomeDTO(79, DeliveryOutcome::Expired);
            self::assertEquals([$expired], $this->outcomes());
            $this->drainReadySignals();
            self::assertCount(3, $mesh->sent);
            self::assertEquals(['leader', new PeerPlacementRequestDTO('policy', null, 7)], $mesh->sent[2]);
            $this->network->within('b', static function () use ($mesh): void {
                $mesh->answerRequest($mesh->sent[2][1], PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host'));
                $mesh->answerRequest($mesh->sent[1][1],
                    PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'room unavailable'));
            });
            $this->drainReadySignals();
            self::assertSame(['policy-page'], $this->master->unreachable);
            $room = new PeerRequestOutcomeDTO(90, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent);
            self::assertEquals([$expired, $room], $this->outcomes());
            self::assertSame(0, $this->master->agentSignalHolds()->getParkedCount());
        } finally {
            $binding->setValue($dispatcher, $this->loop);
            $loop->close();
        }
    }

    public function testAFailedRegistrationWalkCannotRefuseAReplacementPauseAtTheSameDeadline(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $this->request(76, 'policy');
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $binding = new ReflectionProperty(SignalDispatcher::class, 'eventLoop');
        $loop = TimerRegistrationFixture::loop(static function (): void {
            throw new RuntimeException('Held signal timer unavailable');
        });
        $binding->setValue($dispatcher, $loop);
        try {
            $unknown = new PeerRequestOutcome(DeliveryOutcome::Unknown);
            $this->network->within('b', static fn () => $mesh->completeRequest($mesh->sent[0][1], $unknown));
            $state = $dispatcher->signalDispatchState();
            $key = array_key_last($state->agentDiscoveries);
            $old = $state->agentDiscoveries[$key]();
            unset($state->agentDiscoveries[$key]);
            $oldPause = $placement->onDemandPause('policy');
            $this->network->within('b', static function () use ($placement, $mesh, $unknown): void {
                $placement->invalidateOnDemandAsk('policy');
                $placement->requirePlacement('policy', null);
                $mesh->completeRequest($mesh->sent[1][1], $unknown);
            });
            self::assertNotSame($oldPause, $placement->onDemandPause('policy'));
            self::assertSame($oldPause->at, $placement->onDemandRetryAt('policy'));
            $this->network->within('b', static fn () => iterator_to_array($old));
            self::assertSame([], $this->outcomes());
            self::assertSame(1, $this->master->agentSignalHolds()->getParkedCount());
            $this->dispatch();
            self::assertEquals([new PeerRequestOutcomeDTO(76, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)], $this->outcomes());
        } finally {
            $binding->setValue($dispatcher, $this->loop);
            $loop->close();
        }
    }

    public function testALateAdmissionKeepsTheTimerItRegisteredAfterAnEarlierFailure(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $this->request(74, 'policy');
        $timer = $this->loop->createTimer(static function (): void {});
        $timer->close();
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers')->setValue($dispatcher, ['policy' => $timer]);
        $this->network->within('b', static fn () =>
            $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered)));
        $this->request(75, 'policy', dispatch: false);
        $this->dispatch();
        self::assertSame(2, $this->master->agentSignalHolds()->getParkedCount());
        self::assertSame([], $this->outcomes());

        $clock->setValue($placement, 15.0);
        $this->network->within('b', $this->loop->tick(...));
        $this->dispatch();
        self::assertCount(2, $mesh->sent);
        $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[1][1],
            PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
        $this->dispatch();
        self::assertEquals([new PeerRequestOutcomeDTO(74, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent),
            new PeerRequestOutcomeDTO(75, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $this->outcomes());
    }

    /**
     * @param string $afterRelease What happens before the tab's queued retry can ask for placement
     * @param bool $neighborAsk Whether another address consumes the pause before discovery starts
     */
    #[TestWith(['waiting'])]
    #[TestWith(['closed'])]
    #[TestWith(['verdict queued'])]
    #[TestWith(['waiting', true])]
    #[TestWith(['verdict queued', true])]
    #[TestWith(['closed', true])]
    public function testASubscriptionAdmittedDuringTheDuePeerPauseGetsItsOwnRetry(string $afterRelease, bool $neighborAsk = false): void
    {
        [$mesh, $placement, $dispatcher, $holds, $refused] = $this->releasePeerPauseWithWaitingTab();
        $policyAsk = ['leader', new PeerPlacementRequestDTO('policy', null, 7)];
        $expected = [$policyAsk];
        if ($neighborAsk) {
            $this->network->within('b', static fn () => $placement->requirePlacement('policy', 'room'));
            $expected[] = ['leader', new PeerPlacementRequestDTO('policy', 'room', 7)];
            self::assertEquals($expected, $mesh->sent);
            self::assertNull($placement->onDemandPause('policy'));
        }
        $retryIndex = count($expected);
        if ($afterRelease !== 'closed') {
            $expected[] = $policyAsk;
        }
        $verdict = PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host');
        if ($afterRelease === 'closed' && !$neighborAsk) {
            iterator_to_array($holds->cancelConnection('late-tab'));
        } elseif ($afterRelease !== 'waiting') {
            // The tab is selected in one portion. Its verdict or cancellation arrives before the ask step.
            $retry = array_pop($dispatcher->signalDispatchState()->agentDiscoveries);
            $this->network->within('b', static function () use ($placement, $mesh, $verdict, $retry, $retryIndex, $afterRelease, $holds): void {
                $probe = $retry();
                $probe->rewind();
                $probe->next();
                if ($afterRelease === 'closed') {
                    iterator_to_array($holds->cancelConnection('late-tab'));
                } else {
                    $placement->requirePlacement('policy', null);
                    $mesh->answerRequest($mesh->sent[$retryIndex][1], $verdict);
                }
                while ($probe->valid()) {
                    $probe->next();
                }
            });
            self::assertEquals($expected, $mesh->sent);
            self::assertSame([], $this->master->unreachable);
        }
        $this->drainReadySignals();
        if ($afterRelease === 'waiting') {
            self::assertEquals($expected, $mesh->sent);
            $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[$retryIndex][1], $verdict));
            $this->drainReadySignals();
        }
        self::assertEquals($expected, $mesh->sent);
        self::assertSame($afterRelease === 'closed' ? [] : ['policy-page'], $this->master->unreachable);
        self::assertEquals([$refused], $this->outcomes());
        self::assertSame(0, $holds->getParkedCount());
    }

    /**
     * @param bool $beforePredecessors Whether the first verdict arrives before the second subscription starts its predecessor walk
     * @param bool $bothAccepted Whether the second request answers before dispatch consumes the first verdict
     */
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testEachSubscriptionKeepsItsAcceptedPlacementRefusal(bool $beforePredecessors, bool $bothAccepted): void
    {
        [$mesh, $placement, $dispatcher, $holds, $refused] = $this->releasePeerPauseWithWaitingTab();
        $this->network->within('b', static fn () => $placement->requirePlacement('policy', 'room'));
        $this->drainReadySignals();
        $ask = ['leader', new PeerPlacementRequestDTO('policy', null, 7)];
        $expected = [$ask, ['leader', new PeerPlacementRequestDTO('policy', 'room', 7)], $ask];
        self::assertEquals($expected, $mesh->sent);
        $verdict = PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host');
        $this->network->within('b', function () use ($beforePredecessors, $mesh, $dispatcher, $verdict, $holds): void {
            $answer = static fn () => $mesh->answerRequest($mesh->sent[2][1], $verdict);
            if ($beforePredecessors) {
                $answer();
            }
            $this->master->beforeAgentDelivery = static function () use ($beforePredecessors, $mesh, $answer): void {
                self::assertCount(3, $mesh->sent, 'The covered predecessor does not need another ask');
                if (!$beforePredecessors) {
                    $answer();
                }
            };
            $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName('policy-page'), new WebSocketPageSubscribeSignalDTO('second-tab', 'policy-page'));
            $delivery = $dispatcher->createSignalDispatch($signal, false, $this->workers, null, null, null, null);
            $dispatcher->runSignalPortion($delivery, 64);
            $this->master->beforeAgentDelivery = null;
            self::assertSame(2, $holds->getParkedCount());
        });
        $expected[] = $ask;
        self::assertEquals($expected, $mesh->sent);
        self::assertSame([], $this->master->unreachableTabs);
        if ($bothAccepted) {
            $this->network->within('b', static function () use ($mesh, $verdict, $dispatcher): void {
                $effects = $dispatcher->signalDispatchState()->effects;
                $mesh->answerRequest($mesh->sent[3][1], $verdict);
                foreach ($effects as $effect) {
                    $dispatcher->runSignalPortion($effect, 64);
                    self::assertFalse($effect->hasWork());
                }
            });
            self::assertSame(['late-tab'], $this->master->unreachableTabs);
            self::assertSame(1, $holds->getParkedCount());
        }
        $this->drainReadySignals();
        if (!$bothAccepted) {
            self::assertSame(['late-tab'], $this->master->unreachableTabs);
            self::assertSame(1, $holds->getParkedCount());
            $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[3][1], $verdict));
            $this->drainReadySignals();
        }
        self::assertSame(['late-tab', 'second-tab'], $this->master->unreachableTabs);
        self::assertSame(0, $holds->getParkedCount());
        self::assertEquals($expected, $mesh->sent);
        self::assertEquals([$refused], $this->outcomes());
    }

    public function testAReleasedSubscriptionReparksUnderItsAcceptedPlacementRefusal(): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 10.0);
        $this->queuePolicySubscription('first-tab');
        $holds = $this->master->agentSignalHolds();
        $firstId = $holds->getWatermark();
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $this->network->within('b', static function () use ($mesh, $dispatcher): void {
            $mesh->answerRequest($mesh->sent[0][1], PeerPlacementVerdictDTO::placed('policy', null, 'other'));
            $discover = array_pop($dispatcher->signalDispatchState()->agentDiscoveries);
            iterator_to_array($discover());
        });
        self::assertSame($firstId, $holds->firstReleasedId());

        $verdict = PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host');
        $this->network->within('b', static fn () =>
            PlacementTopicsFixture::receiveView($placement, 'leader', new PlacementView('leader', [], new PlacementSnapshot('leader', 7, 1, []))));
        $resumeEffects = false;
        $this->master->beforeAgentDelivery = function () use ($placement, $mesh, $verdict, $holds, $firstId, &$resumeEffects): void {
            $this->master->beforeAgentDelivery = null;
            self::assertSame($firstId, $holds->get($firstId)->dispatch->heldId);
            $placement->requirePlacement('policy', null);
            self::assertCount(2, $mesh->sent);
            // The release is already running. A separate earlier effect keeps its refusal waiting.
            SignalDispatcherFixture::queue($this->master, static function () use (&$resumeEffects): Generator {
                while (!$resumeEffects) {
                    yield;
                }
            });
            $mesh->answerRequest($mesh->sent[1][1], $verdict);
        };
        $this->dispatch();
        self::assertTrue($holds->get($firstId)->isParked());
        self::assertSame($firstId, $holds->getWatermark());
        self::assertSame([], $this->master->unreachableTabs);
        self::assertCount(2, $mesh->sent);
        $this->network->within('b', function () use ($dispatcher): void {
            $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName('policy-page'), new WebSocketPageSubscribeSignalDTO('second-tab', 'policy-page'));
            $delivery = $dispatcher->createSignalDispatch($signal, false, $this->workers, null, null, null, null);
            $dispatcher->runSignalPortion($delivery, 64);
        });
        self::assertGreaterThan($firstId, $holds->getWatermark());
        self::assertCount(3, $mesh->sent);
        self::assertEquals(['leader', new PeerPlacementRequestDTO('policy', null, 7)], $mesh->sent[2]);
        self::assertSame([], $this->master->unreachableTabs);
        $resumeEffects = true;
        $this->drainReadySignals();
        self::assertSame(['first-tab'], $this->master->unreachableTabs);
        $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[2][1], $verdict));
        $this->drainReadySignals();
        self::assertSame(['first-tab', 'second-tab'], $this->master->unreachableTabs);
        self::assertCount(3, $mesh->sent);
        self::assertFalse($holds->hasAgentCandidates('policy'));
    }

    /** @param bool $hasSuccessor Whether consensus already knows the new leader when the late refusal arrives */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testALateRefusalFromTheReleasedLeaderHandsOffTheWaitingSignal(bool $hasSuccessor): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $leadership = new SnapshotTestLeadership('leader', 7);
        $placement = $this->bindPolicyPlacement($mesh, $leadership);
        $this->network->within('b', static fn () => PlacementTopicsFixture::recognize($placement, 'leader', 7));
        $mesh->sent = [];
        $this->request(52, 'policy');
        self::assertCount(1, $mesh->sent);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $this->network->within('b', static function () use ($placement, $leadership, $hasSuccessor, $mesh): void {
            $leadership->leader = $hasSuccessor ? 'next' : null;
            $leadership->currentTerm = 8;
            $placement->onPlacementRelease('leader', 10.0);
            $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader));
        });
        $this->dispatch();
        self::assertSame([], $this->outcomes());
        if (!$hasSuccessor) {
            self::assertCount(1, $mesh->sent);
            self::assertSame(15.0, $placement->onDemandRetryAt('policy'));
            $leadership->leader = 'next';
            $clock->setValue($placement, 15.0);
            $this->network->within('b', $this->loop->tick(...));
            $this->dispatch();
        }
        self::assertCount(2, $mesh->sent);
        self::assertEquals(['next', new PeerPlacementRequestDTO('policy', null, 8)], $mesh->sent[1]);
        $this->network->within('b', static fn () =>
            $mesh->answerRequest($mesh->sent[1][1], PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
        $this->dispatch();
        self::assertEquals([new PeerRequestOutcomeDTO(52, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $this->outcomes());
    }

    /** @param bool $otherAddress Whether an unrelated placement request consumes the original pause */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheDueWalkIncludesAPeerAdmittedAfterWorkerProgress(bool $otherAddress): void
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $this->network->within('b', static function (): void {
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName('policy-page'), new WebSocketPageSubscribeSignalDTO('tab', 'policy-page'));
        });
        $this->dispatch();
        $holds = $this->master->agentSignalHolds();
        self::assertSame(1, $holds->getParkedCount());
        self::assertCount(1, $mesh->sent);
        $this->network->within('b', function () use ($mesh): void {
            $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::Unknown));
            $workerWake = new ReflectionProperty(WorkerServer::class, 'agentHoldWake')->getValue($this->workers);
            $workerWake('policy');
        });
        $this->request(53, 'policy', dispatch: false);
        self::assertSame(2, $holds->getParkedCount());
        self::assertSame(15.0, $placement->onDemandRetryAt('policy'));
        $clock->setValue($placement, 15.0);
        if ($otherAddress) {
            $this->network->within('b', static fn () => $placement->requirePlacement('neighbor', null));
            self::assertNull($placement->onDemandRetryAt('policy'));
        }
        iterator_to_array($holds->cancelConnection('tab'));
        self::assertSame(1, $holds->getParkedCount());
        $this->network->within('b', $this->loop->tick(...));
        $this->dispatch();
        self::assertCount($otherAddress ? 3 : 2, $mesh->sent);
        [$node, $ask] = $mesh->sent[array_key_last($mesh->sent)];
        self::assertEquals(['leader', new PeerPlacementRequestDTO('policy', null, 7)], [$node, $ask]);
        $this->network->within('b', static fn () =>
            $mesh->answerRequest($ask, PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
        $this->dispatch();
        self::assertEquals([new PeerRequestOutcomeDTO(53, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $this->outcomes());
        self::assertFalse($holds->hasAgentCandidates('policy'));
    }

    /**
     * @param ?bool $reported True after a report, false after a leadership change, null before handoff
     * @param int $failures Number of native retry registrations to decline
     * @param bool $loopFailure Whether the failing send uses the event-loop exception family
     */
    #[TestWith([true, 0])]
    #[TestWith([false, 0])]
    #[TestWith([null, 0])]
    #[TestWith([null, 1])]
    #[TestWith([null, 0, false])]
    #[TestWith([null, 1, false])]
    public function testTheIncomingPlacementAskOnlyPublishesAnAlreadyPreparedVerdict(?bool $reported, int $failures, bool $loopFailure = true): void
    {
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('onlineNodeIds')->willReturn(['c']);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $orders = [];
        $mesh->method('request')->willReturnCallback(static function (string $node, PeerPlaceAgentDTO $frame) use (
            &$placement, &$orders, $reported, $loopFailure,
        ): void {
            $orders[] = $frame;
            if ($reported === null) {
                if ($loopFailure) {
                    throw new EventLoopException('Could not enqueue the placement order');
                }
                throw new RuntimeException('Placement link unavailable');
            }
            if ($reported) {
                $placement->onAgentStatus($node, PeerAgentStatusDTO::failed('policy', null, 'worker unavailable',
                    placementId: $frame->placementId, authorityTerm: 7));
            } else {
                $placement->onLostLeadership();
            }
            throw new RuntimeException('Placement send interrupted after handoff');
        });
        $placement = $this->bindPolicyPlacement($mesh, new SnapshotTestLeadership('b', 7));
        $this->network->within('b', static function () use ($placement): void {
            PlacementTopicsFixture::forPlacement($placement);
            $placement->onBecameLeader(10.0, 7);

            FakePlacementMesh::hosted($placement, 'c', new HostedAgentsPicture([], null));
            $placement->tick(11.0);
        });
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($this->network->server('b'), $placement);
        $attempts = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$attempts, $failures): void {
            if (++$attempts <= $failures) {
                throw new RuntimeException('Placement retry timer unavailable');
            }
        });
        new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $loop);
        try {
            $received = [];
            $this->network->within('a', function () use (&$received): void {
                $this->network->server('a')->request('b', new PeerPlacementRequestDTO('policy', null, 7),
                    static function (PeerRequestOutcome $outcome) use (&$received): void {
                        $received[] = $outcome;
                    });
            });
            $verdict = PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Failed, 'worker unavailable')->withAuthorityTerm(7);
            $outcome = $reported ? new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $verdict)
                : new PeerRequestOutcomeDTO(1, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
            self::assertEquals([$outcome], $this->outcomes());
            self::assertEquals([new PeerRequestOutcome($outcome->outcome, $outcome->reason, $outcome->reply)], $received);
            self::assertCount(1, $orders);
            if ($reported === null) {
                self::assertSame($failures + 1, $attempts);
            }
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    /**
     * @param bool $local Whether the accepted order fails at the leader's own worker
     * @param int $failures Number of registrations refused at the Failed status
     */
    #[TestWith([false, 2])]
    #[TestWith([true, 2])]
    #[TestWith([false, 3])]
    public function testAnAsynchronousFailedOrderAnswersItsOwnPeerRequestDuringRetryFailure(bool $local, int $failures): void
    {
        $host = $local ? 'b' : 'a';
        $mesh = new FakePlacementMesh([$host => ['slots=10']], ['a'], [$host]);
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = true;
        $placement = new ClusterPlacement('b', $mesh, $executor);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        PlacementTopicsFixture::forPlacement($placement);
        $placement->onBecameLeader(10.0, 7);
        $placement->attachEventLoop($this->loop);
        if (!$local) {
            FakePlacementMesh::hosted($placement, 'a', new HostedAgentsPicture([], null));
        }
        $this->network->within('b', $placement->dispatchReady(...));
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($this->network->server('b'), $placement);
        $received = [];
        foreach (['first', 'second'] as $index) {
            $this->network->within('a', function () use ($index, &$received): void {
                $this->network->server('a')->request('b', new PeerPlacementRequestDTO('policy', $index, 7),
                    static function (PeerRequestOutcome $outcome) use (&$received): void {
                        $received[] = $outcome;
                    });
            });
        }
        self::assertSame([], $this->outcomes());
        $first = $placement->registry()->get('policy:first')->placementId;
        $second = $placement->registry()->get('policy:second')->placementId;
        $attempts = 0;
        $loop = TimerRegistrationFixture::loop(static function () use (&$attempts, $failures): void {
            if (++$attempts <= $failures) {
                throw new RuntimeException('Placement timer unavailable');
            }
        });
        new ReflectionProperty($placement, 'eventLoop')->setValue($placement, $loop);
        try {
            if ($local) {
                $this->network->within('b', static function () use ($placement, $first, $second, $executor): void {
                    $placement->noteAgentStartFailed('policy', 'first', 'no worker', placementId: $first);
                    $executor->seatedWorkerId = 1;
                    $placement->noteAgentStarted('policy', 'second', placementId: $second);
                });
            } else {
                $this->network->within('b', static function () use ($placement, $first, $second): void {
                    $topics = PlacementTopicsFixture::forPlacement($placement);
                    $topics->change('a', new HostedAgentsChange(new HostedAgentFailure(
                        new HostedAgentFailureKey('policy', 'first', $first), 'no worker', 7, false,
                    )));
                    $topics->change('a', new HostedAgentsChange(new PeerPlacedAgentEntry('policy', 'second', $second, PlacementState::Started)));
                    $placement->dispatchReady();
                });
            }
            $failed = PeerPlacementVerdictDTO::notPlaced('policy', 'first', PlacementState::Failed, 'no worker')->withAuthorityTerm(7);
            $started = PeerPlacementVerdictDTO::placed('policy', 'second', $host)->withAuthorityTerm(7);
            self::assertEquals([new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $failed),
                new PeerRequestOutcomeDTO(2, DeliveryOutcome::Done, reply: $started)], $this->outcomes());
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done, reply: $failed),
                new PeerRequestOutcome(DeliveryOutcome::Done, reply: $started)], $received);
            self::assertSame(3, $attempts);
            $timer = new ReflectionProperty($placement, 'timers')->getValue($placement)[PlacementDuty::Retry->value]['policy:first'] ?? null;
            if ($failures === 3) {
                self::assertNull($timer);
                self::assertFalse($placement->hasReadyWork());
                return;
            }
            self::assertSame(15.0, $timer->handle->getDeadline());
            $clock->setValue($placement, 15.0);
            $loop->tick();
            $this->network->within('b', $placement->dispatchReady(...));
            self::assertNotEquals($first, $placement->registry()->get('policy:first')->placementId);
            self::assertCount(2, $this->outcomes());
        } finally {
            $placement->detachEventLoop();
            $loop->close();
        }
    }

    /** @param ?PlacementState $reported Whether the target reported an outcome inside the interrupted send */
    #[TestWith([null])]
    #[TestWith([PlacementState::Started])]
    #[TestWith([PlacementState::Failed])]
    public function testRebuiltLeaderKeepsTheFailedOrderAndPlacesTheNextAddress(?PlacementState $reported): void
    {
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('onlineNodeIds')->willReturn(['c']);
        $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
        $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
        $orders = [];
        $mesh->method('request')->willReturnCallback(static function (string $node, PeerPlaceAgentDTO $frame) use (
            &$orders, &$placement, $reported,
        ): void {
            $orders[] = $frame;
            if (count($orders) === 1) {
                if ($reported === PlacementState::Started) {
                    $placement->onAgentStatus($node, PeerAgentStatusDTO::started('policy', null, 1, $frame->placementId, 7, workerStarted: true));
                } elseif ($reported === PlacementState::Failed) {
                    $placement->onAgentStatus($node, PeerAgentStatusDTO::failed('policy', null, 'worker unavailable',
                        placementId: $frame->placementId, authorityTerm: 7));
                }
                throw new EventLoopException('Could not enqueue the placement order');
            }
            if ($reported === null && count($orders) === 3) {
                throw new EventLoopException('Placement order still unavailable');
            }
        });
        $placement = $this->bindPolicyPlacement($mesh, new SnapshotTestLeadership('b', 7));
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 11.0);
        $this->network->within('b', static function () use ($placement): void {
            PlacementTopicsFixture::forPlacement($placement);
            $placement->onBecameLeader(10.0, 7);
        });
        $this->request(54, 'policy');
        $this->request(55, 'policy');
        $this->network->within('b', static fn () => $placement->requirePlacement('neighbor', null));
        self::assertSame(2, $this->master->agentSignalHolds()->getParkedCount());
        self::assertSame([], $orders);
        $this->network->within('b', static function () use ($placement): void {

            FakePlacementMesh::hosted($placement, 'c', new HostedAgentsPicture([], null));
            $placement->tick(11.0);
        });
        self::assertSame(['policy', 'neighbor'], array_column($orders, 'agentType'));
        $record = $placement->registry()->get('policy');
        self::assertSame($reported ?? PlacementState::Failed, $record->state);
        if ($reported !== null) {
            self::assertSame($orders[0]->placementId, $record->placementId);
        }
        self::assertSame(PlacementState::Placing, $placement->registry()->get('neighbor')->state);
        $this->dispatch();
        $outcome = $reported === PlacementState::Started ? DeliveryOutcome::NotDelivered : DeliveryOutcome::Refused;
        $reason = $reported === PlacementState::Started ? null : DeliveryRefusalReason::NoAgent;
        self::assertEquals([new PeerRequestOutcomeDTO(54, $outcome, $reason), new PeerRequestOutcomeDTO(55, $outcome, $reason)], $this->outcomes());
        self::assertFalse($this->master->agentSignalHolds()->hasAgentCandidates('policy'));
        if ($reported === null) {
            $this->network->within('b', static function () use ($placement): void {
                $placement->tick(16.0);
                $placement->tick(20.0);
            });
            self::assertCount(3, $orders);
            self::assertSame(PlacementState::Failed, $placement->registry()->get('policy')->state);
            $this->network->within('b', static fn () => $placement->tick(21.0));
            self::assertSame(['policy', 'neighbor', 'policy', 'policy'], array_column($orders, 'agentType'));
            self::assertSame(PlacementState::Placing, $placement->registry()->get('policy')->state);
        }
    }

    public function testEndingThePeerSessionLeavesTheHeldLocalDeliveryRunning(): void
    {
        $this->request(37);
        self::assertSame([], $this->outcomes());
        $sessions = new ReflectionProperty(PeerServer::class, 'sessions');
        $server = $this->network->server('b');
        $original = $sessions->getValue($server)['a'];
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('b', 'a');
        $this->network->outlast('a', 'b');
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($original, $sessions->getValue($server)['a']);

        $this->report(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->dispatch();
        $message = $this->readAgentMessage();
        $this->report(new WorkerAgentSignalOutcomeDTO($message->deliveryId, DeliveryOutcome::Done));
        self::assertSame([], $this->outcomes());
    }

    #[TestWith([DeliveryOutcome::Done])]
    #[TestWith([DeliveryOutcome::Done, true])]
    #[TestWith([DeliveryOutcome::Refused])]
    #[TestWith([DeliveryOutcome::NotDelivered])]
    #[TestWith([DeliveryOutcome::Unknown])]
    #[TestWith([DeliveryOutcome::Expired])]
    public function testOriginRoutesThePeerOutcomeToTheOriginalWorker(DeliveryOutcome $outcome, bool $reportDone = false): void
    {
        $this->network->registerMaster('b', $this->master);
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
            static function (
                string $agent, ?string $index, SignalDTO $signal, bool $relay, bool $upload, PeerRequestReply $reply,
            ) use ($outcome): void {
                self::assertNull($signal->localSend);
                match ($outcome) {
                    DeliveryOutcome::Done => $reply->done(),
                    DeliveryOutcome::Refused => $reply->refuse(DeliveryRefusalReason::Busy, 140_000),
                    DeliveryOutcome::Expired => $reply->expired(),
                    DeliveryOutcome::NotDelivered => $reply->notDelivered(),
                    DeliveryOutcome::Unknown => $reply->unknown(),
                };
            },
        );
        $this->network->within('a', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $this->placeOnNode('a');
        $this->network->within('b', static fn () => $sender->queue('independent', new AgentSignalData(new SignalData()), $reportDone));
        $replacement = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon(), workerIndex: 24);
        $warnings = $this->logDuring(function () use ($sender): void {
            $this->dispatch();
            self::assertSame([], $sender->frames());
            $this->network->run();
        });
        self::assertSame([], $warnings);
        self::assertSame([], $replacement->frames());
        $expected = $outcome === DeliveryOutcome::Done && !$reportDone ? [] : [new DaemonAgentSignalOutcomeDTO(
            LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1, $outcome,
            $outcome === DeliveryOutcome::Refused ? new DeliveryRefusal(DeliveryRefusalReason::Busy, 140_000) : null,
        )];
        self::assertEquals($expected, $sender->frames());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testRequestWithoutASessionLogsOnceWhenItsOriginCannotReceiveTheOutcome(bool $agentSender): void
    {
        $this->network->registerMaster('b', $this->master);
        $this->placeOnNode('absent');
        $roster = $this->master->getAgentManagerDaemon();
        $sender = new LocalSignalRefusalTestSender($this->workers, $roster);
        $warnings = $this->logDuring(function () use ($agentSender, $sender, $roster): void {
            if ($agentSender) {
                $this->network->within('b', static fn () => $sender->queue('independent', new AgentSignalData(new SignalData())));
                $this->dispatch();
                self::assertSame([], $sender->frames());
                $roster->getAgent(LocalSignalRefusalTestSender::ID)->getWorkerClient()->markShouldClose();
            } else {
                $this->network->within('b', fn () => $this->master->sendToAgent('healthy', null, 'independent', new SignalData()));
            }
            $this->network->run();
        });
        self::assertSame([], $sender->frames());
        self::assertCount(1, $warnings);
        self::assertStringEndsWith($agentSender ? 'Signal independent to healthy: not_delivered'
            : 'Peer signal independent from daemon to healthy on node absent: not_delivered', $warnings[0]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnUnreachablePeerBeforeRequestAdmissionAnswersTheSender(bool $hasMesh): void
    {
        $this->placeOnNode('a');
        if ($hasMesh) {
            $mesh = $this->createMock(AgentSignalMesh::class);
            $mesh->expects(self::once())->method('sendSignalToNode')
                ->with('a', 'healthy', null, self::isInstanceOf(SignalDTO::class), false, self::isInstanceOf(Closure::class))
                ->willReturn(false);
            $this->master->mesh = $mesh;
        }
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', static fn () => $sender->queue('independent', new AgentSignalData(new SignalData())));
        self::assertSame([], $this->logDuring($this->dispatch(...)));
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(
            LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1, DeliveryOutcome::NotDelivered,
        )], $sender->frames());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnUnconfirmedPeerSendHasNoCallbackOrSenderOutcome(bool $hasMesh): void
    {
        $this->placeOnNode('a');
        if ($hasMesh) {
            $mesh = $this->createMock(AgentSignalMesh::class);
            $mesh->expects(self::once())->method('sendSignalToNode')->with('a', 'healthy', null, self::isInstanceOf(SignalDTO::class), false, null)
                ->willReturn(false);
            $this->master->mesh = $mesh;
        }
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $progress = new class extends SignalData implements UnconfirmedSignalData {};
        $this->network->within('b', static fn () => $sender->queue('independent', new AgentSignalData($progress),
            delivery: SignalDelivery::Unconfirmed));
        $lines = $this->logDuring($this->dispatch(...), LogLevel::Debug);
        $drops = array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, 'Peer signal dropped:')));
        self::assertCount(1, $drops);
        self::assertStringContainsString('DEBUG', $drops[0]);
        self::assertStringEndsWith($hasMesh ? 'peer send refused' : 'no peer server', $drops[0]);
        self::assertSame([], $sender->frames());
    }

    public function testWorkerSendNumbersSurviveMixedLocalDelivery(): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', static function () use ($sender): void {
            $sender->queue('independent', new AgentSignalData(new SignalData(['step' => 1])), reportDone: true, throughWire: true);
            $sender->queue('independent', new AgentSignalData(new SilentWorkerProgress('middle')), throughWire: true,
                delivery: SignalDelivery::Unconfirmed);
            $sender->queue('independent', new AgentSignalData(new SignalData(['step' => 3])), reportDone: true, throughWire: true);
        });
        $this->dispatch();
        $this->report(new WorkerAgentStartedDTO('healthy', 'healthy'));
        $messages = [];
        for ($turn = 0; $turn < 4; ++$turn) {
            $this->dispatch();
            array_push($messages, ...$this->agentMessages());
        }
        self::assertSame([['step' => 1], ['systemName' => 'middle'], ['step' => 3]], array_map(
            static fn ($message) => $message->signal->data->data->toArray(), $messages,
        ));
        self::assertSame([1, null, 2], array_column($messages, 'deliveryId'));
        $this->report(new WorkerAgentSignalOutcomeDTO(1, DeliveryOutcome::Done), new WorkerAgentSignalOutcomeDTO(2, DeliveryOutcome::Done));
        self::assertSame([1, 3], array_column($sender->frames(), 'sendId'));
    }

    #[TestWith(['hold_full'])]
    #[TestWith(['start_refused'])]
    #[TestWith(['no_agent'])]
    public function testLocalUnconfirmedRefusalWritesDebugAndLeavesTheSenderSilent(string $reason): void
    {
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $slots = [];
        if ($reason === 'hold_full') {
            for ($i = 0; $i < AgentSignalHolds::MAX_HELD_PER_AGENT; ++$i) {
                $slots[] = $this->master->agentSignalHolds()->reserveSlot('healthy');
            }
        }
        try {
            $name = $reason === 'no_agent' ? 'unrouted' : 'independent';
            $lines = $this->logDuring(function () use ($sender, $name, $reason): void {
                $this->network->within('b', static fn () => $sender->queue($name, new AgentSignalData(new SilentWorkerProgress('progress')),
                    throughWire: true, delivery: SignalDelivery::Unconfirmed));
                $this->dispatch();
                if ($reason === 'start_refused') {
                    self::assertSame(1, $this->master->agentSignalHolds()->getParkedCount());
                    $this->report(new WorkerAgentStartFailedDTO('healthy', 'healthy', reason: 'unavailable'));
                    $this->dispatch();
                }
            }, LogLevel::Debug);
            $refusals = array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, $name)));
            self::assertCount(1, $refusals);
            self::assertStringContainsString('DEBUG', $refusals[0]);
            self::assertStringEndsWith('refused: ' . $reason, $refusals[0]);
            self::assertSame([], $sender->frames());
            self::assertSame([], $this->agentMessages());
        } finally {
            foreach ($slots as $slot) {
                $slot->release();
            }
        }
    }

    public function testShutdownBeforeWorkerAdmissionReturnsNotDeliveredToTheSendingAgent(): void
    {
        $this->workers->refuseRtClaim('healthy', null);
        new ReflectionProperty(DaemonManager::class, 'shouldExit')->setValue($this->master, true);
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $this->network->within('b', static fn () => $sender->queue('independent', new AgentSignalData(new SignalData())));
        $this->dispatch();
        self::assertEquals([new DaemonAgentSignalOutcomeDTO(
            LocalSignalRefusalTestSender::ID, 'independent', 'healthy', 1, DeliveryOutcome::NotDelivered,
        )], $sender->frames());
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function testPlacementRelayRemainsBoundToItsOriginalSession(bool $loseOriginalSession, bool $loseOnwardSession): void
    {
        $this->network->addNode('c', requestNowMs: static fn (): int => 100_000);
        $onward = $this->network->link('b', 'c');
        $this->network->run();
        $placement = $this->beginPlacementRelay();
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
            static function (
                string $agent, ?string $index, SignalDTO $signal, bool $relay, bool $upload, PeerRequestReply $reply,
            ) use (&$answer): void {
                self::assertTrue($relay);
                $answer = $reply;
            },
        );
        $this->network->within('c', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $outcomes = [];
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'origin'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new AgentSignalData(new SignalData()));
        $this->network->within('a', function () use ($signal, &$outcomes): void {
            $this->network->server('a')->sendSignalToNode('b', 'hosted', null, $signal,
                onOutcome: static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                    $outcomes[] = $outcome;
                });
        });
        $this->network->run();
        $this->dispatch();
        self::assertSame(1, $this->master->agentSignalHolds()->getParkedCount());
        if ($loseOriginalSession) {
            $this->replaceOriginalRelaySession();
        }
        $receiver = $this->network->server('b');
        $this->network->within('b', fn () => $receiver->attachEventLoop($this->loop));
        $timer = $this->peerSignalTimer();
        self::assertNotNull($timer->getDeadline());
        $this->movePlacementRelayToC($placement);
        self::assertInstanceOf(PeerRequestReply::class, $answer);
        self::assertNull($timer->getDeadline());
        $this->workers->signalTimeMs = 131_000;
        $this->network->within('b', $this->loop->tick(...));
        $this->network->within('b', $receiver->detachEventLoop(...));
        self::assertEquals($loseOriginalSession ? [new PeerRequestOutcome(DeliveryOutcome::Unknown)] : [], $outcomes);
        if ($loseOnwardSession) {
            $onward->cut();
            $this->network->run();
            $this->network->outlast('b', 'c');
            $this->network->within('b', $this->network->server('b')->onTick(...));
        } else {
            $this->network->within('c', static fn () => $answer->refuse(DeliveryRefusalReason::Busy, 140_000));
        }
        $this->network->run();
        $expected = $loseOriginalSession || $loseOnwardSession ? new PeerRequestOutcome(DeliveryOutcome::Unknown)
            : new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, until: 140_000);
        self::assertEquals([$expected], $outcomes);
        if ($loseOriginalSession) {
            self::assertSame([], $this->outcomes());
        }
        self::assertSame([], $this->agentMessages());
    }

    public function testNumberedPlacementRelayRequestsEntropyStopWithoutAHandlerRefusal(): void
    {
        $this->network->addNode('c', requestNowMs: static fn (): int => 100_000);
        $this->network->link('b', 'c');
        $this->network->run();
        $placement = $this->beginPlacementRelay();
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'origin'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new AgentSignalData(new SignalData()));
        $this->network->within('a', fn () => $this->network->server('a')->sendSignalToNode('b', 'hosted', null, $signal,
            onOutcome: static function (PeerRequestOutcome $outcome): void {}));
        $this->network->run();
        $this->dispatch();
        $holds = $this->master->agentSignalHolds();
        self::assertSame(1, $holds->getParkedCount());

        $server = $this->network->server('b');
        $running = new ReflectionProperty(AbstractServer::class, 'isRunning');
        $running->setValue($server, true);
        $running->setValue($this->workers, true);
        $onward = $server->uploadSessionToNode('c');
        $writer = $onward->link();
        $position = $onward->session->nextPosition();
        $offeredType = null;
        new ReflectionProperty(PeerSession::class, 'offer')->setValue($onward->session,
            function (PeerSession $session, int $first, int $last, int $bytes, bool $paced, ?PeerPayloadSpan $span) use (
                $onward, &$offeredType,
            ): never {
                $offeredType = $span === null ? null : ScriptedPeerTransport::frameType($span->payload(0));
                $onward->announcedLeave = true;
                $this->master->dispatchAccountingFailure = new RuntimeException('Dispatch accounting also failed');
                throw new RuntimeException('Writer could not take the numbered signal');
            });
        $entropy = new RandomException('Entropy unavailable while closing the relay writer');
        $sink = $this->createMock(RtSyncSink::class);
        $sink->expects(self::once())->method('noteNodeUnreachable')->with('c')->willThrowException($entropy);
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $this->recordPlacementRelayOnC($placement);
        $log = $this->logDuring(fn () => $this->network->within('b', fn () =>
            new ReflectionMethod(DaemonManager::class, 'runGuardedIteration')->invoke($this->master, microtime(true))));

        self::assertSame($position + 1, $onward->session->nextPosition(), implode("\n", $log));
        self::assertSame(PeerSignalDTO::MESSAGE_TYPE, $offeredType);
        self::assertSame(PeerSessionEndReason::Left, $onward->session->endReason());
        self::assertNull($writer->getSocket());
        self::assertFalse($holds->hasAgentCandidates('hosted'));
        self::assertNull($this->master->dispatchAccountingFailure);
        self::assertSame([DeliveryOutcome::NotDelivered], array_map(
            static fn (PeerRequestOutcomeDTO $outcome): DeliveryOutcome => $outcome->outcome,
            $this->outcomes(),
        ));
        self::assertTrue(new ReflectionProperty(DaemonManager::class, 'shouldExit')->getValue($this->master));
        self::assertSame(DaemonDeparture::Failed, new ReflectionProperty(DaemonManager::class, 'departure')->getValue($this->master));
        self::assertStringContainsString('stopping this node: ' . $entropy->getMessage(), implode("\n", $log));
    }

    public function testNumberedPlacementRelayOutcomeRequestsEntropyStopOnTheReturnHop(): void
    {
        $this->network->addNode('c', requestNowMs: static fn (): int => 100_000);
        $onward = $this->network->link('b', 'c');
        $this->network->run();
        $placement = $this->beginPlacementRelay();
        $answer = null;
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
            static function (
                string $agent, ?string $index, SignalDTO $signal, bool $relay, bool $upload, PeerRequestReply $reply,
            ) use (&$answer): void {
                self::assertTrue($relay);
                $reply->admitSignal();
                $reply->finishSignalWait();
                $answer = $reply;
            },
        );
        $this->network->within('c', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $outcomes = [];
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'origin'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new AgentSignalData(new SignalData()));
        $this->network->within('a', function () use ($signal, &$outcomes): void {
            $this->network->server('a')->sendSignalToNode('b', 'hosted', null, $signal,
                onOutcome: static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                    $outcomes[] = $outcome;
                });
        });
        $this->network->run();
        $this->dispatch();
        $this->movePlacementRelayToC($placement);
        self::assertInstanceOf(PeerRequestReply::class, $answer);
        [, $originalRequest] = $this->openRelayHop('a', 'b', $this->pipe);
        [$onwardSession, $onwardRequest] = $this->openRelayHop('b', 'c', $onward);
        $server = $this->network->server('b');
        $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($server);
        self::assertTrue($requests->isOpen($onwardSession, $onwardRequest));

        $origin = $server->uploadSessionToNode('a');
        $writer = $origin->link();
        $position = $origin->session->nextPosition();
        $offered = [];
        $entropy = new RandomException('Entropy unavailable while closing the relay outcome writer');
        $this->failOutcomeWriter($origin, $entropy, $offered);
        $this->network->within('c', function () use ($answer): void {
            $answer->done();
            $this->network->server('c')->uploadSessionToNode('b')->link()->write();
        });
        $log = $this->runGuardedPeerIteration();

        self::assertSame($position + 1, $origin->session->nextPosition(), implode("\n", $log));
        self::assertEquals([new PeerRequestOutcomeDTO($originalRequest->id, DeliveryOutcome::Done)], $offered);
        self::assertSame(PeerSessionEndReason::Left, $origin->session->endReason());
        self::assertNull($writer->getSocket());
        self::assertFalse($requests->isOpen($onwardSession, $onwardRequest));
        self::assertEquals([new PeerRequestOutcomeDTO($onwardRequest->id, DeliveryOutcome::Done)], $this->outcomes($onward, 'c'));
        self::assertSame([], $this->outcomes());
        self::assertFalse($requests->hasPending());
        $this->network->outlast('a', 'b');
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $outcomes);
        self::assertTrue(new ReflectionProperty(DaemonManager::class, 'shouldExit')->getValue($this->master));
        self::assertSame(DaemonDeparture::Failed, new ReflectionProperty(DaemonManager::class, 'departure')->getValue($this->master));
        self::assertStringContainsString('stopping this node: ' . $entropy->getMessage(), implode("\n", $log));
    }

    public function testNumberedHandlerRefusalRequestsEntropyStopWhenItsWriterCloses(): void
    {
        $this->network->registerMaster('b', $this->master);
        $this->request(38);
        $holds = $this->master->agentSignalHolds();
        self::assertSame(1, $holds->getParkedCount());
        $id = $holds->getWatermark();
        $this->report(new WorkerAgentStartedDTO('hosted', 'hosted'));
        $this->workers->atSignalAdmission = function (bool $admitted): never {
            self::assertFalse($admitted);
            $this->master->dispatchAccountingFailure = new RuntimeException('Dispatch accounting also failed');
            throw new RuntimeException('Worker delivery failed before admission');
        };

        $origin = $this->network->server('b')->uploadSessionToNode('a');
        $writer = $origin->link();
        $position = $origin->session->nextPosition();
        $offered = [];
        $entropy = new RandomException('Entropy unavailable while closing the handler refusal writer');
        $this->failOutcomeWriter($origin, $entropy, $offered);
        $log = $this->runGuardedPeerIteration();

        self::assertSame($position + 1, $origin->session->nextPosition(), implode("\n", $log));
        self::assertEquals([new PeerRequestOutcomeDTO(38, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)], $offered);
        self::assertSame(PeerSessionEndReason::Left, $origin->session->endReason());
        self::assertNull($writer->getSocket());
        self::assertNull($holds->get($id));
        self::assertSame(0, $holds->getParkedCount());
        self::assertNull($this->master->dispatchAccountingFailure);
        self::assertSame([], $this->agentMessages());
        self::assertSame([], $this->outcomes());
        self::assertTrue(new ReflectionProperty(DaemonManager::class, 'shouldExit')->getValue($this->master));
        self::assertSame(DaemonDeparture::Failed, new ReflectionProperty(DaemonManager::class, 'departure')->getValue($this->master));
        self::assertStringContainsString('stopping this node: ' . $entropy->getMessage(), implode("\n", $log));
    }

    /**
     * @param PeerNodeSession $origin B's return session to A
     * @param RandomException $entropy Refusal raised by the close observer
     * @param list<PeerDTO> $offered Frames the writer was asked to take
     */
    private function failOutcomeWriter(PeerNodeSession $origin, RandomException $entropy, array &$offered): void
    {
        new ReflectionProperty(PeerSession::class, 'offer')->setValue($origin->session,
            static function (PeerSession $session, int $first, int $last, int $bytes, bool $paced, ?PeerPayloadSpan $span) use (
                $origin, &$offered,
            ): never {
                $offered[] = PeerDTO::fromWire($span->payload(0));
                $origin->announcedLeave = true;
                throw new RuntimeException('Writer could not take the numbered outcome');
            });
        $sink = $this->createMock(RtSyncSink::class);
        $sink->expects(self::once())->method('noteNodeUnreachable')->with('a')->willThrowException($entropy);
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
    }

    /** @return list<string> Warnings and errors from one guarded master iteration on B */
    private function runGuardedPeerIteration(): array
    {
        $running = new ReflectionProperty(AbstractServer::class, 'isRunning');
        $running->setValue($this->network->server('b'), true);
        $running->setValue($this->workers, true);
        return $this->logDuring(fn () => $this->network->within('b', fn () =>
            new ReflectionMethod(DaemonManager::class, 'runGuardedIteration')->invoke($this->master, microtime(true))));
    }

    /** @param bool $loseOriginalSession Whether A reconnects after C has accepted the signal */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testWorkingReturnsThroughThePlacementRelay(bool $loseOriginalSession): void
    {
        $this->workers->signalTimeMs = 110_000;
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'origin'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new AgentSignalData(new SignalData()));
        // A's first request has no route yet, so the two live hops use different request numbers.
        $unrouted = [];
        $this->network->within('a', function () use ($signal, &$unrouted): void {
            $this->network->server('a')->sendSignalToNode('c', 'hosted', null, $signal,
                onOutcome: static function (PeerRequestOutcome $outcome) use (&$unrouted): void {
                    $unrouted[] = $outcome;
                });
        });
        $this->network->addNode('c', requestNowMs: static fn (): int => 111_000);
        $onward = $this->network->link('b', 'c');
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $unrouted);
        $placement = $this->beginPlacementRelay();
        $answer = null;
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
            static function (
                string $agent, ?string $index, SignalDTO $signal, bool $relay, bool $upload, PeerRequestReply $reply,
            ) use (&$answer): void {
                self::assertTrue($relay);
                $reply->admitSignal();
                $reply->finishSignalWait();
                $answer = $reply;
            },
        );
        $this->network->within('c', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $outcomes = [];
        $this->network->within('a', function () use ($signal, &$outcomes): void {
            $this->network->server('a')->sendSignalToNode('b', 'hosted', null, $signal,
                onOutcome: static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                    $outcomes[] = $outcome;
                });
        });
        $this->network->run();
        $this->dispatch();
        self::assertSame(1, $this->master->agentSignalHolds()->getParkedCount());
        $this->movePlacementRelayToC($placement);
        self::assertInstanceOf(PeerRequestReply::class, $answer);

        [$originalSession, $originalRequest] = $this->openRelayHop('a', 'b', $this->pipe);
        [$onwardSession, $onwardRequest] = $this->openRelayHop('b', 'c', $onward);
        self::assertNotSame($originalSession->id, $onwardSession->id);
        self::assertNotSame($originalRequest->id, $onwardRequest->id);
        $originalExpiry = $originalRequest->expiresAtMs;
        $onwardExpiry = $onwardRequest->expiresAtMs;
        self::assertNotNull($originalExpiry);
        self::assertNotNull($onwardExpiry);
        $firstUntil = $originalExpiry - 65_000 + 1_000;
        self::assertLessThan($onwardExpiry, $firstUntil + 65_000);
        self::assertSame(PeerSendAdmission::Accepted, $this->network->within('c', fn () => $answer->working($firstUntil)));
        self::assertEquals([new PeerRequestWorkingDTO($onwardRequest->id, $firstUntil)], $this->workingNotices($onward, 'c'));
        self::assertSame($firstUntil, $onwardRequest->workingUntil);
        self::assertSame($onwardExpiry, $onwardRequest->expiresAtMs);
        $relayedFirst = new PeerRequestWorkingDTO($originalRequest->id, $firstUntil);
        self::assertEquals([$relayedFirst], $this->workingNotices());
        self::assertSame($firstUntil + 65_000, $originalRequest->expiresAtMs);

        if ($loseOriginalSession) {
            $this->replaceOriginalRelaySession();
            $sessions = new ReflectionProperty(PeerServer::class, 'sessions')->getValue($this->network->server('a'));
            self::assertNotSame($originalSession, $sessions['b']);
        }
        $nextUntil = $onwardExpiry - 65_000 + 2_000;
        foreach ([$nextUntil, $nextUntil, $firstUntil] as $until) {
            self::assertSame(PeerSendAdmission::Accepted, $this->network->within('c', fn () => $answer->working($until)));
            $this->network->run();
        }
        self::assertEquals([
            new PeerRequestWorkingDTO($onwardRequest->id, $firstUntil),
            new PeerRequestWorkingDTO($onwardRequest->id, $nextUntil),
            new PeerRequestWorkingDTO($onwardRequest->id, $nextUntil),
            new PeerRequestWorkingDTO($onwardRequest->id, $firstUntil),
        ], $this->workingNotices($onward, 'c'));
        self::assertSame($nextUntil + 65_000, $onwardRequest->expiresAtMs);
        self::assertEquals($loseOriginalSession ? [] : [$relayedFirst, new PeerRequestWorkingDTO($originalRequest->id, $nextUntil)],
            $this->workingNotices());
        self::assertSame(($loseOriginalSession ? $firstUntil : $nextUntil) + 65_000, $originalRequest->expiresAtMs);

        $this->senderTimeMs = $originalExpiry;
        $this->workers->signalTimeMs = $onwardExpiry;
        $this->network->run();
        $onwardRequests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($this->network->server('b'));
        self::assertTrue($onwardRequests->isOpen($onwardSession, $onwardRequest));
        $beforeTerminal = $loseOriginalSession ? [new PeerRequestOutcome(DeliveryOutcome::Unknown)] : [];
        self::assertEquals($beforeTerminal, $outcomes);

        $this->network->within('c', $answer->done(...));
        self::assertEquals([new PeerRequestOutcomeDTO($onwardRequest->id, DeliveryOutcome::Done)], $this->outcomes($onward, 'c'));
        self::assertFalse($onwardRequests->isOpen($onwardSession, $onwardRequest));
        self::assertEquals($loseOriginalSession ? $beforeTerminal : [new PeerRequestOutcome(DeliveryOutcome::Done)], $outcomes);
        self::assertEquals($loseOriginalSession ? [] : [new PeerRequestOutcomeDTO($originalRequest->id, DeliveryOutcome::Done)], $this->outcomes());
    }

    /** @return ClusterPlacement Placement holding the signal until its owner is known */
    private function beginPlacementRelay(): ClusterPlacement
    {
        $this->network->registerMaster('b', $this->master);
        $placement = new ClusterPlacement('b', new FakePlacementMesh(['b' => ['slots=10']]), new FakePlacementExecutor());
        $this->network->within('b', function () use ($placement): void {
            Hilos::$cluster->registerLeadership(new SnapshotTestLeadership('a', 7));
            Hilos::$cluster->registerPlacement($placement);
            Hilos::$cluster->registerWorkerPlacement($placement);
            Hilos::$cluster->registerPlacementVerdictSink($this->master);
            $order = new PlacementId('a', 7, 1);
            PlacementTopicsFixture::recognize($placement, 'a', 7);
            PlaceRequestFixture::receive($placement, 'a', new PeerPlaceAgentDTO('hosted', null, $order));
            $placement->beginLocalPlacementRecovery('hosted', $order);
        });
        return $placement;
    }

    /** @param ClusterPlacement $placement Placement on B that is holding the signal */
    private function movePlacementRelayToC(ClusterPlacement $placement): void
    {
        $this->recordPlacementRelayOnC($placement);
        $this->dispatch();
        $this->network->run();
    }

    /** @param ClusterPlacement $placement Placement on B that is holding the signal */
    private function recordPlacementRelayOnC(ClusterPlacement $placement): void
    {
        $this->network->within('b', static function () use ($placement): void {
            $record = new PlacementRecord('hosted', null, 'c', PlacementState::Started, placementId: new PlacementId('a', 7, 2), workerStarted: true);
            PlacementTopicsFixture::receiveView($placement, 'a', new PlacementView('a', ['c' => [new PeerPlacedAgentEntry('hosted', null)]],
                new PlacementSnapshot('a', 7, 2, [$record])));
        });
    }

    private function replaceOriginalRelaySession(): void
    {
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
    }

    /**
     * @param string $sender Node that opened the request
     * @param string $recipient Address of the request on its hop
     * @param ScriptedPeerPipe $pipe Wire carrying the request
     * @return array{PeerNodeSession, PeerPendingRequest} Session and its open record named by the wire
     */
    private function openRelayHop(string $sender, string $recipient, ScriptedPeerPipe $pipe): array
    {
        $signals = array_values(array_filter($pipe->deliveredFrames($sender), static fn (string $line): bool =>
            ScriptedPeerTransport::frameType($line) === PeerSignalDTO::MESSAGE_TYPE));
        self::assertCount(1, $signals);
        $wire = PeerRequestWire::envelopeOf(json_decode($signals[0], true, flags: JSON_THROW_ON_ERROR));
        self::assertNotNull($wire);
        $server = $this->network->server($sender);
        $sessions = new ReflectionProperty(PeerServer::class, 'sessions')->getValue($server);
        $session = $sessions[$recipient];
        $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($server);
        $open = new ReflectionProperty(PeerRequests::class, 'open')->getValue($requests);
        return [$session, $open[spl_object_id($session)][$wire->requestId]];
    }

    /** @param string $node Destination observed by the sender on B */
    private function placeOnNode(string $node): void
    {
        $placement = $this->createStub(WorkerPlacement::class);
        $placement->method('locate')->willReturn(AgentLocation::onNode($node));
        $this->network->within('b', static fn () => Hilos::$cluster->registerWorkerPlacement($placement));
    }

    /**
     * @param Closure(): void $run Dispatch and peer turns under observation
     * @param LogLevel $level Lowest severity included in the observed log
     * @return list<string> Lines written during those turns
     */
    private function logDuring(Closure $run, LogLevel $level = LogLevel::Warning): array
    {
        $previousFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousLevel = Logger::writeLevel();
        $log = tempnam(sys_get_temp_dir(), 'peer-signal');
        self::assertIsString($log);
        Logger::setLogFile($log);
        Logger::setWriteLevel($level);
        try {
            $run();
            return file($log, FILE_IGNORE_NEW_LINES);
        } finally {
            Logger::setWriteLevel($previousLevel);
            Logger::resetLogFile();
            if ($previousFile !== null) {
                Logger::setLogFile($previousFile);
            }
            unlink($log);
        }
    }

    /** @return array{FakePlacementMesh, ClusterPlacement, SignalDispatcher, AgentSignalHolds, PeerRequestOutcomeDTO} */
    private function releasePeerPauseWithWaitingTab(): array
    {
        $mesh = new FakePlacementMesh(['leader' => ['slots=10']]);
        $placement = $this->bindPolicyPlacement($mesh);
        $clock = new ReflectionProperty($placement, 'tickNow');
        $clock->setValue($placement, 10.0);
        $this->request(74, 'policy', deadline: 140_000);
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        $timer = $this->loop->createTimer(static function (): void {});
        $timer->close();
        new ReflectionProperty(SignalDispatcher::class, 'placementSignalTimers')->setValue($dispatcher, ['policy' => $timer]);
        $this->network->within('b', static fn () =>
            $mesh->completeRequest($mesh->sent[0][1], new PeerRequestOutcome(DeliveryOutcome::NotDelivered)));

        // Let ordinary intake run while the failed registration still owes the peer its reply.
        $recover = array_pop($dispatcher->signalDispatchState()->agentDiscoveries);
        $clock->setValue($placement, 15.0);
        $this->workers->signalTimeMs = 105_000;
        $this->queuePolicySubscription('late-tab');
        $holds = $this->master->agentSignalHolds();
        self::assertSame(2, $holds->getParkedCount());
        self::assertSame([], $this->outcomes());
        self::assertCount(1, $mesh->sent);

        $this->network->within('b', static fn () => iterator_to_array($recover()));
        $refused = new PeerRequestOutcomeDTO(74, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
        self::assertEquals([$refused], $this->outcomes());
        self::assertCount(1, $mesh->sent);
        self::assertSame(1, $holds->getParkedCount());
        return [$mesh, $placement, $dispatcher, $holds, $refused];
    }

    /**
     * @param PlacementMesh $mesh Outgoing placement transport of node B
     * @param ?SnapshotTestLeadership $leadership Authority observed by B
     * @return ClusterPlacement Coordinator shared by routing, startup and IPC
     */
    private function bindPolicyPlacement(PlacementMesh $mesh, ?SnapshotTestLeadership $leadership = null): ClusterPlacement
    {
        $placement = new ClusterPlacement('b', $mesh, $this->workers);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, SilentWorkerTestHilos::class);
        $this->network->within('b', function () use ($placement, $leadership): void {
            Hilos::$cluster->registerLeadership($leadership ?? new SnapshotTestLeadership('leader', 7));
            Hilos::$cluster->registerPlacement($placement);
            Hilos::$cluster->registerWorkerPlacement($placement);
            Hilos::$cluster->registerPlacementVerdictSink($this->master);
        });
        return $placement;
    }

    /**
     * @param int $id Number on A's session to B
     * @param string $agent Address delivered to on B
     * @param string $target Node named in the payload
     * @param int $deadline Peer deadline in epoch milliseconds
     * @param bool $dispatch Whether to run queued discovery after the peer handler returns
     * @param ?string $index Addressed instance
     */
    private function request(int $id, string $agent = 'hosted', string $target = 'b', int $deadline = 101_000, bool $dispatch = true,
        ?string $index = null): void
    {
        $frame = new PeerSignalDTO('a', $target, $agent, $index, new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName("note-{$id}"), new AgentSignalData(new SignalData(['text' => 'hello'])),
        ));
        $sessions = new ReflectionProperty(PeerServer::class, 'sessions')->getValue($this->network->server('a'));
        $line = new PeerRequestWire($id, $deadline)->line($frame);
        $line = PeerSessionWire::packAfter($line, $frame->frameDelivery(), $sessions['b']->outgoingRtRevision());
        $admission = $this->network->within('a', fn () => $sessions['b']->session->send($line, $frame->getType()));
        self::assertSame(PeerSendAdmission::Accepted, $admission);
        $this->network->run();
        if ($dispatch) {
            $this->dispatch();
        }
    }

    /** @return EventLoopTimer The receiver's shared deadline, driven without a wall-clock wait */
    private function peerSignalTimer(): EventLoopTimer
    {
        $waits = new ReflectionProperty(PeerServer::class, 'signalDeadlines')->getValue($this->network->server('b'));
        return new ReflectionProperty($waits, 'timer')->getValue($waits);
    }

    /** Advance native readiness and the guarded dispatch phase until the remaining holds sleep. */
    private function drainReadySignals(): void
    {
        $dispatcher = SignalDispatcherFixture::owner($this->master);
        for ($turn = 0; $turn < 100; ++$turn) {
            $this->network->within('b', $this->loop->tick(...));
            $this->dispatch();
            if (!$dispatcher->hasRunnableSignalDispatch($this->workers) && !$this->loop->hasReadyWork()) {
                return;
            }
        }
        self::fail('Held signal dispatch stayed runnable');
    }

    /** @param string $tab Connection owning this subscription until cancellation or a verdict */
    private function queuePolicySubscription(string $tab): void
    {
        $this->network->within('b', static function () use ($tab): void {
            Hilos::$sr->queueSignal(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName('policy-page'), new WebSocketPageSubscribeSignalDTO($tab, 'policy-page'));
        });
        $this->dispatch();
    }

    private function startHost(): void
    {
        $this->network->within('b', fn () => $this->workers->requestStart('hosted'));
        $this->report(new WorkerAgentStartedDTO('hosted', 'hosted'));
    }

    private function dispatch(): void
    {
        $this->network->within('b', $this->master->dispatch(...));
    }

    /**
     * @param PeerLink $writer Receiver's current reply writer, including after resume
     * @param PeerLink $reader Sender's reader on that same pipe
     * @param int $wireStart Number of lines already delivered before expiry
     * @return list<array{int, PeerRequestOutcomeDTO}> Numbered wire suffix received by the sender
     */
    private function drainPlacementDeadlineWire(PeerLink $writer, PeerLink $reader, int $wireStart): array
    {
        for ($turn = 0; $turn < 64 && $writer->hasPendingWrite(); ++$turn) {
            $this->network->within('b', function () use ($writer): void {
                $this->loop->tick();
                // A buffered report on the resumed link must finish before the writer may release bytes.
                $writer->read();
                $writer->write();
            });
            $this->network->within('a', static fn () => PeerTestSession::readAvailable($reader));
        }
        self::assertFalse($writer->hasPendingWrite());
        $outcomes = [];
        foreach (array_slice($this->pipe->deliveredFrames('b'), $wireStart) as $line) {
            $wire = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (isset($wire[PeerSessionWire::FIELD_SEQUENCE]) || $wire[PeerDTO::TYPE] === PeerRequestOutcomeDTO::MESSAGE_TYPE) {
                $outcome = PeerDTO::fromWire($line);
                self::assertInstanceOf(PeerRequestOutcomeDTO::class, $outcome);
                self::assertArrayHasKey(PeerSessionWire::FIELD_SEQUENCE, $wire);
                $outcomes[] = [$wire[PeerSessionWire::FIELD_SEQUENCE], $outcome];
            }
        }
        return $outcomes;
    }

    /**
     * @param ?ScriptedPeerPipe $pipe Hop to inspect, defaulting to A's connection
     * @param string $sender Node sending the outcomes on this hop
     * @return list<PeerRequestOutcomeDTO> Outcomes actually received by the remote peer
     */
    private function outcomes(?ScriptedPeerPipe $pipe = null, string $sender = 'b'): array
    {
        $this->network->run();
        $outcomes = [];
        foreach (($pipe ?? $this->pipe)->deliveredFrames($sender) as $line) {
            if (ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE) {
                $outcomes[] = PeerRequestOutcomeDTO::fromArray(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
            }
        }
        return $outcomes;
    }

    /**
     * @param ?ScriptedPeerPipe $pipe Hop to inspect, defaulting to A's connection
     * @param string $sender Node offering the notices on this hop
     * @return list<PeerRequestWorkingDTO> Numbered notices actually received on the hop
     */
    private function workingNotices(?ScriptedPeerPipe $pipe = null, string $sender = 'b'): array
    {
        $this->network->run();
        $notices = [];
        foreach (($pipe ?? $this->pipe)->deliveredFrames($sender) as $line) {
            if (ScriptedPeerTransport::frameType($line) === PeerRequestWorkingDTO::MESSAGE_TYPE) {
                $notice = PeerDTO::fromWire($line);
                self::assertInstanceOf(PeerRequestWorkingDTO::class, $notice);
                self::assertNotNull(PeerSessionWire::envelopeOf(json_decode($line, true, flags: JSON_THROW_ON_ERROR), $line));
                $notices[] = $notice;
            }
        }
        return $notices;
    }

    /** @param WorkerDTO ...$reports Frames written to the master by the registered worker */
    private function report(WorkerDTO ...$reports): void
    {
        foreach ($reports as $report) {
            socket_write($this->workerEnd, $report->toJson() . "\n");
        }
        $this->network->within('b', $this->client->read(...));
    }

    /** @return DaemonAgentMessageDTO One addressed message across the pending IPC writes */
    private function readAgentMessage(): DaemonAgentMessageDTO
    {
        $messages = [];
        while ($this->client->hasPendingWrite()) {
            array_push($messages, ...$this->agentMessages());
        }
        self::assertCount(1, $messages);
        return $messages[0];
    }

    /** @return list<DaemonAgentMessageDTO> Addressed messages from one IPC write, omitting registration and start traffic */
    private function agentMessages(): array
    {
        $this->network->within('b', $this->client->write(...));
        $bytes = socket_read($this->workerEnd, 8192);
        $messages = [];
        foreach ($bytes === false ? [] : explode("\n", rtrim($bytes, "\n")) as $line) {
            $frame = WorkerDTO::factoryWorkerDTO($line);
            if ($frame instanceof DaemonAgentMessageDTO) {
                $messages[] = $frame;
            }
        }
        return $messages;
    }
}

/** A payload read on worker IPC and during routing before the outbound serializer becomes unavailable. */
final class SignalPackingTestPayload extends SignalData
{
    public bool $packingFrame = false;

    public function toArray(): array
    {
        if ($this->packingFrame) {
            throw new RuntimeException('Payload serialization unavailable');
        }
        return parent::toArray();
    }
}

/** A project whose additional contributor can fail after the declared route resolves. */
class IndexedSendTestRouter extends SignalRouter
{
    public ?EnvException $failure = null;

    protected function hilosClass(): string
    {
        return SilentWorkerTestHilos::class;
    }

    protected function additionalDestinations(SignalDTO $signal): array
    {
        if ($this->failure !== null) {
            $failure = $this->failure;
            $this->failure = null;
            throw $failure;
        }
        return [];
    }
}

/** A project contributing the test's ordered agent and browser destinations. */
class WorkerOutcomeRouteRouter extends IndexedSendTestRouter
{
    /** @var list<Destination> Ordered destinations of the fanout signal */
    public array $targets = [];

    protected function additionalDestinations(SignalDTO $signal): array
    {
        return $signal->signalName->getName() === 'fanout' ? $this->targets : [];
    }
}

/** Exercises the project's whole-route callback, including duplicate physical destinations. */
final class WorkerOutcomeCallbackRouter extends WorkerOutcomeRouteRouter
{
    protected const bool USE_DESTINATION_CALLBACK = true;

    public function getDestinations(SignalDTO $signal): array
    {
        return $signal->signalName->getName() === 'fanout' ? $this->targets : parent::getDestinations($signal);
    }
}
