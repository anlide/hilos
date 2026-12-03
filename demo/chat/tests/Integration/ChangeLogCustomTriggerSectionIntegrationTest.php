<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\Hilos\DemoHilosChangeLogAgent;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Database\Database;
use Demo\Chat\Database\Entity\Item\Bot;
use Demo\Chat\Database\Entity\Item\EventMessage;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableColumnsPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableHistoryPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTablePage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTableTriggersPage;
use Demo\Chat\Pages\Hilos\ChangeLog\ChangeLogTablesPage;
use Demo\Chat\Tables\ChatTableContext;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\ChatPageRuntime;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\User;
use Hilos\Database\Schema\EntitySchemaAudit;
use Hilos\Fs\FsPath;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogEntryReadActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogReceiptReadActionDTO;
use Hilos\Pages\ChangeLog\HilosChangeLogDetailWire;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTableRow;
use Hilos\Tables\ChangeLog\HilosChangeLogTablesTableRow;
use Hilos\Tests\Fixtures\FixtureCleanup;

/** Reads custom trigger declarations and saved field attribution through the Chat Change Log section. */
final class ChangeLogCustomTriggerSectionIntegrationTest extends IntegrationTestCase
{
    private const string TEST_AGENT = 'change-log-custom-trigger-test';
    private const string ADMIN = 'custom-trigger-admin';
    private const string VIEWER = 'custom-trigger-viewer';
    private const string MESSAGE_TRIGGER = 'ChangeLogMessageAuthor';
    private const string SELF_TRIGGER = 'ChangeLogSelfBot';

    private ?ChatDatabasePair $pair = null;
    private ?ChatPageRuntime $runtime = null;
    private ?string $triggerPath = null;
    private DemoHilosChangeLogAgent $agent;
    private PageSignalRouter $router;

    /** Mounts browser routing and the service triggers on a disposable primary and journal pair. */
    protected function setUp(): void
    {
        $this->runtime = new ChatPageRuntime();
        parent::setUp();
        $this->pair = new ChatDatabasePair();
        $this->pair->open();
        $this->pair->migrateProject();
        $this->runtime->open(self::TEST_AGENT, new ChatSignalRouter(), self::INTEGRATION_WRITER);
        $this->agent = new DemoHilosChangeLogAgent();
        $this->router = new PageSignalRouter(new HilosPageFactory($this->agent, Hilos::class), new ActionRouteConfig(Hilos::getPageActionRoutes()));

        $servicePath = JournalTriggerFiles::path();
        $this->triggerPath = sys_get_temp_dir() . '/change-log-custom-trigger-' . bin2hex(random_bytes(6));
        FsPath::ensureDirectory($this->triggerPath);
        foreach (JournalTriggerFiles::entries($servicePath) as $entry) {
            if (preg_match(JournalTriggerFiles::SERVICE_FILE_PATTERN, $entry) === 1) {
                FsPath::copy($servicePath . '/' . $entry, $this->triggerPath . '/' . $entry);
            }
        }
        JournalTriggerFiles::setPath($this->triggerPath);
        JournalTriggerInstaller::apply();
    }

    /** Releases the isolated schemas and sessions and removes the temporary trigger directory. */
    protected function tearDown(): void
    {
        TriggerFixtureState::cleanUp(
            fn () => $this->pair?->close(),
            function (): void {
                if ($this->triggerPath !== null) {
                    FixtureCleanup::removeTree($this->triggerPath);
                }
            },
            fn () => parent::tearDown(),
            fn () => $this->runtime?->close(),
        );
    }

    /** The Tables window counts the source and each distinct target across declared statement kinds. */
    public function testTablesWindowCountsCustomTriggersOnAndIntoLiveTables(): void
    {
        $this->connect(self::ADMIN, true);
        FsPath::write($this->triggerPath . '/ChangeLogRegistrationMarker.sql', <<<'SQL'
            -- valid from migration #1
            -- inserts into hilos_setting
            -- deletes from hilos_setting
            -- deletes from hilos_moderation_rule
            CREATE TRIGGER `ChangeLogRegistrationMarker` AFTER INSERT ON `event_user_registration`
            FOR EACH ROW BEGIN
                DELETE FROM `hilos_setting` WHERE `key` = 'change_log_fixture.last_registration';
                INSERT INTO `hilos_setting` (`key`, `value`) VALUES ('change_log_fixture.last_registration', 'recorded');
                DELETE FROM `hilos_moderation_rule` WHERE `rule` = 'Obsolete registration fixture rule';
            END;
            SQL . "\n");
        FsPath::write($this->triggerPath . '/ChangeLogInactiveRegistration.sql.disabled', <<<'SQL'
            -- valid from migration #1
            CREATE TRIGGER `ChangeLogInactiveRegistration` AFTER DELETE ON `event_user_registration`
            FOR EACH ROW BEGIN
                DO 1;
            END;
            SQL . "\n");
        $botSource = self::triggerSourceSpelling(Bot::_table);
        FsPath::write($this->triggerPath . '/' . self::SELF_TRIGGER . '.sql', <<<SQL
            -- valid from migration #1
            -- writes bot: name
            CREATE TRIGGER `ChangeLogSelfBot` BEFORE INSERT ON `{$botSource}`
            FOR EACH ROW BEGIN
                SET NEW.`name` = 'Fixture bot';
            END;
            SQL . "\n");
        $this->installTriggers();
        $page = $this->subscribe(ChangeLogTablesPage::PAGE, windows: [ChatTableContext::hilosChangeLogTables => new TableWindowDescriptorDTO()]);
        $rows = array_column(self::windowSlots($page, ChatTableContext::hilosChangeLogTables, 'table'), null, HilosChangeLogTablesTableRow::name);

        foreach ([
            EventMessage::_table => [1, 0],
            Bot::_table => [1, 1],
            User::_table => [0, 1],
            'event_user_registration' => [1, 0],
            'hilos_setting' => [0, 1],
            'hilos_moderation_rule' => [0, 1],
            'hilos_session' => [0, 0],
        ] as $table => $counts) {
            self::assertArrayHasKey($table, $rows);
            self::assertSame($counts, [
                $rows[$table][HilosChangeLogTablesTableRow::customTriggersOn],
                $rows[$table][HilosChangeLogTablesTableRow::customTriggersInto],
            ], $table);
        }
        self::assertFalse($rows[EventMessage::_table][HilosChangeLogTablesTableRow::journaled]);
        self::assertNull($rows[EventMessage::_table][HilosChangeLogTablesTableRow::columns]);
        self::assertSame(2, $rows[Bot::_table][HilosChangeLogTablesTableRow::columns]['trig']);

        $overview = $this->subscribe(ChangeLogTablePage::PAGE, Bot::_table);
        $triggers = $this->subscribe(ChangeLogTableTriggersPage::PAGE, Bot::_table);
        $triggerRows = self::windowSlots($triggers, ChatTableContext::hilosChangeLogTableTriggers, 'trigger');
        self::assertSame($overview->payload->data[ChangeLogTablePage::SECTION]['triggers'], $triggerRows);
        self::assertSame($triggers->payload->data[ChangeLogTablePage::SECTION]['triggers'], $triggerRows);
        self::assertSame([
            'hilos_cl_bot_after_insert', 'hilos_cl_bot_after_update', 'hilos_cl_bot_after_delete', self::SELF_TRIGGER, self::MESSAGE_TRIGGER,
        ], array_column($triggerRows, 'name'));
        self::assertSame(Bot::_table, $triggerRows[3]['table']);
        self::assertSame(self::messageTrigger(), $triggerRows[4]);
    }

    /** Overview and Triggers open on the untracked source; Columns and History keep their journal requirement. */
    public function testUntrackedSourceAnswersOverviewAndTriggers(): void
    {
        $this->connect(self::ADMIN, true);
        $this->installTriggers();
        $overview = $this->subscribe(ChangeLogTablePage::PAGE, EventMessage::_table);
        $section = $overview->payload->data[ChangeLogTablePage::SECTION];
        self::assertSame(EventMessage::_table, $section['name']);
        self::assertFalse($section['journaled']);
        self::assertSame([self::messageTrigger()], $section['triggers']);

        $triggers = $this->subscribe(ChangeLogTableTriggersPage::PAGE, EventMessage::_table);
        self::assertSame($section, $triggers->payload->data[ChangeLogTablePage::SECTION]);
        self::assertSame($section['triggers'], self::windowSlots($triggers, ChatTableContext::hilosChangeLogTableTriggers, 'trigger'));

        foreach ([
            [ChangeLogTableColumnsPage::PAGE, EventMessage::_table],
            [ChangeLogTableHistoryPage::PAGE, EventMessage::_table],
            [ChangeLogTablePage::PAGE, strtoupper(EventMessage::_table)],
            [ChangeLogTableTriggersPage::PAGE, strtoupper(EventMessage::_table)],
            [ChangeLogTablePage::PAGE, 'missing_trigger_fixture_table'],
            [ChangeLogTableTriggersPage::PAGE, 'missing_trigger_fixture_table'],
        ] as [$page, $table]) {
            $error = $this->dispatchSubscription(self::ADMIN, $page, $table, []);
            self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $error);
            self::assertSame(HttpConstants::HTTP_NOT_FOUND, $error->httpCode);
            self::assertSame('not_found', $error->errorCode);
        }
    }

    /** The target's trigger window agrees with Overview, and both target columns show their storage. */
    public function testTargetsShowIncomingTriggerAndItsColumnPlacement(): void
    {
        $this->connect(self::ADMIN, true);
        $this->installTriggers();
        $overview = $this->subscribe(ChangeLogTablePage::PAGE, Bot::_table);
        $triggers = $this->subscribe(ChangeLogTableTriggersPage::PAGE, Bot::_table);
        $rows = self::windowSlots($triggers, ChatTableContext::hilosChangeLogTableTriggers, 'trigger');
        self::assertSame($overview->payload->data[ChangeLogTablePage::SECTION]['triggers'], $rows);
        self::assertSame($triggers->payload->data[ChangeLogTablePage::SECTION]['triggers'], $rows);
        self::assertSame([
            'hilos_cl_bot_after_insert', 'hilos_cl_bot_after_update', 'hilos_cl_bot_after_delete', self::MESSAGE_TRIGGER,
        ], array_column($rows, 'name'));
        self::assertSame(['service', 'service', 'service', 'custom'], array_column($rows, 'owner'));
        self::assertSame(self::messageTrigger(), $rows[3]);

        foreach ([
            [Bot::_table, Bot::priority, 'inline'],
            [User::_table, User::name, 'fact'],
        ] as [$table, $field, $storage]) {
            $page = $this->subscribe(ChangeLogTableColumnsPage::PAGE, $table);
            $section = $page->payload->data[ChangeLogTablePage::SECTION];
            self::assertSame($table, $section['name']);
            $rows = self::windowSlots($page, ChatTableContext::hilosChangeLogTableColumns, 'column');
            self::assertSame(array_slice($section['columns'], 0, count($rows)), $rows);
            $columns = array_column($rows, null, 'name');
            self::assertArrayHasKey($field, $columns);
            self::assertSame('trig', $columns[$field]['mode'], $table . '.' . $field);
            self::assertSame($storage, $columns[$field]['storage'], $table . '.' . $field);
        }
    }

    /** Receipt, bare entry and History keep the recorded writer and hide personal values for both readers. */
    public function testFieldAttributionSurvivesTriggerRemovalInEveryReadChannel(): void
    {
        [$adminId, $adminSessionId] = $this->connect(self::ADMIN, true);
        $this->connect(self::VIEWER, false);
        // Let the schema default fill message_count in this pair without the counter trigger.
        Database::sql('INSERT INTO `bot` (`name`) VALUES (?)', ['Journal fixture bot'], index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        $botId = Database::lastInsertId(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $subjectId = (int)Hilos::$db->users->actions->createWithName('Journal fixture author')->id;
        $this->installTriggers();

        $receiptId = JournalReceiptScope::run(
            JournalReceiptData::web($adminId, $subjectId, $adminSessionId, 'message_fixture', self::TEST_AGENT),
            function () use ($botId, $subjectId): ?int {
                $this->writeChanges($botId, $subjectId, 5, 'Receipt');
                return JournalReceiptScope::currentId();
            },
        );
        self::assertNotNull($receiptId);
        $this->writeChanges($botId, $subjectId, 9, 'Bare');

        $receiptRequest = new HilosChangeLogReceiptReadActionDTO($receiptId);
        $this->runtime->setAdminView(true);
        foreach ([self::ADMIN, self::VIEWER] as $acceptKey) {
            $receipt = $this->readDetail($acceptKey, $receiptRequest);
            self::assertSame($receiptId, $receipt['receipt'][HilosChangeLogDetailWire::receiptId]);
            self::assertSame(
                $acceptKey === self::ADMIN ? 'Custom trigger admin' : HiddenValue::mark(),
                $receipt['receipt'][HilosChangeLogDetailWire::actorLabel],
            );
            $receiptEntries = array_column($receipt['entries'], null, HilosChangeLogDetailWire::entryId);
            self::assertCount(4, $receiptEntries);
            $this->assertFieldReads($acceptKey, $receiptId, $receiptEntries, Bot::_table, $botId, Bot::priority, [
                ['6', '9'], ['5', '6'], ['1', '5'], ['0', '1'],
            ]);
            $this->assertFieldReads($acceptKey, $receiptId, $receiptEntries, User::_table, $subjectId, User::name, [
                [null, null], [null, null], [null, null], [null, null],
            ]);
        }

        FsPath::write($this->triggerPath . '/' . self::MESSAGE_TRIGGER . '.sql',
            "-- valid from migration #1\nDROP TRIGGER IF EXISTS `ChangeLogMessageAuthor`;\n");
        JournalTriggerInstaller::apply();
        self::assertNotContains(self::MESSAGE_TRIGGER, array_column(TriggerFixtureState::catalog(), 'TRIGGER_NAME'));
        self::assertSame($receipt, $this->readDetail(self::VIEWER, $receiptRequest));
    }

    /** @return array<string, mixed> Expected metadata from the fixture's header */
    private static function messageTrigger(): array
    {
        return [
            'name' => self::MESSAGE_TRIGGER,
            'owner' => 'custom',
            'timing' => 'AFTER',
            'event' => 'INSERT',
            'table' => EventMessage::_table,
            'writesTo' => [
                ['table' => Bot::_table, 'statement' => 'UPDATE', 'columns' => [Bot::priority]],
                ['table' => User::_table, 'statement' => 'UPDATE', 'columns' => [User::name]],
            ],
            'validFromMigration' => 1,
        ];
    }

    /**
     * @param PageResponseSignalData $response Routed subscription response
     * @param string $tableKey Window key
     * @param string $slot Inline row slot
     * @return list<array<string, mixed>> Slots in window order
     */
    private static function windowSlots(PageResponseSignalData $response, string $tableKey, string $slot): array
    {
        self::assertSame([], $response->payload->refusedWindows);
        self::assertArrayHasKey($tableKey, $response->payload->windows);
        return array_map(
            static fn (array $row): array => $row['slots'][$slot],
            $response->payload->windows[$tableKey][TableConstants::RESULT_KEY_ROWS],
        );
    }

    /** Installs after fixture people exist because the trigger takes ownership of their name column. */
    private function installTriggers(): void
    {
        $messageSource = self::triggerSourceSpelling(EventMessage::_table);
        FsPath::write($this->triggerPath . '/' . self::MESSAGE_TRIGGER . '.sql', <<<SQL
            -- valid from migration #1
            -- writes bot: priority
            -- writes hilos_user: name
            CREATE TRIGGER `ChangeLogMessageAuthor` AFTER INSERT ON `{$messageSource}`
            FOR EACH ROW BEGIN
                UPDATE `bot` SET `priority` = `priority` + 1 WHERE `id` = NEW.`author_bot_id`;
                UPDATE `hilos_user` SET `name` = NEW.`message` WHERE `id` = NEW.`author_user_id`;
            END;
            SQL . "\n");
        FsPath::write($this->triggerPath . '/ChangeLogOldMessageAuthor.sql',
            "-- valid from migration #1\nDROP TRIGGER IF EXISTS `ChangeLogOldMessageAuthor`;\n");
        JournalTriggerInstaller::apply();
    }

    /**
     * @param string $table Exact live fixture name
     * @return string An accepted declaration spelling in the stand's current mode
     */
    private static function triggerSourceSpelling(string $table): string
    {
        $live = EntitySchemaAudit::liveTableNamesWithCaseMode(DatabaseConnectionDefaults::PRIMARY_INDEX);
        return $live->foldCase ? strtoupper($table) : $table;
    }

    /**
     * @param string $acceptKey Fixture browser connection
     * @param bool $admin Whether the person is an administrator
     * @return array{int, int} Person and session ids
     */
    private function connect(string $acceptKey, bool $admin): array
    {
        $user = Hilos::$db->users->actions->createWithName($admin ? 'Custom trigger admin' : 'Custom trigger viewer');
        if ($admin) {
            $user->actions->setAdmin(true);
        }
        $session = Hilos::$db->sessions->actions->createAnonymous(substr(hash('sha256', $acceptKey), 0, 32));
        $session->actions->bindUser((int)$user->id);
        $this->runtime->registerConnection($acceptKey, (int)$user->id, $session->token, (int)$session->id);
        return [(int)$user->id, (int)$session->id];
    }

    /**
     * @param string $page Subscribed page
     * @param ?string $table Live table address, when required by the page
     * @param string $acceptKey Reading connection
     * @param array<string, TableWindowDescriptorDTO> $windows Windows reported by the browser
     * @return PageResponseSignalData Sole successful subscription reply
     */
    private function subscribe(string $page, ?string $table = null, string $acceptKey = self::ADMIN, array $windows = []): PageResponseSignalData
    {
        $response = $this->dispatchSubscription($acceptKey, $page, $table, $windows);
        self::assertInstanceOf(PageResponseSignalData::class, $response);
        return $response;
    }

    /**
     * @param string $acceptKey Reading connection
     * @param string $page Subscribed page
     * @param ?string $table Live table address, when required by the page
     * @param array<string, TableWindowDescriptorDTO> $windows Windows reported by the browser
     * @return SignalDataInterface Sole subscription reply
     */
    private function dispatchSubscription(string $acceptKey, string $page, ?string $table, array $windows): SignalDataInterface
    {
        $previous = Hilos::$sr->pageSubscription($acceptKey);
        if ($previous !== null) {
            $unsubscribe = new WebSocketPageUnsubscribeSignalDTO($acceptKey);
            $this->router->dispatchPageUnsubscribe($unsubscribe, '', $previous->page);
            Hilos::$sr->unsubscribeFromPage($previous->page, $unsubscribe);
        }
        $params = $table === null ? [] : [HilosPageRouteParams::HILOS_CHANGE_LOG_TABLE_ID => $table];
        $request = new WebSocketPageSubscribeSignalDTO($acceptKey, $page, $params, $windows);
        $this->drainSignals();
        ExecutionContext::run(new ExecutionFrame(acceptKey: $acceptKey), function () use ($request, $page, $acceptKey, $windows): void {
            Hilos::$sr->subscribeToPage($page, $request);
            Hilos::$sr->reportTableWindows($acceptKey, $windows);
            $this->router->dispatchPageSubscribe($request, '', $page);
        });
        return $this->browserReply($acceptKey);
    }

    /**
     * @param string $acceptKey Reading connection
     * @param ActionPayloadDTO $request Journal detail request
     * @return array<string, mixed> Tracked action reply
     */
    private function readDetail(string $acceptKey, ActionPayloadDTO $request): array
    {
        $this->drainSignals();
        $this->underAgent($this->agent, fn () => $this->router->dispatchAction(
            new WebSocketActionSignalDTO($acceptKey, $request->getAction(), $request->toArray(), 'trigger-detail'), 'websocket',
        ));
        $reply = $this->browserReply($acceptKey);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $reply);
        self::assertSame($request->getAction(), $reply->action);
        self::assertSame('trigger-detail', $reply->requestId);
        self::assertNotNull($reply->reply);
        return $reply->reply;
    }

    /**
     * @param string $acceptKey Connection that sent the request
     * @return SignalDataInterface Only browser reply, ignoring worker control traffic
     */
    private function browserReply(string $acceptKey): SignalDataInterface
    {
        $replies = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData) {
                self::assertSame($acceptKey, $signal->data->targetAcceptKey);
                $replies[] = $signal->data->data;
            }
        }
        self::assertCount(1, $replies);
        return $replies[0];
    }

    /**
     * @param int $botId Bot whose priority changes
     * @param int $subjectId Person whose name changes
     * @param int $directPriority Priority assigned by the direct update
     * @param string $label Label distinguishing scoped and bare fixture values
     */
    private function writeChanges(int $botId, int $subjectId, int $directPriority, string $label): void
    {
        Hilos::$db->events->actions->addMessage('Fixture bot message', botId: $botId);
        Hilos::$db->events->actions->addMessage($label . ' trigger name', userId: $subjectId);
        Database::sqlRun('UPDATE `bot` SET `priority` = ? WHERE `id` = ?', [$directPriority, $botId]);
        Database::sqlRun('UPDATE `hilos_user` SET `name` = ? WHERE `id` = ?', [$label . ' direct name', $subjectId]);
    }

    /**
     * @param string $acceptKey Reading connection
     * @param int $receiptId Receipt with one trigger write and one direct write to the field
     * @param array<int, array<string, mixed>> $receiptEntries Full receipt entries by id
     * @param string $table Changed table
     * @param int $recordId Changed row
     * @param string $field Changed field
     * @param list<array{?string, ?string}> $values Expected old and new values in newest-first order
     */
    private function assertFieldReads(
        string $acceptKey,
        int $receiptId,
        array $receiptEntries,
        string $table,
        int $recordId,
        string $field,
        array $values,
    ): void {
        $page = $this->subscribe(ChangeLogTableHistoryPage::PAGE, $table, $acceptKey, [
            ChatTableContext::hilosChangeLogHistory => new TableWindowDescriptorDTO(filter: [
                HilosChangeLogHistoryTable::FILTER_TABLE => $table,
                HilosChangeLogHistoryTable::FILTER_RECORD => [$recordId],
                HilosChangeLogHistoryTable::FILTER_FIELD => $field,
            ]),
        ]);
        $updates = array_values(array_filter(
            self::windowSlots($page, ChatTableContext::hilosChangeLogHistory, 'history'),
            static fn (array $row): bool => $row[HilosChangeLogHistoryTableRow::mutation] === 'update',
        ));
        $expectedOrigins = [
            [null, null], [null, self::MESSAGE_TRIGGER], [$receiptId, null], [$receiptId, self::MESSAGE_TRIGGER],
        ];
        self::assertCount(count($expectedOrigins), $updates, $table . '.' . $field);
        foreach ($expectedOrigins as $index => [$originReceipt, $trigger]) {
            $row = $updates[$index];
            self::assertSame($originReceipt, $row[HilosChangeLogHistoryTableRow::receiptId]);
            self::assertSame([$recordId], $row[HilosChangeLogHistoryTableRow::recordKey]);
            $changes = [[
                'field' => $field,
                'kind' => $table === User::_table ? 'fact' : 'inline',
                'oldPresent' => true,
                'newPresent' => true,
                'oldValue' => $values[$index][0],
                'newValue' => $values[$index][1],
                'customTriggerName' => $trigger,
                'bodyOmitted' => false,
            ]];
            self::assertSame($changes, $row[HilosChangeLogHistoryTableRow::changes], $table . '.' . $field . ' in History');
            $entryId = $row[HilosChangeLogHistoryTableRow::rowKey];
            $entry = $originReceipt === null
                ? $this->readDetail($acceptKey, new HilosChangeLogEntryReadActionDTO($entryId))['entry']
                : $receiptEntries[$entryId];
            self::assertSame($entryId, $entry[HilosChangeLogDetailWire::entryId]);
            self::assertSame($originReceipt, $entry[HilosChangeLogDetailWire::receiptId]);
            self::assertSame($table, $entry[HilosChangeLogDetailWire::table]);
            self::assertSame($changes, $entry[HilosChangeLogDetailWire::changes], $table . '.' . $field . ' in detail');
        }
    }
}
