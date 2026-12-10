<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Pages\Maintenance\AbstractHilosMaintenancePage;
use Hilos\ProtectedMode\DTO\ManualMaintenanceDisableSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenancePassDoneSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenancePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeWindowSignalData;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\Exception\ProtectedModeFreezeUnreadableException;
use Hilos\ProtectedMode\ManualMaintenanceOutcome;
use Hilos\ProtectedMode\ProtectedModeAdmissionConstants;
use Hilos\ProtectedMode\ProtectedModeClientNotifier;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use Hilos\ProtectedMode\ProtectedModeAgentRequest;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\ProtectedMode\StandaloneProtectedMode;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeWindowRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Drives the index agent's queued requests through the real single-node switch and RT actions.
 */
final class ManualMaintenanceIndexAgentIntegrationTest extends TestCase
{
    private string $logDirectory = '';

    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    private IntegrationManualIndexAgent $agent;

    private StandaloneProtectedMode $mode;

    protected function setUp(): void
    {
        $this->logDirectory = (string)tempnam(sys_get_temp_dir(), 'hilos-manual-index');
        unlink($this->logDirectory);
        mkdir($this->logDirectory);
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->logDirectory . '/daemon.log');

        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = new ClusterContext();
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = new IntegrationManualRtContext();
        Hilos::$rt->configure();
        Hilos::$rt->mountFeatureRuntime([]);
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);

        $this->agent = new IntegrationManualIndexAgent();
        $this->mode = new StandaloneProtectedMode(new DaemonProtectedModeExecutor());
    }

    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        Hilos::$rt = null;
        Hilos::$sr = null;
        Hilos::$browser = null;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$env = $this->previousEnv;
        putenv(EnvConstants::DAEMON_LOG_FILE->name);

        foreach ((array)glob($this->logDirectory . '/*') as $leftover) {
            unlink((string)$leftover);
        }
        rmdir($this->logDirectory);

        parent::tearDown();
    }

    public function testBrowserEntryPassAndExitFollowTheQueuedSignalAndRuntimeRound(): void
    {
        $outcomes = [];
        $reply = static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };

        $this->agent->enable('browser-key', 'session-hash', $reply);
        $enable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->assertSame([], $outcomes);

        $this->driveModeRequest($enable);
        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $row?->phase);
        $this->assertSame(ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, $row?->entryMode);
        $this->assertSame(ProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE, $row?->operation);
        $this->assertSame('browser-key', $row?->initiatorAcceptKey);
        $this->assertSame('session-hash', $row?->initiatorSessionTokenHash);
        $this->assertSame(HilosAgentType::HILOS_INDEX, $row?->initiatorAgentType);
        $this->assertSame(ManualMaintenanceOutcome::SUCCEEDED, $outcomes[0]->status);
        $this->assertFileExists($this->logDirectory . '/' . ProtectedModeFreezeStore::FILE_NAME);

        $this->agent->mint($reply);
        $pass = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_PASS);
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $pass);
        $this->assertCount(1, $outcomes);
        $this->mode->requestPass($pass);
        $this->agent->onTick();
        $this->assertSame(ManualMaintenanceOutcome::SUCCEEDED, $outcomes[1]->status);
        $this->assertSame(
            hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, (string)$outcomes[1]->pass),
            $row?->passHashes[0],
        );

        Hilos::$rt->hilosProtectedModeRuntime->actions->admitSession('other-admin-session');
        Hilos::$browser = new IdentityTestBrowser(7, true);
        $notifier = $this->createMock(ProtectedModeClientNotifier::class);
        $notifier->expects($this->once())->method('notifyProtectedModeState')->with(
            $this->callback(static fn(ProtectedModeStateSignalData $state): bool => !$state->active),
            null,
            null,
        );
        Hilos::$cluster->registerProtectedModeClientNotifier($notifier);
        $ask = new ManualMaintenanceDisableSignalData(
            'other-admin-browser', 'other-admin-session', 'browser-disable', HilosSignalConstants::MAINTENANCE_DISABLE,
            HilosSignalConstants::MAINTENANCE_DISABLE_DONE, 'Maintenance is off — pages are reloading',
        );
        $this->agent->onSignalAgent(
            new AgentSignalData(ManualMaintenanceDisableSignalData::fromArray($ask->toArray())),
            'agent/hilos_index', HilosSignalConstants::MAINTENANCE_AGENT_DISABLE,
        );
        $disable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $this->agent->onTick();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal(), 'No done before inactive');
        $this->driveModeRequest($disable);
        $this->agent->onTick();
        $this->assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $row?->phase);
        $this->assertSame([], $row?->passHashes);
        $this->assertSame([], $row?->admittedSessionTokenHashes);
        $this->assertSame([], $row?->circleSessionTokenHashes);
        $this->assertFalse($row?->locksOut('visitor', 'visitor-session'));
        $this->assertFileDoesNotExist($this->logDirectory . '/' . ProtectedModeFreezeStore::FILE_NAME);
        $done = $this->nextRequest(SignalTypeConstants::AGENT_SIGNAL);
        $this->assertInstanceOf(HandoverAnswerSignalData::class, $done?->data);
        $this->assertSame('browser-disable', $done->data->requestId);
        $this->assertNull($done->data->error);
        $this->assertArrayNotHasKey('sessionHash', $done->data->toArray());
    }

    #[DataProvider('codeInvalidation')]
    public function testBrowserCodeTraversesTheOwnerAndAdmitsTwoSessionsUntilInvalidated(bool $restart): void
    {
        Hilos::$browser = new IdentityTestBrowser(7, true);
        $sessionHash = ProtectedModeRuntime::hashSessionToken('browser-session');
        $this->agent->enable('browser-key', $sessionHash, static function (ManualMaintenanceOutcome $outcome): void {
        });
        $this->driveModeRequest($this->nextRequest(SignalTypeConstants::PROTECTED_MODE_ENABLE));
        $ask = new ManualMaintenancePassSignalData(
            'browser-key', $sessionHash, 'browser-pass', HilosSignalConstants::MAINTENANCE_PASS,
            HilosSignalConstants::MAINTENANCE_PASS_DONE, 'Code issued',
        );
        $this->agent->onSignalAgent(
            new AgentSignalData(ManualMaintenancePassSignalData::fromArray($ask->toArray())),
            'agent/hilos_index', HilosSignalConstants::MAINTENANCE_AGENT_PASS,
        );
        $mint = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_PASS);
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $mint);
        $this->agent->onTick();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal(), 'No done before the hash lands');
        $this->mode->requestPass($mint);
        $this->agent->onTick();
        $done = $this->nextRequest(SignalTypeConstants::AGENT_SIGNAL);
        $this->assertInstanceOf(ManualMaintenancePassDoneSignalData::class, $done->data);
        $page = new IntegrationManualMaintenancePage($this->agent);
        $page->onSignalAgent(
            new AgentSignalData(ManualMaintenancePassDoneSignalData::fromArray($done->data->toArray())),
            'agent/hilos_index', HilosSignalConstants::MAINTENANCE_PASS_DONE,
        );
        $ack = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(SignalConstants::ACTION_SUCCESS, $ack?->signalName->getName());
        $this->assertInstanceOf(WebSocketSignalData::class, $ack->data);
        $this->assertSame('browser-key', $ack->data->targetAcceptKey);
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $ack->data->data);
        $this->assertSame('browser-pass', $ack->data->data->requestId);
        $code = $ack->data->data->reply['pass'];
        $this->assertSame($mint->passHash, hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $code));
        $this->assertSame([$mint->passHash], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
        $this->assertStringNotContainsString($code, json_encode(Hilos::$rt->hilosProtectedModeRuntime->toArray()));
        $this->assertStringNotContainsString(
            $code, file_get_contents($this->logDirectory . '/' . ProtectedModeFreezeStore::FILE_NAME),
        );
        foreach (['second-session', 'third-session'] as $session) {
            $this->mode->requestAdmit($mint->passHash, $session);
            $this->assertFalse(Hilos::$rt->hilosProtectedModeRuntime->locksOut('other-browser', $session));
            $this->assertSame([$mint->passHash], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
        }
        if ($restart) {
            $this->restartTheNode();
            $this->assertSame(ProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
            $this->assertTrue(Hilos::$rt->hilosProtectedModeRuntime->locksOut('other-browser', 'second-session'));
        } else {
            $this->agent->disable(static function (ManualMaintenanceOutcome $outcome): void {
            });
            $this->driveModeRequest($this->nextRequest(SignalTypeConstants::PROTECTED_MODE_DISABLE));
            $this->agent->onTick();
            $this->assertSame(ProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
        }
        $this->assertSame([], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
        $this->assertSame([], Hilos::$rt->hilosProtectedModeRuntime->admittedSessionTokenHashes);
    }

    public static function codeInvalidation(): array
    {
        return [[false], [true]];
    }

    public function testBrowserDisableCannotChangeARestoreWindow(): void
    {
        Hilos::$browser = new IdentityTestBrowser(7, true);
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterActivating(
            new ProtectedModeQuiesceData('restore', HilosAgentType::HILOS_INDEX, null, null, 'session-hash'),
            'browser-key',
        );
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerifying();
        $before = Hilos::$rt->hilosProtectedModeRuntime->toArray();
        while (Hilos::$sr->getNextQueuedSignal() !== null) {
            continue;
        }
        $this->agent->onSignalAgent(new AgentSignalData(new ManualMaintenanceDisableSignalData(
            'browser-key', 'session-hash', 'restore-refused', HilosSignalConstants::MAINTENANCE_DISABLE,
            HilosSignalConstants::MAINTENANCE_DISABLE_DONE, null,
        )), 'agent/hilos_index', HilosSignalConstants::MAINTENANCE_AGENT_DISABLE);
        $done = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(HilosSignalConstants::MAINTENANCE_DISABLE_DONE, $done?->signalName->getName());
        $this->assertSame('the current window is not manual maintenance', $done?->data->data->error);
        $this->assertNull($this->nextRequest(SignalTypeConstants::PROTECTED_MODE_DISABLE));
        $this->assertSame($before, Hilos::$rt->hilosProtectedModeRuntime->toArray());
    }

    public function testCliEntryRecordsNoBrowserAndRepeatIsRefusedBeforeTheCore(): void
    {
        $outcomes = [];
        $reply = static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };

        $this->agent->enable('', null, $reply);
        $enable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->driveModeRequest($enable);

        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertSame('', $row?->initiatorAcceptKey);
        $this->assertNull($row?->initiatorSessionTokenHash);

        $this->agent->enable('', null, $reply);
        $this->assertSame(ManualMaintenanceOutcome::REFUSED, $outcomes[1]->status);
        $this->assertStringContainsString('already active', (string)$outcomes[1]->reason);
        $this->assertNull($this->nextRequest(SignalTypeConstants::PROTECTED_MODE_ENABLE));
    }

    public function testCommandChannelExecutesLiveSingleServerCycle(): void
    {
        $this->agent->onSignalCommand(new CommandRequestDTO('cli-enable', CliCommands::MAINTENANCE_ENABLE, []), '', '');
        $enable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->driveModeRequest($enable);

        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $row?->phase);
        $this->assertSame(ProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE, $row?->operation);
        $this->assertSame('', $row?->initiatorAcceptKey);
        $this->assertNull($row?->initiatorSessionTokenHash);

        $reply1 = $this->nextRequest(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $reply1);
        $this->assertTrue($reply1->isOk());
        $this->assertSame('cli-enable', $reply1->correlationId);
        $this->assertSame(['phase' => 'verifying'], $reply1->payload);

        $this->agent->onSignalCommand(new CommandRequestDTO('cli-pass', CliCommands::MAINTENANCE_PASS, []), '', '');
        $pass = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_PASS);
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $pass);
        $this->mode->requestPass($pass);
        $this->agent->onTick();

        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertContains($pass->passHash, $row?->passHashes);

        $reply2 = $this->nextRequest(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $reply2);
        $this->assertTrue($reply2->isOk());
        $this->assertSame('cli-pass', $reply2->correlationId);
        $this->assertSame('verifying', $reply2->payload['phase']);
        $this->assertSame(
            $pass->passHash,
            hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, (string)$reply2->payload['pass']),
        );

        $this->agent->onSignalCommand(new CommandRequestDTO('cli-disable', CliCommands::MAINTENANCE_DISABLE, []), '', '');
        $disable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $this->driveModeRequest($disable);
        $this->agent->onTick();

        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $row?->phase);

        $reply3 = $this->nextRequest(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $reply3);
        $this->assertTrue($reply3->isOk());
        $this->assertSame('cli-disable', $reply3->correlationId);
        $this->assertSame(['phase' => 'inactive'], $reply3->payload);
    }

    /**
     * @param string $command CLI request issued under the freeze
     * @param string $signalType Queued window contribution
     * @param string $phase Phase before dispatch
     * @param string $waitProperty Agent timestamp for the armed command wait
     */
    #[TestWith([
        CliCommands::MAINTENANCE_PASS,
        SignalTypeConstants::PROTECTED_MODE_PASS,
        ProtectedModeRuntime::PHASE_VERIFYING,
        'manualMaintenanceSince',
    ])]
    #[TestWith([
        CliCommands::PROTECTED_MODE_TEST_LEAVE,
        SignalTypeConstants::PROTECTED_MODE_VERIFY,
        ProtectedModeRuntime::PHASE_ACTIVE,
        'protectedModeTestSince',
    ])]
    public function testIndexCommandExpiresWhileWaitingForRt(string $command, string $signalType, string $phase, string $waitProperty): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $entry = $command === CliCommands::MAINTENANCE_PASS
            ? new CommandRequestDTO('cli-enter', CliCommands::MAINTENANCE_ENABLE, [])
            : new CommandRequestDTO('cli-enter', CliCommands::PROTECTED_MODE_TEST_ENTER, [
                ProtectedModeCommandConstants::FIELD_OPERATION => 'acceptance_probe',
            ]);
        $this->agent->onSignalCommand($entry, '', '');
        $enable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->driveModeRequest($enable);
        if ($phase === ProtectedModeRuntime::PHASE_ACTIVE) {
            $this->mode->onRosterStopped();
        }
        $entered = $this->nextRequest(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $entered);
        $this->assertTrue($entered->isOk());

        $this->agent->onSignalCommand(new CommandRequestDTO('cli-window', $command, []), '', '');
        $contribution = $this->nextRequest($signalType);
        $this->assertInstanceOf(ProtectedModeWindowSignalData::class, $contribution);
        $wait = new ReflectionProperty(AbstractHilosIndexAgent::class, $waitProperty);
        $since = $wait->getValue($this->agent);
        $deadline = (int)(($since + CommandChannelWindows::AGENT_WAIT_SECONDS) * TimeConstants::MS_PER_SECOND);
        $request = WorkerProtectedModeWindowRequestDTO::forSignal($contribution, 1);
        $line = rtrim(WorkerDaemonClient::encodeLine($request), "\n");

        $client = new ReflectionClass(IntegrationManualDeadlineWorkerClient::class)->newInstanceWithoutConstructor();
        $client->nowMs = $deadline - 1;
        $client->setRtSyncStreamWake(static function (): void {});
        $receive = new ReflectionMethod(WorkerClient::class, 'processMessage');
        $stream = new WorkerRtSyncStreamDTO(RtSyncStreamFrame::skip(str_repeat('a', 32), 1));
        $receive->invoke($client, $stream->toJson());
        $receive->invoke($client, $line);
        $this->assertTrue($client->rtSyncStream()->isReading());
        $this->assertSame($line . "\n", new ReflectionProperty(WorkerClient::class, 'heldForRtSyncStream')->getValue($client));

        $wait->setValue($this->agent, $since - CommandChannelWindows::AGENT_WAIT_SECONDS - 1);
        $this->agent->onTick();
        $reply = $this->nextRequest(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame('cli-window', $reply->correlationId);
        $this->assertFalse($reply->isOk());
        $this->assertStringContainsString(
            'within ' . CommandChannelWindows::AGENT_WAIT_SECONDS . 's',
            $reply->payload[CommandConstants::FIELD_MESSAGE],
        );

        $client->nowMs = $deadline;
        $client->rtSyncStream()->pump(new RtWorkBudget());
        new ReflectionMethod(WorkerClient::class, 'processReadBuffer')->invoke($client);

        $outcomes = [];
        $bytes = new ReflectionProperty(WorkerClient::class, 'writeBuffer')->getValue($client);
        foreach (explode("\n", trim($bytes)) as $answer) {
            $frame = WorkerDTO::factoryWorkerDTO($answer);
            if ($frame instanceof ProtectedModeWindowOutcomeDTO) {
                $outcomes[] = [$frame->requestId, $frame->outcome];
            }
        }
        $this->assertSame([[1, DeliveryOutcome::Expired]], $outcomes);
        $this->assertSame($phase, Hilos::$rt->hilosProtectedModeRuntime->phase);
        $this->assertSame([], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
        $this->assertSame($deadline, $request->deadlineAtMs);
    }

    public function testATestFreezeOutlivesARestartAndIsOpenedByItsInitiator(): void
    {
        // The scenario reproduced live on 07.10.2026 (HIL-1510): enter, the master dies, and the open
        // that follows was dropped as "no freeze is active here" - the file was the only way out.
        $this->agent->onSignalCommand(new CommandRequestDTO('cli-enter', CliCommands::PROTECTED_MODE_TEST_ENTER, [
            ProtectedModeCommandConstants::FIELD_OPERATION => 'acceptance_probe',
        ]), '', '');
        $enable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->driveModeRequest($enable);
        // No worker server here to walk the roster, so its stop is reported the way it reports one.
        $this->mode->onRosterStopped();

        $entered = $this->nextRequest(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $entered);
        $this->assertTrue($entered->isOk());
        $this->assertFileExists($this->logDirectory . '/' . ProtectedModeFreezeStore::FILE_NAME);

        $this->restartTheNode();
        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $row?->phase);
        $this->assertSame('acceptance_probe', $row?->operation);

        $this->agent->onSignalCommand(new CommandRequestDTO('cli-open', CliCommands::PROTECTED_MODE_TEST_OPEN, []), '', '');
        $disable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $this->driveModeRequest($disable);
        $this->agent->onTick();

        $this->assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $row?->phase);
        $opened = $this->nextRequest(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $opened);
        $this->assertTrue($opened->isOk());
        $this->assertSame('cli-open', $opened->correlationId);
        $this->assertSame(['phase' => 'inactive'], $opened->payload);
        $this->assertFileDoesNotExist($this->logDirectory . '/' . ProtectedModeFreezeStore::FILE_NAME);
    }

    public function testAManualWindowOutlivesARestartAndIsDrivenFromTheConsole(): void
    {
        // The window comes back empty - the restart burned its passes and its circle - and the console
        // that opened it gets in again by a new code and closes it.
        $this->agent->onSignalCommand(new CommandRequestDTO('cli-enable', CliCommands::MAINTENANCE_ENABLE, []), '', '');
        $enable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->driveModeRequest($enable);
        $this->assertFileExists($this->logDirectory . '/' . ProtectedModeFreezeStore::FILE_NAME);

        $this->restartTheNode();
        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertSame(ProtectedModeRuntime::PHASE_VERIFYING, $row?->phase);
        $this->assertSame(ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, $row?->entryMode);

        $this->agent->onSignalCommand(new CommandRequestDTO('cli-pass', CliCommands::MAINTENANCE_PASS, []), '', '');
        $pass = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_PASS);
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $pass);
        $this->mode->requestPass($pass);
        $this->agent->onTick();

        $this->assertSame([$pass->passHash], $row?->passHashes);
        $minted = $this->nextRequest(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $minted);
        $this->assertTrue($minted->isOk());
        $this->assertSame('cli-pass', $minted->correlationId);

        $this->agent->onSignalCommand(new CommandRequestDTO('cli-disable', CliCommands::MAINTENANCE_DISABLE, []), '', '');
        $disable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $this->driveModeRequest($disable);
        $this->agent->onTick();

        $this->assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $row?->phase);
        $closed = $this->nextRequest(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $closed);
        $this->assertTrue($closed->isOk());
        $this->assertSame(['phase' => 'inactive'], $closed->payload);
        $this->assertFileDoesNotExist($this->logDirectory . '/' . ProtectedModeFreezeStore::FILE_NAME);
    }

    public function testBrowserStartedManualWindowReturnsEmptyAfterRestart(): void
    {
        $reply = static function (ManualMaintenanceOutcome $outcome): void {
        };
        $this->agent->enable('browser-key', 'session-hash', $reply);
        $enable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);
        $this->driveModeRequest($enable);
        $this->assertSame('session-hash', Hilos::$rt?->hilosProtectedModeRuntime?->initiatorSessionTokenHash);

        $this->restartTheNode();
        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertNull($row?->initiatorSessionTokenHash);
        $this->assertTrue($row?->locksOut('browser-key', 'session-hash'));

        $this->agent->onSignalCommand(new CommandRequestDTO('cli-pass', CliCommands::MAINTENANCE_PASS, []), '', '');
        $pass = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_PASS);
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $pass);
        $this->mode->requestPass($pass);
        $this->agent->onTick();
        $this->assertSame([$pass->passHash], $row?->passHashes);

        $this->agent->onSignalCommand(new CommandRequestDTO('cli-disable', CliCommands::MAINTENANCE_DISABLE, []), '', '');
        $disable = $this->nextRequest(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $this->driveModeRequest($disable);
        $this->agent->onTick();
        $this->assertSame(ProtectedModeRuntime::PHASE_INACTIVE, $row?->phase);
    }

    /**
     * Restarts the node: the memory goes and the freeze file stays, as when a master dies under a freeze.
     *
     * Everything the process held is built anew - the runtime, the queue, the cluster context, the
     * index agent and the switch - and what comes back is what {@see DaemonManager} brings up over
     * it: the body of its restore at the end of boot, which mounts the freeze row, makes this
     * process its writer and puts the file back on it, and then the switch its run builds, which
     * adopts the row.
     *
     * @throws EnvException When the daemon log path the freeze is stored beside cannot be read
     * @throws ProtectedModeFreezeUnreadableException When the freeze left on disk cannot be read
     * @throws RtActionsCollectionNameNullException When the freeze row has no collection name to sync under
     * @throws RtTruthSourceWriteNotAllowedException When this process may not write the freeze row
     */
    private function restartTheNode(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        Hilos::$sr = new SignalRouter();
        Hilos::$cluster = new ClusterContext();
        Hilos::$rt = new IntegrationManualRtContext();
        Hilos::$rt->configure();
        Hilos::$rt->mountFeatureRuntime([]);
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);

        $row = new ProtectedModeFreezeStore()->load();
        if ($row === null) {
            $this->fail('The node went down under no freeze: nothing was left on disk.');
        }
        Hilos::$rt->hilosProtectedModeRuntime?->actions->restoreFromDisk($row);

        $this->agent = new IntegrationManualIndexAgent();
        $this->mode = new StandaloneProtectedMode(new DaemonProtectedModeExecutor());
        $this->mode->adoptStandingFreeze();
    }

    /**
     * Hands the queued continuation to the switch and returns its actual result to the same agent.
     *
     * @param ProtectedModeEnableSignalData|ProtectedModeDisableSignalData $request Original agent signal
     */
    private function driveModeRequest(ProtectedModeEnableSignalData|ProtectedModeDisableSignalData $request): void
    {
        $agent = $this->agent;
        $pending = $agent->takeProtectedModeRequest($request);
        $this->assertInstanceOf(ProtectedModeAgentRequest::class, $pending);
        $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use ($agent, $pending): void {
            $agent->deliverProtectedModeOutcome($pending, new ProtectedModeRequestOutcome(
                $outcome->outcome,
                $outcome->reason === null ? null : new DeliveryRefusal($outcome->reason, $outcome->until),
            ));
        }, deadlineAtMs: $pending->deadlineAtMs);
        $reply->defer();
        if ($request instanceof ProtectedModeEnableSignalData) {
            $this->mode->requestEnable($request, $pending->deadlineAtMs, $reply);
        } else {
            $this->mode->requestDisable($request, $pending->deadlineAtMs, $reply);
        }
        $reply->returned();
    }

    /**
     * @param string $type Queued signal type to consume
     * @return mixed First matching payload, or null
     */
    private function nextRequest(string $type): mixed
    {
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalType->getType() === $type) {
                return $signal->data;
            }
        }

        return null;
    }
}

/** Index agent exposed to the integration test's transport adapter. */
final class IntegrationManualIndexAgent extends AbstractHilosIndexAgent
{
    /**
     * @param ?string $agentIndex Agent index, null for the singleton
     */
    public function __construct(?string $agentIndex = null)
    {
        $this->agentIndex = $agentIndex;
    }

    /**
     * @param string $acceptKey Browser accept key, empty for CLI
     * @param ?string $sessionHash Browser session hash, null for CLI
     * @param Closure(ManualMaintenanceOutcome):void $reply Result receiver
     */
    public function enable(string $acceptKey, ?string $sessionHash, Closure $reply): void
    {
        $this->enableManualMaintenance($acceptKey, $sessionHash, $reply);
    }

    /**
     * @param Closure(ManualMaintenanceOutcome):void $reply Result receiver
     */
    public function disable(Closure $reply): void
    {
        $this->disableManualMaintenance($reply);
    }

    /**
     * @param Closure(ManualMaintenanceOutcome):void $reply Result receiver
     */
    public function mint(Closure $reply): void
    {
        $this->mintManualMaintenancePass($reply);
    }
}

/** Runtime context with the framework protected-mode singleton mounted. */
final class IntegrationManualRtContext extends RtContext
{
    public function configure(): void
    {
        $connections = IntegrationManualConnections::init();
        $connections->add(IntegrationManualConnection::create('browser-key', 7, 'browser-session'));
        $this->_stateCollections[IntegrationManualConnections::RT_COLLECTION] = $connections;
    }
}

final class IntegrationManualMaintenancePage extends AbstractHilosMaintenancePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class IntegrationManualConnections extends HilosSessionConnections
{
    public const string RT_COLLECTION = 'integrationManualConnections';
    public const string STATE_CLASS = IntegrationManualConnection::class;
}

final class IntegrationManualConnection extends HilosSessionConnection
{
    /** This fixture adds no fields. */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $row No fixture fields */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /** @return array<string, mixed> No fixture fields */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $diff No fixture fields */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/** Lets the test advance the master's window dispatch time while RT holds the request. */
final class IntegrationManualDeadlineWorkerClient extends WorkerClient
{
    public int $nowMs;

    /** @return int Epoch milliseconds at this test's dispatch boundary */
    protected function protectedModeWindowNowMs(): int
    {
        return $this->nowMs;
    }
}
