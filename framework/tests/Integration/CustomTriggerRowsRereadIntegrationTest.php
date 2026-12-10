<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\CustomTriggerDeliveryKey;
use Hilos\Database\ChangeLog\CustomTriggerFile;
use Hilos\Database\ChangeLog\CustomTriggerHeader;
use Hilos\Database\ChangeLog\CustomTriggerRowAddress;
use Hilos\Database\ChangeLog\CustomTriggerRowsReread;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\Entity\Collection\EntityCollection;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\PhpType;
use Hilos\Core\Table\TableConstants;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerSourceState;
use mysqli;
use ReflectionProperty;

/**
 * Rereads committed SQL writes and delivers the real queued DB-sync facts to a second store.
 * The table has no triggers. The fixture supplies the confirmed catalog metadata independently.
 */
final class CustomTriggerRowsRereadIntegrationTest extends FrameworkIntegrationTestCase
{
    private const string TRIGGER = 'fixture_recount';
    private const string OTHER_TRIGGER = 'fixture_rename';
    private const string FIRST = '7:floor:1';
    private const string SECOND = '7:floor:2';
    private const string MISSING = '7:003';
    private const array FIRST_KEY = [7, 'floor:1'];
    private const array SECOND_KEY = [7, 'floor:2'];
    private const array MISSING_KEY = [7, '003'];

    private ?HilosDbContext $previousDb = null;
    private ?SignalRouter $previousRouter = null;
    private TriggerSourceState $triggerSource;
    private TriggerRereadContext $ownerContext;
    private TriggerRereadContext $readerContext;

    protected function setUp(): void
    {
        $this->previousDb = Hilos::$db;
        $this->previousRouter = Hilos::$sr;
        $this->triggerSource = new TriggerSourceState();
        parent::setUp();

        $table = TriggerRereadEntity::_table;
        Database::sqlRun("DROP TABLE IF EXISTS `{$table}`");
        Database::sqlRun("CREATE TABLE `{$table}` (bucket INT NOT NULL, code VARCHAR(10) NOT NULL,"
            . ' quantity INT NOT NULL, label VARCHAR(40) NOT NULL, PRIMARY KEY (bucket, code)) ' . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
        Database::sqlRun("INSERT INTO `{$table}` VALUES (7, 'floor:1', 10, 'first'), (7, 'floor:2', 20, 'second')");
        JournalTriggerFiles::setPath(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers');
        $this->publishCatalog();
        $this->ownerContext = new TriggerRereadContext();
        $this->ownerContext->configure();
        $this->readerContext = new TriggerRereadContext();
        $this->readerContext->configure();
        Hilos::$db = $this->ownerContext;
        Hilos::$sr = new SignalRouter();
    }

    /** Refreshes the fixture snapshot after each physical key change. */
    private function publishCatalog(): void
    {
        $table = TriggerRereadEntity::_table;
        $schema = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX)[$table];
        $columns = [];
        $charWidths = [];
        foreach ($schema->primaryKey as $column) {
            $type = $schema->typeOf($column);
            $columns[$column] = PhpType::forMysqlType($type)[0];
            if ($type === 'char') {
                $charWidths[$column] = $schema->lengthOf($column);
            }
        }
        CustomTriggerWriteColumnSource::publish([
            new CustomTriggerFile(self::TRIGGER, 0, false, 'fixture catalog only', $table, 'AFTER', 'UPDATE',
                new CustomTriggerHeader([$table => ['quantity']], [], [])),
            new CustomTriggerFile(self::OTHER_TRIGGER, 0, false, 'fixture catalog only', $table, 'AFTER', 'UPDATE',
                new CustomTriggerHeader([$table => ['label']], [], [])),
        ], [$table => new CustomTriggerDeliveryKey($columns, $charWidths)]);
    }

    protected function tearDown(): void
    {
        FixtureCleanup::run(
            static function (): void {
                if (Database::isConnected()) {
                    Database::sqlRun('DROP TABLE IF EXISTS `' . TriggerRereadEntity::_table . '`');
                }
            },
            parent::tearDown(...),
            function (): void {
                $this->triggerSource->restore();
                Hilos::$db = $this->previousDb;
                Hilos::$sr = $this->previousRouter;
            },
        );
    }

    public function testHeldAndColdUpdatesReachTheSecondHolderAndMissingRowsStaySilent(): void
    {
        $owner = $this->ownerContext->rows();
        $reader = $this->readerContext->rows();
        $held = $this->hold($owner, self::FIRST);
        self::assertSame([self::FIRST, self::SECOND], iterator_to_array($reader->loadByColumn('bucket', 7), false));
        $readerFirst = $reader[self::FIRST];
        $readerSecond = $reader[self::SECOND];
        self::assertFalse(isset($owner[self::SECOND]));

        $table = TriggerRereadEntity::_table;
        Database::sqlRun("UPDATE `{$table}` SET quantity = 11 WHERE bucket = 7 AND code = 'floor:1'");
        Database::sqlRun("UPDATE `{$table}` SET quantity = 22, label = 'unrelated' WHERE bucket = 7 AND code = 'floor:2'");
        $facts = $this->reread(updated: [self::FIRST_KEY, self::SECOND_KEY, self::FIRST_KEY, self::MISSING_KEY]);

        self::assertCount(2, $facts);
        [$first, $second] = $facts;
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $first);
        self::assertSame(['quantity' => 11], $first->row);
        self::assertSame(['quantity' => 10], $first->previous);
        self::assertSame($held, $owner[self::FIRST]);
        self::assertSame(11, $held->valueForColumn('quantity'));
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $second);
        self::assertSame(self::SECOND, $second->idString);
        self::assertSame(['quantity' => 22], $second->row);
        self::assertSame([], $second->previous);
        self::assertFalse(isset($owner[self::SECOND]));
        self::assertFalse(isset($owner[self::MISSING]));

        Hilos::$db = $this->readerContext;
        self::assertTrue(DbSyncApplicator::applyUpdated($first, skipSelfBroadcastCheck: false)->accepted);
        self::assertTrue(DbSyncApplicator::applyUpdated(DbSyncUpdatedSignalData::fromArray($second->toArray()), skipSelfBroadcastCheck: false)
            ->accepted);
        self::assertSame(11, $readerFirst->valueForColumn('quantity'));
        self::assertSame(22, $readerSecond->valueForColumn('quantity'));
        self::assertSame('second', $readerSecond->valueForColumn('label'));
        self::assertFalse(isset($owner[self::SECOND]));
    }

    /** A text key that the row address cannot carry leaves both holders alone and the batch continues. */
    public function testTextKeyWithSeparatorIsSkippedAndTheNextUpdateReachesTheSecondHolder(): void
    {
        $table = TriggerRereadEntity::_table;
        Database::sqlRun("DELETE FROM `{$table}`");
        Database::sqlRun("ALTER TABLE `{$table}` MODIFY bucket VARCHAR(10) NOT NULL");
        Database::sqlRun("INSERT INTO `{$table}` VALUES ('north', 'floor:1', 10, 'first'), ('south', 'floor2', 20, 'second')");
        $this->publishCatalog();
        $owner = $this->ownerContext->mountTextKeys();
        $reader = $this->readerContext->mountTextKeys();
        $reader->loadAllFromDB();

        Database::sqlRun("UPDATE `{$table}` SET quantity = quantity + 1");
        $skippedAddress = 'north:floor:1';
        $deliveredAddress = 'south:floor2';
        $subscriber = $this->createMock(SourceChangeSubscriberInterface::class);
        $subscriber->expects(self::once())->method('onSourceChange')->with(self::callback(
            static fn (SourceChange $change): bool => $change->sourceKey === TriggerRereadObjects::COLLECTION_KEY
                && $change->sourceId === $deliveredAddress,
        ));
        SourceChangeBus::subscribe($subscriber);
        ob_start();
        try {
            $facts = $this->reread(updated: [['north', 'floor:1'], ['south', 'floor2']]);
        } finally {
            $log = ob_get_clean();
            SourceChangeBus::reset();
        }
        self::assertStringContainsString('composite key contains a separator and has multiple non-integer columns', $log);
        self::assertStringContainsString(TriggerRereadObjects::COLLECTION_KEY, $log);
        self::assertFalse(isset($owner[$skippedAddress]));
        self::assertFalse(isset($owner[$deliveredAddress]));
        self::assertCount(1, $facts);
        [$update] = $facts;
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $update);
        self::assertSame($deliveredAddress, $update->idString);

        Hilos::$db = $this->readerContext;
        self::assertTrue(DbSyncApplicator::applyUpdated($update, skipSelfBroadcastCheck: false)->accepted);
        self::assertSame(10, $reader[$skippedAddress]->valueForColumn('quantity'));
        self::assertSame(21, $reader[$deliveredAddress]->valueForColumn('quantity'));
    }

    public function testHeldAndColdDeletionsReachTheSecondHolderAndCanBeRepeated(): void
    {
        $owner = $this->ownerContext->rows();
        $reader = $this->readerContext->rows();
        $held = $this->hold($owner, self::FIRST);
        $this->hold($reader, self::FIRST);
        $this->hold($reader, self::SECOND);
        self::assertFalse(isset($owner[self::SECOND]));
        Database::sqlRun('DELETE FROM `' . TriggerRereadEntity::_table . '` WHERE bucket = 7');

        foreach ([$held->toArray(), []] as $expectedFirstSnapshot) {
            $facts = $this->reread(deleted: [self::FIRST_KEY, self::SECOND_KEY, self::FIRST_KEY]);
            self::assertCount(2, $facts);
            self::assertSame(self::FIRST, $facts[0]->idString);
            self::assertSame(self::SECOND, $facts[1]->idString);
            self::assertSame($expectedFirstSnapshot, $facts[0]->row);
            self::assertSame([], $facts[1]->row);
            self::assertFalse(isset($owner[self::FIRST]));
            self::assertFalse(isset($owner[self::SECOND]));

            Hilos::$db = $this->readerContext;
            foreach ($facts as $fact) {
                self::assertInstanceOf(DbSyncDeletedSignalData::class, $fact);
                self::assertTrue(DbSyncApplicator::applyDeleted($fact, skipSelfBroadcastCheck: false)->accepted);
                self::assertFalse(isset($reader[$fact->idString]));
            }
        }
    }

    public function testCreationAndDeletionOfTheSameKeyUseTheFinalRow(): void
    {
        $owner = $this->ownerContext->rows();
        $reader = $this->readerContext->rows();
        $old = $this->hold($reader, self::FIRST);
        $table = TriggerRereadEntity::_table;
        Database::sqlRun("DELETE FROM `{$table}` WHERE bucket = 7");
        Database::sqlRun("INSERT INTO `{$table}` VALUES (7, 'floor:1', 30, 'replacement'), (7, '003', 40, 'new')");
        Database::sqlRun("UPDATE `{$table}` SET quantity = 41 WHERE bucket = 7 AND code = '003'");
        $facts = $this->reread(
            created: [self::FIRST_KEY, self::SECOND_KEY, self::MISSING_KEY, self::MISSING_KEY],
            updated: [self::MISSING_KEY],
            deleted: [self::FIRST_KEY, self::SECOND_KEY],
        );

        self::assertCount(4, $facts);
        [$replacement, $refreshOld, $deleted, $new] = $facts;
        self::assertInstanceOf(DbSyncCreatedSignalData::class, $replacement);
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $refreshOld);
        self::assertInstanceOf(DbSyncDeletedSignalData::class, $deleted);
        self::assertInstanceOf(DbSyncCreatedSignalData::class, $new);
        self::assertSame('replacement', $owner[self::FIRST]->valueForColumn('label'));
        self::assertFalse(isset($owner[self::SECOND]));
        self::assertSame(41, $owner[self::MISSING]->valueForColumn('quantity'));

        Hilos::$db = $this->readerContext;
        self::assertTrue(DbSyncApplicator::applyCreated($replacement, skipSelfBroadcastCheck: false)->accepted);
        self::assertTrue(DbSyncApplicator::applyUpdated($refreshOld, skipSelfBroadcastCheck: false)->accepted);
        self::assertTrue(DbSyncApplicator::applyCreated($new, skipSelfBroadcastCheck: false)->accepted);
        self::assertSame('replacement', $old->valueForColumn('label'));
        self::assertSame(41, $reader[self::MISSING]->valueForColumn('quantity'));
    }

    public function testReplacingAKeyWithDifferentCaseDeletesTheOldAddress(): void
    {
        $table = TriggerRereadEntity::_table;
        Database::sqlRun("ALTER TABLE `{$table}` MODIFY code VARCHAR(10) COLLATE utf8mb4_general_ci NOT NULL");
        $owner = $this->ownerContext->rows();
        $reader = $this->readerContext->rows();
        $this->hold($owner, self::FIRST);
        $this->hold($reader, self::FIRST);
        Database::sqlRun("DELETE FROM `{$table}` WHERE bucket = 7 AND code = 'floor:1'");
        Database::sqlRun("INSERT INTO `{$table}` VALUES (7, 'FLOOR:1', 30, 'replacement')");

        $facts = $this->reread(created: [[7, 'FLOOR:1']], deleted: [self::FIRST_KEY]);
        self::assertCount(2, $facts);
        [$create, $delete] = $facts;
        self::assertInstanceOf(DbSyncCreatedSignalData::class, $create);
        self::assertInstanceOf(DbSyncDeletedSignalData::class, $delete);
        self::assertSame('7:FLOOR:1', $create->idString);
        self::assertSame(self::FIRST, $delete->idString);
        self::assertFalse(isset($owner[self::FIRST]));
        self::assertSame(30, $owner[$create->idString]->valueForColumn('quantity'));

        Hilos::$db = $this->readerContext;
        self::assertTrue(DbSyncApplicator::applyCreated($create, skipSelfBroadcastCheck: false)->accepted);
        self::assertTrue(DbSyncApplicator::applyDeleted($delete, skipSelfBroadcastCheck: false)->accepted);
        self::assertFalse(isset($reader[self::FIRST]));
        self::assertSame(30, $reader[$create->idString]->valueForColumn('quantity'));
    }

    public function testStockCompositeLoaderIsRefusedBeforeReadingOrPublishing(): void
    {
        $owner = $this->ownerContext->mountRows(TriggerRereadStockObjects::class);
        $owner->loadAllFromDB();
        self::assertSame([7], $owner->keys());
        $held = $owner[7];
        $table = TriggerRereadEntity::_table;
        Database::sqlRun("UPDATE `{$table}` SET quantity = 50");
        $this->assertSkippedWithoutReading('mounted loader has no confirmed address',
            [self::FIRST_KEY], [self::SECOND_KEY], [self::MISSING_KEY]);
        self::assertSame($held, $owner[7]);
        self::assertSame([7], $owner->keys());
    }

    public function testEmptyTextAddressIsSkippedAcrossMutationsAndDeliveryContinues(): void
    {
        $table = TriggerRereadEntity::_table;
        Database::sqlRun("DROP TABLE `{$table}`");
        Database::sqlRun("CREATE TABLE `{$table}` (code VARCHAR(10) PRIMARY KEY, quantity INT NOT NULL) "
            . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
        Database::sqlRun("INSERT INTO `{$table}` VALUES ('', 10), ('text:2', 20), ('text:3', 30)");
        $this->publishCatalog();
        $owner = $this->ownerContext->mountRows(TriggerRereadSingleTextObjects::class);
        $reader = $this->readerContext->mountRows(TriggerRereadSingleTextObjects::class);
        $readUpdate = $reader['text:2'];
        $readDelete = $reader['text:3'];
        Database::sqlRun("UPDATE `{$table}` SET quantity = 22");
        Database::sqlRun("DELETE FROM `{$table}` WHERE code = 'text:3'");
        Database::sqlRun("INSERT INTO `{$table}` VALUES ('text:1', 10)");
        self::assertFalse(isset($owner['']));
        $this->assertSkippedWithoutReading('row address is empty', [['']], [], []);
        $this->assertSkippedWithoutReading('row address is empty', [], [['']], []);
        $this->assertSkippedWithoutReading('row address is empty', [], [], [['']]);

        [$create, $update, $delete] = $facts = $this->reread(
            created: [[''], ['text:1']], updated: [[''], ['text:2']], deleted: [[''], ['text:3']],
        );
        self::assertCount(3, $facts);
        self::assertInstanceOf(DbSyncCreatedSignalData::class, $create);
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $update);
        self::assertInstanceOf(DbSyncDeletedSignalData::class, $delete);
        self::assertFalse(isset($owner['text:2']));
        self::assertSame('text:1', $owner['text:1']->getIdString());

        Hilos::$db = $this->readerContext;
        self::assertTrue(DbSyncApplicator::applyCreated($create, skipSelfBroadcastCheck: false)->accepted);
        self::assertTrue(DbSyncApplicator::applyUpdated($update, skipSelfBroadcastCheck: false)->accepted);
        self::assertTrue(DbSyncApplicator::applyDeleted($delete, skipSelfBroadcastCheck: false)->accepted);
        self::assertSame($readUpdate, $reader['text:2']);
        self::assertSame(22, $readUpdate->valueForColumn('quantity'));
        self::assertSame('text:3', $readDelete->getIdString());
        self::assertFalse(isset($reader['text:3']));
    }

    public function testStockIntegerLoaderDeliversZeroToTheHeldObject(): void
    {
        $this->createIntegerTarget();
        $owner = $this->ownerContext->mountRows(TriggerRereadDeclaredIntObjects::class, Objects::LAZY_STRATEGY_NONE);
        $reader = $this->readerContext->mountRows(TriggerRereadDeclaredIntObjects::class);
        $held = $owner[0];
        $read = $reader['0'];
        self::assertTrue($owner->isAllLoaded());
        self::assertSame('0', $held->getIdString());
        self::assertSame('0', $read->getIdString());
        self::assertSame([0], iterator_to_array($reader->loadByColumn(TriggerRereadIntEntity::_primary, 0), preserve_keys: false));
        $table = TriggerRereadIntEntity::_table;
        Database::sqlRun("UPDATE `{$table}` SET quantity = 23");

        [$update] = $facts = $this->reread(updated: [[0]]);
        self::assertCount(1, $facts);
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $update);
        self::assertSame('0', $update->idString);
        self::assertSame($held, $owner['0']);
        self::assertSame(23, $held->valueForColumn('quantity'));
        Hilos::$db = $this->readerContext;
        self::assertTrue(DbSyncApplicator::applyUpdated($update, skipSelfBroadcastCheck: false)->accepted);
        self::assertSame($read, $reader[0]);
        self::assertSame(23, $read->valueForColumn('quantity'));
    }

    public function testUndeclaredIntegerMountIsRefusedBeforeReadingOrPublishing(): void
    {
        $this->createIntegerTarget();
        $owner = $this->ownerContext->mountRows(TriggerRereadIntObjects::class);
        $held = $owner[0];
        self::assertSame('0', $held->getIdString());
        $table = TriggerRereadIntEntity::_table;
        Database::sqlRun("UPDATE `{$table}` SET quantity = 23");

        $this->assertSkippedWithoutReading('mounted loader has no confirmed address', [], [[0]], []);
        self::assertSame($held, $owner[0]);
        self::assertSame(10, $held->valueForColumn('quantity'));
    }

    /** A bucket recorded as text is refused by the same type rule the journal uses, before any read. */
    public function testBucketRecordedAsTextIsSkippedBeforeReading(): void
    {
        $table = TriggerRereadEntity::_table;
        CustomTriggerWriteColumnSource::publish([
            new CustomTriggerFile(self::TRIGGER, 0, false, 'fixture catalog only', $table, 'AFTER', 'UPDATE',
                new CustomTriggerHeader([$table => ['quantity']], [], [])),
            new CustomTriggerFile(self::OTHER_TRIGGER, 0, false, 'fixture catalog only', $table, 'AFTER', 'UPDATE',
                new CustomTriggerHeader([$table => ['label']], [], [])),
        ], [$table => new CustomTriggerDeliveryKey(['bucket' => PhpType::STRING, 'code' => PhpType::STRING])]);

        $this->assertSkippedWithoutReading(
            'key column bucket is mapped to an Entity type other than its physical type',
            [],
            [self::FIRST_KEY],
            [],
        );
    }

    public function testNonStringDeclarationsSkipTheirRowsAndDeliverTheNextStringAddress(): void
    {
        $this->createIntegerTarget();
        $owner = $this->ownerContext->mountRows(TriggerRereadWrongReturnObjects::class);
        $table = TriggerRereadIntEntity::_table;
        Database::sqlRun("INSERT INTO `{$table}` VALUES (17, 10), (28, 10)");
        $held = $owner[0];
        $wrong = [$owner[17], $owner[28]];
        Database::sqlRun("UPDATE `{$table}` SET quantity = 23");
        $this->assertSkippedWithoutReading('mounted loader returned a non-string address', [], [[17], [28]], []);

        $subscriber = $this->createMock(SourceChangeSubscriberInterface::class);
        $subscriber->expects(self::once())->method('onSourceChange');
        SourceChangeBus::subscribe($subscriber);
        ob_start();
        try {
            [$fact] = $facts = $this->reread(updated: [[17], [28], [0]]);
        } finally {
            $log = ob_get_clean();
            SourceChangeBus::reset();
        }
        self::assertCount(1, $facts);
        self::assertSame('0', $fact->idString);
        self::assertSame(23, $held->valueForColumn('quantity'));
        foreach ($wrong as $object) {
            self::assertSame(10, $object->valueForColumn('quantity'));
        }
        self::assertSame(2, substr_count($log, 'mounted loader returned a non-string address'));
        self::assertStringNotContainsString('wrong list address', $log);
    }

    public function testAddressTypeErrorSkipsItsRowAndDeliversTheNextStringAddress(): void
    {
        $this->createIntegerTarget();
        $owner = $this->ownerContext->mountRows(TriggerRereadTypedAddressObjects::class);
        $table = TriggerRereadIntEntity::_table;
        Database::sqlRun("INSERT INTO `{$table}` VALUES (17017, 10), (28028, 10)");
        $held = $owner[0];
        $wrong = $owner[17017];
        $unaddressed = $owner[28028];
        Database::sqlRun("UPDATE `{$table}` SET quantity = 23");

        $typeErrorReason = 'mounted loader encountered a type error while calculating the row address';
        $this->assertSkippedWithoutReading($typeErrorReason, [], [[17017]], []);
        $this->assertSkippedWithoutReading('mounted loader has no confirmed address', [], [[28028]], []);

        $subscriber = $this->createMock(SourceChangeSubscriberInterface::class);
        $subscriber->expects(self::once())->method('onSourceChange');
        SourceChangeBus::subscribe($subscriber);
        ob_start();
        try {
            $facts = $this->reread(updated: [[17017], [28028], [0]]);
        } finally {
            $log = ob_get_clean();
            SourceChangeBus::reset();
        }

        self::assertCount(1, $facts);
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $facts[0]);
        self::assertSame('0', $facts[0]->idString);
        self::assertSame(23, $held->valueForColumn('quantity'));
        self::assertSame(10, $wrong->valueForColumn('quantity'));
        self::assertSame(10, $unaddressed->valueForColumn('quantity'));
        self::assertSame(1, substr_count($log, $typeErrorReason));
        self::assertSame(1, substr_count($log, 'mounted loader has no confirmed address'));
        self::assertStringNotContainsString('17017', $log);
        self::assertStringNotContainsString('28028', $log);
        self::assertStringNotContainsString('Return value must be of type', $log);
    }

    public function testOverriddenObjectAddressRequiresItsOwnLoaderDeclaration(): void
    {
        $this->createIntegerTarget();
        $owner = $this->ownerContext->mountRows(TriggerRereadPrefixedIntObjects::class);
        $owner->loadAllFromDB();
        self::assertSame('prefix:0', $owner[0]->getIdString());
        $this->assertSkippedWithoutReading('mounted loader has no confirmed address', [], [[0]], []);
    }

    public function testRemountRequiresItsOwnClassAndStrategyDeclaration(): void
    {
        $this->createIntegerTarget();
        self::assertNull(TriggerRereadDeclaredIntObjects::initEmpty()->customTriggerRowAddressing());
        $owner = $this->ownerContext->mountRows(TriggerRereadDeclaredIntObjects::class);
        $held = $owner[0];
        $table = TriggerRereadIntEntity::_table;
        Database::sqlRun("UPDATE `{$table}` SET quantity = 23");
        self::assertCount(1, $this->reread(updated: [[0]]));
        self::assertSame(23, $held->valueForColumn('quantity'));

        foreach ([
            [TriggerRereadInheritedIntObjects::class, Objects::LAZY_STRATEGY_KEY],
            [TriggerRereadDeclaredIntObjects::class, Objects::LAZY_STRATEGY_BATCH],
        ] as [$class, $strategy]) {
            $owner = $this->ownerContext->mountRows($class, $strategy);
            $owner->loadAllFromDB();
            $held = $owner[0];
            self::assertSame('0', $held->getIdString());
            $this->assertSkippedWithoutReading('mounted loader has no confirmed address', [[0]], [[0]], [[0]]);
            self::assertSame($held, $owner[0]);
        }

        $owner = $this->ownerContext->mountRows(TriggerRereadDeclaredIntObjects::class);
        Database::sqlRun("UPDATE `{$table}` SET quantity = 34");
        [$fact] = $this->reread(updated: [[0]]);
        self::assertSame('0', $fact->idString);
        self::assertFalse(isset($owner[0]));
    }

    public function testFullWidthCharAddressMatchesBothHoldersAndSkipsPaddingDependentRows(): void
    {
        $table = TriggerRereadEntity::_table;
        Database::sqlRun("ALTER TABLE `{$table}` MODIFY code CHAR(8) NOT NULL");
        Database::sqlRun("UPDATE `{$table}` SET code = 'éfloor:1' WHERE code = ?", [self::FIRST_KEY[1]]);
        $this->publishCatalog();

        $owner = $this->ownerContext->rows();
        $reader = $this->readerContext->rows();
        $fullKey = '7:éfloor:1';
        Database::sqlRun("SET SESSION sql_mode = ''");
        $owner->loadAllFromDB();
        $owned = $this->hold($owner, $fullKey);
        $short = $this->hold($owner, self::SECOND);

        Database::sqlRun("SET SESSION sql_mode = 'PAD_CHAR_TO_FULL_LENGTH'");
        $paddedKey = self::SECOND . ' ';
        self::assertSame([$fullKey, $paddedKey], iterator_to_array($reader->loadByColumn('bucket', 7), false));
        $read = $this->hold($reader, $fullKey);
        $padded = $this->hold($reader, $paddedKey);
        self::assertSame($owned->getIdString(), $read->getIdString());
        self::assertNotSame($short->getIdString(), $padded->getIdString());

        Database::close();
        Database::connect();
        $mode = Database::sql('SELECT @@SESSION.sql_mode AS mode')->row()['mode'];
        try {
            Database::sqlRun("SET SESSION sql_mode = 'PAD_CHAR_TO_FULL_LENGTH'");
            Database::sqlRun("UPDATE `{$table}` SET quantity = 34");
            $reason = 'CHAR key component depends on its padding mode';
            $this->assertSkippedWithoutReading($reason, [self::SECOND_KEY], [[7, 'floor:2 ']], [self::MISSING_KEY]);
            [$fact] = $facts = $this->reread(updated: [[7, 'floor:2 '], [7, 'éfloor:1']]);
        } finally {
            Database::sqlRun('SET SESSION sql_mode = ?', [$mode]);
        }
        self::assertCount(1, $facts);
        self::assertSame($fullKey, $fact->idString);
        self::assertSame(34, $owned->valueForColumn('quantity'));
        self::assertSame(20, $short->valueForColumn('quantity'));
        Hilos::$db = $this->readerContext;
        self::assertTrue(DbSyncApplicator::applyUpdated($fact, skipSelfBroadcastCheck: false)->accepted);
        self::assertSame($read, $reader[$fullKey]);
        self::assertSame(34, $read->valueForColumn('quantity'));
        self::assertSame(20, $padded->valueForColumn('quantity'));
    }

    public function testFailedCharSelectStopsAfterTheEarlierAnnouncement(): void
    {
        $table = TriggerRereadEntity::_table;
        Database::sqlRun("ALTER TABLE `{$table}` MODIFY code CHAR(7) NOT NULL");
        $this->publishCatalog();
        $owner = $this->ownerContext->rows();
        $held = $this->hold($owner, self::FIRST);
        Database::sqlRun("UPDATE `{$table}` SET quantity = 28");

        $threadId = (int)Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        $config = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $control = new mysqli($config->host, $config->user, $config->password, $config->database, $config->port, $config->socket);
        $subscriber = $this->createMock(SourceChangeSubscriberInterface::class);
        $subscriber->expects(self::once())->method('onSourceChange')->willReturnCallback(
            static function () use ($control, $threadId): void {
                $control->query('KILL ' . $threadId);
            },
        );
        SourceChangeBus::subscribe($subscriber);
        ob_start();
        try {
            $this->reread(updated: [self::FIRST_KEY, self::SECOND_KEY]);
            self::fail('A failed CHAR read must stop at the storage failure');
        } catch (DatabaseException) {
            self::assertFalse(Database::isConnected());
        } finally {
            $log = ob_get_clean();
            SourceChangeBus::reset();
            $control->close();
            if (!Database::isConnected()) {
                Database::connect();
            }
        }
        self::assertStringContainsString('Custom trigger row reread failed.', $log);
        $announced = Hilos::$sr->getNextQueuedSignal()?->data;
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $announced);
        self::assertSame(self::FIRST, $announced->idString);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame(28, $held->valueForColumn('quantity'));
        self::assertFalse(isset($owner[self::SECOND]));
    }

    /** Replaces the composite target with the ordinary integer form. */
    private function createIntegerTarget(): void
    {
        $table = TriggerRereadIntEntity::_table;
        Database::sqlRun("DROP TABLE `{$table}`");
        Database::sqlRun("CREATE TABLE `{$table}` (code INT UNSIGNED PRIMARY KEY, quantity INT NOT NULL) "
            . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
        Database::sqlRun("INSERT INTO `{$table}` VALUES (0, 10)");
        $this->publishCatalog();
    }

    /**
     * @param string $reason Expected refusal in the log
     * @param list<list<int|string>> $created Keys of inserted rows
     * @param list<list<int|string>> $updated Keys of updated rows
     * @param list<list<int|string>> $deleted Keys of deleted rows
     */
    private function assertSkippedWithoutReading(string $reason, array $created, array $updated, array $deleted): void
    {
        $lastSql = new ReflectionProperty(Database::class, 'lastSql');
        $before = $lastSql->getValue();
        $subscriber = $this->createMock(SourceChangeSubscriberInterface::class);
        $subscriber->expects(self::never())->method('onSourceChange');
        SourceChangeBus::subscribe($subscriber);
        ob_start();
        try {
            self::assertSame([], $this->reread($created, $updated, $deleted));
        } finally {
            $log = ob_get_clean();
            SourceChangeBus::reset();
        }
        self::assertStringContainsString($reason, $log);
        self::assertStringContainsString(TriggerRereadObjects::COLLECTION_KEY, $log);
        self::assertSame($before, $lastSql->getValue());
    }

    /**
     * @param list<list<int|string>> $created Keys of inserted rows
     * @param list<list<int|string>> $updated Keys of updated rows
     * @param list<list<int|string>> $deleted Keys of deleted rows
     * @return list<DbSyncSignalDataInterface> Actual outgoing sync payloads, in order
     */
    private function reread(array $created = [], array $updated = [], array $deleted = []): array
    {
        Hilos::$db = $this->ownerContext;
        CustomTriggerRowsReread::apply(new TriggerRereadOwner(), new CustomTriggerRowsSignalData(
            TriggerRereadObjects::COLLECTION_KEY, [self::TRIGGER], $created, $updated, $deleted,
        ));

        $facts = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            self::assertInstanceOf(DbSyncSignalDataInterface::class, $signal->data);
            self::assertNull($signal->data->receiptId);
            self::assertNull($signal->data->writerAgentId);
            $facts[] = $signal->data;
        }

        return $facts;
    }

    private function hold(TriggerRereadObjects $store, string $key): TriggerRereadObject
    {
        $object = $store[$key];
        self::assertInstanceOf(TriggerRereadObject::class, $object);

        return $object;
    }
}

final class TriggerRereadContext extends HilosDbContext
{
    public function configure(): void
    {
        $this->_objectCollections[TriggerRereadObjects::COLLECTION_KEY] = TriggerRereadObjects::initDB(Objects::LAZY_STRATEGY_KEY);
    }

    public function rows(): TriggerRereadObjects
    {
        return $this->_objectCollections[TriggerRereadObjects::COLLECTION_KEY];
    }

    /** @return TriggerRereadTextObjects Mount for the case with two text key columns */
    public function mountTextKeys(): TriggerRereadTextObjects
    {
        $objects = TriggerRereadTextObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $this->_objectCollections[TriggerRereadObjects::COLLECTION_KEY] = $objects;

        return $objects;
    }

    /**
     * @param class-string<Objects> $class Alternative fixture loader for the physical target
     * @param int $strategy Loading strategy used by this fixture mount
     * @return Objects Mounted store under the same owned collection key
     */
    public function mountRows(string $class, int $strategy = Objects::LAZY_STRATEGY_KEY): Objects
    {
        return $this->_objectCollections[TriggerRereadObjects::COLLECTION_KEY] = $class::initDB($strategy);
    }
}

final class TriggerRereadOwner extends AbstractAgent
{
    public const string AGENT_TYPE = 'trigger_reread_owner';
    public const array OWNS_DB = [
        TriggerRereadObjects::COLLECTION_KEY => [TruthSourceOperation::Add, TruthSourceOperation::Update, TruthSourceOperation::Remove],
    ];

    public function onStop(): void
    {
    }
}

class TriggerRereadStockEntity extends Entity
{
    public const string _table = 'trigger_reread_fixture';
    public const array _primary = ['bucket', 'code'];
    public const array _columns = ['bucket', 'code', 'quantity', 'label'];
    public const bool _journaled = true;
    public const array _types = [
        'bucket' => PhpType::INTEGER->value,
        'code' => PhpType::STRING->value,
        'quantity' => PhpType::INTEGER->value,
        'label' => PhpType::STRING->value,
    ];

    public ?int $bucket = null;
    public ?string $code = null;
    public ?int $quantity = null;
    public ?string $label = null;
}

final class TriggerRereadEntity extends TriggerRereadStockEntity
{
    use TriggerRereadFullKeyResults;
}

/** Reindexes the fixture's query results before the base first-column index can hide a row. */
trait TriggerRereadFullKeyResults
{
    /**
     * Reads each original row from the same statement and indexes it under the complete key.
     *
     * @param array<string, mixed>|string $filters SQL filters
     * @param array<int, mixed>|string $filtersParam Bound parameters
     * @param array<string, string>|string $orderBy SQL ordering
     * @param int $limit Maximum rows
     * @param int $offset Rows to skip
     * @return EntityCollection Rows indexed by both key columns
     */
    public static function get(
        array|string $filters = [],
        array|string $filtersParam = [],
        array|string $orderBy = [],
        int $limit = TableConstants::NO_LIMIT,
        int $offset = 0,
    ): EntityCollection {
        parent::get($filters, $filtersParam, $orderBy, $limit, $offset);
        $entities = [];
        foreach (Database::rows() as $row) {
            $entity = static::fromRow($row);
            $entities[$entity->bucket . ':' . $entity->code] = $entity;
        }

        return EntityCollection::fromArray($entities);
    }

    /** @return EntityCollection Complete table under the composite keys */
    public static function getAll(): EntityCollection
    {
        return static::get();
    }
}

final class TriggerRereadEntities extends EntityCollection
{
    public const string ENTITY_CLASS = TriggerRereadEntity::class;
}

final class TriggerRereadStockEntities extends EntityCollection
{
    public const string ENTITY_CLASS = TriggerRereadStockEntity::class;
}

/** @extends Object_<TriggerRereadEntity> */
final class TriggerRereadObject extends Object_
{
    public const string ENTITY_CLASS = TriggerRereadEntity::class;
    public const string OBJECT_COLLECTION_CLASS = TriggerRereadObjects::class;
}

/** @extends Objects<TriggerRereadObject> */
final class TriggerRereadObjects extends Objects
{
    public const string COLLECTION_KEY = 'trigger_reread_fixture';
    public const string OBJECT_CLASS = TriggerRereadObject::class;
    public const string ENTITY_COLLECTION_CLASS = TriggerRereadEntities::class;

    use TriggerRereadCompositeAddressing;
}

/** Both composite mounts read and retain the whole key, including on an offset lookup. */
trait TriggerRereadCompositeAddressing
{
    /** @return CustomTriggerRowAddress The full row address used by the fixture loaders */
    protected function declareCustomTriggerRowAddress(): CustomTriggerRowAddress
    {
        return new CustomTriggerRowAddress(
            self::class,
            self::LAZY_STRATEGY_KEY,
            static fn(array $key, string $address): string => $address,
        );
    }

    /**
     * The fixture has a working lazy loader, so a plain offset read by the owner would retain the row.
     *
     * @param int|string|null $key Composite row key
     * @return ?Object_ Stored row, if present
     */
    protected function lazyLoadObject(int|string|null $key): ?Object_
    {
        if ($key === null) {
            return null;
        }
        [$bucket, $code] = explode(':', (string)$key, 2);
        $entity = static::entityClass()::get(['bucket' => $bucket, 'code' => $code])->first();

        return $entity === null ? null : (static::OBJECT_CLASS)::fromEntity($entity);
    }
}

/** @extends Object_<TriggerRereadStockEntity> */
final class TriggerRereadStockObject extends Object_
{
    public const string ENTITY_CLASS = TriggerRereadStockEntity::class;
    public const string OBJECT_COLLECTION_CLASS = TriggerRereadStockObjects::class;
}

/** @extends Objects<TriggerRereadStockObject> */
final class TriggerRereadStockObjects extends Objects
{
    public const string COLLECTION_KEY = TriggerRereadObjects::COLLECTION_KEY;
    public const string OBJECT_CLASS = TriggerRereadStockObject::class;
    public const string ENTITY_COLLECTION_CLASS = TriggerRereadStockEntities::class;
}

final class TriggerRereadTextEntity extends Entity
{
    use TriggerRereadFullKeyResults;

    public const string _table = TriggerRereadEntity::_table;
    public const array _primary = TriggerRereadEntity::_primary;
    public const array _columns = TriggerRereadEntity::_columns;
    public const array _types = [
        'bucket' => PhpType::STRING->value,
        'code' => PhpType::STRING->value,
        'quantity' => PhpType::INTEGER->value,
        'label' => PhpType::STRING->value,
    ];

    public ?string $bucket = null;
    public ?string $code = null;
    public ?int $quantity = null;
    public ?string $label = null;
}

final class TriggerRereadTextEntities extends EntityCollection
{
    public const string ENTITY_CLASS = TriggerRereadTextEntity::class;
}

/** @extends Object_<TriggerRereadTextEntity> */
final class TriggerRereadTextObject extends Object_
{
    public const string ENTITY_CLASS = TriggerRereadTextEntity::class;
    public const string OBJECT_COLLECTION_CLASS = TriggerRereadTextObjects::class;
}

/** @extends Objects<TriggerRereadTextObject> */
final class TriggerRereadTextObjects extends Objects
{
    public const string COLLECTION_KEY = TriggerRereadObjects::COLLECTION_KEY;
    public const string OBJECT_CLASS = TriggerRereadTextObject::class;
    public const string ENTITY_COLLECTION_CLASS = TriggerRereadTextEntities::class;

    use TriggerRereadCompositeAddressing;
}

final class TriggerRereadSingleTextEntity extends Entity
{
    public const string _table = TriggerRereadStockEntity::_table;
    public const string _primary = 'code';
    public const array _columns = ['code', 'quantity'];
    public const array _types = ['code' => PhpType::STRING->value, 'quantity' => PhpType::INTEGER->value];
    public const bool _journaled = true;

    public ?string $code = null;
    public ?int $quantity = null;
}

final class TriggerRereadSingleTextEntities extends EntityCollection
{
    public const string ENTITY_CLASS = TriggerRereadSingleTextEntity::class;
}

/** @extends Object_<TriggerRereadSingleTextEntity> */
final class TriggerRereadSingleTextObject extends Object_
{
    public const string ENTITY_CLASS = TriggerRereadSingleTextEntity::class;
    public const string OBJECT_COLLECTION_CLASS = TriggerRereadSingleTextObjects::class;
}

/** @extends Objects<TriggerRereadSingleTextObject> */
final class TriggerRereadSingleTextObjects extends Objects
{
    public const string COLLECTION_KEY = TriggerRereadObjects::COLLECTION_KEY;
    public const string OBJECT_CLASS = TriggerRereadSingleTextObject::class;
    public const string ENTITY_COLLECTION_CLASS = TriggerRereadSingleTextEntities::class;

    /** @return CustomTriggerRowAddress The exact text address used by this mount */
    protected function declareCustomTriggerRowAddress(): CustomTriggerRowAddress
    {
        return new CustomTriggerRowAddress(
            self::class,
            self::LAZY_STRATEGY_KEY,
            static fn(array $key, string $address): string => $address,
        );
    }

    /**
     * @param int|string|null $key Plain text primary key
     * @return ?TriggerRereadSingleTextObject Stored row, if present
     */
    protected function lazyLoadObject(int|string|null $key): ?TriggerRereadSingleTextObject
    {
        $entity = $key === null ? null : TriggerRereadSingleTextEntity::getById((string)$key);
        return $entity === null ? null : TriggerRereadSingleTextObject::fromEntity($entity);
    }
}

final class TriggerRereadIntEntity extends Entity
{
    public const string _table = TriggerRereadStockEntity::_table;
    public const string _primary = 'code';
    public const array _columns = TriggerRereadSingleTextEntity::_columns;
    public const array _types = ['code' => PhpType::INTEGER->value, 'quantity' => PhpType::INTEGER->value];
    public const bool _journaled = true;

    public ?int $code = null;
    public ?int $quantity = null;
}

final class TriggerRereadIntEntities extends EntityCollection
{
    public const string ENTITY_CLASS = TriggerRereadIntEntity::class;
}

/** @extends Object_<TriggerRereadIntEntity> */
class TriggerRereadIntObject extends Object_
{
    public const string ENTITY_CLASS = TriggerRereadIntEntity::class;
    public const string OBJECT_COLLECTION_CLASS = TriggerRereadIntObjects::class;
}

/** @extends Objects<TriggerRereadIntObject> */
final class TriggerRereadIntObjects extends Objects
{
    public const string COLLECTION_KEY = TriggerRereadObjects::COLLECTION_KEY;
    public const string OBJECT_CLASS = TriggerRereadIntObject::class;
    public const string ENTITY_COLLECTION_CLASS = TriggerRereadIntEntities::class;
}

final class TriggerRereadDeclaredIntObject extends TriggerRereadIntObject
{
    public const string OBJECT_COLLECTION_CLASS = TriggerRereadDeclaredIntObjects::class;
}

/** @extends Objects<TriggerRereadDeclaredIntObject> */
class TriggerRereadDeclaredIntObjects extends Objects
{
    public const string COLLECTION_KEY = TriggerRereadObjects::COLLECTION_KEY;
    public const string OBJECT_CLASS = TriggerRereadDeclaredIntObject::class;
    public const string ENTITY_COLLECTION_CLASS = TriggerRereadIntEntities::class;

    /** @return CustomTriggerRowAddress Confirms the integer address on the two fixture strategies */
    protected function declareCustomTriggerRowAddress(): CustomTriggerRowAddress
    {
        return new CustomTriggerRowAddress(
            self::class,
            $this->getLazyStrategy() === self::LAZY_STRATEGY_NONE ? self::LAZY_STRATEGY_NONE : self::LAZY_STRATEGY_KEY,
            static fn(array $key, string $address): ?string => count($key) === 1 && is_int($key[0]) ? $address : null,
        );
    }
}

final class TriggerRereadInheritedIntObjects extends TriggerRereadDeclaredIntObjects
{
}

final class TriggerRereadWrongReturnObjects extends TriggerRereadDeclaredIntObjects
{
    /** @return CustomTriggerRowAddress A declaration with two mistaken return branches */
    protected function declareCustomTriggerRowAddress(): CustomTriggerRowAddress
    {
        return new CustomTriggerRowAddress(
            self::class,
            self::LAZY_STRATEGY_KEY,
            static fn(array $key, string $address): array|int|string => match ($key[0]) {
                17 => ['wrong list address'],
                28 => $key[0],
                default => $address,
            },
        );
    }
}

final class TriggerRereadTypedAddressObjects extends TriggerRereadDeclaredIntObjects
{
    /** @return CustomTriggerRowAddress A typed calculation that can return address parts by mistake */
    protected function declareCustomTriggerRowAddress(): CustomTriggerRowAddress
    {
        return new CustomTriggerRowAddress(
            self::class,
            self::LAZY_STRATEGY_KEY,
            static fn(array $key, string $address): ?string => match ($key[0]) {
                17017 => [$address],
                28028 => null,
                default => $address,
            },
        );
    }
}

final class TriggerRereadPrefixedIntObject extends TriggerRereadIntObject
{
    public const string OBJECT_COLLECTION_CLASS = TriggerRereadPrefixedIntObjects::class;

    /** @return string Deliberately different address from the stock loader's integer index */
    public function getIdString(): string
    {
        return 'prefix:' . parent::getIdString();
    }
}

/** @extends Objects<TriggerRereadPrefixedIntObject> */
final class TriggerRereadPrefixedIntObjects extends Objects
{
    public const string COLLECTION_KEY = TriggerRereadObjects::COLLECTION_KEY;
    public const string OBJECT_CLASS = TriggerRereadPrefixedIntObject::class;
    public const string ENTITY_COLLECTION_CLASS = TriggerRereadIntEntities::class;
}
