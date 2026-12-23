<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\EnvConstants;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkMigrationPart;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\MigrationSqlReader;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Utils\Helpers\RandomHelper;
use ReflectionProperty;

/** Runs the delivered analytics changes through the migrator on a disposable schema. */
final class AnalyticsBrowserEntryMigrationIntegrationTest extends FrameworkIntegrationTestCase
{
    private const string MOMENTS_CHANGE = '20261109185924000000_HIL-1927_analytics_signed_moments';
    private const string ENTRY_CHANGE = '20261222121537514216_HIL-2662_browser_entry';

    public function testDeliveredUpDownUpKeepsConnectionsAndEnforcesCascade(): void
    {
        $database = 'hilos-analytics-entry-' . RandomHelper::secureHex(6);
        $migrationRoot = sys_get_temp_dir() . '/' . $database;
        $track = $migrationRoot . '/Schema';
        $previousMigration = [];
        foreach (['migrationListPath', 'migrationName', 'initialized'] as $name) {
            $property = new ReflectionProperty(Migration::class, $name);
            $previousMigration[$name] = $property->getValue();
        }

        FsPath::ensureDirectory($track, 0700);
        try {
            $repository = dirname(__DIR__, 3);
            $catalog = new FrameworkMigrationCatalog(new FrameworkSchemaCatalog());
            $momentsIndex = $this->copyDeliveredPair($repository, $track, $catalog, self::MOMENTS_CHANGE);
            $entryIndex = $this->copyDeliveredPair($repository, $track, $catalog, self::ENTRY_CHANGE);

            $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
            $config = Database::getConnectionConfig($primary);
            $password = Hilos::$env[EnvConstants::DB_ROOT_PASSWORD]->string();
            Database::close($primary);
            Database::configure($primary, $config->host, 'root', $password, $config->database, $config->port, $config->charset);
            Database::connect($primary);
            Database::sql("CREATE DATABASE `{$database}`");
            try {
                Database::close($primary);
                Database::configure($primary, $config->host, 'root', $password, $database, $config->port, $config->charset);
                Database::connect($primary);
                $legacy = FsPath::read($repository . '/demo/tasks/backend/Database/Migration/Schema/048_create_hilos_analytics.sql');
                foreach (MigrationSqlReader::statements($legacy) as $statement) {
                    Database::sql($statement);
                }

                new ReflectionProperty(Migration::class, 'initialized')->setValue(null, []);
                Migration::setMigrationListPath($migrationRoot);
                Migration::setMigrationName('Schema');
                $this->assertSame(1, Migration::migrateUp($momentsIndex));
                $this->assertEntryTableAbsent();
                $this->assertMigrationCycle($momentsIndex, $entryIndex);
            } finally {
                Database::sql("DROP DATABASE `{$database}`");
            }
        } finally {
            foreach ($previousMigration as $name => $value) {
                new ReflectionProperty(Migration::class, $name)->setValue(null, $value);
            }
            foreach (FsPath::entries($track) as $file) {
                FsPath::delete($track . '/' . $file);
            }
            FsPath::removeDirectory($track);
            FsPath::removeDirectory($migrationRoot);
        }
    }

    /** Copies both directions under their delivered numbers after verifying their provenance. */
    private function copyDeliveredPair(string $repository, string $track, FrameworkMigrationCatalog $catalog, string $change): int
    {
        $source = $catalog->part($change, 'analytics');
        $stem = 'framework_change_' . hash('sha256', $source->key());
        $upFiles = glob($repository . '/demo/chat/backend/Database/Migration/Schema/*_' . $stem . '.sql');
        $this->assertCount(1, $upFiles);
        [$up] = $upFiles;
        $down = substr($up, 0, -strlen('.sql')) . '_down.sql';
        $origin = $catalog->verifyPair(FsPath::read($up), FsPath::read($down));
        $this->assertSame([$source->toArray()], array_map(static fn (FrameworkMigrationPart $part): array => $part->toArray(), $origin->parts));
        FsPath::copy($up, $track . '/' . basename($up));
        FsPath::copy($down, $track . '/' . basename($down));

        return (int) strstr(basename($up), '_', true);
    }

    /** The new change owns entry rows; undoing it preserves the pre-existing connection. */
    private function assertMigrationCycle(int $momentsIndex, int $entryIndex): void
    {
        Database::sql("INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ts`) VALUES ('original', -2000)");
        $originalId = Database::lastInsertId();
        $readOriginal = 'SELECT * FROM `hilos_analytics_ws_connection` WHERE `id` = ?';
        $original = Database::sql($readOriginal, [$originalId])->row();
        $this->assertNotNull($original);

        $this->assertSame(1, Migration::migrateUp($entryIndex));
        $this->assertEntrySchema();
        $insertEntry = 'INSERT INTO `hilos_analytics_browser_entry` (`entry_key`, `ws_connection_id`, `created_ts`) VALUES (UNHEX(?), ?, ?)';
        Database::sql($insertEntry, ['00112233445566778899aabbccddeeff', $originalId, -1500]);
        $this->assertSame('-1500', (string) Database::sql('SELECT `created_ts` FROM `hilos_analytics_browser_entry`')->field('created_ts'));

        $this->assertSame(1, Migration::migrateDown($momentsIndex));
        $this->assertEntryTableAbsent();
        $this->assertSame($original, Database::sql($readOriginal, [$originalId])->row());

        $this->assertSame(1, Migration::migrateUp($entryIndex));
        $this->assertEntrySchema();
        $this->assertSame([], Database::sql('SELECT `id` FROM `hilos_analytics_browser_entry`')->rows());
        Database::sql("INSERT INTO `hilos_analytics_ws_connection` (`accept_key`, `opened_ts`) VALUES ('cascade', 0)");
        $cascadeId = Database::lastInsertId();
        Database::sql($insertEntry, ['ffeeddccbbaa99887766554433221100', $cascadeId, 0]);
        $this->assertSame((string) $cascadeId, (string) Database::sql('SELECT `ws_connection_id` FROM `hilos_analytics_browser_entry`')
            ->field('ws_connection_id'));
        Database::sql('DELETE FROM `hilos_analytics_ws_connection` WHERE `id` = ?', [$cascadeId]);
        $this->assertSame([], Database::sql('SELECT `id` FROM `hilos_analytics_browser_entry`')->rows());
        $this->assertSame($original, Database::sql($readOriginal, [$originalId])->row());
    }

    /** Checks that the table has no live definition at this migration level. */
    private function assertEntryTableAbsent(): void
    {
        $this->assertNull(Database::sql(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hilos_analytics_browser_entry'",
        )->row());
    }

    /** Checks the full storage contract against MySQL metadata. */
    private function assertEntrySchema(): void
    {
        $this->assertSame(['ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_0900_ai_ci'], Database::sql(
            'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES '
            . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hilos_analytics_browser_entry'",
        )->row());
        $columns = Database::sql('SHOW COLUMNS FROM `hilos_analytics_browser_entry`')->rows();
        $this->assertSame([
            ['id', 'bigint unsigned', 'NO', 'auto_increment'],
            ['entry_key', 'binary(16)', 'NO', ''],
            ['ws_connection_id', 'bigint unsigned', 'NO', ''],
            ['created_ts', 'bigint', 'NO', ''],
            ['referrer_domain', 'varchar(253)', 'YES', ''],
            ['utm_source', 'varchar(255)', 'YES', ''],
            ['utm_medium', 'varchar(255)', 'YES', ''],
            ['utm_campaign', 'varchar(255)', 'YES', ''],
            ['utm_term', 'varchar(255)', 'YES', ''],
            ['utm_content', 'varchar(255)', 'YES', ''],
        ], array_map(static fn (array $column): array => [
            $column['Field'],
            preg_replace('/\Abigint\(\d+\)/', 'bigint', $column['Type']),
            $column['Null'],
            $column['Extra'],
        ], $columns));

        $indexes = Database::sql(
            'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS '
            . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hilos_analytics_browser_entry' ORDER BY INDEX_NAME, SEQ_IN_INDEX",
        )->rows();
        $this->assertSame([
            ['idx_ha_browser_entry_conn_ts', 1, 'ws_connection_id'],
            ['idx_ha_browser_entry_conn_ts', 1, 'created_ts'],
            ['PRIMARY', 0, 'id'],
            ['uk_ha_browser_entry_key', 0, 'entry_key'],
        ], array_map(static fn (array $index): array => [$index['INDEX_NAME'], (int) $index['NON_UNIQUE'], $index['COLUMN_NAME']], $indexes));

        $this->assertSame([[
            'CONSTRAINT_NAME' => 'fk_ha_browser_entry_conn',
            'COLUMN_NAME' => 'ws_connection_id',
            'REFERENCED_TABLE_NAME' => 'hilos_analytics_ws_connection',
            'REFERENCED_COLUMN_NAME' => 'id',
            'DELETE_RULE' => 'CASCADE',
        ]], Database::sql(
            'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE '
            . 'FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
            . 'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME '
            . "WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'hilos_analytics_browser_entry'",
        )->rows());
    }
}
