<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Constants\ProductKind;
use Demo\EcommerceShop\Hilos;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Database\Schema\Schema;
use Hilos\Utils\Helpers\RandomHelper;
use mysqli;
use Hilos\Testing\TimeLimit\IsolatedTestTimeLimit;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Exercises both directions of the stock total migration in a disposable shop and journal. */
final class ProductStockUnitsMigrationTest extends TestCase
{
    use IsolatedTestTimeLimit;
    use CatalogFixtureRows;

    private const int BEFORE_MIGRATION = 138;
    private const int MIGRATION_INDEX = 139;
    private const array DEPENDENT_TRIGGERS = [
        'hilos_cl_product_after_delete',
        'hilos_cl_product_after_update',
        'shop_product_stock_units_after_delete',
        'shop_product_stock_units_after_insert',
        'shop_product_stock_units_after_update',
    ];

    /** Backfills distinct product totals, drops dependent triggers and repairs a partially backfilled column. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUpgradeCountsWarehouseUnitsAndCanResumeAfterTheColumnWasAdded(): void
    {
        self::assertSame(AppEnv::TEST->value, Hilos::$env[EnvConstants::APP_ENV]->string());
        $database = 'shop-stock-' . RandomHelper::hex(8);
        $host = Hilos::$env[EnvConstants::DB_HOST]->string();
        $port = Hilos::$env[EnvConstants::DB_PORT]->int();
        $password = Hilos::$env[EnvConstants::DB_ROOT_PASSWORD]->string();
        $server = new mysqli($host, DatabaseConnectionDefaults::USER, $password, '', $port);
        $createdSchemas = [];
        try {
            foreach ([
                DatabaseConnectionDefaults::PRIMARY_INDEX => $database,
                ChangeLogDatabase::CONNECTION_INDEX => ChangeLogDatabase::name($database),
            ] as $index => $schema) {
                $identifier = ChangeLogDatabase::identifier($schema);
                $server->query('CREATE DATABASE ' . $identifier . ' ' . DatabaseConnectionDefaults::createDatabaseCharsetClause());
                $createdSchemas[] = $identifier;
                Database::configure(index: $index, host: $host, user: DatabaseConnectionDefaults::USER, password: $password,
                    database: $schema, port: $port);
                Database::connect($index);
            }
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
            $path = dirname(__DIR__, 2) . '/backend/Database/Migration';
            Migration::setMigrationListPath($path);
            Migration::setMigrationName('Schema');
            Migration::migrateUp(self::BEFORE_MIGRATION);

            $shared = self::product(ProductKind::STOCK);
            $single = self::product(ProductKind::STOCK);
            $empty = self::product(ProductKind::STOCK);
            $large = self::product(ProductKind::STOCK);
            $warehouse = self::warehouse();
            self::stock($shared, $warehouse, 4);
            self::stock($shared, self::warehouse(), 7);
            self::stock($single, $warehouse, 3);
            self::stock($large, $warehouse, 3_000_000_000);
            self::stock($large, self::warehouse(), 2_000_000_000);

            self::assertSame(1, Migration::migrateUp(self::MIGRATION_INDEX));
            self::assertTotals($shared, $single, $empty, $large);

            // The installer validates the entire current shop schema before installing the committed trigger files.
            Migration::migrateUp();
            Schema::initialize(DatabaseConnectionDefaults::PRIMARY_INDEX);
            Hilos::init();
            JournalTriggerFiles::setPath($path . '/Triggers');
            Migration::migrateUp(afterRollout: JournalTriggerInstaller::apply(...));
            self::assertSame(self::DEPENDENT_TRIGGERS, self::dependentTriggers());

            Migration::migrateDown(self::BEFORE_MIGRATION);
            self::assertSame([], Database::sql("SHOW COLUMNS FROM product LIKE 'stock_units'")->rows());
            self::assertSame([], self::dependentTriggers());

            Database::sql('ALTER TABLE product ADD COLUMN stock_units BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER price');
            Database::sql('UPDATE product SET stock_units = 19');
            self::assertSame(1, Migration::migrateUp(self::MIGRATION_INDEX));
            self::assertTotals($shared, $single, $empty, $large);
        } finally {
            try {
                Database::close(ChangeLogDatabase::CONNECTION_INDEX);
                Database::close(DatabaseConnectionDefaults::PRIMARY_INDEX);
                foreach (array_reverse($createdSchemas) as $identifier) {
                    $server->query('DROP DATABASE ' . $identifier);
                }
            } finally {
                $server->close();
            }
        }
    }

    /**
     * @param int $shared Product kept in two warehouses
     * @param int $single Product kept in one warehouse
     * @param int $empty Product without stock
     * @param int $large Product with five billion units across warehouses
     */
    private static function assertTotals(int $shared, int $single, int $empty, int $large): void
    {
        $rows = Database::sql('SELECT stock_units FROM product WHERE id IN (?, ?, ?, ?) ORDER BY id', [$shared, $single, $empty, $large])->rows();
        self::assertSame(['11', '3', '0', '5000000000'], array_column($rows, 'stock_units'));
    }

    /** @return list<string> Installed custom and service triggers that read or write the stock total */
    private static function dependentTriggers(): array
    {
        return array_column(Database::sql(
            'SELECT TRIGGER_NAME FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()'
            . ' AND TRIGGER_NAME IN (?, ?, ?, ?, ?) ORDER BY TRIGGER_NAME',
            self::DEPENDENT_TRIGGERS,
        )->rows(), 'TRIGGER_NAME');
    }
}
