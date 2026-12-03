<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Constants\EcommerceShopSignalConstants;
use Demo\EcommerceShop\Constants\ProductKind;
use Demo\EcommerceShop\Database\Database;
use Demo\EcommerceShop\Hilos;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Testing\IntegrationTest;

/** Stock rows maintain the stored product total and attribute the derived change to the stock write. */
#[IntegrationTest]
final class ProductStockUnitsTriggerTest extends ProductsLibraryEnvironment
{
    use CatalogFixtureRows;

    /** Each stock write changes the total by its contribution while preserving the other warehouse's units. */
    public function testInsertUpdateAndDeleteMaintainTheTotalAcrossWarehouses(): void
    {
        $product = self::product(ProductKind::STOCK);
        $warehouse = self::warehouse();
        self::stock($product, self::warehouse(), 4);
        self::stock($product, $warehouse, 7);
        self::assertTotal($product, 11);

        Database::sql('UPDATE product_warehouse_stock SET units = 2 WHERE product_id = ? AND warehouse_id = ?', [$product, $warehouse]);
        self::assertTotal($product, 6);
        Database::sql('DELETE FROM product_warehouse_stock WHERE product_id = ? AND warehouse_id = ?', [$product, $warehouse]);
        self::assertTotal($product, 4);
        Database::sql('DELETE FROM product_warehouse_stock WHERE product_id = ?', [$product]);
        self::assertTotal($product, 0);
    }

    /** Two valid warehouse quantities can sum to more than an unsigned 32-bit integer. */
    public function testTheProductTotalCanExceedOneWarehouseQuantity(): void
    {
        $product = self::product(ProductKind::STOCK);
        self::stock($product, self::warehouse(), 3_000_000_000);
        self::stock($product, self::warehouse(), 2_000_000_000);
        self::assertTotal($product, 5_000_000_000);
    }

    /** A move removes the former quantity from one product and adds the new quantity to the other. */
    public function testMovingStockCreditsAndDebitsTheTwoProducts(): void
    {
        $from = self::product(ProductKind::STOCK);
        $to = self::product(ProductKind::STOCK);
        $warehouse = self::warehouse();
        $otherWarehouse = self::warehouse();
        self::stock($from, $otherWarehouse, 2);
        self::stock($to, $otherWarehouse, 9);
        self::stock($from, $warehouse, 5);

        Database::sql('UPDATE product_warehouse_stock SET product_id = ?, units = 3 WHERE product_id = ? AND warehouse_id = ?',
            [$to, $from, $warehouse]);
        self::assertTotal($from, 2);
        self::assertTotal($to, 12);
    }

    /** Each stock write and every product total it changes share a receipt that identifies the responsible trigger. */
    public function testStockWriteAndAttributedProductChangeShareTheReceipt(): void
    {
        $product = self::product(ProductKind::STOCK);
        $other = self::product(ProductKind::STOCK);
        self::stock($product, self::warehouse(), 4);
        $warehouse = self::warehouse();
        $insert = self::stockReceipt(static fn () => self::stock($product, $warehouse, 6));
        $stockId = (int)Database::sql('SELECT id FROM product_warehouse_stock WHERE product_id = ? AND warehouse_id = ?',
            [$product, $warehouse])->field('id');
        self::assertStockReceipt($insert, $stockId, 'create', 'shop_product_stock_units_after_insert', [$product => ['4', '10']]);

        $move = self::stockReceipt(static fn () => Database::sql(
            'UPDATE product_warehouse_stock SET product_id = ? WHERE id = ?', [$other, $stockId],
        ));
        self::assertStockReceipt($move, $stockId, 'update', 'shop_product_stock_units_after_update', [$product => ['10', '4'], $other => ['0', '6']]);

        $delete = self::stockReceipt(static fn () => Database::sql('DELETE FROM product_warehouse_stock WHERE id = ?', [$stockId]));
        self::assertStockReceipt($delete, $stockId, 'delete', 'shop_product_stock_units_after_delete', [$other => ['6', '0']]);
    }

    /** An ordinary edit of the already loaded product preserves the stock written since it was loaded. */
    public function testEditingTheLoadedProductPreservesItsStoredStock(): void
    {
        $category = self::category();
        $created = Hilos::$db->products->actions->create('Tulip bulbs', $category, ProductKind::STOCK, 1200, 'Ten bulbs', self::pictureFile());
        self::assertNotNull($created->id);
        $product = Hilos::$db->products[$created->id];
        self::stock($created->id, self::warehouse(), 8);
        $product->actions->update('Tulip bulbs', $category, ProductKind::STOCK, 1500, 'Ten bulbs', null);
        self::assertSame('1500', Database::sql('SELECT price FROM product WHERE id = ?', [$created->id])->field('price'));
        self::assertTotal($created->id, 8);
    }

    /**
     * @param callable $write Stock mutation to journal
     * @return int Receipt ID for the mutation
     */
    private static function stockReceipt(callable $write): int
    {
        $receiptId = JournalReceiptScope::run(
            JournalReceiptData::web(11, null, 31, EcommerceShopSignalConstants::PRODUCT_STOCK_SET_UNITS, 'stock-test'),
            static function () use ($write): ?int {
                $write();
                return JournalReceiptScope::currentId();
            },
        );
        self::assertNotNull($receiptId);
        return $receiptId;
    }

    /**
     * @param int $receiptId Receipt of the stock write
     * @param int $stockId Primary key of the stock row
     * @param string $mutation Expected stock mutation type
     * @param string $trigger Trigger responsible for the product changes
     * @param array<int, array{string, string}> $totals Old and new totals keyed by affected product
     */
    private static function assertStockReceipt(int $receiptId, int $stockId, string $mutation, string $trigger, array $totals): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $entries = Database::sql("SELECT t.name, l.mutation_type, l.record_key FROM {$journal}.hilos_change_log l"
            . " JOIN {$journal}.hilos_change_log_table t ON t.id = l.table_id WHERE l.receipt_id = ? ORDER BY t.name, l.id", [$receiptId])->rows();
        $expectedEntries = [];
        $expectedChanges = [];
        foreach ($totals as $product => [$old, $new]) {
            $key = json_encode([$product], JSON_THROW_ON_ERROR);
            $expectedEntries[] = ['name' => 'product', 'mutation_type' => 'update', 'record_key' => $key];
            $expectedChanges[] = [
                'record_key' => $key,
                'name' => 'stock_units',
                'old_value' => $old,
                'new_value' => $new,
                'custom_trigger_name' => $trigger,
            ];
        }
        $expectedEntries[] = [
            'name' => 'product_warehouse_stock',
            'mutation_type' => $mutation,
            'record_key' => json_encode([$stockId], JSON_THROW_ON_ERROR),
        ];
        self::assertSame($expectedEntries, $entries);
        $changes = Database::sql("SELECT l.record_key, f.name, c.old_value, c.new_value, c.custom_trigger_name FROM {$journal}.hilos_change_log l"
            . " JOIN {$journal}.hilos_change_log_table t ON t.id = l.table_id"
            . " JOIN {$journal}.hilos_change_log_change c ON c.log_id = l.id"
            . " JOIN {$journal}.hilos_change_log_field f ON f.id = c.field_id"
            . " WHERE l.receipt_id = ? AND t.name = 'product' ORDER BY l.id", [$receiptId])->rows();
        self::assertSame($expectedChanges, $changes);
    }

    /** Checks the physical product row independently of any loaded ORM state. */
    private static function assertTotal(int $product, int $units): void
    {
        self::assertSame((string)$units, Database::sql('SELECT stock_units FROM product WHERE id = ?', [$product])->field('stock_units'));
    }
}
