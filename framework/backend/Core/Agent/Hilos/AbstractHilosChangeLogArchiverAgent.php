<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Hilos;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronRuleOrigin;
use Hilos\Core\Daemon\Cron\Exception\CronRuleNameException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchForget;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReport;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchRows;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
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
     * The first pass belongs to this agent instance. No other worker reads the flag.
     * The persisted batch state supplies the recovery facts on every new start.
     */
    private bool $resumePending = false;

    private ?CronRule $transferRule = null;

    private bool $nightlyPassOpen = false;

    /** @var array<string, true> Months attempted without a transfer during this owner's current nightly pass */
    private array $unmovedMonths = [];

    /**
     * Schedules startup recovery and registers the nightly transfer rule.
     *
     * @throws CronRuleNameException When the nightly rule name does not match framework origin
     */
    public function onStart(): void
    {
        $this->resumePending = true;
        $this->nightlyPassOpen = false;
        $this->transferRule = new CronRule(
            ChangeLogNightlyTransfer::RULE_NAME,
            ChangeLogNightlyTransfer::SCHEDULE,
            CronRuleOrigin::FRAMEWORK,
        );
    }

    /**
     * Finishes startup recovery, then runs one step of the nightly pass per tick.
     *
     * @throws EnvException When the cron rule cannot read the project time zone
     * @throws DbCollectionNotReadableException When this worker cannot read a required collection for the nightly pass
     */
    public function onTick(): void
    {
        if ($this->resumePending) {
            $this->resumePending = false;
            $this->resumeAfterStart();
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
     * @return ?ChangeLogBatch Archived batch, or null when the month has no rows
     * @throws HilosException When the month, authorization, persistence, or file handling fails
     * @throws Throwable Whatever the transfer raises while executing a portion
     */
    protected function transferMonth(string $month): ?ChangeLogBatch
    {
        return (new ChangeLogBatchTransfer($this->longOperation(...)))->transfer(ChangeLogMonth::fromString($month));
    }

    /**
     * @param ChangeLogMonth $month UTC month to forget
     * @return array{entries: int, files: int, batch: bool} Cleanup counts
     * @throws InvalidFormatException When the current month cannot be represented
     * @throws ValidationException When forgetting is disabled or the month is not in the past
     * @throws HilosException When authorization, persistence or file handling fails
     * @throws Throwable Any other failure while executing a forget portion
     */
    protected function forgetMonth(ChangeLogMonth $month): array
    {
        return (new ChangeLogBatchForget($this->longOperation(...)))->forget($month);
    }

    /**
     * @param string $month UTC archive month in YYYY-MM form
     * @return ChangeLogBatch Returned batch with night protection
     * @throws InvalidFormatException When the month key cannot be parsed
     * @throws ValidationException When the month cannot be returned
     * @throws HilosException When authorization, persistence, or archive configuration fails
     * @throws Throwable Any other failure while executing a return portion
     */
    protected function returnMonth(string $month): ChangeLogBatch
    {
        return (new ChangeLogBatchReturn($this->longOperation(...)))->returnMonth(
            ChangeLogMonth::fromString($month),
            fn (HilosException $failure) => $this->logAgentError($failure->getMessage()),
        );
    }

    /**
     * @param string $month Returned UTC month in YYYY-MM form
     * @return ChangeLogBatch Returned batch with night protection lifted
     * @throws InvalidFormatException When the month key cannot be parsed
     * @throws ValidationException When the month is not returned
     * @throws HilosException When authorization or persistence fails
     * @throws Throwable Any other failure during the write
     */
    protected function sendMonthBack(string $month): ChangeLogBatch
    {
        return (new ChangeLogBatchReturn())->sendBack(ChangeLogMonth::fromString($month));
    }

    /** Resumes interrupted transfers and returns in the original startup order. */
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
     * @param string $month Oldest eligible UTC month in YYYY-MM form
     * @throws DbCollectionNotReadableException When this worker cannot read a collection needed for the transfer
     */
    private function transferNightlyMonth(string $month): void
    {
        try {
            $batch = $this->transferMonth($month);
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
}
