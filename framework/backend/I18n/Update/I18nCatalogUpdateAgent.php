<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

use Closure;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Hilos\AbstractHilosAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Exception\CatalogHistoryCommitUnknownException;
use Hilos\Database\Exception\Transaction\AnnouncementFailedException;
use Hilos\Database\Transaction\CatalogHistoryCommit;
use Hilos\Database\View\Item\I18nCatalogUpdate;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\TimeHelper;
use Random\RandomException;
use Throwable;

/**
 * Runs the updates of languages and countries from outside sources, one attempt at a time.
 *
 * An attempt advances by at most one step per tick, inside this agent and without a child
 * process. Work and the next due moment live in this instance. History survives it, and
 * the next instance closes any attempt the previous one left open before taking new work.
 *
 * The public methods below are called from inside this agent; another process holds no instance to call.
 */
final class I18nCatalogUpdateAgent extends AbstractHilosAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_I18N_CATALOG_UPDATE;

    public const array OWNS_DB = [
        HilosDbContext::i18nCatalogUpdates => TruthSourceOperation::ALL,
        HilosDbContext::i18nCatalogWrites => [TruthSourceOperation::Add],
    ];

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

    private const int HOLDER_ID_BYTES = 16;

    /** Attempt under way or waiting for its final history write. */
    private ?CatalogUpdateRun $run = null;

    /** Work to step and release, cleared as soon as its release begins. */
    private ?CatalogUpdateWork $work = null;

    private ?I18nCatalogUpdate $historyAttempt = null;
    private ?CatalogSourceVersions $sourceVersions = null;
    private bool $sourcesPending = false;

    /** Result reached by the work, subject to release and the final history write. */
    private ?CatalogUpdateOutcome $pendingOutcome = null;
    private ?Throwable $workFailure = null;
    private ?int $finishedAt = null;

    private bool $started = false;
    private ?string $holder = null;
    private bool $predecessorRead = false;
    private ?string $expectedHolder = null;
    private bool $claimed = false;
    private bool $recovered = false;
    private bool $writingHistory = false;

    /** An open row found at startup or committed while its request was being declined. */
    private ?I18nCatalogUpdate $recoveryAttempt = null;
    private ?int $recoveryFinishedAt = null;
    private ?string $recoveryRunId = null;

    /** Only this instance owns the unresolved physical commit and its continuation. */
    private ?CatalogHistoryCommit $pendingCommit = null;
    /** @var ?Closure(bool): void */
    private ?Closure $pendingDecision = null;
    private bool $settling = false;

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
     * @return ?CatalogUpdateRun Accepted attempt, or null while busy or recovering
     * @throws HilosException When the attempt cannot be opened in history
     * @throws Throwable When opening or announcing the attempt fails
     */
    public function startUpdate(CatalogUpdateRequest $request, CatalogUpdateWork $work): ?CatalogUpdateRun
    {
        if (!$this->recovered || $this->writingHistory || $this->pendingCommit !== null
            || $this->recoveryAttempt !== null || $this->run !== null) {
            return null;
        }
        $this->assertActor();
        if (!$this->ownsHistory()) {
            return null;
        }

        $run = new CatalogUpdateRun(RandomHelper::hex(self::RUN_ID_BYTES), $request);
        $startedAt = TimeHelper::nowMs();
        $attempt = null;
        try {
            $this->historyTransaction(
                fn () => Hilos::$db->i18nCatalogUpdates->actions->open($run, $startedAt, $this->holder),
                $attempt,
            );
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $this->holdCommit($failure->commit, function (bool $committed) use ($attempt, $run): void {
                if ($committed) {
                    $this->rememberRecovery($attempt, $run->runId);
                }
            });
            throw $failure->getPrevious() ?? $failure;
        } catch (AnnouncementFailedException $failure) {
            if ($attempt !== null) {
                $this->rememberRecovery($attempt, $run->runId);
            }
            throw $failure;
        }
        $this->historyAttempt = $attempt;
        $this->run = $run;
        $this->work = $work;
        $this->logAgentInfo("Catalog update {$run->runId} accepted, trigger {$request->trigger->value}");

        return $run;
    }

    /**
     * SCAFFOLD: no production caller yet — the update commands (HIL-2963) and the schedule (HIL-2967) read it.
     *
     * @return ?CatalogUpdateRun Current attempt, including while its result awaits storage, or null if no attempt is active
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
     * Starts one stint of ownership and closes the attempts left by the former holder.
     *
     * @throws HilosException When the claim or recovery cannot be completed in this hook
     * @throws RandomException When the holder id cannot be drawn
     */
    public function onStart(): void
    {
        if ($this->started) {
            return;
        }
        $this->assertActor();
        $this->holder = RandomHelper::secureHex(self::HOLDER_ID_BYTES);
        $this->started = true;
        $this->recoverHistory();
    }

    /**
     * Retries unfinished history writes before giving the active work another step.
     *
     * @throws HilosException When recovery, the step, release, or history writing fails
     */
    public function onTick(): void
    {
        if (!$this->started || $this->writingHistory || $this->settling) {
            return;
        }
        $this->assertActor();
        if ($this->pendingCommit !== null) {
            $this->resolvePendingCommit();
            return;
        }
        if (!$this->recovered) {
            if ($this->holder !== null) {
                $this->recoverHistory();
            }
            return;
        }
        $run = $this->run;
        if ($run === null && $this->recoveryAttempt === null) {
            return;
        }
        if (!$this->ownsHistory()) {
            $this->releaseRunAfterOwnershipLoss();
            return;
        }
        if ($this->recoveryAttempt !== null) {
            $this->finishRecovery();
            return;
        }
        if ($this->sourcesPending || $this->pendingOutcome !== null) {
            $this->storeHistory($run);
            return;
        }

        $work = $this->work;
        if ($work === null) {
            return;
        }
        $stepFailure = null;
        try {
            $step = $work->advance($run);
        } catch (Throwable $failure) {
            $step = CatalogUpdateStep::Failed;
            $stepFailure = $failure;
        }
        if ($this->run !== $run || $this->work !== $work) {
            if ($stepFailure !== null) {
                throw $stepFailure;
            }
            return;
        }

        $this->pendingOutcome = match ($step) {
            CatalogUpdateStep::Pending => null,
            CatalogUpdateStep::Succeeded => CatalogUpdateOutcome::Succeeded,
            CatalogUpdateStep::Failed => CatalogUpdateOutcome::Failed,
        };
        $this->workFailure = $stepFailure;
        try {
            $versions = $work->sourceVersions();
            if ($versions->cldr !== $this->sourceVersions?->cldr || $versions->flagIcons !== $this->sourceVersions?->flagIcons) {
                $this->sourceVersions = $versions;
                $this->sourcesPending = true;
            }
        } catch (Throwable $failure) {
            $this->pendingOutcome = CatalogUpdateOutcome::Failed;
            $this->workFailure ??= $failure;
        }
        $this->storeHistory($run);
    }

    /**
     * Interrupts ongoing work, or writes the result it already reached before stopping.
     *
     * @throws HilosException When the work cannot be released or history cannot be written
     */
    public function onStop(): void
    {
        if (!$this->started || $this->writingHistory || $this->settling) {
            return;
        }
        $run = $this->run;
        if ($run !== null) {
            $this->pendingOutcome ??= CatalogUpdateOutcome::Interrupted;
        }
        try {
            $this->assertActor();
            if (!$this->resolvePendingCommit() || !$this->claimed) {
                return;
            }
            if (!$this->ownsHistory()) {
                $this->releaseRunAfterOwnershipLoss();
                return;
            }
            if ($this->recoveryAttempt !== null) {
                $this->finishRecovery();
            }
            if ($run !== null && $this->run === $run) {
                $this->storeHistory($run);
            }
        } finally {
            // Terminal stop also releases work whose source or finish write is still pending.
            if ($run !== null && $this->run === $run && $this->work !== null) {
                $this->releaseWork($run, $this->work);
            }
        }
    }

    /** @throws WriteNotAllowedException When a history hook is called outside this agent's context */
    private function assertActor(): void
    {
        if (ExecutionContext::currentAgentId() !== $this->getId()) {
            throw new WriteNotAllowedException('Catalog update history requires its active agent.');
        }
    }

    /**
     * @return bool Whether the saved holder is still current
     * @throws HilosException When the primary tail cannot be read
     */
    private function ownsHistory(): bool
    {
        if ($this->holder === null) {
            return false;
        }
        if (Hilos::$db->i18nCatalogWrites->currentHolder() === $this->holder) {
            return true;
        }
        $this->holder = null;
        $this->recovered = false;

        return false;
    }

    /** @throws Throwable When the claim, scan, or a conditional close fails */
    private function recoverHistory(): void
    {
        if (!$this->claimed) {
            if (!$this->predecessorRead) {
                $this->expectedHolder = Hilos::$db->i18nCatalogWrites->currentHolder();
                $this->predecessorRead = true;
            }
            $this->persistHistory(
                fn () => Hilos::$db->i18nCatalogWrites->actions->claim($this->expectedHolder, $this->holder),
                function (bool $claimed): void {
                    $this->claimed = $claimed;
                    if (!$claimed) {
                        $this->holder = null;
                    }
                },
            );
        }
        if (!$this->ownsHistory()) {
            return;
        }
        if ($this->recoveryAttempt !== null) {
            $this->finishRecovery();
        }
        foreach (Hilos::$db->i18nCatalogUpdates->openAttempts() as $attempt) {
            $this->rememberRecovery($attempt, $attempt->runId);
            $this->finishRecovery();
        }
        $stillOpen = Hilos::$db->i18nCatalogUpdates->openAttempts();
        $this->recovered = $this->ownsHistory() && count($stillOpen) === 0;
    }

    /**
     * @param I18nCatalogUpdate $attempt Confirmed history row to finish
     * @param string $runId Original run identity that the recovery log must report
     */
    private function rememberRecovery(I18nCatalogUpdate $attempt, string $runId): void
    {
        $this->recoveryAttempt = $attempt;
        $this->recoveryFinishedAt = TimeHelper::nowMs();
        $this->recoveryRunId = $runId;
    }

    /** @throws Throwable When the recovery close or publication fails */
    private function finishRecovery(): void
    {
        $outcome = CatalogUpdateOutcome::Interrupted;
        $this->persistHistory(
            fn () => $this->recoveryAttempt->actions->finish($outcome, $outcome->exitCode(), $this->recoveryFinishedAt, $this->holder),
            function (bool $closed): void {
                $runId = $this->recoveryRunId;
                $this->recoveryAttempt = null;
                $this->recoveryFinishedAt = null;
                $this->recoveryRunId = null;
                if ($closed) {
                    $this->logAgentWarning("Catalog update {$runId} recovered after interruption");
                }
            },
        );
    }

    /**
     * @template T
     * @param Closure(): T $write History action whose result is provisional until the physical commit
     * @param ?T $result Callback result retained if the commit or its announcement fails
     * @throws HilosException When the write, commit, or announcement fails
     */
    private function historyTransaction(Closure $write, mixed &$result): void
    {
        $index = Database::getDatabase(DatabaseNames::PRIMARY)->connectionIndex;
        Database::assertCanWrite($index);
        $this->writingHistory = true;
        try {
            Database::withoutReconnectRetries(static function () use ($write, &$result): void {
                Database::transaction(DatabaseNames::PRIMARY, static function () use ($write, &$result): void {
                    $result = $write();
                });
            }, $index);
        } catch (HilosException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new DatabaseException('Catalog update history write failed.', previous: $failure);
        } finally {
            $this->writingHistory = false;
        }
    }

    /**
     * @template T
     * @param Closure(): T $write One history mutation
     * @param Closure(T): void $confirm Consumes its result once the transaction stands
     * @throws Throwable When the write, confirmation, or publication fails
     */
    private function persistHistory(Closure $write, Closure $confirm): void
    {
        $result = null;
        try {
            $this->historyTransaction($write, $result);
        } catch (CatalogHistoryCommitUnknownException $failure) {
            $this->holdCommit($failure->commit, static function (bool $committed) use ($confirm, $result): void {
                if ($committed) {
                    $confirm($result);
                }
            });
            throw $failure->getPrevious() ?? $failure;
        } catch (AnnouncementFailedException $failure) {
            if ($result !== null) {
                $confirm($result);
            }
            throw $failure;
        }
        $confirm($result);
    }

    /**
     * @param CatalogHistoryCommit $commit Original group from the physical writer
     * @param Closure(bool): void $decide Continuation for that group
     */
    private function holdCommit(CatalogHistoryCommit $commit, Closure $decide): void
    {
        $this->pendingCommit = $commit;
        $this->pendingDecision = $decide;
    }

    /**
     * @return bool Whether the agent may move past its pending physical commit
     * @throws Throwable When the outcome or its publication cannot be finished
     */
    private function resolvePendingCommit(): bool
    {
        if ($this->pendingCommit === null) {
            return true;
        }
        $this->settling = true;
        try {
            try {
                $committed = $this->pendingCommit->settle();
            } catch (HilosException $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                throw new DatabaseException('Catalog update history outcome could not be read.', previous: $failure);
            }
            if ($committed === null) {
                return false;
            }
            $decide = $this->pendingDecision;
            $this->pendingCommit = null;
            $this->pendingDecision = null;
            $decide($committed);

            return true;
        } finally {
            $this->settling = false;
        }
    }

    /**
     * Writes known releases before closing the work, then writes its final outcome.
     *
     * @param CatalogUpdateRun $run Active attempt that owns the pending writes
     * @throws Throwable When history writing, publication, or work fails
     */
    private function storeHistory(CatalogUpdateRun $run): void
    {
        if ($this->sourcesPending && $this->sourceVersions !== null) {
            $this->persistHistory(
                fn () => $this->historyAttempt->actions->recordSources($this->sourceVersions, $this->holder),
                function (bool $accepted) use ($run): void {
                    $this->sourcesPending = false;
                    if (!$accepted) {
                        $this->pendingOutcome ??= CatalogUpdateOutcome::Interrupted;
                        if ($this->work !== null) {
                            $this->releaseWork($run, $this->work);
                        }
                        $this->completeRun($run, $this->pendingOutcome, closed: false);
                    }
                },
            );
        }
        if ($this->pendingOutcome === null) {
            return;
        }
        if ($this->work !== null) {
            $this->releaseWork($run, $this->work);
        }
        if ($this->finishedAt === null) {
            return;
        }
        $outcome = $this->pendingOutcome;
        $this->persistHistory(
            fn () => $this->historyAttempt->actions->finish($outcome, $outcome->exitCode(), $this->finishedAt, $this->holder),
            fn (bool $closed) => $this->completeRun($run, $outcome, $closed),
        );
    }

    /** @throws Throwable When the work reached a failure before losing its holder */
    private function releaseRunAfterOwnershipLoss(): void
    {
        if ($this->run === null) {
            return;
        }
        $this->pendingOutcome ??= CatalogUpdateOutcome::Interrupted;
        if ($this->work !== null) {
            $this->releaseWork($this->run, $this->work);
        }
        $this->completeRun($this->run, $this->pendingOutcome, closed: false);
    }

    /**
     * @param CatalogUpdateRun $run Active attempt being released
     * @param CatalogUpdateOutcome $outcome The attempt's retained outcome
     * @param bool $closed Whether this writer finished the stored attempt
     * @throws Throwable When the work reached a failure
     */
    private function completeRun(CatalogUpdateRun $run, CatalogUpdateOutcome $outcome, bool $closed): void
    {
        $failure = $this->workFailure;
        try {
            if (!$closed) {
                $this->logAgentWarning("Catalog update {$run->runId} lost its open history");
            } elseif ($outcome === CatalogUpdateOutcome::Succeeded) {
                $this->logAgentInfo("Catalog update {$run->runId} succeeded");
            }
        } finally {
            $this->run = null;
            $this->historyAttempt = null;
            $this->sourceVersions = null;
            $this->sourcesPending = false;
            $this->pendingOutcome = null;
            $this->workFailure = null;
            $this->finishedAt = null;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Releases the work once and fixes the final outcome before the history write.
     *
     * @param CatalogUpdateRun $run Attempt being ended
     * @param CatalogUpdateWork $work Work being released, including at a terminal stop with unwritten releases
     */
    private function releaseWork(CatalogUpdateRun $run, CatalogUpdateWork $work): void
    {
        $this->work = null;
        $outcome = $this->pendingOutcome;
        $stepFailure = $this->workFailure;
        $closeFailure = null;
        try {
            $work->close();
        } catch (Throwable $failure) {
            if ($outcome === CatalogUpdateOutcome::Succeeded) {
                $this->pendingOutcome = CatalogUpdateOutcome::Failed;
            }
            $this->workFailure ??= $failure;
            $closeFailure = $failure;
        }
        $this->finishedAt = TimeHelper::nowMs();

        if ($outcome === CatalogUpdateOutcome::Interrupted) {
            $this->logAgentWarning("Catalog update {$run->runId} stopped before its end");
        } elseif ($stepFailure !== null) {
            $this->logAgentError("Catalog update {$run->runId} failed: its step broke with " . self::origin($stepFailure));
        } elseif ($outcome === CatalogUpdateOutcome::Failed) {
            $this->logAgentError("Catalog update {$run->runId} failed");
        }
        if ($closeFailure !== null) {
            $this->logAgentError("Catalog update {$run->runId} did not release its work: " . self::origin($closeFailure));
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
