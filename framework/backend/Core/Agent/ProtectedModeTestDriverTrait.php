<?php

declare(strict_types=1);

namespace Hilos\Core\Agent;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\CLI\Commands\CommandChannelClientTrait;
use Hilos\Core\CLI\Commands\TestOnlyCommand;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Hilos;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\ProtectedMode\ProtectedModeReleaseConfirmation;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Throwable;

/**
 * Drives protected mode from a test, through the one entry the mode actually has.
 *
 * An agent that uses this answers `test:protected-mode:enter`, `test:protected-mode:leave` and
 * `test:protected-mode:open` by calling {@see AbstractAgent::requestProtectedModeEnable()} /
 * {@see AbstractAgent::requestProtectedModeVerify()} /
 * {@see AbstractAgent::requestProtectedModeDisable()} - the same requests a restore makes. No
 * state is forced and no second entry is opened, which is the point: the initiator identity
 * those requests record is what authorizes the later release and what the agent-start gate
 * lets through, so a synthetic entry would exercise a path production does not have.
 *
 * **The drive is three steps because production is three steps.** Leave means "the driven
 * operation is over" and lands in the verification window, exactly where a finished restore now
 * lands; open is the separate, explicit lift. Nothing opens a system by finishing its own operation, on either path. The
 * open is a `test:` command of its own rather than the operator's
 * ({@see ProtectedModeOperatorTrait}) because a command routes to exactly one agent type per
 * project and that one belongs to the agent running real operations - while a freeze may only
 * be driven by the agent the row records as its initiator.
 *
 * A trait rather than a method set on {@see AbstractAgent}, because putting the commands there
 * would hand a test-drive of the freeze to every agent of every project - the same reasoning
 * that made {@see CommandChannelClientTrait} a trait. The Hilos index agent uses the default
 * names; the backup agent maps them to its own freeze commands. Each wire name still belongs
 * to exactly one agent type per project (HIL-1211).
 *
 * **The reply is a verdict, not an acknowledgement.** Every command answers once the mode has
 * really moved: enter from {@see onProtectedModeReady()}, leave when this node's row reads
 * verifying, open when it is back to inactive. That is what lets a test act on the next line
 * instead of polling.
 *
 * **Why the pre-checks exist at all.** The core drops an unauthorized disable and a disable with
 * no freeze by logging a warning and replying to nobody. Without checking the row first, those
 * cases would reach the caller as a mute timeout instead of a reason, and the timeout is the
 * least informative thing a test can be told. A repeat enable is the core's to answer since
 * HIL-909: with ready, or with a refusal that names its reason.
 *
 * The CLI refuses a production-like environment through {@see TestOnlyCommand}; the command
 * socket applies the same refusal to every `test:` name before routing it. The agent does not
 * repeat that gate, including when a test reaches the command socket directly over TCP.
 *
 * **How long it waits for the mode, and why that number is not declared here.** This agent's
 * window is {@see CommandChannelWindows::AGENT_WAIT_SECONDS}, the same one
 * {@see ProtectedModeOperatorTrait} waits out. Three windows are nested, but there are TWO
 * chains, not one, and the one this trait is driven through is the test stand's: agent -> e2e
 * client -> channel ({@see CommandClient}). The middle link here is Playwright reaching the
 * command port over TCP, NOT the CLI process ({@see CommandChannelClientTrait}) that stands
 * there in production - the two are a different program with the same role. This window is the
 * innermost of both chains, so what comes back to the test is the reason worded below rather
 * than a mute timeout from the link outside it.
 */
trait ProtectedModeTestDriverTrait
{
    /** @var ?string Correlation id of the drive command being awaited, or null when idle */
    private ?string $protectedModeTestCorrelationId = null;

    private ?string $protectedModeTestAttemptId = null;

    /** @var float Microtime the awaited command was accepted at */
    private float $protectedModeTestSince = 0.0;

    /** @var string Phase whose arrival answers the awaited command; empty while an enter awaits its ready relay */
    private string $protectedModeTestAwaitedPhase = '';

    private ?ProtectedModeReleaseConfirmation $protectedModeTestRelease = null;

    /**
     * Whether this command is one of the three this trait drives.
     *
     * @param string $command Command-channel wire name
     * @return bool True when {@see handleProtectedModeTestCommand()} owns it
     */
    protected function isProtectedModeTestCommand(string $command): bool
    {
        return $command === $this->protectedModeTestCommandName(CliCommands::PROTECTED_MODE_TEST_ENTER)
            || $command === $this->protectedModeTestCommandName(CliCommands::PROTECTED_MODE_TEST_LEAVE)
            || $command === $this->protectedModeTestCommandName(CliCommands::PROTECTED_MODE_TEST_OPEN);
    }

    /**
     * @param string $command Default driver command name
     * @return string Wire name owned by this carrier
     */
    protected function protectedModeTestCommandName(string $command): string
    {
        return $command;
    }

    /**
     * Accepts one drive command, refusing outright anything the core would drop silently.
     *
     * @param CommandRequestDTO $data Command request routed to this agent
     */
    protected function handleProtectedModeTestCommand(CommandRequestDTO $data): void
    {
        if ($this->protectedModeTestCorrelationId !== null) {
            // One drive at a time: a second would overwrite the correlation id and strand the
            // first caller on the channel until its own timeout.
            $this->refuseProtectedModeTest($data->correlationId, 'another protected-mode command is still in flight');

            return;
        }

        $freeze = $this->protectedModeTestRow();
        if ($freeze === null) {
            $this->refuseProtectedModeTest(
                $data->correlationId,
                'protected mode is not mounted on this node, so it cannot be driven here',
            );

            return;
        }

        if ($data->command === $this->protectedModeTestCommandName(CliCommands::PROTECTED_MODE_TEST_ENTER)) {
            $this->enterProtectedModeForTest($data, $freeze);

            return;
        }

        if ($data->command === $this->protectedModeTestCommandName(CliCommands::PROTECTED_MODE_TEST_LEAVE)) {
            $this->leaveProtectedModeForTest($data, $freeze);

            return;
        }

        $this->openProtectedModeForTest($data, $freeze);
    }

    /**
     * Answers a pending enter once the freeze has actually taken hold.
     *
     * The result belongs to the particular enter that earned readiness. It arrives after the
     * local RT stream applies the freeze, including on an initiator node following a leader.
     *
     * The verifier circle is photographed before this hook, by the worker's ready relay
     * (HIL-1118), so the drive sees the circle without a line of its own: it freezes without
     * replacing any database, and the window opens over the same circle the relay read.
     */
    public function onProtectedModeReady(): void
    {
        if ($this->protectedModeTestCorrelationId === null || $this->protectedModeTestAwaitedPhase !== '') {
            return;
        }

        $this->answerProtectedModeTest(StateProtectedModeRuntime::PHASE_ACTIVE);
    }

    /**
     * Answers a pending enter when the freeze was refused by the daemon or leader.
     *
     * @param string $reason Human-readable operator-facing refusal reason
     */
    public function onProtectedModeRefused(string $reason): void
    {
        if ($this->protectedModeTestCorrelationId === null || $this->protectedModeTestAwaitedPhase !== '') {
            return;
        }

        $correlationId = $this->protectedModeTestCorrelationId;
        $attemptId = $this->protectedModeTestAttemptId;
        $this->clearProtectedModeTest();
        $this->refuseProtectedModeTest($correlationId, $reason, $attemptId);
    }

    /**
     * Finishes a pending leave or open, and expires any command whose window ran out.
     *
     * The carrier calls this from its own onTick. Leave answers from the local verification
     * phase. Open also requires the outcome of the release that this command sent.
     */
    protected function tickProtectedModeTestDriver(): void
    {
        if ($this->protectedModeTestCorrelationId === null) {
            return;
        }

        $phase = $this->protectedModeTestRow()?->phase ?? StateProtectedModeRuntime::PHASE_INACTIVE;
        if ($this->protectedModeTestRelease !== null) {
            $release = $this->protectedModeTestRelease;
            $this->observeProtectedModeTestRuntime();
            if ($release !== $this->protectedModeTestRelease) {
                return;
            }
        } elseif ($this->protectedModeTestAwaitedPhase !== '' && $phase === $this->protectedModeTestAwaitedPhase) {
            $this->answerProtectedModeTest($phase);

            return;
        }

        if ((microtime(true) - $this->protectedModeTestSince) < CommandChannelWindows::AGENT_WAIT_SECONDS) {
            return;
        }

        $waited = CommandChannelWindows::AGENT_WAIT_SECONDS;
        $target = $this->protectedModeTestAwaitedPhase === ''
            ? 'become ready'
            : "reach '{$this->protectedModeTestAwaitedPhase}'";
        $this->refuseProtectedModeTest(
            $this->protectedModeTestCorrelationId,
            "protected mode did not {$target} within {$waited}s (phase: {$phase})",
            $this->protectedModeTestAttemptId,
        );
        $this->clearProtectedModeTest();
    }

    /** Checks whether the stand's release and the fresh local opening have both arrived. */
    protected function observeProtectedModeTestRuntime(): void
    {
        $freeze = $this->protectedModeTestRow();
        $this->protectedModeTestRelease?->observe($freeze);
        if ($this->protectedModeTestRelease?->confirmsOpening($freeze)
            && (microtime(true) - $this->protectedModeTestSince) < CommandChannelWindows::AGENT_WAIT_SECONDS) {
            $this->answerProtectedModeTest(StateProtectedModeRuntime::PHASE_INACTIVE);
        }
    }

    /**
     * Asks for the freeze, unless this node's row says the core would drop the request.
     *
     * @param CommandRequestDTO $data Enter request carrying the operation name, the accept key and the session cookie
     * @param ProtectedModeRuntime $freeze This node's freeze row
     */
    private function enterProtectedModeForTest(CommandRequestDTO $data, ProtectedModeRuntime $freeze): void
    {
        if (
            $freeze->phase !== StateProtectedModeRuntime::PHASE_INACTIVE
            && $freeze->phase !== StateProtectedModeRuntime::PHASE_VERIFYING
        ) {
            $this->refuseProtectedModeTest(
                $data->correlationId,
                "protected mode is already {$freeze->phase} for '{$freeze->operation}'",
            );

            return;
        }

        $operation = $data->payload[ProtectedModeCommandConstants::FIELD_OPERATION] ?? null;
        if (!is_string($operation) || $operation === '') {
            $this->refuseProtectedModeTest($data->correlationId, 'enter needs a non-empty operation name');

            return;
        }

        if ($operation === StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE) {
            $this->refuseProtectedModeTest($data->correlationId, 'manual maintenance cannot be entered as a test freeze');

            return;
        }

        $acceptKey = $data->payload[CommandConstants::FIELD_ACCEPT_KEY] ?? null;
        $sessionToken = $data->payload[ProtectedModeCommandConstants::FIELD_SESSION_TOKEN] ?? null;

        $this->armProtectedModeTest($data->correlationId, '');
        $attemptId = $this->protectedModeTestAttemptId;

        try {
            // external-boundary: no accept key is a CLI initiator, the identity BackupAgent restores with
            $initiatorAcceptKey = is_string($acceptKey) ? $acceptKey : '';
            $this->requestProtectedModeEnable(
                $operation,
                $initiatorAcceptKey,
                // A named cookie is hashed as it stands, because a browser cannot tell this
                // command its own accept key; without one, resolved from the roster exactly the
                // way a real initiator's is. Either way the row ends up holding the hash of the
                // session that asked, which is what the two-tab e2e drives through.
                is_string($sessionToken) && $sessionToken !== ''
                    ? StateProtectedModeRuntime::hashSessionToken($sessionToken)
                    : $this->resolveInitiatorSessionTokenHash($initiatorAcceptKey),
                onOutcome: function (ProtectedModeRequestOutcome $outcome) use ($data, $attemptId): void {
                    if ($this->protectedModeTestCorrelationId !== $data->correlationId
                        || $this->protectedModeTestAttemptId !== $attemptId) {
                        return;
                    }
                    if ($outcome->outcome === DeliveryOutcome::Done) {
                        $this->onProtectedModeReady();
                    } else {
                        $this->onProtectedModeRefused(ProtectedModeRefusalCopy::forOutcome($outcome));
                    }
                },
            );
        } catch (Throwable $e) {
            // Cluster config is read on this path, so the request can fail before it is even
            // queued; leaving the state armed would hold the caller for the whole window over
            // a failure already known.
            $this->clearProtectedModeTest();
            $this->refuseProtectedModeTest($data->correlationId, 'enable request failed: ' . $e->getMessage());
        }
    }

    /**
     * Ends the driven operation into the verification window, unless the core would drop the request.
     *
     * Where a real operation ends, and for the same reason: nothing opens a system by finishing
     * its own work.
     *
     * The phase check names the two rows that are wrong on ANY node rather than demanding the
     * right one, because this row is not always the one the core judges by: on a cluster a
     * follower writes active only on its leader's settled frame (HIL-1128), so an initiator hosted
     * there can still read activating when the freeze already holds, and a check for active would
     * refuse a leave the core would take. Waiting for verifying
     * still works there - the leader broadcasts the window to its followers - so what is left to
     * catch locally is a leave with no freeze under it and a window already open, and the core's
     * own fail-closed check stays behind both.
     *
     * @param CommandRequestDTO $data Leave request
     * @param ProtectedModeRuntime $freeze This node's freeze row
     */
    private function leaveProtectedModeForTest(CommandRequestDTO $data, ProtectedModeRuntime $freeze): void
    {
        if (!$this->mayDriveProtectedModeTest($data, $freeze)) {
            return;
        }

        if (
            $freeze->phase === StateProtectedModeRuntime::PHASE_INACTIVE
            || $freeze->phase === StateProtectedModeRuntime::PHASE_VERIFYING
        ) {
            $this->refuseProtectedModeTest(
                $data->correlationId,
                "the mode is '{$freeze->phase}', so there is no operation of this node's to end",
            );

            return;
        }

        $this->armProtectedModeTest($data->correlationId, StateProtectedModeRuntime::PHASE_VERIFYING);

        try {
            $this->queueProtectedModeVerify(
                (int)(($this->protectedModeTestSince + CommandChannelWindows::AGENT_WAIT_SECONDS) * TimeConstants::MS_PER_SECOND),
            );
        } catch (InvalidArgumentException $e) {
            $this->clearProtectedModeTest();
            $this->refuseProtectedModeTest($data->correlationId, 'verify request failed: ' . $e->getMessage());
        }
    }

    /**
     * Opens the system to everyone, unless this node's row says the core would drop the request.
     *
     * Deliberately not gated on the verification window, unlike the leave above: this is the one
     * lever that gets a node out of a freeze, and a teardown lifting after a failed assertion
     * cannot know which phase the run left behind.
     *
     * @param CommandRequestDTO $data Open request
     * @param ProtectedModeRuntime $freeze This node's freeze row
     */
    private function openProtectedModeForTest(CommandRequestDTO $data, ProtectedModeRuntime $freeze): void
    {
        if (!$this->mayDriveProtectedModeTest($data, $freeze)) {
            return;
        }

        if ($freeze->operation === StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE) {
            $this->refuseProtectedModeTest($data->correlationId, 'the test open cannot drive manual maintenance');

            return;
        }

        $this->armProtectedModeTest($data->correlationId, StateProtectedModeRuntime::PHASE_INACTIVE);
        $release = $this->protectedModeTestRelease = new ProtectedModeReleaseConfirmation($freeze);

        try {
            $this->requestProtectedModeDisable(
                expectedFreezeAttemptId: $release->freezeAttemptId,
                expectedFreezeId: $release->freezeId,
                onOutcome: fn (ProtectedModeRequestOutcome $outcome) => $this->handleProtectedModeTestRelease($release, $outcome),
            );
        } catch (InvalidArgumentException $failure) {
            $this->clearProtectedModeTest();
            $this->refuseProtectedModeTest($data->correlationId, 'release request failed: ' . $failure->getMessage(), $data->commandAttemptId);
        }
    }

    /**
     * @param ProtectedModeReleaseConfirmation $release The exact wait attached to this command
     * @param ProtectedModeRequestOutcome $outcome Result of its own release
     */
    private function handleProtectedModeTestRelease(ProtectedModeReleaseConfirmation $release, ProtectedModeRequestOutcome $outcome): void
    {
        $this->observeProtectedModeRelease($outcome);
        $correlationId = $this->protectedModeTestCorrelationId;
        if ($this->protectedModeTestRelease !== $release || $correlationId === null
            || (microtime(true) - $this->protectedModeTestSince) >= CommandChannelWindows::AGENT_WAIT_SECONDS) {
            return;
        }
        if ($outcome->outcome === DeliveryOutcome::Done) {
            $release->accept();
            $this->observeProtectedModeTestRuntime();
        } else {
            $attemptId = $this->protectedModeTestAttemptId;
            $this->clearProtectedModeTest();
            $this->refuseProtectedModeTest($correlationId, ProtectedModeRefusalCopy::forOutcome($outcome), $attemptId);
        }
    }

    /**
     * Whether a freeze is here to drive and this agent is the one entitled to drive it.
     *
     * Authorized by initiator identity exactly as production authorizes it - there is no forced
     * lift here and none is wanted. A stand does not strand on that: the initiator is a
     * long-lived agent, so the open after a failed test arrives from the same agent and passes.
     * Refuses on this agent's behalf, so a caller reads a reason rather than a mute timeout.
     *
     * @param CommandRequestDTO $data Request being authorized
     * @param ProtectedModeRuntime $freeze This node's freeze row
     * @return bool True when the request may proceed
     */
    private function mayDriveProtectedModeTest(CommandRequestDTO $data, ProtectedModeRuntime $freeze): bool
    {
        if ($freeze->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            $this->refuseProtectedModeTest($data->correlationId, 'no freeze is active here');

            return false;
        }

        if (!$this->isProtectedModeTestInitiator($freeze)) {
            $initiator = $freeze->initiatorAgentType ?? 'nobody';
            $this->refuseProtectedModeTest(
                $data->correlationId,
                "the freeze was initiated by '{$initiator}', not by this agent",
            );

            return false;
        }

        return true;
    }

    /**
     * Arms the wait for one accepted command.
     *
     * @param string $correlationId Correlation id of the request being awaited
     * @param string $awaitedPhase Phase whose arrival answers it; empty when the ready relay does
     */
    private function armProtectedModeTest(string $correlationId, string $awaitedPhase): void
    {
        $this->protectedModeTestCorrelationId = $correlationId;
        $this->protectedModeTestAttemptId = $this->activeCommand?->commandAttemptId;
        $this->protectedModeTestSince = microtime(true);
        $this->protectedModeTestAwaitedPhase = $awaitedPhase;
    }

    /**
     * Whether the freeze row names this very agent as its initiator.
     *
     * @param ProtectedModeRuntime $freeze This node's freeze row
     * @return bool True when this agent is the recorded initiator
     */
    private function isProtectedModeTestInitiator(ProtectedModeRuntime $freeze): bool
    {
        if ($freeze->initiatorAgentType !== $this->getType()) {
            return false;
        }

        $index = $this->getIndex();

        return $index === null
            ? $freeze->initiatorAgentIndex === null
            : $freeze->initiatorAgentIndex === (int)$index;
    }

    /**
     * Replies success with the phase the drive reached, and disarms the wait.
     *
     * The phase is passed in rather than read here: each caller knows what its own completion
     * signal means, and for enter that meaning is more reliable than the local row.
     *
     * @param string $phase Phase to report as the outcome of the drive
     */
    private function answerProtectedModeTest(string $phase): void
    {
        $correlationId = $this->protectedModeTestCorrelationId;
        $attemptId = $this->protectedModeTestAttemptId;
        if ($correlationId === null) {
            return;
        }

        $this->clearProtectedModeTest();

        $this->replyToCommand(CommandReplyDTO::ok($correlationId, [
            ProtectedModeCommandConstants::FIELD_PHASE => $phase,
        ])->forAttempt($attemptId));
    }

    /**
     * Replies a refusal carrying its reason, so the caller never has to read a timeout.
     *
     * @param string $correlationId Correlation id of the request being refused
     * @param string $reason Human-readable reason
     * @param ?string $attemptId Master-issued parking identity for this continuation
     */
    private function refuseProtectedModeTest(string $correlationId, string $reason, ?string $attemptId = null): void
    {
        $this->replyToCommand(CommandReplyDTO::error($correlationId, $reason)->forAttempt($attemptId));
    }

    /**
     * Disarms the wait state.
     */
    private function clearProtectedModeTest(): void
    {
        $this->protectedModeTestCorrelationId = null;
        $this->protectedModeTestAttemptId = null;
        $this->protectedModeTestSince = 0.0;
        $this->protectedModeTestAwaitedPhase = '';
        $this->protectedModeTestRelease = null;
    }

    /**
     * @return ?ProtectedModeRuntime This worker's freeze row, or null when the mode is unmounted
     */
    private function protectedModeTestRow(): ?ProtectedModeRuntime
    {
        return Hilos::$rt?->hilosProtectedModeRuntime;
    }
}
