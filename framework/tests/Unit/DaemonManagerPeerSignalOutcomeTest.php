<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Generator;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementReportDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementViewDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\Placement\ClusterPlacement;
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
use Hilos\Core\Daemon\AgentSignalHold;
use Hilos\Core\Daemon\AgentSignalHolds;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\ParkedAgentSignal;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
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
use ReflectionProperty;
use RuntimeException;
use Socket;
use WeakReference;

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
        $this->network->addNode('a', requestNowMs: static fn (): int => 100_000);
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
        $this->request(80, 'policy', deadline: 109_000);
        $timer = $this->peerSignalTimer();
        $later = $timer->getDeadline();
        self::assertNotNull($later);
        $this->request(81, 'policy', deadline: 101_000);
        self::assertSame($timer, $this->peerSignalTimer());
        self::assertLessThan($later, $timer->getDeadline());
        self::assertCount(1, $mesh->sent);
        $holds = $this->master->agentSignalHolds();
        self::assertSame(2, $holds->getParkedCount());
        if ($cut) {
            $sessions = new ReflectionProperty(PeerServer::class, 'sessions');
            $original = $sessions->getValue($server)['a'];
            $this->pipe->cut();
            $this->network->run();
            $this->pipe = $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame($original, $sessions->getValue($server)['a']);
        }

        $this->workers->signalTimeMs = 101_000;
        $timer->armAt(0.0);
        $this->network->within('b', $this->loop->tick(...));
        $expired = new PeerRequestOutcomeDTO(81, DeliveryOutcome::Expired);
        self::assertEquals([$expired], $this->outcomes());
        self::assertSame(1, $holds->getParkedCount());
        self::assertNotNull($timer->getDeadline());

        $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[0][1],
            PeerPlacementVerdictDTO::notPlaced('policy', null, PlacementState::Unplaced, 'no host')));
        $this->dispatch();
        self::assertSame(0, $holds->getParkedCount());
        self::assertNull($timer->getDeadline());
        self::assertEquals([$expired, new PeerRequestOutcomeDTO(80, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $this->outcomes());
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
            $placement->onPlacementView('leader', new PeerPlacementViewDTO('leader', [], new PlacementSnapshot('leader', 7, 1, [])));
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
            $placement->onPlaceAgent('leader', new PeerPlaceAgentDTO('policy', null, new PlacementId('leader', 7, 1)));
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
            $placement->onPlaceAgent('a', new PeerPlaceAgentDTO('policy', null, new PlacementId('a', 7, 1)));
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
                $placement->onPlaceAgent('leader', new PeerPlaceAgentDTO('policy', null, $order));
                $record = new PlacementRecord('policy', null, 'b', PlacementState::Placing, placementId: $order);
                $placement->onPlacementView('leader', new PeerPlacementViewDTO('leader', ['b' => [new PeerPlacedAgentEntry('policy', null)]],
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
    public function testANewLeaderQueryTakesThePeerWaitBeforeTheFailedTimerWalk(bool $leaderKnown): void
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
                $placement->onPlacementQuery('next', new PeerPlacementQueryDTO('new-view', 8));
                self::assertNotNull($old);
                self::assertSame($old, $placement->onDemandPause('policy'));
            });
            $this->dispatch();
            self::assertSame([], $this->outcomes());
            if (!$leaderKnown) {
                self::assertCount(2, $mesh->sent);
                self::assertSame(2, $attempts);
                $authority->leader = 'next';
                $clock->setValue($placement, 15.0);
                $this->network->within('b', $loop->tick(...));
                $this->dispatch();
            }
            self::assertCount(3, $mesh->sent);
            self::assertEquals(['next', new PeerPlacementRequestDTO('policy', null, 8)], $mesh->sent[2]);
            $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[2][1],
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
                $placement->onPlacementQuery('next', new PeerPlacementQueryDTO('new-view', 8));
            });
            $this->drainReadySignals();
            self::assertSame($remaining, iterator_to_array($holds->agentCandidates('policy'), false));
            self::assertCount(5, $mesh->sent);
            self::assertEquals(['next', new PeerPlacementRequestDTO('policy', null, 8)], $mesh->sent[3]);
            self::assertEquals(['next', new PeerPlacementRequestDTO('policy', 'room', 8)], $mesh->sent[4]);
            $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[4][1],
                PeerPlacementVerdictDTO::notPlaced('policy', 'room', PlacementState::Unplaced, 'room unavailable')));
            $this->dispatch();
            self::assertEquals([new PeerRequestOutcomeDTO(78, DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent)], $this->outcomes());
            self::assertSame($remaining, iterator_to_array($holds->agentCandidates('policy'), false));
            $this->network->within('b', static fn () => $mesh->answerRequest($mesh->sent[3][1],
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
            $placement->onPlacementView('leader', new PeerPlacementViewDTO('leader', [], new PlacementSnapshot('leader', 7, 1, []))));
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
        $this->network->within('b', static fn () => $placement->onPlacementQuery('leader', new PeerPlacementQueryDTO('view', 7)));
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
        $orders = [];
        $mesh->method('sendToNode')->willReturnCallback(static function (string $node, PeerDTO $frame) use (
            &$placement, &$orders, $reported, $loopFailure,
        ): bool {
            if (!$frame instanceof PeerPlaceAgentDTO) {
                return true;
            }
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
            $placement->onBecameLeader(10.0, 7);
            $query = new ReflectionProperty($placement, 'rebuildQueryId')->getValue($placement);
            $placement->onPlacementReport('c', new PeerPlacementReportDTO([], queryId: $query));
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
        $placement->onBecameLeader(10.0, 7);
        $placement->attachEventLoop($this->loop);
        if (!$local) {
            FakePlacementMesh::reply($placement, 'a', new PeerPlacementReportDTO([]));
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
                $this->network->within('a', function () use ($first, $second): void {
                    $peer = $this->network->server('a');
                    self::assertTrue($peer->sendToNode('b', PeerAgentStatusDTO::failed('policy', 'first', 'no worker',
                        placementId: $first, authorityTerm: 7)));
                    self::assertTrue($peer->sendToNode('b', PeerAgentStatusDTO::started('policy', 'second', 1, $second, 7)));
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
        $orders = [];
        $mesh->method('sendToNode')->willReturnCallback(static function (string $node, PeerDTO $frame) use (&$orders, &$placement, $reported): bool {
            if (!$frame instanceof PeerPlaceAgentDTO) {
                return true;
            }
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
            return true;
        });
        $placement = $this->bindPolicyPlacement($mesh, new SnapshotTestLeadership('b', 7));
        new ReflectionProperty($placement, 'tickNow')->setValue($placement, 11.0);
        $this->network->within('b', static fn () => $placement->onBecameLeader(10.0, 7));
        $this->request(54, 'policy');
        $this->request(55, 'policy');
        $this->network->within('b', static fn () => $placement->requirePlacement('neighbor', null));
        self::assertSame(2, $this->master->agentSignalHolds()->getParkedCount());
        self::assertSame([], $orders);
        $this->network->within('b', static function () use ($placement): void {
            $query = new ReflectionProperty($placement, 'rebuildQueryId')->getValue($placement);
            $placement->onPlacementReport('c', new PeerPlacementReportDTO([], queryId: $query));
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
    #[TestWith([DeliveryOutcome::Refused])]
    #[TestWith([DeliveryOutcome::NotDelivered])]
    #[TestWith([DeliveryOutcome::Unknown])]
    #[TestWith([DeliveryOutcome::Expired])]
    public function testOriginRoutesThePeerOutcomeToTheSenderOrMasterLog(DeliveryOutcome $outcome): void
    {
        $this->network->registerMaster('b', $this->master);
        $sender = new LocalSignalRefusalTestSender($this->workers, $this->master->getAgentManagerDaemon());
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
            static function (
                string $agent, ?string $index, SignalDTO $signal, bool $relay, bool $upload, PeerRequestReply $reply,
            ) use ($outcome): void {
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
        $placement = $this->createStub(WorkerPlacement::class);
        $placement->method('locate')->willReturn(AgentLocation::onNode('a'));
        $this->network->within('b', static function () use ($placement): void {
            Hilos::$cluster->registerWorkerPlacement($placement);
            Hilos::$sr->queueSignal(
                new SignalSource(SignalSource::AGENT, LocalSignalRefusalTestSender::TYPE, LocalSignalRefusalTestSender::INDEX),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('independent'), new AgentSignalData(new SignalData()),
            );
        });
        $previousFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousLevel = Logger::writeLevel();
        $log = tempnam(sys_get_temp_dir(), 'peer-signal');
        self::assertIsString($log);
        Logger::setLogFile($log);
        Logger::setWriteLevel(LogLevel::Warning);
        try {
            $this->dispatch();
            self::assertSame([], $sender->frames());
            $this->network->run();
            $warnings = file($log, FILE_IGNORE_NEW_LINES);
            if ($outcome === DeliveryOutcome::Refused) {
                self::assertEquals([new DaemonAgentSignalOutcomeDTO(
                    LocalSignalRefusalTestSender::ID, 'independent', 'healthy', new DeliveryRefusal(DeliveryRefusalReason::Busy, 140_000),
                )], $sender->frames());
                self::assertSame([], $warnings);
            } elseif ($outcome === DeliveryOutcome::Done) {
                self::assertSame([], $sender->frames());
                self::assertSame([], $warnings);
            } else {
                self::assertSame([], $sender->frames());
                self::assertCount(1, $warnings);
                self::assertStringEndsWith("Peer signal independent from unit-origin:3 to healthy on node a: {$outcome->value}", $warnings[0]);
            }
        } finally {
            Logger::setWriteLevel($previousLevel);
            Logger::resetLogFile();
            if ($previousFile !== null) {
                Logger::setLogFile($previousFile);
            }
            unlink($log);
        }
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function testPlacementRelayRemainsBoundToItsOriginalSession(bool $loseOriginalSession, bool $loseOnwardSession): void
    {
        $this->network->addNode('c', requestNowMs: static fn (): int => 100_000);
        $onward = $this->network->link('b', 'c');
        $this->network->run();
        $this->network->registerMaster('b', $this->master);
        $placement = new ClusterPlacement('b', new FakePlacementMesh(['b' => ['slots=10']]), new FakePlacementExecutor());
        $this->network->within('b', function () use ($placement): void {
            Hilos::$cluster->registerLeadership(new SnapshotTestLeadership('a', 7));
            Hilos::$cluster->registerPlacement($placement);
            Hilos::$cluster->registerWorkerPlacement($placement);
            Hilos::$cluster->registerPlacementVerdictSink($this->master);
            $order = new PlacementId('a', 7, 1);
            $placement->onPlacementQuery('a', new PeerPlacementQueryDTO('query', 7));
            $placement->onPlaceAgent('a', new PeerPlaceAgentDTO('hosted', null, $order));
            $placement->beginLocalPlacementRecovery('hosted', $order);
        });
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
            $this->pipe->cut();
            $this->network->run();
            $this->network->outlast('a', 'b');
            $this->network->outlast('b', 'a');
            $this->pipe = $this->network->link('a', 'b');
            $this->network->run();
        }
        $receiver = $this->network->server('b');
        $this->network->within('b', fn () => $receiver->attachEventLoop($this->loop));
        $timer = $this->peerSignalTimer();
        self::assertNotNull($timer->getDeadline());
        $this->network->within('b', static function () use ($placement): void {
            $record = new PlacementRecord('hosted', null, 'c', PlacementState::Started, placementId: new PlacementId('a', 7, 2), workerStarted: true);
            $placement->onPlacementView('a', new PeerPlacementViewDTO('a', ['c' => [new PeerPlacedAgentEntry('hosted', null)]],
                new PlacementSnapshot('a', 7, 2, [$record])));
        });
        $this->dispatch();
        $this->network->run();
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

    /** @return list<PeerRequestOutcomeDTO> Outcomes actually received by the remote peer */
    private function outcomes(): array
    {
        $this->network->run();
        $outcomes = [];
        foreach ($this->pipe->deliveredFrames('b') as $line) {
            if (ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE) {
                $outcomes[] = PeerRequestOutcomeDTO::fromArray(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
            }
        }
        return $outcomes;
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
