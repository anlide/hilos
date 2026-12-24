<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsSettingChangeSubscriber;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\DTO\SettingDeleteSignalData;
use Hilos\Database\Settings\Library\DTO\SettingPresetApplySignalData;
use Hilos\Database\Settings\Library\DTO\SettingResetSignalData;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\Settings\SettingsCatalogStub;
use Hilos\Database\Settings\SettingsCommandConstants;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Log\LogSettingsPresets;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * A saved setting on its whole way into analytics: the door that writes it, the commit, the source
 * bus, the collector, the journal and the table (HIL-2664).
 *
 * The transactions are real, which is why the case is not a rollback-scoped one: analytics hears a
 * setting only once its transaction commits, and a scope that never commits would show nothing.
 */
final class AnalyticsSettingChangeIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    /** Truth-source id the settings writes of this case are claimed under. */
    private const string TEST_AGENT_ID = 'analytics-setting-change-agent';

    /** Cataloged settings with no policy behind them, one text and one number. */
    private const string TEXT_KEY = SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING;
    private const string NUMBER_KEY = SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER;

    private const string REPLY_SIGNAL = 'analytics_setting_change_test_done';

    private const string REQUEST_ID = 'analytics-setting-change';

    private ?SettingsWriteFixture $settingsWrites = null;

    private ?HilosDbContext $previousDb = null;

    private ?RtContext $previousRuntime = null;

    private ?AnalyticsCollector $previousCollector = null;

    /**
     * @throws HilosException When the tables, the journal or the context cannot be prepared
     */
    protected function setUp(): void
    {
        $this->previousDb = Hilos::$db;
        $this->previousRuntime = Hilos::$rt;
        $this->previousCollector = Hilos::$ac;
        $this->settingsWrites = new SettingsWriteFixture();
        parent::setUp();

        self::runSettingStub('create_hilos_setting_down');
        self::runSettingStub('create_hilos_setting');
        Schema::reset();
        Schema::initialize();
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::TEST_AGENT_ID);

        Hilos::$rt = null;
        Hilos::$db = new AnalyticsSettingChangeDbContext();
        Hilos::$db->configure();
        $this->settingsWrites->mount();
        Hilos::$setting = new SettingsAccessor(AnalyticsSettingChangeCatalog::class);
        Hilos::$ac = new AnalyticsCollector();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new AnalyticsSettingChangeSubscriber());
    }

    /**
     * @throws HilosException When a table cannot be dropped
     */
    protected function tearDown(): void
    {
        try {
            $this->settingsWrites?->dropJournal();
            self::runSettingStub('create_hilos_setting_down');
        } finally {
            SourceChangeBus::reset();
            TruthSourceRegistry::unregister(HilosDbContext::settings, self::TEST_AGENT_ID);
            $this->settingsWrites?->restoreFacades();
            Hilos::$db = $this->previousDb;
            Hilos::$rt = $this->previousRuntime;
            Hilos::$ac = $this->previousCollector;
            parent::tearDown();
        }
    }

    /**
     * Every door is one receipt in the change journal and as many facts as the rows it changed. The
     * second preset shares two values with the first, and an unchanged row is not a change.
     *
     * @param bool $journalEnabled Whether the doors run under receipts of the change journal
     * @throws HilosException When a door or the load fails
     */
    #[TestWith([true], 'change journal enabled')]
    #[TestWith([false], 'change journal disabled')]
    public function testEveryDoorLeavesOneFactForEachSettingItChanged(bool $journalEnabled): void
    {
        if ($journalEnabled) {
            $this->settingsWrites->enableJournalReceipts();
        }
        Database::sql("INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES ('retired_banner', 'string', 'Soon')");

        $this->save(self::TEXT_KEY, 'Good morning');
        $this->saveByCommand(self::TEXT_KEY, 'Good evening');
        $this->saveByCommand(self::NUMBER_KEY, '7');
        $this->reset(self::TEXT_KEY);
        $this->resetByCommand(self::NUMBER_KEY);
        $this->deleteOrphan('retired_banner');
        $this->applyLogPreset(LogSettingsPresets::FRUGAL);
        $this->applyLogPreset(LogSettingsPresets::NORMAL);

        $this->assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        $this->assertSame([
            [self::TEXT_KEY, 'create'],
            [self::TEXT_KEY, 'update'],
            [self::NUMBER_KEY, 'create'],
            [self::TEXT_KEY, 'delete'],
            [self::NUMBER_KEY, 'delete'],
            ['retired_banner', 'delete'],
            [LogSettingsCatalog::WRITE_LEVEL, 'create'],
            [LogSettingsCatalog::ROTATION_CRON, 'create'],
            [LogSettingsCatalog::ROTATION_MAX_LIVE_SIZE_BYTES, 'create'],
            [LogSettingsCatalog::ROTATION_MAX_AGE_SECONDS, 'create'],
            [LogSettingsCatalog::ARCHIVE_RETENTION_MAX_AGE_SECONDS, 'create'],
            [LogSettingsCatalog::PRESET, 'create'],
            [LogSettingsCatalog::WRITE_LEVEL, 'update'],
            [LogSettingsCatalog::ROTATION_MAX_LIVE_SIZE_BYTES, 'update'],
            [LogSettingsCatalog::ARCHIVE_RETENTION_MAX_AGE_SECONDS, 'update'],
            [LogSettingsCatalog::PRESET, 'update'],
        ], $this->facts());
        $this->assertSame([
            LogSettingsCatalog::WRITE_LEVEL,
            LogSettingsCatalog::ROTATION_CRON,
            LogSettingsCatalog::ROTATION_MAX_LIVE_SIZE_BYTES,
            LogSettingsCatalog::ROTATION_MAX_AGE_SECONDS,
            LogSettingsCatalog::ARCHIVE_RETENTION_MAX_AGE_SECONDS,
            LogSettingsCatalog::PRESET,
        ], array_keys($this->stored()));
        $this->assertSame($journalEnabled ? [
            ['create'],
            ['update'],
            ['create'],
            ['delete'],
            ['delete'],
            ['delete'],
            ['create', 'create', 'create', 'create', 'create', 'create'],
            ['update', 'update', 'update', 'update'],
        ] : [], $this->receipts());
    }

    /**
     * @throws HilosException When a write or the load fails
     */
    public function testSavingTheValueThatStandsIsNotAChange(): void
    {
        $this->save(self::TEXT_KEY, 'Good morning');
        $this->save(self::TEXT_KEY, 'Good morning');
        $this->saveByCommand(self::TEXT_KEY, 'Good morning');
        $this->save(self::TEXT_KEY, 'Good evening');

        $this->loadJournal(Hilos::$ac);
        $this->assertSame([[self::TEXT_KEY, 'create'], [self::TEXT_KEY, 'update']], $this->facts());
    }

    /**
     * @throws HilosException When a write, the rollback or the load fails
     */
    public function testARefusedAndARolledBackWriteLeaveNoFactAndTheNextSaveLeavesOne(): void
    {
        $refused = $this->ask(HilosSignalConstants::HILOS_SETTING_WRITE, $this->writeAsk(self::NUMBER_KEY, 'many'));
        $this->assertSame("Setting 'example_integer' takes a whole number; 'many' is not one", $refused->error);

        Database::transactionStart();
        Hilos::$db->settings->actions->add(self::TEXT_KEY, 'Good morning', Hilos::$setting->catalog());
        Database::transactionRollback();
        $this->assertSame([], $this->stored());

        $this->save(self::NUMBER_KEY, '7');

        $this->loadJournal(Hilos::$ac);
        $this->assertSame([[self::NUMBER_KEY, 'create']], $this->facts());
    }

    /**
     * An update is told by the id of its row, and at the commit that row is gone: only the removal can be named.
     *
     * @throws HilosException When a write, the commit or the load fails
     */
    public function testASettingEditedAndRemovedInOneTransactionLeavesItsRemoval(): void
    {
        $this->save(self::TEXT_KEY, 'Good morning');

        Database::transactionStart();
        Hilos::$db->settings[self::TEXT_KEY]->actions->updateValue('Good evening');
        Hilos::$db->settings[self::TEXT_KEY]->actions->delete();
        Database::transactionCommit();

        $this->loadJournal(Hilos::$ac);
        $this->assertSame([[self::TEXT_KEY, 'create'], [self::TEXT_KEY, 'delete']], $this->facts());
    }

    /**
     * @throws HilosException When the batch or the load fails
     */
    public function testABatchStoppedAtItsSecondPairLeavesTheFactOfTheFirst(): void
    {
        $reply = $this->command(CliCommands::SETTINGS_TEST_WRITE, [SettingsCommandConstants::FIELD_WRITES => array_map(
            static fn(array $pair): array => [
                SettingsCommandConstants::FIELD_KEY => $pair[0],
                SettingsCommandConstants::FIELD_VALUE => $pair[1],
            ],
            [[self::TEXT_KEY, 'Good morning'], [self::NUMBER_KEY, 'many'], [SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN, 'true']],
        )]);
        $this->assertInstanceOf(CommandReplyDTO::class, $reply);
        $this->assertFalse($reply->isOk());

        $this->loadJournal(Hilos::$ac);
        $this->assertSame([[self::TEXT_KEY, 'create']], $this->facts());
        $this->assertSame([self::TEXT_KEY => 'Good morning'], $this->stored());
    }

    /**
     * @throws HilosException When a write or the load fails
     */
    public function testAChangeAppliedFromAnotherProcessIsStoredWithoutAFact(): void
    {
        SourceChangeBus::whileApplyingRemote(function (): void {
            $this->save(self::TEXT_KEY, 'Good morning');
        });
        $this->save(self::NUMBER_KEY, '7');

        $this->loadJournal(Hilos::$ac);
        $this->assertSame([self::TEXT_KEY => 'Good morning', self::NUMBER_KEY => '7'], $this->stored());
        $this->assertSame([[self::NUMBER_KEY, 'create']], $this->facts());
    }

    /**
     * The journal carries five fields and no value, and the row takes the moment from them: the line is
     * loaded as one written an hour ago, so the moment of the load would not match.
     *
     * @throws HilosException When the write or the load fails
     */
    public function testTheJournalNamesNoValueAndTheRowKeepsTheMomentOfTheJournal(): void
    {
        $this->save(self::TEXT_KEY, 'Good morning');
        Hilos::$ac->flush();
        $lines = $this->queuedJournalLines();

        $this->assertCount(1, $lines);
        $this->assertStringNotContainsString('Good morning', $lines[0]);
        $record = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['t', 'key', 'setting', 'operation', 'ts'], array_keys($record));

        $record['ts'] -= 3_600_000;
        new AnalyticsJournalLoader(new AnalyticsStore())->load('', 'hour-old.jsonl', [json_encode($record, JSON_THROW_ON_ERROR)]);
        $this->assertSame(
            [[
                'change_key' => $record['key'], 'setting_key' => self::TEXT_KEY,
                'operation' => 'create', 'changed_ts' => (string)$record['ts'],
            ]],
            array_map(
                static fn(array $row): array => array_map(strval(...), $row),
                Database::sql('SELECT LOWER(HEX(`change_key`)) AS `change_key`, `setting_key`, `operation`, `changed_ts`
                    FROM `hilos_analytics_setting_change`')->rows(),
            ),
        );
    }

    /**
     * @throws HilosException When a write or the load fails
     */
    public function testASettingIsSavedWithoutAFactWhileCollectionIsOff(): void
    {
        $collector = Hilos::$ac;
        Hilos::$ac = null;
        $this->save(self::TEXT_KEY, 'Good morning');
        $this->assertSame([self::TEXT_KEY => 'Good morning'], $this->stored());

        Hilos::$ac = $collector;
        $this->save(self::NUMBER_KEY, '7');

        $this->loadJournal($collector);
        $this->assertSame([[self::NUMBER_KEY, 'create']], $this->facts());
    }

    /**
     * Saves a value through the ask of the settings screen.
     *
     * @param string $key Setting key
     * @param string $value Value to store
     */
    private function save(string $key, string $value): void
    {
        $this->assertNull($this->ask(HilosSignalConstants::HILOS_SETTING_WRITE, $this->writeAsk($key, $value))->error);
    }

    /**
     * @param string $key Setting key
     * @param string $value Value to store
     */
    private function saveByCommand(string $key, string $value): void
    {
        $answer = $this->command(CliCommands::SETTINGS_SET, [
            SettingsCommandConstants::FIELD_KEY => $key,
            SettingsCommandConstants::FIELD_VALUE => $value,
        ]);
        $this->assertInstanceOf(HandoverAnswerSignalData::class, $answer);
        $this->assertNull($answer->error);
    }

    /** @param string $key Setting key the settings screen returns to its default */
    private function reset(string $key): void
    {
        $this->assertNull($this->ask(HilosSignalConstants::HILOS_SETTING_RESET, new SettingResetSignalData(
            replySignal: self::REPLY_SIGNAL,
            acceptKey: '',
            requestId: self::REQUEST_ID,
            action: HilosSignalConstants::SETTING_RESET,
            successMessage: null,
            key: $key,
        ))->error);
    }

    /** @param string $key Setting key the console returns to its default */
    private function resetByCommand(string $key): void
    {
        $answer = $this->command(CliCommands::SETTINGS_RESET, [SettingsCommandConstants::FIELD_KEY => $key]);
        $this->assertInstanceOf(HandoverAnswerSignalData::class, $answer);
        $this->assertNull($answer->error);
    }

    /** @param string $key Key of a stored setting the catalog no longer declares */
    private function deleteOrphan(string $key): void
    {
        $this->assertNull($this->ask(HilosSignalConstants::HILOS_SETTING_DELETE, new SettingDeleteSignalData(
            replySignal: self::REPLY_SIGNAL,
            acceptKey: '',
            requestId: self::REQUEST_ID,
            action: HilosSignalConstants::SETTING_DELETE,
            successMessage: null,
            key: $key,
        ))->error);
    }

    /** @param string $preset Logging mode to apply */
    private function applyLogPreset(string $preset): void
    {
        $this->assertNull($this->ask(HilosSignalConstants::HILOS_SETTING_PRESET_APPLY, new SettingPresetApplySignalData(
            replySignal: self::REPLY_SIGNAL,
            acceptKey: '',
            requestId: self::REQUEST_ID,
            action: HilosSignalConstants::SETTING_PRESET_APPLY,
            successMessage: null,
            groupProvider: LogSettingsPresets::class,
            preset: $preset,
        ))->error);
    }

    /**
     * @param string $key Setting key
     * @param string $value Value to store
     * @return SettingWriteSignalData Ask of the settings screen
     */
    private function writeAsk(string $key, string $value): SettingWriteSignalData
    {
        return new SettingWriteSignalData(
            replySignal: self::REPLY_SIGNAL,
            acceptKey: '',
            requestId: self::REQUEST_ID,
            action: HilosSignalConstants::SETTING_ADD,
            successMessage: null,
            key: $key,
            value: $value,
        );
    }

    /**
     * Hands an ask of a screen to the settings library under a receipt of its own, as a dispatch does.
     *
     * @param string $name Agent-signal name of the ask
     * @param HandoverAskInterface $ask What is asked
     * @return HandoverAnswerSignalData The library's answer
     */
    private function ask(string $name, HandoverAskInterface $ask): HandoverAnswerSignalData
    {
        $library = new SettingsLibraryAgent();
        JournalReceiptScope::run(
            JournalReceiptData::agent($name, $library->getId()),
            static fn() => $library->onSignalAgent(new AgentSignalData($ask), 'screen', $name),
        );
        $answer = $this->answer();
        $this->assertInstanceOf(HandoverAnswerSignalData::class, $answer);

        return $answer;
    }

    /**
     * Hands a console command to the settings library under a receipt of its own, as the command channel does.
     *
     * @param string $command Command name
     * @param array<string, mixed> $payload Command fields
     * @return HandoverAnswerSignalData|CommandReplyDTO The library's answer
     */
    private function command(string $command, array $payload): HandoverAnswerSignalData|CommandReplyDTO
    {
        $library = new SettingsLibraryAgent();
        $request = new CommandRequestDTO(correlationId: self::REQUEST_ID, command: $command, payload: $payload);
        JournalReceiptScope::run(
            JournalReceiptData::cli($command, $library->getId()),
            static fn() => $library->onSignalCommand($request, 'cli', $command),
        );

        return $this->answer();
    }

    /**
     * Takes the library's one answer off the queue, with the frames the write announced itself by.
     *
     * The collector has sent nothing yet: its batch waits for a flush.
     *
     * @return HandoverAnswerSignalData|CommandReplyDTO The answer
     */
    private function answer(): HandoverAnswerSignalData|CommandReplyDTO
    {
        $answers = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $data = $signal->data instanceof AgentSignalData ? $signal->data->data : $signal->data;
            if ($data instanceof HandoverAnswerSignalData || $data instanceof CommandReplyDTO) {
                $answers[] = $data;
            }
        }
        $this->assertCount(1, $answers);

        return $answers[0];
    }

    /** @return list<array{string, string}> Setting key and operation of every loaded fact, in the order they happened */
    private function facts(): array
    {
        return array_map(
            static fn(array $row): array => [$row['setting_key'], $row['operation']],
            Database::sql('SELECT `setting_key`, `operation` FROM `hilos_analytics_setting_change` ORDER BY `id`')->rows(),
        );
    }

    /** @return array<string, string> Stored settings, read past the ORM, in the order they were created */
    private function stored(): array
    {
        return array_column(Database::sql('SELECT `key`, `value` FROM `hilos_setting` ORDER BY `id`')->rows(), 'value', 'key');
    }

    /** @return list<list<string>> Operations the change journal holds under each of its receipts, receipts in order */
    private function receipts(): array
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $operations = [];
        foreach (Database::sql("SELECT r.id AS receipt, l.mutation_type AS operation FROM {$journal}.hilos_change_log_receipt r
            LEFT JOIN {$journal}.hilos_change_log l ON l.receipt_id = r.id ORDER BY r.id, l.id")->rows() as $row) {
            $operations[$row['receipt']][] = $row['operation'];
        }

        return array_values($operations);
    }

    /**
     * @param string $name Stub file of the settings table, without its extension
     * @throws HilosException When the statement fails
     */
    private static function runSettingStub(string $name): void
    {
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$name}.sql"));
    }
}

/** The example settings with the logging ones beside them, composed as a project composes its catalog. */
final class AnalyticsSettingChangeCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Catalog keyed by setting key */
    public static function getCatalog(): array
    {
        return [...SettingsCatalogStub::getCatalog(), ...LogSettingsCatalog::getCatalog()];
    }
}

/** The framework's own collections and nothing of a project. */
final class AnalyticsSettingChangeDbContext extends HilosDbContext
{
}
