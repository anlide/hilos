<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\ShopFront;

use Demo\EcommerceShop\Database\Entity\Item\Product as EntityProduct;
use Hilos\Core\Exception\LogicException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\HilosException;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpOperationResult;
use Hilos\Mcp\McpOutcome;

/** Opens a public product by its current or former storefront address. */
final class ShopOpenProduct
{
    public const string NAME = 'shop_open_product';
    public const string URL = 'url';

    /**
     * @param string $url Shop URL or root-relative product path
     * @return McpOperationResult Public card with the price in kopecks and the current absolute URL
     * @throws McpCallRefusedException When the address is invalid or names no visible product
     * @throws EnvException When the installation environment cannot be read
     * @throws EnvInvalidValueException When the installation origins are missing or invalid
     * @throws HilosException When the catalog snapshot cannot be read
     * @throws LogicException When the catalog read fails unexpectedly
     */
    public static function execute(string $url): McpOperationResult
    {
        $addresses = ShopProductUrl::fromEnv();
        $slug = $addresses->parseSlug($url);
        if ($slug === null) {
            throw new McpCallRefusedException(McpOutcome::INVALID_PARAMETERS, ['Expected a shop URL or /product/{slug}.']);
        }

        $reading = ProductReading::atAddress($slug);
        if ($reading === null || !$reading->isVisible()) {
            throw new McpCallRefusedException(McpOutcome::NOT_FOUND, ['Product not found.']);
        }

        $product = $reading->product;

        return new McpOperationResult([
            EntityProduct::name => $product->name,
            EntityProduct::kind => $product->kind->value,
            EntityProduct::price => $product->price,
            EntityProduct::description => $product->description,
            self::URL => $addresses->currentUrl($product->slug),
        ]);
    }
}
