<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Database\Object\Collection;

use Demo\EcommerceShop\Database\EcommerceShopDbContext;
use Demo\EcommerceShop\Database\Entity\Collection\ProductWarehouseStocks as EntityProductWarehouseStocks;
use Demo\EcommerceShop\Database\Entity\Item\ProductWarehouseStock as EntityProductWarehouseStock;
use Demo\EcommerceShop\Database\Object\Item\ProductWarehouseStock as ObjectProductWarehouseStock;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Objects;

/**
 * ProductWarehouseStocks - Object collection for the units of each product in each warehouse.
 *
 * @extends Objects<ObjectProductWarehouseStock>
 * @method ObjectProductWarehouseStock|null current()
 * @method ObjectProductWarehouseStock|null first()
 * @method ObjectProductWarehouseStock|null last()
 * @method ObjectProductWarehouseStock|null get(int|string $key)
 * @method ObjectProductWarehouseStock|null offsetGet(mixed $offset)
 */
final class ProductWarehouseStocks extends Objects
{
    public const string OBJECT_CLASS = ObjectProductWarehouseStock::class;
    public const string ENTITY_COLLECTION_CLASS = EntityProductWarehouseStocks::class;
    public const string COLLECTION_KEY = EcommerceShopDbContext::productWarehouseStocks;

    /**
     * Sums the persisted units across warehouses for a product without changing the Object store.
     *
     * @param int $productId Product primary key
     * @return int Stored units, zero when no warehouse keeps the product
     * @throws DatabaseException When the stock rows cannot be read
     * @throws InvalidArgumentException When the Entity query is invalid
     * @throws LogicException When the entity collection class is not configured
     */
    public function storedUnitsOfProduct(int $productId): int
    {
        return $this->storedUnitsOfProducts($productId)[$productId];
    }

    /**
     * @param int ...$productIds Product primary keys
     * @return array<int, int> Persisted warehouse totals, including zero for any requested product without stock
     * @throws DatabaseException When the stock rows cannot be read
     * @throws InvalidArgumentException When the Entity query is invalid
     * @throws LogicException When the entity collection class is not configured
     */
    public function storedUnitsOfProducts(int ...$productIds): array
    {
        $totals = array_fill_keys($productIds, 0);
        foreach ($this->readStoredByColumn(EntityProductWarehouseStock::product_id, ...$productIds) as $stock) {
            $totals[$stock->product_id] += $stock->units;
        }

        return $totals;
    }

    /**
     * @param int ...$productIds Product primary keys
     * @return array<int, int> Warehouse IDs keyed by product ID for products with exactly one stored stock row
     * @throws DatabaseException When the stock rows cannot be read
     * @throws InvalidArgumentException When the Entity query is invalid
     * @throws LogicException When the entity collection class is not configured
     */
    public function storedSingleWarehouseIdsOfProducts(int ...$productIds): array
    {
        $warehouseIds = [];
        foreach ($this->readStoredByColumn(EntityProductWarehouseStock::product_id, ...$productIds) as $stock) {
            $warehouseIds[$stock->product_id] = array_key_exists($stock->product_id, $warehouseIds) ? null : $stock->warehouse_id;
        }

        return array_filter($warehouseIds, static fn (?int $warehouseId): bool => $warehouseId !== null);
    }

    /**
     * @param int $stockId Primary key of the changed stock row
     * @return list<int> Distinct product keys held by this worker or stored at the stock key
     * @throws DatabaseException When the stock row cannot be read
     * @throws InvalidArgumentException When the Entity lookup rejects the query
     */
    public function knownProductIdsAtStockKey(int $stockId): array
    {
        $held = ($this->objects[$stockId] ?? null)?->productId;
        $stored = EntityProductWarehouseStock::getById($stockId)?->product_id;
        $productIds = [];
        foreach ([$held, $stored] as $productId) {
            if ($productId !== null) {
                $productIds[$productId] = true;
            }
        }

        return array_keys($productIds);
    }

    /**
     * @param int $warehouseId Warehouse primary key
     * @return list<int> Owners of stock keys linked to this warehouse in storage or in this worker
     * @throws DatabaseException When the stock rows cannot be read
     * @throws InvalidArgumentException When the Entity query is invalid
     * @throws LogicException When the entity collection class is not configured
     */
    public function knownProductIdsForWarehouse(int $warehouseId): array
    {
        $productIds = [];
        $storedKeys = [];
        foreach ($this->readStoredByColumn(EntityProductWarehouseStock::warehouse_id, $warehouseId) as $stock) {
            $storedKeys[$stock->id] = true;
            $productIds[$stock->product_id] = true;
        }

        $movedKeys = [];
        foreach ($this->objects as $stockId => $held) {
            if (isset($storedKeys[$stockId])) {
                $productIds[$held->productId] = true;
            } elseif ($held->warehouseId === $warehouseId) {
                $productIds[$held->productId] = true;
                $movedKeys[] = $stockId;
            }
        }
        foreach ($this->readStoredByColumn(EntityProductWarehouseStock::id, ...$movedKeys) as $stock) {
            $productIds[$stock->product_id] = true;
        }

        return array_keys($productIds);
    }

    /**
     * Reads a held stock key directly or uses the Entity's keyed query without hydrating the Object collection.
     *
     * @param int $stockId Primary key of the changed warehouse stock row
     * @return ?int Product key, or null when the row is absent
     * @throws LogicException When the Object collection is misconfigured
     * @throws InvalidArgumentException When the Entity lookup rejects the query
     * @throws DatabaseException When the lookup or the held object read fails
     */
    public function productIdAtStockKey(int $stockId): ?int
    {
        if (isset($this[$stockId])) {
            return $this[$stockId]?->productId;
        }
        if ($this->isAllLoaded()) {
            return null;
        }

        return EntityProductWarehouseStock::getById($stockId)?->product_id;
    }
}
