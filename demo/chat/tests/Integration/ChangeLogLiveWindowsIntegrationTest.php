<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Agents\LibraryAgent;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Database;
use Demo\Chat\Database\Entity\Item\Bot;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogFeedPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\Chat\Tables\ChatTableContext;
use Demo\Chat\Tests\Fixtures\ChatPageRuntime;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableViewportAnnounceDTO;
use Hilos\Core\Table\DTO\TableViewportAppendDTO;
use Hilos\Core\Table\DTO\TableViewportDeltaDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableRowPlacement;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketTableViewportSignalDTO;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTable;
use Hilos\Tables\ChangeLog\HilosChangeLogFeedTableRow;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTableRow;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;

/** Writes under a receipt reach the open Feed and table History once delivery has settled. */
final class ChangeLogLiveWindowsIntegrationTest extends IntegrationTestCase
{
    private const string TEST_AGENT = 'change-log-live-windows-test';
    private const string ADMIN = 'live-windows-admin';
    private const string SECOND_ADMIN = 'live-windows-second-admin';
    private const string VIEWER = 'live-windows-viewer';
    private const string ADMIN_NAME = 'Live windows admin';
    private const string FEED_SLOT = 'feed';
    private const string HISTORY_SLOT = 'history';

    private ?ChatPageRuntime $runtime = null;

    private ?TriggerFixtureState $triggerFixture = null;

    private bool $triggerInstallationStarted = false;

    /** @var list<array<string, mixed>> Triggers present before the test */
    private array $originalTriggers = [];

    /** @var array<string, int> Journal row-number high water marks */
    private array $baseline = [];

    private DemoHilosChangeLogAgent $agent;

    private PageSignalRouter $router;

    private int $adminId;

    private int $adminSessionId;

    /** @var list<int> Fixture person ids */
    private array $userIds = [];

    /** @var list<int> Fixture session ids */
    private array $sessionIds = [];

    /** @var list<int> Fixture bot ids */
    private array $botIds = [];

    /** @var list<int> Fixture event ids */
    private array $eventIds = [];

    /** Serves the section from one journal agent over the installed journal triggers, with one admin connected. */
    protected function setUp(): void
    {
        $this->runtime = new ChatPageRuntime();
        parent::setUp();
        $this->runtime->open(self::TEST_AGENT, new ChatSignalRouter(), self::INTEGRATION_WRITER);
        $this->triggerFixture = new TriggerFixtureState();
        $this->agent = new DemoHilosChangeLogAgent();
        $this->agent->resetSentSignals(Hilos::$sr->firstAvailableAgentSendId());
        OwnershipDeclaration::claimDb(DemoHilosChangeLogAgent::class, $this->agent->getId());
        $this->router = new PageSignalRouter(
            new HilosPageFactory($this->agent, Hilos::class),
            new ActionRouteConfig(Hilos::getPageActionRoutes()),
        );
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        $this->originalTriggers = TriggerCatalog::read();
        $this->baseline = TriggerFixtureState::journalBaseline();
        $this->triggerInstallationStarted = true;
        JournalTriggerInstaller::apply();
        [$this->adminId, $this->adminSessionId] = $this->connect(self::ADMIN, self::ADMIN_NAME, true);
    }

    /** Removes fixture rows with the triggers off, then the journal rows above the baseline, and restores the triggers. */
    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                if (!$this->triggerInstallationStarted) {
                    return;
                }
                $rows = [static fn () => TriggerCatalog::replace([])];
                if ($this->eventIds !== []) {
                    $rows[] = fn () => Hilos::$db->events->actions->deleteByIds($this->eventIds);
                }
                foreach ($this->botIds as $id) {
                    $rows[] = static function () use ($id): void {
                        if (isset(Hilos::$db->bots[$id])) {
                            Hilos::$db->bots[$id]->actions->delete();
                        }
                    };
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
            fn () => isset($this->agent) ? self::releaseFixtureClaims($this->agent->getId()) : null,
            fn () => parent::tearDown(),
            fn () => $this->runtime?->close(),
        );
    }

    /** A write under a receipt is announced above the open Feed and the open History of its table, once each. */
    public function testAReceiptWriteIsAnnouncedAboveTheOpenFeedAndHistory(): void
    {
        $this->connect(self::SECOND_ADMIN, 'Live windows second admin', true);
        $this->botIds[] = (int)Hilos::$db->bots->actions->create('Live window earlier bot')->id;
        $this->openFeed(self::ADMIN);
        $this->openHistory(self::SECOND_ADMIN, [HilosChangeLogHistoryTable::FILTER_TABLE => Bot::_table]);

        $receiptId = $this->underReceipt(fn () => $this->botIds[] = (int)Hilos::$db->bots->actions->create('Live window bot')->id);
        $frames = $this->tick($this->journalFrames());

        $this->assertAnnounced($frames[self::ADMIN] ?? [], ['receipt:' . $receiptId]);
        $this->assertAnnounced($frames[self::SECOND_ADMIN] ?? [], $this->entryKeys($receiptId, Bot::_table));
        self::assertSame([], $this->tick([]), 'a tick without a write publishes nothing');
    }

    public function testFeedRecoveryAndRequestedWindowUseNewestFirstForLivePlacement(): void
    {
        $this->underReceipt(fn () => $this->botIds[] = (int)Hilos::$db->bots->actions->create('Earlier feed bot')->id);
        $this->underReceipt(fn () => $this->botIds[] = (int)Hilos::$db->bots->actions->create('Recent feed bot')->id);
        $this->tick($this->journalFrames());

        $page = ChangeLogFeedPage::PAGE;
        $key = ChatTableContext::hilosChangeLogFeed;
        $filter = [HilosChangeLogFeedTable::FILTER_TABLE => Bot::_table];
        $oldestFirst = TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogFeedTableRow::createdAt, TableConstants::ORDER_ASC));
        foreach ([$oldestFirst, null] as $asked) {
            $reply = $this->subscribe(self::ADMIN, $page, [], [
                $key => new TableWindowDescriptorDTO(filter: $filter, sort: $asked, limit: 1),
            ]);
            $restored = $reply->payload->windows[$key];
            $order = [['field' => 'createdAt', 'direction' => 'desc']];
            self::assertSame($order, $restored[TableWindowSignalData::sort]);
            self::assertFalse($restored[TableWindowSignalData::hasRowsBefore]);
            self::assertTrue($restored[TableWindowSignalData::hasRowsAfter]);
            $record = Hilos::$sr->getTableViewport(self::ADMIN, $key);
            self::assertNotNull($record);
            self::assertSame($order, $record->appliedSort()?->toArray());

            $request = new WebSocketTableViewportSignalDTO(self::ADMIN, $page, $key,
                filter: $filter, sort: $asked, limit: 1, requestId: 'feed-order');
            ExecutionContext::run(new ExecutionFrame(acceptKey: self::ADMIN),
                fn () => $this->router->dispatchTableViewport($request, 'ws', $page));
            $frame = Hilos::$sr->getNextQueuedSignal()?->data->data;
            self::assertInstanceOf(TableWindowSignalData::class, $frame);
            self::assertSame('feed-order', $frame->requestId);
            $window = $frame->toArray();
            foreach ([TableWindowSignalData::sort, TableWindowSignalData::rows, TableWindowSignalData::firstAnchor,
                TableWindowSignalData::lastAnchor, TableWindowSignalData::hasRowsBefore, TableWindowSignalData::hasRowsAfter] as $field) {
                self::assertSame($restored[$field], $window[$field]);
            }

            $record = Hilos::$sr->getTableViewport(self::ADMIN, $key);
            self::assertNotNull($record);
            self::assertEquals($asked, $record->sort);
            self::assertSame($order, $record->appliedSort()?->toArray());
            self::assertSame($frame->lastAnchor?->values, $record->lastAnchor()?->values);
        }

        $receiptId = $this->underReceipt(fn () => $this->botIds[] = (int)Hilos::$db->bots->actions->create('New feed bot')->id);
        $frames = $this->tick($this->journalFrames());
        $this->assertAnnounced($frames[self::ADMIN] ?? [], ['receipt:' . $receiptId]);
    }

    /** A custom trigger's write into another table reaches that table's History through the trigger frame alone. */
    public function testATriggerWriteReachesTheHistoryOfItsTargetTable(): void
    {
        $botId = (int)Hilos::$db->bots->actions->create('Live trigger bot')->id;
        $this->botIds[] = $botId;
        $this->openHistory(self::ADMIN, [
            HilosChangeLogHistoryTable::FILTER_TABLE => Bot::_table,
            HilosChangeLogHistoryTable::FILTER_RECORD => [$botId],
        ]);

        $receiptId = $this->underReceipt(fn () => $this->eventIds[] = (int)Hilos::$db->events->actions->addMessage(
            'Live trigger message',
            botId: $botId,
        )->id);
        $fired = array_values(array_filter(
            $this->journalFrames(),
            static fn (SignalDTO $frame): bool => $frame->signalName->getName() === HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED,
        ));
        self::assertNotSame([], $fired);
        $frames = $this->tick($fired);

        $counter = $this->entryKeys($receiptId, Bot::_table);
        self::assertCount(1, $counter);
        $this->assertAnnounced($frames[self::ADMIN] ?? [], $counter);
    }

    /** An oldest-first History on its last page takes the row whole; a window filtered to another record hears nothing. */
    public function testAnOldestFirstHistoryAppendsTheRowAndAForeignFilterHearsNothing(): void
    {
        $this->connect(self::SECOND_ADMIN, 'Live windows second admin', true);
        $botId = (int)Hilos::$db->bots->actions->create('Live append bot')->id;
        $otherBotId = (int)Hilos::$db->bots->actions->create('Live other bot')->id;
        array_push($this->botIds, $botId, $otherBotId);
        $this->openHistory(self::ADMIN, [
            HilosChangeLogHistoryTable::FILTER_TABLE => Bot::_table,
            HilosChangeLogHistoryTable::FILTER_RECORD => [$botId],
        ], TableConstants::ORDER_ASC);
        $this->openHistory(self::SECOND_ADMIN, [
            HilosChangeLogHistoryTable::FILTER_TABLE => Bot::_table,
            HilosChangeLogHistoryTable::FILTER_RECORD => [$otherBotId],
        ]);

        $receiptId = $this->underReceipt(static fn () => Hilos::$db->bots[$botId]->actions->update(name: 'Live appended bot'));
        $frames = $this->tick($this->journalFrames());

        [$entryKey] = $this->entryKeys($receiptId, Bot::_table);
        $appended = self::ofClass($frames[self::ADMIN] ?? [], TableViewportAppendDTO::class);
        self::assertCount(1, $appended);
        self::assertSame($entryKey, (string)$appended[0]->row['rowKey']);
        $row = $appended[0]->row['slots'][self::HISTORY_SLOT];
        self::assertSame('update', $row[HilosChangeLogHistoryTableRow::mutation]);
        self::assertSame($receiptId, $row[HilosChangeLogHistoryTableRow::receiptId]);
        self::assertSame([], self::ofClass($frames[self::ADMIN] ?? [], TableViewportAnnounceDTO::class));
        self::assertArrayNotHasKey(self::SECOND_ADMIN, $frames);
    }

    /**
     * A later write under a shown receipt updates its Feed row in place, without names for a viewer of the admin
     * view mode, and the row equals the one a fresh window reads.
     */
    public function testALaterWriteUnderAShownReceiptUpdatesTheFeedRowInPlace(): void
    {
        $this->runtime->setAdminView(true);
        $this->connect(self::VIEWER, 'Live windows viewer', false);
        $this->openFeed(self::ADMIN);
        $this->openFeed(self::VIEWER);
        $receiptId = $this->underReceipt(fn () => $this->botIds[] = (int)Hilos::$db->bots->actions->create('Live feed bot')->id);
        $botId = $this->botIds[0];
        $rowKey = 'receipt:' . $receiptId;
        $frames = $this->tick($this->journalFrames());
        $this->assertAnnounced($frames[self::ADMIN] ?? [], [$rowKey]);
        $this->assertAnnounced($frames[self::VIEWER] ?? [], [$rowKey]);

        // "Show": both windows are asked again and now hold the receipt.
        self::assertSame($rowKey, (string)self::windowRows($this->openFeed(self::ADMIN), ChatTableContext::hilosChangeLogFeed)[0]['rowKey']);
        self::assertSame($rowKey, (string)self::windowRows($this->openFeed(self::VIEWER), ChatTableContext::hilosChangeLogFeed)[0]['rowKey']);
        JournalReceiptScope::join(
            $receiptId,
            self::TEST_AGENT,
            static fn () => Hilos::$db->bots[$botId]->actions->update(name: 'Live feed bot renamed'),
        );
        $frames = $this->tick($this->journalFrames());

        $rows = [];
        foreach ([self::ADMIN, self::VIEWER] as $acceptKey) {
            self::assertSame([], self::ofClass($frames[$acceptKey] ?? [], TableViewportAnnounceDTO::class), $acceptKey);
            $deltas = self::ofClass($frames[$acceptKey] ?? [], TableViewportDeltaDTO::class);
            self::assertCount(1, $deltas, $acceptKey);
            self::assertSame(TableViewportDeltaDTO::KIND_ROW_UPDATED, $deltas[0]->kind);
            self::assertSame($rowKey, (string)$deltas[0]->rowKey);
            $rows[$acceptKey] = $deltas[0]->row['slots'][self::FEED_SLOT];
        }
        self::assertSame(self::ADMIN_NAME, $rows[self::ADMIN][HilosChangeLogFeedTableRow::actorLabel]);
        self::assertSame(HiddenValue::mark(), $rows[self::VIEWER][HilosChangeLogFeedTableRow::actorLabel]);
        $cold = self::windowRows($this->openFeed(self::ADMIN), ChatTableContext::hilosChangeLogFeed)[0];
        self::assertSame($rowKey, (string)$cold['rowKey']);
        self::assertSame($cold['slots'][self::FEED_SLOT], $rows[self::ADMIN]);
    }

    /**
     * A later write under a published receipt that first touches the table a Feed window is cut to announces the receipt
     * to that window, while the window that held it all along has it updated in place.
     */
    public function testALaterWriteIntoTheFilteredTableAnnouncesTheReceiptToThatFeedWindow(): void
    {
        $this->connect(self::SECOND_ADMIN, 'Live windows second admin', true);
        $this->botIds[] = (int)Hilos::$db->bots->actions->create('Live filtered earlier bot')->id;
        $this->openFeed(self::ADMIN);
        $this->openFeed(self::SECOND_ADMIN, [HilosChangeLogFeedTable::FILTER_TABLE => Bot::_table]);
        $receiptId = $this->underReceipt(fn () => $this->userIds[] = (int)Hilos::$db->users->actions->createWithName('Live filtered person')->id);
        $rowKey = 'receipt:' . $receiptId;
        $frames = $this->tick($this->journalFrames());
        $this->assertAnnounced($frames[self::ADMIN] ?? [], [$rowKey]);
        self::assertSame([], self::ofClass($frames[self::SECOND_ADMIN] ?? [], TableViewportAnnounceDTO::class));

        // "Show" on the whole Feed: it now holds the receipt.
        self::assertSame($rowKey, (string)self::windowRows($this->openFeed(self::ADMIN), ChatTableContext::hilosChangeLogFeed)[0]['rowKey']);
        JournalReceiptScope::join(
            $receiptId,
            self::TEST_AGENT,
            fn () => $this->botIds[] = (int)Hilos::$db->bots->actions->create('Live filtered bot')->id,
        );
        $frames = $this->tick($this->journalFrames());

        $this->assertAnnounced($frames[self::SECOND_ADMIN] ?? [], [$rowKey]);
        self::assertSame([], self::ofClass($frames[self::ADMIN] ?? [], TableViewportAnnounceDTO::class));
        $deltas = self::ofClass($frames[self::ADMIN] ?? [], TableViewportDeltaDTO::class);
        self::assertCount(1, $deltas);
        self::assertSame(TableViewportDeltaDTO::KIND_ROW_UPDATED, $deltas[0]->kind);
        self::assertSame($rowKey, (string)$deltas[0]->rowKey);
    }

    /** Frames of one batch arriving over two ticks announce each written row once, and the second tick adds nothing. */
    public function testABatchUnderOneReceiptIsAnnouncedOnceAcrossTicks(): void
    {
        $this->connect(self::SECOND_ADMIN, 'Live windows second admin', true);
        $this->botIds[] = (int)Hilos::$db->bots->actions->create('Live batch earlier bot')->id;
        $this->openFeed(self::ADMIN);
        $this->openHistory(self::SECOND_ADMIN, [HilosChangeLogHistoryTable::FILTER_TABLE => Bot::_table]);
        $receiptId = $this->underReceipt(function (): void {
            foreach (['Live batch one', 'Live batch two', 'Live batch three'] as $name) {
                $this->botIds[] = (int)Hilos::$db->bots->actions->create($name)->id;
            }
        });
        $journal = $this->journalFrames();
        $bots = array_keys(array_filter(
            $journal,
            static fn (SignalDTO $frame): bool => $frame->data instanceof DbSyncCreatedSignalData
                && $frame->data->collectionKey === ChatDbContext::bots,
        ));
        self::assertCount(3, $bots);

        // The first bot's fact ends the first portion; the other two arrive after the tick.
        $first = $this->tick(array_slice($journal, 0, $bots[0] + 1));
        $second = $this->tick(array_slice($journal, $bots[0] + 1));

        $this->assertAnnounced($first[self::ADMIN] ?? [], ['receipt:' . $receiptId]);
        $entries = $this->entryKeys($receiptId, Bot::_table);
        self::assertCount(3, $entries);
        $this->assertAnnounced($first[self::SECOND_ADMIN] ?? [], $entries);
        self::assertSame([], $second);
    }

    /**
     * @param list<object> $frames Payloads one connection received
     * @param list<string> $rowKeys Rows announced, each once, all above the window
     */
    private function assertAnnounced(array $frames, array $rowKeys): void
    {
        $announced = self::ofClass($frames, TableViewportAnnounceDTO::class);
        self::assertSame($rowKeys, array_map(static fn (TableViewportAnnounceDTO $frame): string => $frame->rowKey, $announced));
        foreach ($announced as $frame) {
            self::assertSame(TableRowPlacement::Above, $frame->placement);
        }
        self::assertSame([], self::ofClass($frames, TableViewportAppendDTO::class));
        self::assertSame([], self::ofClass($frames, TableViewportDeltaDTO::class));
    }

    /**
     * @template T of object
     * @param list<object> $frames Payloads one connection received
     * @param class-string<T> $class Frame kind
     * @return list<T> Frames of that kind in arrival order
     */
    private static function ofClass(array $frames, string $class): array
    {
        return array_values(array_filter($frames, static fn (object $frame): bool => $frame instanceof $class));
    }

    /**
     * @param PageResponseSignalData $response Subscription reply
     * @param string $tableKey Window key
     * @return list<array<string, mixed>> Rows of the first window
     */
    private static function windowRows(PageResponseSignalData $response, string $tableKey): array
    {
        self::assertSame([], $response->payload->refusedWindows);
        return $response->payload->windows[$tableKey][TableConstants::RESULT_KEY_ROWS];
    }

    /**
     * @param int $receiptId Receipt the rows were written under
     * @param string $table Journaled table
     * @return list<string> Keys of the receipt's History rows of that table, in source order
     */
    private function entryKeys(int $receiptId, string $table): array
    {
        $keys = [];
        foreach (Hilos::$db->changeLogEntries->receiptEntries($receiptId, null, 50) as $entry) {
            if ($entry->table === $table) {
                $keys[] = (string)$entry->id;
            }
        }
        return $keys;
    }

    /**
     * @param callable(): mixed $write Fixture writes
     * @return int Receipt they were written under
     */
    private function underReceipt(callable $write): int
    {
        $receiptId = JournalReceiptScope::run(
            JournalReceiptData::web($this->adminId, null, $this->adminSessionId, 'live_windows_fixture', self::TEST_AGENT),
            static function () use ($write): ?int {
                $write();
                return JournalReceiptScope::currentId();
            },
        );
        self::assertNotNull($receiptId);
        return $receiptId;
    }

    /** @return list<SignalDTO> Row facts and trigger frames queued for the journal agent, in emission order */
    private function journalFrames(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof DbSyncCreatedSignalData
                || $signal->data instanceof DbSyncUpdatedSignalData
                || $signal->data instanceof DbSyncDeletedSignalData
                || $signal->signalName->getName() === HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED) {
                $frames[] = $signal;
            }
        }
        return $frames;
    }

    /**
     * Hands the frames to the journal agent, settles its sends and runs the worker's publication phase.
     *
     * @param list<SignalDTO> $journal Frames already received by the worker
     * @return array<string, list<object>> Browser payloads by connection
     */
    private function tick(array $journal): array
    {
        $this->underAgent($this->agent, function () use ($journal): void {
            foreach ($journal as $frame) {
                $name = $frame->signalName->getName();
                $data = $frame->data;
                match (true) {
                    $data instanceof DbSyncCreatedSignalData => $this->agent->onSignalDbSyncCreated($data, 'journal-fixture', $name),
                    $data instanceof DbSyncUpdatedSignalData => $this->agent->onSignalDbSyncUpdated($data, 'journal-fixture', $name),
                    $data instanceof DbSyncDeletedSignalData => $this->agent->onSignalDbSyncDeleted($data, 'journal-fixture', $name),
                    $data instanceof AgentSignalData => $this->agent->onSignalAgent($data, 'journal-fixture', $name),
                };
            }
            // This fixture stands in for the transport to the bot library and returns its terminal outcome.
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                $name = $signal->signalName->getName();
                if ($name !== HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS) {
                    continue;
                }
                self::assertNotNull($signal->localSend);
                self::assertTrue($signal->localSend->reportDone);
                self::assertTrue($this->agent->handleSentSignalOutcome(new SentSignalOutcome(
                    $signal->localSend->sendId, $name, LibraryAgent::AGENT_TYPE, DeliveryOutcome::Done,
                )));
            }
            $this->agent->publishLiveWindows();
        });
        Hilos::$browser->flushToSignalRouter();
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData) {
                $frames[$signal->data->targetAcceptKey][] = $signal->data->data;
            }
        }
        return $frames;
    }

    /**
     * @param string $acceptKey Fixture browser connection
     * @param string $name Person's name
     * @param bool $admin Whether the person is an administrator
     * @return array{int, int} Person and session ids
     */
    private function connect(string $acceptKey, string $name, bool $admin): array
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
        return [(int)$user->id, (int)$session->id];
    }

    /**
     * @param string $acceptKey Reading connection
     * @param array<string, mixed> $filter Feed filter, none for the whole Feed
     * @return PageResponseSignalData Reply carrying the newest-first Feed window
     */
    private function openFeed(string $acceptKey, array $filter = []): PageResponseSignalData
    {
        return $this->subscribe($acceptKey, ChangeLogFeedPage::PAGE, [], [
            ChatTableContext::hilosChangeLogFeed => new TableWindowDescriptorDTO(
                filter: $filter,
                sort: TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogFeedTableRow::createdAt, TableConstants::ORDER_DESC)),
                limit: 25,
            ),
        ]);
    }

    /**
     * @param string $acceptKey Reading connection
     * @param array<string, mixed> $filter History filter naming the table
     * @param string $order Order of the source moment
     * @return PageResponseSignalData Reply carrying the History window
     */
    private function openHistory(string $acceptKey, array $filter, string $order = TableConstants::ORDER_DESC): PageResponseSignalData
    {
        return $this->subscribe($acceptKey, ChangeLogTableHistoryPage::PAGE, [
            HilosPageRouteParams::HILOS_CHANGE_LOG_TABLE_ID => $filter[HilosChangeLogHistoryTable::FILTER_TABLE],
        ], [
            ChatTableContext::hilosChangeLogHistory => new TableWindowDescriptorDTO(
                filter: $filter,
                sort: TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogHistoryTableRow::createdAt, $order)),
                limit: 25,
            ),
        ]);
    }

    /**
     * @param string $acceptKey Reading connection
     * @param string $page Subscribed page
     * @param array<string, string> $params Route parameters
     * @param array<string, TableWindowDescriptorDTO> $windows Windows reported by the browser
     * @return PageResponseSignalData Sole successful subscription reply
     */
    private function subscribe(string $acceptKey, string $page, array $params, array $windows): PageResponseSignalData
    {
        $previous = Hilos::$sr->pageSubscription($acceptKey);
        if ($previous !== null) {
            $unsubscribe = new WebSocketPageUnsubscribeSignalDTO($acceptKey);
            $this->router->dispatchPageUnsubscribe($unsubscribe, '', $previous->page);
            Hilos::$sr->unsubscribeFromPage($previous->page, $unsubscribe);
        }
        $request = new WebSocketPageSubscribeSignalDTO($acceptKey, $page, $params, $windows);
        $this->drainSignals();
        ExecutionContext::run(new ExecutionFrame(acceptKey: $acceptKey), function () use ($request, $page, $acceptKey, $windows): void {
            Hilos::$sr->subscribeToPage($page, $request);
            Hilos::$sr->reportTableWindows($acceptKey, $windows);
            $this->router->dispatchPageSubscribe($request, '', $page);
        });
        $replies = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData) {
                $replies[] = $signal->data->data;
            }
        }
        self::assertCount(1, $replies);
        self::assertInstanceOf(PageResponseSignalData::class, $replies[0]);
        return $replies[0];
    }
}
