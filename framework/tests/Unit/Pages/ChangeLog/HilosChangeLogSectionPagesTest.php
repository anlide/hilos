<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Pages\ChangeLog;

use Hilos\AdminViewMode\ViewerFields;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\ChangeLog\Section\ChangeLogNoisyColumn;
use Hilos\Database\ChangeLog\Section\ChangeLogOverview;
use Hilos\Database\ChangeLog\Section\ChangeLogReadCollection;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Setting;
use Hilos\Database\View\Collection\ChangeLogTables;
use Hilos\Hilos;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogArchivePage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogDashboardPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogFeedPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogNoisyPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogTablesPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogTableColumnsPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogTableTriggersPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogTableHistoryPage;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogBatchReturnActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogBatchSendBackActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogEntryReadActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogReceiptReadActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogRetentionSetActionDTO;
use Hilos\Status\StatusSettingsCatalog;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/** Pins the section split independently of a previously opened page. */
final class HilosChangeLogSectionPagesTest extends TestCase
{
    public function testRoutePagesKeepTheAdminGateAndOnlyFeedOwnsDetailReads(): void
    {
        foreach ([
            AbstractHilosChangeLogFeedPage::class => [HilosPageConstants::HILOS_CHANGE_LOG_FEED,
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_FEED],
            AbstractHilosChangeLogNoisyPage::class => [HilosPageConstants::HILOS_CHANGE_LOG_NOISY,
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_NOISY],
            AbstractHilosChangeLogArchivePage::class => [HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE,
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_ARCHIVE],
            AbstractHilosChangeLogTableColumnsPage::class => [HilosPageConstants::HILOS_CHANGE_LOG_TABLE_COLUMNS,
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_COLUMNS],
            AbstractHilosChangeLogTableTriggersPage::class => [HilosPageConstants::HILOS_CHANGE_LOG_TABLE_TRIGGERS,
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_TRIGGERS],
            AbstractHilosChangeLogTableHistoryPage::class => [HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY,
                HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_TABLE_HISTORY],
        ] as $class => [$page, $signal]) {
            self::assertSame($page, $class::PAGE);
            self::assertSame(PageReach::ROUTE, $class::REACH);
            self::assertSame(PageAccessLevel::ADMIN, $class::ACCESS_LEVEL);
            self::assertSame([BrowserConfigKey::SIGNAL => $signal], $class::BROWSER);
        }
        self::assertSame([
            HilosSignalConstants::HILOS_CHANGE_LOG_RETENTION_SET => HilosChangeLogRetentionSetActionDTO::class,
        ], AbstractHilosChangeLogDashboardPage::ACTIONS);
        self::assertSame([], AbstractHilosChangeLogDashboardPage::READING_ACTIONS);
        self::assertSame([
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN => HilosChangeLogBatchReturnActionDTO::class,
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK => HilosChangeLogBatchSendBackActionDTO::class,
        ], AbstractHilosChangeLogArchivePage::ACTIONS);
        self::assertSame([], AbstractHilosChangeLogArchivePage::READING_ACTIONS);
        self::assertSame([
            HilosSignalConstants::HILOS_CHANGE_LOG_RECEIPT_READ => HilosChangeLogReceiptReadActionDTO::class,
            HilosSignalConstants::HILOS_CHANGE_LOG_ENTRY_READ => HilosChangeLogEntryReadActionDTO::class,
        ], AbstractHilosChangeLogFeedPage::ACTIONS);
        self::assertSame(array_keys(AbstractHilosChangeLogFeedPage::ACTIONS), AbstractHilosChangeLogFeedPage::READING_ACTIONS);
        self::assertFalse(is_subclass_of(AbstractHilosChangeLogFeedPage::class, AbstractHilosChangeLogDashboardPage::class));
    }

    public function testTheReturnPayloadRequiresACalendarMonth(): void
    {
        $this->expectException(InvalidFormatException::class);
        HilosChangeLogBatchReturnActionDTO::fromArray([HilosChangeLogBatchReturnActionDTO::month => '2025-13']);
    }

    public function testOverviewObservesArchiveAndPotentialRetentionChangesOnly(): void
    {
        $observes = AbstractHilosChangeLogDashboardPage::observesOverviewChange(...);
        $batches = HilosDbContext::changeLogBatches;
        $settings = HilosDbContext::settings;
        $retention = [Setting::key => ChangeLogRetention::SETTING_KEY];
        $unrelated = [Setting::key => StatusSettingsCatalog::PUBLISH_DELAY_SECONDS];

        self::assertTrue($observes(SourceChange::dbCreated($batches, '2025-08', [])));
        self::assertTrue($observes(SourceChange::dbUpdated($batches, '2025-08', [])));
        self::assertTrue($observes(SourceChange::dbDeleted($batches, '2025-08')));
        self::assertTrue($observes(SourceChange::dbCleared($batches)));
        self::assertTrue($observes(SourceChange::dbCreated($settings, '1', $retention)));
        self::assertTrue($observes(SourceChange::dbDeleted($settings, '1', $retention)));
        self::assertTrue($observes(SourceChange::dbUpdated($settings, '1', [Setting::value => '12'])));
        self::assertTrue($observes(SourceChange::dbUpdated($settings, '1', $unrelated, previous: $retention)));
        self::assertTrue($observes(SourceChange::dbCleared($settings)));
        self::assertFalse($observes(SourceChange::dbUpdated($settings, '2', $unrelated)));
        self::assertFalse($observes(SourceChange::dbUpdated($settings, '2', [Setting::value => '15'], previous: $unrelated)));
        self::assertFalse($observes(SourceChange::rtUpdated($batches, '2025-08', [])));
        self::assertFalse($observes(SourceChange::dbCleared(HilosDbContext::changeLogTables)));
    }

    public function testDirectFeedBuildsItsOwnOverviewAndNoisySnapshotLivesOnNoisyOnly(): void
    {
        $previous = Hilos::$db;
        $tables = $this->createMock(ChangeLogTables::class);
        $tables->expects(self::once())->method('sectionOverview')->willReturn(new ChangeLogOverview(
            12, 2048, 1791540672123, ['bot'], 32,
        ));
        $tables->expects(self::once())->method('sectionNoisyColumns')->willReturn(ChangeLogReadCollection::fromArray([
            new ChangeLogNoisyColumn('bot', 'heartbeat', 'Updated automatically'),
        ]));
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->with(HilosDbContext::changeLogTables)->willReturn($tables);
        Hilos::$db = $db;
        try {
            $feed = new ReflectionClass(SectionFeedPage::class)->newInstanceWithoutConstructor();
            $payload = new ReflectionMethod($feed, 'buildPagePayload')->invoke($feed, 'direct-feed', new PageRouteParams([]));
            self::assertSame(['changeLogOverview' => [
                'journalEntries' => 12, 'journalBytes' => 2048, 'oldestAt' => '2026-10-09T10:11:12.123Z',
                'journaledTables' => ['bot'], 'liveTables' => 32,
            ]], $payload->data);
            self::assertSame($payload->data, ViewerFields::hide($payload->data,
                new ReflectionMethod($feed, 'dataFields')->invoke($feed), static fn(): bool => false));
            $noisy = new ReflectionClass(SectionNoisyPage::class)->newInstanceWithoutConstructor();
            $payload = new ReflectionMethod($noisy, 'buildPagePayload')->invoke($noisy, 'direct-noisy', new PageRouteParams([]));
            self::assertSame(['changeLogNoisyColumns' => [
                ['table' => 'bot', 'column' => 'heartbeat', 'reason' => 'Updated automatically'],
            ]], $payload->data);
            self::assertSame($payload->data, ViewerFields::hide($payload->data,
                new ReflectionMethod($noisy, 'dataFields')->invoke($noisy), static fn(): bool => false));
            $tablePage = new ReflectionClass(SectionTablesPage::class)->newInstanceWithoutConstructor();
            self::assertNull(new ReflectionMethod($tablePage, 'buildPagePayload')
                ->invoke($tablePage, 'tables', new PageRouteParams([])));
            $archive = new ReflectionClass(SectionArchivePage::class)->newInstanceWithoutConstructor();
            self::assertNull(new ReflectionMethod($archive, 'buildPagePayload')
                ->invoke($archive, 'archive', new PageRouteParams([])));
        } finally {
            Hilos::$db = $previous;
        }
    }
}

final class SectionFeedPage extends AbstractHilosChangeLogFeedPage
{
}

final class SectionNoisyPage extends AbstractHilosChangeLogNoisyPage
{
}

final class SectionArchivePage extends AbstractHilosChangeLogArchivePage
{
}

final class SectionTablesPage extends AbstractHilosChangeLogTablesPage
{
}
