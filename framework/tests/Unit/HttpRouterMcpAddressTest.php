<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\API\Router\HttpRouteTally;
use Hilos\API\Router\HttpRouter;
use Hilos\API\Router\ParkedHttpRequest;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Mcp\Site\SiteMcpHttp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The address check of a mounted MCP route: which requests its agent gets and which the router refuses.
 * At the Site server's address the router also refuses a GET and a DELETE no route of the project answers.
 *
 * The installation is https://example.org. The mistakes are those of a site that moved there from
 * old.example.org: a program, a page or the list itself still names the former domain.
 */
final class HttpRouterMcpAddressTest extends TestCase
{
    private const string PROJECT_PATH = '/_project/catalog';

    private ?EnvAccessor $previousEnv = null;

    private ?AnalyticsCollector $previousCollector = null;

    private ?SignalRouter $previousSignalRouter = null;

    private string|false $previousOrigins = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousCollector = Hilos::$ac;
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        Hilos::$env = new EnvAccessor();
        Hilos::$ac = null;
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://example.org');
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        Hilos::$ac = $this->previousCollector;
        Hilos::$sr = $this->previousSignalRouter;
        $this->previousOrigins === false
            ? putenv(EnvConstants::HILOS_ORIGINS->name)
            : putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $this->previousOrigins);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, ?string}> Host outside the installation and the Origin beside it */
    public static function formerHosts(): iterable
    {
        yield 'program still set up for the former domain' => ['old.example.org', null];
        yield 'page of the site still calling the former domain' => ['old.example.org', 'https://example.org'];
        yield 'site opened at a domain left out of HILOS_ORIGINS' => ['old.example.org', 'https://old.example.org'];
    }

    /** @return iterable<string, array{string, ?string}> Every Host and Origin the MCP route refuses here */
    public static function mistakenAddresses(): iterable
    {
        yield from self::formerHosts();
        yield 'page on a domain left out of HILOS_ORIGINS' => ['example.org', 'https://old.example.org'];
    }

    /** @return iterable<string, array{string, string, ?string}> Method the Site server does not serve, sent to a mistaken address */
    public static function unservedMethodsAtMistakenAddresses(): iterable
    {
        foreach ([HttpConstants::METHOD_GET, HttpConstants::METHOD_DELETE] as $method) {
            foreach (self::mistakenAddresses() as $mistake => [$host, $origin]) {
                yield "{$method}: {$mistake}" => [$method, $host, $origin];
            }
        }
    }

    /** @return iterable<string, array{?string}> Origin a correctly set up client sends */
    public static function correctOrigins(): iterable
    {
        yield 'program, which sends no Origin' => [null];
        yield 'page of the site' => ['https://example.org'];
    }

    #[DataProvider('formerHosts')]
    public function testARequestToAHostOutsideTheListIsMisdirected(string $host, ?string $origin): void
    {
        self::assertSame(
            [
                'status' => 421,
                'headers' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
                'body' => '{"error":"Misdirected Request"}',
            ],
            self::router()->route(self::request(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, $host, $origin)),
        );
    }

    public function testAPageOnADomainOutsideTheListIsForbidden(): void
    {
        self::assertSame(
            [
                'status' => 403,
                'headers' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
                'body' => '{"error":"Forbidden"}',
            ],
            self::router()->route(
                self::request(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, 'example.org', 'https://old.example.org'),
            ),
        );
    }

    #[DataProvider('correctOrigins')]
    public function testACorrectlySetUpClientIsParkedForTheAgent(?string $origin): void
    {
        $router = self::router();

        $parked = $router->route(self::request(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, 'example.org', $origin));

        self::assertInstanceOf(ParkedHttpRequest::class, $parked);
        self::assertSame('POST /mcp', "{$parked->request->method} {$parked->request->path}");
        self::assertSame('request body', $parked->request->body);
        self::assertSame(
            0,
            $router->traffic()->tally(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, time())->requests,
            'a parked request is counted with its reply',
        );
    }

    #[DataProvider('mistakenAddresses')]
    public function testTheSameRequestIsParkedOnceTheFormerDomainIsOnTheList(string $host, ?string $origin): void
    {
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://example.org,https://old.example.org');

        self::assertInstanceOf(
            ParkedHttpRequest::class,
            self::router()->route(self::request(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, $host, $origin)),
        );
    }

    public function testARefusalIsRecordedOnTheMcpRouteWithItsStatus(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = new AnalyticsCollector();
        $router = self::router();

        $router->route(self::request(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, 'old.example.org', null));
        $router->route(self::request(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, 'example.org', 'https://old.example.org'));

        $now = time();
        self::assertEquals(
            new HttpRouteTally(2, 0, 0, 0),
            $router->traffic()->tally(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, $now),
        );
        self::assertEquals(new HttpRouteTally(0, 0, 0, null), $router->traffic()->unroutedTally($now));
        self::assertSame([['/mcp', 421, 0], ['/mcp', 403, 0]], self::recordedRequests());
    }

    #[DataProvider('mistakenAddresses')]
    public function testAHandlerAnswersWhateverTheAddress(string $host, ?string $origin): void
    {
        $response = self::router()->route(
            self::request(HttpConstants::METHOD_GET, HttpConstants::PATH_ROOT, $host, $origin),
        );

        self::assertIsArray($response);
        self::assertSame(200, $response[HttpConstants::RESPONSE_KEY_STATUS]);
        self::assertSame('{"answeredBy":"handler"}', $response[HttpConstants::RESPONSE_KEY_BODY]);
    }

    #[DataProvider('mistakenAddresses')]
    public function testAnUnmarkedAgentRouteParksWhateverTheAddress(string $host, ?string $origin): void
    {
        $router = self::router();

        foreach ([HttpConstants::METHOD_GET, HttpConstants::METHOD_POST] as $method) {
            $parked = $router->route(self::request($method, self::PROJECT_PATH, $host, $origin));

            self::assertInstanceOf(ParkedHttpRequest::class, $parked, $method);
            self::assertSame($method, $parked->request->method);
        }
    }

    #[DataProvider('mistakenAddresses')]
    public function testAProjectRouteInPlaceOfTheMcpOneAnswersWhateverTheAddress(string $host, ?string $origin): void
    {
        $router = self::router();
        $router->addRoute(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, static fn (): array => ['answeredBy' => 'project']);

        $response = $router->route(self::request(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, $host, $origin));

        self::assertIsArray($response);
        self::assertSame(200, $response[HttpConstants::RESPONSE_KEY_STATUS]);
        self::assertSame('{"answeredBy":"project"}', $response[HttpConstants::RESPONSE_KEY_BODY]);
    }

    public function testAGetAndADeleteToTheSiteServerAreToldToUsePost(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = new AnalyticsCollector();
        $router = self::router();
        $refusal = ['status' => 405, 'headers' => ['Allow' => 'POST', 'Cache-Control' => 'no-store'], 'body' => ''];
        $stream = self::request(HttpConstants::METHOD_GET, SiteMcpHttp::PATH, 'example.org', null);
        $stream[HttpConstants::REQUEST_KEY_HEADERS]['Accept'] = 'text/event-stream';

        self::assertSame($refusal, $router->route($stream));
        self::assertSame(
            $refusal,
            $router->route(self::request(HttpConstants::METHOD_DELETE, SiteMcpHttp::PATH, 'example.org', 'https://example.org')),
        );
        self::assertSame(
            $refusal,
            $router->route(self::request('get', SiteMcpHttp::PATH, 'example.org', null)),
            'the method is read in any case, as for a registered route',
        );

        $now = time();
        self::assertEquals(new HttpRouteTally(3, 0, 0, 0), $router->traffic()->unroutedTally($now));
        self::assertEquals(
            new HttpRouteTally(0, 0, 0, null),
            $router->traffic()->tally(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, $now),
        );
        self::assertSame([['/mcp', 405, 0], ['/mcp', 405, 0], ['/mcp', 405, 0]], self::recordedRequests());
    }

    #[DataProvider('unservedMethodsAtMistakenAddresses')]
    public function testAMistakenAddressIsRefusedBeforeTheMethod(string $method, string $host, ?string $origin): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = new AnalyticsCollector();
        $router = self::router();
        [$status, $body] = $host === 'example.org'
            ? [403, '{"error":"Forbidden"}']
            : [421, '{"error":"Misdirected Request"}'];

        self::assertSame(
            [
                'status' => $status,
                'headers' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
                'body' => $body,
            ],
            $router->route(self::request($method, SiteMcpHttp::PATH, $host, $origin)),
        );
        self::assertEquals(new HttpRouteTally(1, 0, 0, 0), $router->traffic()->unroutedTally(time()));
        self::assertSame([['/mcp', $status, 0]], self::recordedRequests());
    }

    public function testAnythingElseWithoutARouteStaysNotFound(): void
    {
        $replaced = self::router();
        $replaced->addRoute(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, static fn (): array => ['answeredBy' => 'project']);
        $unmarked = new HttpRouter();
        $unmarked->addAgentRoute(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, HilosAgentType::HILOS_SITE_MCP);
        $foreign = new HttpRouter();
        $foreign->addAgentRoute(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, 'project_agent');
        $foreign->markMcpRoute(HttpConstants::METHOD_POST, SiteMcpHttp::PATH);
        $cases = [
            'no server at the address' => [new HttpRouter(), HttpConstants::METHOD_GET, SiteMcpHttp::PATH],
            'the project answers POST itself' => [$replaced, HttpConstants::METHOD_GET, SiteMcpHttp::PATH],
            'the address is not marked as MCP' => [$unmarked, HttpConstants::METHOD_DELETE, SiteMcpHttp::PATH],
            'an MCP server of another agent' => [$foreign, HttpConstants::METHOD_DELETE, SiteMcpHttp::PATH],
            'HEAD' => [self::router(), 'HEAD', SiteMcpHttp::PATH],
            'another method' => [self::router(), HttpConstants::METHOD_PUT, SiteMcpHttp::PATH],
            'another path' => [self::router(), HttpConstants::METHOD_GET, SiteMcpHttp::PATH . '/info'],
        ];

        foreach ($cases as $case => [$router, $method, $path]) {
            self::assertSame(
                ['status' => 404, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"error":"Not Found"}'],
                $router->route(self::request($method, $path, 'example.org', null)),
                $case,
            );
        }
    }

    public function testAProjectRouteAtTheSiteAddressAnswersItsMethodAndIsListedForTheOther(): void
    {
        $router = self::router();
        $handled = 0;
        $router->addRoute(HttpConstants::METHOD_DELETE, '/{page}', static function () use (&$handled): array {
            $handled++;

            return ['answeredBy' => 'project'];
        });

        $answer = $router->route(self::request(HttpConstants::METHOD_DELETE, SiteMcpHttp::PATH, 'old.example.org', null));

        self::assertIsArray($answer);
        self::assertSame(200, $answer[HttpConstants::RESPONSE_KEY_STATUS]);
        self::assertSame('{"answeredBy":"project"}', $answer[HttpConstants::RESPONSE_KEY_BODY]);
        self::assertSame(
            ['status' => 405, 'headers' => ['Allow' => 'DELETE, POST', 'Cache-Control' => 'no-store'], 'body' => ''],
            $router->route(self::request(HttpConstants::METHOD_GET, SiteMcpHttp::PATH, 'example.org', null)),
        );
        self::assertSame(1, $handled, 'listing the methods runs no handler');
    }

    /** @return HttpRouter A mounted MCP route beside an ordinary handler and another agent's addresses */
    private static function router(): HttpRouter
    {
        $router = new HttpRouter();
        $router->addRoute(HttpConstants::METHOD_GET, HttpConstants::PATH_ROOT, static fn (): array => ['answeredBy' => 'handler']);
        $router->addAgentRoute(HttpConstants::METHOD_GET, self::PROJECT_PATH, 'project_agent');
        $router->addAgentRoute(HttpConstants::METHOD_POST, self::PROJECT_PATH, 'project_agent');
        $router->addAgentRoute(HttpConstants::METHOD_POST, SiteMcpHttp::PATH, HilosAgentType::HILOS_SITE_MCP);
        $router->markMcpRoute(HttpConstants::METHOD_POST, SiteMcpHttp::PATH);

        return $router;
    }

    /**
     * @param string $method HTTP method
     * @param string $path Request path
     * @param string $host Host the client was set up with
     * @param ?string $origin Origin of the page that sends the request; null for a program
     * @return array<string, mixed> Request shape for the router
     */
    private static function request(string $method, string $path, string $host, ?string $origin): array
    {
        return [
            HttpConstants::REQUEST_KEY_METHOD => $method,
            HttpConstants::REQUEST_KEY_PATH => $path,
            HttpConstants::REQUEST_KEY_HEADERS => [HttpConstants::HEADER_HOST => $host]
                + ($origin === null ? [] : [HttpConstants::HEADER_ORIGIN => $origin]),
            HttpConstants::REQUEST_KEY_BODY => 'request body',
        ];
    }

    /** @return list<array{string, int, int}> Path, status and duration of each request in the analytics journal */
    private static function recordedRequests(): array
    {
        Hilos::$ac?->flush();
        $signal = Hilos::$sr?->getNextQueuedSignal();
        self::assertInstanceOf(AgentSignalData::class, $signal?->data);
        self::assertInstanceOf(AnalyticsJournalAppendSignalData::class, $signal->data->data);

        return array_map(static function (string $line): array {
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            return [$record['path'], $record['status'], $record['durationMs']];
        }, $signal->data->data->lines);
    }
}
