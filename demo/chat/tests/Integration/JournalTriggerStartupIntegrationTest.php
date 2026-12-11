<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Closure;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\TriggerFixtureState;
use Error;
use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Backup\Anonymization\LiveTableSchema;
use Hilos\Constants\ExitCode;
use Hilos\Constants\SignalConstants;
use Hilos\Core\CLI\Commands\MigrationUpCommand;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\AccountMergeFenceSnapshot;
use Hilos\Database\AccountMergeRowWrite;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerFiles;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumns;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\ChangeLog\JournalTriggerFile;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerGenerator;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Exception\TriggerOwnedColumnException;
use Hilos\Database\Migration;
use Hilos\Database\MigrationClaim;
use Hilos\Database\MigrationClaimHolder;
use Hilos\Database\MigrationHistory;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\PhpType;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use Hilos\Hilos as HilosFacade;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\TriggerCatalog;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Throwable;

/** Exercises complete preflight and reconciliation against the live MariaDB catalog. */
final class JournalTriggerStartupIntegrationTest extends IntegrationTestCase
{
    private const string PROBE_TABLE = 'hilos_trigger_startup_probe';
    private const string WRITE_TARGET = 'hilos_trigger_startup_target';
    private const string NESTED_TARGET = JournalStartupNestedTargetEntity::_table;
    private const string PROBE_OWNER = 'journal-startup-probe';

    private const array JOURNAL_CLEANUP_ORDER = [
        'hilos_change_log_value', 'hilos_change_log_change', 'hilos_change_log',
        'hilos_change_log_receipt', 'hilos_change_log_field', 'hilos_change_log_table',
    ];

    private string $path = '';

    private bool $directoryCreated = false;

    private ?DbContext $originalContext;

    private ?SignalRouter $originalRouter;

    private ?int $fixtureMigration = null;

    private ?ChatDatabasePair $pair = null;

    private ?TriggerFixtureState $triggerFixture = null;

    /** @var array<string, int> Journal row ids before the case */
    private array $journalBaseline = [];

    /** @var list<JournalTriggerFile> */
    private array $plan;

    /** @var list<array<string, mixed>>|null Original catalog once this fixture starts changing triggers */
    private ?array $original = null;

    /** @var array<string, string> Acquired probe objects paired with their drop statements */
    private array $probeDrops = [];

    /** @var ?array<string, mixed> Session state before the test's DDL or reconnect */
    private ?array $originalSession = null;

    private ?MigrationHistory $originalHistory = null;

    private bool $historyRenamed = false;

    private ?DatabaseConnectionConfig $preparedStatementEndpoint = null;

    private ?int $originalPreparedStatementLimit = null;

    /** Prepares isolated source files and remembers the database's original trigger set. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->pair = new ChatDatabasePair();
        $this->pair->open($this->rootPassword());
        $this->pair->migrateProject();
        $this->originalContext = HilosFacade::$db;
        $this->originalRouter = HilosFacade::$sr;
        $this->triggerFixture = new TriggerFixtureState();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        $this->path = sys_get_temp_dir() . '/hilos-trigger-startup-' . bin2hex(random_bytes(6));
        $this->directoryCreated = mkdir($this->path);
        JournalTriggerFiles::setPath($this->path);
        $this->plan = JournalTriggerGenerator::plan();
        JournalTriggerFiles::write($this->plan);
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        foreach (self::JOURNAL_CLEANUP_ORDER as $table) {
            Database::sql('SELECT COALESCE(MAX(`id`), 0) AS `id` FROM ' . $database . '.`' . $table . '`');
            $this->journalBaseline[$table] = (int)Database::field('id');
        }
        $this->originalHistory = Migration::readHistory(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $this->originalSession = $this->sessionState();
        $this->original = TriggerCatalog::read();
        self::dropTriggers();
    }

    /** Restores the original catalog so another integration class sees the same stand. */
    protected function tearDown(): void
    {
        FixtureCleanup::run(
            $this->restorePreparedStatementLimit(...),
            $this->restorePreparedStatementLimit(...),
            static function (): void {
                $owed = Database::handlerEnd();
                if ($owed !== []) {
                    throw $owed[0];
                }
            },
            fn () => TriggerFixtureState::removeJournalRows($this->journalBaseline),
            static fn () => TruthSourceRegistry::unregisterAgent(self::PROBE_OWNER),
            function (): void {
                if ($this->triggerFixture !== null) {
                    HilosFacade::$sr = $this->originalRouter;
                    HilosFacade::$db = $this->originalContext;
                }
            },
            fn () => $this->triggerFixture?->restoreAfter($this->original === null
                ? null
                : function (): void {
                    $drops = [];
                    foreach (array_reverse(array_keys($this->probeDrops)) as $name) {
                        $drops[] = fn () => $this->dropProbe($name);
                    }
                    FixtureCleanup::run(
                        ...[
                            ...$drops,
                            $this->restoreHistoryTable(...),
                            function (): void {
                                if ($this->fixtureMigration !== null) {
                                    Database::sql('DELETE FROM `migration` WHERE `index` = ?', [$this->fixtureMigration],
                                        index: DatabaseConnectionDefaults::PRIMARY_INDEX);
                                }
                                $this->assertEquals($this->originalHistory, Migration::readHistory(DatabaseConnectionDefaults::PRIMARY_INDEX));
                            },
                            $this->restoreSession(...),
                            fn () => TriggerCatalog::replace($this->original),
                            fn () => $this->assertNull($this->originalPreparedStatementLimit),
                        ],
                    );
                }),
            function (): void {
                if ($this->directoryCreated) {
                    FixtureCleanup::removeTree($this->path);
                }
            },
            fn () => $this->pair?->close($this->originalPreparedStatementLimit === null),
            fn () => $this->pair?->close($this->originalPreparedStatementLimit === null),
            fn () => parent::tearDown(),
        );
    }

    /** @return array<string, mixed> Physical settings and stamp that the startup cases can modify */
    private function sessionState(): array
    {
        return Database::sql('SELECT @@SESSION.sql_mode AS mode, @@SESSION.character_set_client AS charset,'
            . ' @@SESSION.lock_wait_timeout AS lock_timeout, @hilos_receipt AS receipt',
            tryReconnect: false, index: DatabaseConnectionDefaults::PRIMARY_INDEX)->row();
    }

    /** Restores and checks the incoming settings in the same physical session. */
    private function restoreSession(): void
    {
        if ($this->originalSession !== null && $this->sessionState() !== $this->originalSession) {
            Database::sql('SET SESSION sql_mode = ?, character_set_client = ?, lock_wait_timeout = ?, @hilos_receipt = ?',
                array_values($this->originalSession), tryReconnect: false, index: DatabaseConnectionDefaults::PRIMARY_INDEX);
            $this->assertSame($this->originalSession, $this->sessionState());
        }
    }

    /** Returns the migration ledger even if the body failed before its local release. */
    private function restoreHistoryTable(): void
    {
        if ($this->historyRenamed) {
            FixtureCleanup::run(
                static fn () => Database::sql('DROP TABLE IF EXISTS `migration`', index: DatabaseConnectionDefaults::PRIMARY_INDEX),
                function (): void {
                    Database::sql('RENAME TABLE `migration_startup_baseline` TO `migration`', index: DatabaseConnectionDefaults::PRIMARY_INDEX);
                    $this->historyRenamed = false;
                },
            );
        }
    }

    /**
     * @param string $name Acquired probe name
     * @param string $create SQL to acquire the object
     * @param string $drop Matching SQL when the probe is no longer needed
     */
    private function createProbeObject(string $name, string $create, string $drop): void
    {
        Database::sql($create, index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        $this->probeDrops[$name] = $drop;
    }

    /** @param string $name Probe object to release */
    private function dropProbe(string $name): void
    {
        Database::sql($this->probeDrops[$name], index: DatabaseConnectionDefaults::PRIMARY_INDEX);
        unset($this->probeDrops[$name]);
    }

    public function testInstallsProjectFilesAndRepeatsWithoutAnyTriggerDdl(): void
    {
        // Keep the committed files, including their older headers, under the actual preflight.
        foreach (glob(dirname(__DIR__, 2) . '/backend/Database/Migration/Triggers/*.sql') ?: [] as $file) {
            copy($file, $this->path . '/' . basename($file));
        }
        JournalTriggerInstaller::apply();
        $this->assertCount(24, $this->plan);
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts(), 'A repeated start must execute no trigger DDL');
        $update = 'UPDATE `bot` SET `message_count` = `message_count` + 1 WHERE `id` = NEW.`author_bot_id`;';
        $scopedUpdate = self::expectedScopedUpdate($update, 'chat_bot_message_count', 'bot', 'message_count');
        $resetUpdate = 'UPDATE `bot` SET `message_count` = 0 WHERE `message_count` <> 0;';
        $scopedResetUpdate = self::expectedScopedUpdate($resetUpdate, 'chat_bot_message_count_reset', 'bot', 'message_count');
        $this->assertCanonical([
            'chat_bot_message_count' => [
                'table' => 'event_message',
                'timing' => 'AFTER',
                'body' => "BEGIN\n    {$scopedUpdate}\nEND",
            ],
            'chat_bot_message_count_reset' => [
                'table' => 'event',
                'timing' => 'AFTER',
                'body' => "BEGIN\n    IF NEW.`type` = 'chat_cleared' THEN\n        {$scopedResetUpdate}\n    END IF;\nEND",
            ],
        ]);
    }

    /** Installs both custom timings beside the service triggers and preserves the file body byte for byte. */
    public function testInstallsCustomTriggersAndRepeatsWithoutDdl(): void
    {
        $beforeBody = <<<'SQL'
            BEGIN
                -- This comment and the spacing are part of the installed body.
                /* /*! and ? are part of this ordinary comment. */
                DO   '/*! /*M! ?';
            END
            SQL;
        $afterBody = "BEGIN\n    DO 1;\nEND";
        $this->writeCustomTrigger('custom_before_setting_insert', 'BEFORE', $beforeBody);
        $this->writeCustomTrigger('custom_after_setting_insert', 'AFTER', $afterBody);

        JournalTriggerInstaller::apply();
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();

        $this->assertSame($before, self::ddlCounts(), 'A repeated start must execute no trigger DDL');
        $this->assertCanonical([
            'custom_before_setting_insert' => ['timing' => 'BEFORE', 'body' => $beforeBody],
            'custom_after_setting_insert' => ['timing' => 'AFTER', 'body' => $afterBody],
        ]);
    }

    /** Installs a qualified direct write and matching declarations for all three operation sets. */
    public function testInstallsExactCustomTriggerDeclarationsAndRepeatsWithoutDdl(): void
    {
        $schema = Database::sql('SELECT DATABASE() AS schema_name')->field('schema_name');
        $body = <<<SQL
            BEGIN
                SET NEW.value = 'Fixture setting';
                UPDATE `{$schema}`.`bot` SET name = NEW.value WHERE id = NEW.id;
                INSERT INTO `bot` (id, name) VALUES (NEW.id + 1, NEW.value);
                DELETE FROM `bot` WHERE id = NEW.id;
            END
            SQL;
        $this->writeCustomTrigger('custom_probe', 'BEFORE', $body, declarations: [
            '-- writes hilos_setting: value',
            '-- writes bot: name',
            '-- inserts into bot',
            '-- deletes from bot',
        ]);

        JournalTriggerInstaller::apply();
        $binding = Database::getDatabase(DatabaseNames::PRIMARY);
        $snapshot = CustomTriggerWriteColumnSource::forWrite($binding);
        $this->assertInstanceOf(CustomTriggerWriteColumns::class, $snapshot);
        $this->assertSame(['value' => true], $snapshot->forTable($binding, 'hilos_setting'));
        $this->assertSame(['name' => true], $snapshot->forTable($binding, 'bot'));

        $catalog = self::catalog();
        $rows = array_column($catalog, null, 'TRIGGER_NAME');
        $this->assertCount(count($this->plan) + 1, $rows);
        $this->assertSame('hilos_setting', $rows['custom_probe']['EVENT_OBJECT_TABLE']);
        $this->assertSame('BEFORE', $rows['custom_probe']['ACTION_TIMING']);
        $update = "UPDATE `{$schema}`.`bot` SET name = NEW.value WHERE id = NEW.id;";
        $this->assertSame(
            str_replace($update, self::expectedScopedUpdate($update, 'custom_probe', 'bot', 'name'), $body),
            $rows['custom_probe']['ACTION_STATEMENT'],
        );

        file_put_contents($this->path . '/retired_probe.sql', "-- valid from migration #0\nDROP TRIGGER IF EXISTS `retired_probe`;\n");
        $before = self::ddlCounts();
        $active = JournalTriggerInstaller::verifyWithDeliveryKeys()[0];
        $this->assertSame(['custom_probe'], array_column($active, 'name'));
        $this->assertSame(['hilos_setting' => ['value'], 'bot' => ['name']], $active[0]->header->writes);
        $this->assertSame($before, self::ddlCounts());
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());

        $snapshot = CustomTriggerWriteColumnSource::forWrite($binding);
        DatabaseFixtureScope::run(function () use ($snapshot, $binding): void {
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
            Database::close(DatabaseConnectionDefaults::PRIMARY_INDEX);
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $this->assertSame($snapshot, CustomTriggerWriteColumnSource::forWrite($binding));
        }, DatabaseConnectionDefaults::PRIMARY_INDEX);
    }

    /** Records the UPDATE writer and the BEFORE substitution on the existing field facts. */
    public function testJournalAttributesOnlyTheFieldsChangedByEachCustomWriter(): void
    {
        $table = self::PROBE_TABLE;
        $source = self::WRITE_TARGET;
        $this->createProbeObject(
            $table,
            "CREATE TABLE `{$table}` (id INT PRIMARY KEY, value INT NOT NULL, note INT) ENGINE=InnoDB",
            "DROP TABLE `{$table}`",
        );
        $this->createProbeObject(
            $source,
            "CREATE TABLE `{$source}` (id INT PRIMARY KEY, value INT NOT NULL) ENGINE=InnoDB",
            "DROP TABLE `{$source}`",
        );
        $this->mountProbe(JournalStartupAttributionEntity::class);
        $callerBody = <<<SQL
            BEGIN
                DECLARE valeur_calculée INT DEFAULT NEW.value;
                UPDATE `{$table}` SET value = valeur_calculée WHERE id = NEW.id;
            END
            SQL;
        $this->writeCustomTrigger(
            'CallerWrite',
            'AFTER',
            $callerBody,
            $source,
            ["-- writes {$table}: value"],
        );
        $this->writeCustomTrigger('BeforeWrite', 'BEFORE', <<<'SQL'
            BEGIN
                IF NEW.value = 20 THEN
                    SET NEW.value = 30;
                    SET NEW.note = 80;
                ELSEIF NEW.value = 15 THEN
                    SET NEW.value = 40;
                    SET NEW.value = 15;
                END IF;
            END
            SQL, $table, ["-- writes {$table}: value, note"], event: 'UPDATE');

        JournalTriggerFiles::write(JournalTriggerGenerator::plan());
        JournalTriggerInstaller::apply();
        $before = self::ddlCounts();
        $this->assertSame(['BeforeWrite', 'CallerWrite'], array_column(JournalTriggerInstaller::verifyWithDeliveryKeys()[0], 'name'));
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts());
        Database::sql("INSERT INTO `{$table}` (id, value, note) VALUES (1, 0, 10)");
        Database::sql("UPDATE `{$table}` SET value = 15 WHERE id = 1");
        Database::sql("UPDATE `{$table}` SET value = 0 WHERE id = 1");
        Database::sql("INSERT INTO `{$source}` (id, value) VALUES (1, 15)");
        $this->assertSame('15', Database::sql("SELECT value FROM `{$table}` WHERE id = 1")->field('value'));
        Database::sql("DELETE FROM `{$source}` WHERE id = 1");
        Database::sql("INSERT INTO `{$source}` (id, value) VALUES (1, 20)");
        $primary = ChangeLogDatabase::identifier(Database::sql('SELECT DATABASE() AS schema_name')->field('schema_name'));
        FixtureCleanup::run(
            static function () use ($primary, $table): void {
                Database::sql('USE information_schema');
                Database::sql("UPDATE {$primary}.`{$table}` SET value = 31, note = NULL WHERE id = 1");
            },
            static fn () => Database::sql("USE {$primary}"),
        );

        file_put_contents($this->path . '/CallerWrite.sql', "-- valid from migration #0\nDROP TRIGGER IF EXISTS `CallerWrite`;\n");
        $this->writeCustomTrigger('RenamedWrite', 'AFTER', $callerBody, $source, ["-- writes {$table}: value"]);
        JournalTriggerInstaller::apply();
        $this->assertSame(['BeforeWrite', 'RenamedWrite'], array_column(JournalTriggerInstaller::verifyWithDeliveryKeys()[0], 'name'));
        Database::sql("UPDATE `{$table}` SET value = 0 WHERE id = 1");
        Database::sql("DELETE FROM `{$source}` WHERE id = 1");
        Database::sql("INSERT INTO `{$source}` (id, value) VALUES (1, 15)");

        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $facts = Database::sql(
            "SELECT f.name, c.kind, c.old_value, c.new_value, c.custom_trigger_name FROM {$journal}.`hilos_change_log_change` c"
            . " JOIN {$journal}.`hilos_change_log_field` f ON f.id = c.field_id"
            . " JOIN {$journal}.`hilos_change_log_table` t ON t.id = f.table_id WHERE t.name = ? ORDER BY c.id",
            [$table],
        )->rows();
        $this->assertSame([
            ['value', 'inline', '0', '15', null],
            ['value', 'inline', '15', '0', null],
            ['value', 'inline', '0', '15', 'CallerWrite'],
            ['value', 'inline', '15', '30', 'BeforeWrite'],
            ['note', 'fact', null, null, 'BeforeWrite'],
            ['value', 'inline', '30', '31', null],
            ['note', 'fact', null, null, null],
            ['value', 'inline', '31', '0', null],
            ['value', 'inline', '0', '15', 'RenamedWrite'],
        ], array_map(array_values(...), $facts));
    }

    /** Preserves the same field facts in both AFTER orders and rolls the first run back. */
    public function testNestedMultirowUpdatesKeepTheirWritersWhenAfterTriggersSwapOrder(): void
    {
        $this->installNestedAttributionFixture();
        $table = self::PROBE_TABLE;
        $source = self::WRITE_TARGET;
        $leaf = self::NESTED_TARGET;
        $expected = [
            [$leaf, '[1]', 'value', '0', '11', 'AfterNest'],
            [$leaf, '[2]', 'value', '0', '10', 'AfterNest'],
            [$table, '[1]', 'note', '0', '21', 'BeforePatch'],
            [$table, '[1]', 'value', '0', '11', 'BeforePatch'],
            [$table, '[2]', 'note', '0', '110', 'SourceTouch'],
            [$table, '[2]', 'value', '0', '10', 'SourceTouch'],
        ];
        $afterOrderSql = "SELECT TRIGGER_NAME FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()"
            . " AND EVENT_OBJECT_TABLE = ? AND ACTION_TIMING = 'AFTER' AND EVENT_MANIPULATION = 'UPDATE' ORDER BY ACTION_ORDER";
        $afterOrder = array_column(Database::sql($afterOrderSql, [$table])->rows(), 'TRIGGER_NAME');
        $this->assertCount(2, $afterOrder);
        [$service, $custom] = $afterOrder;
        $this->assertSame('AfterNest', $custom);

        Database::transactionStart();
        try {
            Database::sql("INSERT INTO `{$source}` (id, value) VALUES (1, 10)");
            $this->assertSame($expected, self::nestedAttributionFacts());
        } finally {
            Database::transactionRollback();
        }
        $this->assertNestedAttributionRows(['3', '10', '0'], '0');
        $this->assertSame([], self::nestedAttributionFacts());
        Database::sql("UPDATE `{$table}` SET note = 5 WHERE id = 3");
        $directFact = [$table, '[3]', 'note', '0', '5', null];
        $this->assertSame([$directFact], self::nestedAttributionFacts());

        Database::sql("DROP TRIGGER `{$service}`");
        JournalTriggerInstaller::apply();
        $this->assertSame(['AfterNest', $service], array_column(Database::sql($afterOrderSql, [$table])->rows(), 'TRIGGER_NAME'));
        Database::sql("INSERT INTO `{$source}` (id, value) VALUES (1, 10)");
        $this->assertSame([...$expected, $directFact], self::nestedAttributionFacts());
    }

    /** Exercises statement rollback and leaves the stale BEFORE marker for the next direct UPDATE after a tombstone. */
    public function testNestedUpdateFailureAndBeforeRemovalLeaveNoAttributionOnDirectWrites(): void
    {
        $this->installNestedAttributionFixture();
        $table = self::PROBE_TABLE;
        $source = self::WRITE_TARGET;
        $leaf = self::NESTED_TARGET;
        $connectionId = Database::sql('SELECT CONNECTION_ID() AS id')->field('id');

        Database::sql("INSERT INTO `{$source}` (id, value) VALUES (4, 10)");
        Database::sql("UPDATE `{$table}` SET value = 9, note = 5 WHERE id = 3");
        $beforeFailure = [
            [$leaf, '[3]', 'value', '0', '9', 'AfterNest'],
            [$table, '[3]', 'note', '0', '5', null],
            [$table, '[3]', 'value', '10', '9', null],
        ];
        $this->assertSame($beforeFailure, self::nestedAttributionFacts());
        Database::sql("DELETE FROM `{$source}` WHERE id = 4");

        try {
            Database::sql("INSERT INTO `{$source}` (id, value) VALUES (1, 20)");
            $this->fail('The second target row must fail its CHECK constraint');
        } catch (DatabaseException $e) {
            $this->assertSame(4025, $e->getMysqlErrorCode());
            $this->assertStringContainsString('probe_value_limit', $e->getMessage());
        }
        $this->assertNestedAttributionRows(['3', '9', '5'], '9');
        $this->assertSame($beforeFailure, self::nestedAttributionFacts());

        file_put_contents($this->path . '/BeforePatch.sql', "-- valid from migration #0\nDROP TRIGGER IF EXISTS `BeforePatch`;\n");
        JournalTriggerInstaller::apply();
        $this->assertSame(['AfterNest', 'SourceTouch'], array_column(JournalTriggerInstaller::verifyWithDeliveryKeys()[0], 'name'));

        Database::sql("UPDATE `{$table}` SET value = 5, note = 6 WHERE id = 2");
        $this->assertSame($connectionId, Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
        $this->assertSame([
            [$leaf, '[2]', 'value', '0', '5', 'AfterNest'],
            [$leaf, '[3]', 'value', '0', '9', 'AfterNest'],
            [$table, '[2]', 'note', '0', '6', null],
            [$table, '[2]', 'value', '0', '5', null],
            [$table, '[3]', 'note', '0', '5', null],
            [$table, '[3]', 'value', '10', '9', null],
        ], self::nestedAttributionFacts());
    }

    /** Reads the default for the exact composite key before announcing the full inserted row. */
    public function testOrmInsertAnnouncesTheFullRowForTheCompositeKeyAfterCommit(): void
    {
        $this->prepareOrmProbe(
            JournalStartupCompositeEntity::class,
            '`id` INT, `part` INT, `value` INT NOT NULL DEFAULT 37, PRIMARY KEY (`id`, `part`)',
        );
        Database::sql('INSERT INTO `' . self::PROBE_TABLE . '` (`id`, `part`, `value`) VALUES (7, 1, 19)');
        $entity = JournalStartupCompositeEntity::getEmpty();
        $entity->id = 7;
        $entity->part = 2;
        $object = JournalStartupObject::fromEntity($entity);
        $this->assertFalse(isset($entity->value));

        Database::transactionStart();
        try {
            $object->sync();
            $this->assertTrue($object->isRelated());
            $this->assertFalse($object->hasChanges());
            $this->assertSame([], self::drainProbeFrames());
            Database::transactionCommit();
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            throw $failure;
        }

        $rows = array_column(self::storedProbeRows(), null, 'part');
        $this->assertCount(2, $rows);
        $this->assertSame(['id' => 7, 'part' => 1, 'value' => 19], $rows[1]);
        $this->assertSame(['id' => 7, 'part' => 2, 'value' => 37], $rows[2]);
        $this->assertSame($rows[2], $object->toArray());
        $this->assertProbeCreated('7:2', $rows[2]);
    }

    /** Rolls back a generated key and read-back, then saves the same object with the ordinary auto-increment path. */
    public function testOrmInsertReadsTriggerOwnedDefaultAndRestoresNewObjectOnRollback(): void
    {
        $this->prepareOrmProbe(
            JournalStartupAutoIncrementEntity::class,
            '`id` INT AUTO_INCREMENT PRIMARY KEY, `value` INT NOT NULL DEFAULT 37, `note` INT NULL',
        );
        $entity = JournalStartupAutoIncrementEntity::getEmpty();
        $entity->note = null;
        $object = JournalStartupObject::fromEntity($entity);
        $this->assertSame(['id' => null, 'note' => null], get_object_vars($entity));

        Database::transactionStart();
        try {
            $object->sync();
            $this->assertTrue($object->isRelated());
            $this->assertSame(['id' => 1, 'value' => 37, 'note' => null], $object->toArray());
            $this->assertFalse($object->hasChanges());
            $this->assertSame([['id' => 1, 'value' => 37, 'note' => null]], self::storedProbeRows());
            $this->assertSame([], self::drainProbeFrames());
        } finally {
            Database::transactionRollback();
        }

        $this->assertFalse($object->isRelated());
        $this->assertSame(['id' => null, 'note' => null], get_object_vars($entity));
        $this->assertSame([], self::storedProbeRows());
        $this->assertSame([], self::drainProbeFrames());

        $object->sync();
        $this->assertTrue($object->isRelated());
        $this->assertFalse($object->hasChanges());
        $rows = self::storedProbeRows();
        $this->assertCount(1, $rows);
        $this->assertGreaterThan(0, $rows[0]['id']);
        $this->assertSame(37, $rows[0]['value']);
        $this->assertNull($rows[0]['note']);
        $this->assertSame($rows[0], $object->toArray());
        $this->assertProbeCreated((string)$rows[0]['id'], $rows[0]);
    }

    /** A caller's rollback puts a directly saved Entity back into its original draft state. */
    public function testDirectOrmInsertRestoresTheDraftOnCallerRollback(): void
    {
        $this->prepareOrmProbe(
            JournalStartupAutoIncrementEntity::class,
            '`id` INT AUTO_INCREMENT PRIMARY KEY, `value` INT NOT NULL DEFAULT 37, `note` INT NULL',
        );
        $entity = JournalStartupAutoIncrementEntity::getEmpty();
        $entity->note = null;
        $draft = $entity->snapshotInitializedColumns();
        $index = $entity::getDatabase()->connectionIndex;

        Database::transactionStart($index);
        try {
            $entity->save();
            $this->assertTrue($entity->isRelated());
            $this->assertSame([['id' => 1, 'value' => 37, 'note' => null]], self::storedProbeRows());
        } finally {
            Database::transactionRollback($index);
        }

        $this->assertSame([], self::storedProbeRows());
        $this->assertFalse($entity->isRelated());
        $this->assertSame($draft, $entity->snapshotInitializedColumns());

        $entity->save();
        $this->assertTrue($entity->isRelated());
        $this->assertSame([['id' => 2, 'value' => 37, 'note' => null]], self::storedProbeRows());
        $this->assertSame(['id' => 2, 'value' => 37, 'note' => null], $entity->toArray());
    }

    /** An absent draft field and an assigned null are different when deciding what to save. */
    public function testOrmDiffSavesAPartiallyInitializedDraftWithAnExplicitNull(): void
    {
        $this->prepareOrmProbe(
            JournalStartupAutoIncrementEntity::class,
            '`id` INT AUTO_INCREMENT PRIMARY KEY, `value` INT NOT NULL DEFAULT 37, `note` INT NULL',
        );
        $original = JournalStartupAutoIncrementEntity::getEmpty();
        $draft = clone $original;
        $draft->saveDiff($original);
        $this->assertFalse($draft->isRelated());
        $this->assertSame([], self::storedProbeRows());

        $draft->note = null;
        $draft->saveDiff($original);
        $this->assertTrue($draft->isRelated());
        $this->assertSame([['id' => 1, 'value' => 37, 'note' => null]], self::storedProbeRows());
        $this->assertSame(['id' => 1, 'value' => 37, 'note' => null], $draft->toArray());
    }

    /** Keeps the stored trigger value through an implicit save and a normal Object diff. */
    public function testOrmUpdatesKeepTheStoredTriggerValueAndAnnounceOnlyTheEdit(): void
    {
        $this->prepareOrmProbe(
            JournalStartupEditableEntity::class,
            '`id` INT PRIMARY KEY, `value` INT NOT NULL DEFAULT 37, `note` INT NULL',
        );
        $entity = JournalStartupEditableEntity::getEmpty();
        $entity->id = 7;
        $entity->note = 10;
        $entity->save();
        Database::sql('INSERT INTO `' . self::WRITE_TARGET . '` (`id`) VALUES (7)');
        $this->assertSame(37, $entity->value);
        $this->assertSame([['id' => 7, 'value' => 42, 'note' => 10]], self::storedProbeRows());

        $before = self::dmlCounts();
        $entity->note = 11;
        $entity->save([]);
        $this->assertGreaterThan($before['Com_update'], self::dmlCounts()['Com_update']);
        $this->assertSame(['id' => 7, 'value' => 37, 'note' => 11], $entity->toArray());
        $this->assertSame([['id' => 7, 'value' => 42, 'note' => 11]], self::storedProbeRows());
        $this->assertSame([], self::drainProbeFrames());

        $object = JournalStartupObject::fromEntity($entity);
        $entity->note = 12;
        $object->sync();
        $this->assertFalse($object->hasChanges());
        $this->assertSame(['id' => 7, 'value' => 37, 'note' => 12], $object->toArray());
        $this->assertSame([['id' => 7, 'value' => 42, 'note' => 12]], self::storedProbeRows());

        $frames = self::drainProbeFrames();
        $this->assertCount(1, $frames);
        $this->assertSame(SignalConstants::DB_SYNC_UPDATED, $frames[0]->signalName->getName());
        $data = $frames[0]->data;
        $this->assertInstanceOf(DbSyncUpdatedSignalData::class, $data);
        $this->assertSame('7', $data->idString);
        $this->assertSame(['note' => 12], $data->row);
        $this->assertSame(['note' => 11], $data->previous);
    }

    /** A generated key identifies the stored row with the trigger-assigned value. */
    public function testOrmBeforeInsertReadsTheStoredRowAndAnnouncesItAfterCommit(): void
    {
        $this->prepareOrmProbe(
            JournalStartupAutoIncrementEntity::class,
            '`id` INT AUTO_INCREMENT PRIMARY KEY, `value` INT NOT NULL DEFAULT 37, `note` INT NULL',
            beforeEvent: 'INSERT',
        );
        $entity = JournalStartupAutoIncrementEntity::getEmpty();
        $entity->note = 13;
        $object = JournalStartupObject::fromEntity($entity);

        Database::transactionStart();
        try {
            $object->sync();
            $this->assertTrue($object->isRelated());
            $this->assertFalse($object->hasChanges());
            $rows = self::storedProbeRows();
            $this->assertSame([['id' => 1, 'value' => 42, 'note' => 13]], $rows);
            $this->assertSame($rows[0], $entity->toArray());
            $this->assertSame([], self::drainProbeFrames());
            Database::transactionCommit();
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            throw $failure;
        }

        $this->assertSame($rows, self::storedProbeRows());
        $this->assertProbeCreated('1', $rows[0]);
    }

    /** Reports both the application's edit and the trigger's edit from the previous stored snapshot. */
    public function testOrmBeforeUpdateAnnouncesTheActualDiffAfterCommit(): void
    {
        $this->prepareOrmProbe(
            JournalStartupEditableEntity::class,
            '`id` INT PRIMARY KEY, `value` INT NOT NULL DEFAULT 37, `note` INT NULL',
            beforeEvent: 'UPDATE',
        );
        $entity = JournalStartupEditableEntity::getEmpty();
        $entity->id = 7;
        $entity->note = 10;
        $entity->save();
        $object = JournalStartupObject::fromEntity($entity);
        $this->assertSame([['id' => 7, 'value' => 37, 'note' => 10]], self::storedProbeRows());

        $observer = new class implements SourceChangeSubscriberInterface {
            /** @var list<SourceChange> Committed probe updates */
            public array $changes = [];

            /**
             * @param SourceChange $change Announced source mutation
             * @param SourceChangeProvenance $provenance Origin of the write
             */
            public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
            {
                if ($change->isDb() && $change->sourceKey === JournalStartupObjects::COLLECTION_KEY) {
                    $this->changes[] = $change;
                }
            }
        };
        $reactions = new ReflectionProperty(SourceChangeBus::class, 'reactions');
        $originalReactions = $reactions->getValue();
        SourceChangeBus::subscribe($observer);
        try {
            Database::transactionStart();
            try {
                $entity->note = 11;
                $object->sync();
                $rows = self::storedProbeRows();
                $this->assertSame([['id' => 7, 'value' => 42, 'note' => 11]], $rows);
                $this->assertSame($rows[0], $entity->toArray());
                $this->assertFalse($object->hasChanges());
                $this->assertSame([], self::drainProbeFrames());
                $this->assertSame([], $observer->changes);
                Database::transactionCommit();
            } catch (Throwable $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }

            $this->assertSame($rows, self::storedProbeRows());
            $frames = self::drainProbeFrames();
            $this->assertCount(1, $frames);
            $this->assertSame(SignalConstants::DB_SYNC_UPDATED, $frames[0]->signalName->getName());
            $data = $frames[0]->data;
            $this->assertInstanceOf(DbSyncUpdatedSignalData::class, $data);
            $this->assertSame('7', $data->idString);
            $this->assertSame(['value' => 42, 'note' => 11], $data->row);
            $this->assertSame(['value' => 37, 'note' => 10], $data->previous);
            $this->assertCount(1, $observer->changes);
            $this->assertSame('7', $observer->changes[0]->sourceId);
            $this->assertSame($data->row, $observer->changes[0]->row);
            $this->assertSame($data->previous, $observer->changes[0]->previous);

            $before = self::dmlCounts();
            $object->sync();
            $this->assertSame($before, self::dmlCounts());
            $this->assertSame([], self::drainProbeFrames());
            $this->assertCount(1, $observer->changes);
        } finally {
            $reactions->setValue(null, $originalReactions);
        }
    }

    /** Reads the exact composite-key row and restores its database and ORM snapshots on rollback. */
    public function testOrmBeforeUpdateReadsTheCompositeKeyAndRestoresItOnRollback(): void
    {
        $this->prepareOrmProbe(
            JournalStartupEditableCompositeEntity::class,
            '`id` INT, `part` INT, `value` INT NOT NULL DEFAULT 37, `note` INT NULL, PRIMARY KEY (`id`, `part`)',
            beforeEvent: 'UPDATE',
        );
        Database::sql('INSERT INTO `' . self::PROBE_TABLE . '` (`id`, `part`, `value`, `note`) VALUES (7, 1, 19, 9)');
        $entity = JournalStartupEditableCompositeEntity::getEmpty();
        $entity->id = 7;
        $entity->part = 2;
        $entity->note = 10;
        $entity->save();
        $object = JournalStartupObject::fromEntity($entity);
        $sibling = ['id' => 7, 'part' => 1, 'value' => 19, 'note' => 9];
        $original = ['id' => 7, 'part' => 2, 'value' => 37, 'note' => 10];

        Database::transactionStart();
        try {
            $entity->note = 11;
            $object->sync();
            $rows = array_column(self::storedProbeRows(), null, 'part');
            $this->assertCount(2, $rows);
            $this->assertSame($sibling, $rows[1]);
            $this->assertSame(['id' => 7, 'part' => 2, 'value' => 42, 'note' => 11], $rows[2]);
            $this->assertSame($rows[2], $entity->toArray());
            $this->assertFalse($object->hasChanges());
            $this->assertSame([], self::drainProbeFrames());
        } finally {
            Database::transactionRollback();
        }

        $rows = array_column(self::storedProbeRows(), null, 'part');
        $this->assertCount(2, $rows);
        $this->assertSame($sibling, $rows[1]);
        $this->assertSame($original, $rows[2]);
        $this->assertTrue($object->isRelated());
        $this->assertSame($original, $entity->toArray());
        $this->assertFalse($object->hasChanges());
        $this->assertSame([], self::drainProbeFrames());
    }

    /** Keeps a committed targeted write in both ORM snapshots when a later read-back is rolled back. */
    public function testOrmBeforeUpdateRollbackPreservesTheTargetedWrite(): void
    {
        $this->prepareOrmProbe(
            JournalStartupRankedEntity::class,
            '`id` INT PRIMARY KEY, `value` INT NOT NULL DEFAULT 40, `note` INT NULL, `rank` INT NOT NULL',
            beforeEvent: 'UPDATE',
            beforeValue: 'NEW.note + 30',
        );
        $entity = JournalStartupRankedEntity::getEmpty();
        $entity->id = 7;
        $entity->note = 10;
        $entity->rank = 10;
        $entity->save();
        $object = JournalStartupRankedObject::fromEntity($entity);

        $object->writeRank(11);
        $saved = ['id' => 7, 'value' => 40, 'note' => 10, 'rank' => 11];
        $this->assertSame([$saved], self::storedProbeRows());
        $this->assertFalse($object->hasChanges());
        $this->assertCount(1, self::drainProbeFrames());

        Database::transactionStart();
        try {
            $entity->note = 11;
            $object->sync();
            $updated = ['id' => 7, 'value' => 41, 'note' => 11, 'rank' => 11];
            $this->assertSame([$updated], self::storedProbeRows());
            $this->assertSame($updated, $entity->toArray());
            $this->assertSame([], self::drainProbeFrames());
        } finally {
            Database::transactionRollback();
        }

        $this->assertSame([$saved], self::storedProbeRows());
        $this->assertSame([], self::drainProbeFrames());
        $this->assertSame($saved, $entity->toArray());
        $this->assertSame($saved, $object->toArray());
        $this->assertFalse($object->hasChanges());

        $before = self::dmlCounts();
        $object->sync();
        $this->assertSame($before, self::dmlCounts());
        $this->assertSame([], self::drainProbeFrames());
    }

    /** Leaves an existing row alone when the trigger owns its only non-key column. */
    public function testOrmImplicitUpdateWithNoWritableColumnsExecutesNoDml(): void
    {
        $this->prepareOrmProbe(JournalStartupEntity::class, '`id` INT PRIMARY KEY, `value` INT NOT NULL DEFAULT 37');
        $entity = JournalStartupEntity::getEmpty();
        $entity->id = 7;
        $entity->save();
        Database::sql('INSERT INTO `' . self::WRITE_TARGET . '` (`id`) VALUES (7)');

        $before = self::dmlCounts();
        $entity->save([]);
        $this->assertSame($before, self::dmlCounts());
        $this->assertSame(['id' => 7, 'value' => 37], $entity->toArray());
        $this->assertSame([['id' => 7, 'value' => 42]], self::storedProbeRows());
        $this->assertSame([], self::drainProbeFrames());
    }

    /** Refuses a mixed explicit column list before an INSERT or UPDATE can reach MariaDB. */
    public function testOrmExplicitMixedColumnListRefusesInsertAndUpdate(): void
    {
        $this->prepareOrmProbe(
            JournalStartupEditableEntity::class,
            '`id` INT PRIMARY KEY, `value` INT NOT NULL DEFAULT 37, `note` INT NULL',
        );
        $entity = JournalStartupEditableEntity::getEmpty();
        $entity->id = 7;
        $entity->value = 20;
        $entity->note = 10;

        $this->assertTriggerOwnedColumnRefuses(static fn () => $entity->save(['note', 'value']));
        $this->assertFalse($entity->isRelated());
        $this->assertSame(['id' => 7, 'value' => 20, 'note' => 10], $entity->toArray());
        $this->assertSame([], self::storedProbeRows());

        $before = self::dmlCounts();
        $entity->save();
        $this->assertGreaterThan($before['Com_insert'], self::dmlCounts()['Com_insert']);
        $entity->value = 21;
        $entity->note = 11;
        $this->assertTriggerOwnedColumnRefuses(static fn () => $entity->save(['note', 'value']));
        $this->assertTrue($entity->isRelated());
        $this->assertSame(['id' => 7, 'value' => 21, 'note' => 11], $entity->toArray());
        $this->assertSame([['id' => 7, 'value' => 37, 'note' => 10]], self::storedProbeRows());
    }

    /** Reverts the Object's entire edit when its diff includes a trigger-owned column. */
    public function testOrmObjectDiffRefusesAnEditToTheTriggerColumnAndReverts(): void
    {
        $this->prepareOrmProbe(
            JournalStartupEditableEntity::class,
            '`id` INT PRIMARY KEY, `value` INT NOT NULL DEFAULT 37, `note` INT NULL',
        );
        $entity = JournalStartupEditableEntity::getEmpty();
        $entity->id = 7;
        $entity->note = 10;
        $entity->save();
        $object = JournalStartupObject::fromEntity($entity);
        Database::sql('INSERT INTO `' . self::WRITE_TARGET . '` (`id`) VALUES (7)');

        $entity->value = 21;
        $entity->note = 11;
        $this->assertTriggerOwnedColumnRefuses($object->sync(...));
        $this->assertTrue($object->isRelated());
        $this->assertFalse($object->hasChanges());
        $this->assertSame(['id' => 7, 'value' => 37, 'note' => 10], $object->toArray());
        $this->assertSame([['id' => 7, 'value' => 42, 'note' => 10]], self::storedProbeRows());
    }

    /** Recreates an unchanged body once for each change to its stored installation context. */
    public function testRecreatesCustomTriggerWhenItsInstallationContextChanges(): void
    {
        $mode = Database::sql('SELECT @@SESSION.sql_mode AS mode')->field('mode');
        $charset = Database::sql('SELECT @@SESSION.character_set_client AS charset')->field('charset');
        $body = "BEGIN\n    DO 1;\nEND";
        $this->writeCustomTrigger('custom_probe', 'AFTER', $body);

        FixtureCleanup::run(
            function (): void {
                Database::sql("SET SESSION sql_mode = '', character_set_client = 'utf8mb4'");
                JournalTriggerInstaller::apply();
                $catalog = array_column(self::catalog(), null, 'TRIGGER_NAME');
                $this->assertSame('', $catalog['custom_probe']['SQL_MODE']);
                $this->assertSame('utf8mb4', $catalog['custom_probe']['CHARACTER_SET_CLIENT']);
                $before = self::ddlCounts();

                Database::sql("SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'");
                $this->assertVerificationRefused('Custom trigger custom_probe: installed state differs from its file');
                JournalTriggerInstaller::apply();
                $catalog['custom_probe']['SQL_MODE'] = 'NO_BACKSLASH_ESCAPES';
                $this->assertSame($catalog, array_column(self::catalog(), null, 'TRIGGER_NAME'));
                $afterMode = self::ddlCounts();
                $this->assertSame([
                    'Com_create_trigger' => $before['Com_create_trigger'] + 1,
                    'Com_drop_trigger' => $before['Com_drop_trigger'] + 1,
                ], $afterMode);
                JournalTriggerInstaller::apply();
                $this->assertSame($afterMode, self::ddlCounts());

                Database::sql("SET SESSION character_set_client = 'latin1'");
                JournalTriggerInstaller::apply();
                $catalog['custom_probe']['CHARACTER_SET_CLIENT'] = 'latin1';
                $this->assertSame($catalog, array_column(self::catalog(), null, 'TRIGGER_NAME'));
                $afterCharset = self::ddlCounts();
                $this->assertSame([
                    'Com_create_trigger' => $afterMode['Com_create_trigger'] + 1,
                    'Com_drop_trigger' => $afterMode['Com_drop_trigger'] + 1,
                ], $afterCharset);
                JournalTriggerInstaller::apply();
                $this->assertSame($afterCharset, self::ddlCounts());
            },
            static fn () => Database::sql('SET SESSION character_set_client = ?', [$charset], tryReconnect: false),
            static fn () => Database::sql('SET SESSION sql_mode = ?', [$mode], tryReconnect: false),
        );
    }

    public function testCustomWritesKeepTheEntireServicePlanByteIdentical(): void
    {
        $beforeUpdate = "UPDATE `bot` SET `name` = 'Fixture bot' WHERE `id` = 0;";
        $afterUpdate = "UPDATE `hilos_user` SET `name` = 'Fixture user' WHERE `id` = 0;";
        $beforeBody = "BEGIN\n    {$beforeUpdate}\nEND";
        $afterBody = "BEGIN\n    {$afterUpdate}\nEND";
        $this->writeCustomTrigger('name_bot', 'BEFORE', $beforeBody, declarations: ['-- writes bot: name']);
        $this->writeCustomTrigger('name_user', 'AFTER', $afterBody, declarations: ['-- writes hilos_user: name']);

        $plan = JournalTriggerGenerator::plan();
        $content = static fn(JournalTriggerFile $file): string => $file->content();
        $this->assertSame(array_map($content, $this->plan), array_map($content, $plan));
        $this->assertSame([], JournalTriggerFiles::write($plan));

        JournalTriggerInstaller::apply();
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts(), 'A repeated start must execute no trigger DDL');
        $this->assertCanonical([
            'name_bot' => ['timing' => 'BEFORE', 'body' => str_replace(
                $beforeUpdate,
                self::expectedScopedUpdate($beforeUpdate, 'name_bot', 'bot', 'name'),
                $beforeBody,
            )],
            'name_user' => ['timing' => 'AFTER', 'body' => str_replace(
                $afterUpdate,
                self::expectedScopedUpdate($afterUpdate, 'name_user', 'hilos_user', 'name'),
                $afterBody,
            )],
        ]);
    }

    /**
     * @param string $sqlMode Session mode used to install the file
     * @param string $body Compound trigger body as stored in the catalog
     */
    #[DataProvider('customBodies')]
    public function testInstallsCustomBodyInThePrimarySessionMode(string $sqlMode, string $body): void
    {
        // Install the journal triggers in the stand's mode before testing the custom trigger's mode.
        JournalTriggerInstaller::apply();
        $mode = Database::sql('SELECT @@SESSION.sql_mode AS mode')->field('mode');
        $table = self::PROBE_TABLE;
        $name = 'custom_mode_probe';
        $this->createProbeObject($table, "CREATE TABLE `{$table}` (`mod` INT, `marker; END; tail` INT, `marker\\` INT)", "DROP TABLE `{$table}`");
        $statement = "CREATE TRIGGER `{$name}` AFTER INSERT ON `{$table}`\nFOR EACH ROW {$body};";
        file_put_contents(
            $this->path . '/' . $name . '.sql',
            "-- valid from migration #0\n{$statement}\n",
        );

        FixtureCleanup::run(
            function () use ($sqlMode, $statement, $table, $name, $body): void {
                Database::sql('SET SESSION sql_mode = ?', [$sqlMode]);
                [$file] = CustomTriggerFiles::readAll(Migration::getCurrentIndex());
                $this->assertSame($statement, $file->statement);
                $this->assertSame($table, $file->table);
                JournalTriggerInstaller::apply();
                $before = self::ddlCounts();
                JournalTriggerInstaller::apply();

                $rows = array_column(self::catalog(), null, 'TRIGGER_NAME');
                $this->assertSame($body, $rows[$name]['ACTION_STATEMENT']);
                $this->assertSame($before, self::ddlCounts());
            },
            static fn () => Database::sql('SET SESSION sql_mode = ?', [$mode], tryReconnect: false),
        );
    }

    /** @return iterable<string, array{string, string}> Session mode and valid compound body */
    public static function customBodies(): iterable
    {
        yield 'qualified column in CASE' => ['', <<<'SQL'
            BEGIN
                DECLARE marker INT;
                IF CASE WHEN NEW.`mod` IS NULL THEN 0 ELSE NEW.mod END > 0 THEN
                    BEGIN
                        SET marker = 1;
                    END;
                END IF;
            END
            SQL];
        yield 'Oracle trigger row reference' => ['ORACLE', <<<'SQL'
            BEGIN
                DO :NEW.`mod`;
            END
            SQL];
        yield 'MSSQL identifier' => ['MSSQL', <<<'SQL'
            BEGIN
                DECLARE marker INT;
                SET marker = NEW.[marker; END; tail];
            END
            SQL];
        yield 'ANSI identifier with trailing backslash' => ['ANSI_QUOTES', <<<'SQL'
            BEGIN
                DECLARE marker INT;
                SET marker = NEW."marker\";
            END
            SQL];
        yield 'double-quoted string with a backslash escape' => ['', <<<'SQL'
            BEGIN
                DECLARE marker TEXT;
                SET marker = "marker\t?; END; tail"; -- ? is part of the comment.
            END
            SQL];
        yield 'literal without backslash escapes' => ['NO_BACKSLASH_ESCAPES', <<<'SQL'
            BEGIN
                DECLARE marker TEXT;
                SET marker = 'marker\';
            END
            SQL];
        yield 'literal backslash pairs' => ['NO_BACKSLASH_ESCAPES', <<<'SQL'
            BEGIN
                DO 'a\\b';
                DO "a\\b";
            END
            SQL];
    }

    /** Changes only whitespace in one custom body and verifies the exact catalog change. */
    public function testRecreatesOnlyTheCustomTriggerWhoseFileChanged(): void
    {
        $body = "BEGIN\n    DO \"a\"\"b\";\nEND";
        $this->writeCustomTrigger('custom_before_setting_insert', 'BEFORE', $body);
        $this->writeCustomTrigger('custom_after_setting_insert', 'AFTER', "BEGIN\n    DO 2;\nEND");
        JournalTriggerInstaller::apply();
        $catalog = array_column(self::catalog(), null, 'TRIGGER_NAME');
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts());

        $updatedBody = str_replace('DO ', 'DO  ', $body);
        $this->writeCustomTrigger('custom_before_setting_insert', 'BEFORE', $updatedBody);
        JournalTriggerInstaller::apply();

        $this->assertSame([
            'Com_create_trigger' => $before['Com_create_trigger'] + 1,
            'Com_drop_trigger' => $before['Com_drop_trigger'] + 1,
        ], self::ddlCounts());
        $catalog['custom_before_setting_insert']['ACTION_STATEMENT'] = $updatedBody;
        $this->assertSame($catalog, array_column(self::catalog(), null, 'TRIGGER_NAME'));
    }

    /** Drops the live custom trigger once and leaves the reconciled catalog stable on a repeat. */
    public function testCustomTombstoneDropsItsTriggerOnlyOnce(): void
    {
        $this->writeCustomTrigger('custom_probe', 'AFTER', "BEGIN\n    DO 1;\nEND");
        JournalTriggerInstaller::apply();
        $this->assertContains('custom_probe', array_column(self::catalog(), 'TRIGGER_NAME'));
        $before = self::ddlCounts();

        file_put_contents($this->path . '/custom_probe.sql', "-- valid from migration #0\nDROP TRIGGER IF EXISTS `custom_probe`;\n");
        $this->assertVerificationRefused('Custom trigger custom_probe: installed state differs from its file');
        JournalTriggerInstaller::apply();
        $after = self::ddlCounts();
        $this->assertSame([
            'Com_create_trigger' => $before['Com_create_trigger'],
            'Com_drop_trigger' => $before['Com_drop_trigger'] + 1,
        ], $after);

        JournalTriggerInstaller::apply();
        $this->assertSame([], JournalTriggerInstaller::verifyWithDeliveryKeys()[0]);
        $this->assertSame($after, self::ddlCounts());
        $this->assertCanonical();
    }

    /** Refuses to reconcile a live custom trigger when its source file disappears. */
    public function testRemovingACustomFileWithoutATombstoneRefusesBeforeDdl(): void
    {
        $this->writeCustomTrigger('custom_probe', 'AFTER', "BEGIN\n    DO 1;\nEND");
        JournalTriggerInstaller::apply();
        unlink($this->path . '/custom_probe.sql');
        $this->assertVerificationRefused('Triggers without files: custom_probe');
        $catalog = self::catalog();
        $before = self::ddlCounts();

        try {
            JournalTriggerInstaller::apply();
            $this->fail('A live custom trigger must still have a file');
        } catch (DatabaseException $e) {
            $this->assertSame('Triggers without files: custom_probe', $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    /**
     * Checks every active file before any DDL, even if only its declarations changed.
     *
     * @param list<string> $declarations File header describing the direct writes
     * @param string $statements Statements inside the compound body, already indented
     * @param string $reason Exact report for the inconsistent or unsupported body
     */
    #[DataProvider('customBodyRefusals')]
    public function testCustomBodyRefusesBeforeAnyDdl(array $declarations, string $statements, string $reason): void
    {
        $this->createCustomWriteTables();
        $this->writeCustomTrigger('custom_probe', 'BEFORE', "BEGIN\n    DO 0;\nEND", self::PROBE_TABLE);
        JournalTriggerInstaller::apply();
        Database::sql('DROP TRIGGER `' . $this->plan[0]->name . '`');
        $this->writeCustomTrigger('custom_probe', 'BEFORE', "BEGIN\n{$statements}\nEND", self::PROBE_TABLE, $declarations);
        $catalog = self::catalog();
        $before = self::ddlCounts();

        try {
            JournalTriggerInstaller::apply();
            $this->fail('An inconsistent or unsupported body must refuse before the first trigger DDL');
        } catch (DatabaseException $e) {
            $this->assertSame("Trigger preflight failed: Custom trigger files refused: custom_probe.sql: {$reason}", $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    /** @return iterable<string, array{list<string>, string, string}> Header, body statements and exact refusal */
    public static function customBodyRefusals(): iterable
    {
        $subject = self::PROBE_TABLE;
        $target = self::WRITE_TARGET;
        yield 'undeclared column' => [
            ["-- writes {$subject}: value"],
            '    SET NEW.value = 1, NEW.note = 2;',
            "body writes {$subject}.note, but the header does not declare it",
        ];
        yield 'undeclared table' => [
            ["-- writes {$subject}: value"],
            "    SET NEW.value = 1;\n    UPDATE `{$target}` SET value = 1 WHERE id = NEW.id;",
            "body writes {$target}.value, but the header does not declare it",
        ];
        yield 'undeclared insert' => [
            [],
            "    INSERT INTO `{$target}` (id, value) VALUES (NEW.id, 1);",
            "body inserts into {$target}, but the header does not declare it",
        ];
        yield 'undeclared delete' => [
            [],
            "    DELETE FROM `{$target}` WHERE id = NEW.id;",
            "body deletes from {$target}, but the header does not declare it",
        ];
        yield 'unused declarations on an installed body' => [
            ["-- deletes from {$target}", "-- writes {$subject}: value, note", "-- inserts into {$target}"],
            '    DO 0;',
            "header declares a write to {$subject}.note, but the body does not write it, "
            . "header declares a write to {$subject}.value, but the body does not write it, "
            . "header declares inserts into {$target}, but the body does not insert into it, "
            . "header declares deletes from {$target}, but the body does not delete from it",
        ];
        yield 'unsupported procedure call' => [
            [],
            '    CALL refresh_probe();',
            'unsupported custom trigger body at body line 2, column 5: CALL is not supported',
        ];
    }

    /**
     * Rejects an invalid custom file before even repairing a missing service trigger.
     *
     * @param string $filename Invalid trigger filename
     * @param string $content Trigger file with a single preflight error
     * @param string $reason Expected reason in the refusal
     * @param ?string $clientCharset Client character set for a file containing multibyte characters
     * @param ?string $sqlMode Primary session mode for a mode-dependent refusal
     * @param bool $checkPlan Whether to compare the exact journal refusal with generation
     */
    #[DataProvider('customFileRefusals')]
    public function testInvalidCustomFilesRefuseBeforeAnyDdl(
        string $filename,
        string $content,
        string $reason,
        ?string $clientCharset = null,
        ?string $sqlMode = null,
        bool $checkPlan = false,
    ): void {
        JournalTriggerInstaller::apply();
        Database::sql('DROP TRIGGER `' . $this->plan[0]->name . '`');
        file_put_contents($this->path . '/' . $filename, $content . "\n");
        $catalog = self::catalog();
        $before = self::ddlCounts();
        $originalCharset = Database::sql('SELECT @@SESSION.character_set_client AS charset')->field('charset');
        $originalMode = Database::sql('SELECT @@SESSION.sql_mode AS mode')->field('mode');

        FixtureCleanup::run(
            function () use ($clientCharset, $sqlMode, $filename, $reason, $checkPlan): void {
                try {
                    if ($clientCharset !== null) {
                        Database::sql('SET SESSION character_set_client = ?', [$clientCharset]);
                    }
                    if ($sqlMode !== null) {
                        Database::sql('SET SESSION sql_mode = ?', [$sqlMode]);
                    }
                    JournalTriggerInstaller::apply();
                    $this->fail('An invalid custom file must refuse before the first DROP or CREATE');
                } catch (DatabaseException $e) {
                    $this->assertStringStartsWith('Trigger preflight failed: ', $e->getMessage());
                    $this->assertStringContainsString($filename . ': ', $e->getMessage());
                    $this->assertStringContainsString($reason, $e->getMessage());
                    if ($checkPlan) {
                        $this->assertSame("Trigger preflight failed: Custom trigger writes refused: {$filename}: {$reason}", $e->getMessage());
                    }
                }
            },
            static function () use ($clientCharset, $originalCharset): void {
                if ($clientCharset !== null) {
                    Database::sql('SET SESSION character_set_client = ?', [$originalCharset], tryReconnect: false);
                }
            },
            static function () use ($sqlMode, $originalMode): void {
                if ($sqlMode !== null) {
                    Database::sql('SET SESSION sql_mode = ?', [$originalMode], tryReconnect: false);
                }
            },
        );
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());

        if ($checkPlan) {
            $this->expectException(DatabaseException::class);
            $this->expectExceptionMessageMatches('/\A' . preg_quote("Custom trigger writes refused: {$filename}: {$reason}", '/') . '\z/');
            JournalTriggerGenerator::plan();
        }
    }

    /** @return iterable<string, array{string, string, string, 3?: ?string, 4?: ?string, 5?: bool}> Files and expected refusals */
    public static function customFileRefusals(): iterable
    {
        $valid = <<<'SQL'
            -- valid from migration #0
            CREATE TRIGGER `custom_probe` AFTER INSERT ON `hilos_setting`
            FOR EACH ROW BEGIN
                SET @custom_probe = 1;
            END;
            SQL;
        yield 'reserved prefix' => [
            'Hilos_probe.sql', str_replace('`custom_probe`', '`Hilos_probe`', $valid), 'must not start with hilos',
        ];
        yield 'unknown header' => [
            'custom_probe.sql', str_replace('CREATE TRIGGER', "-- unknown declaration\nCREATE TRIGGER", $valid), 'unknown header line',
        ];
        yield 'name mismatch' => ['other_probe.sql', $valid, 'the statement names trigger custom_probe'];
        yield 'wrong statement form' => [
            'custom_probe.sql', str_replace('CREATE TRIGGER', 'CREATE OR REPLACE TRIGGER', $valid), 'expected one statement CREATE TRIGGER',
        ];
        yield 'single block with invalid SQL syntax' => [
            'custom_probe.sql', str_replace('= 1;', '= ;', $valid), 'MariaDB did not accept the statement',
        ];
        yield 'additional inert statement' => [
            'custom_probe.sql', $valid . "\nDO 0;\nEND;", 'MariaDB did not accept the statement',
        ];
        yield 'extra content before a second END' => [
            'custom_probe.sql', $valid . "\n/* extra content */\nEND;", 'MariaDB did not accept the statement',
        ];
        yield 'extra content after a bracket-quoted identifier' => [
            'custom_probe.sql',
            str_replace('= 1;', '= NEW.[key];', $valid) . "\n/* extra content */\nEND;",
            'MariaDB did not accept the statement',
            null,
            'MSSQL',
        ];
        yield 'END inside an unclosed comment' => [
            'custom_probe.sql', substr($valid, 0, -4) . "/*\nEND;", 'MariaDB did not accept the statement',
        ];
        $modeDependentFile = <<<'SQL'
            -- valid from migration #0
            CREATE TRIGGER `custom_probe` AFTER INSERT ON `hilos_setting`
            FOR EACH ROW BEGIN
                SET @marker = 'inert\'; END;
            BEGIN NOT ATOMIC
                -- ';
                SET @marker = 1;
            END;
            SQL;
        yield 'escaped apostrophe with backslash escapes' => [
            'custom_probe.sql', $modeDependentFile, 'the MariaDB catalog rewrites this string literal', null, '',
        ];
        yield 'statement boundary with literal backslashes' => [
            'custom_probe.sql', $modeDependentFile, 'MariaDB did not accept the statement', null, 'NO_BACKSLASH_ESCAPES',
        ];
        $commentProblem = 'executable comments /*! … */ and /*M! … */ are not allowed in a custom trigger; write the code as plain SQL';
        yield 'executable comment' => [
            'custom_probe.sql', str_replace('SET @custom_probe = 1;', '/*!100500 SET @custom_probe = 1 */;', $valid), $commentProblem,
        ];
        yield 'MariaDB executable comment' => [
            'custom_probe.sql', str_replace('SET @custom_probe = 1;', '/*M!100500 SET @custom_probe = 1 */;', $valid), $commentProblem,
        ];
        yield 'unbound parameter' => [
            'custom_probe.sql', str_replace('= 1;', '= ?;', $valid), 'parameter markers',
        ];
        yield 'unbound Oracle parameter' => [
            'custom_probe.sql', str_replace('SET @custom_probe = 1;', 'DO :message_count;', $valid), 'parameter markers', null, 'ORACLE',
        ];
        yield 'parameter after a multibyte character ending in a backslash byte' => [
            'custom_probe.sql',
            str_replace('= 1;', "= '\x83\x5c';\n    DO ?;\n    -- '", $valid),
            'parameter markers',
            'sjis',
        ];
        yield 'escaped double quote' => [
            'custom_probe.sql', str_replace('= 1;', '= "a\"b";', $valid), 'catalog rewrites backslash-escaped double quotes',
        ];
        yield 'double quote escaped in a single-quoted string' => [
            'custom_probe.sql', str_replace('= 1;', "= 'a\\\"b';", $valid), 'catalog rewrites backslash-escaped double quotes',
        ];
        yield 'backslash pair in a single-quoted string' => [
            'custom_probe.sql', str_replace('= 1;', "= 'a\\\\b';", $valid), 'catalog rewrites escaped backslash pairs in string literals',
        ];
        yield 'backslash pair in a double-quoted string' => [
            'custom_probe.sql', str_replace('= 1;', '= "a\\\\\\\\b";', $valid), 'catalog rewrites escaped backslash pairs in string literals',
        ];
        yield 'missing subject table' => [
            'custom_probe.sql',
            str_replace('ON `hilos_setting`', 'ON `missing_subject`', $valid),
            'missing_subject is not a primary-schema base table',
        ];
        yield 'future migration' => [
            'custom_probe.sql', str_replace('migration #0', 'migration #999999', $valid), 'exceeds applied level',
        ];

        $trigger = <<<'SQL'
            -- valid from migration #0
            -- %s
            CREATE TRIGGER `custom_probe` AFTER INSERT ON `hilos_setting`
            FOR EACH ROW BEGIN
                %s
            END;
            SQL;
        yield 'updates to an unjournaled table' => [
            'custom_probe.sql',
            sprintf($trigger, 'writes event_message: message', "UPDATE `event_message` SET `message` = 'Fixture message' WHERE `event_id` = 0;"),
            'writes event_message, which is not under the change log; a table a custom trigger writes needs an Entity with _journaled',
            null,
            null,
            true,
        ];
        yield 'inserts into an unjournaled table' => [
            'custom_probe.sql',
            sprintf($trigger, 'inserts into event_message', "INSERT INTO `event_message` (`event_id`, `message`) VALUES (1, 'Fixture message');"),
            'inserts into event_message, which is not under the change log; a table a custom trigger writes needs an Entity with _journaled',
        ];
        yield 'writes to a noisy column' => [
            'custom_probe.sql',
            sprintf(
                $trigger,
                'writes hilos_user: last_activity',
                'UPDATE `hilos_user` SET `last_activity` = 1764547200000 WHERE `id` = 0;',
            ),
            'writes hilos_user.last_activity, which _journalNoise excludes from the change log; a column a custom trigger writes cannot be excluded',
        ];
        yield 'writes to a secret column' => [
            'custom_probe.sql',
            sprintf($trigger, 'writes hilos_identity: secret', 'UPDATE `hilos_identity` SET `secret` = NULL WHERE `id` = 0;'),
            'writes hilos_identity.secret, which _journalSecrets excludes from the change log; a column a custom trigger writes cannot be excluded',
        ];
        yield 'writes to the record key' => [
            'custom_probe.sql',
            sprintf($trigger, 'writes bot: id', 'UPDATE `bot` SET `id` = 1 WHERE `id` = 0;'),
            'writes bot.id, the record key of bot; a custom trigger cannot write a record key',
        ];
    }

    public function testReservedCustomNameIsRefusedBeforeCheckingJournalTargets(): void
    {
        JournalTriggerInstaller::apply();
        Database::sql('DROP TRIGGER `' . $this->plan[0]->name . '`');
        $catalog = self::catalog();
        $before = self::ddlCounts();

        $this->writeCustomTrigger('Hilos_probe', 'BEFORE', "BEGIN\n    SET @custom_probe = 1;\nEND");
        $this->writeCustomTrigger(
            'message_probe',
            'AFTER',
            "BEGIN\n    UPDATE `event_message` SET `message` = 'Fixture message' WHERE `event_id` = 0;\nEND",
            declarations: ['-- writes event_message: message'],
        );
        $problem = "Custom trigger files refused: Hilos_probe.sql: a custom trigger name must not start with hilos, in any letter case; "
            . "the prefix is the framework's";

        try {
            JournalTriggerInstaller::apply();
            $this->fail('Installation must refuse the file name before checking journal targets');
        } catch (DatabaseException $e) {
            $this->assertSame('Trigger preflight failed: ' . $problem, $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote($problem, '/') . '\z/');
        JournalTriggerGenerator::plan();
    }

    public function testGenerationReportsMissingJournalTargetsWithExactNames(): void
    {
        $body = <<<'SQL'
            BEGIN
                UPDATE `missing_table` SET `name` = 'Fixture name' WHERE `id` = 0;
                UPDATE `bot` SET `missing_column` = 'Fixture name' WHERE `id` = 0;
            END
            SQL;
        $this->writeCustomTrigger(
            'custom_probe',
            'AFTER',
            $body,
            declarations: ['-- writes missing_table: name', '-- writes bot: missing_column'],
        );

        $problem = 'Custom trigger writes refused: custom_probe.sql: writes missing_table, which is not a table of the primary schema; '
            . 'custom_probe.sql: writes bot.missing_column, which bot does not have; spell the column as the schema does';
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote($problem, '/') . '\z/');
        JournalTriggerGenerator::plan();
    }

    public function testGenerationAllowsAnAbsentTriggerDirectory(): void
    {
        JournalTriggerFiles::setPath($this->path . '/missing/Triggers');

        $this->assertEquals($this->plan, JournalTriggerGenerator::plan());
    }

    public function testGenerationRefusesAVisibleDirectoryEntryWithAnUnavailableTarget(): void
    {
        $directory = $this->path . '/Triggers';
        symlink($this->path . '/unavailable/Triggers', $directory);
        JournalTriggerFiles::setPath($directory);

        $this->assertVerificationRefused('Journal trigger directory ' . $directory);
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Journal trigger directory ' . $directory);
        JournalTriggerGenerator::plan();
    }

    public function testVerificationStillRequiresExpectedServiceFilesWhenTheDirectoryIsAbsent(): void
    {
        JournalTriggerInstaller::apply();
        JournalTriggerFiles::setPath($this->path . '/missing/Triggers');

        $this->assertVerificationRefused($this->plan[0]->name . '.sql: missing journal trigger file');
    }

    public function testVerificationChecksTheCatalogWithAnEmptyPlanAndNoMigrationHistory(): void
    {
        HilosFacade::$db = new JournalStartupDbContext();
        JournalTriggerFiles::setPath($this->path . '/missing/Triggers');
        Database::sql('RENAME TABLE `migration` TO `migration_startup_baseline`');
        $this->historyRenamed = true;
        FixtureCleanup::run(function (): void {
            $before = self::ddlCounts();
            $this->assertSame([], JournalTriggerInstaller::verifyWithDeliveryKeys()[0]);
            $this->assertSame($before, self::ddlCounts());
            $this->assertNull(Migration::readHistory(DatabaseConnectionDefaults::PRIMARY_INDEX));

            $body = "BEGIN\n    DO 1;\nEND";
            Database::sql('CREATE TRIGGER `custom_probe` AFTER INSERT ON `hilos_setting` FOR EACH ROW ' . $body);
            $this->assertVerificationRefused('Triggers without files: custom_probe');
            $this->assertVerificationRefused('Triggers without files: custom_probe', beforeOfflineWrite: true);

            foreach ($this->plan as $file) {
                unlink($this->path . '/' . $file->name . '.sql');
            }
            JournalTriggerFiles::setPath($this->path);
            $this->writeCustomTrigger('custom_probe', 'AFTER', $body);
            $before = self::ddlCounts();
            $this->assertSame(['custom_probe'], array_column(JournalTriggerInstaller::verifyWithDeliveryKeys()[0], 'name'));
            $this->assertSame($before, self::ddlCounts());

            $this->writeCustomTrigger('custom_probe', 'AFTER', $body, validFrom: 1);
            $this->assertVerificationRefused('custom_probe.sql: valid-from migration 1 exceeds applied level 0');
            $this->assertNull(Migration::readHistory(DatabaseConnectionDefaults::PRIMARY_INDEX));
        }, $this->restoreHistoryTable(...));
    }

    public function testTheFirstOfflineOrmWritePublishesAnEmptySnapshotBeforeServiceInstallation(): void
    {
        $this->createCustomWriteTables();
        $this->assertSame([], self::catalog());
        $before = self::ddlCounts();
        CustomTriggerWriteColumnSource::allowOfflinePreparation();

        $probe = new JournalStartupEntity();
        $probe->id = 1;
        $probe->value = 7;
        $probe->save();

        $binding = Database::getDatabase(DatabaseNames::PRIMARY);
        $snapshot = CustomTriggerWriteColumnSource::forWrite($binding);
        $this->assertInstanceOf(CustomTriggerWriteColumns::class, $snapshot);
        $this->assertSame([], $snapshot->forTable($binding, self::PROBE_TABLE));
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame('7', (string)Database::sql('SELECT value FROM `' . self::PROBE_TABLE . '`')->field('value'));
    }

    public function testMigrationCommandAppliesTheLevelNeededByTheNextTriggerFile(): void
    {
        JournalTriggerInstaller::apply();
        $level = max(Migration::appliedIndices());
        $this->fixtureMigration = $level + 1;
        $this->writeProbeMigration("SELECT 1;\n");
        $this->writeCustomTrigger('custom_probe', 'AFTER', "BEGIN\n    DO 1;\nEND", validFrom: $this->fixtureMigration);
        $this->assertVerificationRefused("valid-from migration {$this->fixtureMigration} exceeds applied level {$level}");

        CustomTriggerWriteColumnSource::invalidate();
        CustomTriggerWriteColumnSource::allowOfflinePreparation();
        ob_start();
        try {
            $exitCode = new MigrationUpCommand()->execute([], []);
        } finally {
            ob_end_clean();
        }

        $this->assertSame(ExitCode::SUCCESS, $exitCode);
        $this->assertSame($this->fixtureMigration, max(Migration::appliedIndices()));
        JournalTriggerInstaller::apply();
        $this->assertSame(['custom_probe'], array_column(JournalTriggerInstaller::verifyWithDeliveryKeys()[0], 'name'));
    }

    public function testVerificationUsesTheHighestSuccessfulMigrationWithPendingAndFailedMigrations(): void
    {
        $level = max(Migration::appliedIndices());
        $body = "BEGIN\n    DO 1;\nEND";
        $this->writeCustomTrigger('custom_probe', 'AFTER', $body, validFrom: $level);
        JournalTriggerInstaller::apply();

        $this->fixtureMigration = $level + 1;
        $this->writeProbeMigration("SELECT 1;\n");
        $before = self::ddlCounts();
        $this->assertSame(['custom_probe'], array_column(JournalTriggerInstaller::verifyWithDeliveryKeys()[0], 'name'));
        $this->assertSame($before, self::ddlCounts());

        Database::sql('INSERT INTO `migration` (`index`, `failed`) VALUES (?, 1)', [$this->fixtureMigration]);
        $this->assertSame(['custom_probe'], array_column(JournalTriggerInstaller::verifyWithDeliveryKeys()[0], 'name'));
        $this->assertSame($before, self::ddlCounts());

        $this->writeCustomTrigger('custom_probe', 'AFTER', $body, validFrom: $this->fixtureMigration);
        $this->assertVerificationRefused("custom_probe.sql: valid-from migration {$this->fixtureMigration} exceeds applied level {$level}");
    }

    public function testCollectsServerAndFileDiagnosticsBeforeChangingTheCatalog(): void
    {
        $this->writeCustomTrigger('a_custom_probe', 'AFTER', "BEGIN\n    DO 1;\nEND");
        JournalTriggerInstaller::apply();
        Database::sql('DROP TRIGGER `' . $this->plan[0]->name . '`');
        $catalog = self::catalog();
        $before = self::ddlCounts();

        $this->writeCustomTrigger('a_custom_probe', 'AFTER', "BEGIN\n    DO OLD.id;\nEND");
        $this->writeCustomTrigger('b_custom_probe', 'AFTER', "BEGIN\n    DO 2;\nEND");
        file_put_contents($this->path . '/z_custom_probe.sql', "invalid header\n");

        try {
            JournalTriggerInstaller::apply();
            $this->fail('All invalid files must be reported before the first trigger DDL');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString(
                'a_custom_probe.sql: MariaDB did not accept the statement: There is no OLD row',
                $e->getMessage(),
            );
            $this->assertStringContainsString(
                'b_custom_probe.sql: a_custom_probe.sql already fires AFTER INSERT on hilos_setting; '
                . 'keep one custom trigger per table, time and event',
                $e->getMessage(),
            );
            $this->assertStringContainsString('z_custom_probe.sql: invalid migration header or file format', $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    public function testAViewCannotBeTheSubjectOfACustomTrigger(): void
    {
        $view = 'custom_trigger_subject_view';
        $this->createProbeObject($view, "CREATE VIEW `{$view}` AS SELECT 1 AS id", "DROP VIEW `{$view}`");
        $catalog = self::catalog();
        $before = self::ddlCounts();
        file_put_contents(
            $this->path . '/custom_probe.sql',
            "-- valid from migration #0\nCREATE TRIGGER `custom_probe` AFTER INSERT ON `{$view}`\nFOR EACH ROW BEGIN\n    DO 1;\nEND;\n",
        );

        FixtureCleanup::run(
            function () use ($view): void {
                try {
                    JournalTriggerInstaller::apply();
                    $this->fail('The view must be rejected before the service triggers are created');
                } catch (DatabaseException $e) {
                    $this->assertStringContainsString(
                        "custom_probe.sql: the ON table {$view} is not a primary-schema base table", $e->getMessage(),
                    );
                }
            },
            fn () => $this->dropProbe($view),
        );
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    public function testUnavailablePrepareRefusesWithoutChangingTheCatalog(): void
    {
        $this->writeCustomTrigger('custom_probe', 'AFTER', "BEGIN\n    DO 1;\nEND");
        $catalog = self::catalog();
        $before = self::ddlCounts();
        $config = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $control = self::openPreparedStatementControl($config);
        FixtureCleanup::run(
            function () use ($config, $control): void {
                $this->changePreparedStatementLimit($config, $control, 0);
                try {
                    JournalTriggerInstaller::apply();
                    $this->fail('A disabled PREPARE must stop the installation');
                } catch (DatabaseException $e) {
                    $this->assertStringContainsString('custom_probe.sql: MariaDB did not accept the statement', $e->getMessage());
                    $this->assertStringContainsString('max_prepared_stmt_count', $e->getMessage());
                    $this->assertStringContainsString('(error 1461)', $e->getMessage());
                }
            },
            fn () => $this->restorePreparedStatementLimit($control),
            $control->close(...),
            $this->restorePreparedStatementLimit(...),
        );
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    /** A later cleanup verifies the saved limit on a new session after losing the first one. */
    public function testPreparedStatementLimitCleanupRetriesOnTheSameServer(): void
    {
        $config = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $control = self::openPreparedStatementControl($config);
        FixtureCleanup::run(
            fn () => $this->changePreparedStatementLimit($config, $control, 1),
            $control->close(...),
        );
        $original = $this->originalPreparedStatementLimit;
        try {
            $this->restorePreparedStatementLimit($control);
            $this->fail('The unavailable control connection must be reported');
        } catch (Error $failure) {
            $this->assertStringContainsString('mysqli object is already closed', $failure->getMessage());
        }
        $this->assertNotNull($original);
        $this->assertSame($original, $this->originalPreparedStatementLimit);
        $this->restorePreparedStatementLimit();
        $this->assertNull($this->originalPreparedStatementLimit);
        $observer = self::openPreparedStatementControl($config);
        FixtureCleanup::run(
            fn () => $this->assertSame($original, (int)$observer->query('SELECT @@GLOBAL.max_prepared_stmt_count')->fetch_row()[0]),
            $observer->close(...),
        );
    }

    /**
     * @param DatabaseConnectionConfig $config Root connection settings on the disposable pair's server
     * @return mysqli Unregistered control connection on the same server
     */
    private static function openPreparedStatementControl(DatabaseConnectionConfig $config): mysqli
    {
        return new mysqli($config->host, $config->user, $config->password, 'information_schema', $config->port, $config->socket);
    }

    /**
     * @param DatabaseConnectionConfig $config Endpoint for later cleanup
     * @param mysqli $control Current control connection
     * @param int $limit Fixture limit
     */
    private function changePreparedStatementLimit(DatabaseConnectionConfig $config, mysqli $control, int $limit): void
    {
        $this->preparedStatementEndpoint = $config;
        $this->originalPreparedStatementLimit = (int)$control->query('SELECT @@GLOBAL.max_prepared_stmt_count')->fetch_row()[0];
        $control->query('SET GLOBAL max_prepared_stmt_count = ' . $limit);
    }

    /** @param ?mysqli $control Original control connection, or null to retry on the saved endpoint */
    private function restorePreparedStatementLimit(?mysqli $control = null): void
    {
        if ($this->originalPreparedStatementLimit === null) {
            return;
        }
        $replacement = $control === null ? self::openPreparedStatementControl($this->preparedStatementEndpoint) : null;
        $control ??= $replacement;
        FixtureCleanup::run(
            function () use ($control): void {
                $limit = $this->originalPreparedStatementLimit;
                $control->query('SET GLOBAL max_prepared_stmt_count = ' . $limit);
                $this->assertSame($limit, (int)$control->query('SELECT @@GLOBAL.max_prepared_stmt_count')->fetch_row()[0]);
                $this->originalPreparedStatementLimit = null;
                $this->preparedStatementEndpoint = null;
            },
            static fn () => $replacement?->close(),
        );
    }

    public function testStartupCompletionKeepsOneClaimThroughPartitionsAndTriggerInstallation(): void
    {
        $holder = new MigrationClaimHolder('journal-startup-test', false);
        $calls = 0;
        $this->assertSame(0, Migration::migrateUp(holder: $holder, afterRollout: function () use ($holder, &$calls): void {
            $calls++;
            $claim = MigrationClaim::current();
            $this->assertSame($holder->name, $claim?->holder);
            ChangeLogPartitions::ensureUnderClaim();
            JournalTriggerInstaller::apply();
            $this->assertEquals($claim, MigrationClaim::current(), 'The original claim must survive both steps');
        }));
        $this->assertSame(1, $calls);
        $this->assertNull(MigrationClaim::current());
        $this->assertCanonical();
    }

    public function testRepairsOnlyTheChangedTriggerAndRestoresTheCallersConnection(): void
    {
        JournalTriggerInstaller::apply();
        $file = $this->plan[0];
        Database::sql('DROP TRIGGER `' . $file->name . '`');
        Database::sql(str_replace('UTC_TIMESTAMP(6)', 'NOW(6)', $file->sql(ChangeLogDatabase::configuredName())));
        $before = self::ddlCounts();
        Database::useConnection(ChangeLogDatabase::CONNECTION_INDEX);
        JournalTriggerInstaller::apply();
        $this->assertSame(ChangeLogDatabase::CONNECTION_INDEX, Database::getCurrentIndex());
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $after = self::ddlCounts();
        $this->assertSame($before['Com_create_trigger'] + 1, $after['Com_create_trigger']);
        $this->assertSame($before['Com_drop_trigger'] + 1, $after['Com_drop_trigger']);
        $this->assertCanonical();
    }

    #[DataProvider('fileRefusals')]
    public function testInvalidFilesRefuseBeforeRepairingAnyLiveTrigger(string $kind): void
    {
        JournalTriggerInstaller::apply();
        $first = $this->plan[0];
        Database::sql('DROP TRIGGER `' . $first->name . '`');
        Database::sql(str_replace('UTC_TIMESTAMP(6)', 'NOW(6)', $first->sql(ChangeLogDatabase::configuredName())));
        $last = $this->plan[array_key_last($this->plan)];
        $filename = $this->path . '/' . $last->name . '.sql';
        $named = $last->name;
        if ($kind === 'missing') {
            unlink($filename);
        } elseif ($kind === 'extra') {
            $named = 'custom.sql';
            file_put_contents($this->path . '/' . $named, 'SELECT 1;');
        } elseif ($kind === 'future') {
            file_put_contents($filename, new JournalTriggerFile($last->name, $last->body, 999999, false)->content());
        } else {
            file_put_contents($filename, str_replace('UTC_TIMESTAMP(6)', 'NOW(6)', $last->content()));
        }
        $before = self::ddlCounts();
        $catalog = self::catalog();
        try {
            JournalTriggerInstaller::apply();
            $this->fail('A bad source must refuse before the first DROP/CREATE');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString($named, $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    /** @return iterable<string, array{string}> Full-preflight failures */
    public static function fileRefusals(): iterable
    {
        foreach (['missing', 'extra', 'future', 'body'] as $kind) {
            yield $kind => [$kind];
        }
    }

    public function testForeignTriggersAreNamedAndLeftUntouchedBeforeAnyDdl(): void
    {
        Database::sql('CREATE TRIGGER `foreign_one` AFTER INSERT ON `hilos_setting` FOR EACH ROW SET @foreign_one = 1');
        Database::sql('CREATE TRIGGER `foreign_two` AFTER DELETE ON `hilos_setting` FOR EACH ROW SET @foreign_two = 1');
        $before = self::ddlCounts();
        try {
            JournalTriggerInstaller::apply();
            $this->fail('Every trigger without a file must refuse startup');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('foreign_one', $e->getMessage());
            $this->assertStringContainsString('foreign_two', $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertCount(2, self::catalog());
    }

    public function testTheInventoryDoesNotAdoptTriggersFromTheJournalDatabase(): void
    {
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $this->createProbeObject('journal_database_probe',
            'CREATE TRIGGER ' . $database . '.`journal_database_probe` AFTER INSERT ON '
                . $database . '.`hilos_change_log_receipt` FOR EACH ROW SET @journal_database_probe = 1',
            'DROP TRIGGER ' . $database . '.`journal_database_probe`',
        );
        FixtureCleanup::run(function (): void {
            JournalTriggerInstaller::apply();
            $this->assertCanonical();
            Database::sql('SELECT COUNT(*) AS `count` FROM INFORMATION_SCHEMA.TRIGGERS'
                . ' WHERE TRIGGER_SCHEMA = ? AND TRIGGER_NAME = ?',
                [ChangeLogDatabase::configuredName(), 'journal_database_probe']);
            $this->assertSame(1, (int)Database::field('count'));
        }, fn () => $this->dropProbe('journal_database_probe'));
    }

    public function testTombstonesRemoveObsoleteTriggersAndThenRepeatWithoutDdl(): void
    {
        $files = JournalTriggerRenderer::tombstones('retired', Migration::getCurrentIndex());
        JournalTriggerFiles::write($files);
        Database::sql('CREATE TRIGGER `' . $files[0]->name . '` AFTER INSERT ON `hilos_setting` FOR EACH ROW SET @retired = 1');
        JournalTriggerInstaller::apply();
        $this->assertCanonical();
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts());
    }

    public function testCustomPreflightPreventsReplayingServiceDdlOnAReplacementSession(): void
    {
        $body = "BEGIN\n    DO 1;\nEND";
        $this->writeCustomTrigger('custom_probe', 'AFTER', $body);
        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $scope = new DatabaseFixtureScope(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $blocker = null;
        $observer = null;
        $asyncStarted = false;
        $catalogVerified = false;
        $connectionId = null;
        $catalog = null;
        FixtureCleanup::run(
            function () use ($primary, &$blocker, &$observer, &$asyncStarted, &$connectionId, &$catalog): void {
                Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
                $connectionId = (int)Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
                $catalog = self::catalog();
                $blocker = new mysqli($primary->host, $primary->user, $primary->password, $primary->database, $primary->port, $primary->socket);
                $observer = new mysqli($primary->host, $primary->user, $primary->password, $primary->database, $primary->port, $primary->socket);
                $blockerId = $blocker->thread_id;
                $blocker->query('LOCK TABLES `bot` READ');
                $observer->query('SET SESSION max_statement_time = 5');
                // Release the metadata lock only after MariaDB has cut the waiting test connection.
                $observer->query(<<<SQL
                    BEGIN NOT ATOMIC
                        DECLARE waiting BOOLEAN DEFAULT TRUE;
                        WHILE waiting DO
                            SELECT NOT EXISTS (
                                SELECT 1 FROM INFORMATION_SCHEMA.PROCESSLIST
                                WHERE ID = {$connectionId} AND STATE = 'Waiting for table metadata lock' AND INFO LIKE 'CREATE TRIGGER %'
                            ) INTO waiting;
                        END WHILE;
                        KILL CONNECTION {$connectionId};
                        WHILE EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.PROCESSLIST WHERE ID = {$connectionId}) DO
                            DO SLEEP(0.001);
                        END WHILE;
                        KILL CONNECTION {$blockerId};
                    END
                    SQL, MYSQLI_ASYNC);
                $asyncStarted = true;
                try {
                    JournalTriggerInstaller::apply();
                    $this->fail('A service CREATE must not be replayed after the preflight connection is cut');
                } catch (DatabaseException $e) {
                    $this->assertStringStartsWith('Journal trigger hilos_cl_bot_after_delete: ', $e->getMessage());
                    $this->assertInstanceOf(DatabaseException::class, $e->getPrevious());
                }
            },
            static function () use (&$observer, &$asyncStarted): void {
                if ($asyncStarted) {
                    $observer->reap_async_query();
                }
            },
            static function () use (&$observer): void {
                $observer?->close();
            },
            static function () use (&$blocker): void {
                $blocker?->close();
            },
            function () use (&$catalog, &$catalogVerified, &$connectionId): void {
                if ($catalog !== null) {
                    $this->assertSame($catalog, self::catalog());
                    $this->assertNotSame($connectionId, (int)Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
                    $catalogVerified = true;
                }
            },
            function () use ($scope, &$catalogVerified): void {
                $scope->restore($catalogVerified);
            },
        );

        JournalTriggerInstaller::apply();
        $this->assertCanonical(['custom_probe' => ['timing' => 'AFTER', 'body' => $body]]);
    }

    public function testSqlFailureAfterSomeCreatesLeavesASetThatTheNextStartCompletes(): void
    {
        JournalTriggerInstaller::apply();
        $binding = Database::getDatabase(DatabaseNames::PRIMARY);
        $snapshot = CustomTriggerWriteColumnSource::forWrite($binding);
        $this->assertInstanceOf(CustomTriggerWriteColumns::class, $snapshot);
        self::dropTriggers();
        CustomTriggerWriteColumnSource::allowOfflinePreparation();

        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $timeout = (int)Database::sql('SELECT @@SESSION.lock_wait_timeout AS timeout')->field('timeout');
        $blocker = new mysqli($primary->host, $primary->user, $primary->password, $primary->database, $primary->port, $primary->socket);
        FixtureCleanup::run(
            function () use ($blocker): void {
                // Earlier tables finish their DDL before the later table's metadata lock times out.
                Database::sql('SET SESSION lock_wait_timeout = 1');
                $blocker->query('LOCK TABLES `hilos_setting` READ');
                try {
                    JournalTriggerInstaller::apply();
                    $this->fail('The held table must refuse its trigger DDL');
                } catch (DatabaseException $e) {
                    $this->assertStringContainsString('hilos_cl_hilos_setting_after_delete', $e->getMessage());
                }
            },
            static fn () => $blocker->query('UNLOCK TABLES'),
            $blocker->close(...),
            static fn () => Database::sql('SET SESSION lock_wait_timeout = ' . $timeout),
        );
        $this->assertCount(18, self::catalog(), 'The six earlier tables must already have all three triggers');
        $this->assertSame([
            'bot' => 3,
            'hilos_contact' => 3,
            'hilos_contact_block' => 3,
            'hilos_identity' => 3,
            'hilos_moderation_rule' => 3,
            'hilos_second_factor' => 3,
        ], array_count_values(array_column(self::catalog(), 'EVENT_OBJECT_TABLE')));
        $this->assertVerificationRefused('Journal trigger hilos_cl_hilos_setting_after_delete: installed state differs from its file');
        CustomTriggerWriteColumnSource::prepareOfflineForWrite($binding);
        try {
            CustomTriggerWriteColumnSource::forWrite($binding);
            $this->fail('A failed installation must discard the previous confirmation');
        } catch (WriteNotAllowedException $failure) {
            $this->assertStringContainsString('installed triggers have not been verified', $failure->getMessage());
        }

        $tombstone = $this->path . '/retired_probe.sql';
        file_put_contents($tombstone, "-- valid from migration #1\nDROP TRIGGER IF EXISTS `retired_probe`;\n");
        $this->assertVerificationRefused(
            'Journal trigger hilos_cl_hilos_setting_after_delete: installed state differs from its file',
            beforeOfflineWrite: true,
        );
        unlink($tombstone);

        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $replacement = CustomTriggerWriteColumnSource::forWrite($binding);
        $this->assertInstanceOf(CustomTriggerWriteColumns::class, $replacement);
        $this->assertNotSame($snapshot, $replacement);
        $after = self::ddlCounts();
        $this->assertSame($before['Com_drop_trigger'], $after['Com_drop_trigger']);
        $this->assertSame($before['Com_create_trigger'] + 6, $after['Com_create_trigger']);
        $this->assertSame([], JournalTriggerInstaller::verifyWithDeliveryKeys()[0]);
        $this->assertSame($after, self::ddlCounts());
        $this->assertCanonical();
    }

    #[DataProvider('incompatibleDdl')]
    public function testMigrationJournalsDmlBeforeIncompatibleDdlAndInstallsTheNewFiles(bool $rename): void
    {
        $this->prepareProbe();
        $table = self::PROBE_TABLE;
        $columns = ['id' => false, 'value' => false];
        if ($rename) {
            $columns['replacement'] = true;
        }
        $placements = ['id' => new JournalColumnPlacement(JournalColumnMode::RECORD_KEY)];
        foreach (array_keys($columns) as $column) {
            $placements[$column] ??= new JournalColumnPlacement(JournalColumnMode::VALUE);
        }
        // Files for the post-migration schema are shipped before the rollout begins.
        JournalTriggerFiles::write(JournalTriggerRenderer::render(
            new LiveTableSchema($table, $columns, array_fill_keys(array_keys($columns), 'int'), [],
                ['id'], ['PRIMARY' => ['id']], []),
            $placements,
            new JournalTriggerColumnTypes([]),
            $this->fixtureMigration,
        ));
        $ddl = $rename ? 'RENAME COLUMN `obsolete` TO `replacement`' : 'DROP COLUMN `obsolete`';
        $this->writeProbeMigration("UPDATE `{$table}` SET `value` = 11, `obsolete` = 21 WHERE `id` = 1;\n"
            . "ALTER TABLE `{$table}` {$ddl};\n");
        $this->mountProbe($rename ? JournalStartupRenamedEntity::class : JournalStartupEntity::class);
        $this->assertSame(1, Migration::migrateUp(afterRollout: function (): void {
            $this->assertNotNull(MigrationClaim::current());
            ChangeLogPartitions::ensureUnderClaim();
            JournalTriggerInstaller::apply();
        }));
        $this->assertNull(MigrationClaim::current());
        $assignments = ['`value` = 12'];
        if ($rename) {
            $assignments[] = '`replacement` = 22';
        }
        Database::sql('UPDATE `' . $table . '` SET ' . implode(', ', $assignments) . ' WHERE `id` = 1');
        $database = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql('SELECT l.`mutation_type` FROM ' . $database . '.`hilos_change_log` l JOIN '
            . $database . '.`hilos_change_log_table` t ON t.`id` = l.`table_id` WHERE t.`name` = ? ORDER BY l.`id`', [$table]);
        $this->assertSame(['create', 'update', 'update'], array_column(Database::rows(), 'mutation_type'));
        Database::sql('SELECT f.`name`, c.`old_value`, c.`new_value` FROM ' . $database . '.`hilos_change_log_change` c JOIN '
            . $database . '.`hilos_change_log_field` f ON f.`id` = c.`field_id` JOIN '
            . $database . '.`hilos_change_log_table` t ON t.`id` = f.`table_id` WHERE t.`name` = ? ORDER BY c.`id`', [$table]);
        $changes = Database::rows();
        $this->assertContains(['name' => 'obsolete', 'old_value' => '20', 'new_value' => '21'], $changes);
        $this->assertContains(['name' => 'value', 'old_value' => '11', 'new_value' => '12'], $changes);
        if ($rename) {
            $this->assertContains(['name' => 'replacement', 'old_value' => '21', 'new_value' => '22'], $changes);
        }
        $before = self::ddlCounts();
        JournalTriggerInstaller::apply();
        $this->assertSame($before, self::ddlCounts());
    }

    /** @return iterable<string, array{bool}> Two incompatible column changes */
    public static function incompatibleDdl(): iterable
    {
        yield 'drop' => [false];
        yield 'rename' => [true];
    }

    public function testDmlAfterAnIncompatibleDdlFailsTheMigrationWithoutDisablingTheJournal(): void
    {
        $this->prepareProbe();
        $table = self::PROBE_TABLE;
        $this->writeProbeMigration("ALTER TABLE `{$table}` DROP COLUMN `obsolete`;\n"
            . "UPDATE `{$table}` SET `value` = 12 WHERE `id` = 1;\n");
        $before = self::ddlCounts();
        $calls = 0;
        try {
            Migration::migrateUp(afterRollout: static function () use (&$calls): void {
                $calls++;
            });
            $this->fail('The old trigger must refuse a write referring to its deleted column');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString('Migration ' . $this->fixtureMigration . ' failed', $e->getMessage());
            $this->assertStringContainsString('obsolete', $e->getMessage());
        }
        $this->assertSame(0, $calls);
        $this->assertNull(MigrationClaim::current());
        $this->assertSame($before, self::ddlCounts());
        Database::sql('SELECT `failed` FROM `migration` WHERE `index` = ?', [$this->fixtureMigration]);
        $this->assertSame(1, (int)Database::field('failed'));
        Database::sql('SELECT `value` FROM `' . $table . '` WHERE `id` = 1');
        $this->assertSame(10, (int)Database::field('value'));
    }

    /**
     * @param class-string<Entity> $entityClass Probe Entity matching the fixture schema
     * @param string $columns Probe column and key declarations
     * @param ?string $beforeEvent Event for a BEFORE trigger on the probe itself, or null for a separate subject
     * @param string $beforeValue SQL expression assigned to value by the probe's own BEFORE trigger
     */
    private function prepareOrmProbe(
        string $entityClass,
        string $columns,
        ?string $beforeEvent = null,
        string $beforeValue = '42',
    ): void {
        $table = self::PROBE_TABLE;
        $this->createProbeObject($table, "CREATE TABLE `{$table}` ({$columns}) ENGINE=InnoDB", "DROP TABLE `{$table}`");
        $this->mountProbe($entityClass);
        JournalTriggerFiles::write(JournalTriggerGenerator::plan());
        if ($beforeEvent === null) {
            $this->createProbeObject(self::WRITE_TARGET, 'CREATE TABLE `' . self::WRITE_TARGET . '` (`id` INT PRIMARY KEY) ENGINE=InnoDB',
                'DROP TABLE `' . self::WRITE_TARGET . '`');
            $this->writeCustomTrigger(
                'custom_probe',
                'BEFORE',
                "BEGIN\n    UPDATE `{$table}` SET value = 42 WHERE id = NEW.id;\nEND",
                self::WRITE_TARGET,
                ["-- writes {$table}: value"],
            );
        } else {
            $this->writeCustomTrigger(
                'custom_probe',
                'BEFORE',
                "BEGIN\n    SET NEW.value = {$beforeValue};\nEND",
                $table,
                ["-- writes {$table}: value"],
                event: $beforeEvent,
            );
        }
        JournalTriggerInstaller::apply();
        TruthSourceRegistry::register(JournalStartupObjects::COLLECTION_KEY, TruthSourceKeys::all(), self::PROBE_OWNER);
        HilosFacade::$sr = new SignalRouter();
    }

    /**
     * @param string $id Expected key, including every primary key part
     * @param array<string, int|null> $row Full independently read row
     */
    private function assertProbeCreated(string $id, array $row): void
    {
        $frames = self::drainProbeFrames();
        $this->assertCount(1, $frames);
        $this->assertSame(SignalConstants::DB_SYNC_CREATED, $frames[0]->signalName->getName());
        $data = $frames[0]->data;
        $this->assertInstanceOf(DbSyncCreatedSignalData::class, $data);
        $this->assertSame($id, $data->idString);
        $this->assertSame($row, $data->row);
    }

    /** @param Closure $write Ordinary save or sync with an explicit trigger-owned column */
    private function assertTriggerOwnedColumnRefuses(Closure $write): void
    {
        $before = self::dmlCounts();
        try {
            $write();
            $this->fail('The ORM must refuse an explicit write to the trigger-owned value');
        } catch (TriggerOwnedColumnException $failure) {
            $this->assertStringContainsString(self::PROBE_TABLE . '.value', $failure->getMessage());
        }
        $this->assertSame($before, self::dmlCounts());
        $this->assertSame([], self::drainProbeFrames());
    }

    /** @return list<SignalDTO> Queued DB sync frames for the probe collection */
    private static function drainProbeFrames(): array
    {
        $frames = [];
        while (($frame = HilosFacade::$sr?->getNextQueuedSignal()) !== null) {
            if ($frame->data instanceof DbSyncSignalDataInterface
                && $frame->data->collectionKey === JournalStartupObjects::COLLECTION_KEY) {
                $frames[] = $frame;
            }
        }
        return $frames;
    }

    /** @return list<array<string, int|null>> Physical probe rows independently of the Entity and Object */
    private static function storedProbeRows(): array
    {
        Database::sql('SELECT * FROM `' . self::PROBE_TABLE . '`');
        return array_map(
            static fn (array $row): array => array_map(static fn ($value): ?int => $value === null ? null : (int)$value, $row),
            Database::rows(),
        );
    }

    private function prepareProbe(): void
    {
        $this->fixtureMigration = Migration::getCurrentIndex() + 1;
        $this->createProbeObject(self::PROBE_TABLE, 'CREATE TABLE `' . self::PROBE_TABLE . '` '
            . '(`id` INT NOT NULL PRIMARY KEY, `value` INT NOT NULL, `obsolete` INT NULL) ENGINE=InnoDB', 'DROP TABLE `' . self::PROBE_TABLE . '`');
        $this->mountProbe(JournalStartupOldEntity::class);
        JournalTriggerFiles::write(JournalTriggerGenerator::plan());
        JournalTriggerInstaller::apply();
        Database::sql('INSERT INTO `' . self::PROBE_TABLE . '` (`id`, `value`, `obsolete`) VALUES (1, 10, 20)');
    }

    /**
     * @param class-string<Entity> $entityClass Fixture Entity matching the schema
     * @return JournalStartupDbContext Fixture context for mounting additional tables
     */
    private function mountProbe(string $entityClass): JournalStartupDbContext
    {
        $context = new JournalStartupDbContext();
        $context->entities = $this->originalContext->getMountedEntities();
        $context->entities[JournalStartupObjects::COLLECTION_KEY] = $entityClass;
        HilosFacade::$db = $context;
        return $context;
    }

    /** @param string $sql Fixture migration SQL */
    private function writeProbeMigration(string $sql): void
    {
        mkdir($this->path . '/Schema');
        file_put_contents($this->path . '/Schema/' . $this->fixtureMigration . '_probe.sql', $sql);
        Migration::setMigrationListPath($this->path);
    }

    /** Creates an isolated subject and target for direct row writes. */
    private function createCustomWriteTables(): void
    {
        $this->createProbeObject(self::PROBE_TABLE, 'CREATE TABLE `' . self::PROBE_TABLE . '` (`id` INT PRIMARY KEY, `value` INT, `note` INT)',
            'DROP TABLE `' . self::PROBE_TABLE . '`');
        $this->createProbeObject(self::WRITE_TARGET, 'CREATE TABLE `' . self::WRITE_TARGET . '` (`id` INT PRIMARY KEY, `value` INT)',
            'DROP TABLE `' . self::WRITE_TARGET . '`');
    }

    /** Installs a source UPDATE, a BEFORE patch and an AFTER writer on its target. */
    private function installNestedAttributionFixture(): void
    {
        $table = self::PROBE_TABLE;
        $source = self::WRITE_TARGET;
        $leaf = self::NESTED_TARGET;
        $this->createProbeObject(
            $table,
            "CREATE TABLE `{$table}` (id INT PRIMARY KEY, value INT NOT NULL, note INT,"
                . ' CONSTRAINT probe_value_limit CHECK (id <> 2 OR value < 20)) ENGINE=InnoDB',
            "DROP TABLE `{$table}`",
        );
        foreach ([$source, $leaf] as $probe) {
            $this->createProbeObject(
                $probe,
                "CREATE TABLE `{$probe}` (id INT PRIMARY KEY, value INT NOT NULL) ENGINE=InnoDB",
                "DROP TABLE `{$probe}`",
            );
        }
        $this->mountProbe(JournalStartupEditableEntity::class)->entities[$leaf] = JournalStartupNestedTargetEntity::class;
        $this->writeCustomTrigger('SourceTouch', 'AFTER', <<<SQL
            BEGIN
                UPDATE `{$table}` SET value = NEW.value WHERE id BETWEEN NEW.id AND NEW.id + 2;
                UPDATE `{$table}` SET note = NEW.value + 100 WHERE id = NEW.id + 1;
            END
            SQL, $source, ["-- writes {$table}: value, note"]);
        $this->writeCustomTrigger('BeforePatch', 'BEFORE', <<<'SQL'
            BEGIN
                IF NEW.id = 1 AND NEW.value <> OLD.value THEN
                    SET NEW.value = NEW.value + 1;
                    SET NEW.note = NEW.value + 10;
                ELSEIF NEW.id = 2 AND NEW.value = 20 THEN
                    SET NEW.note = 99;
                END IF;
            END
            SQL, $table, ["-- writes {$table}: value, note"], event: 'UPDATE');
        $this->writeCustomTrigger('AfterNest', 'AFTER', <<<SQL
            BEGIN
                IF NEW.value <> OLD.value THEN
                    UPDATE `{$leaf}` SET value = NEW.value WHERE id = NEW.id;
                END IF;
            END
            SQL, $table, ["-- writes {$leaf}: value"], event: 'UPDATE');
        JournalTriggerFiles::write(JournalTriggerGenerator::plan());
        JournalTriggerInstaller::apply();
        Database::sql("INSERT INTO `{$table}` (id, value, note) VALUES (1, 0, 0), (2, 0, 0), (3, 10, 0)");
        Database::sql("INSERT INTO `{$leaf}` (id, value) VALUES (1, 0), (2, 0), (3, 0)");
    }

    /**
     * @param array{string, string, string} $thirdRow Expected id, value and note of the third row
     * @param string $thirdLeafValue Expected value of the third leaf
     */
    private function assertNestedAttributionRows(array $thirdRow, string $thirdLeafValue): void
    {
        $table = self::PROBE_TABLE;
        $source = self::WRITE_TARGET;
        $leaf = self::NESTED_TARGET;
        $this->assertSame([], Database::sql("SELECT id FROM `{$source}`")->rows());
        $this->assertSame(
            [['1', '0', '0'], ['2', '0', '0'], $thirdRow],
            array_map(array_values(...), Database::sql("SELECT id, value, note FROM `{$table}` ORDER BY id")->rows()),
        );
        $this->assertSame(
            [['1', '0'], ['2', '0'], ['3', $thirdLeafValue]],
            array_map(array_values(...), Database::sql("SELECT id, value FROM `{$leaf}` ORDER BY id")->rows()),
        );
    }

    /**
     * Reads the physical keys and includes any unexpected update entry with no field fact.
     *
     * @return list<array> Table, record key, field, previous value, stored value and writer
     */
    private static function nestedAttributionFacts(): array
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        return array_map(array_values(...), Database::sql(
            "SELECT t.name, e.record_key, f.name AS field, c.old_value, c.new_value, c.custom_trigger_name"
            . " FROM {$journal}.`hilos_change_log` e JOIN {$journal}.`hilos_change_log_table` t ON t.id = e.table_id"
            . " LEFT JOIN {$journal}.`hilos_change_log_change` c ON c.log_id = e.id"
            . " LEFT JOIN {$journal}.`hilos_change_log_field` f ON f.id = c.field_id"
            . " WHERE t.name IN (?, ?) AND e.mutation_type = 'update' ORDER BY t.name, e.record_key, f.name, e.id, c.id",
            [self::PROBE_TABLE, self::NESTED_TARGET],
        )->rows());
    }

    /**
     * @param string $name Trigger name and file stem
     * @param string $timing Trigger timing
     * @param string $body Compound SQL body without the statement terminator
     * @param string $table Subject table
     * @param list<string> $declarations Direct-write header lines
     * @param int $validFrom First migration level for the trigger file
     * @param string $event Trigger event
     */
    private function writeCustomTrigger(
        string $name,
        string $timing,
        string $body,
        string $table = 'hilos_setting',
        array $declarations = [],
        int $validFrom = 0,
        string $event = 'INSERT',
    ): void {
        file_put_contents(
            $this->path . '/' . $name . '.sql',
            implode("\n", [
                "-- valid from migration #{$validFrom}",
                ...$declarations,
                "CREATE TRIGGER `{$name}` {$timing} {$event} ON `{$table}`",
                "FOR EACH ROW {$body};\n",
            ]),
        );
    }

    /**
     * @param string $update Fixture UPDATE including its terminator
     * @param string $trigger Exact fixture writer name
     * @param string $table Exact target table
     * @param string $columns Comma-separated field names from the statement
     * @return string Expected effective compound statement in the catalog
     */
    private static function expectedScopedUpdate(string $update, string $trigger, string $table, string $columns): string
    {
        return <<<SQL
            BEGIN
                    DECLARE hilos_cl_local_0_saved LONGTEXT DEFAULT @hilos_cl_custom_update;
                    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN
                        SET @hilos_cl_custom_update = hilos_cl_local_0_saved;
                        RESIGNAL;
                    END;
                    SET @hilos_cl_custom_update = JSON_OBJECT('schema', DATABASE(), 'table', '{$table}', 'name', '{$trigger}', 'columns', '{$columns}');
                    {$update}
                    SET @hilos_cl_custom_update = hilos_cl_local_0_saved;
                END;
            SQL;
    }

    /** @param array<string, array{table?: string, timing: string, body: string}> $customTriggers Expected custom triggers by name */
    private function assertCanonical(array $customTriggers = []): void
    {
        $rows = array_column(self::catalog(), null, 'TRIGGER_NAME');
        $this->assertCount(count($this->plan) + count($customTriggers), $rows);
        foreach ($this->plan as $file) {
            $this->assertTrue($file->matches($rows[$file->name], ChangeLogDatabase::configuredName()), $file->name);
        }
        foreach ($customTriggers as $name => $trigger) {
            $this->assertArrayHasKey($name, $rows);
            $this->assertSame($trigger['table'] ?? 'hilos_setting', $rows[$name]['EVENT_OBJECT_TABLE']);
            $this->assertSame('INSERT', $rows[$name]['EVENT_MANIPULATION']);
            $this->assertSame($trigger['timing'], $rows[$name]['ACTION_TIMING']);
            $this->assertSame($trigger['body'], $rows[$name]['ACTION_STATEMENT']);
        }
    }

    /**
     * @param string $message Expected verification problem
     * @param bool $beforeOfflineWrite Whether to exercise the offline preparation path
     */
    private function assertVerificationRefused(string $message, bool $beforeOfflineWrite = false): void
    {
        $catalog = self::catalog();
        $before = self::ddlCounts();
        try {
            JournalTriggerInstaller::verifyWithDeliveryKeys(beforeOfflineWrite: $beforeOfflineWrite);
            $this->fail('Verification must refuse the inconsistent trigger set');
        } catch (DatabaseException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame($before, self::ddlCounts());
        $this->assertSame($catalog, self::catalog());
    }

    /** @return list<array<string, mixed>> Primary database trigger metadata */
    private static function catalog(): array
    {
        Database::sql('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT, DEFINER,'
            . ' SQL_MODE, CHARACTER_SET_CLIENT'
            . ' FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME');
        return Database::rows();
    }

    private static function dropTriggers(): void
    {
        foreach (self::catalog() as $row) {
            Database::sql('DROP TRIGGER `' . $row['TRIGGER_NAME'] . '`');
        }
    }

    /** @return array<string, int> Session trigger DDL counters, independent of timestamps */
    private static function ddlCounts(): array
    {
        Database::sql("SHOW SESSION STATUS WHERE Variable_name IN ('Com_create_trigger', 'Com_drop_trigger')");
        return array_map(intval(...), array_column(Database::rows(), 'Value', 'Variable_name'));
    }

    /** @return array<string, int> DML statement counts of the primary session used for the ORM save */
    private static function dmlCounts(): array
    {
        $rows = Database::sql(
            "SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert', 'Com_update')",
            tryReconnect: false,
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();
        return array_map(intval(...), array_column($rows, 'Value', 'Variable_name'));
    }
}

/** Supplies the fixture's mounted metadata without replacing any production Entity chain. */
final class JournalStartupDbContext extends HilosDbContext
{
    /** @var array<string, class-string<Entity>> Mounted fixture and project Entity map */
    public array $entities = [];

    /** @return array<string, class-string<Entity>> Fixture's current schema declarations */
    public function getMountedEntities(): array
    {
        return $this->entities;
    }
}

class JournalStartupEntity extends Entity
{
    public const string _table = 'hilos_trigger_startup_probe';
    public const bool _journaled = true;
    public const string _primary = 'id';
    public const array _columns = ['id', 'value'];
    public const array _types = ['id' => PhpType::INTEGER->value, 'value' => PhpType::INTEGER->value];
    public const array _pii = [];
    public const array _piiNotPersonal = ['id', 'value'];

    public int $id;
    public int $value;
}

final class JournalStartupNestedTargetEntity extends JournalStartupEntity
{
    public const string _table = 'hilos_trigger_startup_nested_target';
}

class JournalStartupEditableEntity extends JournalStartupEntity
{
    public const array _columns = ['id', 'value', 'note'];
    public const array _types = [...parent::_types, 'note' => PhpType::INTEGER->value];
    public const array _piiNotPersonal = ['id', 'value', 'note'];

    public ?int $note;
}

final class JournalStartupAttributionEntity extends JournalStartupEditableEntity
{
    public const array _pii = ['note' => AnonymizationStrategy::NULLIFY];
    public const array _piiNotPersonal = ['id', 'value'];
}

final class JournalStartupRankedEntity extends JournalStartupEditableEntity
{
    public const array _columns = [...parent::_columns, 'rank'];
    public const array _types = [...parent::_types, 'rank' => PhpType::INTEGER->value];
    public const array _piiNotPersonal = [...parent::_piiNotPersonal, 'rank'];

    public int $rank;
}

final class JournalStartupAutoIncrementEntity extends Entity
{
    public const string _table = JournalStartupEditableEntity::_table;
    public const bool _journaled = true;
    public const string _primary = 'id';
    public const array _columns = JournalStartupEditableEntity::_columns;
    public const array _types = JournalStartupEditableEntity::_types;
    public const array _pii = [];
    public const array _piiNotPersonal = JournalStartupEditableEntity::_piiNotPersonal;

    public ?int $id = null;
    public int $value;
    public ?int $note;
}

class JournalStartupCompositeEntity extends Entity
{
    public const string _table = JournalStartupEntity::_table;
    public const bool _journaled = true;
    public const array _primary = ['id', 'part'];
    public const array _columns = ['id', 'part', 'value'];
    public const array _types = ['id' => PhpType::INTEGER->value, 'part' => PhpType::INTEGER->value, 'value' => PhpType::INTEGER->value];
    public const array _pii = [];
    public const array _piiNotPersonal = ['id', 'part', 'value'];

    public int $id;
    public int $part;
    public int $value;
}

final class JournalStartupEditableCompositeEntity extends JournalStartupCompositeEntity
{
    public const array _columns = [...parent::_columns, 'note'];
    public const array _types = [...parent::_types, 'note' => PhpType::INTEGER->value];
    public const array _piiNotPersonal = [...parent::_piiNotPersonal, 'note'];

    public ?int $note;
}

final class JournalStartupOldEntity extends JournalStartupEntity
{
    public const array _columns = ['id', 'value', 'obsolete'];
    public const array _types = [...parent::_types, 'obsolete' => PhpType::INTEGER->value];
    public const array _piiNotPersonal = ['id', 'value', 'obsolete'];

    public ?int $obsolete = null;
}

final class JournalStartupRenamedEntity extends JournalStartupEntity
{
    public const array _columns = ['id', 'value', 'replacement'];
    public const array _types = [...parent::_types, 'replacement' => PhpType::INTEGER->value];
    public const array _piiNotPersonal = ['id', 'value', 'replacement'];

    public ?int $replacement = null;
}

/** @extends Object_<Entity> */
final class JournalStartupObject extends Object_
{
    public const string ENTITY_CLASS = JournalStartupEntity::class;
    public const string OBJECT_COLLECTION_CLASS = JournalStartupObjects::class;
}

/** @extends Object_<JournalStartupRankedEntity> */
final class JournalStartupRankedObject extends Object_
{
    public const string ENTITY_CLASS = JournalStartupRankedEntity::class;
    public const string OBJECT_COLLECTION_CLASS = JournalStartupObjects::class;

    /** @param int $rank Rank to save through the targeted write boundary */
    public function writeRank(int $rank): void
    {
        AccountMergeRowWrite::raw($this, function (?AccountMergeFenceSnapshot $fence) use ($rank): void {
            $before = $this->entitySync->toArray();
            DbWriteGuard::guardItemWrite(static::getCollectionKey(), $this->getIdString(), $this->touchedSetKeys(...), TruthSourceOperation::Update);

            $table = $this->entity::getSqlTableName();
            $index = $this->entity::getDatabase()->connectionIndex;
            Database::sql("UPDATE {$table} SET `rank` = ? WHERE `id` = ?", [$rank, $this->entity->id], index: $index);
            if (Database::affectedRows($index) !== 1) {
                return;
            }

            $this->entity->rank = $rank;
            $this->completeRawWrite($before, $fence);
        });
    }
}

/** @extends Objects<JournalStartupObject> */
final class JournalStartupObjects extends Objects
{
    public const string OBJECT_CLASS = JournalStartupObject::class;
    public const string COLLECTION_KEY = 'startupProbe';
}
