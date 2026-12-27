<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Unit;

use Demo\EcommerceShop\ShopFront\ShopProductUrl;
use Hilos\Environment\InstallationOrigins;
use PHPUnit\Framework\TestCase;

/** Storefront addresses as copied from the shop and links returned for the current slug. */
final class ShopProductUrlTest extends TestCase
{
    /** Both accepted forms name the same product and its current link uses the primary origin. */
    public function testReadsRootPathAndInstallationAliasAndBuildsPrimaryLink(): void
    {
        $urls = self::shopUrls();

        self::assertSame('blue-vase', $urls->parseSlug('/product/blue-vase'));
        self::assertSame('blue-vase', $urls->parseSlug('https://de.example.org:8443/product/blue-vase?view=grid#details'));
        self::assertSame('blue-vase', $urls->parseSlug('/product/blue-vase#details'));
        self::assertSame('https://shop.example.org/product/large-blue-vase', $urls->currentUrl('large-blue-vase'));
    }

    /** The decoded segment keeps its case, Unicode, literal percent sequence and plus sign. */
    public function testDecodesTheSlugOnceAndEncodesTheCurrentSlug(): void
    {
        $urls = self::shopUrls();

        self::assertSame('Érable-%20+Bleu', $urls->parseSlug('/product/%C3%89rable-%2520+Bleu'));
        self::assertSame('Érable-Bleu', $urls->parseSlug('/product/Érable-Bleu'));
        self::assertSame('https://shop.example.org/product/%C3%89rable-Bleu', $urls->currentUrl('Érable-Bleu'));
    }

    /** Mistyped addresses and paths outside the product route have no slug. */
    public function testRejectsInvalidProductAddresses(): void
    {
        $urls = self::shopUrls();

        foreach ([
            '',
            'blue-vase',
            'product/blue-vase',
            '/products/blue-vase',
            '/product/',
            '/product/blue-vase/',
            '/product/blue/vase',
            '//shop.example.org/product/blue-vase',
            'https://other.example.org/product/blue-vase',
            'http://de.example.org:8443/product/blue-vase',
            'https://de.example.org/product/blue-vase',
            'https://de.example.org:8444/product/blue-vase',
            '/product/vase%2',
            '/product/vase%2G',
            '/product/vase%C3',
            '/product/blue%2Fvase',
            '/product/blue%5Cvase',
        ] as $address) {
            self::assertNull($urls->parseSlug($address), $address);
        }
    }

    /** @return ShopProductUrl Address reader for a primary origin and an alias with a custom port */
    private static function shopUrls(): ShopProductUrl
    {
        return new ShopProductUrl(InstallationOrigins::parse('https://shop.example.org,https://de.example.org:8443'));
    }
}
