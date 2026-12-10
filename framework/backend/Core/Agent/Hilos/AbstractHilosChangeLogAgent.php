<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Hilos;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\SentSignalDoneListener;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\ChangeLogAgeCommandData;
use Hilos\Database\ChangeLog\CustomTriggerDelivery;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\InvalidMountedCollectionException;
use Hilos\Database\Exception\Transaction\NestedTransactionRefusedException;
use Hilos\Database\Schema\JournaledTables;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\ChangeLog\ChangeLogLiveWindows;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\WiringRefusal;

/** Cluster reader for the Change Log section, hosted in a dedicated worker. */
abstract class AbstractHilosChangeLogAgent extends AbstractHilosAgent implements SentSignalDoneListener
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG;

    public const array AGENT_COMMANDS = [
        CliCommands::CHANGE_LOG_TEST_AGE => ChangeLogAgeCommandData::class,
    ];

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED => CustomTriggerFiredSignalData::class,
    ];

    public const array OWNS_DB = [HilosDbContext::changeLogReceipts => [TruthSourceOperation::Update]];

    public const array READS_DB = [
        ...parent::READS_DB,
        HilosDbContext::changeLogTables,
        HilosDbContext::changeLogFields,
        HilosDbContext::changeLogEntries,
        HilosDbContext::changeLogChanges,
        HilosDbContext::changeLogValues,
        HilosDbContext::changeLogBatches,
    ];

    /** PHP format of a UTC month label: year and month. */
    private const string YEAR_MONTH_FORMAT = 'Y-m';

    /** What this worker published into the open feed and table-history windows, created on first use */
    private ?ChangeLogLiveWindows $liveWindows = null;

    /** @var array<int, true> Receipts marked while a live window was open */
    private array $pendingLiveReceipts = [];

    /** @var array<int, int> Receipt by worker-local trigger delivery number, until its terminal outcome */
    private array $triggerDeliveryReceipts = [];

    /**
     * Adds every mounted journaled collection using Entity metadata alone.
     *
     * @return list<string> Declared reads and journaled framework/project keys, each named once
     * @throws InvalidMountedCollectionException When a mounted collection has no valid Entity
     */
    public static function readDbCollections(): array
    {
        return array_values(array_unique([...parent::readDbCollections(), ...array_keys(JournaledTables::mounted())]));
    }

    /**
     * @internal
     * @return bool Whether publication needs another worker pass
     */
    final public function hasPendingLivePublication(): bool
    {
        return $this->pendingLiveReceipts !== [];
    }

    /**
     * Publishes marked receipts whose accepted trigger work has settled.
     *
     * @internal Called after a worker drains its input, including signal outcomes and new trigger continuations.
     * @param array<int, true> $deferredReceipts Receipts with trigger frames still parked on this worker
     * @throws DbCollectionNotReadableException When the worker's wiring does not admit the journal read
     */
    final public function publishLiveWindows(array $deferredReceipts = []): void
    {
        foreach (array_diff_key($this->pendingLiveReceipts, array_flip($this->triggerDeliveryReceipts), $deferredReceipts) as $receiptId => $_) {
            unset($this->pendingLiveReceipts[$receiptId]);
            $this->liveWindows()->mark($receiptId);
        }
        $this->liveWindows?->flush();
    }

    /** @param SentSignalOutcome $outcome Completed delivery of a confirmed signal */
    public function onSentSignalDone(SentSignalOutcome $outcome): void
    {
        unset($this->triggerDeliveryReceipts[$outcome->sendId]);
    }

    /**
     * Marks a committed trigger write for the live windows, then attributes its receipt and forwards its journaled effects.
     *
     * @param AgentSignalData $data Wrapped source write
     * @param string $sender Sender as named by the transport
     * @param string $name Signal name
     * @throws AgentUnknownSignalException When the agent does not declare this name
     * @throws InvalidAgentSignalPayloadException When the payload is not the committed source write
     * @throws HilosException When the journal read or forwarding fails
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED:
                $fired = $data->data;
                if (!$fired instanceof CustomTriggerFiredSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, CustomTriggerFiredSignalData::class, $fired);
                }
                // Marked before forwarding: a journal read that fails there must not cost the open windows this receipt.
                $this->markLiveWindows($fired->receiptId);
                CustomTriggerDelivery::forward($fired, $this, $this->recordWriter(...), function (int $sendId) use ($fired): void {
                    $this->triggerDeliveryReceipts[$sendId] = $fired->receiptId;
                });
                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Attributes a journaled create; absent metadata and nonjournaled facts are ignored.
     *
     * @param DbSyncCreatedSignalData $data Business row fact
     * @param string $source Transport source, independent of the writer
     * @param string $name Existing DB-sync signal name
     */
    public function onSignalDbSyncCreated(DbSyncCreatedSignalData $data, string $source, string $name): void
    {
        $this->recordWriterFromDbSync($data);
    }

    /**
     * Attributes a journaled update; receipt updates cannot feed back into attribution.
     *
     * @param DbSyncUpdatedSignalData $data Business row fact
     * @param string $source Transport source, independent of the writer
     * @param string $name Existing DB-sync signal name
     */
    public function onSignalDbSyncUpdated(DbSyncUpdatedSignalData $data, string $source, string $name): void
    {
        $this->recordWriterFromDbSync($data);
    }

    /**
     * Attributes a journaled delete using the writer captured before the row disappeared.
     *
     * @param DbSyncDeletedSignalData $data Business row fact
     * @param string $source Transport source, independent of the writer
     * @param string $name Existing DB-sync signal name
     */
    public function onSignalDbSyncDeleted(DbSyncDeletedSignalData $data, string $source, string $name): void
    {
        $this->recordWriterFromDbSync($data);
    }

    /**
     * Moves the named receipts into the month the command asks for, and answers on every path.
     *
     * An unknown name, a payload that is not an age request, and a refusal from the aging
     * action are errors. A wiring refusal propagates. The socket parks the caller until the reply.
     *
     * @param CommandRequestDTO $data Topology-hydrated command
     * @param string $source Command source, unused
     * @param string $name Signal name, unused
     * @throws InvalidArgumentException When the reply carries an empty correlation id
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if ($data->command !== CliCommands::CHANGE_LOG_TEST_AGE) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));

            return;
        }

        $request = $data->parsedPayload;
        if (!$request instanceof ChangeLogAgeCommandData) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Change log age did not receive an age request'));

            return;
        }

        try {
            $month = $this->targetMonth($request->monthsAgo);
            $agedReceipts = Hilos::$db->changeLogReceipts->actions->ageForTest(
                $request->receiptIds,
                $month,
                $request->split,
            );
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (HilosException | NestedTransactionRefusedException $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $changesMonth = $request->split ? $month->modify('+1 month') : $month;
        $receipts = [];
        foreach ($agedReceipts as $receipt) {
            $receipts[] = [
                ChangeLogAgeCommandData::id => $receipt->id,
                ChangeLogAgeCommandData::createdAt => $receipt->createdAt,
                ChangeLogAgeCommandData::entries => $receipt->entries,
            ];
        }
        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            ChangeLogAgeCommandData::month => $month->format(self::YEAR_MONTH_FORMAT),
            ChangeLogAgeCommandData::changesMonth => $changesMonth->format(self::YEAR_MONTH_FORMAT),
            ChangeLogAgeCommandData::receipts => $receipts,
        ]));
    }

    /** @param SentSignalOutcome $outcome Failed delivery of a confirmed signal */
    protected function onSentSignalFailed(SentSignalOutcome $outcome): void
    {
        unset($this->triggerDeliveryReceipts[$outcome->sendId]);
        parent::onSentSignalFailed($outcome);
    }

    /**
     * @param DbSyncSignalDataInterface $data Committed row fact carrying its original writer
     */
    private function recordWriterFromDbSync(DbSyncSignalDataInterface $data): void
    {
        $this->recordWriter($data->receiptId, $data->writerAgentId, $data->collectionKey);
        $this->markLiveWindows($data->receiptId, $data->collectionKey);
    }

    /**
     * Best-effort attribution leaves the business result and trigger delivery independent of the update.
     *
     * @param ?int $receiptId Receipt carried by the committed write
     * @param ?string $writerAgentId Agent active at the original write
     * @param ?string $collectionKey For DB sync only, the source collection that must be journaled
     */
    private function recordWriter(?int $receiptId, ?string $writerAgentId, ?string $collectionKey = null): void
    {
        if ($receiptId === null || $receiptId <= 0 || $writerAgentId === null || $writerAgentId === '') {
            return;
        }

        try {
            if ($collectionKey !== null && !isset(JournaledTables::mounted()[$collectionKey])) {
                return;
            }

            Hilos::$db->changeLogReceipts->actions->recordWriter($receiptId, $writerAgentId);
        // read-refusal-swallowed: attribution is best-effort after the business write; every failure is logged
        } catch (HilosException $failure) {
            $this->logAgentError("Cannot attribute journal receipt {$receiptId}: {$failure->getMessage()}");
        }
    }

    /**
     * Marks a journaled write for the live windows, which read it after the handler's work has settled; a failure is only logged.
     *
     * Unlike attribution, a write without its writer still counts: the windows show what was written.
     *
     * @param ?int $receiptId Receipt carried by the committed write
     * @param ?string $collectionKey For DB sync only, the source collection that must be journaled
     */
    private function markLiveWindows(?int $receiptId, ?string $collectionKey = null): void
    {
        if ($receiptId === null || $receiptId <= 0) {
            return;
        }

        try {
            if ($collectionKey !== null && !isset(JournaledTables::mounted()[$collectionKey])) {
                return;
            }

            if ((Hilos::$sr?->getAcceptKeysForPage(HilosPageConstants::HILOS_CHANGE_LOG_FEED) ?? []) !== []
                || (Hilos::$sr?->getAcceptKeysForPage(HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY) ?? []) !== []) {
                $this->pendingLiveReceipts[$receiptId] = true;
            }
        } catch (InvalidMountedCollectionException $failure) {
            $this->logAgentError("Cannot mark journal receipt {$receiptId} for live windows: {$failure->getMessage()}");
        }
    }

    /** @return ChangeLogLiveWindows This worker's memory of the live windows */
    private function liveWindows(): ChangeLogLiveWindows
    {
        return $this->liveWindows ??= new ChangeLogLiveWindows($this->logAgentError(...), $this->longOperation(...));
    }

    /**
     * First instant of the UTC month that is $monthsAgo months before the current one.
     *
     * The current month is the month that contains the current instant.
     *
     * @param int $monthsAgo Whole months to move back
     * @return DateTimeImmutable First instant of that month, UTC
     * @throws HilosException When the current instant cannot be read
     */
    private function targetMonth(int $monthsAgo): DateTimeImmutable
    {
        $nowMs = TimeHelper::nowMs();
        $instant = DateTimeImmutable::createFromFormat(
            'U.v',
            sprintf(
                '%d.%03d',
                intdiv($nowMs, TimeConstants::MS_PER_SECOND),
                $nowMs % TimeConstants::MS_PER_SECOND,
            ),
        );
        if (!$instant instanceof DateTimeImmutable) {
            throw new HilosException('Change log age could not read the current instant');
        }

        return $instant->setTimezone(new DateTimeZone(TimeConstants::UTC_TIME_ZONE))
            ->modify('first day of this month')
            ->setTime(0, 0)
            ->modify('-' . $monthsAgo . ' months');
    }
}
