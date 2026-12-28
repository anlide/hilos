<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\ShopFront;

use Demo\EcommerceShop\Constants\ProductKind;
use Demo\EcommerceShop\Database\Entity\Item\Product as EntityProduct;
use Hilos\Core\Exception\LogicException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\HilosException;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpOperationResult;

/** Tells how much of a public product there is to sell, by its current or former storefront address. */
final class ShopCheckAvailability
{
    public const string NAME = 'shop_check_availability';
    public const string URL = 'url';

    private const string units = 'units';
    private const string availability = 'availability';

    /**
     * @param string $url Shop URL or root-relative product path
     * @return McpOperationResult Units of a stock item over all warehouses, zero included, or the availability of a unique piece
     * @throws McpCallRefusedException When the address is invalid or names no visible product
     * @throws EnvException When the installation environment cannot be read
     * @throws EnvInvalidValueException When the installation origins are missing or invalid
     * @throws HilosException When the catalog snapshot cannot be read
     * @throws LogicException When the catalog read fails unexpectedly
     */
    public static function execute(string $url): McpOperationResult
    {
        $reading = ShopVisibleProduct::atUrl($url);
        $kind = $reading->product->kind;

        return new McpOperationResult([
            EntityProduct::kind => $kind->value,
            ...match ($kind) {
                ProductKind::STOCK => [self::units => $reading->units],
                ProductKind::UNIQUE => [self::availability => $reading->availability->value],
            },
        ]);
    }
}
