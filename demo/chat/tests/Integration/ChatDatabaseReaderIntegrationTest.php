<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Database\Settings\SettingsCatalog;
use Demo\Chat\Hilos;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Feature\Exception\IncompleteFeatureActivationException;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\SqlConnection\UnknownDatabaseException;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Fs\Context\FsContext;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Fixtures\FixtureCleanup;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/** The shared reader leaves a failed two-slot bootstrap as it found it. */
final class ChatDatabaseReaderIntegrationTest extends IntegrationTestCase
{
    /**
     * @param bool $cached Whether the incoming accessor has already read its catalog
     * @param bool $incomplete Whether the temporary application has no configured directories
     */
    #[DataProvider('temporaryFacadeExits')]
    public function testTemporaryFacadeReturnsTheIncomingSettingsCache(bool $cached, bool $incomplete): void
    {
        $previousDb = Hilos::$db;
        $previousSetting = Hilos::$setting;
        $previousFs = Hilos::$fs;
        $envKey = EnvConstants::LOG_INDEX_PUSH_INTERVAL_MS->name;
        $previousEnv = getenv($envKey);
        $setting = new SettingsAccessor(SettingsCatalog::class);
        $cache = new ReflectionProperty(SettingsAccessor::class, 'catalogCache');
        $key = LogSettingsCatalog::INDEX_PUSH_INTERVAL_MS;
        FixtureCleanup::run(
            static function () use ($setting, $cache, $envKey, $key, $cached, $incomplete): void {
                Hilos::$db = null;
                Hilos::$setting = $setting;
                if ($incomplete) {
                    Hilos::$fs = new class extends FsContext {
                        public function configure(): void
                        {
                        }
                    };
                }
                putenv($envKey . '=6100');
                if ($cached) {
                    self::assertSame(6100, $setting->defaultValueFor($key));
                }
                $incomingCache = $cache->getValue($setting);
                $context = [Hilos::$db, Hilos::$rt, Hilos::$browser, Hilos::$sr, Hilos::$table, Hilos::$fs];
                putenv($envKey . '=7100');

                $reader = new ChatDatabaseReader();
                FixtureCleanup::run(
                    static function () use ($reader, $incomplete): void {
                        try {
                            $reader->open();
                            self::assertFalse($incomplete, 'The fixture with incomplete filesystem setup must fail');
                            self::assertNotNull(Hilos::$db);
                        } catch (IncompleteFeatureActivationException $failure) {
                            self::assertTrue($incomplete);
                            self::assertStringContainsString('configures none', $failure->getMessage());
                        }
                    },
                    $reader->restore(...),
                );

                self::assertSame($context, [Hilos::$db, Hilos::$rt, Hilos::$browser, Hilos::$sr, Hilos::$table, Hilos::$fs]);
                self::assertSame($setting, Hilos::$setting);
                self::assertSame($incomingCache, $cache->getValue($setting));
                putenv($envKey . '=6100');
                self::assertSame(6100, $setting->defaultValueFor($key));
            },
            static fn () => putenv($previousEnv === false ? $envKey : $envKey . '=' . $previousEnv),
            static fn () => Hilos::$fs = $previousFs,
            static fn () => Hilos::$setting = $previousSetting,
            static fn () => Hilos::$db = $previousDb,
        );
    }

    /** @return iterable<string, array{bool, bool}> Cache states and temporary application exits */
    public static function temporaryFacadeExits(): iterable
    {
        yield 'empty cache, normal close' => [false, false];
        yield 'empty cache, late failure' => [false, true];
        yield 'populated cache, normal close' => [true, false];
        yield 'populated cache, late failure' => [true, true];
    }

    /** A schema read can fail after reading a valid table even though both incoming links are ready. */
    public function testWarmSchemaReadRestoresTheHeldSlotsAndReadyReaderKeepsThem(): void
    {
        $pair = new ChatDatabasePair();
        FixtureCleanup::run(
            function () use ($pair): void {
                $pair->open();
                Database::sql('CREATE TABLE reader_first (id INT NOT NULL PRIMARY KEY)');
                Database::sql('CREATE TABLE reader_view_source (id INT NOT NULL PRIMARY KEY)');
                Database::sql('CREATE VIEW reader_z_view AS SELECT id FROM reader_view_source');
                Database::sql('DROP TABLE reader_view_source');
                $this->assertWarmSchemaReadRestored();
                Database::sql('DROP VIEW reader_z_view', index: DatabaseConnectionDefaults::PRIMARY_INDEX);
                Schema::initialize(DatabaseConnectionDefaults::PRIMARY_INDEX);
                $this->assertReadyReaderKeepsSlots();
            },
            $pair->close(...),
            $pair->close(...),
        );
    }

    /** Confirms that the failed partial schema read leaves the incoming result and caches intact. */
    private function assertWarmSchemaReadRestored(): void
    {
        $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $journal = ChangeLogDatabase::CONNECTION_INDEX;
        Database::registerDatabase('reader_warm', $primary);
        Database::useConnection($journal);
        $binding = Database::getDatabase('reader_warm');
        $configs = [Database::getConnectionConfig($primary), Database::getConnectionConfig($journal)];
        $journalId = Database::sql('SELECT CONNECTION_ID() AS id', index: $journal)->field('id');
        $result = Database::sql('SELECT CONNECTION_ID() AS id, 1 AS marker UNION ALL SELECT CONNECTION_ID(), 2', index: $primary)->first();
        $primaryId = $result->row()['id'];
        $tables = Schema::getTables($primary);
        $context = [Hilos::$db, Hilos::$rt, Hilos::$browser, Hilos::$sr, Hilos::$table, Hilos::appClass()];
        $reader = new ChatDatabaseReader();
        FixtureCleanup::run(
            function () use ($reader): void {
                try {
                    $reader->open(initHilos: false);
                    self::fail('The schema read must report the view whose source table is gone');
                } catch (DatabaseException $failure) {
                    self::assertStringContainsString('reader_z_view', $failure->getMessage());
                }
            },
            $reader->restore(...),
        );
        self::assertSame($context, [Hilos::$db, Hilos::$rt, Hilos::$browser, Hilos::$sr, Hilos::$table, Hilos::appClass()]);
        self::assertFalse(Schema::isInitialized($primary));
        self::assertSame($tables, Schema::getTables($primary));
        self::assertSame($journal, Database::getCurrentIndex());
        self::assertSame($configs, [Database::getConnectionConfig($primary), Database::getConnectionConfig($journal)]);
        self::assertSame($binding, Database::getDatabase('reader_warm'));
        self::assertSame($result, Database::getCachedResultSet($primary));
        self::assertEquals(['id' => $primaryId, 'marker' => 2], $result->row());
        self::assertSame($primaryId, Database::sql('SELECT CONNECTION_ID() AS id', index: $primary)->field('id'));
        self::assertSame($journalId, Database::sql('SELECT CONNECTION_ID() AS id', index: $journal)->field('id'));
    }

    /** A ready reader only selects the primary, then returns the caller's selector. */
    private function assertReadyReaderKeepsSlots(): void
    {
        $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $journal = ChangeLogDatabase::CONNECTION_INDEX;
        $result = Database::sql('SELECT CONNECTION_ID() AS id UNION ALL SELECT CONNECTION_ID()', index: $primary)->first();
        $primaryId = $result->row()['id'];
        $journalId = Database::sql('SELECT CONNECTION_ID() AS id', index: $journal)->field('id');
        $tables = Schema::getTables($primary);
        $reader = new ChatDatabaseReader();
        FixtureCleanup::run(
            static function () use ($reader, $primary, $tables, $result, $primaryId): void {
                $reader->open(initHilos: false);
                self::assertSame($primary, Database::getCurrentIndex());
                self::assertSame($tables, Schema::getTables($primary));
                self::assertSame($result, Database::getCachedResultSet($primary));
                self::assertSame(['id' => $primaryId], $result->row());
            },
            $reader->restore(...),
        );
        self::assertSame($journal, Database::getCurrentIndex());
        self::assertSame($primaryId, Database::sql('SELECT CONNECTION_ID() AS id', index: $primary)->field('id'));
        self::assertSame($journalId, Database::sql('SELECT CONNECTION_ID() AS id', index: $journal)->field('id'));
    }

    /** @param bool $warm Whether the reader inherits a live primary and a closed journal slot */
    #[DataProvider('incomingConnections')]
    public function testMissingJournalRestoresTheIncomingConnectionsAndContext(bool $warm): void
    {
        $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $journal = ChangeLogDatabase::CONNECTION_INDEX;
        $config = Database::getConnectionConfig($primary);
        $password = $this->rootPassword();
        $database = 'hilos-chat-reader-' . bin2hex(random_bytes(6));
        $identifier = ChangeLogDatabase::identifier($database);
        $control = new mysqli($config->host, 'root', $password, 'information_schema', $config->port, $config->socket);
        $acquired = false;
        $env = [
            EnvConstants::DB_DATABASE->name => $database,
            EnvConstants::DB_USERNAME->name => 'root',
            EnvConstants::DB_PASSWORD->name => $password,
        ];

        $steps = [
            function () use ($control, $identifier, $primary, $journal, $warm, $env, $database, &$acquired): void {
                $control->query('CREATE DATABASE ' . $identifier . ' ' . DatabaseConnectionDefaults::createDatabaseCharsetClause());
                $acquired = true;
                foreach ($env as $name => $value) {
                    putenv($name . '=' . $value);
                }
                DatabaseFixtureScope::run(fn () => $this->assertFailedOpenRestored($warm, $database), $primary, $journal);
            },
        ];
        foreach (array_keys($env) as $name) {
            $value = getenv($name);
            $steps[] = static fn () => putenv($value === false ? $name : $name . '=' . $value);
        }
        $steps[] = static function () use ($control, $identifier, &$acquired): void {
            if ($acquired) {
                $control->query('DROP DATABASE ' . $identifier);
            }
        };
        $steps[] = $control->close(...);
        FixtureCleanup::run(...$steps);
    }

    /** @return iterable<string, array{bool}> Incoming physical states */
    public static function incomingConnections(): iterable
    {
        yield 'cold' => [false];
        yield 'warm' => [true];
    }

    /**
     * @param bool $warm Whether an incoming primary and a configured journal belong to the caller
     * @param string $database Newly created primary whose journal is missing
     */
    private function assertFailedOpenRestored(bool $warm, string $database): void
    {
        $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $journal = ChangeLogDatabase::CONNECTION_INDEX;
        $alias = 'reader_fixture';
        if ($warm) {
            Database::connect($primary);
            Database::registerDatabase($alias, $primary);
            Database::useConnection($journal);
            $binding = Database::getDatabase($alias);
            $connection = Database::sql('SELECT CONNECTION_ID() AS id', index: $primary)->field('id');
            $journalConfig = Database::getConnectionConfig($journal);
        } else {
            new ReflectionProperty(Database::class, 'configurations')->setValue(null, []);
            new ReflectionProperty(Database::class, 'databaseBindings')->setValue(null, []);
        }
        $indices = Database::getConfiguredIndices();
        $index = Database::getCurrentIndex();
        $context = [Hilos::$db, Hilos::$rt, Hilos::$browser, Hilos::$sr, Hilos::appClass()];
        $reader = new ChatDatabaseReader();
        FixtureCleanup::run(
            function () use ($reader, $database): void {
                try {
                    $reader->open();
                    self::fail('Opening a primary with no journal must fail at the journal');
                } catch (UnknownDatabaseException $failure) {
                    self::assertStringContainsString(ChangeLogDatabase::name($database), $failure->getMessage());
                }
            },
            $reader->restore(...),
        );

        self::assertSame($indices, Database::getConfiguredIndices());
        self::assertSame($index, Database::getCurrentIndex());
        self::assertSame($context, [Hilos::$db, Hilos::$rt, Hilos::$browser, Hilos::$sr, Hilos::appClass()]);
        self::assertFalse(Database::isConnected($journal));
        self::assertSame($warm, Database::isConnected($primary));
        if ($warm) {
            self::assertSame($binding, Database::getDatabase($alias));
            self::assertSame($journalConfig, Database::getConnectionConfig($journal));
            self::assertSame($connection, Database::sql('SELECT CONNECTION_ID() AS id', index: $primary)->field('id'));
        }
    }
}
