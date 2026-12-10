<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SocketConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerDelivery;
use Hilos\Database\ChangeLog\CustomTriggerDeliveryKey;
use Hilos\Database\ChangeLog\CustomTriggerFile;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\ChangeLog\CustomTriggerHeader;
use Hilos\Database\ChangeLog\CustomTriggerRowAddress;
use Hilos\Database\ChangeLog\CustomTriggerRowsPortions;
use Hilos\Database\ChangeLog\CustomTriggerRowsReread;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Collection\EntityCollection;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\PhpType;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use Hilos\Database\Schema\Schema;
use Hilos\Hilos;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerSourceState;
use PHPUnit\Framework\Assert;
use ReflectionProperty;

/**
 * Commits real ORM writes under receipt frames and reads the custom trigger announcements off the signal queue,
 * frame by frame: how many there are and at which moment they appear. The source table has no triggers; the
 * fixture publishes the confirmed catalog that names it.
 */
final class CustomTriggerDeliveryFramesIntegrationTest extends FrameworkIntegrationTestCase
{
    private const string OWNER = 'trigger_frames_owner';
    private const string ON_UPDATE = 'fixture_frames_update';
    private const string ON_DELETE = 'fixture_frames_delete';
    private const string ON_INSERT = 'fixture_frames_insert';
    /** Table the fixture triggers would write; only the catalog names it. */
    private const string TALLY = 'trigger_frames_tally';
    private const int FIRST = 1;
    private const int SECOND = 2;
    /** Rows of the bulk write: their keys together outgrow one worker line. */
    private const int BULK_ROWS = 1500;
    /** Rows of the bulk write in one INSERT statement. */
    private const int ROWS_PER_INSERT = 100;

    private ?HilosDbContext $previousDb = null;
    private ?SignalRouter $previousRouter = null;
    private string $previousApp;
    private TriggerSourceState $triggerSource;
    private TriggerFramesRouter $router;
    private TriggerFramesContext $context;

    protected function setUp(): void
    {
        $this->previousDb = Hilos::$db;
        $this->previousRouter = Hilos::$sr;
        $this->previousApp = Hilos::appClass();
        $this->triggerSource = new TriggerSourceState();
        parent::setUp();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, TriggerFramesHilos::class);

        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::configure(1, $primary->host, $primary->user, $primary->password,
            ChangeLogDatabase::configuredName(), $primary->port, $primary->charset);
        $this->dropJournalTables();
        Database::sqlRun(str_replace(JournalTriggerRenderer::DATABASE_TOKEN,
            ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()),
            (string)file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql')));

        $table = TriggerFramesEntity::_table;
        Database::sqlRun("DROP TABLE IF EXISTS `{$table}`");
        Database::sqlRun("CREATE TABLE `{$table}` (id INT UNSIGNED NOT NULL PRIMARY KEY, quantity INT NOT NULL) "
            . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
        Database::sqlRun("INSERT INTO `{$table}` VALUES (1, 10), (2, 20)");
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        CustomTriggerWriteColumnSource::publish([
            new CustomTriggerFile(self::ON_UPDATE, 0, false, 'fixture catalog only', $table, 'AFTER', 'UPDATE',
                new CustomTriggerHeader([self::TALLY => ['total']], [], [])),
            new CustomTriggerFile(self::ON_DELETE, 0, false, 'fixture catalog only', $table, 'AFTER', 'DELETE',
                new CustomTriggerHeader([self::TALLY => ['total']], [], [])),
        ]);

        Schema::reset();
        Schema::initialize();
        $this->context = new TriggerFramesContext();
        $this->context->configure();
        Hilos::$db = $this->context;
        $this->router = new TriggerFramesRouter();
        Hilos::$sr = $this->router;
        TruthSourceRegistry::register(TriggerFramesObjects::COLLECTION_KEY, TruthSourceKeys::all(), self::OWNER);
    }

    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                if (Database::isConnected()) {
                    Database::setJournalReceiptId(null);
                    Database::sqlRun('DROP TABLE IF EXISTS `' . TriggerFramesEntity::_table . '`');
                    Database::sqlRun('DROP TABLE IF EXISTS `' . TriggerFramesWideEntity::_table . '`');
                    $this->dropJournalTables();
                }
            },
            static fn () => TruthSourceRegistry::unregisterAgent(self::OWNER),
            parent::tearDown(...),
            function (): void {
                $this->triggerSource->restore();
                new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
                Hilos::$db = $this->previousDb;
                Hilos::$sr = $this->previousRouter;
            },
        );
    }

    public function testWritesOfOnePairUnderOneFrameAnnounceOnceWhenTheFrameCloses(): void
    {
        $receiptId = $this->underReceipt(function (): int {
            $rows = $this->context->rows();
            $this->recount($rows[self::FIRST], 11);
            $this->recount($rows[self::SECOND], 21);
            $this->recount($rows[self::FIRST], 12);
            self::assertSame([], $this->router->fired);

            return JournalReceiptScope::currentId();
        });

        self::assertSame([[TriggerFramesObjects::COLLECTION_KEY, CustomTriggerFiredSignalData::UPDATE, $receiptId, self::OWNER]],
            $this->announced());
    }

    public function testTwoPairsAnnounceOnceEachInTheOrderOfTheirFirstWrite(): void
    {
        $receiptId = $this->underReceipt(function (): int {
            $rows = $this->context->rows();
            $this->recount($rows[self::FIRST], 11);
            $this->writeAsOwner(static fn () => $rows[self::SECOND]->delete());
            $this->recount($rows[self::FIRST], 12);
            self::assertSame([], $this->router->fired);

            return JournalReceiptScope::currentId();
        });

        self::assertSame([
            [TriggerFramesObjects::COLLECTION_KEY, CustomTriggerFiredSignalData::UPDATE, $receiptId, self::OWNER],
            [TriggerFramesObjects::COLLECTION_KEY, CustomTriggerFiredSignalData::DELETE, $receiptId, self::OWNER],
        ], $this->announced());
    }

    public function testRolledBackWritesAnnounceNothing(): void
    {
        $this->underReceipt(function (): void {
            Database::transactionStart();
            $this->recount($this->context->rows()[self::FIRST], 11);
            Database::transactionRollback();
        });

        self::assertSame([], $this->router->fired);
        $stored = Database::sql('SELECT quantity FROM `' . TriggerFramesEntity::_table . '` WHERE id = ?', [self::FIRST])->row();
        self::assertSame(10, (int)$stored['quantity']);
    }

    /** The commit lands under another receipt's frame, after the frame of its own receipt has closed. */
    public function testCommitAfterItsFrameClosedAnnouncesAtOnce(): void
    {
        $written = JournalReceiptScope::start(JournalReceiptData::agent('fixture-part', self::OWNER));
        self::assertIsInt($written);
        try {
            $this->underReceipt(function () use ($written): void {
                Database::transactionStart();
                JournalReceiptScope::runPart($written, self::OWNER,
                    fn () => $this->recount($this->context->rows()[self::FIRST], 11));
                self::assertSame([], $this->router->fired);
                Database::transactionCommit();

                self::assertSame([[TriggerFramesObjects::COLLECTION_KEY, CustomTriggerFiredSignalData::UPDATE, $written, self::OWNER]],
                    $this->announced());
            });
        } finally {
            JournalReceiptScope::finish($written);
        }

        self::assertSame([[TriggerFramesObjects::COLLECTION_KEY, CustomTriggerFiredSignalData::UPDATE, $written, self::OWNER]],
            $this->announced());
    }

    public function testABulkWriteWithWideTextKeysReachesItsOwnerInBoundedFrames(): void
    {
        $codes = $this->prepareWideTarget();
        self::assertGreaterThan(SocketConstants::MAX_AGENT_SIGNAL_BYTES, strlen(json_encode($codes, JSON_UNESCAPED_UNICODE)));
        $receiptId = $this->underReceipt(function () use ($codes): int {
            foreach (array_chunk($codes, self::ROWS_PER_INSERT) as $chunk) {
                Database::sqlRun('INSERT INTO `' . TriggerFramesWideEntity::_table . '` (code, quantity) VALUES '
                    . implode(', ', array_fill(0, count($chunk), '(?, 1)')), $chunk);
            }

            return JournalReceiptScope::currentId();
        });
        $this->queued();

        $journal = new TriggerFramesJournal();
        CustomTriggerDelivery::forward(
            new CustomTriggerFiredSignalData(TriggerFramesObjects::COLLECTION_KEY, CustomTriggerFiredSignalData::INSERT, $receiptId, self::OWNER),
            $journal,
            static function (): void {
            },
            static function (): void {
            },
        );

        $portions = [];
        foreach ($this->queued() as $signal) {
            self::assertSame(HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS, $signal->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            self::assertInstanceOf(CustomTriggerRowsSignalData::class, $signal->data->data);
            $line = WorkerDaemonClient::encodeLine(new WorkerAgentMessageDTO('journal', $signal, $signal->localSend?->sendId));
            self::assertLessThan(SocketConstants::MAX_AGENT_SIGNAL_BYTES, strlen($line));
            $portions[] = $signal->data->data;
        }

        self::assertGreaterThan(1, count($portions));
        self::assertLessThan(CustomTriggerRowsPortions::MAX_KEYS, count($portions[0]->created));
        self::assertSame($codes, array_merge(...array_map(
            static fn (CustomTriggerRowsSignalData $rows): array => array_merge(...$rows->created),
            $portions,
        )));
        $last = end($portions);
        self::assertSame([], [...$last->updated, ...$last->deleted]);

        CustomTriggerRowsReread::apply(new TriggerFramesWideOwner(), $last);
        $facts = [];
        foreach ($this->queued() as $signal) {
            self::assertInstanceOf(DbSyncCreatedSignalData::class, $signal->data);
            $facts[] = $signal->data->idString;
        }
        self::assertSame(array_merge(...$last->created), $facts);
        self::assertSame(end($codes), end($facts));
    }

    /**
     * Creates the target the bulk write fills, with the journal's service triggers on it, and publishes
     * the catalog in which the fixture rows' INSERT writes it.
     *
     * @return list<string> Keys of the bulk write in the order it inserts them
     */
    private function prepareWideTarget(): array
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, TriggerFramesWideHilos::class);
        $table = TriggerFramesWideEntity::_table;
        Database::sqlRun("DROP TABLE IF EXISTS `{$table}`");
        Database::sqlRun("CREATE TABLE `{$table}` (code VARCHAR(768) NOT NULL PRIMARY KEY, quantity INT NOT NULL) "
            . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
        $schema = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX)[$table];
        $placements = [];
        foreach ($schema->columns as $column => $_nullable) {
            $placements[$column] = new JournalColumnPlacement(
                in_array($column, $schema->primaryKey, true) ? JournalColumnMode::RECORD_KEY : JournalColumnMode::VALUE,
            );
        }
        $types = JournalTriggerColumnTypes::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
        foreach (JournalTriggerRenderer::render($schema, $placements, $types, 1) as $service) {
            Database::sqlRun($service->sql(ChangeLogDatabase::configuredName()));
        }

        CustomTriggerWriteColumnSource::publish([
            new CustomTriggerFile(self::ON_INSERT, 0, false, 'fixture catalog only', TriggerFramesEntity::_table, 'AFTER', 'INSERT',
                new CustomTriggerHeader([$table => ['quantity']], [], [])),
        ], [$table => new CustomTriggerDeliveryKey(['code' => PhpType::STRING])]);
        $this->context->mountWide();

        // 764 four-byte letters and a four-digit number: about 3 KB of JSON per key.
        return array_map(static fn (int $row): string => str_repeat('🌿', 764) . sprintf('%04d', $row), range(1, self::BULK_ROWS));
    }

    /**
     * @param callable $callback Work of the receipt frame
     * @return mixed Callback result
     */
    private function underReceipt(callable $callback): mixed
    {
        return JournalReceiptScope::run(JournalReceiptData::agent('fixture-frame', self::OWNER), $callback);
    }

    private function recount(TriggerFramesObject $row, int $quantity): void
    {
        $this->writeAsOwner(static fn () => $row->recount($quantity));
    }

    private function writeAsOwner(callable $write): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::OWNER), $write);
    }

    /** @return list<array{string, string, int, ?string}> Queued announcements, in queue order */
    private function announced(): array
    {
        return array_map(
            static fn (CustomTriggerFiredSignalData $fired): array
                => [$fired->collectionKey, $fired->event, $fired->receiptId, $fired->writerAgentId],
            $this->router->fired,
        );
    }

    /** @return list<SignalDTO> Signals queued so far, taken off the queue */
    private function queued(): array
    {
        $signals = [];
        while (($signal = $this->router->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }

        return $signals;
    }

    /** Drops only this fixture's journal tables. */
    private function dropJournalTables(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
            Database::sqlRun("DROP TABLE IF EXISTS {$database}.`{$table}`");
        }
    }
}

/** Keeps the queued custom trigger announcements in a list of their own, beside the normal queue. */
final class TriggerFramesRouter extends SignalRouter
{
    /** @var list<CustomTriggerFiredSignalData> Announcements in the order they were queued */
    public array $fired = [];

    /**
     * @param SignalSourceInterface $signalSource Original transport source
     * @param SignalTypeInterface $signalType Existing signal type
     * @param SignalNameInterface $signalName Existing signal name
     * @param SignalDataInterface $signalData Original frame payload
     */
    public function queueSignal(
        SignalSourceInterface $signalSource,
        SignalTypeInterface $signalType,
        SignalNameInterface $signalName,
        SignalDataInterface $signalData,
    ): void {
        parent::queueSignal($signalSource, $signalType, $signalName, $signalData);
        if ($signalName->getName() === HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_FIRED) {
            Assert::assertInstanceOf(AgentSignalData::class, $signalData);
            Assert::assertInstanceOf(CustomTriggerFiredSignalData::class, $signalData->data);
            $this->fired[] = $signalData->data;
        }
    }
}

/** A facade with the journal switched on, so the framework mounts its receipts. */
abstract class TriggerFramesHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::CHANGE_LOG];
}

/** The same facade with a single whole owner of the bulk write's target. */
abstract class TriggerFramesWideHilos extends TriggerFramesHilos
{
    public const array AGENTS = [TriggerFramesWideOwner::AGENT_TYPE => [AgentRegistryKey::WORKER => TriggerFramesWideOwner::class]];
}

/** Sends the journal's deliveries through the router like the journal agent. */
final class TriggerFramesJournal extends AbstractAgent
{
    public const string AGENT_TYPE = 'trigger_frames_journal';

    public function onStop(): void
    {
    }
}

/** Whole owner of the bulk write's target, rereading the keys it is told about. */
final class TriggerFramesWideOwner extends AbstractAgent
{
    public const string AGENT_TYPE = 'trigger_frames_wide_owner';
    public const array OWNS_DB = [
        TriggerFramesWideObjects::COLLECTION_KEY => [TruthSourceOperation::Add, TruthSourceOperation::Update, TruthSourceOperation::Remove],
    ];

    public function onStop(): void
    {
    }
}

/** The framework mounts, the journal receipts among them, and the fixture rows. */
final class TriggerFramesContext extends HilosDbContext
{
    public function configure(): void
    {
        parent::configure();
        $this->_objectCollections[TriggerFramesObjects::COLLECTION_KEY] = TriggerFramesObjects::initDB(Objects::LAZY_STRATEGY_KEY);
    }

    public function rows(): TriggerFramesObjects
    {
        return $this->_objectCollections[TriggerFramesObjects::COLLECTION_KEY];
    }

    /** Mounts the target of the bulk write beside the fixture rows. */
    public function mountWide(): void
    {
        $this->_objectCollections[TriggerFramesWideObjects::COLLECTION_KEY] = TriggerFramesWideObjects::initDB(Objects::LAZY_STRATEGY_KEY);
    }
}

final class TriggerFramesEntity extends Entity
{
    public const string _table = 'trigger_frames_fixture';
    public const array _primary = ['id'];
    public const array _columns = ['id', 'quantity'];
    public const bool _journaled = true;
    public const array _types = ['id' => PhpType::INTEGER->value, 'quantity' => PhpType::INTEGER->value];

    public ?int $id = null;
    public ?int $quantity = null;
}

final class TriggerFramesEntities extends EntityCollection
{
    public const string ENTITY_CLASS = TriggerFramesEntity::class;
}

/** @extends Object_<TriggerFramesEntity> */
final class TriggerFramesObject extends Object_
{
    public const string ENTITY_CLASS = TriggerFramesEntity::class;
    public const string OBJECT_COLLECTION_CLASS = TriggerFramesObjects::class;

    /** @param int $quantity Stored count to write through the ordinary save */
    public function recount(int $quantity): void
    {
        $this->entity->quantity = $quantity;
        $this->sync();
    }
}

/** @extends Objects<TriggerFramesObject> */
final class TriggerFramesObjects extends Objects
{
    public const string COLLECTION_KEY = 'trigger_frames_fixture';
    public const string OBJECT_CLASS = TriggerFramesObject::class;
    public const string ENTITY_COLLECTION_CLASS = TriggerFramesEntities::class;
}

final class TriggerFramesWideEntity extends Entity
{
    public const string _table = 'trigger_frames_wide';
    public const string _primary = 'code';
    public const array _columns = ['code', 'quantity'];
    public const bool _journaled = true;
    public const array _types = ['code' => PhpType::STRING->value, 'quantity' => PhpType::INTEGER->value];

    public ?string $code = null;
    public ?int $quantity = null;
}

final class TriggerFramesWideEntities extends EntityCollection
{
    public const string ENTITY_CLASS = TriggerFramesWideEntity::class;
}

/** @extends Object_<TriggerFramesWideEntity> */
final class TriggerFramesWideObject extends Object_
{
    public const string ENTITY_CLASS = TriggerFramesWideEntity::class;
    public const string OBJECT_COLLECTION_CLASS = TriggerFramesWideObjects::class;
}

/** @extends Objects<TriggerFramesWideObject> */
final class TriggerFramesWideObjects extends Objects
{
    public const string COLLECTION_KEY = 'trigger_frames_wide';
    public const string OBJECT_CLASS = TriggerFramesWideObject::class;
    public const string ENTITY_COLLECTION_CLASS = TriggerFramesWideEntities::class;

    /** @return CustomTriggerRowAddress The text key is the address */
    protected function declareCustomTriggerRowAddress(): CustomTriggerRowAddress
    {
        return new CustomTriggerRowAddress(
            self::class,
            self::LAZY_STRATEGY_KEY,
            static fn(array $key, string $address): string => $address,
        );
    }

    /**
     * @param int|string|null $key Text primary key
     * @return ?TriggerFramesWideObject Stored row, if present
     */
    protected function lazyLoadObject(int|string|null $key): ?TriggerFramesWideObject
    {
        $entity = $key === null ? null : TriggerFramesWideEntity::getById((string)$key);
        return $entity === null ? null : TriggerFramesWideObject::fromEntity($entity);
    }
}
