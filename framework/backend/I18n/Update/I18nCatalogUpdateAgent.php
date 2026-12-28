<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Hilos\AbstractHilosAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\HilosException;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\TimeHelper;
use Throwable;

/**
 * Runs the updates of languages and countries from outside sources, one attempt at a time.
 *
 * An attempt advances by at most one step per tick, inside this agent and without a child
 * process. The attempt and the next due moment live in this instance alone and go with its
 * process: a fresh instance is free and has no due moment.
 *
 * The public methods below are called from inside this agent; another process holds no instance to call.
 */
final class I18nCatalogUpdateAgent extends AbstractHilosAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_I18N_CATALOG_UPDATE;

    /** The test-only command that brings this agent's due moment to now. */
    public const array AGENT_COMMANDS = [CliCommands::I18N_TEST_CATALOG_DUE];

    /**
     * Random bytes behind the id of one attempt, 32 hex digits.
     *
     * Drawn from the tolerant source: the id matches an answer to its attempt and grants nothing, so
     * nobody has to be kept from guessing it. It is random because a clock can be set back and a
     * counter starts over with the process, and either could hand out an id already used.
     */
    private const int RUN_ID_BYTES = 16;

    /** Attempt under way, or null when the agent is free; it is the whole of the busy sign. */
    private ?CatalogUpdateRun $run = null;

    /** Work of the attempt under way, taken and let go together with it. */
    private ?CatalogUpdateWork $work = null;

    /** Moment the next scheduled update is due, epoch milliseconds, or null until one is set. */
    private ?int $nextDueAt = null;

    /**
     * Takes one attempt under way without running any of it: the first step belongs to the next tick.
     *
     * A request made while an attempt is under way is refused and leaves no trace: it is not queued,
     * and the work it brought is neither stepped nor closed.
     *
     * SCAFFOLD: no production caller yet — the update commands (HIL-2963) and the schedule (HIL-2967) start through it.
     *
     * @param CatalogUpdateRequest $request What the attempt is asked to cover
     * @param CatalogUpdateWork $work Work of this attempt alone, not started yet
     * @return ?CatalogUpdateRun Accepted attempt under its new id, or null when the agent is busy
     */
    public function startUpdate(CatalogUpdateRequest $request, CatalogUpdateWork $work): ?CatalogUpdateRun
    {
        if ($this->run !== null) {
            return null;
        }

        $run = new CatalogUpdateRun(RandomHelper::hex(self::RUN_ID_BYTES), $request);
        $this->run = $run;
        $this->work = $work;
        $this->logAgentInfo("Catalog update {$run->runId} accepted, trigger {$request->trigger->value}");

        return $run;
    }

    /**
     * SCAFFOLD: no production caller yet — the update commands (HIL-2963) and the schedule (HIL-2967) read it.
     *
     * @return ?CatalogUpdateRun Attempt under way, or null when the agent is free
     */
    public function activeRun(): ?CatalogUpdateRun
    {
        return $this->run;
    }

    /**
     * SCAFFOLD: no production caller yet — the schedule (HIL-2967) reads it.
     *
     * @return ?int Moment the next scheduled update is due, epoch milliseconds, or null until one is set
     */
    public function nextDueAt(): ?int
    {
        return $this->nextDueAt;
    }

    /**
     * Sets the due moment, whether or not an attempt is under way; reaching the moment starts nothing here.
     *
     * SCAFFOLD: no production caller yet — the schedule (HIL-2967) moves it.
     *
     * @param int $nextDueAt Moment the next scheduled update is due, epoch milliseconds
     */
    public function moveNextDueAt(int $nextDueAt): void
    {
        $this->nextDueAt = $nextDueAt;
    }

    /**
     * Answers the test-only command that brings this agent's due moment to now.
     *
     * A missing or future moment moves to now. One that has already arrived stays, so a later
     * call does not postpone it. The attempt under way is left as it is.
     *
     * @param CommandRequestDTO $data Command request and its arguments
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused)
     * @throws InvalidArgumentException When the reply cannot be named
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if ($data->command !== CliCommands::I18N_TEST_CATALOG_DUE) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));

            return;
        }

        if ($data->payload !== []) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                CliCommands::I18N_TEST_CATALOG_DUE . ' takes no arguments',
            ));

            return;
        }

        $previousDueAt = $this->nextDueAt();
        $nowMs = TimeHelper::nowMs();
        if ($previousDueAt === null || $previousDueAt > $nowMs) {
            $this->moveNextDueAt($nowMs);
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_PREVIOUS_DUE_AT => $previousDueAt,
            I18nTestCommandConstants::FIELD_NEXT_DUE_AT => $this->nextDueAt(),
        ]));
    }

    /**
     * Gives the attempt under way one step, and ends the attempt when the step was its last.
     *
     * An attempt whose step broke is ended before the failure travels on: the worker keeps the agent
     * after a failed tick, and the next request has to find it free.
     *
     * @throws HilosException When the step breaks or the finished work cannot be released
     */
    public function onTick(): void
    {
        $run = $this->run;
        if ($run === null || $this->work === null) {
            return;
        }

        try {
            $step = $this->work->advance($run);
        } catch (Throwable $failure) {
            $this->finish($run, CatalogUpdateStep::Failed, $failure);

            throw $failure;
        }

        if ($step !== CatalogUpdateStep::Pending) {
            $this->finish($run, $step);
        }
    }

    /**
     * Ends the attempt under way where it stands; a stop with none under way does nothing.
     *
     * @throws HilosException When the stopped work cannot be released
     */
    public function onStop(): void
    {
        if ($this->run !== null) {
            $this->finish($this->run, null);
        }
    }

    /**
     * The one way out of an attempt, whatever ended it: closes the work, frees the agent, writes the outcome.
     *
     * An attempt that is no longer the one under way has been through here already, so nothing is touched.
     * The outcome is written after the release, because a last step that succeeded is no success when the
     * work then fails to close. The journal names a failure by its class and place and leaves its message
     * out: the message may quote what a source answered.
     *
     * @param CatalogUpdateRun $run Attempt to end, taken before the step that ended it
     * @param ?CatalogUpdateStep $lastStep What the last step answered, Failed for a broken one, or null for a stop
     * @param ?Throwable $stepFailure What broke the last step; the caller passes it on
     * @throws HilosException When the work cannot be released and no step failure stands before that one
     */
    private function finish(CatalogUpdateRun $run, ?CatalogUpdateStep $lastStep, ?Throwable $stepFailure = null): void
    {
        if ($this->run !== $run) {
            return;
        }

        $closeFailure = null;
        try {
            $this->work?->close();
        } catch (Throwable $failure) {
            $closeFailure = $failure;
        } finally {
            $this->run = null;
            $this->work = null;
        }

        if ($lastStep === null) {
            $this->logAgentWarning("Catalog update {$run->runId} stopped before its end");
        } elseif ($stepFailure !== null) {
            $this->logAgentError("Catalog update {$run->runId} failed: its step broke with " . self::origin($stepFailure));
        } elseif ($lastStep === CatalogUpdateStep::Failed) {
            $this->logAgentError("Catalog update {$run->runId} failed");
        } elseif ($closeFailure === null) {
            $this->logAgentInfo("Catalog update {$run->runId} succeeded");
        }

        if ($closeFailure === null) {
            return;
        }

        $this->logAgentError("Catalog update {$run->runId} did not release its work: " . self::origin($closeFailure));
        if ($stepFailure === null) {
            throw $closeFailure;
        }
    }

    /**
     * @param Throwable $failure Failure to name
     * @return string Its class and the place it was raised, without its message
     */
    private static function origin(Throwable $failure): string
    {
        return sprintf('%s at %s:%d', $failure::class, $failure->getFile(), $failure->getLine());
    }
}
