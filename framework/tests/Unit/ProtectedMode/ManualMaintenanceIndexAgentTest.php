<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\ProtectedMode;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Pages\Maintenance\AbstractHilosMaintenancePage;
use Hilos\ProtectedMode\DTO\ManualMaintenanceEnableSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenanceDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\ManualMaintenanceOutcome;
use Hilos\ProtectedMode\ProtectedModeAdmissionConstants;
use Hilos\ProtectedMode\ProtectedModeAgentRequest;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The index agent keeps manual maintenance separate from the test and restore ladders.
 */
final class ManualMaintenanceIndexAgentTest extends TestCase
{
    /** @var ?EnvAccessor Previous environment accessor */
    private ?EnvAccessor $previousEnv = null;

    /** @var ?ClusterContext Previous cluster context */
    private ?ClusterContext $previousCluster = null;

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = new ClusterContext();
        Hilos::$sr = new SignalRouter();
    }

    protected function tearDown(): void
    {
        AbstractHilosMaintenancePage::reset();
        RtStaleness::reset();
        Hilos::$sr = null;
        Hilos::$rt = null;
        Hilos::$browser = null;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;

        parent::tearDown();
    }

    public function testBrowserSignalWaitsForReadyAndAnswersOnlyOnce(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();
        $this->askFromBrowser($agent);
        $entry = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $entry);
        $this->assertSame('browser-key', $entry->initiatorAcceptKey);
        $this->assertSame('session-hash', $entry->initiatorSessionTokenHash);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent->onTick();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal(), 'The row alone does not confirm entry');
        $agent->onProtectedModeReady();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal(), 'The legacy hook does not confirm manual entry');
        $agent->deliverProtectedModeOutcome($this->continuation($agent, $entry), new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
        $this->assertNull($this->browserAnswer()->error);
        $agent->onProtectedModeReady();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testBrowserSignalPreservesPreflightAndCoreRefusalReasons(): void
    {
        $agent = new ManualMaintenanceTestAgent();
        Hilos::$rt = null;
        $this->askFromBrowser($agent);
        $this->assertSame('protected mode is not mounted on this node', $this->browserAnswer()->error);

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $this->askFromBrowser($agent);
        $this->assertSame('manual maintenance is already active', $this->browserAnswer()->error);

        $this->row(StateProtectedModeRuntime::PHASE_ACTIVE, 'restore');
        $this->askFromBrowser($agent);
        $this->assertSame("protected mode is already active for 'restore'", $this->browserAnswer()->error);

        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $this->askFromBrowser($agent);
        $entry = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $entry);
        $this->askFromBrowser($agent, 'second-submit');
        $busy = $this->browserAnswer('second-submit');
        $this->assertSame('another protected-mode request is still in flight', $busy->error);
        $agent->deliverProtectedModeOutcome($this->continuation($agent, $entry), new ProtectedModeRequestOutcome(
            DeliveryOutcome::Refused,
            new DeliveryRefusal(DeliveryRefusalReason::FreezeConflict),
        ));
        $this->assertSame('Another operation is already running on this node; wait for it to finish', $this->browserAnswer()->error);
        $agent->onProtectedModeReady();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testBrowserTimeoutIsUnconfirmedAndLateOutcomeCannotAnswerTheNextRequest(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();
        $this->askFromBrowser($agent);
        $entry = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $entry);
        $original = $this->continuation($agent, $entry);
        $agent->ageManualWait();
        $agent->onTick();
        $error = $this->browserAnswer()->error;
        $this->assertNotNull($error);
        $this->assertStringStartsWith(
            'The result of turning on maintenance is unconfirmed. Check the state in Maintenance before trying again. ',
            $error,
        );
        $this->assertStringContainsString('protected mode did not complete enable within 13s', $error);

        $this->askFromBrowser($agent, 'next-submit');
        $entry = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $entry);
        $next = $this->continuation($agent, $entry);
        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $ready = new ProtectedModeRequestOutcome(DeliveryOutcome::Done);
        $agent->deliverProtectedModeOutcome($original, $ready);
        $agent->onTick();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
        $agent->deliverProtectedModeOutcome($next, $ready);
        $this->assertNull($this->browserAnswer('next-submit')->error);
    }

    #[DataProvider('failedRequests')]
    public function testBrowserEnableReportsDistinctTransportFailures(DeliveryOutcome $kind, string $reason): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();
        $this->askFromBrowser($agent);
        $request = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $request);

        $agent->deliverProtectedModeOutcome($this->continuation($agent, $request), new ProtectedModeRequestOutcome($kind));

        $this->assertSame($reason, $this->browserAnswer()->error);
        $this->assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
    }

    public static function failedRequests(): array
    {
        return [
            'not delivered' => [DeliveryOutcome::NotDelivered, 'the maintenance request was not delivered'],
            'recipient expired' => [DeliveryOutcome::Expired, 'the maintenance request expired before the recipient could act'],
            'unknown' => [
                DeliveryOutcome::Unknown,
                'The result of turning on maintenance is unconfirmed. Check the state in Maintenance before trying again.'
                . ' the maintenance mode may already have changed',
            ],
        ];
    }

    public function testOnlyProtectedModeRtSyncMarksTheMaintenanceStateStale(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        Hilos::initBrowser();
        Hilos::$browser = new IdentityTestBrowser(userId: 1, admin: true);
        $agent = new ManualMaintenanceTestAgent();
        new ManualMaintenanceStatePage($agent)->onSubscribe('maintenance-viewer', new PageRouteParams([]));
        while (Hilos::$sr?->getNextQueuedSignal() !== null) {
            continue;
        }
        // The answer that left marked the section for its nearest tick, which sends the viewer the
        // state once, since nothing was broadcast to match it; the row then moves, so a tick of a
        // marked section has something to send.
        AbstractHilosMaintenancePage::onAgentTick($agent);
        $this->assertNotNull(Hilos::$sr?->getNextQueuedSignal());
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE, passHashes: ['moved']);

        $agent->onSignalRtSyncUpdated(new RtSyncUpdatedSignalData('other', 'runtime', []), '', '');
        AbstractHilosMaintenancePage::onAgentTick($agent);
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());

        $agent->onSignalRtSyncUpdated(
            new RtSyncUpdatedSignalData(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::ID, []),
            '',
            '',
        );
        AbstractHilosMaintenancePage::onAgentTick($agent);
        $this->assertNotNull(Hilos::$sr?->getNextQueuedSignal());
    }

    public function testEnableCarriesBrowserIdentityAndAnswersOnReadyOnly(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];

        $agent->enable('browser-key', 'session-hash', static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        });

        $request = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $request);
        $this->assertSame(StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE, $request->operation);
        $this->assertSame(StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, $request->entryMode);
        $this->assertSame('browser-key', $request->initiatorAcceptKey);
        $this->assertSame('session-hash', $request->initiatorSessionTokenHash);
        $this->assertSame(HilosAgentType::HILOS_INDEX, $request->initiatorAgentType);
        $this->assertNull($request->initiatorAgentIndex);
        $this->assertSame([], $outcomes);

        $agent->deliverProtectedModeOutcome($this->continuation($agent, $request), new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
        $agent->onProtectedModeReady();

        $this->assertCount(1, $outcomes);
        $this->assertSame(ManualMaintenanceOutcome::SUCCEEDED, $outcomes[0]->status);
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $outcomes[0]->phase);
    }

    public function testCliEnableHasNoBrowserAndARefusalReleasesTheWaiter(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];
        $reply = static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };

        $agent->enable('', null, $reply);
        $request = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $request);
        $this->assertSame('', $request->initiatorAcceptKey);
        $this->assertNull($request->initiatorSessionTokenHash);

        $agent->deliverProtectedModeOutcome($this->continuation($agent, $request), new ProtectedModeRequestOutcome(
            DeliveryOutcome::Refused,
            new DeliveryRefusal(DeliveryRefusalReason::NotLeader),
        ));
        $this->assertSame(ManualMaintenanceOutcome::REFUSED, $outcomes[0]->status);
        $this->assertSame('The cluster has no leader right now; try again in a moment', $outcomes[0]->reason);

        $agent->enable('', null, $reply);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE));
    }

    public function testPreflightRefusesMissingAndOccupiedRows(): void
    {
        Hilos::$rt = null;
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];
        $reply = static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };

        $agent->enable('', null, $reply);
        $this->assertStringContainsString('not mounted', (string)$outcomes[0]->reason);

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent->enable('', null, $reply);
        $this->assertStringContainsString('already active', (string)$outcomes[1]->reason);

        $this->row(StateProtectedModeRuntime::PHASE_ACTIVE, 'restore');
        $agent->enable('', null, $reply);
        $this->assertStringContainsString('restore', (string)$outcomes[2]->reason);
        $this->assertNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE));
    }

    public function testEnableRequiresBothHalvesOfABrowserIdentity(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];
        $reply = static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };

        $agent->enable('browser-key', null, $reply);
        $agent->enable('', 'session-hash', $reply);
        $agent->enable('browser-key', '', $reply);

        $this->assertCount(3, $outcomes);
        foreach ($outcomes as $outcome) {
            $this->assertSame(ManualMaintenanceOutcome::REFUSED, $outcome->status);
        }
        $this->assertNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE));
    }

    public function testDisableAndPassRequireTheExactManualWindowAndInitiator(): void
    {
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];
        $reply = static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, 'restore');
        $agent->disable($reply);
        $this->assertStringContainsString('not manual', (string)$outcomes[0]->reason);

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, initiatorType: 'other-agent');
        $agent->mint($reply);
        $this->assertStringContainsString('another agent', (string)$outcomes[1]->reason);

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, entryMode: StateProtectedModeRuntime::ENTRY_MODE_FREEZE);
        $agent->disable($reply);
        $this->assertStringContainsString('not manual', (string)$outcomes[2]->reason);

        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent->mint($reply);
        $this->assertStringContainsString('inactive', (string)$outcomes[3]->reason);
        $this->assertNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_PASS));
        $this->assertNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_DISABLE));
    }

    public function testDisableWaitsForInactiveAndPassWaitsForItsOwnHash(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];
        $reply = static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };

        $agent->disable($reply);
        $disable = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $agent->onTick();
        $this->assertSame([], $outcomes);

        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent->onTick();
        $this->assertSame([], $outcomes, 'Inactive without acceptance cannot answer the operator');
        $agent->deliverProtectedModeOutcome($this->continuation($agent, $disable), new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
        $agent->onTick();
        $this->assertSame(ManualMaintenanceOutcome::SUCCEEDED, $outcomes[0]->status);
        $this->assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $outcomes[0]->phase);

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent->mint($reply);
        $request = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_PASS);
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $request);
        $agent->onTick();
        $this->assertCount(1, $outcomes);

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, passHashes: [$request->passHash]);
        $agent->onTick();
        $agent->onTick();
        $this->assertCount(2, $outcomes);
        $this->assertSame(ManualMaintenanceOutcome::SUCCEEDED, $outcomes[1]->status);
        $this->assertSame(hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, (string)$outcomes[1]->pass), $request->passHash);
    }

    public function testSingleFlightCoversManualAndTestCommandsAndTimeoutIsUnconfirmed(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];
        $reply = static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };

        $agent->enable('', null, $reply);
        $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $agent->enable('', null, $reply);
        $this->assertStringContainsString('still in flight', (string)$outcomes[0]->reason);

        $agent->onSignalCommand(
            new CommandRequestDTO('test-busy', CliCommands::PROTECTED_MODE_TEST_ENTER, ['operation' => 'restore']),
            '',
            '',
        );
        $busyReply = $this->nextSignal(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $busyReply);
        $this->assertSame(CommandConstants::STATUS_ERROR, $busyReply->status);
        $this->assertStringContainsString('still in flight', (string)$busyReply->payload[CommandConstants::FIELD_MESSAGE]);

        $agent->ageManualWait();
        $agent->onTick();
        $agent->onProtectedModeReady();
        $this->assertCount(2, $outcomes);
        $this->assertSame(ManualMaintenanceOutcome::UNCONFIRMED, $outcomes[1]->status);
        $this->assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $outcomes[1]->phase);
    }

    public function testCommandChannelDispatchesEnablePassAndDisableWithSingleOkReplies(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();

        $agent->onSignalCommand(new CommandRequestDTO('corr-enable', CliCommands::MAINTENANCE_ENABLE, []), '', '');
        $enable = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE);
        $this->assertInstanceOf(ProtectedModeEnableSignalData::class, $enable);

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent->onTick();
        $agent->deliverProtectedModeOutcome($this->continuation($agent, $enable), new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
        $reply = $this->nextSignal(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
        $this->assertSame('corr-enable', $reply->correlationId);
        $this->assertSame(['phase' => StateProtectedModeRuntime::PHASE_VERIFYING], $reply->payload);

        $agent->onSignalCommand(new CommandRequestDTO('corr-pass', CliCommands::MAINTENANCE_PASS, []), '', '');
        $passRequest = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_PASS);
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $passRequest);

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, passHashes: [$passRequest->passHash]);
        $agent->onTick();
        $passReply = $this->nextSignal(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $passReply);
        $this->assertSame(CommandConstants::STATUS_OK, $passReply->status);
        $this->assertSame('corr-pass', $passReply->correlationId);
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $passReply->payload['phase']);
        $this->assertIsString($passReply->payload['pass']);
        $this->assertSame(
            hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, (string)$passReply->payload['pass']),
            $passRequest->passHash,
        );

        $agent->onSignalCommand(new CommandRequestDTO('corr-disable', CliCommands::MAINTENANCE_DISABLE, []), '', '');
        $disable = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $agent->deliverProtectedModeOutcome($this->continuation($agent, $disable), new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
        $agent->onTick();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal(), 'Acceptance alone cannot answer the operator');

        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent->onTick();
        $disableReply = $this->nextSignal(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $disableReply);
        $this->assertSame(CommandConstants::STATUS_OK, $disableReply->status);
        $this->assertSame('corr-disable', $disableReply->correlationId);
        $this->assertSame(['phase' => StateProtectedModeRuntime::PHASE_INACTIVE], $disableReply->payload);
    }

    public function testCommandChannelPreflightRefusalRepliesWithError(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent = new ManualMaintenanceTestAgent();

        $agent->onSignalCommand(new CommandRequestDTO('corr-err', CliCommands::MAINTENANCE_ENABLE, []), '', '');
        $reply = $this->nextSignal(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        $this->assertSame('corr-err', $reply->correlationId);
        $this->assertStringContainsString(
            'manual maintenance is already active',
            (string)$reply->payload[CommandConstants::FIELD_MESSAGE],
        );
    }

    public function testCommandChannelTimeoutRepliesWithErrorCarryingPhase(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();

        $agent->onSignalCommand(new CommandRequestDTO('corr-timeout', CliCommands::MAINTENANCE_ENABLE, []), '', '');
        $this->assertNotNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE));

        $agent->ageManualWait();
        $agent->onTick();
        $reply = $this->nextSignal(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        $this->assertSame('corr-timeout', $reply->correlationId);
        $this->assertStringContainsString('(phase: inactive)', (string)$reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testCommandChannelManualCommandWhileTestOrOperatorWaitInFlightRepliesStillInFlight(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();

        $agent->onSignalCommand(new CommandRequestDTO('test-busy', CliCommands::PROTECTED_MODE_TEST_ENTER, [
            'operation' => 'restore',
        ]), '', '');
        $this->assertNotNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE));

        foreach ([CliCommands::MAINTENANCE_ENABLE, CliCommands::MAINTENANCE_DISABLE, CliCommands::MAINTENANCE_PASS] as $command) {
            $agent->onSignalCommand(new CommandRequestDTO('busy-' . $command, $command, []), '', '');
            $reply = $this->nextSignal(SignalTypeConstants::COMMAND_REPLY);
            $this->assertInstanceOf(CommandReplyDTO::class, $reply);
            $this->assertSame(CommandConstants::STATUS_ERROR, $reply->status);
            $this->assertSame('busy-' . $command, $reply->correlationId);
            $this->assertStringContainsString('still in flight', (string)$reply->payload[CommandConstants::FIELD_MESSAGE]);
        }
    }

    public function testAnExistingTestOrOperatorWaitRefusesAManualRequest(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();
        $agent->onSignalCommand(new CommandRequestDTO('test-enter', CliCommands::PROTECTED_MODE_TEST_ENTER, [
            'operation' => 'restore',
        ]), '', '');
        $this->assertNotNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE));

        $outcomes = [];
        $reply = static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };
        $agent->enable('', null, $reply);
        $this->assertStringContainsString('still in flight', (string)$outcomes[0]->reason);
        $this->assertNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE));

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, 'restore');
        $otherAgent = new ManualMaintenanceTestAgent();
        $otherAgent->onSignalCommand(new CommandRequestDTO('test-pass', CliCommands::PROTECTED_MODE_TEST_PASS, []), '', '');
        $this->assertNotNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_PASS));
        $otherAgent->disable($reply);
        $this->assertStringContainsString('still in flight', (string)$outcomes[1]->reason);
    }

    public function testPassTimeoutDropsTheClearValueAndCallsBackOnlyOnce(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];
        $agent->mint(static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        });
        $request = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_PASS);
        $this->assertInstanceOf(ProtectedModePassSignalData::class, $request);

        $agent->ageManualWait();
        $agent->onTick();
        $this->assertSame(ManualMaintenanceOutcome::UNCONFIRMED, $outcomes[0]->status);
        $this->assertNull($outcomes[0]->pass);
        $this->assertStringContainsString('close and reopen', (string)$outcomes[0]->reason);

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, passHashes: [$request->passHash]);
        $agent->onTick();
        $this->assertCount(1, $outcomes);
    }

    public function testMissingRuntimeRowCannotConfirmDisable(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];
        $agent->disable(static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        });
        $disable = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $agent->deliverProtectedModeOutcome($this->continuation($agent, $disable), new ProtectedModeRequestOutcome(DeliveryOutcome::Done));

        Hilos::$rt = null;
        $agent->onTick();
        $this->assertSame([], $outcomes);

        $agent->ageManualWait();
        $agent->onTick();
        $this->assertSame(ManualMaintenanceOutcome::UNCONFIRMED, $outcomes[0]->status);
        $this->assertNull($outcomes[0]->phase);
    }

    public function testTestCommandsCannotDriveManualMaintenance(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent = new ManualMaintenanceTestAgent();
        $agent->onSignalCommand(new CommandRequestDTO('enter', CliCommands::PROTECTED_MODE_TEST_ENTER, [
            'operation' => StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
        ]), '', '');
        $this->assertRefusedCommand('manual maintenance');
        $this->assertNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_ENABLE));

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        foreach ([CliCommands::PROTECTED_MODE_TEST_OPEN, CliCommands::PROTECTED_MODE_TEST_PASS, CliCommands::PROTECTED_MODE_TEST_CLOSE] as $command) {
            $agent->onSignalCommand(new CommandRequestDTO($command, $command, []), '', '');
            $this->assertRefusedCommand($command === CliCommands::PROTECTED_MODE_TEST_CLOSE ? 'direct verification' : 'manual maintenance');
        }
        $this->assertNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_DISABLE));
        $this->assertNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_PASS));
        $this->assertNull($this->nextSignal(SignalTypeConstants::PROTECTED_MODE_REFREEZE));
    }

    public function testBrowserDisableSharesTheExistingWaiterAndDoesNotAnswerOnReady(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, admitted: ['session-hash']);
        Hilos::$browser = new IdentityTestBrowser(7, true);
        $agent = new ManualMaintenanceTestAgent();
        $ask = new ManualMaintenanceDisableSignalData(
            'browser-key', 'session-hash', 'disable-submit', HilosSignalConstants::MAINTENANCE_DISABLE,
            HilosSignalConstants::MAINTENANCE_DISABLE_DONE, 'Maintenance is off — pages are reloading',
        );
        $agent->onSignalAgent(new AgentSignalData($ask), 'agent/hilos_index', HilosSignalConstants::MAINTENANCE_AGENT_DISABLE);
        $disable = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $agent->onProtectedModeReady();
        $agent->onTick();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());

        $agent->onSignalAgent(new AgentSignalData($ask), 'agent/hilos_index', HilosSignalConstants::MAINTENANCE_AGENT_DISABLE);
        $busy = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(HilosSignalConstants::MAINTENANCE_DISABLE_DONE, $busy?->signalName->getName());
        $this->assertSame('another protected-mode request is still in flight', $busy?->data->data->error);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());

        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent->onTick();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
        $agent->deliverProtectedModeOutcome($this->continuation($agent, $disable), new ProtectedModeRequestOutcome(DeliveryOutcome::Done));
        $agent->onTick();
        $done = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(HilosSignalConstants::MAINTENANCE_DISABLE_DONE, $done?->signalName->getName());
        $this->assertNull($done?->data->data->error);
        $agent->onTick();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testAcceptedDisableDoesNotConfirmAnInactiveSnapshotAfterAnotherGeneration(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, freezeId: 'original-freeze', attemptId: 'original-attempt');
        $agent = new ManualMaintenanceTestAgent();
        $outcomes = [];
        $agent->disable(static function (ManualMaintenanceOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        });
        $disable = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $this->assertSame(ProtectedModeDisableSignalData::RELEASE_OPERATOR, $disable->releaseMode);
        $this->assertSame('original-freeze', $disable->expectedFreezeId);
        $this->assertSame('original-attempt', $disable->expectedFreezeAttemptId);
        $agent->deliverProtectedModeOutcome($this->continuation($agent, $disable), new ProtectedModeRequestOutcome(DeliveryOutcome::Done));

        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, freezeId: 'next-freeze', attemptId: 'next-attempt');
        $agent->onSignalRtSyncUpdated(new RtSyncUpdatedSignalData(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::ID, []), '', '');
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        $agent->onTick();
        $this->assertSame([], $outcomes);

        $agent->ageManualWait();
        $agent->onTick();
        $this->assertSame(ManualMaintenanceOutcome::UNCONFIRMED, $outcomes[0]->status);
    }

    public static function disableCompletionOrders(): iterable
    {
        yield 'outcome last' => [true, false, false];
        yield 'local row last' => [false, false, false];
        yield 'local freshness last' => [false, true, false];
        yield 'local freshness after the deadline' => [false, true, true];
    }

    #[DataProvider('disableCompletionOrders')]
    public function testDisableAnswersOnTheLastFreshFact(bool $outcomeLast, bool $stale, bool $tooLate): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING);
        $agent = new ManualMaintenanceTestAgent();
        $agent->onSignalCommand(new CommandRequestDTO('opening', CliCommands::MAINTENANCE_DISABLE, []), '', '');
        $disable = $this->nextSignal(SignalTypeConstants::PROTECTED_MODE_DISABLE);
        $this->assertInstanceOf(ProtectedModeDisableSignalData::class, $disable);
        $accepted = fn () => $agent->deliverProtectedModeOutcome(
            $this->continuation($agent, $disable), new ProtectedModeRequestOutcome(DeliveryOutcome::Done),
        );
        $update = new RtSyncUpdatedSignalData(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::ID, []);
        if (!$outcomeLast) {
            $accepted();
        }
        if ($stale) {
            RtStaleness::mark(StateProtectedModeRuntime::RT_ITEM, [StateProtectedModeRuntime::ID], microtime(true));
        }
        $this->row(StateProtectedModeRuntime::PHASE_INACTIVE);
        if ($outcomeLast || $stale) {
            $agent->onSignalRtSyncUpdated($update, '', '');
            $this->assertNull(Hilos::$sr->getNextQueuedSignal());
        }
        if ($tooLate) {
            $agent->ageManualWait();
        }
        if ($outcomeLast) {
            $accepted();
        } else {
            RtStaleness::clear(StateProtectedModeRuntime::RT_ITEM, [StateProtectedModeRuntime::ID]);
            $agent->onSignalRtSyncUpdated($update, '', '');
        }
        if ($tooLate) {
            $this->assertNull(Hilos::$sr->getNextQueuedSignal());
            $agent->onTick();
            $this->assertRefusedCommand('did not complete disable');
        } else {
            $reply = $this->nextSignal(SignalTypeConstants::COMMAND_REPLY);
            $this->assertInstanceOf(CommandReplyDTO::class, $reply, 'The last fact answers without a tick');
            $this->assertSame(CommandConstants::STATUS_OK, $reply->status);
            $this->assertSame('opening', $reply->correlationId);
            $this->assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $reply->payload['phase']);
            $agent->onTick();
        }
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testBrowserDisableRefusesAForeignAgentIndexBeforeCore(): void
    {
        $this->row(StateProtectedModeRuntime::PHASE_VERIFYING, admitted: ['session-hash']);
        Hilos::$browser = new IdentityTestBrowser(7, true);
        new ManualMaintenanceTestAgent('3')->onSignalAgent(new AgentSignalData(new ManualMaintenanceDisableSignalData(
            'browser-key', 'session-hash', 'disable-submit', HilosSignalConstants::MAINTENANCE_DISABLE,
            HilosSignalConstants::MAINTENANCE_DISABLE_DONE, null,
        )), 'agent/hilos_index', HilosSignalConstants::MAINTENANCE_AGENT_DISABLE);
        $done = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(HilosSignalConstants::MAINTENANCE_DISABLE_DONE, $done?->signalName->getName());
        $this->assertSame('manual maintenance was initiated by another agent', $done?->data->data->error);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    private function askFromBrowser(ManualMaintenanceTestAgent $agent, string $requestId = 'browser-submit'): void
    {
        $agent->onSignalAgent(new AgentSignalData(new ManualMaintenanceEnableSignalData(
            'browser-key', 'session-hash', $requestId, HilosSignalConstants::MAINTENANCE_ENABLE,
            HilosSignalConstants::MAINTENANCE_ENABLE_DONE, 'Maintenance is on — the system is closed to visitors',
        )), 'agent/hilos_index', HilosSignalConstants::MAINTENANCE_AGENT_ENABLE);
    }

    private function browserAnswer(string $requestId = 'browser-submit'): HandoverAnswerSignalData
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertNotNull($signal);
        $this->assertSame(HilosSignalConstants::MAINTENANCE_ENABLE_DONE, $signal->signalName->getName());
        $this->assertInstanceOf(AgentSignalData::class, $signal->data);
        $this->assertInstanceOf(HandoverAnswerSignalData::class, $signal->data->data);
        $answer = $signal->data->data;
        $this->assertSame('browser-key', $answer->acceptKey);
        $this->assertSame($requestId, $answer->requestId);
        $this->assertSame(HilosSignalConstants::MAINTENANCE_ENABLE, $answer->action);
        $this->assertNull($answer->errorType);
        $this->assertNull($answer->errorDetail);
        $this->assertArrayNotHasKey('sessionHash', $answer->toArray());

        return $answer;
    }

    /**
     * @param string $phase Runtime phase
     * @param ?string $operation Operation on an occupied row
     * @param ?string $initiatorType Recorded initiator type
     * @param ?string $entryMode How the row was entered
     * @param list<string> $passHashes Pass hashes on the row
     * @param list<string> $admitted Admitted browser session hashes
     * @param ?string $freezeId Cluster generation on the row
     * @param ?string $attemptId Enable attempt on the row
     */
    private function row(
        string $phase,
        ?string $operation = StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
        ?string $initiatorType = HilosAgentType::HILOS_INDEX,
        ?string $entryMode = StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        array $passHashes = [],
        array $admitted = [],
        ?string $freezeId = null,
        ?string $attemptId = null,
    ): void {
        Hilos::$rt = new ManualMaintenanceTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::entryMode => $phase === StateProtectedModeRuntime::PHASE_INACTIVE ? null : $entryMode,
            StateProtectedModeRuntime::operation => $phase === StateProtectedModeRuntime::PHASE_INACTIVE ? null : $operation,
            StateProtectedModeRuntime::freezeId => $freezeId,
            StateProtectedModeRuntime::freezeAttemptId => $attemptId,
            StateProtectedModeRuntime::initiatorAgentType => $phase === StateProtectedModeRuntime::PHASE_INACTIVE ? null : $initiatorType,
            StateProtectedModeRuntime::initiatorAgentIndex => null,
            StateProtectedModeRuntime::passHashes => $passHashes,
            StateProtectedModeRuntime::admittedSessionTokenHashes => $admitted,
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    private function continuation(
        ManualMaintenanceTestAgent $agent,
        ProtectedModeEnableSignalData|ProtectedModeDisableSignalData $request,
    ): ProtectedModeAgentRequest {
        $continuation = $agent->takeProtectedModeRequest($request);
        $this->assertInstanceOf(ProtectedModeAgentRequest::class, $continuation);
        $this->assertNotNull($continuation->onOutcome);

        return $continuation;
    }

    /**
     * @param string $type Signal type sought in the queue
     * @return mixed Payload of the first matching queued signal, or null
     */
    private function nextSignal(string $type): mixed
    {
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalType->getType() === $type) {
                return $signal->data;
            }
        }

        return null;
    }

    /**
     * @param string $reasonFragment Reason the refused command must contain
     */
    private function assertRefusedCommand(string $reasonFragment): void
    {
        $reply = $this->nextSignal(SignalTypeConstants::COMMAND_REPLY);
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        $this->assertStringContainsString($reasonFragment, (string)$reply->payload[CommandConstants::FIELD_MESSAGE]);
    }
}

/** Test carrier that exposes the three transport-neutral protected operations. */
final class ManualMaintenanceTestAgent extends AbstractHilosIndexAgent
{
    /**
     * @param ?string $agentIndex Agent index, or null for the singleton index agent
     */
    public function __construct(?string $agentIndex = null)
    {
        $this->agentIndex = $agentIndex;
    }

    /**
     * @param string $acceptKey Browser accept key, or empty for CLI
     * @param ?string $sessionHash Browser session hash, or null for CLI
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

    /** Backdates the wait to exercise its expiry in one tick. */
    public function ageManualWait(): void
    {
        $since = new ReflectionProperty(AbstractHilosIndexAgent::class, 'manualMaintenanceSince');
        $since->setValue($this, microtime(true) - CommandChannelWindows::AGENT_WAIT_SECONDS - 1.0);
    }
}

/** Runtime context whose only item is the framework protected-mode row. */
final class ManualMaintenanceTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

/** Concrete Maintenance page for the index agent's RT-sync delivery test. */
final class ManualMaintenanceStatePage extends AbstractHilosMaintenancePage
{
}
