<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\Process\FailedToReadStdOutException;
use Hilos\Core\Process;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Database\ReHydrateRound;
use Hilos\Environment\EnvAccessor;
use Hilos\Files\Upload\UploadMemoryDeliverySink;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\DTO\WorkerUploadSettingsDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydratedDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Socket;

final class WorkerServerSilentWorkerTest extends TestCase
{
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    private SilentWorkerServer $server;
    private SilentWorkerRoster $roster;
    private SilentWorkerClient $client;
    private Socket $peer;
    private EventLoop $loop;
    private SilentWorkerProcess $process;

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        Hilos::$env = new class extends EnvAccessor {
            public function effectiveValueFor(string $key): mixed
            {
                return match ($key) {
                    EnvConstants::WORKER_MIN_REGULAR->name, EnvConstants::WORKER_MAX_REGULAR->name => 1,
                    EnvConstants::WORKER_MIN_MONOPOLISTIC->name => 0,
                    EnvConstants::DAEMON_LOG_FILE->name => sys_get_temp_dir() . '/daemon.log',
                    default => parent::effectiveValueFor($key),
                };
            }
        };
        Hilos::$sr = new SignalRouter();
        $this->roster = new SilentWorkerRoster();
        $this->server = new SilentWorkerServer('localhost', 0, 'worker.php', '.', $this->roster);
        $this->loop = new EventLoop();
        $this->server->attachEventLoop($this->loop);
        $this->pump();
        $this->process = $this->server->children[0];
        [$this->client, $this->peer] = $this->registerWorker();
        $this->pump();
    }

    protected function tearDown(): void
    {
        $this->server->detachEventLoop();
        $this->client->close();
        socket_close($this->peer);
        $this->loop->close();
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
        parent::tearDown();
    }

    public function testTermAndLateKillRetireOnlyTheOriginalWorkerAfterItsRosterCloses(): void
    {
        $this->server->requestStart('hosted');
        $this->client->sendAgentStart('pending');
        $this->arrive(new WorkerLongOperationDTO('hosted', 'copy', 20));
        $this->tickAt(110);
        $this->tickAt(179);
        self::assertSame([], $this->process->signals);
        ob_start();
        try {
            $this->tickAt(180);
        } finally {
            $log = ob_get_clean();
        }
        self::assertMatchesRegularExpression('/Worker #1 \[type=regular\] silent for 60s past its allowance '
            . '\(declared: hosted — copy, until \d\d:\d\d:\d\d\); hosting: hosted; starts unanswered: hosted, pending; '
            . 'SIGTERM, SIGKILL in 5s/', $log);
        self::assertSame(['TERM'], $this->process->signals);
        $this->arrive(new WorkerLongOperationDTO('other', 'new', 300));
        self::assertSame('copy', $this->client->busy()->what);
        $this->tickAt(184.99);
        self::assertSame(['TERM'], $this->process->signals);
        $this->tickAt(195);
        self::assertTrue($this->client->shouldClose());
        self::assertSame(['TERM', 'KILL'], $this->process->signals);
        self::assertCount(1, $this->server->children);
        $this->server->dropClient($this->client);
        $this->pump();
        self::assertNull($this->client->busy());
        self::assertFalse($this->roster->hasAgent('hosted'));
        self::assertCount(2, $this->server->children);
        self::assertSame(1, $this->server->workerRestarts24h());
        $this->server->killSilentWorker($this->client);
        self::assertFalse($this->server->replaceSilentWorker($this->client));
        self::assertSame([], $this->server->children[1]->signals);
        self::assertGreaterThan(0, $this->process->retiredObservations);
    }

    public function testLastRegularWorkerReturnsTheMandatoryNodeStartToItsReplacement(): void
    {
        $previousApp = Hilos::appClass();
        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $appClass->setValue(null, SilentWorkerTestHilos::class);
        try {
            $this->server->requestStart('node_replica');
            $this->tickAt(110);
            $this->tickAt(160);
            $this->tickAt(165);
            $this->server->dropClient($this->client);
            self::assertTrue($this->server->isAgentAwaitingWorker('node_replica'));
            $this->pump();
            self::assertCount(2, $this->server->children);
            [$replacement, $peer] = $this->registerWorker();
            try {
                $this->pump();
                $replacement->write();
                self::assertStringContainsString((new AgentStartDTO('node_replica'))->toJson() . "\n", socket_read($peer, 8192));
                self::assertSame($replacement, $this->roster->getAgent('node_replica')?->getWorkerClient());
                self::assertSame(1, $this->server->workerRestarts24h());
            } finally {
                $replacement->close();
                socket_close($peer);
            }
        } finally {
            $appClass->setValue(null, $previousApp);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function databaseOrders(): iterable
    {
        yield 'database swap' => [WorkerConstants::MESSAGE_DB_REHYDRATE, false];
        yield 'peer link opened' => [WorkerConstants::MESSAGE_DB_RE_READ, false];
        yield 'worker answered' => [WorkerConstants::MESSAGE_DB_RE_READ, true];
    }

    #[DataProvider('databaseOrders')]
    public function testIncidentNamesOnlyTheLastOrderSinceTheWorkersLastFrame(string $type, bool $answered): void
    {
        $this->client->noteOrderSent(WorkerConstants::MESSAGE_DB_REHYDRATE);
        $this->client->noteOrderSent($type);
        if ($answered) {
            $this->arrive(new WorkerPongDTO());
        }
        $this->tickAt(110);
        ob_start();
        try {
            $this->tickAt(160);
        } finally {
            $log = ob_get_clean();
        }
        $suffix = $answered ? '' : "; silent since the master's order {$type}";
        self::assertStringContainsString("(no declaration); hosting: ; starts unanswered: {$suffix}; SIGTERM, SIGKILL in 5s", $log);
        self::assertSame(['TERM'], $this->process->signals);
    }

    public function testBoundTimerObservesTheActualArmingEvenAfterNativeFiring(): void
    {
        $base = $this->startNativeClock();
        $this->client->attachEventLoop($this->loop, function (): void {
            $this->client->read();
            $this->client->onTick();
            $this->client->write();
        });
        $this->client->now = $base + 10;
        $this->pump();
        $wire = socket_read($this->peer, 8192);
        self::assertStringContainsString('{"type":"worker_ping"}', $wire);
        self::assertSame(1, substr_count($wire, 'worker_ping'));
        $this->client->now = $base + 66;
        $this->pump();
        self::assertSame([], $this->process->signals);
        self::assertSame($base + 126, $this->client->silenceWatch()->staleAt());
        $this->client->now = $base + 126;
        $this->pump();
        self::assertSame(['TERM'], $this->process->signals);
    }

    /** @return iterable<string, array{bool, bool, bool}> Order of reads, kind of the old child and upload activation */
    public static function lateRegistrations(): iterable
    {
        foreach ([false, true] as $replacementFirst) {
            foreach ([false, true] as $oldMonopolistic) {
                foreach ([false, true] as $uploads) {
                    $case = ($replacementFirst ? 'replacement first' : 'departed first')
                        . ($oldMonopolistic ? ', different kinds' : ', same kind') . ($uploads ? ', uploads' : ', no uploads');
                    yield $case => [$replacementFirst, $oldMonopolistic, $uploads];
                }
            }
        }
    }

    #[DataProvider('lateRegistrations')]
    public function testOnlyTheLaunchOccupyingTheSlotCanRegister(bool $replacementFirst, bool $oldMonopolistic, bool $uploads): void
    {
        $this->arrive(new WorkerLongOperationDTO('agent', 'copy', 300));
        $this->server->requestStart('waiting');
        $oldProcess = $this->server->launchChild($oldMonopolistic);
        [$old, $oldPeer] = $this->openWorker();
        [$replacement, $peer] = $this->openWorker();
        try {
            if ($uploads) {
                $sink = $this->createMock(UploadMemoryDeliverySink::class);
                $sink->expects(self::once())->method('onUploadSettings')->with(self::identicalTo($replacement), 256);
                $sink->expects(self::once())->method('discardUploadWorker')->with(self::identicalTo($replacement));
                $this->server->setUploadMemoryPoolSink($sink);
            }
            socket_write($oldPeer, $oldProcess->registration->toJson() . "\n"
                . (new WorkerLongOperationDTO('departed', 'stale work', 300))->toJson() . "\n"
                . (new WorkerUploadSettingsDTO(10))->toJson() . "\n");
            socket_shutdown($oldPeer, 1);
            // The pool must keep a second regular seat after this child leaves, whatever its kind.
            new ReflectionProperty(WorkerServer::class, 'minRegular')->setValue($this->server, 2);
            new ReflectionProperty(WorkerServer::class, 'maxRegular')->setValue($this->server, 2);
            $oldProcess->running = false;
            ($oldProcess->observeChild)();
            self::assertFalse($this->server->acceptsRegistration($oldProcess->registration));

            $this->pump();
            self::assertCount(3, $this->server->children);
            $newProcess = $this->server->children[2];
            self::assertSame($oldProcess->registration->workerIndex, $newProcess->registration->workerIndex);
            self::assertGreaterThan($oldProcess->registration->launch, $newProcess->registration->launch);
            socket_write($peer, $newProcess->registration->toJson() . "\n" . (new WorkerUploadSettingsDTO(256))->toJson() . "\n");
            if ($replacementFirst) {
                $replacement->read();
                $old->read();
            } else {
                $old->read();
                self::assertTrue($this->server->isAgentAwaitingWorker('waiting'));
                $replacement->read();
            }

            self::assertTrue($old->shouldClose());
            self::assertFalse($old->isRegistered());
            self::assertSame(0, $old->getWorkerIndex());
            self::assertFalse($old->hasPendingWrite());
            self::assertNull($old->busy());
            self::assertNull($old->silenceWatch()->pingAt());
            self::assertTrue($replacement->isRegistered());
            self::assertSame([spl_object_id($this->client) => 1, spl_object_id($replacement) => 2], $this->server->registrationSnapshot());
            $this->pump();
            $replacement->write();
            self::assertSame((new WorkerRegisteredDTO(2, false))->toJson() . "\n" . (new AgentStartDTO('waiting'))->toJson() . "\n",
                socket_read($peer, 8192));
            $round = $this->roster->openReHydrateRound(null, null, null, [ReHydrateRound::workerParticipant(2)], 300);
            socket_write($peer, (new WorkerSourceInterestDTO([], ['records'], 1))->toJson() . "\n"
                . (new WorkerRtSourceRegisteredDTO('waiting', ['owned']))->toJson() . "\n");
            $replacement->read();

            $this->server->dropClient($old);
            self::assertSame($replacement, $this->roster->getAgent('waiting')?->getWorkerClient());
            self::assertTrue($this->roster->rtNodeSourceMap()->owns('owned'));
            self::assertTrue($this->roster->workerReaderMap()->holds(AgentManagerDaemon::workerHolderId(2), SourceChange::KIND_DB, 'records'));
            self::assertNull($this->roster->pollReHydrateVerdict(100));
            socket_write($peer, (new WorkerDbReHydratedDTO($round, true))->toJson() . "\n");
            $replacement->read();
            self::assertTrue($this->roster->pollReHydrateVerdict(100)->complete);
            self::assertSame(1, $this->server->workerRestarts24h());

            $replacement->now = 110;
            $replacement->onTick();
            $replacement->now = 160;
            $replacement->onTick();
            self::assertSame(['TERM'], $newProcess->signals);
            self::assertSame([], $oldProcess->signals);
            $newProcess->running = false;
            ($newProcess->observeChild)();
            socket_shutdown($peer, 1);
            $replacement->read();
            $this->server->dropClient($replacement);
            $this->pump();
            self::assertCount(4, $this->server->children);
            self::assertSame(2, $this->server->children[3]->registration->workerIndex);
            self::assertSame(2, $this->server->workerRestarts24h());
        } finally {
            $old->close();
            $replacement->close();
            socket_close($oldPeer);
            socket_close($peer);
        }
    }

    public function testAnOldLinkCannotCondemnTheNextOccupantOfItsIndex(): void
    {
        $this->tickAt(110);
        $oldWake = $this->process->observeChild;
        $participant = ReHydrateRound::workerParticipant(1);
        $this->roster->openReHydrateRound(null, null, null, [$participant], 300);
        socket_write($this->peer, (new WorkerAgentStoppedDTO('final-report'))->toJson() . "\n");
        $this->process->running = false;
        $oldWake();
        $this->pump();
        self::assertCount(1, $this->server->children);
        self::assertNull($this->roster->pollReHydrateVerdict(160));
        $this->tickAt(160);
        self::assertFalse($this->client->silenceWatch()->isStopping());
        socket_shutdown($this->peer, 1);
        $this->client->read();
        self::assertSame(['final-report'], $this->roster->stopped);
        self::assertTrue($this->client->shouldClose());
        $this->server->dropClient($this->client);
        self::assertTrue($this->roster->pollReHydrateVerdict(160)->complete);

        $this->pump();
        self::assertCount(2, $this->server->children);
        [$replacement, $peer] = $this->registerWorker();
        try {
            $this->server->requestStart('hosted');
            $this->roster->openReHydrateRound(null, null, null, [$participant], 300);
            $oldWake();
            $this->client->close();
            $this->server->killSilentWorker($this->client);
            self::assertFalse($this->server->replaceSilentWorker($this->client));
            self::assertSame([], $this->server->children[1]->signals);
            self::assertSame($replacement, $this->roster->getAgent('hosted')?->getWorkerClient());
            self::assertNull($this->roster->pollReHydrateVerdict(160));
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testPipeFailureClosesTheRegisteredLinkBeforeReplacingItsProcess(): void
    {
        $this->server->requestStart('hosted');
        $this->process->failRead = true;
        ($this->process->observeChild)();
        self::assertNull($this->client->getSocket());
        self::assertFalse($this->roster->hasAgent('hosted'));
        $this->pump();
        self::assertCount(2, $this->server->children);
        self::assertSame(1, $this->server->workerRestarts24h());
        self::assertGreaterThan(0, $this->process->retiredObservations);
    }

    /** @return iterable<string, array{bool}> */
    public static function pipeEndings(): iterable
    {
        yield 'accepted EOF' => [true];
        yield 'peer remains open' => [false];
    }

    #[DataProvider('pipeEndings')]
    public function testPipeFailureFinishesOnlyTheAcceptedReportsBeforeReplacement(bool $eof): void
    {
        $this->server->requestStart('hosted');
        $participant = ReHydrateRound::workerParticipant(1);
        $this->roster->openReHydrateRound(null, null, null, [$participant], 300);
        $report = (new WorkerAgentStoppedDTO('report'))->toJson() . "\n";
        $last = (new WorkerAgentStoppedDTO('final-report'))->toJson() . "\n";
        socket_write($this->peer, str_repeat($report, 128) . $last);
        if ($eof) {
            socket_shutdown($this->peer, 1);
        }
        $this->client->read();
        self::assertCount(64, $this->roster->stopped);
        self::assertSame($eof, $this->client->unavailableForStart());

        $this->process->failRead = true;
        ($this->process->observeChild)();
        $this->server->requestStart('waiting');
        self::assertTrue($this->server->isAgentAwaitingWorker('waiting'));
        self::assertSame($this->client, $this->roster->getAgent('hosted')?->getWorkerClient());
        self::assertNull($this->roster->pollReHydrateVerdict(160));
        if (!$eof) {
            socket_write($this->peer, $report);
        }
        $this->client->read();
        self::assertCount(128, $this->roster->stopped);
        self::assertFalse($this->client->shouldClose());
        self::assertCount(1, $this->server->children);
        $this->client->read();
        self::assertSame([...array_fill(0, 128, 'report'), 'final-report'], $this->roster->stopped);
        self::assertTrue($this->client->shouldClose());
        $this->server->dropClient($this->client);
        self::assertTrue($this->roster->pollReHydrateVerdict(160)->complete);
        self::assertFalse($this->roster->hasAgent('hosted'));
        $this->pump();
        self::assertCount(2, $this->server->children);
        self::assertSame(1, $this->server->workerRestarts24h());
    }

    public function testObservedExitWithAnOpenProcessHandleLeavesAStartForTheReplacement(): void
    {
        $this->tickAt(110);
        $this->process->running = false;
        $this->process->drainingOutput = true;
        $this->tickAt(160);
        self::assertTrue($this->process->isInFlight());
        $observations = $this->process->statusReads;
        $this->server->requestStart('waiting');
        self::assertTrue($this->server->isAgentAwaitingWorker('waiting'));
        self::assertSame($observations, $this->process->statusReads);
        $this->arrive(new WorkerAgentStoppedDTO('final-report'));
        self::assertSame(['final-report'], $this->roster->stopped);
        $this->process->drainingOutput = false;
        socket_shutdown($this->peer, 1);
        $this->client->read();
        $this->server->dropClient($this->client);
        $this->pump();
        [$replacement, $peer] = $this->registerWorker();
        try {
            $this->pump();
            self::assertSame($replacement, $this->roster->getAgent('waiting')?->getWorkerClient());
            self::assertSame(1, $this->server->workerRestarts24h());
        } finally {
            $replacement->close();
            socket_close($peer);
        }
    }

    public function testDepartingRegularWorkerWithoutAPoolMinimumPromisesNoSeat(): void
    {
        new ReflectionProperty(WorkerServer::class, 'minRegular')->setValue($this->server, 0);
        $this->tickAt(110);
        $this->tickAt(160);
        $this->server->dropClient($this->client);
        try {
            $this->server->requestStart('no_seat');
            self::fail('A departing worker cannot promise a seat');
        } catch (NoSuitableWorkerException) {
            self::assertFalse($this->server->isAgentAwaitingWorker('no_seat'));
        }
        $this->client->now = 165;
        ($this->process->observeChild)();
        $this->pump();
        self::assertCount(1, $this->server->children);
        self::assertSame(0, $this->server->workerRestarts24h());
    }

    public function testEofAndShutdownAfterTermKeepTheOriginalEscalation(): void
    {
        $base = $this->startNativeClock();
        $this->tickAt($base + 10);
        ob_start();
        try {
            $this->tickAt($base + 65);
        } finally {
            $log = ob_get_clean();
        }
        self::assertStringContainsString('silent for 65s past its allowance (no declaration)', $log);
        socket_shutdown($this->peer, 1);
        $this->client->read();
        self::assertTrue($this->client->shouldClose());
        $this->server->dropClient($this->client);
        $this->server->prepareShutdown();
        self::assertSame(['TERM'], $this->process->signals);
        $this->client->now = $base + 70;
        $this->pump();
        self::assertSame(['TERM', 'KILL'], $this->process->signals);
        self::assertFalse($this->server->isReadyToShutdown());
        $this->process->running = false;
        ($this->process->observeChild)();
        self::assertTrue($this->server->isReadyToShutdown());
    }

    #[DataProvider('graceExitObservers')]
    public function testAnExitDuringGraceCancelsTheOldKillBeforeTheIndexIsReused(bool $processFirst): void
    {
        $this->tickAt(110);
        $this->tickAt(160);
        $oldWake = $this->process->observeChild;
        $participant = ReHydrateRound::workerParticipant(1);
        $this->roster->openReHydrateRound(null, null, null, [$participant], 300);
        socket_write($this->peer, (new WorkerAgentStoppedDTO('final-report'))->toJson() . "\n");
        socket_shutdown($this->peer, 1);
        $this->process->running = false;
        if ($processFirst) {
            $oldWake();
        }
        $this->tickAt(165);
        self::assertFalse($this->client->shouldClose());
        self::assertNull($this->client->silenceWatch()->killAt());
        self::assertCount(1, $this->server->children);
        self::assertNull($this->roster->pollReHydrateVerdict(165));
        $this->client->read();
        self::assertSame(['final-report'], $this->roster->stopped);
        self::assertTrue($this->client->shouldClose());
        $this->server->dropClient($this->client);
        self::assertTrue($this->roster->pollReHydrateVerdict(165)->complete);
        $this->pump();
        $this->client->now = 180;
        $oldWake();
        $this->server->killSilentWorker($this->client);
        self::assertSame(['TERM'], $this->process->signals);
        self::assertSame([], $this->server->children[1]->signals);
    }

    /** @return iterable<string, array{bool}> */
    public static function graceExitObservers(): iterable
    {
        yield 'process event first' => [true];
        yield 'kill deadline first' => [false];
    }

    public function testAProcessGetsItsFullGraceFromTheActualTerm(): void
    {
        $this->process->onTerm = function (): void {
            $this->client->now += 10;
        };
        $this->tickAt(110);
        $this->tickAt(160);
        $this->tickAt(174.99);
        self::assertSame(['TERM'], $this->process->signals);
        $this->tickAt(175);
        self::assertSame(['TERM', 'KILL'], $this->process->signals);
    }

    public function testOrdinaryShutdownOwnsAWorkerThatHasNotBeenCondemned(): void
    {
        $this->tickAt(110);
        $this->server->prepareShutdown();
        $this->tickAt(160);
        $this->tickAt(165);
        self::assertSame(['shutdown'], $this->process->signals);
        self::assertFalse($this->client->silenceWatch()->isStopping());
    }

    public function testLateMasterGivesAnExpiredDeclarationAFreshSilenceWindow(): void
    {
        $this->arrive(new WorkerLongOperationDTO('agent', 'copy', 20));
        $this->tickAt(110);
        $this->tickAt(185.01);
        self::assertSame([], $this->process->signals);
        self::assertSame(120.0, $this->client->busy()->untilMonotonic);
        $this->tickAt(245);
        self::assertSame([], $this->process->signals);
        $this->tickAt(245.02);
        self::assertSame(['TERM'], $this->process->signals);
    }

    public function testBusyRegularQueuesAStartAndAFreshFrameReleasesIt(): void
    {
        $this->arrive(new WorkerLongOperationDTO('agent', 'copy', 1e308));
        $revision = $this->server->rosterRevision();
        $this->tickAt(110);
        $this->tickAt(110 + 86400);
        $this->tickAt(111 + 86400);
        self::assertSame(8_640_000_000_000_000, $this->client->busy()->untilEpochMs);
        self::assertSame([], $this->process->signals);
        $this->server->requestStart('waiting');
        $this->pump();
        self::assertTrue($this->server->isAgentAwaitingWorker('waiting'));
        self::assertNull($this->server->placedWorkerId('waiting', null));
        socket_write($this->peer, '{"type":"worker_pong"}');
        $this->client->read();
        self::assertSame($revision, $this->server->rosterRevision());
        socket_write($this->peer, "\n");
        $this->client->read();
        $this->pump();
        self::assertNull($this->client->busy());
        self::assertGreaterThan($revision, $this->server->rosterRevision());
        self::assertSame(1, $this->server->placedWorkerId('waiting', null));
        self::assertCount(1, $this->server->children);
    }

    public function testHeldFrameCountsOnceAndReplayingItLeavesTheNewestDeclarationInPlace(): void
    {
        $this->client->setRtSyncStreamWake(static function (): void {});
        $stream = new RtSyncStreamChannel(function (RtSyncStreamFrame $frame): void {
            $this->arrive(new WorkerRtSyncStreamDTO($frame));
        }, static function (): void {});
        $stream->send(new RtSyncCreatedSignalData('notes', 'one', ['text' => 'hello']));
        self::assertTrue($this->client->rtSyncStream()->isReading());
        $this->arrive(new WorkerLongOperationDTO('agent', 'first', 100));
        $this->client->noteOrderSent(WorkerConstants::MESSAGE_DB_RE_READ);
        $this->arrive(new WorkerAgentStoppedDTO('held'));
        self::assertNull($this->client->busy());
        self::assertNull($this->client->silenceWatch()->lastOrder());
        self::assertSame([], $this->roster->stopped);
        $this->arrive(new WorkerLongOperationDTO('agent', 'second', 200), new WorkerLongOperationDTO('agent', 'third', 300));
        $busy = $this->client->busy();
        self::assertSame('third', $busy->what);
        $this->client->noteOrderSent(WorkerConstants::MESSAGE_DB_REHYDRATE);
        $this->client->now = 105;
        $channel = $this->client->rtSyncStream();
        for ($i = 0; $i < 32 && $channel->isReading(); ++$i) {
            $channel->pump(new RtWorkBudget());
        }
        self::assertFalse($channel->isReading());
        $this->client->read();
        self::assertSame(['held'], $this->roster->stopped);
        self::assertSame($busy, $this->client->busy());
        self::assertSame(WorkerConstants::MESSAGE_DB_REHYDRATE, $this->client->silenceWatch()->lastOrder());
        self::assertSame(110.0, $this->client->silenceWatch()->pingAt());
        $this->arrive(new WorkerPongDTO());
        self::assertNull($this->client->busy());
    }

    /** @return array{SilentWorkerClient, Socket} Registered connection and the worker end of its socket */
    private function registerWorker(): array
    {
        [$client, $peer] = $this->openWorker();
        socket_write($peer, $this->server->children[array_key_last($this->server->children)]->registration->toJson() . "\n");
        $client->read();
        return [$client, $peer];
    }

    /** @return array{SilentWorkerClient, Socket} Accepted connection before the master has read its registration */
    private function openWorker(): array
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$socket, $peer] = $pair;
        socket_set_nonblock($socket);
        socket_set_nonblock($peer);
        $client = new SilentWorkerClient($socket, $this->roster, $this->server);
        $this->server->acceptWorker($client);
        return [$client, $peer];
    }

    /** @return float Origin that puts every simulated native deadline in the monotonic past */
    private function startNativeClock(): float
    {
        $this->client->now = floor(hrtime(true) / 1e9) - 200;
        $this->arrive(new WorkerPongDTO());
        return $this->client->now;
    }

    private function arrive(WorkerDTO ...$frames): void
    {
        foreach ($frames as $frame) {
            socket_write($this->peer, $frame->toJson() . "\n");
        }
        $this->client->read();
    }

    private function tickAt(float $now): void
    {
        $this->client->now = $now;
        $this->client->onTick();
    }

    private function pump(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->loop->tick();
        }
    }
}

abstract class SilentWorkerTestHilos extends Hilos
{
    public const array AGENTS = ['node_replica' => [AgentRegistryKey::SCOPE => AgentScope::NODE]];
}

final class SilentWorkerClient extends WorkerClient
{
    public float $now = 100.0;

    public function pulseNow(): float
    {
        return $this->now;
    }
}

final class SilentWorkerRoster extends AgentManagerDaemon
{
    public array $stopped = [];

    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        return new class extends AbstractAgentDaemon {
            public function requiresMonopolisticProcess(): bool
            {
                return false;
            }
        };
    }

    public function handleWorkerRtSyncStream(RtSyncStreamOperation $operation, Closure $settled, ?SignalDispatch $origin = null): void
    {
        $settled(true, $origin);
    }

    public function handleAgentStopped(WorkerAgentStoppedDTO $dto): void
    {
        $this->stopped[] = $dto->agentId;
    }
}

final class SilentWorkerServer extends WorkerServer
{
    /** @var list<SilentWorkerProcess> */
    public array $children = [];

    public function requestStart(string $agentType): void
    {
        $this->startAgent($agentType);
    }

    public function acceptWorker(WorkerClient $client): void
    {
        $this->addClient($client);
    }

    public function launchChild(bool $monopolistic): SilentWorkerProcess
    {
        $this->startWorker($monopolistic);
        return $this->children[array_key_last($this->children)];
    }

    protected function createWorkerProcess(int $workerIndex, bool $isMonopolistic, int $launch): Process
    {
        $child = new SilentWorkerProcess(new WorkerRegisterDTO($workerIndex, $isMonopolistic, $launch));
        $this->children[] = $child;
        return $child;
    }

    protected function onStart(): void
    {
    }

    protected function publishProtectedModeAgentDiagnostics(): void
    {
    }
}

final class SilentWorkerProcess extends Process
{
    public bool $running = true;
    public int $statusReads = 0;
    public bool $drainingOutput = false;
    public bool $failRead = false;
    public array $signals = [];
    public int $retiredObservations = 0;
    public Closure $observeChild;
    public ?Closure $onTerm = null;

    public function __construct(public readonly WorkerRegisterDTO $registration)
    {
    }

    public function attachEventLoop(EventLoop $loop, callable $onReady): void
    {
        $this->observeChild = $onReady(...);
        parent::attachEventLoop($loop, $onReady);
    }

    public function getStatus(): array
    {
        ++$this->statusReads;
        if (!$this->running) {
            new ReflectionProperty(Process::class, 'exitObserved')->setValue($this, true);
        }
        return [self::STATUS_RUNNING => $this->running];
    }

    public function isInFlight(): bool
    {
        return $this->running || $this->drainingOutput;
    }

    public function stopFromStatus(array $status): void
    {
        $this->recordSignal($status, 'TERM');
        $this->onTerm?->__invoke();
    }

    public function killFromStatus(array $status): void
    {
        $this->recordSignal($status, 'KILL');
    }

    private function recordSignal(array $status, string $signal): void
    {
        if ($status[self::STATUS_RUNNING]) {
            $this->signals[] = $signal;
        }
    }

    public function stop(?float $shutdownTimeout = null): void
    {
        $this->signals[] = 'shutdown';
    }

    public function tick(): void
    {
        if ($this->failRead) {
            throw new FailedToReadStdOutException('Worker output pipe failed');
        }
    }

    public function halt(): void
    {
        ++$this->retiredObservations;
    }

    public function __destruct()
    {
        $this->detachEventLoop();
    }
}
