<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\ShopFront;

use Hilos\Core\Exception\LogicException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\HilosException;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpOutcome;

/** Finds the product named by the link in an MCP call, or refuses the call. */
final class ShopVisibleProduct
{
    /**
     * A product the storefront does not show is refused exactly like a missing one.
     *
     * @param string $url Shop URL or root-relative product path, current or former
     * @return ProductReading Fresh catalog snapshot of a visible product
     * @throws McpCallRefusedException When the address is invalid or names no visible product
     * @throws EnvException When the installation environment cannot be read
     * @throws EnvInvalidValueException When the installation origins are missing or invalid
     * @throws HilosException When the catalog snapshot cannot be read
     * @throws LogicException When the catalog read fails unexpectedly
     */
    public static function atUrl(string $url): ProductReading
    {
        $slug = ShopProductUrl::fromEnv()->parseSlug($url);
        if ($slug === null) {
            throw new McpCallRefusedException(McpOutcome::INVALID_PARAMETERS, ['Expected a shop URL or /product/{slug}.']);
        }

        $reading = ProductReading::atAddress($slug);
        if ($reading === null || !$reading->isVisible()) {
            throw new McpCallRefusedException(McpOutcome::NOT_FOUND, ['Product not found.']);
        }

        return $reading;
    }
}
