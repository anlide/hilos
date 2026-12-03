<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\CliCommands;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\ChangeLog\Archive\ChangeLogSettingsCatalog;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\Setting;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Database\Settings\Exception\SettingValueRefusedException;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\Settings\SettingsCatalogStub;
use Hilos\Database\Settings\SettingsCommandConstants;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\WebSocket\Delivery\DeliverySettingsCatalog;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Testing\IntegrationTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;

/**
 * The test-only settings batch against the real settings table (HIL-1856).
 *
 * What a unit cannot show is pinned here: the pairs reach the table in the order they came, each
 * pair is one write that announces one change of the settings collection - the change the
 * settings screen's table turns into its row delta - and a refused pair ends the batch with the
 * pairs before it written. The protocol half, judged before any write, is pinned in
 * SettingsLibraryAgentTest.
 */
#[IntegrationTest]
final class SettingsTestWriteIntegrationTest extends SettingsTestWriteEnvironment
{
    /** @var string Correlation id the batch is answered under */
    private const string CORRELATION_ID = 'settings-test-write';

    private const string RETENTION_REFUSAL = 'Retention must be 0 (forever), 3, 6, 12, 24 or 60 months';

    /** @param bool $journalEnabled Whether the command runs with journal receipts enabled */
    #[TestWith([true], 'journal enabled')]
    #[TestWith([false], 'journal disabled')]
    public function testEveryPairIsOneWriteAndOneChangeInTheOrderGiven(bool $journalEnabled): void
    {
        if ($journalEnabled) {
            $this->enableJournalReceipts();
        }

        $reply = $this->write([
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING, 'first'],
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER, '2'],
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING, 'second=with=equals'],
        ]);
        self::assertTrue($reply->isOk());
        self::assertArrayHasKey(SettingsCommandConstants::FIELD_RECEIPT_ID, $reply->payload);
        $receiptId = $reply->payload[SettingsCommandConstants::FIELD_RECEIPT_ID];
        if ($journalEnabled) {
            self::assertIsInt($receiptId);
            self::assertGreaterThan(0, $receiptId);
        } else {
            self::assertNull($receiptId);
        }

        $writes = $reply->payload[SettingsCommandConstants::FIELD_WRITES];
        self::assertSame([
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING, 'first'],
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER, '2'],
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING, 'second=with=equals'],
        ], array_map(static fn(array $write): array => [
            $write[SettingsCommandConstants::FIELD_KEY],
            $write[SettingsCommandConstants::FIELD_VALUE],
        ], $writes));
        $acceptedAt = array_column($writes, SettingsCommandConstants::FIELD_ACCEPTED_AT);
        self::assertContainsOnlyInt($acceptedAt);
        $ordered = $acceptedAt;
        sort($ordered);
        self::assertSame($ordered, $acceptedAt, 'Each pair is accepted after the one before it');

        $rows = self::persisted();
        self::assertSame([
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING, 'second=with=equals'],
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER, '2'],
        ], array_map(static fn(array $row): array => [$row['key'], $row['value']], $rows));
        // An update announces only the columns it changed, so a change is told by the id of its row.
        self::assertSame([
            [TableMutationType::Create, $rows[0]['id']],
            [TableMutationType::Create, $rows[1]['id']],
            [TableMutationType::Update, $rows[0]['id']],
        ], SettingsChangeRecorder::$changes);

        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $changes = Database::sql("SELECT receipt_id, record_key, mutation_type FROM {$journal}.hilos_change_log ORDER BY id")->rows();
        self::assertSame([
            [$receiptId, '[' . $rows[0]['id'] . ']', 'create'],
            [$receiptId, '[' . $rows[1]['id'] . ']', 'create'],
            [$receiptId, '[' . $rows[0]['id'] . ']', 'update'],
        ], array_map(static fn(array $change): array => [
            $change['receipt_id'] === null ? null : (int)$change['receipt_id'],
            $change['record_key'],
            $change['mutation_type'],
        ], $changes));
    }

    public function testARefusedPairEndsTheBatchByItsNumberAndThePairsBeforeItStay(): void
    {
        $reply = $this->write([
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING, 'kept'],
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER, 'many'],
            [SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN, 'true'],
        ]);

        self::assertFalse($reply->isOk());
        self::assertSame(
            "Write 2 was refused: Setting 'example_integer' takes a whole number; 'many' is not one",
            $reply->payload['message'] ?? null,
        );
        $rows = self::persisted();
        self::assertSame(
            [[SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING, 'kept']],
            array_map(static fn(array $row): array => [$row['key'], $row['value']], $rows),
        );
        self::assertSame([[TableMutationType::Create, $rows[0]['id']]], SettingsChangeRecorder::$changes);
    }

    /** @return iterable<string, array{string}> Forms that integer normalization would otherwise accept */
    public static function malformedRetentionValues(): iterable
    {
        yield 'negative zero' => ['-0'];
        yield 'leading space' => [' 6'];
        yield 'trailing space' => ['6 '];
    }

    /** @param string $value Invalid original form of a supported retention term */
    #[DataProvider('malformedRetentionValues')]
    public function testMalformedRetentionCannotCreateAnOverride(string $value): void
    {
        Hilos::$setting = new SettingsAccessor(ChangeLogSettingsCatalog::class);

        try {
            Hilos::$db->settings->actions->add(ChangeLogRetention::SETTING_KEY, $value, Hilos::$setting->catalog());
            self::fail('The original form must be refused on add');
        } catch (SettingValueRefusedException $exception) {
            self::assertSame(self::RETENTION_REFUSAL, $exception->getMessage());
            self::assertSame([], self::persisted());
        }
    }

    /** @param string $value Invalid original form of a supported retention term */
    #[DataProvider('malformedRetentionValues')]
    public function testMalformedRetentionLeavesTheExistingOverride(string $value): void
    {
        Hilos::$setting = new SettingsAccessor(ChangeLogSettingsCatalog::class);
        Hilos::$db->settings->actions->add(ChangeLogRetention::SETTING_KEY, 12, Hilos::$setting->catalog());

        try {
            Hilos::$db->settings[ChangeLogRetention::SETTING_KEY]->actions->updateValue($value);
            self::fail('The original form must be refused on update');
        } catch (SettingValueRefusedException $exception) {
            self::assertSame(self::RETENTION_REFUSAL, $exception->getMessage());
            self::assertSame([ChangeLogRetention::SETTING_KEY => '12'], array_column(self::persisted(), 'value', 'key'));
        }
    }

    public function testRetentionWritesNormalizeIntegersAndDigitStrings(): void
    {
        Hilos::$setting = new SettingsAccessor(ChangeLogSettingsCatalog::class);
        Hilos::$db->settings->actions->add(ChangeLogRetention::SETTING_KEY, '006', Hilos::$setting->catalog());
        self::assertSame([ChangeLogRetention::SETTING_KEY => '6'], array_column(self::persisted(), 'value', 'key'));
        self::assertSame(6, Hilos::$setting[ChangeLogRetention::SETTING_KEY]->int());

        Hilos::$db->settings[ChangeLogRetention::SETTING_KEY]->actions->updateValue(12);
        self::assertSame([ChangeLogRetention::SETTING_KEY => '12'], array_column(self::persisted(), 'value', 'key'));
        self::assertSame(12, Hilos::$setting[ChangeLogRetention::SETTING_KEY]->int());

        Hilos::$db->settings[ChangeLogRetention::SETTING_KEY]->actions->updateValue('000');
        self::assertSame([ChangeLogRetention::SETTING_KEY => '0'], array_column(self::persisted(), 'value', 'key'));
        self::assertSame(0, Hilos::$setting[ChangeLogRetention::SETTING_KEY]->int());
    }

    public function testOrdinaryIntegerRuleStillReceivesNormalizedValues(): void
    {
        $key = DeliverySettingsCatalog::WINDOW_MS_KEY;
        Hilos::$db->settings->actions->add($key, ' 250', Hilos::$setting->catalog());
        self::assertSame([$key => '250'], array_column(self::persisted(), 'value', 'key'));

        Hilos::$db->settings[$key]->actions->updateValue('500 ');
        self::assertSame([$key => '500'], array_column(self::persisted(), 'value', 'key'));
    }

    /**
     * Hands one batch to the library the way the command channel would, and reads its one reply.
     *
     * @param list<array{0: string, 1: string}> $pairs Keys and values in the order they are sent
     * @return CommandReplyDTO The reply, after which nothing else is queued
     */
    private function write(array $pairs): CommandReplyDTO
    {
        $library = new SettingsLibraryAgent();
        $request = new CommandRequestDTO(
            correlationId: self::CORRELATION_ID,
            command: CliCommands::SETTINGS_TEST_WRITE,
            payload: [SettingsCommandConstants::FIELD_WRITES => array_map(static fn(array $pair): array => [
                SettingsCommandConstants::FIELD_KEY => $pair[0],
                SettingsCommandConstants::FIELD_VALUE => $pair[1],
            ], $pairs)],
        );
        JournalReceiptScope::run(
            JournalReceiptData::cli(CliCommands::SETTINGS_TEST_WRITE, $library->getId()),
            static fn () => $library->onSignalCommand($request, 'cli', CliCommands::SETTINGS_TEST_WRITE),
        );

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::COMMAND_REPLY, $signal->signalType->getType());
        self::assertInstanceOf(CommandReplyDTO::class, $signal->data);
        self::assertSame(self::CORRELATION_ID, $signal->data->correlationId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The batch is answered once and sends nothing else');

        return $signal->data;
    }

    /**
     * Reads the stored overrides past the ORM under test.
     *
     * @return list<array{id: string, key: string, value: string}> Stored rows in the order they were created, the id as text
     */
    private static function persisted(): array
    {
        return array_map(
            static fn(array $row): array => ['id' => (string)$row['id'], 'key' => $row['key'], 'value' => $row['value']],
            Database::sql('SELECT id, `key`, `value` FROM hilos_setting ORDER BY id')->rows(),
        );
    }
}

/** Owns the facade bindings and the change recorder outside the managed rollback case's lifecycle. */
abstract class SettingsTestWriteEnvironment extends FrameworkRollbackIntegrationTestCase
{
    private ?SettingsAccessor $previousSetting = null;

    private ?TableContext $previousTable = null;

    private ?SignalRouter $previousRouter = null;

    private ?string $previousApp = null;

    private ?string $journal = null;

    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousSetting = Hilos::$setting;
        $this->previousTable = Hilos::$table;
        $this->previousRouter = Hilos::$sr;
        parent::prepareIntegrationEnvironment();
        $journalName = ChangeLogDatabase::configuredName();
        $this->journal = ChangeLogDatabase::identifier($journalName);
        Database::sqlRun(str_replace(
            JournalTriggerRenderer::DATABASE_TOKEN,
            $this->journal,
            (string)file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));
        $primaryIndex = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $schema = LiveSchemaReader::read($primaryIndex)[Setting::_table];
        foreach (JournalTriggerRenderer::render(
            $schema,
            JournalColumnPolicy::forTable(Setting::class, $schema, PiiRegistry::collect()),
            JournalTriggerColumnTypes::read($primaryIndex),
            1,
        ) as $trigger) {
            Database::sqlRun($trigger->sql($journalName));
        }

        Hilos::$setting = new SettingsAccessor(SettingsCatalogStub::class);
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new class extends TableContext {
            public function configure(): void
            {
                $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
            }
        };
        Hilos::$table->configure();
        SettingsChangeRecorder::$changes = [];
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new SettingsChangeRecorder());
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            if ($this->journal !== null) {
                foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
                    Database::sqlRun("DROP TABLE IF EXISTS {$this->journal}.`{$table}`");
                }
            }
        } finally {
            try {
                parent::releaseIntegrationEnvironment();
            } finally {
                if ($this->previousApp !== null) {
                    new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
                }
                SourceChangeBus::reset();
                SettingsChangeRecorder::$changes = [];
                Hilos::$setting = $this->previousSetting;
                Hilos::$table = $this->previousTable;
                Hilos::$sr = $this->previousRouter;
            }
        }
    }

    /** Mounts the real journal receipt collection for cases with the journal connection enabled. */
    protected function enableJournalReceipts(): void
    {
        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::configure(
            ChangeLogDatabase::CONNECTION_INDEX,
            $primary->host,
            $primary->user,
            $primary->password,
            ChangeLogDatabase::configuredName(),
            $primary->port,
            $primary->charset,
        );
        $this->previousApp = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, SettingsTestWriteJournalHilos::class);
        Hilos::$db = new FrameworkRollbackDbContext();
        Hilos::$db->configure();
    }
}

/** Declares the journal feature so the framework mounts its production collections. */
abstract class SettingsTestWriteJournalHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::CHANGE_LOG];
}

/**
 * Writes down every change the settings collection announces, at the write.
 *
 * A mirror, because a mirror hears a change when it is made: a reaction would wait for a commit
 * that the rollback case never makes.
 */
final class SettingsChangeRecorder implements SourceMirrorSubscriberInterface
{
    /** @var list<array{0: TableMutationType, 1: string}> Mutation and row id of each announced settings change */
    public static array $changes = [];

    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        if ($change->isDb() && $change->sourceKey === HilosDbContext::settings) {
            self::$changes[] = [$change->mutationType, $change->sourceId];
        }
    }
}
