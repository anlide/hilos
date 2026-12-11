<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosLegalAgent;
use Demo\Chat\Browser\Table\SuperfanAgentStatusDetailBrowserTable;
use Demo\Chat\Browser\Table\SuperfanAgentStatusesBrowserTable;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Database;
use Demo\Chat\Database\Entity\Item\Bot as EntityBot;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\AdminBotsPage;
use Demo\Chat\Pages\Hilos\Superfan\SuperfanPage;
use Demo\Chat\Pages\Hilos\SuperfansPage;
use Demo\Chat\Runtime\State\Item\SuperfanAgentStatus;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Tables\Bot\BotTableRow;
use Demo\Chat\Tables\ChatTableContext;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Hilos\SuperfanRunStatus;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Table\DTO\TableViewportAppendDTO;
use Hilos\Core\Table\DTO\TableViewportDeltaDTO;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\DbSyncApplicator;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use JsonException;

/**
 * Integration coverage for chat admin surfaces under the admin view mode (HIL-1259).
 *
 * Verifies that on the chat demo's administrative pages (AdminBotsPage,
 * SuperfansPage, SuperfanPage) non-personal fields and declarations are preserved for both
 * anonymous and signed-in non-admin viewers, and an admin receives those pages with no hidden
 * marks. A viewer's look at the people list lives with the framework users page.
 */
final class AdminViewModeChatAdminTest extends IntegrationTestCase
{
    private const string ANONYMOUS_KEY = 'admin-view-mode-chat-anonymous';
    private const string VISITOR_KEY = 'admin-view-mode-chat-visitor';
    private const string ADMIN_KEY = 'admin-view-mode-chat-admin';
    private const string TEST_AGENT = 'admin-view-mode-chat-admin-test';
    private const string SUPERFAN_AGENT_ID = 'test-superfan-agent-id';

    private ?int $botId = null;

    /**
     * Initializes the chat browser context, registers truth sources, enables the view mode, and seeds data.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installProjectTriggers();
        Hilos::initBrowser();
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::TEST_AGENT);
        Hilos::$rt->connections->actions->clear();
        Hilos::$sr = new AdminViewModeChatAdminRouter();
        RtTruthSourceRegistry::registerDaemon(AdminViewModeRuntime::RT_ITEM);
        Hilos::$rt->hilosAdminViewModeRuntime?->actions->set(true);

        RtTruthSourceRegistry::register(ChatRtContext::superfanAgentStatuses, TruthSourceKeys::all(), self::TEST_AGENT);
        Hilos::$rt->superfanAgentStatuses->actions->create(self::SUPERFAN_AGENT_ID, SuperfanRunStatus::FAILED);

        $bot = Hilos::$db->bots->actions->create(
            name: 'Helper Bot',
            description: 'Helpful assistant',
            style: 'formal',
            topics: 'support,help',
            personality: 'kind',
            active: true,
        );
        $this->botId = (int) $bot->id;

        $visitor = Hilos::$db->users->actions->createWithName('Visitor of the node');
        $visitorId = (int) $visitor->id;

        $admin = Hilos::$db->users->actions->createWithName('Admin of the node');
        $admin->actions->setAdmin(true);
        $adminId = (int) $admin->id;

        Hilos::$rt->connections->actions->register(self::ANONYMOUS_KEY, null);
        Hilos::$rt->connections->actions->register(self::VISITOR_KEY, $visitorId);
        Hilos::$rt->connections->actions->register(self::ADMIN_KEY, $adminId);
    }

    /**
     * Disables the view mode, removes the bot of the case, clears runtime collections, and resets router and
     * truth-source claims. The bot goes because the bots page lists the whole table: a bot left behind by one case
     * would stand in the window of every later one.
     */
    protected function tearDown(): void
    {
        Hilos::$rt->hilosAdminViewModeRuntime?->actions->set(false);
        if ($this->botId !== null && isset(Hilos::$db->bots[$this->botId])) {
            Hilos::$db->bots[$this->botId]->actions->delete();
        }
        RtTruthSourceRegistry::unregisterDaemon(AdminViewModeRuntime::RT_ITEM);
        Hilos::$rt->superfanAgentStatuses->actions->clear();
        Hilos::initBrowser();
        Hilos::$rt->connections->actions->clear();
        RtTruthSourceRegistry::unregisterAgent(self::TEST_AGENT);
        Hilos::$sr = null;
        parent::tearDown();
    }

    /**
     * A viewer (anonymous or visitor) receives the bots table with all bot fields and status shown.
     */
    public function testAViewerSeesBotsWithAllFieldsShownAndStatusFromRuntime(): void
    {
        foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
            $frames = $this->subscribe(
                AdminBotsPage::class,
                [],
                $acceptKey,
                [ChatTableContext::bots => new TableWindowDescriptorDTO(limit: TableConstants::NO_LIMIT)],
            );
            $rows = $this->window($frames, ChatTableContext::bots)[TableWindowSignalData::rows];
            $botRow = null;
            foreach ($rows as $row) {
                if ($row[BrowserPageSignalData::rowKey] === $this->botId) {
                    $botRow = $row;
                    break;
                }
            }
            self::assertNotNull($botRow, "Bot row not found for {$acceptKey}");
            $slots = $botRow[PagePayload::slots];
            $botSlot = $slots[ChatDbContext::bots];
            self::assertSame($this->botId, $botSlot[BotTableRow::id]);
            self::assertSame('Helper Bot', $botSlot[BotTableRow::name]);
            self::assertSame('Helpful assistant', $botSlot[BotTableRow::description]);
            self::assertSame('formal', $botSlot[BotTableRow::style]);
            self::assertSame('support,help', $botSlot[BotTableRow::topics]);
            self::assertSame('kind', $botSlot[BotTableRow::personality]);
            self::assertTrue($botSlot[BotTableRow::active]);
            self::assertSame(5, $botSlot[BotTableRow::reactionDelayMin]);
            self::assertSame(30, $botSlot[BotTableRow::reactionDelayMax]);
            self::assertSame(80, $botSlot[BotTableRow::reactionChance]);
            self::assertTrue($botSlot[BotTableRow::topicMatchRequired]);
            self::assertSame(60, $botSlot[BotTableRow::cooldownAfterMessage]);
            self::assertSame(0, $botSlot[BotTableRow::priority]);
            self::assertSame(0, $botSlot[BotTableRow::messageCount]);
            self::assertCount(14, $botSlot);
            foreach ($botSlot as $field => $value) {
                self::assertFalse(HiddenValue::isMark($value), "field {$field} is mark for {$acceptKey}");
            }
            $statusSlot = $slots[ChatRtContext::botAgentStatuses];
            self::assertArrayHasKey(BotTableRow::status, $statusSlot);
            self::assertFalse(HiddenValue::isMark($statusSlot[BotTableRow::status]), "status is mark for {$acceptKey}");
        }
    }

    /** Both open windows append each created bot with the count already held for its row. */
    public function testAdminAndViewerAppendTheCountsStoredWhenCreatesReachTheirWindows(): void
    {
        $windows = [ChatTableContext::bots => new TableWindowDescriptorDTO(sort: Hilos::$table->bots->defaultSort())];
        $readers = [self::ADMIN_KEY, self::VISITOR_KEY];
        foreach ($readers as $reader) {
            $this->subscribe(AdminBotsPage::class, [], $reader, $windows);
        }

        $first = Hilos::$db->bots->actions->create('ZZZ Tail A');
        $second = Hilos::$db->bots->actions->create('ZZZ Tail B');
        $event = Hilos::$db->events->actions->addMessage('Already published', botId: $second->id);
        try {
            self::applyBotMessageCountFact($second->id);
            foreach ([$first, $second] as $bot) {
                Hilos::$browser->record(SourceChange::dbCreated(ChatDbContext::bots, (string) $bot->id, $bot->toArray()));
            }
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            $counts = [];
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                $envelope = $signal->data;
                if ($envelope instanceof WebSocketSignalData && $envelope->data instanceof TableViewportAppendDTO) {
                    $row = $envelope->data->row;
                    $counts[$envelope->targetAcceptKey][$row[BrowserPageSignalData::rowKey]] =
                        $row[PagePayload::slots][ChatDbContext::bots][BotTableRow::messageCount];
                }
            }
            foreach ($readers as $reader) {
                self::assertSame([$first->id => 0, $second->id => 1], $counts[$reader] ?? []);
            }
        } finally {
            Hilos::$db->events->actions->deleteByIds([$event->id]);
            $second->actions->delete();
            $first->actions->delete();
        }
    }

    public function testBotsWindowSortsByActiveBeforePaging(): void
    {
        $inactive = Hilos::$db->bots->actions->create(name: 'Inactive Helper Bot', active: false);
        try {
            $window = Hilos::$table->bots->getPage(new TableQueryDTO(
                search: 'Helper Bot',
                sort: TableSortOrderDTO::of(new TableSortDTO(BotTableRow::active)),
                limit: 1,
            ));
            self::assertCount(1, $window->rows);
            self::assertSame($inactive->id, $window->rows[0]->getRowKey());
        } finally {
            $inactive->actions->delete();
        }
    }

    /** Editing a bot keeps the held source order when the requested count sort is obsolete. */
    public function testHeldBotsWindowKeepsSourceOrderAfterAnEditWithAnObsoleteSort(): void
    {
        $later = Hilos::$db->bots->actions->create('Later Helper Bot');
        $event = Hilos::$db->events->actions->addMessage('Helper reply', botId: $this->botId);
        try {
            self::applyBotMessageCountFact($this->botId);
            $descriptor = new TableWindowDescriptorDTO(sort: TableSortOrderDTO::of(new TableSortDTO(BotTableRow::messageCount)));
            $frames = $this->subscribe(AdminBotsPage::class, [], self::ADMIN_KEY, [ChatTableContext::bots => $descriptor]);
            $rows = $this->window($frames, ChatTableContext::bots)[TableWindowSignalData::rows];
            $ids = array_column($rows, BrowserPageSignalData::rowKey);
            $byId = array_column($rows, PagePayload::slots, BrowserPageSignalData::rowKey);
            self::assertSame(1, $byId[$this->botId][ChatDbContext::bots][BotTableRow::messageCount]);
            self::assertSame(0, $byId[$later->id][ChatDbContext::bots][BotTableRow::messageCount]);
            self::assertLessThan(array_search($later->id, $ids, true), array_search($this->botId, $ids, true));

            $viewport = Hilos::$sr->getTableViewport(self::ADMIN_KEY, ChatTableContext::bots);
            self::assertNotNull($viewport);
            self::assertNull($viewport->rowAnchors()[$this->botId]);
            $later->actions->update(description: 'Edited helper');
            Hilos::$browser->record(SourceChange::dbUpdated(ChatDbContext::bots, (string) $later->id, [BotTableRow::description => 'Edited helper']));
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            $edits = [];
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                if ($signal->data instanceof WebSocketSignalData && $signal->data->targetAcceptKey === self::ADMIN_KEY) {
                    $delta = $signal->data->data;
                    if ($delta instanceof TableViewportDeltaDTO && (int) $delta->rowKey === $later->id) {
                        $edits[] = $delta;
                    }
                }
            }
            self::assertCount(1, $edits);
            self::assertSame(TableViewportDeltaDTO::KIND_ROW_UPDATED, $edits[0]->kind);
            self::assertSame('Edited helper', $edits[0]->row[PagePayload::slots][ChatDbContext::bots][BotTableRow::description]);
            self::assertArrayNotHasKey(BotTableRow::messageCount, $edits[0]->row[PagePayload::slots][ChatDbContext::bots]);
            self::assertNull($edits[0]->position);
            self::assertSame(array_map(strval(...), $ids), $viewport->rowIds());
        } finally {
            Hilos::$db->events->actions->deleteByIds([$event->id]);
            $later->actions->delete();
        }
    }

    /**
     * A viewer receives superfan agent statuses (both list and detail) with all fields shown.
     */
    public function testAViewerSeesSuperfanStatusesWithAllFieldsShown(): void
    {
        foreach ([self::ANONYMOUS_KEY, self::VISITOR_KEY] as $acceptKey) {
            $listFrames = $this->subscribe(SuperfansPage::class, [], $acceptKey);
            $listSlots = $this->declarativeRow($listFrames, SuperfanAgentStatusesBrowserTable::TABLE)[PagePayload::slots];
            $listSuperfan = $listSlots[ChatRtContext::superfanAgentStatuses];
            self::assertSame(self::SUPERFAN_AGENT_ID, $listSuperfan[SuperfanAgentStatus::agentId]);
            self::assertSame(SuperfanRunStatus::FAILED->value, $listSuperfan[SuperfanAgentStatus::status]);
            self::assertFalse(HiddenValue::isMark($listSuperfan[SuperfanAgentStatus::agentId]));
            self::assertFalse(HiddenValue::isMark($listSuperfan[SuperfanAgentStatus::status]));
            self::assertFalse(HiddenValue::isMark($listSuperfan[SuperfanAgentStatus::updatedAt]));

            $detailFrames = $this->subscribe(
                SuperfanPage::class,
                [HilosPageRouteParams::HILOS_SUPERFAN_AGENT_ID => self::SUPERFAN_AGENT_ID],
                $acceptKey,
            );
            $detailSlots = $this->declarativeRow($detailFrames, SuperfanAgentStatusDetailBrowserTable::TABLE)[PagePayload::slots];
            $detailSuperfan = $detailSlots[ChatRtContext::superfanAgentStatuses];
            self::assertSame(self::SUPERFAN_AGENT_ID, $detailSuperfan[SuperfanAgentStatus::agentId]);
            self::assertSame(SuperfanRunStatus::FAILED->value, $detailSuperfan[SuperfanAgentStatus::status]);
            self::assertFalse(HiddenValue::isMark($detailSuperfan[SuperfanAgentStatus::agentId]));
            self::assertFalse(HiddenValue::isMark($detailSuperfan[SuperfanAgentStatus::status]));
            self::assertFalse(HiddenValue::isMark($detailSuperfan[SuperfanAgentStatus::updatedAt]));
        }
    }

    /**
     * An admin receives the chat admin pages with real data and no hidden marks.
     *
     * @throws JsonException When JSON serialization fails
     */
    public function testAnAdminIsSentThePagesWithoutASingleMark(): void
    {
        $frames = [
            ...$this->subscribe(AdminBotsPage::class, [], self::ADMIN_KEY, [
                ChatTableContext::bots => new TableWindowDescriptorDTO(limit: TableConstants::NO_LIMIT),
            ]),
            ...$this->subscribe(SuperfansPage::class, [], self::ADMIN_KEY),
            ...$this->subscribe(
                SuperfanPage::class,
                [HilosPageRouteParams::HILOS_SUPERFAN_AGENT_ID => self::SUPERFAN_AGENT_ID],
                self::ADMIN_KEY,
            ),
        ];

        self::assertStringNotContainsString(HiddenValue::KEY, json_encode(self::payloads($frames), JSON_THROW_ON_ERROR));
    }

    /**
     * Applies the count written by the message trigger to the held bot row.
     *
     * @param int $botId Bot whose count the message changed
     */
    private static function applyBotMessageCountFact(int $botId): void
    {
        $count = (int) Database::sql('SELECT message_count FROM bot WHERE id = ?', [$botId])->field(EntityBot::message_count);
        self::assertTrue(DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData(
            ChatDbContext::bots,
            (string) $botId,
            [EntityBot::message_count => $count],
            previous: [EntityBot::message_count => Hilos::$db->bots[$botId]->messageCount],
        ))->memoryChanged);
    }

    /**
     * Subscribes to a page on behalf of a connection and collects queued WebSocket frames.
     *
     * @param class-string<AbstractPage> $pageClass Page being opened
     * @param array<string, string> $params Route parameters
     * @param string $acceptKey Connection accept key
     * @param array<string, TableWindowDescriptorDTO> $tableWindows Windows the tab holds, by table key
     * @return list<array{name: string, data: SignalDataInterface}> Queued browser frames in delivery order
     */
    private function subscribe(
        string $pageClass,
        array $params = [],
        string $acceptKey = self::ANONYMOUS_KEY,
        array $tableWindows = [],
    ): array {
        while (Hilos::$sr->getNextQueuedSignal() !== null) {
        }
        Hilos::$sr->subscribeToPage($pageClass::PAGE, new WebSocketPageSubscribeSignalDTO($acceptKey, $pageClass::PAGE, $params, $tableWindows));
        if ($tableWindows !== []) {
            Hilos::$sr->reportTableWindows($acceptKey, $tableWindows);
        }
        ExecutionContext::run(new ExecutionFrame(acceptKey: $acceptKey), static function () use ($pageClass, $params, $acceptKey): void {
            new $pageClass(new DemoHilosLegalAgent())->onSubscribe($acceptKey, new PageRouteParams($params));
        });
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData) {
                $frames[] = ['name' => $signal->signalName->getName(), 'data' => $signal->data->data];
            }
        }

        return $frames;
    }

    /**
     * Extracts the single row of a declarative browser table from page response payloads.
     *
     * @param list<array{name: string, data: SignalDataInterface}> $frames Frames of one subscription
     * @param string $tableKey Declarative table identifier
     * @return array<string, mixed> The one row of the declarative table
     */
    private function declarativeRow(array $frames, string $tableKey): array
    {
        foreach (self::payloads($frames) as $payload) {
            $rows = $payload[PageResponseSignalData::payload][PagePayload::tables][$tableKey][PagePayload::rows] ?? null;
            if (is_array($rows)) {
                self::assertCount(1, $rows);

                return $rows[0];
            }
        }
        self::fail("No page answer carried the {$tableKey} table");
    }

    /**
     * Extracts the window payload of a viewport table from page response payloads.
     *
     * @param list<array{name: string, data: SignalDataInterface}> $frames Frames of one subscription
     * @param string $tableKey Viewport table whose window is read
     * @return array<string, mixed> The window section of that table
     */
    private function window(array $frames, string $tableKey): array
    {
        foreach (self::payloads($frames) as $payload) {
            $window = $payload[PageResponseSignalData::payload][PagePayload::windows][$tableKey] ?? null;
            if (is_array($window)) {
                return $window;
            }
        }
        self::fail("No page answer carried the window of {$tableKey}");
    }

    /**
     * Extracts wire payload arrays from page response frames.
     *
     * @param list<array{name: string, data: SignalDataInterface}> $frames Frames of one subscription
     * @return list<array<string, mixed>> Wire arrays of the page answers among them
     */
    private static function payloads(array $frames): array
    {
        return array_values(array_map(
            static fn(array $frame): array => $frame['data']->toArray(),
            array_filter($frames, static fn(array $frame): bool => $frame['name'] === SignalTypeConstants::PAGE_RESPONSE),
        ));
    }
}

/**
 * Router answering from the chat demo's topology rather than the framework's bare one.
 */
final class AdminViewModeChatAdminRouter extends SignalRouter
{
    /**
     * @return class-string<Hilos> The chat demo's facade
     */
    protected function hilosClass(): string
    {
        return Hilos::class;
    }
}
