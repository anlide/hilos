<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Constants\ProductKind;
use Demo\EcommerceShop\Database\Database;
use Demo\EcommerceShop\Hilos;
use Demo\EcommerceShop\ShopFront\ShopOpenProduct;
use Hilos\Environment\InstallationOrigins;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOutcome;
use Hilos\Testing\IntegrationTest;

/** Guest admission through the shop catalog and execution under the products library's claim. */
#[IntegrationTest]
final class ShopOpenProductTest extends ProductsLibraryEnvironment
{
    use CatalogFixtureRows;

    /** A stock item at zero has the same five public fields on both paths and keeps its stored row. */
    public function testDirectAndRunReadOpenTheSameZeroStockProductWithoutChangingIt(): void
    {
        $description = 'Unglazed terracotta, 12 cm across. It breathes, so the soil dries evenly.';
        $product = Hilos::$db->products->actions->create(
            'Clay pot 12 cm', self::category(), ProductKind::STOCK, 9500, $description, self::pictureFile(),
        );
        self::assertNotNull($product->id);
        $stored = Database::sql('SELECT * FROM product WHERE id = ?', [$product->id])->rows();
        self::assertCount(1, $stored);
        self::assertSame(0, (int)$stored[0]['stock_units']);

        $path = '/product/clay-pot-12-cm';
        $url = InstallationOrigins::fromEnv()->primaryOrigin() . $path;
        $card = [
            'name' => 'Clay pot 12 cm',
            'kind' => 'stock',
            'price' => 9500,
            'description' => $description,
            'url' => $url,
        ];
        $this->assertCard($path, $card);
        $this->assertCard($url, $card);
        self::assertSame($stored, Database::sql('SELECT * FROM product WHERE id = ?', [$product->id])->rows());
    }

    /** The next call sees an edit at either address, including after the original address becomes current again. */
    public function testBothAddressesReturnTheCurrentCardAfterEachRename(): void
    {
        $category = self::category();
        $product = Hilos::$db->products->actions->create('Clay pot', $category, ProductKind::STOCK, 9500, 'Clay', self::pictureFile());
        $origin = InstallationOrigins::fromEnv()->primaryOrigin();
        $original = '/product/clay-pot';
        $renamed = '/product/glazed-pot';
        $this->assertCard($original, [
            'name' => 'Clay pot', 'kind' => 'stock', 'price' => 9500, 'description' => 'Clay', 'url' => $origin . $original,
        ]);

        $product->actions->update('Glazed pot', $category, ProductKind::STOCK, 12_500, 'Glazed clay', null);
        $glazed = [
            'name' => 'Glazed pot', 'kind' => 'stock', 'price' => 12_500, 'description' => 'Glazed clay', 'url' => $origin . $renamed,
        ];
        $this->assertCard($original, $glazed);
        $this->assertCard($renamed, $glazed);

        $product->actions->update('Clay pot', $category, ProductKind::STOCK, 10_000, 'Red clay', null);
        $restored = [
            'name' => 'Clay pot', 'kind' => 'stock', 'price' => 10_000, 'description' => 'Red clay', 'url' => $origin . $original,
        ];
        $this->assertCard($original, $restored);
        $this->assertCard($renamed, $restored);
    }

    /** Neither address reveals an unplaced piece. Once placed, both return its current link. */
    public function testAnUnplacedPieceLooksMissingUntilPlaced(): void
    {
        $category = self::category();
        $piece = Hilos::$db->products->actions->create('Vase', $category, ProductKind::UNIQUE, 45_000, 'Handmade', self::pictureFile());
        self::assertNotNull($piece->id);
        $piece->actions->update('Blue vase', $category, ProductKind::UNIQUE, 45_000, 'Handmade', null);
        $former = '/product/vase';
        $current = '/product/blue-vase';

        foreach (['/product/unknown', $former, $current] as $path) {
            foreach ([false, true] as $throughRunner) {
                $call = self::admit([ShopOpenProduct::URL => $path], $throughRunner);
                try {
                    $this->productsLibrary()->executeMcp($call);
                    self::fail("Expected a missing product at {$path}");
                } catch (McpCallRefusedException $refusal) {
                    self::assertSame(McpOutcome::NOT_FOUND, $refusal->outcome);
                    self::assertSame(['Product not found.'], $refusal->errors);
                }
            }
        }

        self::stock($piece->id, self::warehouse(), 1);
        $card = [
            'name' => 'Blue vase',
            'kind' => 'unique',
            'price' => 45_000,
            'description' => 'Handmade',
            'url' => InstallationOrigins::fromEnv()->primaryOrigin() . $current,
        ];
        $this->assertCard($former, $card);
        $this->assertCard($current, $card);
    }

    /** Invalid links and mistakes in the argument map give the same outcome on both paths. */
    public function testInvalidLinksAndArgumentsAreRefusedAsInvalidParameters(): void
    {
        foreach ([
            [ShopOpenProduct::URL => ''],
            [ShopOpenProduct::URL => 'https://other.example/product/clay-pot'],
            [ShopOpenProduct::URL => '/category/pots'],
            [ShopOpenProduct::URL => '/product/clay-pot%2'],
            [],
            [ShopOpenProduct::URL => 12],
            [ShopOpenProduct::URL => '/product/clay-pot', 'quantity' => 1],
        ] as $arguments) {
            foreach ([false, true] as $throughRunner) {
                try {
                    $this->productsLibrary()->executeMcp(self::admit($arguments, $throughRunner));
                    self::fail('Expected invalid product parameters');
                } catch (McpCallRefusedException $refusal) {
                    self::assertSame(McpOutcome::INVALID_PARAMETERS, $refusal->outcome);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $arguments Arguments of the product operation
     * @param bool $throughRunner Whether the caller used run_read
     * @return McpAdmittedCall Guest call admitted under the public Site rules
     */
    private static function admit(array $arguments, bool $throughRunner): McpAdmittedCall
    {
        $catalog = Hilos::mcpOperations();
        $guest = McpCaller::guest(McpAddress::SITE);

        return $throughRunner
            ? McpAdmittedCall::run($catalog, $guest, McpLevel::READ, ShopOpenProduct::NAME, $arguments, restrictSiteGuest: true)
            : McpAdmittedCall::direct($catalog, $guest, ShopOpenProduct::NAME, $arguments, restrictSiteGuest: true);
    }

    /**
     * @param string $url Address supplied by the guest
     * @param array{name: string, kind: string, price: int, description: string, url: string} $expected Entire public card
     */
    private function assertCard(string $url, array $expected): void
    {
        foreach ([false, true] as $throughRunner) {
            $call = self::admit([ShopOpenProduct::URL => $url], $throughRunner);
            self::assertSame($expected, $this->productsLibrary()->executeMcp($call)->value);
        }
    }
}
