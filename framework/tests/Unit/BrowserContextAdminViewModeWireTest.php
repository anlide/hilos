<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\AdminViewMode\HiddenValue;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserPageBindings;
use Hilos\Core\Browser\Config\BrowserPageConfig;
use Hilos\Core\Browser\Config\BrowserSourceConfig;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\Browser\Config\BrowserTableConfigKey;
use Hilos\Core\Browser\Config\BrowserTableFieldKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableProgressDTO;
use Hilos\Core\Table\DTO\TableProgressSignalData;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableViewportAppendDTO;
use Hilos\Core\Table\DTO\TableViewportDeltaDTO;
use Hilos\Core\Table\DTO\TableViewportOwnCreateDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableProgressScope;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\EntityCollection;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Item\DbItem;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Collection\RtStates;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Collection\RtCollection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\RtItem;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireTestAdminPage;
use Hilos\Tests\Fixtures\WireTestBrowser;
use Hilos\Tests\Fixtures\WireTestDbContext;
use Hilos\Tests\Fixtures\WireTestHilos;
use Hilos\Tests\Fixtures\WireTestRow;
use Hilos\Tests\Fixtures\WireTestTable;
use Hilos\Tests\Fixtures\WireTestTableContext;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Fixtures/BrowserContextAdminViewModeWireFixture.php';

/**
 * Tests the bridge on the row of a typed table: what a viewer of the admin view mode is sent (HIL-1250).
 *
 * The viewer here is a double: the one question "is this a viewer?" answers yes, and the gate lets such
 * a connection look, with no project's identity behind it. The column verdicts are a registry of the
 * double's own - the person's name is personal, the last activity is not.
 *
 * What is pinned: every frame a row rides - the window, the window section of the subscription answer,
 * the delta, the append, the author's own create, the body of a row held in focus - hides the row the
 * same way, by the table's declaration, with the key as it is; a change to a hidden field raises no
 * delta; the window of a viewer is not sorted or searched by a field hidden from them, and says the
 * order it was served in; the detail of a progress bar is hidden and its count is not. That an admin,
 * through the very same code, receives the rows byte for byte as before is pinned by
 * BrowserContextAdminViewModeWireIntegrationTest: the gate reads the admin's standing out of the
 * database, and this class mounts none (HIL-1564).
 */
final class BrowserContextAdminViewModeWireTest extends TestCase
{
    private const string ACCEPT_KEY = 'ak-1';

    protected function tearDown(): void
    {
        WireTestTable::$settingName = false;
        SourceInterestRegistry::releaseConsumer(SourceConsumer::feature(DeclarativeDbWireTestDbContext::BADGES));
        Hilos::$rt = null;
        Hilos::$sr = null;
        Hilos::$table = null;
        Hilos::$db = null;
        Hilos::initBrowser();
        Hilos::resetBrowser();

        parent::tearDown();
    }

    public function testATableWindowHidesEveryFieldNothingOpened(): void
    {
        $browser = $this->boot(viewer: true);

        $this->sendWindow($browser, TableSortOrderDTO::of(new TableSortDTO('key')));

        $window = $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
        $this->assertSame([self::hiddenRow('alpha'), self::hiddenRow('beta')], $window->rows);
    }

    public function testTheSubscriptionAnswerHidesItsWindowAndNamesTheOrderItServed(): void
    {
        $browser = $this->boot(viewer: true);

        $window = $this->windowSection($browser->buildSubscribeSnapshot(WireTestBrowser::PAGE, self::ACCEPT_KEY, new PageRouteParams([])));
        $this->assertSame([self::hiddenRow('alpha'), self::hiddenRow('beta')], $window[TableWindowSignalData::rows]);
        // The table orders its first window by the person's name; a viewer is not ordered by it.
        $this->assertSame([], $window[TableWindowDescriptorDTO::SORT]);
        // Two rows of three from the start of the set: the third stands after the window, in whatever order it came.
        $this->assertFalse($window[TableWindowSignalData::hasRowsBefore]);
        $this->assertTrue($window[TableWindowSignalData::hasRowsAfter]);
        $this->assertSame([], (array) $window[TableWindowDescriptorDTO::FILTER]);
        $this->assertSame(
            Hilos::$sr?->getTableViewport(self::ACCEPT_KEY, WireTestTable::TABLE)?->filter,
            (array) $window[TableWindowDescriptorDTO::FILTER],
        );
        $this->assertNull(Hilos::$sr?->getTableViewport(self::ACCEPT_KEY, WireTestTable::TABLE)?->sort);
    }

    public function testAViewerSortedByAHiddenFieldIsServedWithoutThatOrderAndAnchorsCarryNoHiddenValue(): void
    {
        $browser = $this->boot(viewer: true);

        $viewport = $this->sendWindow(
            $browser,
            TableSortOrderDTO::of(new TableSortDTO('seen', TableConstants::ORDER_DESC), new TableSortDTO('name')),
        );

        // The component over the hidden name goes; the one left is served, and the places carry it and the key.
        $this->assertSame(
            [[TableSortDTO::FIELD => 'seen', TableSortDTO::DIRECTION => TableConstants::ORDER_DESC]],
            $viewport->sort?->toArray(),
        );
        $window = $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
        $this->assertSame([self::hiddenRow('gamma'), self::hiddenRow('beta')], $window->rows);
        // The frame names the order the window was served in, which is not the one the tab asked for.
        $this->assertSame(
            [[TableSortDTO::FIELD => 'seen', TableSortDTO::DIRECTION => TableConstants::ORDER_DESC]],
            $window->toArray()[TableWindowSignalData::sort],
        );
        $this->assertSame(['seen' => '2026-09-03', 'key' => 'gamma'], $window->firstAnchor?->values);
        $this->assertSame(['seen' => '2026-09-02', 'key' => 'beta'], $window->lastAnchor?->values);

        $viewport = $this->sendWindow($browser, TableSortOrderDTO::of(new TableSortDTO('name', TableConstants::ORDER_DESC)));

        $this->assertNull($viewport->sort);
        $window = $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
        $this->assertSame([self::hiddenRow('alpha'), self::hiddenRow('beta')], $window->rows);
        $this->assertSame([], $window->toArray()[TableWindowSignalData::sort]);
        $this->assertArrayNotHasKey('name', $window->firstAnchor?->values ?? []);
        $this->assertArrayNotHasKey('name', $window->lastAnchor?->values ?? []);
    }

    public function testAViewerPagesOnThroughAWindowServedWithoutTheOrderItAskedFor(): void
    {
        $browser = $this->boot(viewer: true);
        // The tab asks for the name order it cannot have; the first window comes in the table's own order.
        $this->sendWindow($browser, TableSortOrderDTO::of(new TableSortDTO('name')), null, 1);
        $first = $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
        $this->assertSame([self::hiddenRow('alpha')], $first->rows);
        // Served in no order, the window is still told that rows follow it, so the way forward is open.
        $this->assertFalse($first->hasRowsBefore);
        $this->assertTrue($first->hasRowsAfter);

        // It asks for the next page the same way, from the place that window reported.
        $viewport = $browser->viewportForViewer(
            WireTestBrowser::PAGE,
            self::ACCEPT_KEY,
            new TableViewportSubscription(
                tableKey: WireTestTable::TABLE,
                sort: TableSortOrderDTO::of(new TableSortDTO('name')),
                limit: 1,
                anchor: $first->lastAnchor,
            ),
        );
        Hilos::$sr?->setTableViewport(self::ACCEPT_KEY, $viewport);
        $browser->sendTableWindow(WireTestBrowser::PAGE, self::ACCEPT_KEY, $viewport);

        $second = $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
        $this->assertSame([self::hiddenRow('beta')], $second->rows);
        $this->assertTrue($second->hasRowsBefore);
        $this->assertTrue($second->hasRowsAfter);
    }

    public function testWhatIsLeftOfALongerOrderIsNotAssembledIntoANewOne(): void
    {
        $browser = $this->boot(viewer: true);

        $viewport = $this->sendWindow(
            $browser,
            TableSortOrderDTO::of(new TableSortDTO('seen'), new TableSortDTO('name'), new TableSortDTO('key')),
        );

        // Two components left of three make a combination nobody offered: no order at all.
        $this->assertNull($viewport->sort);
    }

    public function testATableHoldsAViewersQueryToTheShownFieldsEvenWhenItComesPastTheWindow(): void
    {
        $this->boot(viewer: true);
        $table = Hilos::$table?->get(WireTestTable::TABLE);
        $this->assertInstanceOf(WireTestTable::class, $table);

        $snapshot = $table->getPage(new TableQueryDTO(
            sort: TableSortOrderDTO::of(new TableSortDTO('name')),
            limit: 2,
            shownFields: ['seen', 'key'],
        ));

        // Ordered by the name, beta (Anna) would come first; the second lock serves it unordered.
        $this->assertSame(['alpha', 'beta'], array_map(static fn(AbstractTableRow $row): string => (string)$row->getRowKey(), $snapshot->rows));
        $this->assertSame(['key' => 'alpha'], $snapshot->firstAnchor?->values);
    }

    public function testTheWindowOfAViewerKnowsTheFieldsItMayBeSearchedBy(): void
    {
        $browser = $this->boot(viewer: true);

        $viewport = $browser->viewportForViewer(
            WireTestBrowser::PAGE,
            self::ACCEPT_KEY,
            new TableViewportSubscription(tableKey: WireTestTable::TABLE),
        );

        // The declared fields the verdicts open, and the key.
        $this->assertSame(['seen', 'online', 'key'], $viewport->shownFields);
    }

    public function testASearchOverOnlyHiddenFieldsIsServedWithoutTheSearch(): void
    {
        $browser = $this->boot(viewer: true, searchable: ['name' => 'name']);

        $this->sendWindow($browser, null, 'Anna');

        $window = $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
        $this->assertSame(3, $window->totalCount);
    }

    public function testASearchReadsOnlyTheFieldsTheViewerIsShown(): void
    {
        $browser = $this->boot(viewer: true, searchable: ['name' => 'name', 'seen' => 'seen']);

        // "Anna" is beta's hidden name: a viewer's search does not find it.
        $this->sendWindow($browser, null, 'Anna');
        $this->assertSame(0, $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class)->totalCount);

        $this->sendWindow($browser, null, '09-02');
        $window = $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
        $this->assertSame(1, $window->totalCount);
        $this->assertSame([self::hiddenRow('beta')], $window->rows);
    }

    public function testRowDependentSettingValueCannotLeakThroughSortSearchOrHiddenDelta(): void
    {
        $previousSetting = Hilos::$setting;
        Hilos::$setting = new SettingsAccessor(WireSettingVisibilityCatalog::class);
        WireTestTable::$settingName = true;

        try {
            $browser = $this->boot(viewer: true, searchable: ['name' => 'name', 'key' => 'key']);
            $viewport = $this->sendWindow($browser, TableSortOrderDTO::of(new TableSortDTO('name')), 'Anna');
            $this->assertNull($viewport->sort);
            $this->assertNotContains('name', $viewport->shownFields);
            $this->assertSame(0, $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class)->totalCount);

            $this->sendWindow($browser, null);
            $window = $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
            $this->assertSame('Olena', $window->rows[0][PagePayload::slots][WireTestTable::SLOT_PERSON]['name']);
            $this->assertSame(HiddenValue::mark(), $window->rows[1][PagePayload::slots][WireTestTable::SLOT_PERSON]['name']);

            WireTestTable::$rows['beta'] = WireTestRow::sample('beta', name: 'New secret');
            $browser->record(SourceChange::dbUpdated(WireTestTable::SOURCE_KEY, 'beta', ['name' => 'New secret']));
            $browser->flushToSignalRouter();
            $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'A hidden setting edit must not move the delivered digest');

            WireTestTable::$rows['alpha'] = WireTestRow::sample('alpha', name: 'New visible');
            $browser->record(SourceChange::dbUpdated(WireTestTable::SOURCE_KEY, 'alpha', ['name' => 'New visible']));
            $browser->flushToSignalRouter();
            $delta = $this->nextSignal(SignalTypeConstants::TABLE_VIEWPORT_DELTA, TableViewportDeltaDTO::class);
            $this->assertSame('New visible', $delta->row[PagePayload::slots][WireTestTable::SLOT_PERSON]['name']);
        } finally {
            Hilos::$setting = $previousSetting;
        }
    }

    public function testAnEditOfAShownFieldReachesTheViewerHidden(): void
    {
        $browser = $this->boot(viewer: true);
        $this->sendWindow($browser, null);
        $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);

        WireTestTable::$rows['alpha'] = WireTestRow::sample('alpha', seen: '2026-09-09');
        $browser->record(SourceChange::dbUpdated(WireTestTable::SOURCE_KEY, 'alpha', ['seen' => '2026-09-09']));
        $browser->flushToSignalRouter();

        $delta = $this->nextSignal(SignalTypeConstants::TABLE_VIEWPORT_DELTA, TableViewportDeltaDTO::class);
        $this->assertSame(self::hiddenRow('alpha', seen: '2026-09-09'), $delta->row);
    }

    public function testAnEditOfAHiddenFieldRaisesNoDeltaForAViewer(): void
    {
        $browser = $this->boot(viewer: true);
        $this->sendWindow($browser, null);
        $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);

        WireTestTable::$rows['alpha'] = WireTestRow::sample('alpha', name: 'Oksana');
        $browser->record(SourceChange::dbUpdated(WireTestTable::SOURCE_KEY, 'alpha', ['name' => 'Oksana']));
        $browser->flushToSignalRouter();

        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    public function testTheBodyOfARowHeldInFocusIsHidden(): void
    {
        $browser = $this->boot(viewer: true);
        $this->sendWindow($browser, null, null, 1);
        $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
        Hilos::$sr?->setTableFocus(self::ACCEPT_KEY, WireTestTable::TABLE, 'beta');

        WireTestTable::$rows['beta'] = WireTestRow::sample('beta', seen: '2026-09-10');
        $browser->record(SourceChange::dbUpdated(WireTestTable::SOURCE_KEY, 'beta', ['seen' => '2026-09-10']));
        $browser->flushToSignalRouter();

        $delta = $this->nextSignal(SignalTypeConstants::TABLE_VIEWPORT_DELTA, TableViewportDeltaDTO::class);
        $this->assertSame(TableViewportDeltaDTO::KIND_ROW_REMOVED, $delta->kind);
        $this->assertSame(self::hiddenRow('beta', seen: '2026-09-10'), $delta->row);
    }

    public function testAnAppendedRowIsHidden(): void
    {
        $browser = $this->boot(viewer: true, rows: ['alpha', 'beta']);
        $this->sendWindow($browser, TableSortOrderDTO::of(new TableSortDTO('key')), null, 10);
        $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);

        WireTestTable::$rows['gamma'] = WireTestRow::sample('gamma');
        $browser->record(SourceChange::dbCreated(WireTestTable::SOURCE_KEY, 'gamma', ['key' => 'gamma']));
        $browser->flushToSignalRouter();

        $append = $this->nextSignal(SignalTypeConstants::TABLE_VIEWPORT_APPEND, TableViewportAppendDTO::class);
        $this->assertSame(self::hiddenRow('gamma'), $append->row);
    }

    public function testTheAuthorsOwnCreateIsHidden(): void
    {
        $browser = $this->boot(viewer: true, rows: ['alpha', 'gamma']);
        $this->sendWindow($browser, TableSortOrderDTO::of(new TableSortDTO('key')), null, 10);
        $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);

        WireTestTable::$rows['beta'] = WireTestRow::sample('beta');
        $browser->record(SourceChange::dbCreated(WireTestTable::SOURCE_KEY, 'beta', ['key' => 'beta'], self::ACCEPT_KEY, 'req-1'));
        $browser->flushToSignalRouter();

        $ownCreate = $this->nextSignal(SignalTypeConstants::TABLE_VIEWPORT_OWN_CREATE, TableViewportOwnCreateDTO::class);
        $this->assertSame(1, $ownCreate->position);
        $this->assertSame(self::hiddenRow('beta'), $ownCreate->row);
    }

    public function testTheDetailOfAProgressBarIsHiddenAndItsCountIsNot(): void
    {
        $browser = $this->boot(viewer: true);

        $snapshot = $browser->buildSubscribeSnapshot(WireTestBrowser::PAGE, self::ACCEPT_KEY, new PageRouteParams([]));
        $snapshotBar = $this->windowSection($snapshot)[TableProgressSignalData::progress][0] ?? null;

        $browser->record(SourceChange::dbUpdated(WireTestTable::PROGRESS_SOURCE_KEY, 'run', []));
        $browser->flushToSignalRouter();
        $frame = $this->nextSignal(SignalTypeConstants::TABLE_PROGRESS, TableProgressSignalData::class);

        $expected = [
            TableProgressDTO::scope => TableProgressScope::Table->value,
            TableProgressDTO::progressKey => 'run',
            TableProgressDTO::current => 3,
            TableProgressDTO::total => 10,
            TableProgressDTO::detail => ['file' => HiddenValue::mark(), 'phase' => HiddenValue::mark()],
        ];
        $this->assertSame($expected, $snapshotBar);
        $this->assertSame($expected, $frame->progress->toArray());
    }

    /** A bar its holder hands one subscriber passes the same bridge: the detail is hidden and the count is not (HIL-1955). */
    public function testABarPublishedToOneSubscriberHidesItsDetailAndNotItsCount(): void
    {
        $browser = $this->boot(viewer: true);
        $this->sendWindow($browser, null);
        $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);

        $browser->publishTableProgress(
            WireTestBrowser::PAGE,
            self::ACCEPT_KEY,
            WireTestTable::TABLE,
            new TableProgressDTO(TableProgressScope::Row, 'erase', 'alpha', 1, 4, false, ['file' => 'olena.csv', 'phase' => 'read']),
        );
        $frame = $this->nextSignal(SignalTypeConstants::TABLE_PROGRESS, TableProgressSignalData::class);

        $this->assertSame(WireTestTable::TABLE, $frame->tableKey);
        $this->assertSame(
            [
                TableProgressDTO::scope => TableProgressScope::Row->value,
                TableProgressDTO::progressKey => 'erase',
                TableProgressDTO::current => 1,
                TableProgressDTO::rowKey => 'alpha',
                TableProgressDTO::total => 4,
                TableProgressDTO::detail => ['file' => HiddenValue::mark(), 'phase' => HiddenValue::mark()],
            ],
            $frame->progress->toArray(),
        );
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    /** A table the page does not bind, and a bound table with no window open, are handed no bar. */
    public function testABarGoesToNoTableThePageDoesNotBindAndToNoClosedWindow(): void
    {
        $browser = $this->boot(viewer: false);
        $unbound = 'adminViewModeWireUnboundTable';
        Hilos::$table = new class($unbound) extends TableContext {
            public function __construct(private readonly string $unbound)
            {
            }

            public function configure(): void
            {
                $this->register(WireTestTable::TABLE, new WireTestTable());
                $this->register($this->unbound, new WireTestTable());
            }
        };
        Hilos::$table->configure();
        Hilos::$sr?->setTableViewport(self::ACCEPT_KEY, new TableViewportSubscription(tableKey: $unbound, limit: 2));
        $bar = new TableProgressDTO(TableProgressScope::Row, 'erase', 'alpha', 1, 4);

        $browser->publishTableProgress(WireTestBrowser::PAGE, self::ACCEPT_KEY, $unbound, $bar);
        $browser->publishTableProgress(WireTestBrowser::PAGE, self::ACCEPT_KEY, WireTestTable::TABLE, $bar);

        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
        $this->sendWindow($browser, null);
        $this->nextSignal(SignalTypeConstants::TABLE_WINDOW, TableWindowSignalData::class);
        $browser->publishTableProgress(WireTestBrowser::PAGE, self::ACCEPT_KEY, WireTestTable::TABLE, $bar);
        $frame = $this->nextSignal(SignalTypeConstants::TABLE_PROGRESS, TableProgressSignalData::class);
        $this->assertSame($bar->toArray(), $frame->progress->toArray());
    }

    public function testADeclarativeRowIsHiddenOnceWholeAndItsJoinStillFindsItsRow(): void
    {
        $this->bootDeclarative();

        $snapshot = new DeclarativeWireTestBrowser(viewer: true)
            ->buildSubscribeSnapshot(DeclarativeWireTestBrowser::PAGE, self::ACCEPT_KEY, new PageRouteParams([]));

        // The team is joined by teamRef, which is hidden from the viewer: the join ran on the real value.
        $this->assertSame(
            [[
                PagePayload::rowKey => 'p1',
                PagePayload::slots => [
                    DeclarativeWireTestRtContext::PEOPLE => [
                        'id' => HiddenValue::mark(),
                        'teamRef' => HiddenValue::mark(),
                        'name' => HiddenValue::mark(),
                        'online' => true,
                        'badge' => 'badge-p1',
                        'score' => HiddenValue::mark(),
                    ],
                    DeclarativeWireTestRtContext::TEAMS => ['teamId' => HiddenValue::mark(), 'title' => 'Kyiv'],
                ],
            ]],
            $this->declarativeRows($snapshot),
        );
    }

    public function testAnAdminReceivesTheDeclarativeRowAsBefore(): void
    {
        $this->bootDeclarative();

        $snapshot = new DeclarativeWireTestBrowser(viewer: false)
            ->buildSubscribeSnapshot(DeclarativeWireTestBrowser::PAGE, self::ACCEPT_KEY, new PageRouteParams([]));

        $this->assertSame(
            [[
                PagePayload::rowKey => 'p1',
                PagePayload::slots => [
                    DeclarativeWireTestRtContext::PEOPLE => [
                        'id' => 'p1',
                        'teamRef' => 't1',
                        'name' => 'Olena',
                        'online' => true,
                        'badge' => 'badge-p1',
                        'score' => 'score-p1',
                    ],
                    DeclarativeWireTestRtContext::TEAMS => ['teamId' => 't1', 'title' => 'Kyiv'],
                ],
            ]],
            $this->declarativeRows($snapshot),
        );
    }

    public function testADatabaseFieldThatIsNoColumnIsOpenedAndAColumnKeepsItsVerdict(): void
    {
        DeclarativeDbWireTestEntity::reset([['id' => 1, 'holder' => 'Olena']]);
        Hilos::$sr = new SignalRouter();
        Hilos::$db = new DeclarativeDbWireTestDbContext();
        Hilos::$db->configure();
        SourceInterestRegistry::register(
            SourceChange::KIND_DB,
            DeclarativeDbWireTestDbContext::BADGES,
            SourceConsumer::feature(DeclarativeDbWireTestDbContext::BADGES),
        );

        $snapshot = new DeclarativeDbWireTestBrowser(viewer: true)->buildSubscribeSnapshot(
            DeclarativeDbWireTestBrowser::PAGE,
            self::ACCEPT_KEY,
            new PageRouteParams([]),
        );

        // Both holder and rank are named not personal; holder is a column, so its verdict hides it all the same (P-443).
        $rows = $this->declarativeRows($snapshot, DeclarativeDbWireTestBrowser::TABLE);
        $this->assertIsArray($rows);
        $this->assertSame(
            [DeclarativeDbWireTestDbContext::BADGES => ['id' => 1, 'holder' => HiddenValue::mark(), 'rank' => 'rank-of-Olena']],
            $rows[0][PagePayload::slots] ?? null,
        );
    }

    /**
     * Mounts the two runtime sources of the declarative table: one person and the team it points at.
     */
    private function bootDeclarative(): void
    {
        Hilos::$sr = new SignalRouter();
        $rt = new DeclarativeWireTestRtContext();
        $rt->configure();
        $rt->add(DeclarativeWireTestRtContext::PEOPLE, new DeclarativeWireTestState('p1', ['teamRef' => 't1', 'name' => 'Olena', 'online' => true]));
        $rt->add(DeclarativeWireTestRtContext::TEAMS, new DeclarativeWireTestState('t1', ['title' => 'Kyiv']));
        Hilos::$rt = $rt;
    }

    /**
     * @param PagePayload $snapshot Browser part the subscription built
     * @param string $table Key of the declarative table to read
     * @return mixed The rows of the declarative table in that part
     */
    private function declarativeRows(PagePayload $snapshot, string $table = DeclarativeWireTestBrowser::TABLE): mixed
    {
        return $snapshot->tables[$table][PagePayload::rows] ?? null;
    }

    /**
     * Boots the table, the page subscription and the browser context whose one question answers as told.
     *
     * @param bool $viewer Whether the connection is a viewer of the admin view mode
     * @param list<string> $rows Keys of the sample rows the table starts with
     * @param array<string, string> $searchable Fields the table declares the search over
     * @return WireTestBrowser Booted browser context, also mounted on the facade
     */
    private function boot(
        bool $viewer,
        array $rows = ['alpha', 'beta', 'gamma'],
        array $searchable = ['seen' => 'seen'],
    ): WireTestBrowser {
        $db = new WireTestDbContext();
        $db->configure();
        Hilos::$db = $db;
        Hilos::$sr = new SignalRouter();
        WireTestTable::$rows = [];
        foreach ($rows as $key) {
            WireTestTable::$rows[$key] = WireTestRow::sample($key);
        }
        WireTestTable::$searchable = $searchable;
        Hilos::$table = new WireTestTableContext();
        Hilos::$table->configure();
        Hilos::$sr->subscribeToPage(
            WireTestBrowser::PAGE,
            new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, WireTestBrowser::PAGE),
        );

        $browser = new WireTestBrowser($viewer);
        WireTestHilos::initBrowser($browser);

        return $browser;
    }

    /**
     * Asks for a window the way a tab's window frame does: narrowed for a viewer, held, then served.
     *
     * @param WireTestBrowser $browser Booted browser context
     * @param ?TableSortOrderDTO $sort Order the tab asks for
     * @param ?string $search Search term the tab types, or null for none
     * @param int $limit Window size
     * @return TableViewportSubscription The window the connection holds
     */
    private function sendWindow(
        WireTestBrowser $browser,
        ?TableSortOrderDTO $sort,
        ?string $search = null,
        int $limit = 2,
    ): TableViewportSubscription {
        $viewport = $browser->viewportForViewer(
            WireTestBrowser::PAGE,
            self::ACCEPT_KEY,
            new TableViewportSubscription(
                tableKey: WireTestTable::TABLE,
                filter: $search === null ? [] : [TableConstants::FILTER_KEY_SEARCH => $search],
                sort: $sort,
                limit: $limit,
            ),
        );
        Hilos::$sr?->setTableViewport(self::ACCEPT_KEY, $viewport);
        $this->assertTrue($browser->sendTableWindow(WireTestBrowser::PAGE, self::ACCEPT_KEY, $viewport));

        return $viewport;
    }

    /**
     * Asserts the next queued signal is the named frame to the connection and returns its payload.
     *
     * @template T of SignalDataInterface
     * @param string $name Signal name expected
     * @param class-string<T> $class Payload class expected
     * @return T The payload
     */
    private function nextSignal(string $name, string $class): SignalDataInterface
    {
        $signal = Hilos::$sr?->getNextQueuedSignal();
        $this->assertNotNull($signal);
        $this->assertSame($name, $signal->signalName->getName());
        $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
        $this->assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        $this->assertInstanceOf($class, $signal->data->data);

        return $signal->data->data;
    }

    /**
     * @param PagePayload $snapshot Browser part the subscription built
     * @return array<string, mixed> The `windows` entry of the table in that part
     */
    private function windowSection(PagePayload $snapshot): array
    {
        $window = $snapshot->windows[WireTestTable::TABLE] ?? null;
        $this->assertIsArray($window);

        return $window;
    }

    /**
     * @param string $key Sample row key
     * @param ?string $seen Last activity, or null for the sample's own
     * @return array<string, mixed> The wire row a viewer receives
     */
    private static function hiddenRow(string $key, ?string $seen = null): array
    {
        $row = WireTestRow::sample($key, $seen);

        return [
            PagePayload::rowKey => $key,
            PagePayload::slots => [
                WireTestTable::SLOT_PERSON => [
                    'key' => $key,
                    'seen' => $row->seen,
                    'name' => HiddenValue::mark(),
                    'members' => [['name' => HiddenValue::mark(), 'online' => false]],
                ],
                WireTestTable::SLOT_PRESENCE => ['online' => true],
                'note' => HiddenValue::mark(),
                WireTestTable::SLOT_HISTORY => [
                    ['key' => HiddenValue::mark(), 'seen' => '2026-08-01', 'name' => HiddenValue::mark()],
                    HiddenValue::mark(),
                ],
            ],
        ];
    }
}

/**
 * A declarative table over two runtime sources, the second joined through a field of the first.
 */
final class DeclarativeWireTestBrowser extends BrowserContext
{
    public const string PAGE = WireTestAdminPage::PAGE;

    public const string TABLE = 'adminViewModeDeclarativeRows';

    /**
     * @param bool $viewer What the one question answers
     */
    public function __construct(private readonly bool $viewer)
    {
        parent::__construct();
        $this->bindHilosFacade(WireTestHilos::class);
    }

    /**
     * @param PageAccessLevel $level Access level of the page the frame belongs to
     * @param string $acceptKey Connection the frame goes to
     * @return bool The answer the test was built with
     */
    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }

    /**
     * @param string $page Page name from the subscription mirror
     * @return ?BrowserPageConfig Page metadata, or null when absent
     * @throws PageInternalErrorException When a page or source declaration is malformed
     */
    protected function resolveBrowserPageConfig(string $page): ?BrowserPageConfig
    {
        return $page === self::PAGE ? BrowserPageConfig::fromArray([BrowserConfigKey::SIGNAL => WireTestBrowser::SIGNAL]) : null;
    }

    /**
     * @param string $page Page name from the subscription mirror
     * @return BrowserPageBindings Page table bindings
     */
    protected function resolveBrowserPageBindings(string $page): BrowserPageBindings
    {
        return $page === self::PAGE ? BrowserPageBindings::fromArray([self::TABLE => []]) : BrowserPageBindings::empty();
    }

    /**
     * @param string $browserKey Browser table key
     * @return ?BrowserSourceConfig The declarative table
     */
    protected function resolveBrowserOnlyConfig(string $browserKey): ?BrowserSourceConfig
    {
        if ($browserKey !== self::TABLE) {
            return null;
        }

        return BrowserSourceConfig::fromArray([
            BrowserTableConfigKey::ROWS => [
                [
                    BrowserTableFieldKey::SOURCE => [
                        BrowserSourceKey::TYPE => BrowserSourceType::RT,
                        BrowserSourceKey::KEY => DeclarativeWireTestRtContext::PEOPLE,
                    ],
                    BrowserTableFieldKey::ROW_KEY => 'id',
                    BrowserTableFieldKey::FIELDS => ['id', 'teamRef', 'name', 'online'],
                    BrowserTableFieldKey::COMPUTED => ['badge', 'score'],
                    BrowserTableFieldKey::NOT_PERSONAL => ['online', 'badge'],
                ],
                [
                    BrowserTableFieldKey::SOURCE => [
                        BrowserSourceKey::TYPE => BrowserSourceType::RT,
                        BrowserSourceKey::KEY => DeclarativeWireTestRtContext::TEAMS,
                    ],
                    BrowserTableFieldKey::VIA => ['id' => 'teamRef'],
                    BrowserTableFieldKey::FIELDS => ['id' => 'teamId', 'title'],
                    BrowserTableFieldKey::NOT_PERSONAL => ['title'],
                ],
            ],
        ]);
    }

    /**
     * @param string $browserKey Browser table key
     * @param string $field Computed field name
     * @param int|string $rowKey Logical browser table row key
     * @param string $acceptKey Subscriber accept key
     * @param array<string, string> $pageParams Current page subscription params
     * @param array<string, mixed> $browserParams Resolved table params
     * @param array<string, mixed> $sources Source fragments already built for the row
     * @return mixed Computed browser field value
     */
    protected function computeBrowserField(
        string $browserKey,
        string $field,
        int|string $rowKey,
        string $acceptKey,
        array $pageParams,
        array $browserParams,
        array $sources,
    ): mixed {
        return "{$field}-{$rowKey}";
    }
}

final class DeclarativeWireTestRtContext extends RtContext
{
    public const string PEOPLE = 'adminViewModePeople';

    public const string TEAMS = 'adminViewModeTeams';

    public function configure(): void
    {
        $this->_stateCollections[self::PEOPLE] = DeclarativeWireTestPeopleStates::init();
        $this->setRepresent(self::PEOPLE, DeclarativeWireTestCollection::class);
        $this->_stateCollections[self::TEAMS] = DeclarativeWireTestTeamStates::init();
        $this->setRepresent(self::TEAMS, DeclarativeWireTestCollection::class);
    }

    /**
     * @param string $collection Collection the row goes into
     * @param DeclarativeWireTestState $row Runtime row
     */
    public function add(string $collection, DeclarativeWireTestState $row): void
    {
        $this->_stateCollections[$collection]->add($row);
    }
}

final class DeclarativeWireTestPeopleStates extends RtStates
{
    public const string STATE_CLASS = DeclarativeWireTestState::class;
}

final class DeclarativeWireTestTeamStates extends RtStates
{
    public const string STATE_CLASS = DeclarativeWireTestState::class;
}

final class DeclarativeWireTestState extends RtState
{
    /**
     * @param string $id Row id
     * @param array<string, mixed> $fields The rest of the row
     */
    public function __construct(
        public readonly string $id,
        public readonly array $fields,
    ) {
        parent::__construct();
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @param array<string, mixed> $row Serialized runtime row
     * @return static Runtime row
     */
    public static function fromRow(array $row): static
    {
        $id = (string)$row['id'];
        unset($row['id']);

        return new static($id, $row);
    }

    /**
     * @return array<string, mixed> Runtime row
     */
    public function toArray(): array
    {
        return ['id' => $this->id] + $this->fields;
    }
}

final class DeclarativeWireTestCollection extends RtCollection
{
    protected function createRtItem(RtState $state): RtItem
    {
        return new DeclarativeWireTestItem($state);
    }
}

final class DeclarativeWireTestItem extends RtItem
{
    public function __get(string $name): mixed
    {
        return $this->toArray()[$name] ?? parent::__get($name);
    }

    /**
     * @return array<string, mixed> Runtime row
     */
    public function toArray(): array
    {
        return $this->getState()->toArray();
    }
}

/**
 * A declarative table over one database source whose item carries a field that is no column (P-443).
 */
final class DeclarativeDbWireTestBrowser extends BrowserContext
{
    public const string PAGE = WireTestAdminPage::PAGE;

    public const string TABLE = 'adminViewModeDeclarativeBadges';

    /**
     * @param bool $viewer What the one question answers
     */
    public function __construct(private readonly bool $viewer)
    {
        parent::__construct();
        $this->bindHilosFacade(WireTestHilos::class);
    }

    /**
     * @param PageAccessLevel $level Access level of the page the frame belongs to
     * @param string $acceptKey Connection the frame goes to
     * @return bool The answer the test was built with
     */
    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }

    /**
     * @return ?PiiRegistry The holder is personal, the id is not
     */
    protected function viewerPiiRegistry(): ?PiiRegistry
    {
        return new PiiRegistry(
            [0 => [DeclarativeDbWireTestEntity::_table => ['holder' => AnonymizationStrategy::FAKE_NAME]]],
            [0 => [DeclarativeDbWireTestEntity::_table => ['id']]],
        );
    }

    /**
     * @param string $page Page name from the subscription mirror
     * @return ?BrowserPageConfig Page metadata, or null when absent
     * @throws PageInternalErrorException When a page or source declaration is malformed
     */
    protected function resolveBrowserPageConfig(string $page): ?BrowserPageConfig
    {
        return $page === self::PAGE ? BrowserPageConfig::fromArray([BrowserConfigKey::SIGNAL => WireTestBrowser::SIGNAL]) : null;
    }

    /**
     * @param string $page Page name from the subscription mirror
     * @return BrowserPageBindings Page table bindings
     */
    protected function resolveBrowserPageBindings(string $page): BrowserPageBindings
    {
        return $page === self::PAGE ? BrowserPageBindings::fromArray([self::TABLE => []]) : BrowserPageBindings::empty();
    }

    /**
     * @param string $browserKey Browser table key
     * @return ?BrowserSourceConfig The declarative table
     */
    protected function resolveBrowserOnlyConfig(string $browserKey): ?BrowserSourceConfig
    {
        if ($browserKey !== self::TABLE) {
            return null;
        }

        return BrowserSourceConfig::fromArray([
            BrowserTableConfigKey::ROWS => [
                [
                    BrowserTableFieldKey::SOURCE => [
                        BrowserSourceKey::TYPE => BrowserSourceType::DB,
                        BrowserSourceKey::KEY => DeclarativeDbWireTestDbContext::BADGES,
                    ],
                    BrowserTableFieldKey::ROW_KEY => DeclarativeDbWireTestObject::id,
                    BrowserTableFieldKey::FIELDS => [
                        DeclarativeDbWireTestObject::id,
                        DeclarativeDbWireTestObject::holder,
                        DeclarativeDbWireTestObject::rank,
                    ],
                    BrowserTableFieldKey::NOT_PERSONAL => [DeclarativeDbWireTestObject::holder, DeclarativeDbWireTestObject::rank],
                ],
            ],
        ]);
    }
}

final class DeclarativeDbWireTestDbContext extends HilosDbContext
{
    public const string BADGES = 'adminViewModeBadges';

    public function configure(): void
    {
        $this->_objectCollections[self::BADGES] = DeclarativeDbWireTestObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $this->setRepresent(self::BADGES, DeclarativeDbWireTestCollection::class);
    }
}

/**
 * Entity fixture answering out of an in-test table, so a database source is read without a database.
 */
final class DeclarativeDbWireTestEntity extends Entity
{
    public const string _table = 'admin_view_mode_badge';
    public const string _primary = 'id';
    public const array _columns = ['id', 'holder'];
    public const array _types = ['id' => 'integer', 'holder' => 'string'];

    public ?int $id = null;
    public ?string $holder = null;

    /** @var list<array<string, mixed>> Rows the fake table holds */
    private static array $rows = [];

    /**
     * @param list<array<string, mixed>> $rows Rows the fake table holds from now on
     */
    public static function reset(array $rows): void
    {
        self::$rows = $rows;
    }

    /**
     * @param array<string, mixed>|string $filters Column => value pairs; one pair at most is understood
     * @param array<int, mixed>|string $filtersParam Unused; the fake table understands no IN clause
     * @param array<string, string>|string $orderBy Unused; the fake table has one order
     * @param int $limit Unused; the fake table answers whole
     * @param int $offset Unused; the fake table answers whole
     * @return EntityCollection Matching entities keyed by primary key
     */
    public static function get(
        array|string $filters = [],
        array|string $filtersParam = [],
        array|string $orderBy = [],
        int $limit = TableConstants::NO_LIMIT,
        int $offset = 0,
    ): EntityCollection {
        return self::matching(is_array($filters) ? $filters : []);
    }

    /**
     * @param mixed $id Primary key value
     * @return ?static Entity carrying that key, or null when the fake table has no such row
     */
    public static function getById(mixed $id): ?static
    {
        return self::matching([self::_primary => $id])->first();
    }

    /**
     * @param array<string, mixed>|string $filters Column => value pairs; one pair at most is understood
     * @param array<int, mixed>|string $filtersParam Unused; the fake table understands no IN clause
     * @return int How many rows match
     */
    public static function count(array|string $filters = [], array|string $filtersParam = []): int
    {
        return self::matching(is_array($filters) ? $filters : [])->count();
    }

    /**
     * @param array<string, mixed> $filters Column => value pairs; one pair at most is understood
     * @return EntityCollection Matching entities keyed by primary key
     */
    private static function matching(array $filters): EntityCollection
    {
        $collection = EntityCollection::empty();
        foreach (self::$rows as $row) {
            if ($filters !== [] && (string) $row[(string) array_key_first($filters)] !== (string) reset($filters)) {
                continue;
            }
            $entity = new self();
            $entity->id = $row['id'];
            $entity->holder = $row['holder'];
            $entity->flushRelated();
            $collection->add($entity, (string) $row['id']);
        }

        return $collection;
    }
}

/**
 * Object fixture with a field the entity has no column for: the rank is worked out of the holder.
 *
 * @property-read ?int $id
 * @property-read ?string $holder
 * @property-read string $rank
 */
final class DeclarativeDbWireTestObject extends Object_
{
    public const string ENTITY_CLASS = DeclarativeDbWireTestEntity::class;
    public const string id = 'id';
    public const string holder = 'holder';
    public const string rank = 'rank';

    /**
     * @param string $property Property name (id, holder, rank)
     * @return mixed Property value
     * @throws HilosException When the property is no field of this fixture
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            self::id => $this->entity->id,
            self::holder => $this->entity->holder,
            self::rank => 'rank-of-' . $this->entity->holder,
            default => parent::__get($property),
        };
    }
}

final class DeclarativeDbWireTestObjects extends Objects
{
    public const string OBJECT_CLASS = DeclarativeDbWireTestObject::class;
    public const string COLLECTION_KEY = DeclarativeDbWireTestDbContext::BADGES;
}

final class DeclarativeDbWireTestCollection extends DbCollection
{
    public const string DB_ITEM_CLASS = DeclarativeDbWireTestItem::class;
    public const string OBJECT_COLLECTION_CLASS = DeclarativeDbWireTestObjects::class;
}

/**
 * @extends DbItem<DeclarativeDbWireTestObject>
 */
final class DeclarativeDbWireTestItem extends DbItem
{
    /**
     * @param string $name Property name (id, holder, rank)
     * @return mixed Property value
     * @throws HilosException Whatever the inherited getter raises
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            DeclarativeDbWireTestObject::id => $this->_object->id,
            DeclarativeDbWireTestObject::holder => $this->_object->holder,
            DeclarativeDbWireTestObject::rank => $this->_object->rank,
            default => parent::__get($name),
        };
    }
}

/** One open and two closed row keys for the mixed viewer table. */
final class WireSettingVisibilityCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Test catalog */
    public static function getCatalog(): array
    {
        return [
            'alpha' => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 'Olena',
                SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
            ],
            'beta' => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 'Anna',
            ],
            'gamma' => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_STRING,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 'Petro',
            ],
        ];
    }
}
