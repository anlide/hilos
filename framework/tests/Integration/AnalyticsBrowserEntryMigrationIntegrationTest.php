<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Database\Database;
use Hilos\Database\Migration;
use Hilos\Database\Migration\FrameworkMigrationCatalog;
use Hilos\Database\Migration\FrameworkSchemaCatalog;

/** Runs the delivered analytics changes through the migrator on a disposable schema. */
final class AnalyticsBrowserEntryMigrationIntegrationTest extends FrameworkIntegrationTestCase
{
    use RunsDeliveredAnalyticsMigrations;

    private const string MOMENTS_CHANGE = '20261109185924000000_HIL-1927_analytics_signed_moments';
    private const string ENTRY_CHANGE = '20261222121537514216_HIL-2662_browser_entry';

    public function testDeliveredUpDownUpKeepsConnectionsAndEnforcesCascade(): void
    {
        $this->onDisposableDatabase(function (string $track): void {
            $catalog = new FrameworkMigrationCatalog(new FrameworkSchemaCatalog());
            $momentsIndex = $this->copyDeliveredPair($track, $catalog, self::MOMENTS_CHANGE);
            $entryIndex = $this->copyDeliveredPair($track, $catalog, self::ENTRY_CHANGE);
            $this->createOriginalAnalyticsTables();
            $this->assertSame(1, Migration::migrateUp($momentsIndex));
            $this->assertEntryTableAbsent();
            $this->assertMigrationCycle($momentsIndex, $entryIndex);
        });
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
