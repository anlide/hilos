<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\AdminViewMode\HiddenValue;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\AbstractPageFactory;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\Exception\ActionViewModeException;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\ChangeLog\Archive\ChangeLogSettingsCatalog;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogArchivePage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogDashboardPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogFeedPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogNoisyPage;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogTablesPage;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogReceiptReadActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTableRow;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogNoisyColumnsTable;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTable;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerSourceState;
use Hilos\Testing\IntegrationTest;

require_once __DIR__ . '/BrowserContextAdminViewModeWireIntegrationTest.php';

/** Real journal schema stood before the rollback scope, with the existing standing environment. */
abstract class ChangeLogSectionPagesEnvironment extends BrowserContextAdminViewModeWireIntegrationEnvironment
{
    private ?TriggerSourceState $triggerSource = null;
    private ?string $triggerDirectory = null;

    /** Preserves the process-local trigger source before parent setup can invalidate it. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->triggerSource = new TriggerSourceState();
        parent::prepareIntegrationEnvironment();
        $primary = Database::getConnectionConfig(0);
        Database::configure(1, $primary->host, $primary->user, $primary->password,
            ChangeLogDatabase::configuredName(), $primary->port, $primary->charset);
        $this->journalStub(true);
        $this->journalStub(false);

        $directory = sys_get_temp_dir() . '/hilos-change-log-section-triggers-' . getmypid() . '-' . spl_object_id($this);
        self::assertTrue(mkdir($directory, 0700));
        $this->triggerDirectory = $directory;
        JournalTriggerFiles::setPath($directory);

        ChangeLogSectionWireHilos::initBrowser(new ChangeLogSectionWireBrowser(false));
        Hilos::$db = new ChangeLogSectionWireDb();
        Hilos::$db->configure();
        Hilos::$table = new ChangeLogSectionWireTables();
        Hilos::$table->configure();
        Hilos::$setting = new SettingsAccessor(ChangeLogSettingsCatalog::class);
        Schema::reset();
        Schema::initialize();
    }

    /** Restores the saved trigger source after parent cleanup, including after partial setup. */
    protected function releaseIntegrationEnvironment(): void
    {
        FixtureCleanup::run(
            fn () => $this->journalStub(true),
            parent::releaseIntegrationEnvironment(...),
            fn () => $this->triggerSource?->restore(),
            function (): void {
                if ($this->triggerDirectory !== null) {
                    FsPath::removeDirectory($this->triggerDirectory);
                }
            },
        );
    }

    /** @param bool $down Whether to release the unchanged journal stub */
    private function journalStub(bool $down): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        if ($down) {
            foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
                Database::sqlRun("DROP TABLE IF EXISTS {$journal}.`{$table}`");
            }
            return;
        }
        Database::sqlRun(str_replace('{{change_log_database}}', $journal,
            (string)file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql')));
    }
}

/** Exercises the actual browser snapshot, one response, schema verdicts and relocated reading actions. */
#[IntegrationTest]
final class ChangeLogSectionPagesIntegrationTest extends ChangeLogSectionPagesEnvironment
{
    public function testDirectPagesAnswerOnceWithTheirOwnDataWindowsAndIdentity(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sqlRun("INSERT INTO {$journal}.hilos_change_log_batch"
            . " (month, state, protected_from_night, entries, database_bytes, file_bytes) VALUES"
            . " ('2025-08', 'archived', 0, 1100000, 398458880, 120586240),"
            . " ('2025-09', 'transferring', 0, 1200000, 429916160, NULL)");

        $adminBatches = [];
        foreach ([false, true] as $viewer) {
            ChangeLogSectionWireHilos::initBrowser(new ChangeLogSectionWireBrowser($viewer));
            $feed = $this->subscribe(ChangeLogSectionWireFeedPage::class);
            self::assertSame(1, $feed->payload->data['changeLogOverview']['journalEntries']);
            self::assertContains('hilos_user', $feed->payload->data['changeLogOverview']['journaledTables']);
            self::assertSame('Feed', $feed->payload->data['pageLabel']);
            self::assertSame([HilosChangeLogFeedTable::TABLE], array_keys($feed->payload->windows));
            $row = $feed->payload->windows[HilosChangeLogFeedTable::TABLE]['rows'][0]['slots']['feed'];
            self::assertSame($viewer ? HiddenValue::mark() : 'Section actor', $row['actorLabel']);
            self::assertSame($viewer ? HiddenValue::mark() : 'Section subject', $row['subjectLabel']);
            $overview = $this->subscribe(ChangeLogSectionWireOverviewPage::class);
            $data = $overview->payload->data['changeLogOverview'];
            self::assertSame([], $overview->payload->windows);
            self::assertSame([
                'batchCount' => 2,
                'databaseBytes' => 828375040,
                'fileBytes' => 120586240,
                'oldestMonth' => '2025-08',
            ], $data['archive']);
            self::assertSame(0, $data['retentionMonths']);
            self::assertSame(
                $feed->payload->data['changeLogOverview'],
                array_diff_key($data, array_flip(['archive', 'retentionMonths', 'retentionPreview'])),
            );
            $tables = $this->subscribe(ChangeLogSectionWireTablesPage::class);
            self::assertArrayNotHasKey('changeLogNoisyColumns', $tables->payload->data);
            self::assertSame([HilosChangeLogTablesTable::TABLE], array_keys($tables->payload->windows));
            $noisy = $this->subscribe(ChangeLogSectionWireNoisyPage::class);
            self::assertSame('Noisy columns', $noisy->payload->data['pageLabel']);
            self::assertSame([HilosChangeLogNoisyColumnsTable::TABLE], array_keys($noisy->payload->windows));
            self::assertStringNotContainsString(HiddenValue::KEY, json_encode($noisy->payload->toArray(), JSON_THROW_ON_ERROR));
            self::assertNotEmpty($noisy->payload->data['changeLogNoisyColumns']);

            $archive = $this->subscribe(ChangeLogSectionWireArchivePage::class);
            self::assertEqualsCanonicalizing([
                PageCatalogConstants::WIRE_PAGE_HEAD_OWNER,
                PageCatalogConstants::WIRE_PAGE_BREADCRUMB,
                PageCatalogConstants::WIRE_PAGE_TABS,
                PageCatalogConstants::WIRE_PAGE_CHILDREN,
                PageCatalogConstants::WIRE_PAGE_LABEL,
                PageCatalogConstants::WIRE_PAGE_LEAD,
            ], array_keys($archive->payload->data));
            self::assertSame('Archive', $archive->payload->data[PageCatalogConstants::WIRE_PAGE_LABEL]);
            self::assertSame('Months of the journal moved out of its database, and brought back.',
                $archive->payload->data[PageCatalogConstants::WIRE_PAGE_LEAD]);
            self::assertSame([
                'page' => HilosPageConstants::HILOS_CHANGE_LOG,
                'label' => 'Change Log',
                'lead' => 'Who changed what in the tracked tables, and through which action.',
            ], $archive->payload->data[PageCatalogConstants::WIRE_PAGE_HEAD_OWNER]);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Change Log'],
            ], $archive->payload->data[PageCatalogConstants::WIRE_PAGE_BREADCRUMB]);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_FEED, 'label' => 'Feed'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLES, 'label' => 'Tracked tables'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_NOISY, 'label' => 'Noisy columns'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE, 'label' => 'Archive'],
            ], $archive->payload->data[PageCatalogConstants::WIRE_PAGE_TABS]);
            self::assertSame([], $archive->payload->data[PageCatalogConstants::WIRE_PAGE_CHILDREN]);
            self::assertSame([HilosChangeLogBatchesTable::TABLE], array_keys($archive->payload->windows));
            $window = $archive->payload->windows[HilosChangeLogBatchesTable::TABLE];
            self::assertSame(25, $window[TableWindowSignalData::limit]);
            $rows = $window[TableWindowSignalData::rows];
            self::assertSame(['2025-09', '2025-08'], array_column($rows, 'rowKey'));
            $batches = array_column(array_column($rows, 'slots'), HilosChangeLogBatchesTable::ROW_SLOT);
            self::assertCount(2, $batches);
            if (!$viewer) {
                self::assertSame([429916160, 398458880], array_column($batches, HilosChangeLogBatchesTableRow::databaseBytes));
                self::assertSame([null, 120586240], array_column($batches, HilosChangeLogBatchesTableRow::fileBytes));
                $adminBatches = $batches;
            } else {
                self::assertSame($adminBatches, $batches);
                self::assertStringNotContainsString(HiddenValue::KEY, json_encode($batches, JSON_THROW_ON_ERROR));
            }

            foreach (AbstractHilosChangeLogFeedPage::READING_ACTIONS as $action) {
                PageAccessGate::assertAction(ChangeLogSectionWireFeedPage::class, 'section-wire', $action);
            }
            $page = new ChangeLogSectionWireFeedPage($this->createStub(PageAgentInterface::class));
            $reply = $page->onAction('section-wire', HilosSignalConstants::HILOS_CHANGE_LOG_RECEIPT_READ,
                new HilosChangeLogReceiptReadActionDTO(1, null))->toArray();
            self::assertSame($viewer ? HiddenValue::mark() : 'Section actor', $reply['receipt']['actorLabel']);
            self::assertCount(1, $reply['entries']);
        }
        $this->expectException(ActionViewModeException::class);
        PageAccessGate::assertAction(ChangeLogSectionWireFeedPage::class, 'section-wire', 'undeclared_mutation');
    }

    public function testViewerReceivesAnEmptyArchiveAndTheFiniteRetentionSetting(): void
    {
        Database::sqlRun(
            'INSERT INTO hilos_setting (`key`, type, value) VALUES (?, ?, ?)',
            [ChangeLogRetention::SETTING_KEY, SettingsCatalogConstants::TYPE_INTEGER, '12'],
        );
        ChangeLogSectionWireHilos::initBrowser(new ChangeLogSectionWireBrowser(true));

        $data = $this->subscribe(ChangeLogSectionWireOverviewPage::class)->payload->data['changeLogOverview'];

        self::assertSame([
            'batchCount' => 0,
            'databaseBytes' => 0,
            'fileBytes' => null,
            'oldestMonth' => null,
        ], $data['archive']);
        self::assertSame(12, $data['retentionMonths']);
    }

    public function testOverviewPreviewsEveryFiniteTermForAdminAndViewerOverAnEmptyJournal(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sqlRun("DELETE FROM {$journal}.hilos_change_log");
        Database::sqlRun("DELETE FROM {$journal}.hilos_change_log_receipt");

        foreach ([false, true] as $viewer) {
            ChangeLogSectionWireHilos::initBrowser(new ChangeLogSectionWireBrowser($viewer));

            $data = $this->subscribe(ChangeLogSectionWireOverviewPage::class)->payload->data['changeLogOverview'];

            self::assertSame([
                ['months' => 3, 'batches' => 0, 'newestMonth' => null],
                ['months' => 6, 'batches' => 0, 'newestMonth' => null],
                ['months' => 12, 'batches' => 0, 'newestMonth' => null],
                ['months' => 24, 'batches' => 0, 'newestMonth' => null],
                ['months' => 60, 'batches' => 0, 'newestMonth' => null],
            ], $data['retentionPreview'], $viewer ? 'viewer' : 'admin');
        }
    }

    public function testArchiveFactsResendTheOpenOverviewOnceAndLeaveFeedAlone(): void
    {
        $browser = new ChangeLogSectionWireBrowser(false);
        ChangeLogSectionWireHilos::initBrowser($browser);
        $initial = $this->subscribe(ChangeLogSectionWireOverviewPage::class);
        $this->openPage(ChangeLogSectionWireFeedPage::class, 'feed-wire');
        $this->takePageResponse();

        $page = new ChangeLogSectionWireOverviewPage($this->createStub(PageAgentInterface::class));
        $factory = $this->createStub(AbstractPageFactory::class);
        $factory->method('hasPage')->willReturn(true);
        $factory->method('getPage')->willReturn($page);
        $pageRouter = new PageSignalRouter($factory, new ActionRouteConfig([]));
        $resender = $this->createMock(PageResender::class);
        $resender->expects(self::once())->method('resendPage')->with($page::PAGE, 'section-wire', [], false)
            ->willReturnCallback($pageRouter->resendPage(...));
        $browser->bindPageResender($resender);

        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sqlRun(
            "INSERT INTO {$journal}.hilos_change_log_batch"
            . ' (month, state, protected_from_night, entries, database_bytes, file_bytes) VALUES'
            . ' (?, ?, 0, 10, 100, 0), (?, ?, 0, 20, 200, NULL)',
            ['2025-09', ChangeLogBatchState::Returned->value, '2025-08', ChangeLogBatchState::Returning->value],
        );
        $browser->record(SourceChange::dbCreated(HilosDbContext::changeLogBatches, '2025-09', []));
        $browser->record(SourceChange::dbCreated(HilosDbContext::changeLogBatches, '2025-08', []));

        self::assertSame([], $browser->flushToSignalRouter());
        $response = $this->takePageResponse();
        self::assertSame($page::PAGE, $response->pageKey);
        self::assertSame([], $response->payload->windows);
        $expected = $initial->payload->data;
        $expected['changeLogOverview']['archive'] = [
            'batchCount' => 2,
            'databaseBytes' => 300,
            'fileBytes' => 0,
            'oldestMonth' => '2025-08',
        ];
        self::assertSame($expected, $response->payload->data);
    }

    protected function setUpInTransaction(): void
    {
        Database::sqlRun("INSERT INTO hilos_user (id, name, admin, block) VALUES (7, 'Section actor', 1, 0), (8, 'Section subject', 0, 0)");
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sqlRun("INSERT INTO {$journal}.hilos_change_log_table (id, name) VALUES (1, 'hilos_user')");
        Database::sqlRun("INSERT INTO {$journal}.hilos_change_log_receipt"
            . " (id, created_at, actor_user_id, subject_user_id, channel, action) VALUES (1, 1793095200000, 7, 8, 'web', 'user.update')");
        Database::sqlRun("INSERT INTO {$journal}.hilos_change_log"
            . " (id, created_at, receipt_id, table_id, record_key, mutation_type) VALUES (1, 1793095200000, 1, 1, '[8]', 'update')");
    }

    /**
     * @param class-string<AbstractPage> $class Page
     * @return PageResponseSignalData The complete first reply
     */
    private function subscribe(string $class): PageResponseSignalData
    {
        Hilos::$sr = new ChangeLogSectionWireRouter();
        $this->openPage($class, 'section-wire');

        return $this->takePageResponse();
    }

    /**
     * @param class-string<AbstractPage> $class Page
     * @param string $acceptKey Connection to subscribe on the current router
     */
    private function openPage(string $class, string $acceptKey): void
    {
        Hilos::$sr->subscribeToPage($class::PAGE, new WebSocketPageSubscribeSignalDTO($acceptKey, $class::PAGE, []));
        ExecutionContext::run(new ExecutionFrame(acceptKey: $acceptKey), function () use ($class, $acceptKey): void {
            new $class($this->createStub(PageAgentInterface::class))->onSubscribe($acceptKey, new PageRouteParams([]));
        });
    }

    /** @return PageResponseSignalData The single complete response in the router queue */
    private function takePageResponse(): PageResponseSignalData
    {
        $responses = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE) {
                $responses[] = $signal->data->data;
            }
        }
        self::assertCount(1, $responses);
        self::assertInstanceOf(PageResponseSignalData::class, $responses[0]);
        self::assertSame([], $responses[0]->payload->refusedWindows);
        return $responses[0];
    }
}

abstract class ChangeLogSectionWireHilos extends Hilos
{
    protected const string PAGE_CATALOG = ChangeLogSectionWireCatalog::class;

    public const array PAGES = [
        ChangeLogSectionWireOverviewPage::PAGE => ChangeLogSectionWireOverviewPage::class,
        ChangeLogSectionWireFeedPage::PAGE => ChangeLogSectionWireFeedPage::class,
        ChangeLogSectionWireTablesPage::PAGE => ChangeLogSectionWireTablesPage::class,
        ChangeLogSectionWireNoisyPage::PAGE => ChangeLogSectionWireNoisyPage::class,
        ChangeLogSectionWireArchivePage::PAGE => ChangeLogSectionWireArchivePage::class,
    ];

    public const array PAGE_TABLES = [
        ChangeLogSectionWireFeedPage::PAGE => [HilosChangeLogFeedTable::TABLE => []],
        ChangeLogSectionWireTablesPage::PAGE => [HilosChangeLogTablesTable::TABLE => []],
        ChangeLogSectionWireNoisyPage::PAGE => [HilosChangeLogNoisyColumnsTable::TABLE => []],
        ChangeLogSectionWireArchivePage::PAGE => [HilosChangeLogBatchesTable::TABLE => []],
    ];
    protected const array FEATURES = [HilosFeature::CHANGE_LOG];

}

final class ChangeLogSectionWireRouter extends SignalRouter
{
    /** @inheritDoc */
    protected function hilosClass(): string
    {
        return ChangeLogSectionWireHilos::class;
    }
}

final class ChangeLogSectionWireCatalog implements PageCatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Change Log owner with the shared head enabled */
    public static function pages(): array
    {
        return [HilosPageConstants::HILOS_CHANGE_LOG => array_replace(
            HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG],
            [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
        )];
    }

    /** @return array Empty project sections */
    public static function dashboardSections(): array
    {
        return [];
    }
}

final class ChangeLogSectionWireDb extends HilosDbContext
{
    /** @return list<string> Fresh journal reads for the wire fixture */
    protected function processWideReadCollections(): array
    {
        return [...parent::processWideReadCollections(), self::changeLogTables, self::changeLogFields,
            self::changeLogReceipts, self::changeLogEntries, self::changeLogChanges, self::changeLogValues, self::changeLogBatches];
    }
}

final class ChangeLogSectionWireBrowser extends BrowserContext
{
    /** @param bool $viewer Whether this connection has the view verdict */
    public function __construct(private readonly bool $viewer)
    {
        parent::__construct();
    }

    /** @inheritDoc */
    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }

    /** @inheritDoc */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved($this->viewer ? 8 : 7);
    }
}

final class ChangeLogSectionWireTables extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosChangeLogFeedTable::TABLE, new HilosChangeLogFeedTable());
        $this->register(HilosChangeLogTablesTable::TABLE, new HilosChangeLogTablesTable());
        $this->register(HilosChangeLogNoisyColumnsTable::TABLE, new HilosChangeLogNoisyColumnsTable());
        $this->register(HilosChangeLogBatchesTable::TABLE, new HilosChangeLogBatchesTable());
    }
}

final class ChangeLogSectionWireOverviewPage extends AbstractHilosChangeLogDashboardPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG;
}

final class ChangeLogSectionWireFeedPage extends AbstractHilosChangeLogFeedPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG;
}

final class ChangeLogSectionWireTablesPage extends AbstractHilosChangeLogTablesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG;
}

final class ChangeLogSectionWireNoisyPage extends AbstractHilosChangeLogNoisyPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG;
}

final class ChangeLogSectionWireArchivePage extends AbstractHilosChangeLogArchivePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG;
}
