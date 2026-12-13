<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Constants\ProductKind;
use Demo\EcommerceShop\Database\Database;
use Demo\EcommerceShop\Hilos;
use Hilos\Database\DatabaseNames;
use PHPUnit\Framework\Assert;

/** Catalog rows owned by one cart wire case that needs real commits. */
final class CartWireCatalog
{
    use CatalogFixtureRows;

    private ?int $categoryId = null;
    private ?int $warehouseId = null;

    /** @var list<int> Created products */
    private array $productIds = [];

    /** @var list<int> Created picture records */
    private array $pictureIds = [];

    /**
     * @param ?int $units Stock for a product added through the storefront, or null for a saved cart line
     * @return int Product ID persisted for this case
     */
    public function addProduct(?int $units = null): int
    {
        return Database::transaction(DatabaseNames::PRIMARY, function () use ($units): int {
            $categoryId = $this->categoryId;
            $warehouseId = $this->warehouseId;
            $pictureIds = [];
            if ($categoryId === null) {
                $categoryPictureId = self::pictureFile();
                $pictureIds[] = $categoryPictureId;
                $categoryId = self::category(pictureFileId: $categoryPictureId);
            }

            $productPictureId = self::pictureFile();
            $pictureIds[] = $productPictureId;
            $productId = self::product(ProductKind::STOCK, $categoryId, $productPictureId);
            if ($units !== null) {
                $warehouseId ??= self::warehouse();
                self::stock($productId, $warehouseId, $units);
            }

            // Retain the cleanup keys even if the outcome of COMMIT is unknown.
            $this->categoryId = $categoryId;
            $this->warehouseId = $warehouseId;
            $this->productIds[] = $productId;
            array_push($this->pictureIds, ...$pictureIds);

            return $productId;
        });
    }

    /** @return string Address of the category after the case adds a product */
    public function categorySlug(): string
    {
        Assert::assertNotNull($this->categoryId);

        return Hilos::$db->categories[$this->categoryId]->slug;
    }

    /** Remove the recorded fixture rows after the case removes its cart lines. */
    public function remove(): void
    {
        foreach ($this->productIds as $productId) {
            if ($this->warehouseId !== null) {
                Database::sqlRun(
                    'DELETE FROM product_warehouse_stock WHERE product_id = ? AND warehouse_id = ?',
                    [$productId, $this->warehouseId],
                );
            }
            Database::sqlRun('DELETE FROM product WHERE id = ?', [$productId]);
        }
        if ($this->warehouseId !== null) {
            Database::sqlRun('DELETE FROM warehouse WHERE id = ?', [$this->warehouseId]);
        }
        if ($this->categoryId !== null) {
            Database::sqlRun('DELETE FROM category WHERE id = ?', [$this->categoryId]);
        }
        foreach ($this->pictureIds as $pictureId) {
            Database::sqlRun('DELETE FROM hilos_file WHERE id = ?', [$pictureId]);
        }
    }
}
