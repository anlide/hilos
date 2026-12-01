<?php

declare(strict_types=1);

namespace Hilos\Pages\ChangeLog;

use Hilos\AdminViewMode\WireField;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\Exception\TableSearchFieldUnknownException;
use Hilos\Core\Table\Exception\TableSearchNotSupportedException;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Setting;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Tables\ChangeLog\HilosChangeLogTableParts;

/**
 * Change Log section page served by the hilos_change_log agent.
 * Its subscription answers with a snapshot of the journal, archive and retention policy.
 */
abstract class AbstractHilosChangeLogDashboardPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_CHANGE_LOG;

    public const PageReach REACH = PageReach::ROUTE;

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
        ])];
    }
}
