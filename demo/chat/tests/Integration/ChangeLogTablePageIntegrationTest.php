<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Tests\Fixtures\ChatPageRuntime;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Database\Database;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\Chat\Tables\ChatTableContext;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\Exception\PageResourceNotFoundException;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Tables\ChangeLog\HilosChangeLogTableParts;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTableRow;
use Hilos\Core\Table\TableConstants;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;

/** One live table's section answers admin and viewer alike, follows an address change, and refuses an unknown name. */
final class ChangeLogTablePageIntegrationTest extends IntegrationTestCase
{
    private const string TEST_AGENT = 'change-log-table-page-test';
    private const string ADMIN = 'change-log-table-admin';
    private const string VIEWER = 'change-log-table-viewer';
    private const string BOT_NAME = 'Change log table bot';

    private const array JOURNAL_CLEANUP_ORDER = [
        'hilos_change_log_value', 'hilos_change_log_change', 'hilos_change_log',
        'hilos_change_log_receipt', 'hilos_change_log_field', 'hilos_change_log_table',
    ];

    private PageSignalRouter $router;

    /** @var array<string, int> Journal row-number high water marks */
    private array $baseline = [];

    private ?TriggerFixtureState $triggerFixture = null;

    private bool $triggerInstallationStarted = false;

    /** @var list<array<string, mixed>> Triggers present before the test */
    private array $originalTriggers = [];

    /** @var list<int> Fixture session ids */
    private array $sessionIds = [];

    /** @var list<int> Fixture person ids */
    private array $userIds = [];

    /** @var list<int> Fixture bot ids */
    private array $botIds = [];

    private ?ChatPageRuntime $runtime = null;

    /** Initializes the real browser context, the subscription dispatcher, and one admin connection. */
    protected function setUp(): void
    {
        $this->runtime = new ChatPageRuntime();
        parent::setUp();
        $this->runtime->open(self::TEST_AGENT, new ChatSignalRouter(), self::INTEGRATION_WRITER);
        $this->triggerFixture = new TriggerFixtureState();
        $this->router = new PageSignalRouter(
            new HilosPageFactory(new DemoHilosChangeLogAgent(), Hilos::class),
            new ActionRouteConfig(Hilos::getPageActionRoutes()),
        );
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        $this->originalTriggers = TriggerCatalog::read();
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (self::JOURNAL_CLEANUP_ORDER as $table) {
            Database::sql("SELECT COALESCE(MAX(`id`), 0) AS `id` FROM {$database}.`{$table}`");
            $this->baseline[$table] = (int)Database::field('id');
        }
        $this->triggerInstallationStarted = true;
        JournalTriggerInstaller::apply();
        $this->connect(self::ADMIN, 'Change log table admin', true);
    }

    /** Removes fixture people, sessions, bots, and journal rows, restoring the original triggers. */
    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                if (!$this->triggerInstallationStarted) {
                    return;
                }
                $rows = [];
                $rows[] = static fn () => TriggerCatalog::replace([]);
                foreach ($this->botIds as $id) {
                    $rows[] = static fn () => Database::sqlRun('DELETE FROM `bot` WHERE `id` = ?', [$id]);
                }
                foreach ($this->sessionIds as $id) {
                    $rows[] = static fn () => Database::sqlRun('DELETE FROM `hilos_session` WHERE `id` = ?', [$id]);
                }
                foreach ($this->userIds as $id) {
                    $rows[] = static fn () => Database::sqlRun('DELETE FROM `hilos_user` WHERE `id` = ?', [$id]);
                }
                TriggerFixtureState::cleanUpJournal($this->baseline, ...$rows);
            },
            fn () => $this->triggerFixture?->restoreAfter($this->triggerInstallationStarted
                ? fn () => TriggerCatalog::replace($this->originalTriggers)
                : null),
            fn () => parent::tearDown(),
            fn () => $this->runtime?->close(),
        );
    }

    /** A journaled project table answers its activity, column placement, and service and incoming triggers. */
    public function testJournaledProjectTableSection(): void
    {
        Database::sql('INSERT INTO `bot` (`name`) VALUES (?)', [self::BOT_NAME], index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        $this->botIds[] = Database::lastInsertId(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $summary = Hilos::$db->changeLogTables->sectionTable('bot')?->summary;
        self::assertNotNull($summary?->lastChangeAt);
        self::assertGreaterThanOrEqual(1, $summary->changesLast24h);

        $section = $this->subscribe(self::ADMIN, 'bot')->payload->data[ChangeLogTablePage::SECTION];
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $section['lastChangeAt']);
        self::assertSame([
            'name' => 'bot',
            'owner' => 'project',
            'journaled' => true,
            'changesLast24h' => $summary->changesLast24h,
            'lastChangeAt' => HilosChangeLogTableParts::displayTime($summary->lastChangeAt),
            'columns' => [
                self::column('id', 'int', 'record_key', null),
                self::column('name', 'varchar', 'value', 'inline'),
                self::column('description', 'text', 'value', 'long'),
                self::column('style', 'varchar', 'value', 'inline'),
                self::column('topics', 'text', 'value', 'long'),
                self::column('personality', 'text', 'value', 'long'),
                self::column('active', 'tinyint', 'value', 'inline'),
                self::column('reaction_delay_min', 'int', 'value', 'inline'),
                self::column('reaction_delay_max', 'int', 'value', 'inline'),
                self::column('reaction_chance', 'tinyint', 'value', 'inline'),
                self::column('topic_match_required', 'tinyint', 'value', 'inline'),
                self::column('cooldown_after_message', 'int', 'value', 'inline'),
                self::column('priority', 'int', 'value', 'inline'),
                self::column('message_count', 'int', 'trig', 'inline'),
            ],
            'triggers' => [
                [
                    'name' => 'hilos_cl_bot_after_insert', 'owner' => 'service', 'timing' => 'AFTER', 'event' => 'INSERT',
                    'table' => 'bot', 'writesTo' => [], 'validFromMigration' => 174,
                ],
                [
                    'name' => 'hilos_cl_bot_after_update', 'owner' => 'service', 'timing' => 'AFTER', 'event' => 'UPDATE',
                    'table' => 'bot', 'writesTo' => [], 'validFromMigration' => 183,
                ],
                [
                    'name' => 'hilos_cl_bot_after_delete', 'owner' => 'service', 'timing' => 'AFTER', 'event' => 'DELETE',
                    'table' => 'bot', 'writesTo' => [], 'validFromMigration' => 183,
                ],
                [
                    'name' => 'chat_bot_message_count', 'owner' => 'custom', 'timing' => 'AFTER', 'event' => 'INSERT',
                    'table' => 'event_message',
                    'writesTo' => [['table' => 'bot', 'statement' => 'UPDATE', 'columns' => ['message_count']]],
                    'validFromMigration' => 183,
                ],
                [
                    'name' => 'chat_bot_message_count_reset', 'owner' => 'custom', 'timing' => 'AFTER', 'event' => 'INSERT',
                    'table' => 'event',
                    'writesTo' => [['table' => 'bot', 'statement' => 'UPDATE', 'columns' => ['message_count']]],
                    'validFromMigration' => 183,
                ],
            ],
        ], $section);
    }

    /** A table without the journal label answers the same section with no activity, no placement, and no triggers. */
    public function testUntrackedFrameworkTableSection(): void
    {
        $schema = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX)['hilos_session'];
        $section = $this->subscribe(self::ADMIN, 'hilos_session')->payload->data[ChangeLogTablePage::SECTION];
        self::assertSame([
            'name' => 'hilos_session',
            'owner' => 'framework',
            'journaled' => false,
            'changesLast24h' => null,
            'lastChangeAt' => null,
            'columns' => array_map(
                static fn(string $name): array => self::column($name, (string)$schema->typeOf($name), null, null),
                array_keys($schema->columns),
            ),
            'triggers' => [],
        ], $section);
        self::assertNotEmpty($section['columns']);
    }

    /** An unknown name is a 404 refusal and a missing one a route error; neither answers a section. */
    public function testUnknownTableIsNotFound(): void
    {
        $this->assertSubscriptionError([HilosPageRouteParams::HILOS_CHANGE_LOG_TABLE_ID => 'no_such_table'], 404, 'not_found');
        $this->assertSubscriptionError([], 400, 'missing_page_route_param');

        $this->expectException(PageResourceNotFoundException::class);
        ExecutionContext::run(new ExecutionFrame(acceptKey: self::ADMIN), static function (): void {
            new ChangeLogTablePage(new DemoHilosChangeLogAgent())->onSubscribe(
                self::ADMIN, new PageRouteParams([HilosPageRouteParams::HILOS_CHANGE_LOG_TABLE_ID => 'no_such_table']),
            );
        });
    }

    /** The section is schema metadata, so a viewer of the admin view mode receives exactly what an admin does. */
    public function testViewerReceivesTheSameSection(): void
    {
        $this->connect(self::VIEWER, 'Change log table viewer', false);
        $this->runtime->setAdminView(true);

        foreach (['bot', 'hilos_session'] as $table) {
            $admin = $this->subscribe(self::ADMIN, $table)->payload->data[ChangeLogTablePage::SECTION];
            $viewer = $this->subscribe(self::VIEWER, $table)->payload->data[ChangeLogTablePage::SECTION];
            self::assertSame($admin, $viewer);
            self::assertSame($table, $viewer['name']);
            $wire = json_encode($viewer, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString(HiddenValue::KEY, $wire);
            self::assertStringNotContainsString('Change log table viewer', $wire);
        }
    }

    public function testUntrackedAndViewerEntriesCarryTheirHeadInTheOnlyAnswer(): void
    {
        $this->connect(self::VIEWER, 'Change log table head viewer', false);
        $this->runtime->setAdminView(true);
        foreach ([self::ADMIN, self::VIEWER] as $acceptKey) {
            foreach ([ChangeLogTablePage::PAGE, ChangeLogTableColumnsPage::PAGE,
                ChangeLogTableTriggersPage::PAGE, ChangeLogTableHistoryPage::PAGE] as $page) {
                $frames = $this->dispatchSubscribe($acceptKey, ['tableId' => 'bot'], $page);
                self::assertCount(1, $frames);
                $wire = $frames[0]['data']->payload->data;
                self::assertSame('bot', $wire[ChangeLogTablePage::SECTION]['name']);
                self::assertSame(ChangeLogTablePage::PAGE, $wire['pageHeadOwner']['page']);
                self::assertCount(4, $wire['pageTabs']);
                self::assertCount(4, $wire['pageBreadcrumb']);
                self::assertSame([], $wire['pageChildren']);
            }
            foreach ([ChangeLogTablePage::PAGE, ChangeLogTableTriggersPage::PAGE] as $page) {
                $frames = $this->dispatchSubscribe($acceptKey, ['tableId' => 'hilos_session'], $page);
                self::assertCount(1, $frames);
                $wire = $frames[0]['data']->payload->data;
                self::assertSame('hilos_session', $wire[ChangeLogTablePage::SECTION]['name']);
                self::assertSame([
                    ['page' => ChangeLogTablePage::PAGE, 'label' => 'Overview'],
                    ['page' => ChangeLogTableTriggersPage::PAGE, 'label' => 'Triggers'],
                ], $wire['pageTabs']);
                self::assertSame(ChangeLogTablePage::PAGE, $wire['pageHeadOwner']['page']);
            }
        }
    }

    /** A new address on the same page answers once with the other table's section; the record key is not the server's. */
    public function testAddressChangeAnswersTheOtherTable(): void
    {
        self::assertSame('bot', $this->subscribe(self::ADMIN, 'bot')->payload->data[ChangeLogTablePage::SECTION]['name']);
        $frames = $this->dispatch(fn() => $this->router->dispatchPageUpdateSubscription(new WebSocketPageUpdateSubscriptionSignalDTO(
            self::ADMIN, ChangeLogTablePage::PAGE, [HilosPageRouteParams::HILOS_CHANGE_LOG_TABLE_ID => 'hilos_session', 'record' => '7'],
        ), '', ChangeLogTablePage::PAGE), self::ADMIN);
        self::assertCount(1, $frames);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]['name']);
        self::assertInstanceOf(PageResponseSignalData::class, $frames[0]['data']);
        $updated = $frames[0]['data']->payload->data[ChangeLogTablePage::SECTION];
        self::assertSame('hilos_session', $updated['name']);
        self::assertSame($this->subscribe(self::ADMIN, 'hilos_session')->payload->data[ChangeLogTablePage::SECTION], $updated);
    }

    public function testAllFourDirectEntriesAnswerCompleteMetadataAndTheirOwnWindows(): void
    {
        $expected = $this->subscribe(self::ADMIN, 'bot')->payload->data[ChangeLogTablePage::SECTION];
        foreach ([
            ChangeLogTablePage::PAGE => null,
            ChangeLogTableColumnsPage::PAGE => ChatTableContext::hilosChangeLogTableColumns,
            ChangeLogTableTriggersPage::PAGE => ChatTableContext::hilosChangeLogTableTriggers,
            ChangeLogTableHistoryPage::PAGE => ChatTableContext::hilosChangeLogHistory,
        ] as $page => $tableKey) {
            $windows = $tableKey !== ChatTableContext::hilosChangeLogHistory ? [] : [$tableKey => new TableWindowDescriptorDTO(
                filter: ['table' => 'bot'],
                sort: $tableKey === ChatTableContext::hilosChangeLogHistory
                    ? TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogHistoryTableRow::createdAt, TableConstants::ORDER_DESC)) : null,
                limit: 25,
            )];
            $frames = $this->dispatchSubscribe(self::ADMIN, ['tableId' => 'bot'], $page, $windows);
            self::assertCount(1, $frames);
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]['name']);
            $response = $frames[0]['data'];
            self::assertInstanceOf(PageResponseSignalData::class, $response);
            self::assertSame($page, $response->pageKey);
            self::assertSame($expected, $response->payload->data[ChangeLogTablePage::SECTION]);
            $wire = $response->payload->data;
            self::assertSame('Tracked table', $wire['pageBreadcrumb'][3]['label']);
            self::assertSame(ChangeLogTablePage::PAGE, $wire['pageBreadcrumb'][3]['page']);
            self::assertSame([
                'page' => ChangeLogTablePage::PAGE,
                'label' => 'Tracked table',
                'lead' => 'One table: its journal label, columns and triggers.',
            ], $wire['pageHeadOwner']);
            self::assertSame([
                ['page' => ChangeLogTablePage::PAGE, 'label' => 'Overview'],
                ['page' => ChangeLogTableColumnsPage::PAGE, 'label' => 'Columns'],
                ['page' => ChangeLogTableTriggersPage::PAGE, 'label' => 'Triggers'],
                ['page' => ChangeLogTableHistoryPage::PAGE, 'label' => 'History'],
            ], $wire['pageTabs']);
            self::assertSame([], $wire['pageChildren']);
            self::assertSame([], $response->payload->refusedWindows);
            self::assertSame($tableKey === null ? [] : [$tableKey], array_keys($response->payload->windows));
            if ($tableKey === ChatTableContext::hilosChangeLogTableColumns) {
                self::assertSame('id', $response->payload->windows[$tableKey]['rows'][0]['rowKey']);
                self::assertSame('id', $response->payload->windows[$tableKey]['rows'][0]['slots']['column']['name']);
            }
            if ($tableKey === ChatTableContext::hilosChangeLogTableTriggers) {
                $rows = $response->payload->windows[$tableKey][TableConstants::RESULT_KEY_ROWS];
                self::assertCount(5, $rows);
                self::assertSame('service', $rows[0]['slots']['trigger']['owner']);
                self::assertSame($expected['triggers'], array_map(
                    static fn (array $row): array => $row['slots']['trigger'],
                    $rows,
                ));
            }
        }
    }

    public function testColdMetadataWindowsShareTheOnlyAnswerWithTheHeadAndSection(): void
    {
        $this->connect(self::VIEWER, 'Cold metadata viewer', false);
        $this->runtime->setAdminView(true);
        foreach ([self::ADMIN, self::VIEWER] as $acceptKey) {
            foreach ([
                ChangeLogTableColumnsPage::PAGE => [ChatTableContext::hilosChangeLogTableColumns, 'column', 'columns'],
                ChangeLogTableTriggersPage::PAGE => [ChatTableContext::hilosChangeLogTableTriggers, 'trigger', 'triggers'],
            ] as $page => [$tableKey, $slot, $sectionKey]) {
                foreach (['bot', 'hilos_user'] as $table) {
                    $previous = Hilos::$sr->pageSubscription($acceptKey);
                    if ($previous !== null) {
                        $unsub = new WebSocketPageUnsubscribeSignalDTO($acceptKey);
                        $this->router->dispatchPageUnsubscribe($unsub, '', $previous->page);
                        Hilos::$sr->unsubscribeFromPage($previous->page, $unsub);
                    }
                    self::assertNull(Hilos::$sr->getTableViewport($acceptKey, $tableKey));
                    $frames = $this->dispatchSubscribe($acceptKey, ['tableId' => $table], $page);
                    self::assertCount(1, $frames);
                    self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]['name']);
                    $response = $frames[0]['data'];
                    self::assertInstanceOf(PageResponseSignalData::class, $response);
                    self::assertSame([], $response->payload->refusedWindows);
                    self::assertSame([$tableKey], array_keys($response->payload->windows));
                    $section = $response->payload->data[ChangeLogTablePage::SECTION];
                    self::assertSame($table, $section['name']);
                    self::assertSame(ChangeLogTablePage::PAGE, $response->payload->data['pageHeadOwner']['page']);
                    self::assertCount(4, $response->payload->data['pageTabs']);
                    $window = $this->windowWithoutFilter($response->payload->windows[$tableKey], ['table' => $table]);
                    $metadata = $section[$sectionKey];
                    $expected = array_map(
                        static fn (array $row): array => ['rowKey' => $row['name'], 'slots' => [$slot => $row]],
                        array_slice($metadata, 0, 25),
                    );
                    self::assertNotEmpty($expected);
                    self::assertSame($expected, $window['rows']);
                    self::assertSame(25, $window['limit']);
                    self::assertSame([], $window['sort']);
                    self::assertSame(count($metadata), $window['totalCount']);
                    self::assertTrue($window['totalExact']);
                    self::assertSame(0, $window['rowsBefore']);
                    $viewport = Hilos::$sr->getTableViewport($acceptKey, $tableKey);
                    self::assertNotNull($viewport);
                    self::assertSame(['table' => $table], $viewport->filter);
                    self::assertSame(array_column($expected, 'rowKey'), $viewport->rowIds());
                    self::assertFalse(Hilos::$sr->isTableWindowOwed($acceptKey, $tableKey));

                    // Re-sending the same scope keeps the held descriptor; reconnect reports it explicitly.
                    $reported = [$tableKey => new TableWindowDescriptorDTO(filter: ['table' => $table], limit: 1, pageIndex: 1)];
                    $reconnected = $this->dispatchSubscribe($acceptKey, ['tableId' => $table], $page, $reported)[0]['data'];
                    self::assertSame([$expected[1]], $reconnected->payload->windows[$tableKey]['rows']);
                    self::assertSame(1, $reconnected->payload->windows[$tableKey]['limit']);
                    self::assertSame(1, $reconnected->payload->windows[$tableKey]['rowsBefore']);
                    $held = $this->dispatchSubscribe($acceptKey, ['tableId' => $table], $page)[0]['data'];
                    $reconnectedWindows = $reconnected->payload->windows;
                    $heldWindows = $held->payload->windows;
                    self::assertSame(array_keys($reconnectedWindows), array_keys($heldWindows));
                    foreach ($reconnectedWindows as $windowKey => $reconnectedWindow) {
                        $reconnectedWindows[$windowKey] = $this->windowWithoutFilter($reconnectedWindow, ['table' => $table]);
                        $heldWindows[$windowKey] = $this->windowWithoutFilter($heldWindows[$windowKey], ['table' => $table]);
                    }
                    self::assertSame($reconnectedWindows, $heldWindows);
                    self::assertSame($table, $held->payload->data[ChangeLogTablePage::SECTION]['name']);
                }
            }
        }
    }

    public function testColdUntrackedTriggersAreAnEmptySuccessfulWindow(): void
    {
        self::assertNull(Hilos::$sr->getTableViewport(self::ADMIN, ChatTableContext::hilosChangeLogTableTriggers));
        $frames = $this->dispatchSubscribe(self::ADMIN, ['tableId' => 'hilos_session'], ChangeLogTableTriggersPage::PAGE);
        self::assertCount(1, $frames);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]['name']);
        $response = $frames[0]['data'];
        self::assertInstanceOf(PageResponseSignalData::class, $response);
        self::assertSame('hilos_session', $response->payload->data[ChangeLogTablePage::SECTION]['name']);
        self::assertSame([], $response->payload->refusedWindows);
        self::assertSame([
            'rows' => [], 'sort' => [], 'limit' => 25, 'totalCount' => 0, 'totalExact' => true,
            'hasRowsBefore' => false, 'hasRowsAfter' => false,
            'firstAnchor' => null, 'lastAnchor' => null, 'rowsBefore' => 0,
        ], $this->windowWithoutFilter(
            $response->payload->windows[ChatTableContext::hilosChangeLogTableTriggers],
            ['table' => 'hilos_session'],
        ));
    }

    public function testHistoryReadsItsReceiptThroughTheUnchangedFeedAction(): void
    {
        $receiptId = JournalReceiptScope::run(
            JournalReceiptData::web($this->userIds[0], null, $this->sessionIds[0], 'table_history_fixture', self::TEST_AGENT),
            function (): ?int {
                Database::sql('INSERT INTO `bot` (`name`) VALUES (?)', [self::BOT_NAME], index: DatabaseConnectionDefaults::PRIMARY_INDEX);
                $this->botIds[] = Database::lastInsertId(DatabaseConnectionDefaults::PRIMARY_INDEX);
                return JournalReceiptScope::currentId();
            },
        );
        self::assertNotNull($receiptId);
        $frames = $this->dispatchSubscribe(self::ADMIN, ['tableId' => 'bot'], ChangeLogTableHistoryPage::PAGE, [
            ChatTableContext::hilosChangeLogHistory => new TableWindowDescriptorDTO(filter: ['table' => 'bot'], limit: 25),
        ]);
        $history = $frames[0]['data']->payload->windows[ChatTableContext::hilosChangeLogHistory]['rows'];
        self::assertContains($receiptId, array_map(static fn(array $row): ?int => $row['slots']['history']['receiptId'], $history));
        self::assertSame(ChangeLogFeedPage::PAGE, Hilos::getPageActionRoutes()[HilosSignalConstants::HILOS_CHANGE_LOG_RECEIPT_READ]);
        $agent = new DemoHilosChangeLogAgent();
        $frames = $this->dispatch(fn() => $this->underAgent($agent, fn() => $this->router->dispatchAction(
            new WebSocketActionSignalDTO(self::ADMIN, HilosSignalConstants::HILOS_CHANGE_LOG_RECEIPT_READ,
                ['receiptId' => $receiptId, 'afterEntryId' => null], 'history-receipt'), 'websocket',
        )), self::ADMIN);
        self::assertCount(1, $frames);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $frames[0]['data']);
        self::assertSame('history-receipt', $frames[0]['data']->requestId);
        self::assertSame($receiptId, $frames[0]['data']->reply['receipt']['receiptId']);
        self::assertNotEmpty($frames[0]['data']->reply['entries']);
    }

    public function testTabRefusalsAndViewerMetadataUseTheExistingAdminGate(): void
    {
        $this->connect(self::VIEWER, 'Table tab viewer', false);
        foreach ([ChangeLogTableColumnsPage::PAGE, ChangeLogTableTriggersPage::PAGE, ChangeLogTableHistoryPage::PAGE] as $page) {
            $this->runtime->setAdminView(false);
            $frames = $this->dispatchSubscribe(self::VIEWER, ['tableId' => 'bot'], $page);
            self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $frames[0]['data']);
            self::assertSame(403, $frames[0]['data']->httpCode);
            $this->runtime->setAdminView(true);
            $tableKey = match ($page) {
                ChangeLogTableColumnsPage::PAGE => ChatTableContext::hilosChangeLogTableColumns,
                ChangeLogTableTriggersPage::PAGE => ChatTableContext::hilosChangeLogTableTriggers,
                ChangeLogTableHistoryPage::PAGE => ChatTableContext::hilosChangeLogHistory,
            };
            $windows = [$tableKey => new TableWindowDescriptorDTO(filter: ['table' => 'bot'], limit: 25)];
            $admin = $this->dispatchSubscribe(self::ADMIN, ['tableId' => 'bot'], $page, $windows)[0]['data'];
            $viewer = $this->dispatchSubscribe(self::VIEWER, ['tableId' => 'bot'], $page, $windows)[0]['data'];
            self::assertInstanceOf(PageResponseSignalData::class, $viewer);
            self::assertCount(count($admin->payload->data), $viewer->payload->data);
            foreach ($admin->payload->data as $field => $value) {
                self::assertSame($value, $viewer->payload->data[$field]);
            }
            $adminWindows = $admin->payload->windows;
            $viewerWindows = $viewer->payload->windows;
            self::assertSame(array_keys($adminWindows), array_keys($viewerWindows));
            foreach ($adminWindows as $windowKey => $adminWindow) {
                $adminWindows[$windowKey] = $this->windowWithoutFilter($adminWindow, ['table' => 'bot']);
                $viewerWindows[$windowKey] = $this->windowWithoutFilter($viewerWindows[$windowKey], ['table' => 'bot']);
            }
            self::assertSame($adminWindows, $viewerWindows);
            foreach ([[], ['tableId' => 'missing_table']] as $params) {
                $frames = $this->dispatchSubscribe(self::ADMIN, $params, $page);
                self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $frames[0]['data']);
                self::assertSame($params === [] ? 400 : 404, $frames[0]['data']->httpCode);
            }
            $frames = $this->dispatchSubscribe(self::ADMIN, ['tableId' => 'hilos_session'], $page);
            if ($page === ChangeLogTableTriggersPage::PAGE) {
                self::assertInstanceOf(PageResponseSignalData::class, $frames[0]['data']);
                self::assertSame([], $frames[0]['data']->payload->data[ChangeLogTablePage::SECTION]['triggers']);
            } else {
                self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $frames[0]['data']);
                self::assertSame(404, $frames[0]['data']->httpCode);
            }
        }
    }

    /**
     * @param string $name Live column name
     * @param string $sqlType information_schema DATA_TYPE
     * @param ?string $mode Journal placement, or null outside the journal
     * @param ?string $storage Journal storage, or null for the record key and outside the journal
     * @return array<string, ?string> One expected column of the section
     */
    private static function column(string $name, string $sqlType, ?string $mode, ?string $storage): array
    {
        return ['name' => $name, 'sqlType' => $sqlType, 'mode' => $mode, 'storage' => $storage, 'noiseReason' => null];
    }

    /**
     * @param string $acceptKey Fixture connection
     * @param string $name Fixture person's personal name
     * @param bool $admin Whether this person has administrator rights
     */
    private function connect(string $acceptKey, string $name, bool $admin): void
    {
        $user = Hilos::$db->users->actions->createWithName($name);
        $this->userIds[] = (int)$user->id;
        if ($admin) {
            $user->actions->setAdmin(true);
        }
        $session = Hilos::$db->sessions->actions->createAnonymous(substr(hash('sha256', $acceptKey), 0, 32));
        $this->sessionIds[] = (int)$session->id;
        $session->actions->bindUser((int)$user->id);
        $this->runtime->registerConnection($acceptKey, (int)$user->id, $session->token, (int)$session->id);
    }

    /**
     * @param string $acceptKey Subscriber
     * @param string $table Live table address
     * @return PageResponseSignalData Only opening response
     */
    private function subscribe(string $acceptKey, string $table): PageResponseSignalData
    {
        $frames = $this->dispatchSubscribe($acceptKey, [HilosPageRouteParams::HILOS_CHANGE_LOG_TABLE_ID => $table]);
        self::assertCount(1, $frames);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]['name']);
        self::assertInstanceOf(PageResponseSignalData::class, $frames[0]['data']);
        return $frames[0]['data'];
    }

    /**
     * @param array<string, string> $params Raw route parameters
     * @param int $httpCode Expected HTTP equivalent
     * @param string $errorCode Expected framework error
     */
    private function assertSubscriptionError(array $params, int $httpCode, string $errorCode): void
    {
        $frames = $this->dispatchSubscribe(self::ADMIN, $params);
        self::assertCount(1, $frames);
        self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $frames[0]['data']);
        self::assertSame($httpCode, $frames[0]['data']->httpCode);
        self::assertSame($errorCode, $frames[0]['data']->errorCode);
    }

    /**
     * Checks the applied filter and returns the remainder of a copied window.
     *
     * @param array<string, mixed> $window Window whose filter is checked
     * @param array<string, mixed> $expectedFilter Exact expected filter map
     * @return array<string, mixed> Window with its checked filter removed
     */
    private function windowWithoutFilter(array $window, array $expectedFilter): array
    {
        self::assertArrayHasKey(TableWindowDescriptorDTO::FILTER, $window);
        self::assertIsObject($window[TableWindowDescriptorDTO::FILTER]);
        self::assertSame($expectedFilter, (array)$window[TableWindowDescriptorDTO::FILTER]);
        unset($window[TableWindowDescriptorDTO::FILTER]);

        return $window;
    }

    /**
     * @param string $acceptKey Subscriber
     * @param array<string, string> $params Raw route parameters
     * @param string $page Subscribed table page
     * @param array<string, TableWindowDescriptorDTO> $windows Reported preset windows
     * @return list<array{name: string, data: SignalDataInterface}> Browser frames from one subscription
     */
    private function dispatchSubscribe(
        string $acceptKey,
        array $params,
        string $page = ChangeLogTablePage::PAGE,
        array $windows = [],
    ): array
    {
        $request = new WebSocketPageSubscribeSignalDTO($acceptKey, $page, $params, $windows);
        return $this->dispatch(function () use ($acceptKey, $request, $page, $windows): void {
            Hilos::$sr->subscribeToPage($page, $request);
            Hilos::$sr->reportTableWindows($acceptKey, $windows);
            $this->router->dispatchPageSubscribe($request, '', $page);
        }, $acceptKey);
    }

    /**
     * @param callable(): void $frame One browser frame handed to the page router
     * @param string $acceptKey Connection that sent it
     * @return list<array{name: string, data: SignalDataInterface}> Browser frames it queued, ignoring worker control traffic
     */
    private function dispatch(callable $frame, string $acceptKey): array
    {
        while (Hilos::$sr->getNextQueuedSignal() !== null) {
        }
        ExecutionContext::run(new ExecutionFrame(acceptKey: $acceptKey), $frame);
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData) {
                $frames[] = ['name' => $signal->signalName->getName(), 'data' => $signal->data->data];
            }
        }
        return $frames;
    }

}
