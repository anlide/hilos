<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerDeliveryKey;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumns;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Entity\Item\User;
use Hilos\Database\PhpType;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use Hilos\Hilos;
use Hilos\Testing\IntegrationTest;

require_once __DIR__ . '/ChangeLogSectionPagesIntegrationTest.php';

abstract class ChangeLogReceiptTouchesEnvironment extends ChangeLogSectionPagesEnvironment
{
    protected const int NOVEMBER_START = 1793491200000;
    protected const array VARIANTS = [
        ReceiptDecimalKey::_table => ['DECIMAL(20,14)', '1.00000000000001', 'id'],
        ReceiptFloatKey::_table => ['FLOAT', '1.25', 'id'],
        ReceiptDoubleKey::_table => ['DOUBLE', '2.5', 'id'],
        ReceiptBinaryKey::_table => ['BINARY(2)', 'AB', 'id'],
        ReceiptVarbinaryKey::_table => ['VARBINARY(8)', 'AB', 'id'],
        ReceiptBlobKey::_table => ['BLOB', 'AB', 'id(8)'],
        ReceiptBitKey::_table => ['BIT(8)', 49, 'id'],
        ReceiptYearKey::_table => ['YEAR', 2026, 'id'],
        ReceiptPaddedKey::_table => ['INT(5) ZEROFILL', 42, 'id'],
        ReceiptJsonTextKey::_table => ['VARCHAR(16) CHECK (JSON_VALID(id))', '"stored code"', 'id'],
    ];

    protected const array TEXT_VARIANTS = [
        ReceiptCharKey::class => ['CHAR(12)', 'plain-length', null],
        ReceiptJsonCharKey::class => ['CHAR(12) CHECK (JSON_VALID(id))', '"stored"', null],
        ReceiptRenamedJsonKey::class => ['VARCHAR(20) CHECK (JSON_VALID(id))', '"retained quote"', null],
        ReceiptComparedJsonKey::class => ['VARCHAR(20) CHECK ((JSON_VALID(id)) = 1)', '"stored"', null],
        ReceiptTableJsonKey::class => ['VARCHAR(20)', '"stored"', 'CONSTRAINT id CHECK (JSON_VALID(id))'],
        ReceiptEmptyEnumKey::class => ["ENUM('', 'active')", 1, null],
        ReceiptDuplicateEnumKey::class => ["ENUM('active', 'ACTIVE') COLLATE utf8mb4_general_ci", 2, null],
        ReceiptEnumKey::class => ["ENUM('ready, now', 'l''été')", 1, null],
        ReceiptEmptySetKey::class => ["SET('', 'active')", 3, null],
        ReceiptNarrowJournalKey::class => ['VARCHAR(16)', 'код', null],
        ReceiptSetKey::class => ["SET('queued', 'active')", 3, null],
    ];

    private const int DECEMBER_START = 1796083200000;
    protected const int LONG_LABEL_WIDTH = 300;

    protected CustomTriggerWriteColumns $catalog;
    /** @var list<CustomTriggerDeliveryKey|string> CHAR key verdicts without service evidence and with mixed service modes */
    protected array $charKeys;

    /** Give the journal rows on either side of the month boundary separate physical partitions. */
    protected function prepareIntegrationEnvironment(): void
    {
        parent::prepareIntegrationEnvironment();
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sqlRun("ALTER TABLE {$journal}.`hilos_change_log` REORGANIZE PARTITION `p_future` INTO ("
            . 'PARTITION `p202610` VALUES LESS THAN (' . self::NOVEMBER_START . '), '
            . 'PARTITION `p202611` VALUES LESS THAN (' . self::DECEMBER_START . '), '
            . 'PARTITION `p_future` VALUES LESS THAN (MAXVALUE))');
        Hilos::$db = new ChangeLogReceiptTouchesDb();
        Hilos::$db->configure();

        $target = ChangeLogReceiptTouchesEntity::_table;
        Database::sqlRun("CREATE TABLE `{$target}` (number BIGINT UNSIGNED NOT NULL, code VARCHAR(10) NOT NULL, PRIMARY KEY (number, code)) "
            . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
        foreach (self::VARIANTS as $table => [$type, $value, $index]) {
            Database::sqlRun("CREATE TABLE `{$table}` (id {$type}, PRIMARY KEY ({$index})) "
                . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
            Database::sqlRun("INSERT INTO `{$table}` VALUES (?)", [$value]);
        }

        $this->prepareTextVariants();
        $longTable = ReceiptLongEnumKey::_table;
        $prefix = str_repeat('é', self::LONG_LABEL_WIDTH);
        Database::sqlRun("CREATE TABLE `{$longTable}` (id ENUM('{$prefix}a','{$prefix}b') PRIMARY KEY, quantity INT NOT NULL) "
            . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
        $schemas = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $types = JournalTriggerColumnTypes::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $textTables = array_map(static fn(string $entity): string => $entity::_table, array_keys(self::TEXT_VARIANTS));
        foreach ([$target, $longTable, ...$textTables] as $table) {
            $this->installServices($schemas[$table], $types, $table !== ReceiptNarrowJournalKey::_table ? null : false);
        }

        $this->prepareCharKey($schemas[ReceiptCharKey::_table], $types);
        $installed = $this->triggerCatalog();
        $keys = [];
        foreach ([$target, User::_table, $longTable, ...array_keys(self::VARIANTS), ...$textTables] as $table) {
            $keys[$table] = $types->deliveryKey($schemas[$table], $installed);
        }
        $this->catalog = new CustomTriggerWriteColumns([], $keys);
    }

    /** Creates the physical domains and installs the narrow service under its own schema default. */
    private function prepareTextVariants(): void
    {
        $mode = Database::sql('SELECT @@SESSION.sql_mode AS mode')->row()['mode'];
        $collation = Database::sql('SELECT @@collation_database AS name')->row()['name'];
        $database = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX)->database;
        $database = ChangeLogDatabase::identifier($database);
        try {
            Database::sqlRun("SET SESSION sql_mode = ''");
            foreach (self::TEXT_VARIANTS as $entity => [$type, , $constraint]) {
                $table = $entity::_table;
                $check = $constraint === null ? '' : ", {$constraint}";
                Database::sqlRun("CREATE TABLE `{$table}` (id {$type}, quantity INT NOT NULL, PRIMARY KEY (id){$check}) "
                    . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX);
                if ($entity === ReceiptRenamedJsonKey::class) {
                    Database::sqlRun("ALTER TABLE `{$table}` RENAME COLUMN id TO code");
                }
            }
            $schema = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX)[ReceiptNarrowJournalKey::_table];
            $types = JournalTriggerColumnTypes::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
            Database::sqlRun("ALTER DATABASE {$database} COLLATE latin1_swedish_ci");
            $this->installServices($schema, $types, true);
        } finally {
            Database::sqlRun("ALTER DATABASE {$database} COLLATE {$collation}");
            Database::sqlRun('SET SESSION sql_mode = ?', [$mode]);
        }
    }

    /**
     * @param LiveTableSchema $schema Target with its exact physical PK
     * @param JournalTriggerColumnTypes $types Live column bounds for that target
     * @param ?bool $onlyUpdate Whether to install only UPDATE, only the other events, or all services
     */
    private function installServices(LiveTableSchema $schema, JournalTriggerColumnTypes $types, ?bool $onlyUpdate = null): void
    {
        $placements = [];
        foreach ($schema->columns as $column => $_nullable) {
            $placements[$column] = new JournalColumnPlacement(
                in_array($column, $schema->primaryKey, true) ? JournalColumnMode::RECORD_KEY : JournalColumnMode::VALUE,
            );
        }
        foreach (JournalTriggerRenderer::render($schema, $placements, $types, 1) as $service) {
            if ($onlyUpdate === null || str_ends_with($service->name, '_after_update') === $onlyUpdate) {
                Database::sqlRun($service->sql(ChangeLogDatabase::configuredName()));
            }
        }
    }

    /**
     * Install the real UPDATE service in a different padding mode from INSERT and DELETE.
     *
     * @param LiveTableSchema $schema CHAR target table
     * @param JournalTriggerColumnTypes $types Live column definitions
     */
    private function prepareCharKey(LiveTableSchema $schema, JournalTriggerColumnTypes $types): void
    {
        $table = $schema->table;
        $mode = Database::sql('SELECT @@SESSION.sql_mode AS mode')->row()['mode'];
        $this->charKeys = [$types->deliveryKey($schema)];
        Database::sqlRun("DROP TRIGGER hilos_cl_{$table}_after_update");
        try {
            Database::sqlRun("SET SESSION sql_mode = 'PAD_CHAR_TO_FULL_LENGTH'");
            $this->installServices($schema, $types, true);
        } finally {
            Database::sqlRun('SET SESSION sql_mode = ?', [$mode]);
        }
        $this->charKeys[] = $types->deliveryKey($schema, $this->triggerCatalog());
    }

    /** @return array<string, array<string, mixed>> Installed service triggers and their actual SQL metadata */
    private function triggerCatalog(): array
    {
        return array_column(Database::sql(
            'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, SQL_MODE, DATABASE_COLLATION'
            . ' FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()',
        )->rows(), null, 'TRIGGER_NAME');
    }

    protected function releaseIntegrationEnvironment(): void
    {
        try {
            foreach ([ChangeLogReceiptTouchesEntity::_table, ReceiptLongEnumKey::_table, ...array_keys(self::VARIANTS),
                ...array_map(static fn(string $entity): string => $entity::_table, array_keys(self::TEXT_VARIANTS))] as $table) {
                Database::sqlRun("DROP TABLE IF EXISTS `{$table}`");
            }
        } finally {
            parent::releaseIntegrationEnvironment();
        }
    }
}

#[IntegrationTest]
final class ChangeLogReceiptTouchesIntegrationTest extends ChangeLogReceiptTouchesEnvironment
{
    private const int RECEIPT = 41;
    private const int OTHER_RECEIPT = 42;
    private const int EMPTY_RECEIPT = 43;
    private const int TARGET_ID = 1;
    private const int OTHER_TABLE_ID = 2;

    /** Put journal rows for two tables and leave a receipt with no entries. */
    protected function setUpInTransaction(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sqlRun("INSERT INTO {$journal}.`hilos_change_log_table` (`id`, `name`) VALUES (?, ?), (?, ?)",
            [self::TARGET_ID, ChangeLogReceiptTouchesEntity::_table, self::OTHER_TABLE_ID, User::_table]);
        Database::sqlRun("INSERT INTO {$journal}.`hilos_change_log_receipt` (`id`, `created_at`, `channel`, `action`)"
            . " VALUES (?, ?, 'web', 'journal.fixture'), (?, ?, 'web', 'journal.fixture'), (?, ?, 'web', 'journal.fixture')",
            [self::RECEIPT, self::NOVEMBER_START - 1, self::OTHER_RECEIPT, self::NOVEMBER_START, self::EMPTY_RECEIPT, self::NOVEMBER_START]);
        foreach ([
            [self::NOVEMBER_START - 1, self::RECEIPT, self::TARGET_ID, '[7,"0042"]', 'create'],
            [self::NOVEMBER_START, self::RECEIPT, self::TARGET_ID, '[7,"0042"]', 'update'],
            [self::NOVEMBER_START, self::RECEIPT, self::TARGET_ID, '[7,"0042"]', 'delete'],
            [self::NOVEMBER_START, self::RECEIPT, self::TARGET_ID, '[18446744073709551615,"0017"]', 'create'],
            [self::NOVEMBER_START, self::RECEIPT, self::TARGET_ID, '[7]', 'update'],
            [self::NOVEMBER_START, self::RECEIPT, self::TARGET_ID, '[7,null]', 'update'],
            [self::NOVEMBER_START, self::RECEIPT, self::TARGET_ID, '[redacted]', 'update'],
            [self::NOVEMBER_START, self::RECEIPT, self::OTHER_TABLE_ID, '[0]', 'update'],
            [self::NOVEMBER_START, self::OTHER_RECEIPT, self::TARGET_ID, '[9,"9999"]', 'update'],
        ] as $row) {
            Database::sqlRun("INSERT INTO {$journal}.`hilos_change_log`"
                . ' (`created_at`, `receipt_id`, `table_id`, `record_key`, `mutation_type`) VALUES (?, ?, ?, ?, ?)', $row);
        }
    }

    public function testReceiptTouchesKeepsCompositeKeysAndMutationsAcrossPartitions(): void
    {
        $target = ChangeLogReceiptTouchesEntity::_table;
        self::assertSame([
            'hasTargetEntries' => true,
            'rowsByTable' => [
                $target => [
                    ['record_key' => [7, '0042'], 'mutation_type' => 'create'],
                    ['record_key' => [7, '0042'], 'mutation_type' => 'update'],
                    ['record_key' => [7, '0042'], 'mutation_type' => 'delete'],
                ],
            ],
        ], Hilos::$db->changeLogEntries->receiptTouches(self::RECEIPT, [$target], $this->catalog));
        self::assertSame([
            'hasTargetEntries' => true,
            'rowsByTable' => [User::_table => [['record_key' => [0], 'mutation_type' => 'update']]],
        ], Hilos::$db->changeLogEntries->receiptTouches(self::RECEIPT, [User::_table], $this->catalog));
        $empty = ['hasTargetEntries' => false, 'rowsByTable' => []];
        self::assertSame($empty, Hilos::$db->changeLogEntries->receiptTouches(self::RECEIPT, [], $this->catalog));
        self::assertSame($empty, Hilos::$db->changeLogEntries->receiptTouches(self::EMPTY_RECEIPT, [$target], $this->catalog));
        self::assertSame($empty, Hilos::$db->changeLogEntries->receiptTouches(self::OTHER_RECEIPT, [User::_table], $this->catalog));
    }

    /** MariaDB serializes the physical values as it does in the service trigger. */
    public function testUnsupportedPhysicalKeysAreLoggedAndTheReceiptContinues(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $tableId = self::OTHER_TABLE_ID;
        foreach (array_keys(self::VARIANTS) as $table) {
            Database::sqlRun("INSERT INTO {$journal}.`hilos_change_log_table` (`id`, `name`) VALUES (?, ?)", [++$tableId, $table]);
            Database::sqlRun("INSERT INTO {$journal}.`hilos_change_log`"
                . ' (`created_at`, `receipt_id`, `table_id`, `record_key`, `mutation_type`)'
                . " SELECT ?, ?, ?, JSON_ARRAY(id), 'update' FROM `{$table}`",
                [self::NOVEMBER_START - 1, self::RECEIPT, $tableId]);
        }

        ob_start();
        try {
            $touches = Hilos::$db->changeLogEntries->receiptTouches(
                self::RECEIPT,
                [...array_keys(self::VARIANTS), User::_table],
                $this->catalog,
            );
            $unsupported = Hilos::$db->changeLogEntries->receiptTouches(self::RECEIPT, [ReceiptDecimalKey::_table], $this->catalog);
        } finally {
            $log = ob_get_clean();
        }
        self::assertSame([
            'hasTargetEntries' => true,
            'rowsByTable' => [User::_table => [['record_key' => [0], 'mutation_type' => 'update']]],
        ], $touches);
        self::assertSame(['hasTargetEntries' => true, 'rowsByTable' => []], $unsupported);
        foreach (array_keys(self::VARIANTS) as $table) {
            self::assertStringContainsString($table, $log);
        }
        self::assertStringContainsString('unsupported SQL type or modifier', $log);
        self::assertStringContainsString('does not confirm plain text without JSON semantics', $log);
        self::assertStringNotContainsString('stored code', $log);
        self::assertStringNotContainsString('1.00000000000001', $log);
    }

    public function testInstalledServicesDeliverOnlyExactTextKeys(): void
    {
        Database::setJournalReceiptId(self::RECEIPT);
        try {
            $charTable = ReceiptCharKey::_table;
            Database::sqlRun("INSERT INTO `{$charTable}` VALUES ('short', 1)");
            Database::sqlRun("UPDATE `{$charTable}` SET quantity = 2 WHERE id = 'short'");
            Database::sqlRun("DELETE FROM `{$charTable}` WHERE id = 'short'");
            foreach (self::TEXT_VARIANTS as $entity => [, $key]) {
                $table = $entity::_table;
                Database::sqlRun("INSERT INTO `{$table}` VALUES (?, 1)", [$key]);
                Database::sqlRun("UPDATE `{$table}` SET quantity = 2");
                Database::sqlRun("DELETE FROM `{$table}`");
            }
        } finally {
            Database::setJournalReceiptId(null);
        }

        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $stored = Database::sql(
            "SELECT t.name, l.record_key FROM {$journal}.hilos_change_log l"
            . " JOIN {$journal}.hilos_change_log_table t ON t.id = l.table_id"
            . " WHERE l.receipt_id = ? AND l.mutation_type = 'update'",
            [self::RECEIPT],
        )->rows();
        $textByTable = array_column($stored, 'record_key', 'name');
        self::assertContains(['short       '], array_map(
            static fn(array $row): mixed => json_decode($row['record_key']),
            array_filter($stored, static fn(array $row): bool => $row['name'] === ReceiptCharKey::_table),
        ));
        self::assertSame(['stored'], json_decode($textByTable[ReceiptJsonCharKey::_table]));
        self::assertSame(['retained quote'], json_decode($textByTable[ReceiptRenamedJsonKey::_table]));
        $renamedCheck = Database::sql(
            "SELECT CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS"
            . " WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND LEVEL = 'Column'",
            [ReceiptRenamedJsonKey::_table],
        )->row();
        self::assertSame('id', $renamedCheck['CONSTRAINT_NAME']);
        self::assertStringContainsString('code', $renamedCheck['CHECK_CLAUSE']);
        self::assertSame(['"stored"'], json_decode($textByTable[ReceiptComparedJsonKey::_table]));
        self::assertSame(['active'], json_decode($textByTable[ReceiptEmptySetKey::_table]));
        self::assertSame([''], json_decode($textByTable[ReceiptEmptyEnumKey::_table]));
        self::assertSame(['???'], json_decode($textByTable[ReceiptNarrowJournalKey::_table]));

        $tables = array_map(static fn(string $entity): string => $entity::_table, array_keys(self::TEXT_VARIANTS));
        ob_start();
        try {
            $projection = Hilos::$db->changeLogEntries->receiptTouches(self::RECEIPT, [...$tables, User::_table], $this->catalog);
        } finally {
            $log = ob_get_clean();
        }

        self::assertTrue($projection['hasTargetEntries']);
        $touches = $projection['rowsByTable'];
        foreach ([
            ReceiptCharKey::_table => 'plain-length',
            ReceiptComparedJsonKey::_table => '"stored"',
            ReceiptTableJsonKey::_table => '"stored"',
            ReceiptEnumKey::_table => 'ready, now',
            ReceiptSetKey::_table => 'queued,active',
        ] as $table => $key) {
            self::assertSame([
                ['record_key' => [$key], 'mutation_type' => 'create'],
                ['record_key' => [$key], 'mutation_type' => 'update'],
                ['record_key' => [$key], 'mutation_type' => 'delete'],
            ], $touches[$table]);
        }
        self::assertCount(6, $touches);
        self::assertSame([['record_key' => [0], 'mutation_type' => 'update']], $touches[User::_table]);
        self::assertStringContainsString('does not confirm plain text without JSON semantics', $log);
        self::assertStringContainsString('ambiguous or unconfirmed enum text domain', $log);
        self::assertStringContainsString('ambiguous or unconfirmed set text domain', $log);
        self::assertStringContainsString('unconfirmed journal character set conversion', $log);
        self::assertStringContainsString('CHAR key component depends on its padding mode', $log);
        self::assertArrayNotHasKey(ReceiptRenamedJsonKey::_table, $touches);
        self::assertStringNotContainsString('stored', $log);
        self::assertStringNotContainsString('short', $log);
        self::assertStringNotContainsString('retained quote', $log);
    }

    public function testLongEnumLabelsRemainDistinctInTheReceipt(): void
    {
        $table = ReceiptLongEnumKey::_table;
        Database::setJournalReceiptId(self::RECEIPT);
        try {
            Database::sqlRun("INSERT INTO `{$table}` VALUES (1, 1), (2, 1)");
            Database::sqlRun("UPDATE `{$table}` SET quantity = 2");
            Database::sqlRun("DELETE FROM `{$table}`");
        } finally {
            Database::setJournalReceiptId(null);
        }

        $touches = Hilos::$db->changeLogEntries->receiptTouches(self::RECEIPT, [$table], $this->catalog);
        self::assertTrue($touches['hasTargetEntries']);
        $prefix = str_repeat('é', self::LONG_LABEL_WIDTH);
        self::assertSame([
            ['record_key' => [$prefix . 'a'], 'mutation_type' => 'create'],
            ['record_key' => [$prefix . 'b'], 'mutation_type' => 'create'],
            ['record_key' => [$prefix . 'a'], 'mutation_type' => 'update'],
            ['record_key' => [$prefix . 'b'], 'mutation_type' => 'update'],
            ['record_key' => [$prefix . 'a'], 'mutation_type' => 'delete'],
            ['record_key' => [$prefix . 'b'], 'mutation_type' => 'delete'],
        ], $touches['rowsByTable'][$table] ?? []);
    }

    public function testCharNeedsAllServicesEvenWhenTheirPaddingModesDiffer(): void
    {
        [$unconfirmed, $mixedModes] = $this->charKeys;
        self::assertStringContainsString('unconfirmed journal character set conversion', $unconfirmed);
        self::assertInstanceOf(CustomTriggerDeliveryKey::class, $mixedModes);
        self::assertSame(['id' => PhpType::STRING], $mixedModes->columns);
        self::assertSame(['id' => 12], $mixedModes->charWidths);
    }

    /** A person id recorded as text is refused by the same type rule the row owner uses. */
    public function testPersonIdRecordedAsTextIsLeftOutOfTheReceipt(): void
    {
        $catalog = new CustomTriggerWriteColumns([], [
            User::_table => new CustomTriggerDeliveryKey([User::id => PhpType::STRING]),
        ]);
        ob_start();
        try {
            $touches = Hilos::$db->changeLogEntries->receiptTouches(self::RECEIPT, [User::_table], $catalog);
        } finally {
            $log = ob_get_clean();
        }

        self::assertSame(['hasTargetEntries' => true, 'rowsByTable' => []], $touches);
        self::assertStringContainsString('Custom trigger journal row skipped.', $log);
        self::assertStringContainsString(
            'key column id is mapped to an Entity type other than its physical type',
            $log,
        );
    }
}

final class ChangeLogReceiptTouchesDb extends HilosDbContext
{
    /** @return array<string, class-string<Entity>> Mounted declarations including the synthetic journal target */
    public function getMountedEntities(): array
    {
        return [
            ...parent::getMountedEntities(),
            'receiptTouchesTarget' => ChangeLogReceiptTouchesEntity::class,
            ReceiptDecimalKey::_table => ReceiptDecimalKey::class,
            ReceiptFloatKey::_table => ReceiptFloatKey::class,
            ReceiptDoubleKey::_table => ReceiptDoubleKey::class,
            ReceiptBinaryKey::_table => ReceiptBinaryKey::class,
            ReceiptVarbinaryKey::_table => ReceiptVarbinaryKey::class,
            ReceiptBlobKey::_table => ReceiptBlobKey::class,
            ReceiptBitKey::_table => ReceiptBitKey::class,
            ReceiptYearKey::_table => ReceiptYearKey::class,
            ReceiptPaddedKey::_table => ReceiptPaddedKey::class,
            ReceiptJsonTextKey::_table => ReceiptJsonTextKey::class,
            ReceiptCharKey::_table => ReceiptCharKey::class,
            ReceiptJsonCharKey::_table => ReceiptJsonCharKey::class,
            ReceiptRenamedJsonKey::_table => ReceiptRenamedJsonKey::class,
            ReceiptLongEnumKey::_table => ReceiptLongEnumKey::class,
            ReceiptComparedJsonKey::_table => ReceiptComparedJsonKey::class,
            ReceiptTableJsonKey::_table => ReceiptTableJsonKey::class,
            ReceiptEmptyEnumKey::_table => ReceiptEmptyEnumKey::class,
            ReceiptDuplicateEnumKey::_table => ReceiptDuplicateEnumKey::class,
            ReceiptEnumKey::_table => ReceiptEnumKey::class,
            ReceiptEmptySetKey::_table => ReceiptEmptySetKey::class,
            ReceiptSetKey::_table => ReceiptSetKey::class,
            ReceiptNarrowJournalKey::_table => ReceiptNarrowJournalKey::class,
        ];
    }

    /** @return list<string> Framework reads and the journal projection exercised by the case */
    protected function processWideReadCollections(): array
    {
        return [...parent::processWideReadCollections(), self::changeLogEntries];
    }
}

final class ChangeLogReceiptTouchesEntity extends Entity
{
    public const string _table = 'receipt_touches_target';
    public const array _primary = ['number', 'code'];
    public const bool _journaled = true;
    public const array _types = ['number' => PhpType::INTEGER->value, 'code' => PhpType::STRING->value];
}

abstract class ReceiptVariantKey extends Entity
{
    public const string _primary = 'id';
    public const bool _journaled = true;
}

final class ReceiptDecimalKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_decimal_key';
}

final class ReceiptFloatKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_float_key';
}

final class ReceiptDoubleKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_double_key';
}

final class ReceiptBinaryKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_binary_key';
}

final class ReceiptVarbinaryKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_varbinary_key';
}

final class ReceiptBlobKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_blob_key';
}

final class ReceiptBitKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_bit_key';
}

final class ReceiptYearKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_year_key';
}

final class ReceiptPaddedKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_padded_key';
}

final class ReceiptJsonTextKey extends ReceiptVariantKey
{
    public const string _table = 'receipt_json_text_key';
    public const array _types = ['id' => PhpType::STRING->value];
}

abstract class ReceiptTextKey extends ReceiptVariantKey
{
    public const array _types = ['id' => PhpType::STRING->value];
}

final class ReceiptCharKey extends ReceiptTextKey
{
    public const string _table = 'receipt_char_key';
}

final class ReceiptJsonCharKey extends ReceiptTextKey
{
    public const string _table = 'receipt_json_char_key';
}

final class ReceiptRenamedJsonKey extends ReceiptTextKey
{
    public const string _table = 'receipt_renamed_json_key';
    public const string _primary = 'code';
    public const array _types = ['code' => PhpType::STRING->value];
}

final class ReceiptLongEnumKey extends ReceiptTextKey
{
    public const string _table = 'receipt_long_enum_key';
}

final class ReceiptComparedJsonKey extends ReceiptTextKey
{
    public const string _table = 'receipt_compared_json_key';
}

final class ReceiptTableJsonKey extends ReceiptTextKey
{
    public const string _table = 'receipt_table_json_key';
}

final class ReceiptEmptyEnumKey extends ReceiptTextKey
{
    public const string _table = 'receipt_empty_enum_key';
}

final class ReceiptDuplicateEnumKey extends ReceiptTextKey
{
    public const string _table = 'receipt_duplicate_enum_key';
}

final class ReceiptEnumKey extends ReceiptTextKey
{
    public const string _table = 'receipt_enum_key';
}

final class ReceiptEmptySetKey extends ReceiptTextKey
{
    public const string _table = 'receipt_empty_set_key';
}

final class ReceiptSetKey extends ReceiptTextKey
{
    public const string _table = 'receipt_set_key';
}

final class ReceiptNarrowJournalKey extends ReceiptTextKey
{
    public const string _table = 'receipt_narrow_journal_key';
}
