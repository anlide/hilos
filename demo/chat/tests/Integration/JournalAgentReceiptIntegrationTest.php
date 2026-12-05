<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Demo\Chat\Agents\BotAgent;
use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Agents\LibraryAgent;
use Demo\Chat\Constants\ChatEventType;
use Demo\Chat\Constants\ChatSignalConstants;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Core\Router\DTO\BotMessageSignalData;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Database;
use Demo\Chat\Database\Entity\Item\Bot as EntityBot;
use Demo\Chat\Database\Settings\SettingsCatalog;
use Demo\Chat\Database\View\Item\Bot;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\AdminBotsPage;
use Demo\Chat\Runtime\State\Item\BotAgentStatus;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Tables\Bot\BotTableRow;
use Demo\Chat\Tables\ChatTableContext;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Migration;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\HilosException;
use Hilos\LLM\Contract\AsyncChatLLMInterface;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\TimeHelper;
use JsonException;
use Random\RandomException;
use ReflectionProperty;

/** Autonomous agent receipts attribute real journaled writes and end without leaking to later work. */
final class JournalAgentReceiptIntegrationTest extends IntegrationTestCase
{
    private const string KEY_PREFIX = 'journal.receipt.hil1450.';

    private const string EMPTY_ACTION = 'journal.receipt.agent.empty';

    private const string HUMAN_ACTION = 'journal.receipt.web.setting';

    /** @var array<string, int> Journal high water marks before the case */
    private array $baseline = [];

    private ?TriggerFixtureState $triggerFixture = null;

    private bool $triggerInstallationStarted = false;

    /** @var list<array<string, mixed>> Trigger definitions present before the case */
    private array $originalTriggers = [];

    private ?SignalRouter $previousRouter = null;

    private ?string $previousAgentId = null;

    private JournalAgentReceiptTestAgent $writer;

    private string $settingKey;

    private int $settingId;

    private ?int $botId = null;

    private ?ChatAgent $recipient = null;

    private ?int $humanAuthorId = null;

    private ?int $humanMessageEventId = null;

    private ?JournalReceiptSyncWorker $triggerWorker = null;

    /**
     * @throws HilosException When the scoped setting write or journal query fails
     * @throws JsonException When the journal record key is not valid JSON
     */
    public function testAutonomousWriteCreatesOneAgentReceiptAndJournalRow(): void
    {
        $receiptId = $this->underAgent($this->writer, fn (): ?int => $this->writer->writeSetting($this->settingKey, 'autonomous'));

        $this->assertNotNull($receiptId);
        $this->assertAgentReceiptAttribution($receiptId);
        $this->assertSame(1, $this->newReceiptCount());
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT l.`receipt_id`, l.`record_key`, l.`mutation_type`, t.`name`"
            . " FROM {$database}.`hilos_change_log` l JOIN {$database}.`hilos_change_log_table` t ON t.`id` = l.`table_id`"
            . ' WHERE l.`receipt_id` = ?', [$receiptId]);
        $rows = Database::rows();
        $this->assertCount(1, $rows);
        $this->assertSame((string) $receiptId, $rows[0]['receipt_id']);
        $this->assertSame('hilos_setting', $rows[0]['name']);
        $this->assertSame('update', $rows[0]['mutation_type']);
        $this->assertSame([$this->settingId], json_decode($rows[0]['record_key'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertReceiptContextCleared();
    }

    /** @throws HilosException When an empty scope, no-op setting write, or journal query fails */
    public function testEmptyAndNoopScopesDeleteTheirReceipts(): void
    {
        $emptyId = $this->underAgent($this->writer, fn (): ?int => JournalReceiptScope::run(
            JournalReceiptData::agent(self::EMPTY_ACTION, $this->writer->getId()),
            static fn (): ?int => JournalReceiptScope::currentId(),
        ));
        $this->assertNotNull($emptyId);
        $this->assertNull($this->receipt($emptyId));
        $this->assertSame(0, $this->logCount($emptyId));
        $this->assertReceiptContextCleared();

        $noopId = $this->underAgent($this->writer, fn (): ?int => $this->writer->writeSetting($this->settingKey, 'initial'));
        $this->assertNotNull($noopId);
        $this->assertNotSame($emptyId, $noopId);
        $this->assertNull($this->receipt($noopId));
        $this->assertSame(0, $this->logCount($noopId));
        $this->assertSame(0, $this->newReceiptCount());
        $this->assertReceiptContextCleared();
    }

    /** @throws HilosException When a settings write, receipt scope, or journal query fails */
    public function testAutonomousAndUnscopedWritesDoNotBorrowPreviousHumanAttribution(): void
    {
        $humanId = $this->underAgent($this->writer, fn (): ?int => JournalReceiptScope::run(
            JournalReceiptData::web(101, 202, 303, self::HUMAN_ACTION, 'receipt-page-agent'),
            function (): ?int {
                Hilos::$db->settings[$this->settingKey]->actions->updateValue('human');
                return JournalReceiptScope::currentId();
            },
        ));
        $this->assertNotNull($humanId);
        $humanReceipt = $this->receipt($humanId);
        $this->assertNotNull($humanReceipt);
        $this->assertSame('101', $humanReceipt['actor_user_id']);
        $this->assertSame('202', $humanReceipt['subject_user_id']);
        $this->assertSame('303', $humanReceipt['session_id']);
        $this->assertSame('web', $humanReceipt['channel']);
        $this->assertSame(self::HUMAN_ACTION, $humanReceipt['action']);
        $this->assertSame('receipt-page-agent', $humanReceipt['agent']);
        $this->assertSame('session #303', $humanReceipt['source']);
        $this->assertReceiptContextCleared();

        $agentId = $this->underAgent($this->writer, fn (): ?int => $this->writer->writeSetting($this->settingKey, 'autonomous'));
        $this->assertNotNull($agentId);
        $this->assertNotSame($humanId, $agentId);
        $this->assertAgentReceiptAttribution($agentId);
        $this->assertSame(1, $this->logCount($humanId));
        $this->assertSame(1, $this->logCount($agentId));
        $this->assertSame(2, $this->newReceiptCount());
        $this->assertReceiptContextCleared();

        $this->underAgent($this->writer, function (): void {
            Hilos::$db->settings[$this->settingKey]->actions->updateValue('outside-receipt');
        });
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT `receipt_id` FROM {$database}.`hilos_change_log` WHERE `id` > ? ORDER BY `id` DESC LIMIT 1",
            [$this->baseline['hilos_change_log']]);
        $unscopedRow = Database::row();
        $this->assertNotNull($unscopedRow);
        $this->assertNull($unscopedRow['receipt_id']);
        $this->assertSame($humanReceipt, $this->receipt($humanId));
        $this->assertAgentReceiptAttribution($agentId);
        $this->assertSame(2, $this->newReceiptCount());
        $this->assertReceiptContextCleared();
    }

    /**
     * A bot's reply hands its receipt to the chat, journals the counter change and refreshes the held profile.
     *
     * @throws HilosException When the bot handover, message write, or journal query fails
     */
    public function testCompletedBotResultHandsReceiptToChatAndKeepsItsCounterChange(): void
    {
        $humanId = $this->underAgent($this->writer, fn (): ?int => JournalReceiptScope::run(
            JournalReceiptData::web(101, 202, 303, self::HUMAN_ACTION, 'receipt-page-agent'),
            function (): ?int {
                Hilos::$db->settings[$this->settingKey]->actions->updateValue('human');
                return JournalReceiptScope::currentId();
            },
        ));
        $this->assertNotNull($humanId);
        $humanReceipt = $this->receipt($humanId);
        $this->assertNotNull($humanReceipt);
        $this->assertReceiptContextCleared();

        $router = new JournalReceiptSyncRouter();
        Hilos::$sr = $router;
        $bot = $this->botWithCompletedResult("  An autonomous bot reply\n");
        $heldProfile = Hilos::$db->bots[$this->botId];
        $this->assertFirstWindowCount('before-bot-reply', 0);
        $this->drainSignals();
        $before = microtime(true);
        $this->underAgent($bot, static fn () => $bot->onTick());
        $sentAt = (new ReflectionProperty($bot, 'lastMessageSentAt'))->getValue($bot);
        $this->assertGreaterThanOrEqual($before, $sentAt);
        $this->assertLessThanOrEqual(microtime(true), $sentAt);
        $this->assertFalse((new ReflectionProperty($bot, 'generationInFlight'))->getValue($bot));

        $frame = $this->nextBotMessage();
        $this->assertInstanceOf(AgentSignalData::class, $frame->data);
        $this->assertInstanceOf(BotMessageSignalData::class, $frame->data->data);
        $this->assertSame($this->botId, $frame->data->data->botId);
        $this->assertSame('An autonomous bot reply', $frame->data->data->message);
        $this->assertSame('bot_message', $frame->signalName->getName());
        $receiptId = $frame->data->receiptId;
        $this->assertNotNull($receiptId);
        $this->assertNotSame($humanId, $receiptId);
        $receipt = $this->receipt($receiptId);
        $this->assertNotNull($receipt);
        $this->assertNull($receipt['actor_user_id']);
        $this->assertNull($receipt['subject_user_id']);
        $this->assertNull($receipt['session_id']);
        $this->assertSame('agent', $receipt['channel']);
        $this->assertSame('bot_message', $receipt['action']);
        $this->assertSame('bot:' . $this->botId, $receipt['source']);
        $this->assertSame($bot->getId(), $receipt['agent']);
        $this->assertSame(1, (int) $receipt['open_handovers']);
        $this->assertSame(0, $this->logCount($receiptId));
        $this->assertSame(2, $this->newReceiptCount());
        $this->assertReceiptContextCleared();

        $this->recipient = new ChatAgent();
        OwnershipDeclaration::claimAll($this->recipient);
        $this->underAgent($this->recipient, fn () => JournalReceiptScope::join(
            $receiptId,
            $this->recipient->getId(),
            function () use ($frame, $receiptId): void {
                $this->assertSame($receiptId, JournalReceiptScope::currentId());
                Database::sql('SELECT @hilos_receipt AS `id`');
                $this->assertSame((string) $receiptId, Database::field('id'));
                $this->recipient->onSignalAgent(
                    $frame->data, SignalSource::describe($frame->signalSource), $frame->signalName->getName(),
                );
                $this->assertSame(1, $this->storedBotCount());
                $this->assertCounterIncrement($receiptId);
            },
        ));

        Database::sql('SELECT `event_id` FROM `event_message` WHERE `author_bot_id` = ?', [$this->botId]);
        $messages = Database::rows();
        $this->assertCount(1, $messages);
        $this->assertSame('An autonomous bot reply', Hilos::$db->eventMessages[(int) $messages[0]['event_id']]->message);
        $this->assertTriggerDelivery($router, $receiptId, $this->botId);
        $this->assertFirstWindowCount('after-bot-reply', 1);
        $this->assertSame($heldProfile, Hilos::$db->bots[$this->botId]);
        $this->assertSame(1, $heldProfile->messageCount);
        $this->assertEditsKeepPublishedCount($bot);
        $closedReceipt = $this->receipt($receiptId);
        $this->assertNotNull($closedReceipt);
        $this->assertSame($this->recipient->getId(), $closedReceipt['agent']);
        $this->assertSame(0, (int) $closedReceipt['open_handovers']);
        $this->assertSame(1, $this->logCount($receiptId));
        $this->assertSame(2, $this->newReceiptCount());
        $this->assertSame($humanReceipt, $this->receipt($humanId));
        $this->assertReceiptContextCleared();

        $this->underAgent($this->writer, function (): void {
            Hilos::$db->settings[$this->settingKey]->actions->updateValue('after-bot-handover');
        });
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT `receipt_id` FROM {$database}.`hilos_change_log` WHERE `id` > ? ORDER BY `id` DESC LIMIT 1",
            [$this->baseline['hilos_change_log']]);
        $this->assertNull(Database::field('receipt_id'));
        $this->assertSame($humanReceipt, $this->receipt($humanId));
        $this->assertReceiptContextCleared();
    }

    /** Human messages leave the bot count alone, and a rolled-back bot message leaves no change. */
    public function testHumanMessageAndRolledBackBotMessageLeaveNoCounterChange(): void
    {
        $this->botId = (int) Hilos::$db->bots->actions->create('Receipt Bot')->id;
        $this->recipient = new ChatAgent();
        OwnershipDeclaration::claimAll($this->recipient);
        $this->underAgent($this->recipient, fn () => JournalReceiptScope::run(
            JournalReceiptData::agent(ChatSignalConstants::BOT_MESSAGE, $this->recipient->getId()),
            function (): void {
                $receiptId = JournalReceiptScope::currentId();
                $this->assertNotNull($receiptId);
                Database::transactionStart();
                try {
                    Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('Human author')");
                    $userId = Database::lastInsertId();
                    $logsBefore = $this->logCount($receiptId);
                    Hilos::$db->events->actions->addMessage('Human message', userId: $userId);
                    $this->assertSame(0, $this->storedBotCount());
                    $this->assertSame($logsBefore, $this->logCount($receiptId));

                    $event = Hilos::$db->events->actions->addMessage('Bot message', botId: $this->botId);
                    $eventId = $event->id;
                    $this->assertNotNull($eventId);
                    $this->assertSame(1, $this->storedBotCount());
                    $this->assertCounterIncrement($receiptId);
                } finally {
                    Database::transactionRollback();
                }
                $this->assertSame([], Database::sql('SELECT `event_id` FROM `event_message` WHERE `event_id` = ?', [$eventId])->rows());
                $this->assertSame(0, $this->storedBotCount());
                $this->assertSame(0, $this->logCount($receiptId));
            },
        ));
        $this->assertSame(0, $this->newReceiptCount());
        $this->assertReceiptContextCleared();
    }

    /** The bot opens the receipt and the committed chat write supplies its writer. */
    public function testDeliveredBotReplyFactsAttributeTheReceiptToChat(): void
    {
        $router = new JournalReceiptSyncRouter();
        Hilos::$sr = $router;
        $bot = $this->botWithCompletedResult('An autonomous bot reply');
        $heldProfile = Hilos::$db->bots[$this->botId];
        $this->underAgent($bot, static fn () => $bot->onTick());
        $frame = $this->nextBotMessage();
        $this->assertInstanceOf(AgentSignalData::class, $frame->data);
        $receiptId = $frame->data->receiptId;
        $this->assertNotNull($receiptId);
        $this->recipient = new ChatAgent();
        OwnershipDeclaration::claimAll($this->recipient);
        $this->underAgent($this->recipient, fn () => JournalReceiptScope::join(
            $receiptId,
            $this->recipient->getId(),
            fn () => $this->recipient->onSignalAgent(
                $frame->data, SignalSource::describe($frame->signalSource), $frame->signalName->getName(),
            ),
        ));
        $this->assertSame([
            [ChatDbContext::events, $receiptId, $this->recipient->getId()],
            [ChatDbContext::eventMessages, $receiptId, $this->recipient->getId()],
        ], $this->receiptFacts($this->queuedRowFacts()));

        $this->assertTriggerDelivery($router, $receiptId, $this->botId);
        $this->assertSame($heldProfile, Hilos::$db->bots[$this->botId]);
        $this->assertSame(1, $heldProfile->messageCount);
        $botFacts = array_values(array_filter(
            $this->queuedRowFacts(),
            static fn (DbSyncSignalDataInterface $fact): bool => $fact->collectionKey === ChatDbContext::bots,
        ));
        $this->assertCount(1, $botFacts);
        $this->assertInstanceOf(DbSyncUpdatedSignalData::class, $botFacts[0]);
        $this->assertSame((string) $this->botId, $botFacts[0]->idString);
        $this->assertSame([EntityBot::message_count => 1], $botFacts[0]->row);
        $this->assertNull($botFacts[0]->receiptId);
        $this->assertNull($botFacts[0]->writerAgentId);
        $closedReceipt = $this->receipt($receiptId);
        $this->assertNotNull($closedReceipt);
        $this->assertSame(0, (int) $closedReceipt['open_handovers']);
        $this->assertSame($this->recipient->getId(), $closedReceipt['agent']);
        $this->assertSame($bot->getId(), $closedReceipt['source']);
        $this->assertSame(1, $this->newReceiptCount());
        $this->assertReceiptContextCleared();
    }

    /** A committed human message reaches the journal without notifying the bot library. */
    public function testCommittedHumanMessageDoesNotNotifyTheBotLibrary(): void
    {
        $this->botId = (int) Hilos::$db->bots->actions->create('Receipt Bot')->id;
        $heldProfile = Hilos::$db->bots[$this->botId];
        $this->humanAuthorId = Hilos::$db->users->actions->createWithName('Human author')->id;
        $this->assertNotNull($this->humanAuthorId);
        $this->recipient = new ChatAgent();
        OwnershipDeclaration::claimAll($this->recipient);
        $router = new JournalReceiptSyncRouter();
        Hilos::$sr = $router;

        $receiptId = $this->underAgent($this->recipient, fn (): ?int => JournalReceiptScope::run(
            JournalReceiptData::agent(ChatSignalConstants::MESSAGE, $this->recipient->getId()),
            function (): ?int {
                Database::transaction(DatabaseNames::PRIMARY, function (): void {
                    $this->humanMessageEventId = Hilos::$db->events->actions->addMessage('Human message', userId: $this->humanAuthorId)->id;
                });
                return JournalReceiptScope::currentId();
            },
        ));

        $this->assertNotNull($receiptId);
        $this->assertNotNull($this->humanMessageEventId);
        $this->assertTriggerDelivery($router, $receiptId, null);
        $this->assertSame([], $this->counterChangesAboveBaseline());
        $this->assertSame(0, $heldProfile->messageCount);
        $this->assertNull($this->receipt($receiptId));
        $this->assertReceiptContextCleared();
    }

    /**
     * A bot message written past Hilos::$db under a receipt journals the trigger's counter change and leaves the holder.
     *
     * boundary: stays after HIL-2425/HIL-2426 — raw SQL reaches no owner (change-log.md, The Owners Of The Rows It Touches)
     */
    public function testRawBotMessageUnderReceiptJournalsTriggerChangeAndLeavesHolder(): void
    {
        $heldProfile = $this->rawMessageFixture();
        $receiptId = $this->underAgent($this->recipient, fn (): ?int => JournalReceiptScope::run(
            JournalReceiptData::agent(ChatSignalConstants::BOT_MESSAGE, $this->recipient->getId()),
            function (): ?int {
                $this->insertRawBotMessage('Raw bot message under a receipt');
                return JournalReceiptScope::currentId();
            },
        ));
        $collections = array_map(static fn (DbSyncSignalDataInterface $fact): string => $fact->collectionKey, $this->queuedRowFacts());

        $this->assertNotNull($receiptId);
        $this->assertSame(1, $this->storedBotCount());
        $this->assertSame([$this->triggerCounterChange((string) $receiptId)], $this->counterChangesAboveBaseline());
        $this->assertSame($heldProfile, Hilos::$db->bots[$this->botId]);
        $this->assertSame(0, $heldProfile->messageCount);
        $this->assertSame([HilosDbContext::changeLogReceipts], array_values(array_unique($collections)));
        $this->assertReceiptContextCleared();
    }

    /**
     * The same write outside any receipt journals the trigger's counter change without a receipt and leaves the holder.
     *
     * boundary: stays after HIL-2425/HIL-2426 — a write without a receipt reaches no owner (change-log.md, The Owners Of The Rows It Touches)
     */
    public function testRawBotMessageOutsideReceiptJournalsTriggerChangeWithoutReceipt(): void
    {
        $heldProfile = $this->rawMessageFixture();
        $this->underAgent($this->recipient, fn () => $this->insertRawBotMessage('Raw bot message outside a receipt'));

        $this->assertSame([], $this->queuedRowFacts());
        $this->assertSame(1, $this->storedBotCount());
        $this->assertSame([$this->triggerCounterChange(null)], $this->counterChangesAboveBaseline());
        $this->assertSame($heldProfile, Hilos::$db->bots[$this->botId]);
        $this->assertSame(0, $heldProfile->messageCount);
        $this->assertSame(0, $this->newReceiptCount());
        $this->assertReceiptContextCleared();
    }

    /** @throws HilosException When the fixture, tick, or receipt query fails */
    public function testEmptyBotResultAndIdleTickNeverOpenAReceipt(): void
    {
        $bot = $this->botWithCompletedResult(" \t\n ");
        (new ReflectionProperty($bot, 'lastMessageSentAt'))->setValue($bot, 123.0);
        $this->drainSignals();
        Database::sql('SELECT LAST_INSERT_ID(0)');

        $this->underAgent($bot, static fn () => $bot->onTick());
        $this->assertNoReceiptOpened();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
        $this->assertSame(0, $this->newReceiptCount());
        $this->assertSame(123.0, (new ReflectionProperty($bot, 'lastMessageSentAt'))->getValue($bot));
        $this->assertFalse((new ReflectionProperty($bot, 'generationInFlight'))->getValue($bot));
        $this->assertReceiptContextCleared();

        $this->underAgent($bot, static fn () => $bot->onTick());
        $this->assertNoReceiptOpened();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
        $this->assertSame(0, $this->newReceiptCount());
        $this->assertSame(123.0, (new ReflectionProperty($bot, 'lastMessageSentAt'))->getValue($bot));
        $this->assertReceiptContextCleared();
    }

    /**
     * The agent's claim and an isolated settings row live beside the installed service triggers.
     *
     * @throws HilosException When the database, triggers, or fixture writer cannot start
     * @throws RandomException When the fixture key cannot be generated
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->triggerFixture = new TriggerFixtureState();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        $this->previousRouter = Hilos::$sr;
        $this->previousAgentId = ExecutionContext::currentAgentId();
        $this->originalTriggers = TriggerCatalog::read();
        $this->baseline = TriggerFixtureState::journalBaseline();
        $this->triggerInstallationStarted = true;
        JournalTriggerInstaller::apply();
        Hilos::initSignalRouter(new ChatSignalRouter());
        $this->writer = new JournalAgentReceiptTestAgent();
        $this->startAgent($this->writer);
        $this->settingKey = self::KEY_PREFIX . RandomHelper::hex(8);
        $this->settingId = $this->underAgent($this->writer, fn (): int => (int) Hilos::$db->settings->actions->addOrphan(
            $this->settingKey,
            SettingsCatalogConstants::TYPE_STRING,
            'initial',
            SettingsCatalog::getCatalog(),
        )->id);
    }

    /**
     * Restores the trigger catalog and globals, removes only this case's rows, and releases its writer.
     *
     * @throws HilosException When fixture or journal cleanup fails
     */
    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                if (!$this->triggerInstallationStarted) {
                    return;
                }
                TriggerFixtureState::cleanUpJournal(
                    $this->baseline,
                    function (): void {
                        if ($this->recipient !== null) {
                            $rows = Database::sql('SELECT `event_id` FROM `event_message` WHERE `author_bot_id` = ?', [$this->botId])->rows();
                            $eventIds = array_map(static fn (array $row): int => (int)$row['event_id'], $rows);
                            if ($this->humanMessageEventId !== null) {
                                $eventIds[] = $this->humanMessageEventId;
                            }
                            $this->underAgent($this->recipient, static fn () => Hilos::$db->events->actions->deleteByIds($eventIds));
                        }
                    },
                    function (): void {
                        if ($this->humanAuthorId !== null) {
                            Hilos::$db->users[$this->humanAuthorId]->actions->delete();
                        }
                    },
                    function (): void {
                        if ($this->botId !== null && isset(Hilos::$db->bots[$this->botId])) {
                            Hilos::$db->bots[$this->botId]->actions->delete();
                        }
                    },
                    function (): void {
                        if (isset($this->settingKey)) {
                            $this->underAgent($this->writer, function (): void {
                                if (isset(Hilos::$db->settings[$this->settingKey])) {
                                    Hilos::$db->settings[$this->settingKey]->actions->delete();
                                }
                            });
                        }
                    },
                );
            },
            fn () => $this->triggerWorker?->handleDaemonMessage(new AgentStopDTO(LibraryAgent::AGENT_TYPE)),
            fn () => $this->triggerWorker?->handleDaemonMessage(new AgentStopDTO(DemoHilosChangeLogAgent::AGENT_TYPE)),
            function (): void {
                if ($this->recipient !== null) {
                    self::releaseFixtureClaims($this->recipient->getId());
                }
            },
            function (): void {
                if (isset($this->writer)) {
                    $this->stopFixtureAgent($this->writer);
                }
            },
            function (): void {
                if ($this->triggerFixture !== null) {
                    ExecutionContext::setCurrentAgentId($this->previousAgentId);
                    Hilos::$sr = $this->previousRouter;
                }
            },
            fn () => $this->triggerFixture?->restoreAfter($this->triggerInstallationStarted
                ? fn () => TriggerCatalog::replace($this->originalTriggers)
                : null),
            fn () => parent::tearDown(),
        );
    }

    /**
     * Uses the existing client property seam to drive the real result boundary without scheduling a request.
     *
     * @param string $text Completed model output
     * @return BotAgent Bot with one result ready to consume
     * @throws HilosException When the fixture bot or its LLM profile cannot be created
     */
    private function botWithCompletedResult(string $text): BotAgent
    {
        $this->botId = (int) Hilos::$db->bots->actions->create('Receipt Bot')->id;
        $bot = new BotAgent((string) $this->botId);
        $client = $this->createMock(AsyncChatLLMInterface::class);
        $client->method('hasResult')->willReturnOnConsecutiveCalls(true, false);
        $client->method('isBusy')->willReturn(false);
        $client->expects(self::once())->method('consumeResult')->willReturn($text);
        $client->expects(self::never())->method('startGenerate');
        (new ReflectionProperty($bot, 'chatClient'))->setValue($bot, $client);
        (new ReflectionProperty($bot, 'generationInFlight'))->setValue($bot, true);

        return $bot;
    }

    /**
     * @param string $acceptKey Connection opening its first bots window
     * @param int $expected Count the bot's entity slot should carry
     * @throws HilosException When the subscription cannot build the window
     */
    private function assertFirstWindowCount(string $acceptKey, int $expected): void
    {
        $windows = [ChatTableContext::bots => new TableWindowDescriptorDTO()];
        Hilos::$sr->subscribeToPage(
            AdminBotsPage::PAGE,
            new WebSocketPageSubscribeSignalDTO($acceptKey, AdminBotsPage::PAGE, [], $windows),
        );
        Hilos::$sr->reportTableWindows($acceptKey, $windows);
        $payload = Hilos::$browser->buildSubscribeSnapshot(AdminBotsPage::PAGE, $acceptKey, new PageRouteParams([]));
        $this->assertArrayHasKey(ChatTableContext::bots, $payload->windows);
        $rows = $payload->windows[ChatTableContext::bots][TableWindowSignalData::rows];
        $byId = array_column($rows, PagePayload::slots, BrowserPageSignalData::rowKey);
        $this->assertArrayHasKey($this->botId, $byId);
        $this->assertSame($expected, $byId[$this->botId][ChatDbContext::bots][BotTableRow::messageCount]);
    }

    /** Profile and status deltas preserve the committed count already delivered to the window. */
    private function assertEditsKeepPublishedCount(BotAgent $bot): void
    {
        $id = (string) $this->botId;
        $table = Hilos::$table->bots;
        Hilos::$db->bots[$this->botId]->actions->update(description: 'Updated profile');
        $profile = $table->buildMutationForSourceEvent(SourceChange::dbUpdated(
            ChatDbContext::bots, $id, [BotTableRow::description => 'Updated profile'],
        ));
        self::assertInstanceOf(BotTableRow::class, $profile?->row);
        self::assertSame('Updated profile', $profile->row->description);
        self::assertArrayNotHasKey(BotTableRow::messageCount, $profile->row->toArray());

        RtTruthSourceRegistry::register(ChatRtContext::botAgentStatuses, TruthSourceKeys::listed($id), $bot->getId());
        try {
            $this->underAgent($bot, fn () => Hilos::$rt->botAgentStatuses->actions->ensure($this->botId)->actions->markJoined());
            $status = $table->buildMutationForSourceEvent(SourceChange::rtUpdated(
                ChatRtContext::botAgentStatuses, $id, [BotAgentStatus::status => BotAgentStatus::STATUS_JOINED],
            ));
            self::assertInstanceOf(BotTableRow::class, $status?->row);
            self::assertSame(BotAgentStatus::STATUS_JOINED, $status->row->status);
            self::assertArrayNotHasKey(BotTableRow::messageCount, $status->row->toArray());
        } finally {
            RtTruthSourceRegistry::unregisterAgent($bot->getId());
        }
    }

    /**
     * @param JournalReceiptSyncRouter $router Router that captured the committed message's trigger frame
     * @param int $receiptId Receipt carried to the journal
     * @param ?int $updatedBotKey Bot row sent to the library, absent for a human message
     */
    private function assertTriggerDelivery(JournalReceiptSyncRouter $router, int $receiptId, ?int $updatedBotKey): void
    {
        $this->triggerWorker = new JournalReceiptSyncWorker();
        $delivered = $router->deliverTo($this->triggerWorker);

        $expected = [HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED];
        if ($updatedBotKey !== null) {
            $expected[] = HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS;
        }
        $this->assertSame($expected, array_map(static fn (SignalDTO $frame): string => $frame->signalName->getName(), $delivered));
        $this->assertInstanceOf(AgentSignalData::class, $delivered[0]->data);
        $this->assertInstanceOf(CustomTriggerFiredSignalData::class, $delivered[0]->data->data);
        $this->assertSame($receiptId, $delivered[0]->data->data->receiptId);
        $this->assertSame(ChatDbContext::eventMessages, $delivered[0]->data->data->collectionKey);
        if ($updatedBotKey !== null) {
            $this->assertInstanceOf(AgentSignalData::class, $delivered[1]->data);
            $this->assertInstanceOf(CustomTriggerRowsSignalData::class, $delivered[1]->data->data);
            $this->assertSame(ChatDbContext::bots, $delivered[1]->data->data->collectionKey);
            $this->assertSame([[$updatedBotKey]], $delivered[1]->data->data->updated);
        }
    }

    /** @return SignalDTO The real bot result's outgoing handover frame */
    private function nextBotMessage(): SignalDTO
    {
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($frame->signalName->getName() === ChatSignalConstants::BOT_MESSAGE) {
                return $frame;
            }
        }
        self::fail('The nonempty bot result owes a BOT_MESSAGE frame');
    }

    /**
     * @param int $id Receipt identifier
     * @return ?array<string, mixed> Stored receipt, or null after cleanup
     * @throws DatabaseException When the journal query fails
     */
    private function receipt(int $id): ?array
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT * FROM {$database}.`hilos_change_log_receipt` WHERE `id` = ?", [$id]);
        return Database::row();
    }

    /** @return int Persisted counter of the fixture bot in the current transaction */
    private function storedBotCount(): int
    {
        $value = Database::sql('SELECT `message_count` FROM `bot` WHERE `id` = ?', [$this->botId])->field('message_count');
        $this->assertNotNull($value);
        return (int) $value;
    }

    /** @param int $receiptId Receipt expected to carry the bot's first increment */
    private function assertCounterIncrement(int $receiptId): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $changes = Database::sql("SELECT l.record_key, f.name, c.old_value, c.new_value FROM {$database}.hilos_change_log l"
            . " JOIN {$database}.hilos_change_log_table t ON t.id = l.table_id"
            . " JOIN {$database}.hilos_change_log_change c ON c.log_id = l.id"
            . " JOIN {$database}.hilos_change_log_field f ON f.id = c.field_id"
            . " WHERE l.receipt_id = ? AND t.name = 'bot' AND l.mutation_type = 'update'", [$receiptId])->rows();
        $this->assertSame([[
            'record_key' => json_encode([$this->botId], JSON_THROW_ON_ERROR),
            'name' => 'message_count',
            'old_value' => '0',
            'new_value' => '1',
        ]], $changes);
    }

    /**
     * Creates the fixture bot and the chat agent whose claim also removes the raw events in tearDown.
     *
     * @return Bot The bot profile held by Hilos::$db before the raw write
     */
    private function rawMessageFixture(): Bot
    {
        $this->botId = (int) Hilos::$db->bots->actions->create('Receipt Bot')->id;
        $heldProfile = Hilos::$db->bots[$this->botId];
        $this->recipient = new ChatAgent();
        OwnershipDeclaration::claimAll($this->recipient);
        $this->drainSignals();
        return $heldProfile;
    }

    /**
     * Writes one bot message past Hilos::$db, so only the chat's own trigger moves the counter.
     *
     * @param string $message Message text
     */
    private function insertRawBotMessage(string $message): void
    {
        Database::sql('INSERT INTO `event` (`type`, `timestamp`) VALUES (?, ?)', [ChatEventType::MESSAGE_SENT->value, TimeHelper::nowMs()]);
        Database::sql('INSERT INTO `event_message` (`event_id`, `author_bot_id`, `message`) VALUES (?, ?, ?)',
            [Database::lastInsertId(), $this->botId, $message]);
    }

    /** @return list<array<string, ?string>> Counter changes of the fixture bot journaled above the case's high water mark */
    private function counterChangesAboveBaseline(): array
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        return Database::sql("SELECT l.receipt_id, f.name, c.old_value, c.new_value, c.custom_trigger_name FROM {$database}.hilos_change_log l"
            . " JOIN {$database}.hilos_change_log_table t ON t.id = l.table_id"
            . " JOIN {$database}.hilos_change_log_change c ON c.log_id = l.id"
            . " JOIN {$database}.hilos_change_log_field f ON f.id = c.field_id"
            . " WHERE l.id > ? AND t.name = 'bot' AND l.mutation_type = 'update' AND l.record_key = ?",
            [$this->baseline['hilos_change_log'], json_encode([$this->botId], JSON_THROW_ON_ERROR)])->rows();
    }

    /**
     * @param ?string $receiptId Receipt the change is journaled under, or null outside a receipt
     * @return array<string, ?string> The chat trigger's first increment of the fixture bot's counter
     */
    private function triggerCounterChange(?string $receiptId): array
    {
        return [
            'receipt_id' => $receiptId,
            'name' => 'message_count',
            'old_value' => '0',
            'new_value' => '1',
            'custom_trigger_name' => 'chat_bot_message_count',
        ];
    }

    /** @return list<DbSyncSignalDataInterface> Row facts queued since the last drain, in emission order */
    private function queuedRowFacts(): array
    {
        $facts = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($frame->data instanceof DbSyncSignalDataInterface) {
                $facts[] = $frame->data;
            }
        }
        return $facts;
    }

    /**
     * @param list<DbSyncSignalDataInterface> $facts Queued row facts
     * @return list<array{string, int, ?string}> Collection, receipt and writer of each fact written under a receipt
     */
    private function receiptFacts(array $facts): array
    {
        $attributed = [];
        foreach ($facts as $fact) {
            if ($fact->receiptId !== null) {
                $attributed[] = [$fact->collectionKey, $fact->receiptId, $fact->writerAgentId];
            }
        }
        return $attributed;
    }

    /** @throws DatabaseException When the primary session's last allocated identifier cannot be read */
    private function assertNoReceiptOpened(): void
    {
        Database::sql('SELECT LAST_INSERT_ID() AS `id`');
        $this->assertSame('0', Database::field('id'));
    }

    /**
     * @param int $id Receipt identifier
     * @throws DatabaseException When the receipt cannot be read
     */
    private function assertAgentReceiptAttribution(int $id): void
    {
        $receipt = $this->receipt($id);
        $this->assertNotNull($receipt);
        $this->assertNull($receipt['actor_user_id']);
        $this->assertNull($receipt['subject_user_id']);
        $this->assertNull($receipt['session_id']);
        $this->assertSame('agent', $receipt['channel']);
        $this->assertSame(JournalAgentReceiptTestAgent::WRITE_ACTION, $receipt['action']);
        $this->assertSame($this->writer->getId(), $receipt['source']);
        $this->assertSame($this->writer->getId(), $receipt['agent']);
        $this->assertSame(0, (int) $receipt['open_handovers']);
    }

    /** @throws DatabaseException When the primary connection attribution cannot be read */
    private function assertReceiptContextCleared(): void
    {
        Database::sql('SELECT @hilos_receipt AS `id`');
        $this->assertNull(Database::field('id'));
        $this->assertNull(JournalReceiptScope::currentId());
    }

    /**
     * @return int Receipts remaining above the case's high water mark
     * @throws DatabaseException When the receipt count cannot be read
     */
    private function newReceiptCount(): int
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT COUNT(*) AS `count` FROM {$database}.`hilos_change_log_receipt` WHERE `id` > ?",
            [$this->baseline['hilos_change_log_receipt']]);
        return (int) Database::field('count');
    }

    /**
     * @param int $receiptId Receipt whose journal rows are counted
     * @return int Journal rows attributed to this receipt
     * @throws DatabaseException When the journal count cannot be read
     */
    private function logCount(int $receiptId): int
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql("SELECT COUNT(*) AS `count` FROM {$database}.`hilos_change_log` WHERE `receipt_id` = ?", [$receiptId]);
        return (int) Database::field('count');
    }


}/** The declared owner used for autonomous settings writes. */
final class JournalAgentReceiptTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'journal_agent_receipt_test_agent';

    public const string WRITE_ACTION = 'journal.receipt.agent.setting';

    public const array OWNS_DB = [HilosDbContext::settings => TruthSourceOperation::ALL];

    /**
     * @param string $key Existing fixture setting key
     * @param string $value Value for the autonomous operation
     * @return ?int Receipt active during the write
     * @throws HilosException When the scoped setting write fails
     */
    public function writeSetting(string $key, string $value): ?int
    {
        return JournalReceiptScope::run(
            JournalReceiptData::agent(self::WRITE_ACTION, $this->getId()),
            static function () use ($key, $value): ?int {
                Hilos::$db->settings[$key]->actions->updateValue($value);
                return JournalReceiptScope::currentId();
            },
        );
    }

    /** The fixture keeps no work to finish on stop. */
    public function onStop(): void
    {
    }
}
