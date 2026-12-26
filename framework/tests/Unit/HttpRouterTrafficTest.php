<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\API\Router\HttpRouteTally;
use Hilos\API\Router\HttpRouter;
use Hilos\Constants\AppEnv;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Router accounting uses the registered path, including a template, for each handler outcome. */
final class HttpRouterTrafficTest extends TestCase
{
    /** @throws EnvException When the router's test env cannot be loaded */
    protected function setUp(): void
    {
        parent::setUp();
        if (Hilos::$env === null) {
            Hilos::initEnv(dirname(__DIR__, 2));
        }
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
        $origins = InstallationOrigins::parse('https://example.org', AppEnv::PROD);

        $mcpRouter = new HttpRouter();
        $mcpRouter->addAgentRoute(HttpConstants::METHOD_POST, '/mcp', 'site_mcp_agent');
        $mcpRouter->markMcpRoute(HttpConstants::METHOD_POST, '/mcp');

        $ordinaryRouter = new HttpRouter();
        $ordinaryRouter->addRoute(HttpConstants::METHOD_POST, '/mcp', static fn (): array => ['ok' => true]);

        $markedMcp = $mcpRouter->isMcpRoute(HttpConstants::METHOD_POST, '/mcp');
        $ordinaryMcp = $ordinaryRouter->isMcpRoute(HttpConstants::METHOD_POST, '/mcp');
        self::assertTrue($markedMcp);
        self::assertFalse($ordinaryMcp);

        self::assertSame(
            HttpConstants::HTTP_FORBIDDEN,
            $origins->httpRefusalStatus('example.org', 'https://other.example.org', $markedMcp),
        );
        self::assertSame(
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            $origins->httpRefusalStatus('example.org', 'https://other.example.org', $ordinaryMcp),
        );
        self::assertSame(
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            $origins->httpRefusalStatus('other.example.org', 'https://other.example.org', $markedMcp),
        );
        self::assertSame(
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            $origins->httpRefusalStatus('other.example.org', 'https://other.example.org', $ordinaryMcp),
        );
        self::assertSame(
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            $origins->httpRefusalStatus('other.example.org', null, $markedMcp),
        );
        self::assertSame(
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            $origins->httpRefusalStatus('other.example.org', null, $ordinaryMcp),
        );
        self::assertNull($origins->httpRefusalStatus('example.org', 'https://example.org', $markedMcp));
        self::assertNull($origins->httpRefusalStatus('example.org', 'https://example.org', $ordinaryMcp));
        self::assertNull($origins->httpRefusalStatus('example.org', null, $markedMcp));
        self::assertNull($origins->httpRefusalStatus('example.org', null, $ordinaryMcp));
    }

    /**
     * @param string $path Raw HTTP request path
     * @return array<string, mixed> Request shape for the router
     */
    private static function request(string $path): array
    {
        return [
            HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_GET,
            HttpConstants::REQUEST_KEY_PATH => $path,
            HttpConstants::REQUEST_KEY_HEADERS => [],
        ];
    }
}
