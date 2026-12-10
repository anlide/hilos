<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\ProtectedMode;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\ProtectedModeOperatorTrait;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\MaintenanceRestoreControlDoneSignalData;
use Hilos\ProtectedMode\DTO\MaintenanceRestoreControlSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\ProtectedModeMesh;
use Hilos\ProtectedMode\ProtectedModeExecutor;
use Hilos\ProtectedMode\ProtectedModeAdmissionConstants;
use Hilos\ProtectedMode\ProtectedModeAgentRequest;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;
use Hilos\ProtectedMode\StandaloneProtectedMode;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Actions\Item\ProtectedModeRuntimeActions;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeWindowRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Unit tests for the operator half of the verification window (HIL-481).
 *
 * These three commands are the only way back out of a freeze now that a finished restore stops
 * lifting one by itself, so what is checked here is what an operator at a terminal must be able
 * to rely on: that a refusal states its reason instead of timing out, that success means the row
 * really moved, and above all that the minted pass reaches the terminal and nothing else - the
 * signal carries its hash, and the agent hands the clear value back only once the row confirms.
 *
 * The mint answers to a second name as well (HIL-616), and so does the close (HIL-704): the test
 * path's, whose carrier is a different initiator. It is the same handler behind both, which is
 * what these cases pin - a separate name must not become a separate set of rules.
 */
final class ProtectedModeOperatorTest extends TestCase
{
    private const string INITIATOR_TYPE = 'operator-test-initiator';

    /** @var string Reply signal the test ask names, distinct from the production constant */
    private const string REPLY_SIGNAL = 'page_restore_control_done';

    /** @var ?EnvAccessor Env accessor to restore after the test */
    private ?EnvAccessor $previousEnv = null;

    /** @var ?ClusterContext Cluster context to restore after the test */
    private ?ClusterContext $previousCluster = null;

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;
        Hilos::$sr = new SignalRouter();
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = new ClusterContext();
    }

    protected function tearDown(): void
    {
        RtStaleness::reset();
        RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
        Hilos::$sr = null;
        Hilos::$rt = null;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;

        parent::tearDown();
    }

    public function testAPassTravelsAsAHashAndComesBackClearOnlyOnceTheRowHoldsIt(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_PASS));

        $sent = $this->nextPassRequest();
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $sent);
        $this->assertSame([], $this->replies(), 'The pass is not handed over before the row holds it.');

        $agent->onTick();
        $this->assertSame([], $this->replies(), 'A pass that has not landed yet is not an answer.');

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, [$sent->passHash]);
        $agent->onTick();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);

        $pass = (string)$reply->payload[ProtectedModeCommandConstants::FIELD_PASS];
        $this->assertNotSame('', $pass, 'The operator terminal is the only place the key exists.');
        $this->assertSame(
            hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $pass),
            $sent->passHash,
            'What travelled to the daemon must be the hash of exactly the key handed back.',
        );
        $this->assertNotSame($pass, $sent->passHash, 'The clear key must never ride the signal.');
    }

    public function testTwoPassesAreDifferentKeys(): void
    {
        // The circle size is the operator's business: calling it again mints another, and two
        // verifiers sharing one key would make the count of outstanding passes a lie.
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_PASS));
        $first = $this->nextPassRequest()?->passHash;
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, [(string)$first]);
        $agent->onTick();
        $this->replies();

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_PASS));
        $second = $this->nextPassRequest()?->passHash;

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotSame($first, $second);
    }

    public function testAPassThatNeverLandsExpiresWithItsReason(): void
    {
        // The core drops a pass against the wrong phase by logging a warning and replying to
        // nobody, so without this window the operator would read a mute timeout.
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_PASS));
        $this->nextPassRequest();

        $agent->onTick();
        $this->assertSame([], $this->replies(), 'The window has not run out yet.');

        $agent->ageProtectedModeOperatorWait();
        $agent->onTick();

        $this->assertRefused($this->singleReply(), 'record the pass');
    }

    #[TestWith([CliCommands::PROTECTED_MODE_PASS, ProtectedModePassSignalData::class])]
    #[TestWith([CliCommands::PROTECTED_MODE_CLOSE, ProtectedModeRefreezeSignalData::class])]
    public function testAnOperatorRequestExpiresWhileWaitingForRt(string $command, string $payloadClass): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $executor = $this->createMock(ProtectedModeExecutor::class);
        $executor->expects($this->never())->method('enterActivating');
        $mode = new StandaloneProtectedMode($executor);
        $mode->adoptStandingFreeze();
        Hilos::$cluster->registerProtectedMode($mode);

        $agent = new OperatorTestAgent(null);
        $agent->handle($this->request($command));
        $payload = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf($payloadClass, $payload);
        $request = WorkerProtectedModeWindowRequestDTO::forSignal($payload, 1);
        $line = rtrim(WorkerDaemonClient::encodeLine($request), "\n");
        $received = WorkerDTO::factoryWorkerDTO($line);

        $client = new ReflectionClass(OperatorDeadlineWorkerClient::class)->newInstanceWithoutConstructor();
        $client->nowMs = TimeHelper::nowMs();
        $client->setRtSyncStreamWake(static function (): void {});
        $receive = new ReflectionMethod(WorkerClient::class, 'processMessage');
        $stream = new WorkerRtSyncStreamDTO(RtSyncStreamFrame::skip(str_repeat('a', 32), 1));
        $receive->invoke($client, $stream->toJson());
        $receive->invoke($client, $line);
        $this->assertTrue($client->rtSyncStream()->isReading());
        $this->assertSame($line . "\n", new ReflectionProperty(WorkerClient::class, 'heldForRtSyncStream')->getValue($client));

        $operatorSince = new ReflectionProperty(OperatorTestAgent::class, 'protectedModeOperatorSince')->getValue($agent);
        $deadline = (int)(($operatorSince + CommandChannelWindows::AGENT_WAIT_SECONDS) * TimeConstants::MS_PER_SECOND);
        $this->assertInstanceOf(WorkerProtectedModeWindowRequestDTO::class, $received);
        $this->assertSame($deadline, $received->deadlineAtMs);
        $this->assertLessThan($deadline, $client->nowMs);
        $agent->ageProtectedModeOperatorWait();
        $agent->onTick();
        $this->assertSame(CommandConstants::STATUS_ERROR, $this->singleReply()->status);

        $client->nowMs = $deadline;
        $client->rtSyncStream()->pump(new RtWorkBudget());
        new ReflectionMethod(WorkerClient::class, 'processReadBuffer')->invoke($client);

        $outcomes = [];
        $bytes = new ReflectionProperty(WorkerClient::class, 'writeBuffer')->getValue($client);
        foreach (explode("\n", trim($bytes)) as $reply) {
            $frame = WorkerDTO::factoryWorkerDTO($reply);
            if ($frame instanceof ProtectedModeWindowOutcomeDTO) {
                $outcomes[] = [$frame->requestId, $frame->outcome];
            }
        }
        $this->assertSame([[1, DeliveryOutcome::Expired]], $outcomes);
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
        $this->assertSame([], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
    }

    public function testTheTestNameMintsThroughTheVerySamePath(): void
    {
        // The whole reason a second name exists: a driven freeze is initiated by an agent the
        // operator's command does not belong to, so the test path needs its own name - and must
        // not get its own mint. Same request, same hash, same wait for the row.
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_PASS));

        $sent = $this->nextPassRequest();
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $sent);
        $this->assertSame([], $this->replies(), 'The pass is not handed over before the row holds it.');

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, [$sent->passHash]);
        $agent->onTick();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $pass = (string)$reply->payload[ProtectedModeCommandConstants::FIELD_PASS];
        $this->assertSame(hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $pass), $sent->passHash);
    }

    public function testTheTestNameIsRefusedOutsideTheWindowLikeTheOperatorName(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_PASS));

        $this->assertRefused($this->singleReply(), StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->assertNull($this->nextPassRequest(), 'A refused pass must mint nothing at all.');
    }

    public function testTheTestNameIsRefusedFromAnAgentThatDidNotStartTheFreeze(): void
    {
        // Inheriting the identity check is the point of sharing the handler: a test name must
        // not become a way around the one rule the freeze has.
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, 'somebody-else', null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_PASS));

        $this->assertRefused($this->singleReply(), 'somebody-else');
        $this->assertNull($this->nextPassRequest(), 'A refused pass must mint nothing at all.');
    }

    public function testAPassIsRefusedOutsideTheVerificationWindow(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_PASS));

        $this->assertRefused($this->singleReply(), StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->assertNull($this->nextPassRequest(), 'A refused pass must mint nothing at all.');
    }

    public function testACommandFromAnAgentThatIsNotTheInitiatorIsRefused(): void
    {
        // Authorization is by initiator identity, exactly as production authorizes the release:
        // a stray agent must not open a system mid-operation.
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, 'somebody-else', null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_OPEN));

        $this->assertRefused($this->singleReply(), 'somebody-else');
        $this->assertNull($this->nextExitRequest(), 'A refused open must queue no disable.');
    }

    public function testOpenLiftsFromAnyFrozenPhaseAndAnswersOnInactive(): void
    {
        // Deliberately the one command not gated on the window: it is the lever that gets a node
        // out of a freeze at all, and an operator holding a system stuck mid-restore must not be
        // told to reach some other phase first.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_OPEN));

        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $this->nextExitRequest($agent));
        $agent->onTick();
        $this->assertSame([], $this->replies(), 'Still frozen, so there is nothing to report yet.');

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null, []);
        $agent->onTick();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_INACTIVE,
            $reply->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );
    }

    public function testOpenHeldByTheCarrierAnswersOnlyOnceTheReleaseGoesOut(): void
    {
        // The carrier holds the lift the way BackupAgent does when restored logins are still owed.
        // The operator is still answered by the row reaching inactive - only later, still inside
        // the command-channel window.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new HoldingOperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_OPEN));

        $this->assertNull($this->nextExitRequest(), 'A carrier that holds the lift must queue no disable yet.');
        $agent->onTick();
        $this->assertSame([], $this->replies(), 'Still frozen, so there is nothing to report yet.');

        $agent->letReleaseGo();
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $this->nextExitRequest($agent));

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null, []);
        $agent->onTick();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_INACTIVE,
            $reply->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );
    }

    public function testProductionCloseUsesANewClusterBarrierAndWaitsForLocalAndRemoteStops(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, ['old-pass']);
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        Hilos::$rt->hilosProtectedModeRuntime->actions->bootstrapFreezeId('previous-generation');
        $server = new PeerServer('127.0.0.1', 0, NodeIdentity::of('local', 'Local', NodeRole::Master, []),
            [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $held = new PeerNodeSession($server, 'remote', 'session', 'start', static function (): void {});
        new ReflectionProperty(PeerNodeSession::class, 'identity')->setValue($held, NodeIdentity::of('remote', 'Remote', NodeRole::Master, []));
        $mesh = $this->createMock(ProtectedModeMesh::class);
        $authority = 'remote';
        $term = 1;
        $mesh->method('freezeAuthorityId')->willReturnCallback(static function () use (&$authority): string {
            return $authority;
        });
        $mesh->method('freezeTerm')->willReturnCallback(static function () use (&$term): int {
            return $term;
        });
        $mesh->method('locateAgent')->willReturn(AgentLocation::here());
        $mesh->method('localStart')->willReturn('local-start');
        $mesh->method('localFreezeNodeRole')->willReturn(NodeRole::Master);
        $input = null;
        $mesh->method('localFreezeWindowInput')->willReturnCallback(static function () use (&$input): ?FreezeWindowInput {
            return $input;
        });
        $mesh->method('retainLocalFreezeWindowInput')->willReturnCallback(static function (?FreezeWindowInput $next) use (&$input): void {
            $input = $next;
        });
        $mesh->method('freezeEntryCandidates')->willReturn(['remote']);
        $mesh->method('freezeSession')->with('remote')->willReturn($held);
        $previous = new FreezeTarget(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
            true,
            ['remote', 'local'],
            new ProtectedModeQuiesceData('restore', self::INITIATOR_TYPE, null, null, null, 'previous-generation'),
            new FreezeWindow(['old-pass'], [], null),
        );
        $received = new FreezePicture(new FreezeIntent($term, $previous, []), null);
        $mesh->method('freezePicture')->with($held)->willReturnCallback(static function () use (&$received): FreezePicture {
            return $received;
        });
        $intents = [];
        $mesh->method('publishFreezeIntent')->willReturnCallback(
            static function (FreezeIntent $intent) use (&$intents): void { $intents[] = $intent; },
        );
        $executor = $this->createMock(ProtectedModeExecutor::class);
        $executor->method('catchUpLocalDatabase')->willReturnCallback(static function (Closure $done): void {
            $done(new ReHydrateVerdict(null, null, true, []));
        });
        $executor->expects($this->once())->method('enterActivating')->willReturnCallback(
            static function (ProtectedModeQuiesceData $data, ?string $acceptKey): void {
                Hilos::$rt->hilosProtectedModeRuntime->actions->enterActivating($data, $acceptKey);
            },
        );
        $executor->expects($this->once())->method('enterActive')->willReturnCallback(
            static function (): void { Hilos::$rt->hilosProtectedModeRuntime->actions->enterActive(); },
        );
        $executor->expects($this->never())->method('enterInactive');
        $executor->expects($this->never())->method('notifyInitiatorReady');
        $coordinator = new ClusterProtectedMode('local', $mesh, $executor);
        $coordinator->onFreezeTopicChanged();
        $coordinator->tickSlaveSync(100);
        $authority = 'local';
        ++$term;
        $coordinator->onBecameLeader();
        $coordinator->tickSlaveSync(100);
        $coordinator->tickSlaveSync(100);
        $this->replies();
        $agent = new OperatorTestAgent();
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_CLOSE));
        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertInstanceOf(ProtectedModeRefreezeSignalData::class, $signal->data);
        $coordinator->requestRefreeze($signal->data);
        $coordinator->onFreezeTopicChanged(windowChanged: true);
        $coordinator->tickSlaveSync(100);
        $coordinator->tickSlaveSync(100);
        $generation = Hilos::$rt->hilosProtectedModeRuntime->freezeId;
        $this->assertNotSame('previous-generation', $generation);
        $intent = end($intents);
        $this->assertSame(['remote', 'local'], $intent->target->barrierNodeIds);
        $this->assertSame($generation, $intent->target->descriptor->freezeId);
        $this->assertFalse($intent->target->barrierClosed);
        $this->assertTrue($intent->allowsRelease('previous-generation'));
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
        $this->assertSame([], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
        $received = new FreezePicture(null, new FreezeApplied($generation, StateProtectedModeRuntime::PHASE_ACTIVATING, true));
        $coordinator->onFreezeTopicChanged();
        $coordinator->tickSlaveSync(100);
        $agent->onTick();
        $this->assertSame([], $this->replies());
        $coordinator->onRosterStopped();
        $coordinator->tickSlaveSync(100);
        $coordinator->tickSlaveSync(100);
        $settled = end($intents);
        $this->assertSame($generation, $settled->target->descriptor->freezeId);
        $this->assertTrue($settled->target->barrierClosed);
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $settled->target->phase);
        $agent->onTick();
        $this->assertSame(CommandConstants::STATUS_OK, $this->singleReply()->status);
    }

    public function testDirectWindowRefusesTheTestCloseWhileItsRecordedOperatorCanExplicitlyOpen(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow(
            new ProtectedModeQuiesceData('restore', self::INITIATOR_TYPE, null, 'local', null, 'direct-generation'), null,
        );
        $agent = new OperatorTestAgent();
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_CLOSE));
        $this->assertRefused($this->singleReply(), 'a direct verification window cannot be refrozen');
        $this->assertSame('direct-generation', Hilos::$rt->hilosProtectedModeRuntime->freezeId);
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_OPEN));
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $this->nextExitRequest($agent));
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, Hilos::$rt->hilosProtectedModeRuntime->phase);
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterInactive();
        $agent->onTick();
        $this->assertSame(CommandConstants::STATUS_OK, $this->singleReply()->status);
    }

    public function testCloseReturnsToTheFullFreezeAndAnswersOnActive(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, ['a-hash']);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_CLOSE));

        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_REFREEZE, $this->nextExitRequest());

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent->onTick();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_ACTIVE,
            $reply->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );
    }

    /**
     * Expiring the reply wait leaves the refreeze running and tells the operator how to proceed.
     */
    public function testAPhaseNotReachedInTimeSaysTheSwitchGoesOn(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_CLOSE));

        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_REFREEZE, $this->nextExitRequest());

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVATING, self::INITIATOR_TYPE, null, []);
        $agent->onTick();
        $this->assertSame([], $this->replies(), 'The window has not run out yet.');

        $agent->ageProtectedModeOperatorWait();
        $agent->onTick();

        $this->assertSame(
            1,
            Hilos::$sr->getQueuedSignalCount(),
            'The expired wait queues only its refusal; the switch is not withdrawn.',
        );
        $reply = $this->singleReply();
        $this->assertRefused($reply, 'the switch is not undone and goes on by itself');
        $this->assertStringContainsString(
            "did not reach 'active'",
            (string)$reply->payload[CommandConstants::FIELD_MESSAGE],
        );
        $this->assertNull($this->nextExitRequest(), 'An expired wait must not withdraw the switch.');
    }

    public function testCloseIsRefusedOutsideTheVerificationWindow(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_CLOSE));

        $this->assertRefused($this->singleReply(), StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->assertNull($this->nextExitRequest(), 'A refused close must queue no refreeze.');
    }

    public function testACloseWithdrawsTheLiftTheCarrierIsHolding(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new HoldingOperatorTestAgent(null);

        $agent->reopen();
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_CLOSE));

        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_REFREEZE, $this->nextExitRequest());

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent->onTick();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_ACTIVE,
            $reply->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );

        $agent->letReleaseGo();
        $this->assertNull($this->nextExitRequest());
    }

    public function testARefusedCloseLeavesTheHeldLiftStanding(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new HoldingOperatorTestAgent(null);

        $agent->reopen();
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_CLOSE));

        $this->assertRefused($this->singleReply(), StateProtectedModeRuntime::PHASE_VERIFYING);

        $agent->letReleaseGo();
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $this->nextExitRequest());
    }

    public function testOnlyAnAcceptedCloseCountsAsInFlight(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $this->assertFalse($agent->isCloseInFlight());

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_OPEN));
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $this->nextExitRequest($agent));
        $this->assertFalse($agent->isCloseInFlight());

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null, []);
        $agent->onTick();
        $this->assertFalse($agent->isCloseInFlight());

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_CLOSE));
        $this->assertTrue($agent->isCloseInFlight());

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent->onTick();
        $this->assertFalse($agent->isCloseInFlight());
    }

    public function testTheTestNameClosesThroughTheVerySamePath(): void
    {
        // The same bargain the test mint struck: a driven freeze is initiated by an agent the
        // operator's close does not belong to, so the test path needs its own name - and must
        // not get its own refreeze. Same request, same wait for the row to read active.
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, ['a-hash']);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_CLOSE));

        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_REFREEZE, $this->nextExitRequest());
        $agent->onTick();
        $this->assertSame([], $this->replies(), 'Still in the window, so there is nothing to report yet.');

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent->onTick();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_ACTIVE,
            $reply->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );
    }

    public function testTheTestCloseIsRefusedOutsideTheWindowLikeTheOperatorName(): void
    {
        // The gate is what keeps the close out of teardown: a suite wanting its stand back has
        // to take the open, which is the exit that lifts from any phase.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_CLOSE));

        $this->assertRefused($this->singleReply(), StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->assertNull($this->nextExitRequest(), 'A refused close must queue no refreeze.');
    }

    public function testTheTestCloseIsRefusedFromAnAgentThatDidNotStartTheFreeze(): void
    {
        // Inheriting the identity check is the point of sharing the handler: a test name must
        // not become a way around the one rule the freeze has.
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, 'somebody-else', null, ['a-hash']);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_CLOSE));

        $this->assertRefused($this->singleReply(), 'somebody-else');
        $this->assertNull($this->nextExitRequest(), 'A refused close must queue no refreeze.');
    }

    /**
     * The ladder on a freeze nobody in this process transitioned into (HIL-699).
     *
     * Every case above stands on a row a phase change wrote. After a restart there was no phase
     * change: the row was read off disk by the master before any worker existed, and the agent
     * that meets it was started under a freeze already in force. That is the state the ticket
     * reported as "Refused: no freeze is active here", so the ladder is driven here off
     * {@see ProtectedModeRuntimeActions::restoreFromDisk()} and off nothing else.
     *
     * @throws InvalidFormatException When the fixture row is not one the state can be built from
     * @throws RtActionsCollectionNameNullException When the mounted item has no collection name
     * @throws RtTruthSourceWriteNotAllowedException When this process is not the row's writer
     */
    public function testTheOperatorLadderAnswersOnAFreezeThatCameBackFromDisk(): void
    {
        $this->freezeRestoredFromDisk();
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_OPEN));

        $this->assertSame(
            SignalTypeConstants::PROTECTED_MODE_DISABLE,
            $this->nextExitRequest(),
            'A node that came up frozen must be openable by the ladder, not answered "no freeze"',
        );
        $agent->onTick();
        $this->assertSame([], $this->replies(), 'Still frozen, so there is nothing to report yet.');
    }

    public function testACommandWithNoFreezeIsRefused(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null, []);
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_OPEN));

        $this->assertRefused($this->singleReply(), 'no freeze is active');
    }

    public function testACommandOnANodeWithoutTheModeMountedIsRefused(): void
    {
        Hilos::$rt = null;
        $agent = new OperatorTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_OPEN));

        $this->assertRefused($this->singleReply(), 'not mounted');
    }

    public function testASecondCommandWhileOneIsInFlightIsRefused(): void
    {
        // Accepting it would overwrite the correlation id and strand the first operator on the
        // channel until their own timeout.
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_PASS));
        $this->nextPassRequest();

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_CLOSE));

        $this->assertRefused($this->singleReply(), 'still in flight');
    }

    public function testABrowserPassAnswersWithTheCodeOnlyOnceItsHashIsOnTheRow(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);
        $ask = $this->ask(MaintenanceRestoreControlSignalData::CONTROL_PASS, 'req-pass');

        $agent->beginRestore($ask);

        $sent = $this->nextPassRequest();
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $sent);
        $agent->onTick();
        $quiet = $this->taken();
        $this->assertSame([], $quiet['outcomes'], 'A pass that has not landed yet is not an answer.');

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, [$sent->passHash]);
        $agent->onTick();

        $done = $this->singleOutcome();
        $this->assertNull($done->answer->error);
        $this->assertSame(HilosSignalConstants::MAINTENANCE_RESTORE_PASS, $done->answer->action);
        $this->assertSame('req-pass', $done->answer->requestId);
        $this->assertIsString($done->pass);
        $this->assertSame(hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $done->pass), $sent->passHash);
        $this->assertNotSame($done->pass, $sent->passHash, 'The clear code must never ride the pass signal.');
    }

    public function testABrowserOpenAnswersOnceTheRowIsInactive(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);
        $agent->beginRestore($this->ask(MaintenanceRestoreControlSignalData::CONTROL_OPEN));

        $queued = $this->taken($agent);
        $this->assertSame([SignalTypeConstants::PROTECTED_MODE_DISABLE], $queued['exits']);
        $this->assertSame([], $queued['outcomes']);

        $agent->onTick();
        $this->assertSame([], $this->taken()['outcomes'], 'Still frozen, so there is nothing to report yet.');

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null, []);
        $agent->onTick();

        $done = $this->singleOutcome();
        $this->assertNull($done->answer->error);
        $this->assertNull($done->pass);
        $this->assertSame(HilosSignalConstants::MAINTENANCE_RESTORE_OPEN, $done->answer->action);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testABrowserOpenAnswersWhenTheLastFactArrivesBeforeTheDeadline(bool $outcomeLast): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);
        $agent->beginRestore($this->ask(MaintenanceRestoreControlSignalData::CONTROL_OPEN, 'opening'));
        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $signal?->data);
        if (!$outcomeLast) {
            $this->acceptRelease($agent, $signal->data);
        }
        $this->assertSame([], $this->taken()['outcomes']);

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null, []);
        $update = new RtSyncUpdatedSignalData(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::ID, []);
        $agent->onSignalRtSyncUpdated($update, '', '');
        if ($outcomeLast) {
            $this->assertSame([], $this->taken()['outcomes']);
            $this->acceptRelease($agent, $signal->data);
        }
        $agent->ageProtectedModeOperatorWait();
        $agent->onTick();
        $done = $this->singleOutcome();
        $this->assertNull($done->answer->error);
        $this->assertSame('opening', $done->answer->requestId);
        $this->assertSame(HilosSignalConstants::MAINTENANCE_RESTORE_OPEN, $done->answer->action);
    }

    public function testABrowserOpenHeldByTheCarrierAnswersOnlyOnceTheReleaseGoesOut(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent = new HoldingOperatorTestAgent(null);
        $agent->beginRestore($this->ask(MaintenanceRestoreControlSignalData::CONTROL_OPEN));

        $held = $this->taken();
        $this->assertSame([], $held['exits'], 'A carrier that holds the lift must queue no disable yet.');
        $this->assertSame([], $held['outcomes']);

        $agent->letReleaseGo();
        $this->assertSame([SignalTypeConstants::PROTECTED_MODE_DISABLE], $this->taken($agent)['exits']);

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null, []);
        $agent->onTick();

        $done = $this->singleOutcome();
        $this->assertNull($done->answer->error);
        $this->assertNull($done->pass);
    }

    public function testABrowserCloseAnswersOnceTheRowIsActiveAndWithdrawsTheHeldRelease(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new HoldingOperatorTestAgent(null);
        $agent->reopen();
        $agent->beginRestore($this->ask(MaintenanceRestoreControlSignalData::CONTROL_CLOSE));

        $queued = $this->taken();
        $this->assertSame([SignalTypeConstants::PROTECTED_MODE_REFREEZE], $queued['exits']);
        $this->assertSame([], $queued['outcomes']);

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent->onTick();

        $done = $this->singleOutcome();
        $this->assertNull($done->answer->error);
        $this->assertNull($done->pass);
        $this->assertSame(HilosSignalConstants::MAINTENANCE_RESTORE_CLOSE, $done->answer->action);

        $agent->letReleaseGo();
        $this->assertSame([], $this->taken()['exits']);
    }

    public function testABrowserCloseCountsAsInFlight(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);

        $this->assertFalse($agent->isCloseInFlight());
        $agent->beginRestore($this->ask(MaintenanceRestoreControlSignalData::CONTROL_OPEN));
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $this->nextExitRequest($agent));
        $this->assertFalse($agent->isCloseInFlight());

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null, []);
        $agent->onTick();
        $this->assertFalse($agent->isCloseInFlight());

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent->beginRestore($this->ask(MaintenanceRestoreControlSignalData::CONTROL_CLOSE));
        $this->assertTrue($agent->isCloseInFlight());

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null, []);
        $agent->onTick();
        $this->assertFalse($agent->isCloseInFlight());
    }

    public function testABrowserAskDoesNotReplaceACliWait(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_PASS));
        $sent = $this->nextPassRequest();
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $sent);

        $agent->beginRestore($this->ask(MaintenanceRestoreControlSignalData::CONTROL_OPEN));

        $intruder = $this->taken();
        $this->assertSame([], $intruder['replies']);
        $this->assertSame([], $intruder['exits'], 'The browser ask must not start an open of its own.');
        $this->assertCount(1, $intruder['outcomes']);
        $this->assertIsString($intruder['outcomes'][0]->answer->error);
        $this->assertStringContainsString('still in flight', $intruder['outcomes'][0]->answer->error);
        $this->assertNull($intruder['outcomes'][0]->pass);

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, [$sent->passHash]);
        $agent->onTick();

        $done = $this->taken();
        $this->assertSame([], $done['outcomes'], 'The late browser ask must not be answered by the CLI pass landing.');
        $this->assertCount(1, $done['replies']);
        $this->assertSame(CommandConstants::STATUS_OK, $done['replies'][0]->status);
        $pass = (string)$done['replies'][0]->payload[ProtectedModeCommandConstants::FIELD_PASS];
        $this->assertSame($sent->passHash, hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $pass));
    }

    public function testACliCommandDoesNotReplaceABrowserWait(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);
        $ask = $this->ask(MaintenanceRestoreControlSignalData::CONTROL_PASS, 'req-browser');
        $agent->beginRestore($ask);
        $sent = $this->nextPassRequest();
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $sent);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_OPEN));

        $intruder = $this->taken();
        $this->assertSame([], $intruder['outcomes']);
        $this->assertSame([], $intruder['exits'], 'The CLI command must not start an open of its own.');
        $this->assertCount(1, $intruder['replies']);
        $this->assertRefused($intruder['replies'][0], 'still in flight');

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, [$sent->passHash]);
        $agent->onTick();

        $done = $this->taken();
        $this->assertSame([], $done['replies'], 'The late CLI command must not be answered by the browser pass landing.');
        $this->assertCount(1, $done['outcomes']);
        $this->assertNull($done['outcomes'][0]->answer->error);
        $this->assertSame('req-browser', $done['outcomes'][0]->answer->requestId);
        $this->assertIsString($done['outcomes'][0]->pass);
        $this->assertSame(
            $sent->passHash,
            hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $done['outcomes'][0]->pass),
        );
    }

    public function testAnExpiredBrowserPassDoesNotAnswerTheNextSlot(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, []);
        $agent = new OperatorTestAgent(null);
        $agent->beginRestore($this->ask(MaintenanceRestoreControlSignalData::CONTROL_PASS, 'req-expired'));
        $first = $this->nextPassRequest();
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $first);

        $agent->ageProtectedModeOperatorWait();
        $agent->onTick();

        $expired = $this->singleOutcome();
        $this->assertIsString($expired->answer->error);
        $this->assertStringContainsString('record the pass', $expired->answer->error);
        $this->assertNull($expired->pass);
        $this->assertSame('req-expired', $expired->answer->requestId);

        $agent->beginRestore($this->ask(MaintenanceRestoreControlSignalData::CONTROL_PASS, 'req-next'));
        $second = $this->nextPassRequest();
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $second);
        $this->assertNotSame($first->passHash, $second->passHash);

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null, [$first->passHash]);
        $agent->onTick();
        $late = $this->taken();
        $this->assertSame([], $late['outcomes'], 'The expired pass landing must not close the next slot.');
        $this->assertSame([], $late['replies']);

        $this->freeze(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            self::INITIATOR_TYPE,
            null,
            [$first->passHash, $second->passHash],
        );
        $agent->onTick();

        $done = $this->singleOutcome();
        $this->assertNull($done->answer->error);
        $this->assertSame('req-next', $done->answer->requestId);
        $this->assertIsString($done->pass);
        $this->assertSame($second->passHash, hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $done->pass));
    }

    /**
     * Mounts the freeze row in the phase, initiator identity and pass list the case needs.
     *
     * @param string $phase Freeze phase to mount
     * @param ?string $initiatorType Initiator agent type recorded on the row
     * @param ?int $initiatorIndex Initiator agent index recorded on the row
     * @param list<string> $passHashes Pass hashes the window is holding
     */
    private function freeze(string $phase, ?string $initiatorType, ?int $initiatorIndex, array $passHashes): void
    {
        Hilos::$rt = new OperatorTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::operation => 'restore',
            StateProtectedModeRuntime::initiatorAgentType => $initiatorType,
            StateProtectedModeRuntime::initiatorAgentIndex => $initiatorIndex,
            StateProtectedModeRuntime::passHashes => $passHashes,
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /**
     * Mounts the freeze the way a restarted node comes back under it, and nothing else.
     *
     * The row is put in place by the restore rather than by a transition, and this process is
     * made its writer for the same reason the master is: the restore is a write, and a write
     * asks who owns the row.
     *
     * @throws InvalidFormatException When the fixture row is not one the state can be built from
     * @throws RtActionsCollectionNameNullException When the mounted item has no collection name
     * @throws RtTruthSourceWriteNotAllowedException When this process is not the row's writer
     */
    private function freezeRestoredFromDisk(): void
    {
        Hilos::$rt = new OperatorTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::create());
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);

        Hilos::$rt->hilosProtectedModeRuntime?->actions->restoreFromDisk(StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_VERIFYING,
            StateProtectedModeRuntime::operation => 'restore',
            StateProtectedModeRuntime::initiatorAcceptKey => 'accept-7',
            StateProtectedModeRuntime::initiatorSessionTokenHash => 'session-hash-of-the-operator',
            StateProtectedModeRuntime::initiatorAgentType => self::INITIATOR_TYPE,
            StateProtectedModeRuntime::passHashes => ['hash-of-a-pass'],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /**
     * @param string $command Command-channel wire name
     * @return CommandRequestDTO Request addressed to the agent under test
     */
    private function request(string $command): CommandRequestDTO
    {
        return new CommandRequestDTO(correlationId: 'corr-1', command: $command, payload: []);
    }

    /**
     * Drains the queue and returns the command replies the agent produced.
     *
     * @return list<CommandReplyDTO> Replies queued since the last drain
     */
    private function replies(): array
    {
        $replies = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof CommandReplyDTO) {
                $replies[] = $signal->data;
            }
        }

        return $replies;
    }

    /**
     * @return CommandReplyDTO The one reply the agent produced
     */
    private function singleReply(): CommandReplyDTO
    {
        $replies = $this->replies();
        $this->assertCount(1, $replies, 'Every path answers exactly once.');

        return $replies[0];
    }

    /**
     * Consumes queued signals until a minted pass appears, and hands back its payload.
     *
     * @return ?ProtectedModePassSignalData Pass request the agent queued, or null when it queued none
     */
    private function nextPassRequest(): ?ProtectedModePassSignalData
    {
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof ProtectedModePassSignalData) {
                return $signal->data;
            }
        }

        return null;
    }

    /**
     * Consumes queued signals until an exit from the freeze appears, and names its type.
     *
     * @param ?AbstractAgent $releaseAgent Agent receiving a successful disable outcome
     * @return ?string Signal type of the disable/refreeze request, or null when none was queued
     */
    private function nextExitRequest(?AbstractAgent $releaseAgent = null): ?string
    {
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $type = $signal->signalType->getType();
            if ($type === SignalTypeConstants::PROTECTED_MODE_DISABLE
                || $type === SignalTypeConstants::PROTECTED_MODE_REFREEZE) {
                if ($releaseAgent !== null && $signal->data instanceof ProtectedModeDisableSignalData) {
                    $this->acceptRelease($releaseAgent, $signal->data);
                }
                return $type;
            }
        }

        return null;
    }

    private function acceptRelease(AbstractAgent $agent, ProtectedModeDisableSignalData $request): void
    {
        $pending = $agent->takeProtectedModeRequest($request);
        $this->assertInstanceOf(ProtectedModeAgentRequest::class, $pending);
        $agent->deliverProtectedModeOutcome($pending, new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
    }

    /**
     * @param CommandReplyDTO $reply Reply under assertion
     * @param string $reasonFragment Text the refusal must name, so an operator is told why
     */
    private function assertRefused(CommandReplyDTO $reply, string $reasonFragment): void
    {
        $this->assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        $this->assertStringContainsString(
            $reasonFragment,
            (string)$reply->payload[CommandConstants::FIELD_MESSAGE],
        );
    }

    /**
     * @param string $control pass, open or close
     * @param string $requestId Tracked submit correlation
     * @return MaintenanceRestoreControlSignalData Ask addressed back on the test reply signal
     */
    private function ask(string $control, string $requestId = 'req-1'): MaintenanceRestoreControlSignalData
    {
        return new MaintenanceRestoreControlSignalData(
            control: $control,
            acceptKey: 'accept-1',
            sessionHash: 'session-hash',
            requestId: $requestId,
            action: match ($control) {
                MaintenanceRestoreControlSignalData::CONTROL_PASS => HilosSignalConstants::MAINTENANCE_RESTORE_PASS,
                MaintenanceRestoreControlSignalData::CONTROL_OPEN => HilosSignalConstants::MAINTENANCE_RESTORE_OPEN,
                MaintenanceRestoreControlSignalData::CONTROL_CLOSE => HilosSignalConstants::MAINTENANCE_RESTORE_CLOSE,
            },
            replySignal: self::REPLY_SIGNAL,
            successMessage: null,
        );
    }

    /**
     * Drains the queue into the three things an operator control can produce.
     *
     * @param ?AbstractAgent $releaseAgent Agent receiving a successful disable outcome
     * @return array{
     *     replies: list<CommandReplyDTO>,
     *     outcomes: list<MaintenanceRestoreControlDoneSignalData>,
     *     outcomeSignals: list<string>,
     *     exits: list<string>
     * } What the agent queued since the last drain
     */
    private function taken(?AbstractAgent $releaseAgent = null): array
    {
        $replies = [];
        $outcomes = [];
        $outcomeSignals = [];
        $exits = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof CommandReplyDTO) {
                $replies[] = $signal->data;

                continue;
            }
            if (
                $signal->data instanceof AgentSignalData
                && $signal->data->data instanceof MaintenanceRestoreControlDoneSignalData
            ) {
                $outcomes[] = $signal->data->data;
                $outcomeSignals[] = $signal->signalName->getName();

                continue;
            }
            $type = $signal->signalType->getType();
            if (
                $type === SignalTypeConstants::PROTECTED_MODE_DISABLE
                || $type === SignalTypeConstants::PROTECTED_MODE_REFREEZE
            ) {
                if ($releaseAgent !== null && $signal->data instanceof ProtectedModeDisableSignalData) {
                    $this->acceptRelease($releaseAgent, $signal->data);
                }
                $exits[] = $type;
            }
        }

        return [
            'replies' => $replies,
            'outcomes' => $outcomes,
            'outcomeSignals' => $outcomeSignals,
            'exits' => $exits,
        ];
    }

    /**
     * @return MaintenanceRestoreControlDoneSignalData The one browser outcome the agent produced
     */
    private function singleOutcome(): MaintenanceRestoreControlDoneSignalData
    {
        $taken = $this->taken();
        $this->assertCount(1, $taken['outcomes'], 'Every browser path answers exactly once.');
        $this->assertSame([self::REPLY_SIGNAL], $taken['outcomeSignals']);

        return $taken['outcomes'][0];
    }
}

final class OperatorDeadlineWorkerClient extends WorkerClient
{
    public int $nowMs;

    protected function protectedModeWindowNowMs(): int
    {
        return $this->nowMs;
    }
}

/**
 * A minimal initiator agent carrying the operator commands, with the wait window reachable
 * from a test.
 */
final class OperatorTestAgent extends AbstractAgent
{
    use ProtectedModeOperatorTrait;

    /** @var string Agent type identifier */
    public const string AGENT_TYPE = 'operator-test-initiator';

    /**
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     */
    public function __construct(?string $agentIndex = null)
    {
        $this->agentIndex = $agentIndex;
    }

    /**
     * @param CommandRequestDTO $data Command request routed to this agent
     * @throws InvalidArgumentException When the queued protected-mode release cannot be named
     */
    public function handle(CommandRequestDTO $data): void
    {
        $this->handleProtectedModeOperatorCommand($data);
    }

    /**
     * @param MaintenanceRestoreControlSignalData $ask Browser restore control
     */
    public function beginRestore(MaintenanceRestoreControlSignalData $ask): void
    {
        $this->beginProtectedModeRestoreControl($ask);
    }

    public function onTick(): void
    {
        $this->tickProtectedModeOperator();
    }

    public function onSignalRtSyncUpdated(RtSyncUpdatedSignalData $data, string $source, string $name): void
    {
        $this->observeProtectedModeOperatorRuntime();
    }

    /**
     * Public test wrapper checking whether a close command is in flight.
     *
     * @return bool True while a close is awaited
     */
    public function isCloseInFlight(): bool
    {
        return $this->isProtectedModeCloseInFlight();
    }

    /**
     * Backdates the wait so the next tick sees the window as expired.
     *
     * Reaches the trait's own property directly - a trait's private members are flattened into
     * the using class - which is why this needs no reflection. The window itself is read from
     * {@see CommandChannelWindows}, where all three of the channel's nested waits are declared.
     */
    public function ageProtectedModeOperatorWait(): void
    {
        $this->protectedModeOperatorSince -= CommandChannelWindows::AGENT_WAIT_SECONDS + 1.0;
    }

    public function onStop(): void
    {
    }
}

/**
 * Operator carrier that parks the lift, as BackupAgent does when restored logins are still owed.
 */
final class HoldingOperatorTestAgent extends AbstractAgent
{
    use ProtectedModeOperatorTrait;

    /** @var string Agent type identifier */
    public const string AGENT_TYPE = 'operator-test-initiator';

    /** @var bool True while the carrier holds the lift */
    private bool $releaseHeld = true;

    /** @var ?Closure():void Original lift parked by the carrier */
    private ?Closure $releaseParked = null;

    /**
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     */
    public function __construct(?string $agentIndex = null)
    {
        $this->agentIndex = $agentIndex;
    }

    /**
     * @param CommandRequestDTO $data Command request routed to this agent
     * @throws InvalidArgumentException When the queued protected-mode release cannot be named
     */
    public function handle(CommandRequestDTO $data): void
    {
        $this->handleProtectedModeOperatorCommand($data);
    }

    /**
     * @param MaintenanceRestoreControlSignalData $ask Browser restore control
     */
    public function beginRestore(MaintenanceRestoreControlSignalData $ask): void
    {
        $this->beginProtectedModeRestoreControl($ask);
    }

    public function onTick(): void
    {
        $this->tickProtectedModeOperator();
    }

    /**
     * Simulates a reopen request from a browser, invoking the lift path without arming operator correlation.
     *
     * @throws InvalidArgumentException When the queued protected-mode release cannot be named
     */
    public function reopen(): void
    {
        $this->requestProtectedModeRelease(
            $this->protectedModeDisableData(),
            static function (ProtectedModeRequestOutcome $outcome): void {
            },
            TimeHelper::nowMs() + ProtectedModeAgentRequest::DEFAULT_DEADLINE_MS,
        );
    }

    /**
     * Lets the parked lift go, as the sessions receipt does on the real carrier.
     *
     * @throws InvalidArgumentException When the queued protected-mode release cannot be named
     */
    public function letReleaseGo(): void
    {
        $this->releaseHeld = false;
        $release = $this->releaseParked;
        $this->releaseParked = null;
        $release?->__invoke();
    }

    /**
     * Drops any parked lift when an operator's close refreezes the node.
     */
    protected function withdrawProtectedModeRelease(): void
    {
        $this->releaseParked = null;
    }

    /**
     * Parks the lift until {@see letReleaseGo()} is called.
     *
     * @throws InvalidArgumentException When the queued protected-mode release cannot be named
     */
    protected function requestProtectedModeRelease(
        ProtectedModeDisableSignalData $request,
        Closure $onOutcome,
        int $deadlineAtMs,
    ): void {
        if ($this->releaseHeld) {
            $this->releaseParked = fn () => $this->queueProtectedModeRequest($request, $onOutcome, $deadlineAtMs);

            return;
        }

        $this->queueProtectedModeRequest($request, $onOutcome, $deadlineAtMs);
    }

    public function onStop(): void
    {
    }
}

/**
 * Runtime context that registers no project state: the framework mount supplies the freeze row.
 */
final class OperatorTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}
