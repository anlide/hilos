<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\ProtectedMode;

use Hilos\Cluster\ClusterContext;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\ProtectedModeTestDriverTrait;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the protected-mode test driver on an agent (HIL-344).
 *
 * The driver's whole reason to exist is that the core answers nobody when it drops a request:
 * a repeat enable, a disable with no freeze and a disable from the wrong agent are all
 * log-and-return paths. So these cases are about the two things a caller must always get - a
 * reason instead of a timeout, and a reply that means the mode has really moved rather than
 * that the request was accepted.
 */
final class ProtectedModeTestDriverTest extends TestCase
{
    private const string INITIATOR_TYPE = 'driver-test-initiator';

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
        Hilos::$sr = null;
        Hilos::$rt = null;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;

        parent::tearDown();
    }

    public function testEnterOnAnAlreadyActiveModeIsRefusedAndAsksForNothing(): void
    {
        // The core drops a repeat enable with a warning and replies to nobody, so without this
        // pre-check the caller would read a mute timeout instead of the reason.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => 'restore']));

        $this->assertRefused($this->singleReply(), 'already active');
        $this->assertNull($this->nextProtectedModeRequest(), 'A refused enter must queue no enable at all.');
    }

    public function testEnterAnswersOnlyOnceTheFreezeIsReady(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => 'restore']));

        $this->assertSame(
            SignalTypeConstants::PROTECTED_MODE_ENABLE,
            $this->nextProtectedModeRequest(),
            'Accepting the command asks the daemon for the freeze.',
        );
        $this->assertSame([], $this->replies(), 'Nothing is answered while the freeze is still taking hold.');

        // The row is left INACTIVE on purpose: the relay reaches the agent by its own path, so
        // this worker's copy can still be stale when it arrives - it read `inactive` in a live
        // run, and an initiator on a cluster follower reaches `active` only on a frame of its own
        // (HIL-1128). Ready means every node quiesced, and that is what must be reported.
        $agent->onProtectedModeReady();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_ACTIVE,
            $reply->payload[ProtectedModeCommandConstants::FIELD_PHASE],
            'The reply is a verdict: the ready relay means the freeze took hold everywhere.',
        );
    }

    public function testAnEnterThatNeverBecomesReadyExpiresWithItsReason(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent = new DriverTestAgent(null);
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => 'restore']));
        $this->nextProtectedModeRequest();

        $agent->onTick();
        $this->assertSame([], $this->replies(), 'The window has not run out yet.');

        $agent->ageProtectedModeWait();
        $agent->onTick();

        // The enable can be dropped without a word to this agent, so nothing else would ever
        // end the wait - the caller would sit until the transport gave up mutely.
        $this->assertRefused($this->singleReply(), 'become ready');
    }

    public function testEnterInsideVerificationWindowIsAcceptedAndAnswersWhenReady(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => 'restore']));

        $this->assertSame(
            SignalTypeConstants::PROTECTED_MODE_ENABLE,
            $this->nextProtectedModeRequest(),
            'Entering under verifying window asks the daemon for the freeze.',
        );

        $agent->onProtectedModeReady();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_ACTIVE,
            $reply->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );
    }

    public function testEnterRefusedAnswersImmediatelyWithReason(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => 'restore']));
        $this->nextProtectedModeRequest();

        $agent->onProtectedModeRefused('Another operation is already running on this node');

        $this->assertRefused($this->singleReply(), 'Another operation is already running on this node');
    }

    public function testLeaveFromAnAgentThatIsNotTheInitiatorIsRefused(): void
    {
        // Authorization is by initiator identity exactly as in production; there is no forced
        // lift, and the core would drop this disable silently.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, 'somebody-else', null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_LEAVE));

        $this->assertRefused($this->singleReply(), 'somebody-else');
        $this->assertNull($this->nextProtectedModeRequest(), 'A refused leave must queue no request.');
    }

    public function testLeaveFromTheInitiatorWithAMatchingIndexIsAccepted(): void
    {
        // The row carries the index as an int and the agent as a string; a comparison that got
        // this wrong would refuse the one agent actually entitled to drive.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, 7);
        $agent = new DriverTestAgent('7');

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_LEAVE));

        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->nextProtectedModeRequest());
        $this->assertSame([], $this->replies(), 'Leave answers on the move, not on acceptance.');
    }

    public function testLeaveEndsTheOperationIntoTheVerificationWindowRatherThanOpeningTheSystem(): void
    {
        // The whole point of HIL-481 on the test path: leave means "the driven operation is
        // over", which is where a real restore now ends too. Opening the system is a second,
        // explicit command - on both paths.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);
        $agent = new DriverTestAgent(null);
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_LEAVE));

        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->nextProtectedModeRequest());

        $agent->onTick();
        $this->assertSame([], $this->replies(), 'Still active, so there is nothing to report yet.');

        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null);
        $agent->onTick();

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            $reply->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );
    }

    public function testLeaveIntoAWindowThatIsAlreadyOpenIsRefused(): void
    {
        // Fail-closed where this node can judge alone: the window is open, so there is no
        // operation of its own left to end, and the core would drop this verify silently.
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_LEAVE));

        $this->assertRefused($this->singleReply(), StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->assertNull($this->nextProtectedModeRequest(), 'A refused leave must queue no request.');
    }

    public function testLeaveIsSentFromTheActivatingPhaseAFollowerMayStillRead(): void
    {
        // A follower writes active only on its leader's settled frame (HIL-1128), so an initiator
        // hosted there can still read activating under a freeze that holds. Judging that locally
        // would refuse a leave the core would take; the request goes to the core, which decides
        // by the leader's row.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVATING, self::INITIATOR_TYPE, null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_LEAVE));

        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->nextProtectedModeRequest());
        $this->assertSame([], $this->replies(), 'The answer waits for the row to reach the window.');
    }

    public function testOpenAnswersWhenTheRowIsBackToInactive(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null);
        $agent = new DriverTestAgent(null);
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_OPEN));

        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $signal?->signalType->getType());
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $signal->data);
        $release = $agent->takeProtectedModeRequest($signal->data);
        $this->assertNotNull($release);

        $agent->onTick();
        $this->assertSame([], $this->replies(), 'Still frozen, so there is nothing to report yet.');

        // Answering here is what lets a caller load a page on the next line without racing the
        // agents coming back up.
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent->onTick();
        $this->assertSame([], $this->replies(), 'The local phase waits for this release to be accepted.');
        $agent->deliverProtectedModeOutcome($release, new ProtectedModeRequestOutcome(DeliveryOutcome::Done));

        $reply = $this->singleReply();
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_INACTIVE,
            $reply->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );
    }

    public function testOpenLiftsFromAnyFrozenPhase(): void
    {
        // Deliberately not gated on the window: a teardown lifting after a failed assertion
        // cannot know which phase the run left behind, and a node left frozen breaks every
        // spec that follows.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_OPEN));

        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $this->nextProtectedModeRequest());
        $this->assertSame([], $this->replies());
    }

    public function testOpenFromAnAgentThatIsNotTheInitiatorIsRefused(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, 'somebody-else', null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_OPEN));

        $this->assertRefused($this->singleReply(), 'somebody-else');
        $this->assertNull($this->nextProtectedModeRequest(), 'A refused open must queue no disable.');
    }

    public function testLeaveWithNoFreezeInFlightIsRefused(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_LEAVE));

        $this->assertRefused($this->singleReply(), 'no freeze is active');
    }

    public function testEnterWithoutAnOperationNameIsRefused(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => '']));

        $this->assertRefused($this->singleReply(), 'operation');
        $this->assertNull($this->nextProtectedModeRequest());
    }

    public function testASecondDriveWhileOneIsInFlightIsRefused(): void
    {
        // Accepting it would overwrite the correlation id and strand the first caller on the
        // channel until its own timeout.
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent = new DriverTestAgent(null);
        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => 'restore']));
        $this->nextProtectedModeRequest();

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => 'restore']));

        $this->assertRefused($this->singleReply(), 'still in flight');
    }

    public function testDrivingAProjectWithoutTheModeMountedIsRefused(): void
    {
        Hilos::$rt = null;
        $agent = new DriverTestAgent(null);

        $agent->handle($this->request(CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => 'restore']));

        $this->assertRefused($this->singleReply(), 'not mounted');
    }

    public function testAliasesDriveTheSameThreePhasesAndAnswerEachCommandOnlyOnce(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent = new AliasDriverTestAgent();
        $this->assertTrue($agent->ownsCommand(CliCommands::BACKUP_TEST_FREEZE_ENTER));
        $this->assertTrue($agent->ownsCommand(CliCommands::BACKUP_TEST_FREEZE_LEAVE));
        $this->assertTrue($agent->ownsCommand(CliCommands::BACKUP_TEST_FREEZE_OPEN));
        $this->assertFalse($agent->ownsCommand(CliCommands::PROTECTED_MODE_TEST_ENTER));

        $agent->handle($this->request(CliCommands::BACKUP_TEST_FREEZE_ENTER, ['operation' => 'test-freeze']));
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_ENABLE, $this->nextProtectedModeRequest());
        $this->assertSame([], $this->replies());
        $agent->onProtectedModeReady();
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $this->singleReply()->payload[ProtectedModeCommandConstants::FIELD_PHASE]);
        $agent->onProtectedModeReady();
        $agent->onProtectedModeRefused('late refusal');
        $this->assertSame([], $this->replies());

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);
        $agent->handle($this->request(CliCommands::BACKUP_TEST_FREEZE_LEAVE));
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_VERIFY, $this->nextProtectedModeRequest());
        $agent->onProtectedModeReady();
        $this->assertSame([], $this->replies());
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null);
        $agent->onTick();
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            $this->singleReply()->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );
        $agent->onTick();
        $this->assertSame([], $this->replies());

        $agent->handle($this->request(CliCommands::BACKUP_TEST_FREEZE_OPEN));
        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_DISABLE, $signal?->signalType->getType());
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $signal->data);
        $release = $agent->takeProtectedModeRequest($signal->data);
        $this->assertNotNull($release);
        $agent->deliverProtectedModeOutcome($release, new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
        $this->assertSame([], $this->replies(), 'An accepted release waits for the local phase.');
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent->onTick();
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_INACTIVE,
            $this->singleReply()->payload[ProtectedModeCommandConstants::FIELD_PHASE],
        );
        $agent->onTick();
        $this->assertSame([], $this->replies());
    }

    public function testAliasRefusalDisarmsTheEnterAndCannotAnswerAgain(): void
    {
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $agent = new AliasDriverTestAgent();
        $agent->handle($this->request(CliCommands::BACKUP_TEST_FREEZE_ENTER, ['operation' => 'test-freeze']));
        $this->assertSame(SignalTypeConstants::PROTECTED_MODE_ENABLE, $this->nextProtectedModeRequest());

        $agent->onProtectedModeRefused('barrier refused');
        $this->assertRefused($this->singleReply(), 'barrier refused');
        $agent->onProtectedModeRefused('duplicate refusal');
        $agent->onProtectedModeReady();
        $agent->onTick();
        $this->assertSame([], $this->replies());
    }

    /**
     * Mounts the freeze row in the phase and initiator identity the case needs.
     *
     * @param string $phase Freeze phase to mount
     * @param ?string $initiatorType Initiator agent type recorded on the row
     * @param ?int $initiatorIndex Initiator agent index recorded on the row
     */
    private function freeze(string $phase, ?string $initiatorType, ?int $initiatorIndex): void
    {
        Hilos::$rt = new DriverTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::operation => 'restore',
            StateProtectedModeRuntime::initiatorAgentType => $initiatorType,
            StateProtectedModeRuntime::initiatorAgentIndex => $initiatorIndex,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /**
     * @param string $command Command-channel wire name
     * @param array<string, mixed> $payload Request payload
     * @return CommandRequestDTO Request addressed to the agent under test
     */
    private function request(string $command, array $payload = []): CommandRequestDTO
    {
        return new CommandRequestDTO(correlationId: 'corr-1', command: $command, payload: $payload);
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
     * Consumes queued signals until a protected-mode request appears, and names its type.
     *
     * @return ?string Signal type of the request the agent queued, or null when it queued none
     */
    private function nextProtectedModeRequest(): ?string
    {
        $requests = [
            SignalTypeConstants::PROTECTED_MODE_ENABLE,
            SignalTypeConstants::PROTECTED_MODE_DISABLE,
            SignalTypeConstants::PROTECTED_MODE_VERIFY,
        ];

        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $type = $signal->signalType->getType();
            if (in_array($type, $requests, true)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @param CommandReplyDTO $reply Reply under assertion
     * @param string $reasonFragment Text the refusal must name, so a caller is told why
     */
    private function assertRefused(CommandReplyDTO $reply, string $reasonFragment): void
    {
        $this->assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        $this->assertStringContainsString(
            $reasonFragment,
            (string)$reply->payload[CommandConstants::FIELD_MESSAGE],
        );
    }
}

/**
 * A minimal initiator agent carrying the driver, with the wait window reachable from a test.
 */
class DriverTestAgent extends AbstractAgent
{
    use ProtectedModeTestDriverTrait;

    /** @var string Agent type identifier */
    public const string AGENT_TYPE = 'driver-test-initiator';

    /**
     * @param ?string $agentIndex Agent index, or null for a singleton agent
     */
    public function __construct(?string $agentIndex = null)
    {
        $this->agentIndex = $agentIndex;
    }

    /**
     * @param CommandRequestDTO $data Command request routed to this agent
     */
    public function handle(CommandRequestDTO $data): void
    {
        $this->handleProtectedModeTestCommand($data);
    }

    /**
     * @param string $command Candidate wire name
     * @return bool Whether the configured driver owns the command
     */
    public function ownsCommand(string $command): bool
    {
        return $this->isProtectedModeTestCommand($command);
    }

    public function onTick(): void
    {
        $this->tickProtectedModeTestDriver();
    }

    /**
     * Backdates the wait so the next tick sees the window as expired.
     *
     * Reaches the trait's own property directly - a trait's private members are flattened into
     * the using class - which is why this needs no reflection. The window itself is read from
     * {@see CommandChannelWindows}, where all three of the channel's nested waits are declared.
     */
    public function ageProtectedModeWait(): void
    {
        $this->protectedModeTestSince -= CommandChannelWindows::AGENT_WAIT_SECONDS + 1.0;
    }

    public function onStop(): void
    {
    }
}

final class AliasDriverTestAgent extends DriverTestAgent
{
    /**
     * @param string $command Default driver command name
     * @return string Backup alias for that driver step
     */
    protected function protectedModeTestCommandName(string $command): string
    {
        return match ($command) {
            CliCommands::PROTECTED_MODE_TEST_ENTER => CliCommands::BACKUP_TEST_FREEZE_ENTER,
            CliCommands::PROTECTED_MODE_TEST_LEAVE => CliCommands::BACKUP_TEST_FREEZE_LEAVE,
            CliCommands::PROTECTED_MODE_TEST_OPEN => CliCommands::BACKUP_TEST_FREEZE_OPEN,
            default => $command,
        };
    }
}

/**
 * Runtime context that registers no project state: the framework mount supplies the freeze row.
 */
final class DriverTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}
