<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Hilos;

use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\Agent\BackupJournalSnapshotOutcome;
use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;
use Hilos\Backup\Agent\DTO\ChangeLogArchiverPrepareBackupSignalData;
use Hilos\Backup\BackupCreator;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronRuleOrigin;
use Hilos\Core\Daemon\Cron\Exception\CronRuleNameException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\Archive\ChangeLogArchiveBusy;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchForget;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchRows;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\ChangeLog\Archive\DTO\ChangeLogArchiverReturnMonthSignalData;
use Hilos\Database\ChangeLog\Archive\DTO\ChangeLogArchiverSendBackMonthSignalData;
use Hilos\Database\ChangeLog\ChangeLogForgetCommandData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\CollectionNotFoundException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\WiringRefusal;
use Throwable;

/** Cluster owner of the Change Log archive and of its nightly transfer rule. */
abstract class AbstractHilosChangeLogArchiverAgent extends AbstractHilosAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG_ARCHIVER;

    /**
     * Test-only commands answered by the archive owner.
     *
     * The `test:` prefix marks the command test-only for {@see TestOnlyCommandRegistry}, so the
     * command socket refuses it on production-like environments before it reaches this agent.
     *
     * @var array<int|string, string>
     */
    public const array AGENT_COMMANDS = [
        CliCommands::CHANGE_LOG_TEST_BATCHES,
        CliCommands::CHANGE_LOG_TEST_FORGET => ChangeLogForgetCommandData::class,
    ];

    public const array OWNS_DB = [
        HilosDbContext::changeLogBatches => [TruthSourceOperation::Add, TruthSourceOperation::Update, TruthSourceOperation::Remove],
    ];

    /**
     * Requests to settle the archive for a full backup, accept an archived month for return,
     * or to send a returned month back.
     * The owner is one per cluster, so each name maps straight to its payload.
     */
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP => ChangeLogArchiverPrepareBackupSignalData::class,
        HilosSignalConstants::CHANGE_LOG_ARCHIVER_RETURN_MONTH => ChangeLogArchiverReturnMonthSignalData::class,
        HilosSignalConstants::CHANGE_LOG_ARCHIVER_SEND_BACK_MONTH => ChangeLogArchiverSendBackMonthSignalData::class,
    ];

    /** Watchdog label of the fresh batch read that decides the answer to a backup. */
    private const string PREPARE_BACKUP_READ = 'archive change log: read moving batches for a backup';

    /**
     * Intervals between two requests of a waiting backup that must be left before its deadline for the owner to stay silent.
     *
     * With fewer left, an owner silent now may next be asked too close to the deadline, or past it, for `stuck` to
     * arrive before the backup's timeout, so a month still moving is named while about one interval is still left.
     */
    private const int REASKS_LEFT_TO_STAY_SILENT = 2;

    private const int RETURN_RETRY_SECONDS = 60;

    /**
     * The first pass belongs to this agent instance. No other worker reads the flag.
     * The persisted batch state supplies the recovery facts on every new start.
     */
    private bool $resumePending = false;

    private ?CronRule $transferRule = null;

    private bool $nightlyPassOpen = false;

    /** @var array<string, true> Months attempted without a transfer during this owner's current nightly pass */
    private array $unmovedMonths = [];

    /** Next persisted return to attempt, when a month is known. */
    private ?string $returnDue = null;

    /** Monotonic time for the next attempt or list read. A new return has no deadline until its first tick yields to dispatch. */
    private ?float $returnRetryAt = null;

    /**
     * Schedules startup recovery and registers the nightly transfer rule.
     *
     * @throws CronRuleNameException When the nightly rule name does not match framework origin
     */
    public function onStart(): void
    {
        $this->resumePending = true;
        $this->nightlyPassOpen = false;
        $this->returnDue = null;
        $this->returnRetryAt = null;
        $this->transferRule = new CronRule(
            ChangeLogNightlyTransfer::RULE_NAME,
            ChangeLogNightlyTransfer::SCHEDULE,
            CronRuleOrigin::FRAMEWORK,
        );
    }

    /**
     * Gives a newly accepted return a dispatch pass before startup recovery, return work or a nightly step.
     *
     * @throws EnvException When the cron rule cannot read the project time zone
     * @throws DbCollectionNotReadableException When this worker cannot read a required collection for the nightly pass
     */
    public function onTick(): void
    {
        $this->transferRule?->preserveScheduleFromNow();
        if ($this->returnDue !== null && $this->returnRetryAt === null) {
            $this->returnRetryAt = $this->returnCheckTime();

            return;
        }

        if ($this->resumePending) {
            $this->resumePending = false;
            $this->resumeAfterStart();
        }

        if ($this->returnRetryAt !== null && $this->returnCheckTime() >= $this->returnRetryAt) {
            $this->runScheduledReturn();
        }

        if ($this->transferRule?->shouldRun() === true && !$this->nightlyPassOpen) {
            $this->nightlyPassOpen = true;
            $this->unmovedMonths = [];
            $this->resumeNightlyTransfers();
            return;
        }

        if ($this->nightlyPassOpen) {
            $this->transferNextNightlyMonth();
        }
    }

    /**
     * Answers requests to prepare a full backup, return a month, or send a returned month back.
     *
     * @param AgentSignalData $data Wrapped agent-signal payload
     * @param string $sender Sender in full, unused
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the signal name is not one this agent declares
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws InvalidArgumentException When the answer cannot be named
     * @throws InvalidFormatException When the answer cannot be built from the month the read found
     * @throws HilosException When a batch read or write is refused for missing wiring
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::CHANGE_LOG_ARCHIVER_PREPARE_BACKUP:
                $prepare = $data->data;
                if (!$prepare instanceof ChangeLogArchiverPrepareBackupSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ChangeLogArchiverPrepareBackupSignalData::class, $prepare);
                }

                $this->prepareBackup($prepare);

                return;

            case HilosSignalConstants::CHANGE_LOG_ARCHIVER_RETURN_MONTH:
                $ask = $data->data;
                if (!$ask instanceof ChangeLogArchiverReturnMonthSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ChangeLogArchiverReturnMonthSignalData::class, $ask);
                }

                $this->answerReturnRequest($ask);

                return;

            case HilosSignalConstants::CHANGE_LOG_ARCHIVER_SEND_BACK_MONTH:
                $ask = $data->data;
                if (!$ask instanceof ChangeLogArchiverSendBackMonthSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ChangeLogArchiverSendBackMonthSignalData::class, $ask);
                }

                $this->answerSendBackRequest($ask);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Answers test requests to list batches or forget one past journal month.
     *
     * A wiring refusal propagates. Other Hilos failures become error replies.
     *
     * @param CommandRequestDTO $data Command request routed to this agent
     * @param string $source Command source, unused
     * @param string $name Signal name, unused
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     * @throws AgentException When an unexpected failure stops the command
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        try {
            switch ($data->command) {
                case CliCommands::CHANGE_LOG_TEST_BATCHES:
                    $batches = Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO())[TableConstants::RESULT_KEY_ROWS];
                    $payload = ChangeLogBatchReport::payload($batches, $this->liveMonths());
                    break;
                case CliCommands::CHANGE_LOG_TEST_FORGET:
                    $request = $data->parsedPayload;
                    if (!$request instanceof ChangeLogForgetCommandData) {
                        throw new InvalidFormatException('Change log forget did not receive a month request');
                    }
                    $month = ChangeLogMonth::fromString($request->month);
                    $payload = [ChangeLogForgetCommandData::month => $month->toString(), ...$this->forgetMonth($month)];
                    break;
                default:
                    $payload = null;
                    break;
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (HilosException $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        } catch (Throwable $failure) {
            throw new AgentException('Cannot complete the change log archive command', previous: $failure);
        }

        $this->replyToCommand($payload === null
            ? CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}")
            : CommandReplyDTO::ok($data->correlationId, $payload));
    }

    /** @return list<CronRule> The archive owner's nightly transfer rule after startup */
    protected function cronRules(): array
    {
        return $this->transferRule === null ? [] : [$this->transferRule];
    }

    /**
     * @return ?int Current retention in months, or null without a settings accessor
     * @throws SettingException When the retention setting cannot be read as an integer
     * @throws DatabaseException When the persisted retention setting cannot be read
     */
    protected function retentionMonths(): ?int
    {
        $setting = Hilos::$setting;
        return $setting === null ? null : $setting[ChangeLogRetention::SETTING_KEY]->int();
    }

    /**
     * @param int $retentionMonths Current retention in months
     * @param array<string, true> $unmovedMonths Months already attempted in this pass
     * @return ?ChangeLogMonth Oldest eligible operation month, or null when none remain
     * @throws InvalidArgumentException When the retention is negative
     * @throws InvalidFormatException When a journal month or boundary has no YYYY-MM key
     * @throws DatabaseException When the journal or batch facts cannot be read
     * @throws CollectionNotFoundException When change log batches are not mounted
     * @throws DbCollectionNotReadableException When this process cannot read change log batches
     */
    protected function firstDueMonth(int $retentionMonths, array $unmovedMonths): ?ChangeLogMonth
    {
        return ChangeLogNightlyTransfer::firstDueMonth($retentionMonths, TimeHelper::nowMs(), $unmovedMonths);
    }

    /**
     * Applies nightly month membership to every occupied past month in the live journal.
     *
     * @return list<string> Occupied UTC months before the current month, oldest first
     * @throws AgentException When the watchdog declaration fails
     * @throws InvalidFormatException When a journal moment or boundary has no YYYY-MM key
     * @throws DatabaseException When the journal or batch facts cannot be read
     * @throws CollectionNotFoundException When change log batches are not mounted
     * @throws DbCollectionNotReadableException When this process cannot read change log batches
     */
    protected function liveMonths(): array
    {
        return $this->longOperation(
            'archive change log: list live months',
            ChangeLogBatchTransfer::PORTION_SECONDS,
            static fn (): array => ChangeLogBatchRows::forJournal()->operationMonthsBefore(
                ChangeLogMonth::current(TimeHelper::nowMs()),
                array_keys(Hilos::$db->changeLogBatches->openReceiptMonths()),
            ),
        );
    }

    /**
     * @param string $month Past UTC month in YYYY-MM form
     * @return ChangeLogBatch|ChangeLogArchiveBusy|null Archived batch, the held archive boundary (try later), or null when the month has no rows
     * @throws HilosException When the month, authorization, persistence, file handling, or the archive boundary fails
     * @throws Throwable Whatever the transfer raises while executing a portion
     */
    protected function transferMonth(string $month): ChangeLogBatch|ChangeLogArchiveBusy|null
    {
        return (new ChangeLogBatchTransfer($this->longOperation(...)))->transfer(ChangeLogMonth::fromString($month));
    }

    /**
     * @param ChangeLogMonth $month UTC month to forget
     * @return array{entries: int, files: int, batch: bool} Cleanup counts
     * @throws InvalidFormatException When the current month cannot be represented
     * @throws ValidationException When forgetting is disabled, the month is not in the past, or another process holds the archive boundary
     * @throws HilosException When authorization, persistence, file handling or the archive boundary fails
     * @throws Throwable Any other failure while executing a forget portion
     */
    protected function forgetMonth(ChangeLogMonth $month): array
    {
        return (new ChangeLogBatchForget($this->longOperation(...)))->forget($month);
    }

    /**
     * @param string $month UTC archive month in YYYY-MM form
     * @return ChangeLogBatch|ChangeLogArchiveBusy Returned batch with night protection, or the held archive boundary (try later)
     * @throws InvalidFormatException When the month key cannot be parsed
     * @throws ValidationException When the month cannot be returned
     * @throws HilosException When authorization, persistence, archive configuration, or the archive boundary fails
     * @throws Throwable Any other failure while executing a return portion
     */
    protected function returnMonth(string $month): ChangeLogBatch|ChangeLogArchiveBusy
    {
        return (new ChangeLogBatchReturn($this->longOperation(...)))->returnMonth(
            ChangeLogMonth::fromString($month),
            fn (HilosException $failure) => $this->logAgentError($failure->getMessage()),
        );
    }

    /**
     * @param string $month Returned UTC month in YYYY-MM form
     * @return ChangeLogBatch|ChangeLogArchiveBusy Returned batch with night protection lifted, or the held archive boundary (try later)
     * @throws InvalidFormatException When the month key cannot be parsed
     * @throws ValidationException When the month is not returned
     * @throws HilosException When authorization, persistence, or the archive boundary fails
     * @throws Throwable Any other failure during the write
     */
    protected function sendMonthBack(string $month): ChangeLogBatch|ChangeLogArchiveBusy
    {
        return (new ChangeLogBatchReturn())->sendBack(ChangeLogMonth::fromString($month));
    }

    /** @return float Unix seconds the time left before a backup attempt's deadline is counted from */
    protected function deadlineCheckTime(): float
    {
        return microtime(true);
    }

    /** @return float Monotonic seconds for scheduling a return attempt */
    protected function returnCheckTime(): float
    {
        return $this->longOperationTime();
    }

    /**
     * Records acceptance and queues the answer before scheduling a return past the next dispatch.
     *
     * @param ChangeLogArchiverReturnMonthSignalData $ask Requested month and page answer address
     * @throws InvalidArgumentException When the answer cannot be queued
     * @throws HilosException When a required batch read or write is refused for missing wiring
     */
    private function answerReturnRequest(ChangeLogArchiverReturnMonthSignalData $ask): void
    {
        $month = $ask->month->toString();
        $refusal = null;
        try {
            $accepted = (new ChangeLogBatchReturn($this->longOperation(...)))->request($ask->month);
            if ($accepted === ChangeLogArchiveBusy::BoundaryHeld) {
                $refusal = ActionRefusal::said("The archive is being backed up: return month {$month} when the backup is done");
            } else {
                $this->returnDue = $month;
                $this->returnRetryAt = null;
            }
        } catch (WiringRefusal $failure) {
            throw $failure;
        } catch (ValidationException $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $this->logAgentError("Cannot accept change log return for {$month}: {$failure->getMessage()}");
            if ($this->returnDue === null) {
                $this->returnRetryAt ??= $this->returnCheckTime() + self::RETURN_RETRY_SECONDS;
            }
            $refusal = ActionRefusal::said("Month {$month} could not start returning to the database: try again");
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * Lifts night protection in one write and answers the request.
     *
     * @param ChangeLogArchiverSendBackMonthSignalData $ask Requested month and page answer address
     * @throws InvalidArgumentException When the answer cannot be queued
     * @throws HilosException When a required batch read or write is refused for missing wiring
     */
    private function answerSendBackRequest(ChangeLogArchiverSendBackMonthSignalData $ask): void
    {
        $month = $ask->month->toString();
        $refusal = null;
        try {
            if ($this->sendMonthBack($month) === ChangeLogArchiveBusy::BoundaryHeld) {
                $refusal = ActionRefusal::said("The archive is being backed up: send month {$month} back when the backup is done");
            }
        } catch (WiringRefusal $failure) {
            throw $failure;
        } catch (ValidationException $failure) {
            $refusal = ActionRefusal::fromThrowable($failure);
        } catch (Throwable $failure) {
            $this->logAgentError("Cannot send change log month {$month} back: {$failure->getMessage()}");
            $refusal = ActionRefusal::said("Month {$month} could not be sent back: try again");
        }

        $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
    }

    /**
     * Continues one request, then reconciles the schedule with persisted returning months.
     *
     * @throws DbCollectionNotReadableException When this worker cannot read change log batches
     */
    private function runScheduledReturn(): void
    {
        $month = $this->returnDue;
        if ($month !== null) {
            $reported = false;
            try {
                $result = (new ChangeLogBatchReturn($this->longOperation(...)))->continueRequestedMonth(
                    ChangeLogMonth::fromString($month),
                    function (HilosException $failure) use (&$reported): void {
                        $reported = true;
                        $this->logAgentError($failure->getMessage());
                    },
                );
                if ($result === ChangeLogArchiveBusy::BoundaryHeld) {
                    $this->logAgentError("Cannot continue change log return for {$month}: the archive boundary is held");
                }
            } catch (WiringRefusal $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                if (!$reported || !$failure instanceof ValidationException) {
                    $this->logAgentError("Cannot continue change log return for {$month}: {$failure->getMessage()}");
                }
            }
        }

        $this->scheduleRemainingReturns($month);
    }

    /**
     * Read persisted work after startup or an attempt. Give every later month a turn
     * before waiting to retry the months still returning.
     *
     * @param ?string $attemptedMonth Month just attempted, or null when discovering unfinished work
     * @throws DbCollectionNotReadableException When this worker cannot read change log batches
     */
    private function scheduleRemainingReturns(?string $attemptedMonth): void
    {
        try {
            $months = $this->longOperation(
                'return change log: list unfinished months',
                ChangeLogBatchTransfer::PORTION_SECONDS,
                static fn (): array => Hilos::$db->changeLogBatches->interruptedReturnMonths(),
            );
        } catch (WiringRefusal $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            $this->logAgentError('Cannot list unfinished change log returns: ' . $failure->getMessage());
            $this->returnRetryAt = $this->returnCheckTime() + self::RETURN_RETRY_SECONDS;
            return;
        }

        $this->returnDue = $months[0] ?? null;
        $this->returnRetryAt = null;
        if ($this->returnDue === null) {
            return;
        }

        if ($attemptedMonth !== null) {
            foreach ($months as $month) {
                if ($month > $attemptedMonth) {
                    $this->returnDue = $month;
                    $this->returnRetryAt = $this->returnCheckTime();
                    return;
                }
            }
        }

        $this->returnRetryAt = $this->returnCheckTime() + self::RETURN_RETRY_SECONDS;
    }

    /**
     * Resumes interrupted transfers and returns in the original startup order.
     *
     * @throws DbCollectionNotReadableException When this worker cannot read change log batches
     */
    private function resumeAfterStart(): void
    {
        try {
            $this->resumeInterruptedTransfers();
        } catch (Throwable $failure) {
            $this->logAgentError('Cannot resume interrupted change log archives: ' . $failure->getMessage());
        }

        try {
            (new ChangeLogBatchReturn($this->longOperation(...)))->resumeInterrupted(
                fn (HilosException $failure) => $this->logAgentError($failure->getMessage()),
            );
        } catch (Throwable $failure) {
            $this->logAgentError('Cannot resume interrupted change log returns: ' . $failure->getMessage());
        }

        $this->scheduleRemainingReturns(null);
    }

    /**
     * Finishes interrupted transfers at startup, reporting file failures under the owner.
     *
     * @throws HilosException When the transfer or its recovery facts cannot be read or written
     * @throws Throwable Any other failure while executing a transfer portion
     */
    private function resumeInterruptedTransfers(): void
    {
        (new ChangeLogBatchTransfer($this->longOperation(...)))->resumeInterrupted(
            fn (FileReadException $failure) => $this->logAgentError($failure->getMessage()),
        );
    }

    /**
     * Attempts interrupted transfers before selecting any new month.
     *
     * @throws DbCollectionNotReadableException When this worker cannot read the batch collection
     */
    private function resumeNightlyTransfers(): void
    {
        try {
            (new ChangeLogBatchTransfer($this->longOperation(...)))->resumeInterrupted(
                onBatchFailure: function (string $month, Throwable $failure): void {
                    $this->unmovedMonths[$month] = true;
                    $this->logAgentError("Cannot resume nightly change log archive for {$month}: {$failure->getMessage()}");
                },
            );
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->logAgentError('Cannot resume interrupted change log archives for the nightly pass: ' . $failure->getMessage());
        }
    }

    /**
     * Rereads retention and attempts the oldest eligible month this pass has yet to move.
     *
     * @throws DbCollectionNotReadableException When this worker cannot read a collection needed for selection or transfer
     */
    private function transferNextNightlyMonth(): void
    {
        try {
            $retention = $this->retentionMonths();
            if ($retention === null || $retention === ChangeLogRetention::FOREVER) {
                $this->nightlyPassOpen = false;
                return;
            }

            $month = $this->longOperation(
                'archive change log: list due months',
                ChangeLogBatchTransfer::PORTION_SECONDS,
                fn (): ?ChangeLogMonth => $this->firstDueMonth($retention, $this->unmovedMonths),
            );
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->nightlyPassOpen = false;
            $this->logAgentError('Cannot list months due for nightly change log transfer: ' . $failure->getMessage());
            return;
        }

        if ($month === null) {
            $this->nightlyPassOpen = false;
            return;
        }
        $this->transferNightlyMonth($month->toString());
    }

    /**
     * Moves one month of the nightly pass, or ends the pass when the archive boundary is held.
     *
     * A held boundary is not a failure of the month: the month is neither logged as failed nor counted
     * as attempted. The pass closes and the next nightly pass tries the month again. There is one
     * boundary for every month, so the rest of this night waits for the next one too: retention is
     * counted in months, and an open pass would ask the database again on every tick.
     *
     * @param string $month Oldest eligible UTC month in YYYY-MM form
     * @throws DbCollectionNotReadableException When this worker cannot read a collection needed for the transfer
     */
    private function transferNightlyMonth(string $month): void
    {
        try {
            $batch = $this->transferMonth($month);
            if ($batch === ChangeLogArchiveBusy::BoundaryHeld) {
                $this->nightlyPassOpen = false;
                $this->logAgentWarning("Change log month {$month} waits for the archive boundary, retried by the next nightly pass");
                return;
            }
            if ($batch !== null) {
                $this->logAgentInfo("Change log month {$month} moved to the archive: {$batch->entries} entries");
                return;
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->logAgentError("Nightly change log transfer of {$month} failed: {$failure->getMessage()}");
        }
        $this->unmovedMonths[$month] = true;
    }

    /**
     * Runs the ordinary recovery of both kinds, then answers the attempt by a fresh read of the batches.
     *
     * A return accepted in this message batch is already known to be moving. The backup can wait
     * or be told it is stuck on that month without starting recovery before the acceptance goes out.
     *
     * `ready` when no batch is left moving to the archive or back. `stuck` for a month this recovery
     * established it cannot finish and the fresh read still finds moving - a transfer whose file
     * cannot be read - and with the earliest such month when there are several. A month left moving
     * for any other reason - a boundary another process holds, a return the return machine retries
     * later, a database that failed for now - gets no answer while the attempt can still wait: the
     * backup asks again at its pace, so a month that settles meanwhile lets the copy go on. Such a
     * cause can last, though: a return has no final outcome of its own (one whose file cannot be read
     * is refused back to `archived`, which is whole), yet its retry can fail the same way on every
     * pass. So once the attempt is too close to its deadline to ask again, the earliest month still
     * moving is answered `stuck` ({@see self::monthStuckAtDeadline()}), and the copy fails naming it.
     * When the fresh read fails the owner logs it and does not answer: a guess either way would be a
     * lie. Nothing is kept between two requests.
     *
     * @param ChangeLogArchiverPrepareBackupSignalData $request Attempt to answer
     * @throws InvalidArgumentException When the answer cannot be named
     * @throws InvalidFormatException When the answer cannot be built from the month the read found
     * @throws HilosException When the fresh batch read is refused for missing wiring
     */
    private function prepareBackup(ChangeLogArchiverPrepareBackupSignalData $request): void
    {
        if ($this->returnDue !== null && $this->returnRetryAt === null) {
            $month = $this->monthStuckAtDeadline($request->backupId, [$this->returnDue]);
            if ($month !== null) {
                $this->answerBackupPreparation($request, $month);
            }

            return;
        }

        $this->transferRule?->preserveScheduleFromNow();
        $unreadable = [];
        try {
            (new ChangeLogBatchTransfer($this->longOperation(...)))->resumeInterrupted(
                function (FileReadException $failure, string $month) use (&$unreadable): void {
                    $this->logAgentError($failure->getMessage());
                    $unreadable[] = $month;
                },
            );
        } catch (Throwable $failure) {
            $this->logAgentError('Cannot resume interrupted change log archives for a backup: ' . $failure->getMessage());
        }

        try {
            (new ChangeLogBatchReturn($this->longOperation(...)))->resumeInterrupted(
                fn (HilosException $failure) => $this->logAgentError($failure->getMessage()),
            );
        } catch (Throwable $failure) {
            $this->logAgentError('Cannot resume interrupted change log returns for a backup: ' . $failure->getMessage());
        }

        try {
            $moving = $this->longOperation(
                self::PREPARE_BACKUP_READ,
                ChangeLogBatchTransfer::PORTION_SECONDS,
                static fn (): array => [
                    ...Hilos::$db->changeLogBatches->interruptedMonths(),
                    ...Hilos::$db->changeLogBatches->interruptedReturnMonths(),
                ],
            );
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (HilosException $failure) {
            $this->logAgentError("Cannot read change log batches for backup {$request->backupId}: {$failure->getMessage()}");

            return;
        }

        $stuck = array_values(array_intersect($unreadable, $moving));
        sort($stuck);
        $month = $stuck[0] ?? null;
        if ($month === null && $moving !== []) {
            sort($moving);
            $month = $this->monthStuckAtDeadline($request->backupId, $moving);
            if ($month === null) {
                return;
            }
        }

        $this->answerBackupPreparation($request, $month);
    }

    /**
     * @param ChangeLogArchiverPrepareBackupSignalData $request Attempt to answer
     * @param ?string $month Month still moving, or null when the archive is ready
     * @throws InvalidArgumentException When the answer cannot be named
     * @throws InvalidFormatException When the answer cannot be built from the month
     */
    private function answerBackupPreparation(ChangeLogArchiverPrepareBackupSignalData $request, ?string $month): void
    {
        $this->sendToAgent(HilosSignalConstants::BACKUP_AGENT_JOURNAL_SNAPSHOT_PREPARED, new BackupJournalSnapshotPreparedSignalData(
            $request->requestId,
            $request->backupId,
            $month === null ? BackupJournalSnapshotOutcome::Ready : BackupJournalSnapshotOutcome::Stuck,
            $month,
        ));
    }

    /**
     * Names the month to answer `stuck` with once the attempt can no longer wait for the months still moving.
     *
     * The backup asks again every {@see BackupAgent::JOURNAL_SNAPSHOT_REASK_SECONDS} until its own
     * timeout, counted from the start its id carries ({@see BackupCreator::attemptDeadlineFromId()}).
     * When fewer than {@see self::REASKS_LEFT_TO_STAY_SILENT} such intervals are left, an owner silent
     * now may next be asked too close to the deadline, or past it, for `stuck` to arrive before the
     * backup's timeout. So the earliest month still moving is answered while about one interval is
     * still left. Otherwise the owner stays silent and logs the months as a warning - a wait, not a
     * fault. A deadline that cannot be read leaves the owner silent too, with an error: the backup's
     * timeout still closes the attempt.
     *
     * @param string $backupId Id of the attempt, which dates it
     * @param non-empty-list<string> $moving Months still moving to or from the archive, earliest first
     * @return ?string Earliest month moving once the deadline is too close to stay silent, or null for no answer
     */
    private function monthStuckAtDeadline(string $backupId, array $moving): ?string
    {
        $months = implode(', ', $moving);
        try {
            $deadline = BackupCreator::attemptDeadlineFromId($backupId);
        } catch (EnvException $failure) {
            $this->logAgentError("Cannot read the deadline of backup {$backupId}, no answer yet for {$months}: {$failure->getMessage()}");

            return null;
        }
        if ($deadline === null) {
            $this->logAgentError("Backup id {$backupId} dates no attempt, no answer yet for {$months}");

            return null;
        }
        if ($deadline - $this->deadlineCheckTime() >= self::REASKS_LEFT_TO_STAY_SILENT * BackupAgent::JOURNAL_SNAPSHOT_REASK_SECONDS) {
            $this->logAgentWarning("Change log months still moving for backup {$backupId}, no answer yet: {$months}");

            return null;
        }

        return $moving[0];
    }
}
