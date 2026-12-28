<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\API\Router\HttpRouteTally;
use Hilos\API\Router\HttpRouter;
use Hilos\API\Router\ParkedHttpRequest;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Router accounting uses the registered path, including a template, for each outcome: a handler's answer
 * and the refusal of a request sent to an address outside the installation.
 *
 * The installation is https://example.org and https://shop.example.org. It moved there from
 * old.example.org, and the mistaken requests come from what still names the former domain.
 */
final class HttpRouterTrafficTest extends TestCase
{
    private const array MISDIRECTED = [
        'status' => 421,
        'headers' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
        'body' => '{"error":"Misdirected Request"}',
    ];

    private ?EnvAccessor $previousEnv = null;

    private string|false $previousOrigins = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        Hilos::$env = new EnvAccessor();
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://example.org,https://shop.example.org');
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        $this->previousOrigins === false
            ? putenv(EnvConstants::HILOS_ORIGINS->name)
            : putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $this->previousOrigins);
        parent::tearDown();
    }

    /** @throws EnvException When the router cannot read the session cookie name */
    public function testHandlerTemplateAndMissingAddress(): void
    {
        $router = new HttpRouter();
        $router->addRoute(HttpConstants::METHOD_GET, '/status', static fn (): array => ['status' => 'ok']);
        $router->addRoute(HttpConstants::METHOD_GET, '/user/{id}', static fn (): array => ['user' => true]);

        $router->route(self::request('/status'));
        $router->route(self::request('/user/1'));
        $router->route(self::request('/user/2'));
        $router->route(self::request('/invented'));

        $now = time();
        self::assertSame(1, $router->traffic()->tally(HttpConstants::METHOD_GET, '/status', $now)->requests);
        self::assertSame(2, $router->traffic()->tally(HttpConstants::METHOD_GET, '/user/{id}', $now)->requests);
        self::assertEquals(new HttpRouteTally(0, 0, 0, null), $router->traffic()->tally(HttpConstants::METHOD_GET, '/user/1', $now));
        self::assertEquals(new HttpRouteTally(1, 0, 0, 0), $router->traffic()->unroutedTally($now));
    }

    public function testADotInARegisteredPathMatchesOnlyADot(): void
    {
        $router = new HttpRouter();
        $router->addRoute(HttpConstants::METHOD_GET, '/.well-known/webauthn', static fn (): array => ['route' => 'static']);
        $router->addRoute(HttpConstants::METHOD_GET, '/files/{name}.json', static fn (): array => ['route' => 'template']);
        $statuses = [
            '/.well-known/webauthn' => 200,
            '/_well-known/webauthn' => 404,
            '/files/report.json' => 200,
            '/files/report_json' => 404,
        ];

        foreach ($statuses as $path => $status) {
            $response = $router->route(self::request($path));
            self::assertIsArray($response);
            self::assertSame($status, $response[HttpConstants::RESPONSE_KEY_STATUS], $path);
        }
    }

    /** @throws EnvException When the router cannot read the session cookie name */
    public function testHandlerExceptionAndAgentAddressOwnership(): void
    {
        $router = new HttpRouter();
        $router->addRoute(HttpConstants::METHOD_GET, '/broken', static function (): never {
            throw new RuntimeException('broken');
        });
        $router->addAgentRoute(HttpConstants::METHOD_GET, '/agent', 'fixture_agent');
        self::assertSame('fixture_agent', $router->agentTypeAt(HttpConstants::METHOD_GET, '/agent'));
        $router->addRoute(HttpConstants::METHOD_GET, '/agent', static fn (): array => ['ok' => true]);
        self::assertNull($router->agentTypeAt(HttpConstants::METHOD_GET, '/agent'));

        $response = $router->route(self::request('/broken'));
        self::assertIsArray($response);
        self::assertSame(HttpConstants::HTTP_INTERNAL_ERROR, $response[HttpConstants::RESPONSE_KEY_STATUS]);
        self::assertSame(1, $router->traffic()->tally(HttpConstants::METHOD_GET, '/broken', time())->serverErrors);
    }

    public function testMarkMcpRouteMarksRegisteredRouteCaseInsensitively(): void
    {
        $router = new HttpRouter();
        $router->addAgentRoute(HttpConstants::METHOD_POST, '/mcp', 'site_mcp_agent');
        $router->addAgentRoute(HttpConstants::METHOD_GET, '/mcp-stream', 'site_mcp_agent');
        $router->addRoute(HttpConstants::METHOD_GET, '/mcp-info', static fn (): array => ['ok' => true]);

        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_POST, '/mcp'));
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_GET, '/mcp-stream'));
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_GET, '/mcp-info'));
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_POST, '/unregistered'));

        $router->markMcpRoute('post', '/mcp');
        $router->markMcpRoute(HttpConstants::METHOD_GET, '/mcp-stream');

        self::assertTrue($router->isMcpRoute(HttpConstants::METHOD_POST, '/mcp'));
        self::assertTrue($router->isMcpRoute('post', '/mcp'));
        self::assertTrue($router->isMcpRoute('Post', '/mcp'));
        self::assertTrue($router->isMcpRoute('get', '/mcp-stream'));
        self::assertTrue($router->isMcpRoute(HttpConstants::METHOD_GET, '/mcp-stream'));
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_GET, '/mcp'));
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_GET, '/mcp-info'));
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_POST, '/unregistered'));
    }

    public function testMarkMcpRouteRejectsUnregisteredRoute(): void
    {
        $router = new HttpRouter();
        $router->addRoute(HttpConstants::METHOD_GET, '/mcp', static fn (): array => ['ok' => true]);
        $router->addRoute(HttpConstants::METHOD_GET, '/user/{id}', static fn (): array => ['ok' => true]);

        try {
            $router->markMcpRoute('post', '/mcp');
            self::fail('Expected LogicException when marking an unregistered method on a registered path');
        } catch (LogicException $exception) {
            self::assertStringContainsString('POST /mcp', $exception->getMessage());
        }
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_POST, '/mcp'));

        try {
            $router->markMcpRoute(HttpConstants::METHOD_GET, '/user/1');
            self::fail('Expected LogicException when marking a concrete path matched only by a template');
        } catch (LogicException $exception) {
            self::assertStringContainsString('GET /user/1', $exception->getMessage());
        }
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_GET, '/user/1'));
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_GET, '/user/{id}'));
    }

    public function testOverridingOrReregisteringRouteClearsMcpMark(): void
    {
        $router = new HttpRouter();
        $router->addAgentRoute(HttpConstants::METHOD_POST, '/mcp', 'site_mcp_agent');
        $router->addAgentRoute(HttpConstants::METHOD_GET, '/mcp', 'site_mcp_agent');
        $router->markMcpRoute(HttpConstants::METHOD_POST, '/mcp');
        $router->markMcpRoute(HttpConstants::METHOD_GET, '/mcp');

        self::assertTrue($router->isMcpRoute(HttpConstants::METHOD_POST, '/mcp'));
        self::assertTrue($router->isMcpRoute(HttpConstants::METHOD_GET, '/mcp'));

        $router->addRoute('post', '/mcp', static fn (): array => ['override' => true]);
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_POST, '/mcp'));
        self::assertNull($router->agentTypeAt(HttpConstants::METHOD_POST, '/mcp'));
        self::assertTrue($router->isMcpRoute(HttpConstants::METHOD_GET, '/mcp'));

        $router->addAgentRoute('get', '/mcp', 'replacement_agent');
        self::assertFalse($router->isMcpRoute(HttpConstants::METHOD_GET, '/mcp'));
        self::assertSame('replacement_agent', $router->agentTypeAt(HttpConstants::METHOD_GET, '/mcp'));
    }

    public function testMarkedMcpRouteDiffersFromOrdinaryMcpPathInOriginRefusalStatus(): void
    {
        $mcpRouter = new HttpRouter(installationAddressRequired: true);
        $mcpRouter->addAgentRoute(HttpConstants::METHOD_POST, '/mcp', 'site_mcp_agent');
        $mcpRouter->markMcpRoute(HttpConstants::METHOD_POST, '/mcp');

        $ordinaryRouter = new HttpRouter(installationAddressRequired: true);
        $ordinaryRouter->addRoute(HttpConstants::METHOD_POST, '/mcp', static fn (): array => ['ok' => true]);

        $formerPage = self::request('/mcp', HttpConstants::METHOD_POST, self::headers('example.org', 'https://old.example.org'));
        self::assertSame(
            [
                'status' => 403,
                'headers' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
                'body' => '{"error":"Forbidden"}',
            ],
            $mcpRouter->route($formerPage),
        );
        self::assertSame(self::MISDIRECTED, $ordinaryRouter->route($formerPage));

        foreach ([null, 'https://old.example.org'] as $origin) {
            $formerHost = self::request('/mcp', HttpConstants::METHOD_POST, self::headers('old.example.org', $origin));
            self::assertSame(self::MISDIRECTED, $mcpRouter->route($formerHost));
            self::assertSame(self::MISDIRECTED, $ordinaryRouter->route($formerHost));
        }

        foreach ([null, 'https://example.org'] as $origin) {
            $own = self::request('/mcp', HttpConstants::METHOD_POST, self::headers('example.org', $origin));
            self::assertInstanceOf(ParkedHttpRequest::class, $mcpRouter->route($own));
            $answer = $ordinaryRouter->route($own);
            self::assertIsArray($answer);
            self::assertSame(200, $answer[HttpConstants::RESPONSE_KEY_STATUS]);
        }
    }

    /** @return iterable<string, array{string, string, ?string, array<string, string>}> Method, path, the registered path that counts it, headers */
    public static function mistakenRequests(): iterable
    {
        $mistakes = [
            'client still set up for the former domain' => self::headers('old.example.org', null),
            'probe that names no Host' => [],
            'page left on the former domain' => self::headers('example.org', 'https://old.example.org'),
        ];
        $addresses = [
            'handler' => [HttpConstants::METHOD_GET, '/status', '/status'],
            'handler of a template' => [HttpConstants::METHOD_GET, '/user/42', '/user/{id}'],
            'agent, GET' => [HttpConstants::METHOD_GET, '/agent', '/agent'],
            'agent, POST' => [HttpConstants::METHOD_POST, '/agent', '/agent'],
            'address without a route' => [HttpConstants::METHOD_GET, '/invented', null],
        ];
        foreach ($mistakes as $mistake => $headers) {
            foreach ($addresses as $address => [$method, $path, $countedAt]) {
                yield "{$mistake}: {$address}" => [$method, $path, $countedAt, $headers];
            }
        }
    }

    /**
     * @param string $method HTTP method
     * @param string $path Request path
     * @param ?string $countedAt Registered path the refusal is counted at; null for the unrouted line
     * @param array<string, string> $headers Request headers
     */
    #[DataProvider('mistakenRequests')]
    public function testARequestToAMistakenAddressIsRefusedAndCountedWhereItWasSent(
        string $method,
        string $path,
        ?string $countedAt,
        array $headers,
    ): void {
        $handled = 0;
        $router = self::installationRouter($handled);

        self::assertSame(self::MISDIRECTED, $router->route(self::request($path, $method, $headers)));

        self::assertSame(0, $handled, 'no handler ran');
        $now = time();
        $refused = new HttpRouteTally(1, 0, 0, 0);
        $untouched = new HttpRouteTally(0, 0, 0, null);
        if ($countedAt !== null) {
            self::assertEquals($refused, $router->traffic()->tally($method, $countedAt, $now));
        }
        self::assertEquals($countedAt === null ? $refused : $untouched, $router->traffic()->unroutedTally($now));
    }

    /** @return iterable<string, array{?string}> Origin beside the installation's own Host */
    public static function listedOrigins(): iterable
    {
        yield 'program, which sends no Origin' => [null];
        yield 'page of the same address' => ['https://example.org'];
        yield 'page of another address on the list' => ['https://shop.example.org'];
    }

    #[DataProvider('listedOrigins')]
    public function testARequestToAnAddressOfTheInstallationIsAnsweredAsBefore(?string $origin): void
    {
        $handled = 0;
        $router = self::installationRouter($handled);
        $headers = self::headers('example.org', $origin);

        foreach (['/status' => 200, '/user/42' => 200, '/invented' => 404] as $path => $status) {
            $response = $router->route(self::request($path, headers: $headers));
            self::assertIsArray($response, $path);
            self::assertSame($status, $response[HttpConstants::RESPONSE_KEY_STATUS], $path);
        }
        self::assertSame(2, $handled);

        foreach ([HttpConstants::METHOD_GET, HttpConstants::METHOD_POST] as $method) {
            $parked = $router->route(self::request('/agent', $method, $headers));
            self::assertInstanceOf(ParkedHttpRequest::class, $parked, $method);
            self::assertSame($method, $parked->request->method);
        }
    }

    /**
     * @param int $handled Runs of the handlers, counted by reference
     * @return HttpRouter Router that answers only at the addresses of the installation
     */
    private static function installationRouter(int &$handled): HttpRouter
    {
        $handler = static function () use (&$handled): array {
            $handled++;

            return ['ok' => true];
        };
        $router = new HttpRouter(installationAddressRequired: true);
        $router->addRoute(HttpConstants::METHOD_GET, '/status', $handler);
        $router->addRoute(HttpConstants::METHOD_GET, '/user/{id}', $handler);
        $router->addAgentRoute(HttpConstants::METHOD_GET, '/agent', 'fixture_agent');
        $router->addAgentRoute(HttpConstants::METHOD_POST, '/agent', 'fixture_agent');

        return $router;
    }

    /**
     * @param string $host Host the client was set up with
     * @param ?string $origin Origin of the page that sends the request; null for a program
     * @return array<string, string> Request headers
     */
    private static function headers(string $host, ?string $origin): array
    {
        return [HttpConstants::HEADER_HOST => $host] + ($origin === null ? [] : [HttpConstants::HEADER_ORIGIN => $origin]);
    }

    /**
     * @param string $path Raw HTTP request path
     * @param string $method HTTP method
     * @param array<string, string> $headers Request headers
     * @return array<string, mixed> Request shape for the router
     */
    private static function request(string $path, string $method = HttpConstants::METHOD_GET, array $headers = []): array
    {
        return [
            HttpConstants::REQUEST_KEY_METHOD => $method,
            HttpConstants::REQUEST_KEY_PATH => $path,
            HttpConstants::REQUEST_KEY_HEADERS => $headers,
        ];
    }
}
