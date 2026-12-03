<?php

declare(strict_types=1);

namespace Hilos\Pages\ChangeLog;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\HandoverGatekeeperTrait;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\Exception\TableSearchFieldUnknownException;
use Hilos\Core\Table\Exception\TableSearchNotSupportedException;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Setting;
use Hilos\Database\Exception\CollectionNotFoundException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogRetentionSetActionDTO;
use Hilos\Tables\ChangeLog\HilosChangeLogTableParts;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * Change Log section page served by the hilos_change_log agent.
 * Its subscription answers with a snapshot of the journal, archive and retention policy;
 * a retention change is forwarded to the settings library.
 */
abstract class AbstractHilosChangeLogDashboardPage extends AbstractHilosPage
{
    use HandoverGatekeeperTrait;

    public const string PAGE = HilosPageConstants::HILOS_CHANGE_LOG;

    public const PageReach REACH = PageReach::ROUTE;

    public const array ACTIONS = [
        HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET => HilosChangeLogRetentionSetActionDTO::class,
    ];

    public const array SIGNALS = [
        SignalTypeConstants::AGENT_SIGNAL => [
            HilosSignalConstants::HILOS_CHANGE_LOG_SETTING_WRITE_DONE => HandoverAnswerSignalData::class,
        ],
    ];

    public const string OVERVIEW = 'changeLogOverview';

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG,
    ];

    public const array READS_DB = [
        ...parent::READS_DB, HilosDbContext::changeLogTables, HilosDbContext::changeLogBatches, HilosDbContext::settings,
    ];

    private const string JOURNAL_ENTRIES = 'journalEntries';
    private const string JOURNAL_BYTES = 'journalBytes';
    private const string OLDEST_AT = 'oldestAt';
    private const string JOURNALED_TABLES = 'journaledTables';
    private const string LIVE_TABLES = 'liveTables';
    private const string ARCHIVE = 'archive';
    private const string RETENTION_MONTHS = 'retentionMonths';
    private const string RETENTION_PREVIEW = 'retentionPreview';
    private const string PREVIEW_MONTHS = 'months';
    private const string PREVIEW_BATCHES = 'batches';
    private const string PREVIEW_NEWEST_MONTH = 'newestMonth';

    /**
     * @param SourceChange $change Committed source fact
     * @return bool Whether the fact can change the archive summary or retention
     */
    public static function observesOverviewChange(SourceChange $change): bool
    {
        if (!$change->isDb()) {
            return false;
        }
        if ($change->sourceKey !== HilosDbContext::settings) {
            return $change->sourceKey === HilosDbContext::changeLogBatches;
        }

        $key = $change->row[Setting::key] ?? null;
        $previousKey = $change->previous[Setting::key] ?? null;

        return $key === ChangeLogRetention::SETTING_KEY || $previousKey === ChangeLogRetention::SETTING_KEY
            || ($key === null && $previousKey === null);
    }

    /**
     * @param string $acceptKey Initiating connection accept key
     * @param string $action Browser action name
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Always null: the settings library answers the forwarded write
     * @throws AgentUnknownActionException When the action is not supported
     * @throws InvalidActionPayloadException When the payload does not match the action
     * @throws InvalidArgumentException When the write cannot be handed to the library
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET:
                if (!$dto instanceof HilosChangeLogRetentionSetActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosChangeLogRetentionSetActionDTO::class, $dto);
                }

                $this->handleRetentionSet($acceptKey, $dto);

                return null;

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }
    }

    /**
     * Answers the initiating administrator after the settings library finishes the write.
     *
     * @param AgentSignalData $data Wrapped library answer parsed by the page signal dispatcher
     * @param string $sender Sender as described by {@see SignalSource::describe()} (unused)
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When the name is not one this page declares
     * @throws InvalidAgentSignalPayloadException When the payload does not match the signal contract
     * @throws InvalidArgumentException When the action answer cannot be named
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_CHANGE_LOG_SETTING_WRITE_DONE:
                $answer = $data->data;
                if (!$answer instanceof HandoverAnswerSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, HandoverAnswerSignalData::class, $answer);
                }

                $this->answerHandover($answer);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * @param string $acceptKey Subscribing connection, unused for this shared snapshot
     * @param PageRouteParams $params Route parameters, unused
     * @return PagePayload Complete overview for the opening or repeated response
     * @throws HilosException When the journal, live schema or batch fields cannot be read
     * @throws DatabaseException When batches or the persisted setting cannot be read
     * @throws LogicException When the batch collection is not configured
     * @throws InvalidArgumentException When a loaded batch has the wrong type
     * @throws TableSearchNotSupportedException When a term arrives and no searchable fields are declared
     * @throws TableSearchFieldUnknownException When a declared field names no column of the entity
     * @throws ValidationException When a collection-specific window filter is malformed
     * @throws SettingException When the retention setting's key, catalog or value is invalid
     * @throws EnvException When the project time zone of the nightly schedule cannot be read
     * @throws InvalidFormatException When a journal month or retention boundary has no YYYY-MM key
     * @throws CollectionNotFoundException When change log batches are not mounted
     * @throws DbCollectionNotReadableException When this process cannot read change log batches
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        $overview = Hilos::$db->changeLogTables->sectionOverview();
        $batches = Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO())[TableConstants::RESULT_KEY_ROWS];
        $databaseBytes = 0;
        $fileBytes = null;
        $oldestMonth = null;
        foreach ($batches as $batch) {
            $databaseBytes += $batch->database_bytes;
            $batchFileBytes = $batch->file_bytes;
            if ($batchFileBytes !== null) {
                $fileBytes = ($fileBytes ?? 0) + $batchFileBytes;
            }
            if ($oldestMonth === null || $batch->month < $oldestMonth) {
                $oldestMonth = $batch->month;
            }
        }

        return new PagePayload(data: [self::OVERVIEW => [
            self::JOURNAL_ENTRIES => $overview->journalEntries,
            self::JOURNAL_BYTES => $overview->journalBytes,
            self::OLDEST_AT => $overview->oldestAt === null
                ? null : HilosChangeLogTableParts::displayTime($overview->oldestAt),
            self::JOURNALED_TABLES => $overview->journaledTables,
            self::LIVE_TABLES => $overview->liveTables,
            self::ARCHIVE => [
                'batchCount' => count($batches),
                'databaseBytes' => $databaseBytes,
                'fileBytes' => $fileBytes,
                'oldestMonth' => $oldestMonth,
            ],
            self::RETENTION_MONTHS => Hilos::$setting[ChangeLogRetention::SETTING_KEY]->int(),
            self::RETENTION_PREVIEW => self::retentionPreview(),
        ]]);
    }

    /** @return array<string, WireField> Non-personal journal and archive data and catalog-controlled retention */
    protected function dataFields(): array
    {
        return [self::OVERVIEW => WireField::each([
            self::JOURNAL_ENTRIES => WireField::notPersonal(),
            self::JOURNAL_BYTES => WireField::notPersonal(),
            self::OLDEST_AT => WireField::notPersonal(),
            self::JOURNALED_TABLES => WireField::notPersonal(),
            self::LIVE_TABLES => WireField::notPersonal(),
            self::ARCHIVE => WireField::notPersonal(),
            self::RETENTION_MONTHS => WireField::setting(ChangeLogRetention::SETTING_KEY),
            self::RETENTION_PREVIEW => WireField::notPersonal(),
        ])];
    }

    /**
     * Counts, for every finite term, the month batches the coming night would move to the archive.
     *
     * @return list<array{months: int, batches: int, newestMonth: ?string}> One entry per finite term, ascending
     * @throws EnvException When the project time zone of the nightly schedule cannot be read
     * @throws InvalidArgumentException When a retention term is negative
     * @throws InvalidFormatException When a journal month or retention boundary has no YYYY-MM key
     * @throws DatabaseException When the journal or batch facts cannot be read
     * @throws CollectionNotFoundException When change log batches are not mounted
     * @throws DbCollectionNotReadableException When this process cannot read change log batches
     */
    private static function retentionPreview(): array
    {
        $preview = [];
        $nightMs = ChangeLogNightlyTransfer::nextRunMs(TimeHelper::nowMs());
        foreach (ChangeLogNightlyTransfer::dueMonthsByRetention($nightMs) as $term => $months) {
            $newest = $months === [] ? null : $months[array_key_last($months)];
            $preview[] = [
                self::PREVIEW_MONTHS => $term,
                self::PREVIEW_BATCHES => count($months),
                self::PREVIEW_NEWEST_MONTH => $newest?->toString(),
            ];
        }

        return $preview;
    }

    /**
     * The key is fixed here; the retention rule of the settings catalog judges the value in the library.
     *
     * @param string $acceptKey Initiating connection accept key
     * @param HilosChangeLogRetentionSetActionDTO $dto Retention term payload
     * @throws InvalidArgumentException When the write cannot be handed to the library
     */
    private function handleRetentionSet(string $acceptKey, HilosChangeLogRetentionSetActionDTO $dto): void
    {
        $this->forward(
            HilosSignalConstants::HILOS_SETTING_WRITE,
            new SettingWriteSignalData(
                replySignal: HilosSignalConstants::HILOS_CHANGE_LOG_SETTING_WRITE_DONE,
                acceptKey: $acceptKey,
                requestId: $this->currentActionRequestId(),
                action: HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET,
                successMessage: $dto->retentionMonths === ChangeLogRetention::FOREVER
                    ? 'Rule saved — nothing more moves to the archive.'
                    : 'Rule saved — the transfer runs tonight.',
                key: ChangeLogRetention::SETTING_KEY,
                value: $dto->retentionMonths,
            ),
        );
    }
}
