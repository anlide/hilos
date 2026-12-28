<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Agents\Hilos\SiteMcpAgent;
use Demo\EcommerceShop\Constants\ProductKind;
use Demo\EcommerceShop\Database\Database;
use Demo\EcommerceShop\Hilos;
use Demo\EcommerceShop\ShopFront\ShopCheckAvailability;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Environment\InstallationOrigins;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationDelivery;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\McpServiceOperations;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;

/** Guests ask how much of a product is left, at the products library and through the shop's own Site MCP server. */
#[IntegrationTest]
final class ShopCheckAvailabilityTest extends ProductsLibraryEnvironment
{
    use CatalogFixtureRows;

    private const string CORRELATION_ID = '0123456789abcdef0123456789abcdef';

    /** @var list<array<string, mixed>> Fields of the facts analytics received */
    private array $facts = [];

    /** The count is the sum over the warehouses at the moment of the call, at the former address as at the current one. */
    public function testStockIsSummedOverWarehousesAndReadAfreshAtBothAddresses(): void
    {
        $category = self::category();
        $product = Hilos::$db->products->actions->create('Sand pot', $category, ProductKind::STOCK, 42_000, 'Ceramic', self::pictureFile());
        self::assertNotNull($product->id);
        self::stock($product->id, self::warehouse(), 30);
        self::stock($product->id, self::warehouse(), 12);
        $origin = InstallationOrigins::fromEnv()->primaryOrigin();
        $former = '/product/sand-pot';
        $current = '/product/ceramic-sand-pot';
        self::assertSame(['kind' => 'stock', 'units' => 42], $this->availability($former));
        self::assertSame(['kind' => 'stock', 'units' => 42], $this->availability($origin . $former));

        $product->actions->update('Ceramic sand pot', $category, ProductKind::STOCK, 42_000, 'Ceramic', null);
        self::assertSame(['kind' => 'stock', 'units' => 42], $this->availability($former));
        self::assertSame(['kind' => 'stock', 'units' => 42], $this->availability($current));

        Database::sql('DELETE FROM product_warehouse_stock WHERE product_id = ?', [$product->id]);
        self::assertSame(['kind' => 'stock', 'units' => 0], $this->availability($former));
        self::assertSame(['kind' => 'stock', 'units' => 0], $this->availability($origin . $current));
    }

    /** Neither address reveals an unplaced piece. Once placed, the same links say it is free. */
    public function testAnUnplacedPieceLooksMissingUntilPlaced(): void
    {
        $category = self::category();
        $piece = Hilos::$db->products->actions->create('Vase', $category, ProductKind::UNIQUE, 45_000, 'Handmade', self::pictureFile());
        self::assertNotNull($piece->id);
        $piece->actions->update('Blue vase', $category, ProductKind::UNIQUE, 45_000, 'Handmade', null);
        $links = ['/product/vase', '/product/blue-vase'];

        foreach (['/product/unknown', ...$links] as $url) {
            try {
                $this->availability($url);
                self::fail("Expected a missing product at {$url}");
            } catch (McpCallRefusedException $refusal) {
                self::assertSame(McpOutcome::NOT_FOUND, $refusal->outcome);
                self::assertSame(['Product not found.'], $refusal->errors);
            }
        }

        self::stock($piece->id, self::warehouse(), 1);
        foreach ($links as $url) {
            self::assertSame(['kind' => 'unique', 'availability' => 'free'], $this->availability($url));
        }
    }

    /** A wrong link, a wrong argument map and a wrong way to call an existing product each end with their own outcome. */
    public function testMistakenCallsAreRefusedWithTheirOutcome(): void
    {
        Hilos::$db->products->actions->create('Clay pot', self::category(), ProductKind::STOCK, 9500, 'Clay', self::pictureFile());
        $link = [ShopCheckAvailability::URL => '/product/clay-pot'];
        self::assertSame(['kind' => 'stock', 'units' => 0], $this->availability($link[ShopCheckAvailability::URL]));

        foreach (['', '/category/pots'] as $url) {
            try {
                $this->availability($url);
                self::fail("Expected an invalid link: {$url}");
            } catch (McpCallRefusedException $refusal) {
                self::assertSame(McpOutcome::INVALID_PARAMETERS, $refusal->outcome);
                self::assertSame(['Expected a shop URL or /product/{slug}.'], $refusal->errors);
            }
        }

        foreach ([
            [McpLevel::READ, [], McpOutcome::INVALID_PARAMETERS],
            [McpLevel::READ, [ShopCheckAvailability::URL => 12], McpOutcome::INVALID_PARAMETERS],
            [McpLevel::READ, $link + ['quantity' => 1], McpOutcome::INVALID_PARAMETERS],
            [null, $link, McpOutcome::WRONG_LEVEL],
            [McpLevel::CHANGE, $link, McpOutcome::WRONG_LEVEL],
            [McpLevel::DELETE, $link, McpOutcome::WRONG_LEVEL],
        ] as $case => [$runner, $arguments, $outcome]) {
            try {
                self::admit($runner, $arguments);
                self::fail("Expected mistaken call {$case} to be refused");
            } catch (McpCallRefusedException $refusal) {
                self::assertSame($outcome, $refusal->outcome, "Mistaken call {$case}");
            }
        }
    }

    /** The search and every read reach the shop's own agents, leave one fact each and write nothing. */
    public function testAGuestFindsTheOperationAndReadsFourLinksThroughTheSiteServer(): void
    {
        $receiptId = JournalReceiptScope::run(
            JournalReceiptData::agent('prepare_products', $this->productsLibrary()->getId()),
            static function (): ?int {
                $category = self::category();
                $products = Hilos::$db->products->actions;
                $products->create('Clay pot', $category, ProductKind::STOCK, 9500, 'Clay', self::pictureFile());
                $orchid = $products->create('Orchid', $category, ProductKind::UNIQUE, 180_000, 'White', self::pictureFile());
                self::assertNotNull($orchid->id);
                self::stock($orchid->id, self::warehouse(), 1);
                $products->create('Vase', $category, ProductKind::UNIQUE, 45_000, 'Handmade', self::pictureFile());

                return JournalReceiptScope::currentId();
            },
        );
        self::assertNotNull($receiptId);
        $prepared = self::stored();
        self::assertSame(
            [['Clay pot', '0'], ['Orchid', '1'], ['Vase', '0']],
            array_map(static fn (array $row): array => [$row['name'], $row['stock_units']], $prepared['products']),
        );
        self::assertCount(1, $prepared['stocks']);
        self::assertContains((string)$receiptId, array_column($prepared['receipts'], 'id'));
        self::assertContains((string)$receiptId, array_column($prepared['entries'], 'receipt_id'));

        $previousRouter = Hilos::$sr;
        $previousCollector = Hilos::$ac;
        try {
            Hilos::$sr = new SignalRouter();
            Hilos::$ac = new AnalyticsCollector(function (AnalyticsMcpCall $call): void {
                $this->facts[] = (array)$call;
            });
            $site = new SiteMcpAgent();

            self::post($site, McpServiceOperations::FIND_OPERATION, ['query' => 'остаток']);
            [$isError, $found] = self::answer();
            self::assertFalse($isError);
            self::assertSame(['operations'], array_keys($found));
            self::assertSame(['shop_check_availability'], array_column($found['operations'], 'name'));
            self::assertSame(
                [
                    'type' => 'object',
                    'properties' => ['url' => ['type' => 'string']],
                    'required' => ['url'],
                    'additionalProperties' => false,
                ],
                $found['operations'][0]['inputSchema'],
            );
            $this->assertOneFact(McpServiceOperations::FIND_OPERATION, AnalyticsMcpOutcome::OK);

            $missing = ['outcome' => 'not_found', 'errors' => ['The requested operation or object was not found.']];
            foreach ([
                ['/product/clay-pot', false, ['value' => ['kind' => 'stock', 'units' => 0]], AnalyticsMcpOutcome::OK],
                ['/product/orchid', false, ['value' => ['kind' => 'unique', 'availability' => 'free']], AnalyticsMcpOutcome::OK],
                ['/product/vase', true, $missing, AnalyticsMcpOutcome::NOT_FOUND],
                ['/product/unknown', true, $missing, AnalyticsMcpOutcome::NOT_FOUND],
            ] as [$url, $refused, $content, $outcome]) {
                self::post($site, McpServiceOperations::RUN_READ, ['operation' => $found['operations'][0]['name'], 'params' => ['url' => $url]]);
                $this->deliverToLibraryAndBack($site);
                self::assertSame([$refused, $content], self::answer(), $url);
                $this->assertOneFact('shop_check_availability', $outcome);
            }
        } finally {
            Hilos::$sr = $previousRouter;
            Hilos::$ac = $previousCollector;
        }

        self::assertSame($prepared, self::stored());
    }

    /**
     * @param string $url Address supplied by the guest
     * @return mixed Entire answer of the library to a call through run_read
     */
    private function availability(string $url): mixed
    {
        return $this->productsLibrary()->executeMcp(self::admit(McpLevel::READ, [ShopCheckAvailability::URL => $url]))->value;
    }

    /**
     * @param ?McpLevel $runner Level of the runner, or null for a call by the operation's own name
     * @param array<string, mixed> $arguments Arguments of the operation
     * @return McpAdmittedCall Guest call admitted under the public Site rules
     */
    private static function admit(?McpLevel $runner, array $arguments): McpAdmittedCall
    {
        $catalog = Hilos::mcpOperations();
        $guest = McpCaller::guest(McpAddress::SITE);

        return $runner === null
            ? McpAdmittedCall::direct($catalog, $guest, ShopCheckAvailability::NAME, $arguments, restrictSiteGuest: true)
            : McpAdmittedCall::run($catalog, $guest, $runner, ShopCheckAvailability::NAME, $arguments, restrictSiteGuest: true);
    }

    /**
     * Hands the server a guest's tools/call the way its worker does.
     *
     * @param SiteMcpAgent $site The shop's Site MCP server
     * @param string $tool Tool the guest names
     * @param array<string, mixed> $arguments Arguments the guest sends
     */
    private static function post(SiteMcpAgent $site, string $tool, array $arguments): void
    {
        $site->onSignalHttpRequest(
            SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, ['name' => $tool, 'arguments' => $arguments])->parked(self::CORRELATION_ID),
            SignalSource::DAEMON,
            HttpConstants::METHOD_POST . ' ' . SiteMcpHttp::PATH,
        );
    }

    /**
     * Carries the queued call to the products library and its reply back; no fact is due before the server has the reply.
     *
     * @param SiteMcpAgent $site Server that waits for the reply
     */
    private function deliverToLibraryAndBack(SiteMcpAgent $site): void
    {
        $call = self::onlyQueued();
        self::assertSame(HilosSignalConstants::HILOS_MCP_OPERATION, $call->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $call->data);
        self::assertInstanceOf(McpOperationRequestSignalData::class, $call->data->data);
        McpOperationDelivery::deliver($call->data->data, $call->signalSource, $this->productsLibrary());

        $reply = self::onlyQueued();
        self::assertSame(HilosSignalConstants::HILOS_SITE_MCP_REPLY, $reply->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $reply->data);
        self::assertSame([], $this->facts);
        $site->onSignalAgent($reply->data, SignalSource::describe($reply->signalSource), $reply->signalName->getName());
    }

    /** @return array{bool, array<string, mixed>} Whether the tool refused, and the content it carries both ways */
    private static function answer(): array
    {
        $reply = self::onlyQueued()->data;
        self::assertInstanceOf(HttpReplyDTO::class, $reply);
        self::assertSame([self::CORRELATION_ID, HttpConstants::HTTP_OK], [$reply->correlationId, $reply->status]);
        $result = json_decode($reply->body, true, flags: JSON_THROW_ON_ERROR)['result'];
        self::assertCount(1, $result['content']);
        self::assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));

        return [$result['isError'], $result['structuredContent']];
    }

    /** @return SignalDTO The only signal waiting in the queue */
    private static function onlyQueued(): SignalDTO
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal;
    }

    /**
     * Takes the one fact of the call that has just ended. Its duration comes from the server's own clock.
     *
     * @param string $operation Operation the call was about
     * @param AnalyticsMcpOutcome $outcome How the call ended
     */
    private function assertOneFact(string $operation, AnalyticsMcpOutcome $outcome): void
    {
        self::assertCount(1, $this->facts);
        $fact = $this->facts[0];
        self::assertIsInt($fact['durationMs']);
        self::assertGreaterThanOrEqual(0, $fact['durationMs']);
        unset($fact['durationMs']);
        self::assertSame(
            [
                'operation' => $operation,
                'level' => McpLevel::READ,
                'outcome' => $outcome,
                'clientName' => null,
                'address' => McpAddress::SITE,
                'visitId' => null,
                'userId' => null,
            ],
            $fact,
        );
        $this->facts = [];
    }

    /**
     * Reads past the ORM what a call could have written.
     *
     * @return array{
     *     products: list<array<string, ?string>>,
     *     stocks: list<array<string, ?string>>,
     *     entries: list<array<string, ?string>>,
     *     receipts: list<array<string, ?string>>
     * } The products, their stock, the whole journal and its receipts
     */
    private static function stored(): array
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());

        return [
            'products' => Database::sql('SELECT * FROM product ORDER BY id')->rows(),
            'stocks' => Database::sql('SELECT * FROM product_warehouse_stock ORDER BY id')->rows(),
            'entries' => Database::sql("SELECT * FROM {$journal}.hilos_change_log ORDER BY id")->rows(),
            'receipts' => Database::sql("SELECT * FROM {$journal}.hilos_change_log_receipt ORDER BY id")->rows(),
        ];
    }
}
