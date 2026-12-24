<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserPageBindings;
use Hilos\Core\Browser\Config\BrowserPageConfig;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\Definition\SelfSnapshotTable;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\DTO\TableFacetCountDTO;
use Hilos\Core\Table\DTO\TableFacetCountsSignalData;
use Hilos\Core\Table\DTO\TableProgressDTO;
use Hilos\Core\Table\DTO\TableProgressSignalData;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\DTO\TableWindowRefusedSignalData;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableFacetTally;
use Hilos\Core\Table\TableProgressScope;
use Hilos\Core\Table\TableWindowRefusalCode;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\TableRefusalRuntime as StateTableRefusalRuntime;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the first window a page subscription answers with (HIL-642).
 *
 * A viewport table used to be skipped by the subscription snapshot entirely and to arrive one
 * round trip later, in reply to the client's own viewport frame. Now the subscription answers
 * with it, in a section of its own, and the window is opened on the server before the answer
 * leaves — which is what gives a live change born between the two something to be addressed to.
 */
final class BrowserContextSubscribeWindowTest extends TestCase
{
    private ?RtContext $previousRt = null;

    public function setUp(): void
    {
        parent::setUp();

        $this->previousRt = Hilos::$rt;
    }

    public function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(StateTableRefusalRuntime::RT_ITEM);
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = null;
        Hilos::$table = null;

        parent::tearDown();
    }

    public function testSubscribingAnswersWithTheFirstWindowInASectionOfItsOwn(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PAGE,
            'ak-1',
            new PageRouteParams([]),
        );

        $window = self::windowOf($snapshot, SubscribeWindowUnitTable::TABLE);
        $this->assertIsObject($window[TableWindowDescriptorDTO::FILTER]);
        $this->assertSame([], (array) $window[TableWindowDescriptorDTO::FILTER]);
        $this->assertStringContainsString('"filter":{}', json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR));
        unset($window[TableWindowDescriptorDTO::FILTER]);
        $this->assertSame(
            [
                TableWindowSignalData::rows => [
                    [
                        PagePayload::rowKey => 'a',
                        PagePayload::slots => [SubscribeWindowUnitTable::SLOT => ['key' => 'a', 'label' => 'Alpha']],
                    ],
                    [
                        PagePayload::rowKey => 'b',
                        PagePayload::slots => [SubscribeWindowUnitTable::SLOT => ['key' => 'b', 'label' => 'Beta']],
                    ],
                ],
                TableWindowDescriptorDTO::SORT => [
                    [TableSortDTO::FIELD => 'key', TableSortDTO::DIRECTION => TableConstants::ORDER_ASC],
                ],
                TableWindowSignalData::limit => 2,
                TableWindowSignalData::totalCount => 3,
                TableWindowSignalData::totalExact => true,
                TableWindowSignalData::hasRowsBefore => false,
                TableWindowSignalData::hasRowsAfter => true,
                TableWindowSignalData::firstAnchor => ['key' => 'a'],
                TableWindowSignalData::lastAnchor => ['key' => 'b'],
                TableWindowSignalData::rowsBefore => 0,
            ],
            $window,
        );
    }

    public function testAColdAnswerSaysTheEdgesOfAWindowItRecordsOnlyOnceItLeaves(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();
        $page = SubscribeWindowUnitBrowserContext::PAGE;
        $request = new WebSocketPageSubscribeSignalDTO('ak-1', $page);
        $heldWhileAnswering = null;

        // Answered inside the page's attempt, as the worker answers a socket subscribe: what the
        // answer writes into its window waits there until the page_response leaves the worker.
        $snapshot = Hilos::$sr->withPageAnswerAuthority($request, static function () use ($page, &$heldWhileAnswering): PagePayload {
            $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot($page, 'ak-1', new PageRouteParams([]));
            $heldWhileAnswering = Hilos::$sr->getTableViewport('ak-1', SubscribeWindowUnitTable::TABLE)?->rowIds();
            Hilos::$sr->queueSignal(
                signalSource: new SignalSource(SignalSource::WORKER),
                signalType: new SignalType(SignalTypeConstants::WS_USER),
                signalName: new SignalName(SignalTypeConstants::PAGE_RESPONSE),
                signalData: new WebSocketSignalData(data: new PageResponseSignalData($page, $snapshot), targetAcceptKey: 'ak-1'),
            );

            return $snapshot;
        });
        Hilos::$sr->subscribeToPage($page, $request);

        // The window had recorded nothing when its section was put together, and the section says
        // what the window says once it has: rows a and b of three, so one more stands after them.
        $window = self::windowOf($snapshot, SubscribeWindowUnitTable::TABLE);
        $this->assertSame([], $heldWhileAnswering);
        $this->assertFalse($window[TableWindowSignalData::hasRowsBefore]);
        $this->assertTrue($window[TableWindowSignalData::hasRowsAfter]);

        $this->assertSame(SignalTypeConstants::PAGE_RESPONSE, Hilos::$sr->getNextQueuedSignal()?->signalName->getName());
        $recorded = Hilos::$sr->getTableViewport('ak-1', SubscribeWindowUnitTable::TABLE);
        $this->assertSame(['a', 'b'], $recorded?->rowIds());
        $this->assertFalse($recorded->windowHasRowsBefore());
        $this->assertTrue($recorded->windowHasRowsAfter());
    }

    public function testASubscriptionThatReportsNoWindowTakesTheSizeAndOrderTheTableDeclares(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PAGE,
            'ak-1',
            new PageRouteParams([]),
        );

        // The cold entry: nothing was reported and nothing is held, so what the table says
        // about its own first window is the whole answer.
        $viewport = Hilos::$sr->getTableViewport('ak-1', SubscribeWindowUnitTable::TABLE);
        $this->assertNotNull($viewport);
        $this->assertSame(2, $viewport->limit);
        $this->assertSame([], $viewport->filter);
        $this->assertSame('key', $viewport->sort?->last()->field);
        $this->assertSame(['a', 'b'], $viewport->rowIds());
    }

    public function testAColdWindowTakesItsPresetFromTheSameTypedRouteParams(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();
        $params = new PageRouteParams(['label' => 'Beta']);

        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PRESET_PAGE, 'ak-1', $params,
        );

        $table = Hilos::$table->get(SubscribeWindowPresetTable::TABLE);
        $this->assertSame($params, $table->receivedParams);
        $viewport = Hilos::$sr->getTableViewport('ak-1', SubscribeWindowPresetTable::TABLE);
        $this->assertNotNull($viewport);
        $this->assertSame(['label' => 'Beta'], $viewport->filter);
        $this->assertSame(2, $viewport->limit);
        $this->assertSame('key', $viewport->sort?->last()->field);
        $this->assertSame(['b'], $viewport->rowIds());
        $this->assertSame(
            ['label' => 'Beta'],
            (array) self::windowOf($snapshot, SubscribeWindowPresetTable::TABLE)[TableWindowDescriptorDTO::FILTER],
        );
        $this->assertSame(1, self::windowOf($snapshot, SubscribeWindowPresetTable::TABLE)[TableWindowSignalData::totalCount]);
        $this->assertArrayHasKey(SubscribeWindowUnitTable::TABLE, $snapshot->windows);
        $this->assertSame([], $snapshot->refusedWindows);
    }

    public function testReportedFiltersAndBoundariesPrecedeTheRoutePresetAndTheHeldWindow(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();
        Hilos::$sr->setTableViewport('ak-1', new TableViewportSubscription(
            tableKey: SubscribeWindowPresetTable::TABLE, filter: ['label' => 'Alpha'], limit: 2,
        ));
        Hilos::$sr->reportTableWindows('ak-1', [
            SubscribeWindowPresetTable::TABLE => new TableWindowDescriptorDTO(
                filter: ['label' => 'Gamma'],
                sort: TableSortOrderDTO::of(new TableSortDTO('key', TableConstants::ORDER_DESC)),
                limit: 1,
                pageIndex: 0,
            ),
        ]);

        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PRESET_PAGE, 'ak-1', new PageRouteParams([]),
        );

        $viewport = Hilos::$sr->getTableViewport('ak-1', SubscribeWindowPresetTable::TABLE);
        $this->assertNotNull($viewport);
        $this->assertSame(['label' => 'Gamma'], $viewport->filter);
        $this->assertSame(1, $viewport->limit);
        $this->assertSame(0, $viewport->pageIndex);
        $this->assertSame(TableConstants::ORDER_DESC, $viewport->sort?->last()->direction);
        $this->assertSame(['c'], $viewport->rowIds());
        $this->assertNull(Hilos::$table->get(SubscribeWindowPresetTable::TABLE)->receivedParams);
        $this->assertSame(
            ['label' => 'Gamma'],
            (array) self::windowOf($snapshot, SubscribeWindowPresetTable::TABLE)[TableWindowDescriptorDTO::FILTER],
        );
    }

    public function testAHeldDescriptorKeepsItsFilterSizeOrderAndBoundary(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();
        $held = new TableViewportSubscription(
            tableKey: SubscribeWindowPresetTable::TABLE,
            filter: ['label' => 'Alpha'],
            sort: TableSortOrderDTO::of(new TableSortDTO('key', TableConstants::ORDER_DESC)),
            limit: 1,
            pageIndex: 0,
        );
        Hilos::$sr->setTableViewport('ak-1', $held);

        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PRESET_PAGE, 'ak-1', new PageRouteParams([]),
        );

        $this->assertSame($held, Hilos::$sr->getTableViewport('ak-1', SubscribeWindowPresetTable::TABLE));
        $this->assertSame(['label' => 'Alpha'], $held->filter);
        $this->assertSame(1, $held->limit);
        $this->assertSame(0, $held->pageIndex);
        $this->assertSame(TableConstants::ORDER_DESC, $held->sort?->last()->direction);
        $this->assertSame(['a'], $held->rowIds());
        $this->assertNull(Hilos::$table->get(SubscribeWindowPresetTable::TABLE)->receivedParams);
        $this->assertSame(
            ['label' => 'Alpha'],
            (array) self::windowOf($snapshot, SubscribeWindowPresetTable::TABLE)[TableWindowDescriptorDTO::FILTER],
        );
    }

    public function testAFailedPresetDeclarationRefusesOnlyItsWindowAndKeepsTheDebt(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        ob_start();
        try {
            $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
                SubscribeWindowUnitBrowserContext::PRESET_PAGE, 'ak-1', new PageRouteParams([]),
            );
        } finally {
            $logged = (string) ob_get_clean();
        }

        $this->assertStringContainsString('failed to declare its window', $logged);
        $this->assertArrayHasKey(SubscribeWindowUnitTable::TABLE, $snapshot->windows);
        $this->assertArrayNotHasKey(SubscribeWindowPresetTable::TABLE, $snapshot->windows);
        $this->assertSame(
            [TableWindowRefusedSignalData::errorCode => TableWindowRefusalCode::INTERNAL_ERROR],
            self::refusalOf($snapshot, SubscribeWindowPresetTable::TABLE),
        );
        $this->assertTrue(Hilos::$sr->isTableWindowOwed('ak-1', SubscribeWindowPresetTable::TABLE));
        Hilos::$sr->subscribeToPage(
            SubscribeWindowUnitBrowserContext::PRESET_PAGE,
            new WebSocketPageSubscribeSignalDTO('ak-1', SubscribeWindowUnitBrowserContext::PRESET_PAGE),
        );
        $this->assertTrue(Hilos::$sr->isTableWindowOwed('ak-1', SubscribeWindowPresetTable::TABLE));
        $recovered = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PRESET_PAGE, 'ak-1', new PageRouteParams(['label' => 'Beta']),
        );
        $this->assertArrayHasKey(SubscribeWindowPresetTable::TABLE, $recovered->windows);
        $this->assertFalse(Hilos::$sr->isTableWindowOwed('ak-1', SubscribeWindowPresetTable::TABLE));
    }

    public function testAReportedDescriptorBeatsWhatTheTableDeclares(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();
        Hilos::$sr->reportTableWindows('ak-1', [
            SubscribeWindowUnitTable::TABLE => new TableWindowDescriptorDTO(
                sort: TableSortOrderDTO::of(new TableSortDTO('key', TableConstants::ORDER_DESC)),
                limit: 1,
            ),
        ]);

        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PAGE,
            'ak-1',
            new PageRouteParams([]),
        );

        // A tab coming back after a broken socket is the only side that still remembers what
        // was on the screen, so what it reports outranks the table's own declaration.
        $window = self::windowOf($snapshot, SubscribeWindowUnitTable::TABLE);
        $this->assertSame(1, $window[TableWindowSignalData::limit]);
        $this->assertSame(['c'], array_column($window[TableWindowSignalData::rows], PagePayload::rowKey));
    }

    public function testBothAnswersAndRecordKeepSourceOrderWhenTheRequestedFieldIsAbsent(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(array_reverse(self::threeRows()));
        Hilos::$table->configure();
        $browser = new SubscribeWindowUnitBrowserContext();
        $browser->bindHilosFacade(SubscribeWindowUnitHilos::class);
        $key = SubscribeWindowUnitTable::TABLE;
        $page = SubscribeWindowUnitBrowserContext::PAGE;
        $order = TableSortOrderDTO::of(new TableSortDTO('oldLabel'));
        $request = new WebSocketPageSubscribeSignalDTO('ak-1', $page);
        Hilos::$sr->subscribeToPage($page, $request);
        Hilos::$sr->reportTableWindows('ak-1', [$key => new TableWindowDescriptorDTO(sort: $order, limit: 2)]);

        $payload = $browser->buildSubscribeSnapshot($page, 'ak-1', new PageRouteParams([]));
        $window = self::windowOf($payload, $key);
        $record = Hilos::$sr->getTableViewport('ak-1', $key);
        self::assertNotNull($record);
        self::assertTrue($browser->sendTableWindow($page, 'ak-1', $record, 'source-order'));
        $reply = Hilos::$sr->getNextQueuedSignal()?->data->data;
        self::assertInstanceOf(TableWindowSignalData::class, $reply);
        $frame = $reply->toArray();
        foreach ([TableWindowDescriptorDTO::SORT, TableWindowSignalData::rows, TableWindowSignalData::lastAnchor,
            TableWindowSignalData::hasRowsBefore, TableWindowSignalData::hasRowsAfter] as $field) {
            self::assertSame($window[$field], $frame[$field]);
        }

        self::assertSame([], $window[TableWindowDescriptorDTO::SORT]);
        self::assertSame(['c', 'b'], $record->rowIds());
        self::assertSame(['key' => 'b'], $window[TableWindowSignalData::lastAnchor]);
        self::assertSame($order, $record->sort);
        self::assertNull($record->appliedSort());
        self::assertSame(['c' => null, 'b' => null], $record->rowAnchors());
    }

    public function testTheWindowIsOnTheRegistryBeforeTheAnswerLeaves(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PAGE,
            'ak-1',
            new PageRouteParams([]),
        );

        // The whole point of opening the window here rather than on the client's first frame:
        // a change born between the subscription and the first render has an address only if
        // the window already exists when the answer goes out - and the answer is the page's to
        // send, after this part is built, so nothing of it is on the wire yet (HIL-1236).
        $this->assertSame(['a', 'b'], Hilos::$sr->getTableViewport('ak-1', SubscribeWindowUnitTable::TABLE)?->rowIds());
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testAPageWithNoViewportTableCarriesNoWindowsSection(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::OTHER_PAGE,
            'ak-1',
            new PageRouteParams([]),
        );

        $this->assertTrue($snapshot->isEmpty());
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testTheWindowCarriesTheWorkRunningOnItsTable(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows(), [
            new TableProgressDTO(TableProgressScope::Row, 'backup-17', 'a', 3, 11),
            new TableProgressDTO(TableProgressScope::Table, 'nightly', null, 34, 120, false, ['title' => 'Nightly']),
        ]);
        Hilos::$table->configure();

        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PAGE,
            'ak-1',
            new PageRouteParams([]),
        );

        // A tab opening in the middle of a run sees the bars with its first window, rather than
        // at the next stir of a source - which for work reporting a phase at a time is minutes.
        $window = self::windowOf($snapshot, SubscribeWindowUnitTable::TABLE);
        $this->assertSame(
            [
                [
                    TableProgressDTO::scope => TableProgressScope::Row->value,
                    TableProgressDTO::progressKey => 'backup-17',
                    TableProgressDTO::current => 3,
                    TableProgressDTO::rowKey => 'a',
                    TableProgressDTO::total => 11,
                ],
                [
                    TableProgressDTO::scope => TableProgressScope::Table->value,
                    TableProgressDTO::progressKey => 'nightly',
                    TableProgressDTO::current => 34,
                    TableProgressDTO::total => 120,
                    TableProgressDTO::detail => ['title' => 'Nightly'],
                ],
            ],
            $window[TableProgressSignalData::progress],
        );
    }

    public function testATableWithNothingRunningCarriesNoProgressKeyAtAll(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PAGE,
            'ak-1',
            new PageRouteParams([]),
        );

        // Absent rather than empty: an empty list would reach the wire as a JSON array where
        // every other bar-carrying answer has a list of objects.
        $this->assertArrayNotHasKey(
            TableProgressSignalData::progress,
            self::windowOf($snapshot, SubscribeWindowUnitTable::TABLE),
        );
    }

    public function testATableThatCannotNameItsWorkKeepsItsRowsAndLosesItsBars(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows(), [], true);
        Hilos::$table->configure();

        ob_start();
        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PAGE,
            'ak-1',
            new PageRouteParams([]),
        );
        $logged = (string) ob_get_clean();

        // Narrower than the window's containment, and deliberately so: by then there is a
        // window worth showing, and a refusal over the bars must not cost the subscriber the
        // whole page.
        $this->assertStringContainsString('Browser window skipped the work', $logged);
        $window = self::windowOf($snapshot, SubscribeWindowUnitTable::TABLE);
        $this->assertArrayNotHasKey(TableProgressSignalData::progress, $window);
        $this->assertCount(2, $window[TableWindowSignalData::rows]);
        $this->assertIsObject($window[TableWindowDescriptorDTO::FILTER]);
        $this->assertSame([], (array) $window[TableWindowDescriptorDTO::FILTER]);
        $this->assertStringContainsString('"filter":{}', json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testATableThatCannotBuildItsWindowGoesIntoRefusedWindows(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        ob_start();
        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::REFUSING_PAGE,
            'ak-1',
            new PageRouteParams([]),
        );
        $logged = (string) ob_get_clean();

        $this->assertStringContainsString('Browser window skipped a table', $logged);
        $this->assertArrayNotHasKey(SubscribeWindowRefusingTable::TABLE, $snapshot->windows);
        $this->assertSame(
            [TableWindowRefusedSignalData::errorCode => TableWindowRefusalCode::INTERNAL_ERROR],
            self::refusalOf($snapshot, SubscribeWindowRefusingTable::TABLE),
        );
    }

    /**
     * A table in `refusedWindows` stays owed, and the subscription recorded after the answer
     * does not drop the debt the answer just set.
     */
    public function testARefusedTableStaysOwedThroughTheSubscriptionAfterTheAnswer(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        ob_start();
        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::REFUSING_PAGE,
            'ak-1',
            new PageRouteParams([]),
        );
        ob_end_clean();

        $this->assertArrayNotHasKey(SubscribeWindowRefusingTable::TABLE, $snapshot->windows);
        $this->assertArrayHasKey(SubscribeWindowRefusingTable::TABLE, $snapshot->refusedWindows);
        $this->assertTrue(Hilos::$sr->isTableWindowOwed('ak-1', SubscribeWindowRefusingTable::TABLE));

        Hilos::$sr->subscribeToPage(
            SubscribeWindowUnitBrowserContext::REFUSING_PAGE,
            new WebSocketPageSubscribeSignalDTO('ak-1', SubscribeWindowUnitBrowserContext::REFUSING_PAGE),
        );

        $this->assertTrue(Hilos::$sr->isTableWindowOwed('ak-1', SubscribeWindowRefusingTable::TABLE));
    }

    /**
     * A window that was already owed pays when the subscription builds it into `windows`.
     */
    public function testATableThatWasOwedPaysWhenItsWindowIsBuilt(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();
        Hilos::$sr->oweTableWindow('ak-1', SubscribeWindowUnitTable::TABLE);

        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::PAGE,
            'ak-1',
            new PageRouteParams([]),
        );

        $this->assertArrayHasKey(SubscribeWindowUnitTable::TABLE, $snapshot->windows);
        $this->assertFalse(Hilos::$sr->isTableWindowOwed('ak-1', SubscribeWindowUnitTable::TABLE));
    }

    public function testAPageWithTwoTablesKeepsTheLiveWindowAndRefusesTheBrokenOne(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        ob_start();
        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::MIXED_PAGE,
            'ak-1',
            new PageRouteParams([]),
        );
        ob_end_clean();

        $this->assertArrayHasKey(SubscribeWindowUnitTable::TABLE, $snapshot->windows);
        $this->assertArrayNotHasKey(SubscribeWindowRefusingTable::TABLE, $snapshot->windows);
        $this->assertSame(
            [TableWindowRefusedSignalData::errorCode => TableWindowRefusalCode::INTERNAL_ERROR],
            self::refusalOf($snapshot, SubscribeWindowRefusingTable::TABLE),
        );
        $this->assertArrayNotHasKey(SubscribeWindowUnitTable::TABLE, $snapshot->refusedWindows);
    }

    public function testATableTheTestLeverRefusesGoesIntoRefusedWindowsBesideItsLiveSibling(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();
        // Written outside any agent, as the master writes it in answer to test:table:refuse; the
        // RT sync frame the write queues is drained so the answer is the next frame out.
        Hilos::$rt = new SubscribeWindowUnitRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        RtTruthSourceRegistry::registerDaemon(StateTableRefusalRuntime::RT_ITEM);
        Hilos::$rt->hilosTableRefusalRuntime?->actions->set(SubscribeWindowUnitTable::SIBLING_TABLE);
        while (Hilos::$sr->getNextQueuedSignal() !== null) {
            continue;
        }

        ob_start();
        $snapshot = new SubscribeWindowUnitBrowserContext()->buildSubscribeSnapshot(
            SubscribeWindowUnitBrowserContext::SIBLINGS_PAGE,
            'ak-1',
            new PageRouteParams([]),
        );
        $logged = (string) ob_get_clean();

        // Both tables can build their window; the one the lever names is refused the way a broken
        // one is, and its sibling on the same page answers with its rows as if nothing happened.
        $this->assertStringContainsString('test:table:refuse', $logged);
        $this->assertArrayNotHasKey(SubscribeWindowUnitTable::SIBLING_TABLE, $snapshot->windows);
        $this->assertSame(
            [TableWindowRefusedSignalData::errorCode => TableWindowRefusalCode::INTERNAL_ERROR],
            self::refusalOf($snapshot, SubscribeWindowUnitTable::SIBLING_TABLE),
        );
        $this->assertCount(2, self::windowOf($snapshot, SubscribeWindowUnitTable::TABLE)[TableWindowSignalData::rows]);
        $this->assertArrayNotHasKey(SubscribeWindowUnitTable::TABLE, $snapshot->refusedWindows);
    }

    /**
     * @return list<SubscribeWindowUnitRow> Three rows in the order the table hands them over
     */
    private static function threeRows(): array
    {
        return [
            new SubscribeWindowUnitRow('a', 'Alpha'),
            new SubscribeWindowUnitRow('b', 'Beta'),
            new SubscribeWindowUnitRow('c', 'Gamma'),
        ];
    }

    /**
     * @param PagePayload $snapshot Browser part of a subscription answer
     * @param string $tableKey Table whose window is read out of it
     * @return array<string, mixed> The `windows` entry for that table
     */
    private static function windowOf(PagePayload $snapshot, string $tableKey): array
    {
        self::assertArrayHasKey($tableKey, $snapshot->windows);
        self::assertIsArray($snapshot->windows[$tableKey]);

        return $snapshot->windows[$tableKey];
    }

    /**
     * @param PagePayload $snapshot Browser part of a subscription answer
     * @param string $tableKey Table whose refusal is read out of it
     * @return array<string, mixed> The `refusedWindows` entry for that table
     */
    private static function refusalOf(PagePayload $snapshot, string $tableKey): array
    {
        self::assertArrayHasKey($tableKey, $snapshot->refusedWindows);
        self::assertIsArray($snapshot->refusedWindows[$tableKey]);

        return $snapshot->refusedWindows[$tableKey];
    }

    public function testTheCountsATabReportedAskingForFollowTheAnswerInAFrameOfTheirOwn(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();
        Hilos::$sr->reportTableWindows('ak-1', [
            SubscribeWindowUnitTable::TABLE => new TableWindowDescriptorDTO(
                limit: 2,
                facets: [SubscribeWindowUnitTable::FILTER_LABEL => ['Alpha', 'Delta']],
            ),
        ]);

        $browser = new SubscribeWindowUnitBrowserContext();
        $snapshot = $browser->buildSubscribeSnapshot(SubscribeWindowUnitBrowserContext::PAGE, 'ak-1', new PageRouteParams([]));

        // A tab back from a broken socket is the only side that still knows which options it asked
        // counts beside, and the counts go out after the answer: before it the table has no window.
        // The part is built without them, and the page sends them once its answer is queued.
        $this->assertSame(
            [SubscribeWindowUnitTable::FILTER_LABEL => ['Alpha', 'Delta']],
            Hilos::$sr->getTableFacets('ak-1', SubscribeWindowUnitTable::TABLE),
        );
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
        $browser->sendSnapshotFacetCounts(SubscribeWindowUnitBrowserContext::PAGE, 'ak-1', $snapshot);
        $counts = Hilos::$sr->getNextQueuedSignal();
        $this->assertSame(SignalTypeConstants::TABLE_FACET_COUNTS, $counts?->signalName->getName());
        $this->assertInstanceOf(WebSocketSignalData::class, $counts->data);
        $this->assertInstanceOf(TableFacetCountsSignalData::class, $counts->data->data);
        $options = $counts->data->data->facets->filters[SubscribeWindowUnitTable::FILTER_LABEL][TableConstants::FACET_KEY_OPTIONS];
        $this->assertSame(1, $options['Alpha']->count);
        $this->assertSame(0, $options['Delta']->count);
    }

    public function testASubscriptionThatAskedForNoCountsIsAnsweredWithTheAnswerAlone(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new SubscribeWindowUnitTableContext(self::threeRows());
        Hilos::$table->configure();

        $browser = new SubscribeWindowUnitBrowserContext();
        $snapshot = $browser->buildSubscribeSnapshot(SubscribeWindowUnitBrowserContext::PAGE, 'ak-1', new PageRouteParams([]));
        $browser->sendSnapshotFacetCounts(SubscribeWindowUnitBrowserContext::PAGE, 'ak-1', $snapshot);

        $this->assertArrayHasKey(SubscribeWindowUnitTable::TABLE, $snapshot->windows);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }
}

final class SubscribeWindowUnitBrowserContext extends BrowserContext
{
    public const string PAGE = 'subscribe_window_unit_page';
    public const string OTHER_PAGE = 'subscribe_window_unit_other_page';
    public const string REFUSING_PAGE = 'subscribe_window_unit_refusing_page';
    public const string MIXED_PAGE = 'subscribe_window_unit_mixed_page';
    public const string SIBLINGS_PAGE = 'subscribe_window_unit_siblings_page';
    public const string PRESET_PAGE = 'subscribe_window_unit_preset_page';
    public const string SIGNAL = 'subscribe_window_unit_signal';

    /**
     * Resolves a page config for each of the test pages.
     *
     * @param string $page Page name from the subscription mirror
     * @return ?BrowserPageConfig Page metadata, or null when absent
     * @throws PageInternalErrorException When a page or source declaration is malformed
     */
    protected function resolveBrowserPageConfig(string $page): ?BrowserPageConfig
    {
        if (!in_array($page, [self::PAGE, self::OTHER_PAGE, self::REFUSING_PAGE,
            self::MIXED_PAGE, self::SIBLINGS_PAGE, self::PRESET_PAGE], true)) {
            return null;
        }

        return BrowserPageConfig::fromArray([BrowserConfigKey::SIGNAL => self::SIGNAL]);
    }

    /**
     * Binds the viewport table to the page under test and the refusing one to its own page.
     *
     * @param string $page Page name from the subscription mirror
     * @return BrowserPageBindings Page table bindings
     */
    protected function resolveBrowserPageBindings(string $page): BrowserPageBindings
    {
        return match ($page) {
            self::PAGE => BrowserPageBindings::fromArray([SubscribeWindowUnitTable::TABLE => []]),
            self::REFUSING_PAGE => BrowserPageBindings::fromArray([SubscribeWindowRefusingTable::TABLE => []]),
            self::MIXED_PAGE => BrowserPageBindings::fromArray([
                SubscribeWindowUnitTable::TABLE => [],
                SubscribeWindowRefusingTable::TABLE => [],
            ]),
            self::SIBLINGS_PAGE => BrowserPageBindings::fromArray([
                SubscribeWindowUnitTable::TABLE => [],
                SubscribeWindowUnitTable::SIBLING_TABLE => [],
            ]),
            self::PRESET_PAGE => BrowserPageBindings::fromArray([
                SubscribeWindowPresetTable::TABLE => [],
                SubscribeWindowUnitTable::TABLE => [],
            ]),
            default => BrowserPageBindings::empty(),
        };
    }
}

/** Mounts the same fixture page binding for standalone window requests. */
abstract class SubscribeWindowUnitHilos extends Hilos
{
    public const array PAGE_TABLES = [SubscribeWindowUnitBrowserContext::PAGE => [SubscribeWindowUnitTable::TABLE => []]];
}

final class SubscribeWindowUnitTableContext extends TableContext
{
    /**
     * @param list<SubscribeWindowUnitRow> $rows Snapshot rows the table returns
     * @param list<TableProgressDTO> $progress Bars the table says are running on it
     * @param bool $progressRefuses Whether naming the work refuses instead of answering
     */
    public function __construct(
        private readonly array $rows = [],
        private readonly array $progress = [],
        private readonly bool $progressRefuses = false,
    ) {
    }

    public function configure(): void
    {
        $this->register(
            SubscribeWindowUnitTable::TABLE,
            new SubscribeWindowUnitTable($this->rows, $this->progress, $this->progressRefuses),
        );
        $this->register(SubscribeWindowRefusingTable::TABLE, new SubscribeWindowRefusingTable());
        $this->register(SubscribeWindowUnitTable::SIBLING_TABLE, new SubscribeWindowUnitTable($this->rows));
        $this->register(SubscribeWindowPresetTable::TABLE, new SubscribeWindowPresetTable($this->rows));
    }
}

/**
 * Runtime context of a project that mounts nothing of its own; the table refusal row comes with the framework.
 */
final class SubscribeWindowUnitRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

class SubscribeWindowUnitTable extends TableDefinition implements SelfSnapshotTable
{
    public const string TABLE = 'subscribeWindowUnitTable';

    /** Key the same healthy table is registered under a second time, as a sibling on one page. */
    public const string SIBLING_TABLE = 'subscribeWindowSiblingTable';

    public const string SLOT = 'subscribeWindowUnitRows';

    /** Filter key the fixture counts its rows by. */
    public const string FILTER_LABEL = 'label';

    /**
     * @param list<SubscribeWindowUnitRow> $rows Snapshot rows the table owns
     * @param list<TableProgressDTO> $progress Bars the table says are running on it
     * @param bool $progressRefuses Whether naming the work refuses instead of answering
     */
    public function __construct(
        private readonly array $rows = [],
        private readonly array $progress = [],
        private readonly bool $progressRefuses = false,
    ) {
        parent::__construct();
    }

    /**
     * @return list<TableProgressDTO> Bars the fixture was built with
     * @throws InvalidFormatException When the fixture was told to refuse the question
     */
    public function progressSnapshot(): array
    {
        if ($this->progressRefuses) {
            throw new InvalidFormatException('This table cannot name its work');
        }

        return $this->progress;
    }

    /**
     * @return int Two rows, so that a window smaller than the set is visible in the answer
     */
    public function windowSize(): int
    {
        return 2;
    }

    /**
     * @return ?TableSortOrderDTO First window ordered by key ascending
     */
    public function defaultSort(): ?TableSortOrderDTO
    {
        return TableSortOrderDTO::of(new TableSortDTO('key'));
    }

    /**
     * Counts the injected rows by label.
     *
     * @param TableQueryDTO $query Window query whose filters describe the set
     * @param array<string, list<int|float|string|bool>> $wanted Options to count, by filter key
     * @return array<string, array{any: TableFacetCountDTO, options: array<array-key, TableFacetCountDTO>}> Counts by filter key
     */
    public function facetCounts(TableQueryDTO $query, array $wanted): ?array
    {
        return TableFacetTally::forFilters(
            $query,
            array_intersect_key($wanted, [self::FILTER_LABEL => true]),
            fn(TableQueryDTO $set): TableFacetCountDTO => new TableFacetCountDTO(
                count(array_filter(
                    $this->rows,
                    static fn(SubscribeWindowUnitRow $row): bool => !array_key_exists(self::FILTER_LABEL, $set->filter)
                        || $set->filter[self::FILTER_LABEL] === $row->toArray()[self::FILTER_LABEL],
                )),
                true,
            ),
        );
    }

    /**
     * No source-change reaction in this fixture.
     *
     * @param SourceChange $change Source change (unused)
     * @return ?TableRowMutationDTO Always null
     */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        return null;
    }

    /**
     * Serializes a row into its internal browser-row envelope.
     *
     * @param AbstractTableRow $row Self-snapshot row
     * @return array{rowKey: int|string, sources: array<string, mixed>} Internal browser-row envelope
     * @throws TableRowKeyMissingException When the row is a placeholder and carries no key
     */
    public function browserRow(AbstractTableRow $row): array
    {
        return [
            BrowserPageSignalData::rowKey => $row->requireRowKey(),
            BrowserPageSignalData::sources => [self::SLOT => $row->toArray()],
        ];
    }

    /**
     * Configures the row class so makeRows rebuilds typed rows from the filter output.
     */
    protected function init(): void
    {
        $this->setRowClass(SubscribeWindowUnitRow::class);
    }

    /**
     * Applies the in-memory filter to the injected rows.
     *
     * @param TableQueryDTO $query Window query parameters
     * @return TableSnapshotDTO Windowed snapshot
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        $rows = array_map(static fn(SubscribeWindowUnitRow $row): array => $row->toArray(), $this->rows);
        if (array_key_exists(self::FILTER_LABEL, $query->filter)) {
            $rows = array_values(array_filter(
                $rows,
                static fn(array $row): bool => $row[self::FILTER_LABEL] === $query->filter[self::FILTER_LABEL],
            ));
        }

        return $this->filterInMemory($rows, $query);
    }
}

/** Route-scoped fixture that refuses a cold entry without its required label. */
final class SubscribeWindowPresetTable extends SubscribeWindowUnitTable
{
    public const string TABLE = 'subscribeWindowPresetTable';

    public ?PageRouteParams $receivedParams = null;

    /**
     * @param PageRouteParams $params Typed route params from this subscription
     * @return array<string, mixed> Label preset without source reads
     */
    public function defaultFilter(PageRouteParams $params): array
    {
        $this->receivedParams = $params;

        return [self::FILTER_LABEL => $params->requireString(self::FILTER_LABEL)];
    }
}

/**
 * Table whose window build refuses, standing for a source that cannot be read at subscribe time.
 */
final class SubscribeWindowRefusingTable extends TableDefinition implements SelfSnapshotTable
{
    public const string TABLE = 'subscribeWindowRefusingTable';

    /**
     * No source-change reaction in this fixture.
     *
     * @param SourceChange $change Source change (unused)
     * @return ?TableRowMutationDTO Always null
     */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        return null;
    }

    /**
     * Never reached: the window build refuses first.
     *
     * @param AbstractTableRow $row Self-snapshot row
     * @return array{rowKey: int|string, sources: array<string, mixed>} Internal browser-row envelope
     * @throws TableRowKeyMissingException When the row is a placeholder and carries no key
     */
    public function browserRow(AbstractTableRow $row): array
    {
        return [
            BrowserPageSignalData::rowKey => $row->requireRowKey(),
            BrowserPageSignalData::sources => [],
        ];
    }

    /**
     * @param TableQueryDTO $query Window query parameters
     * @return TableSnapshotDTO Never returned
     * @throws InvalidFormatException Always, standing for a source that refuses its read
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        throw new InvalidFormatException('This table cannot read its rows');
    }
}

final class SubscribeWindowUnitRow extends AbstractTableRow
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
    ) {
    }

    public function getRowKey(): string
    {
        return $this->key;
    }

    /**
     * @return string Payload key the row key travels under
     */
    public static function keyField(): string
    {
        return 'key';
    }

    /**
     * @return array<string, mixed> Row fields
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
        ];
    }

    /**
     * @param array<string, mixed> $data Source data
     * @return static Row instance
     * @throws InvalidFormatException When the payload is missing a field the row is built from
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, 'key'),
            self::requireString($data, 'label'),
        );
    }
}
