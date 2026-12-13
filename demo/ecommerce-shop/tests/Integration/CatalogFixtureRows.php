<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Constants\ProductKind;
use Demo\EcommerceShop\Database\Database;
use Hilos\Files\FileVisibility;
use Hilos\Utils\Helpers\RandomHelper;
use PHPUnit\Framework\Assert;

/**
 * Writes the rows of the catalog straight into their tables past their libraries, with no file on disk.
 *
 * A rollback scope normally removes these rows. A case that needs real commits must remove
 * its own rows in foreign-key order.
 */
trait CatalogFixtureRows
{
    protected const string WAREHOUSE_ADDRESS = 'Volodymyrska St, 1';

    // The primary fixture comes first and advances auto-increment past both reserved IDs.
    protected const int WIRE_PICTURE_FILE_ID = 21002;
    protected const int WIRE_SECOND_PICTURE_FILE_ID = 21001;

    /**
     * Writes a warehouse row past the warehouses library.
     *
     * @param ?string $name Name of the warehouse, or null for a name of its own
     * @return int Id of the new warehouse
     */
    protected static function warehouse(?string $name = null): int
    {
        Database::sql(
            'INSERT INTO warehouse (name, address) VALUES (?, ?)',
            [$name ?? 'Warehouse ' . RandomHelper::hex(8), self::WAREHOUSE_ADDRESS],
        );

        return Database::lastInsertId();
    }

    /**
     * Writes a product row of the given kind past the products library.
     *
     * @param ProductKind $kind Kind of the product
     * @param ?int $categoryId Category to put it in, or null for a category of its own
     * @param ?int $pictureFileId Registry id, or null for a new file
     * @return int Id of the new product
     */
    protected static function product(ProductKind $kind, ?int $categoryId = null, ?int $pictureFileId = null): int
    {
        $slug = 'product-' . RandomHelper::hex(8);
        $changedAt = 1000;
        Database::sql(
            'INSERT INTO product (name, category_id, kind, price, description, picture_file_id, slug, changed_at, created_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $slug, $categoryId ?? self::category(), $kind->value, 12_000, 'Product of the case',
                $pictureFileId ?? self::pictureFile(), $slug, $changedAt, $changedAt,
            ],
        );

        return Database::lastInsertId();
    }

    /**
     * Writes a category row a product may be put in, with its own picture, past the categories library.
     *
     * @param ?string $name Name of the category, or null for its address
     * @param ?string $slug Route slug, or null for a unique generated address
     * @param ?int $pictureFileId Registry id, or null for a new file
     * @param ?int $id Stable category id when it contributes to an edit version
     * @return int Id of the new category
     */
    protected static function category(?string $name = null, ?string $slug = null, ?int $pictureFileId = null, ?int $id = null): int
    {
        $slug ??= 'category-' . RandomHelper::hex(8);
        $position = (int)Database::sql('SELECT COALESCE(MAX(position), 0) + 1 AS next FROM category')->field('next');
        Database::sql(
            'INSERT INTO category (id, name, description, slug, position, picture_file_id) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $name ?? $slug, 'Flowers of the case', $slug, $position, $pictureFileId ?? self::pictureFile()],
        );

        return $id ?? Database::lastInsertId();
    }

    /**
     * Writes a registry row a product or a category may show, with no file on disk behind it.
     *
     * @param ?int $id Stable registry id when the address is under test
     * @return int Id of the registry row
     */
    protected static function pictureFile(?int $id = null): int
    {
        $storedName = RandomHelper::hex(16) . '.webp';
        $fields = [$storedName, 'vase.webp', 'image/webp', 4, hash('sha256', $storedName), FileVisibility::PUBLIC->value, 1000];
        Database::sql(
            'INSERT INTO hilos_file (id, stored_name, filename, mime_type, size, content_hash, visibility, created_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, ...$fields],
        );
        if ($id === null) {
            return Database::lastInsertId();
        }

        $rows = Database::sql(
            'SELECT stored_name, filename, mime_type, size, content_hash, visibility, created_at FROM hilos_file WHERE id = ?',
            [$id],
        )->rows();
        Assert::assertCount(1, $rows);
        $row = $rows[0];
        $row['size'] = (int)$row['size'];
        $row['created_at'] = (int)$row['created_at'];
        Assert::assertSame($fields, array_values($row));

        return $id;
    }

    /**
     * Writes a stock row past the stock library.
     *
     * @param int $productId Product the units are of
     * @param int $warehouseId Warehouse that keeps them
     * @param int $units How many, one at least
     */
    protected static function stock(int $productId, int $warehouseId, int $units): void
    {
        Database::sql(
            'INSERT INTO product_warehouse_stock (product_id, warehouse_id, units) VALUES (?, ?, ?)',
            [$productId, $warehouseId, $units],
        );
    }
}
