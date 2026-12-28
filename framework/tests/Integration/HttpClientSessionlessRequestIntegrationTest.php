<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\API\Router\HttpRouter;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Auth\Session\SessionToken;
use Hilos\Auth\WebAuthn\WebAuthnRelatedOriginsHandler;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Database\Database;
use Hilos\Database\Exception\DatabaseException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Client\HttpClient;
use Socket;

/**
 * An HTTP request that names no session, from the bytes on the socket to its analytics row (HIL-2663).
 * A request refused for its address is recorded the same way, whatever session it names (HIL-2832).
 *
 * Nothing between the two ends is replaced: the request arrives over a real loopback connection whose
 * peer is configured as the trusted proxy, and its journal is loaded the way the writer loads a file.
 */
final class HttpClientSessionlessRequestIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string PATH = '/hil-2663';

    /** Most bytes read off the proxy's end in one call */
    private const int PEER_READ_BYTES = 65536;

    /** @var list<Socket> Sockets the test owns, closed after it */
    private array $sockets = [];

    /**
     * @throws DatabaseException When the stub schema cannot be built
     */
    protected function setUp(): void
    {
        parent::setUp();

        Hilos::$ac = new AnalyticsCollector();
        putenv(EnvConstants::HILOS_TRUSTED_PROXIES->name . '=127.0.0.1/32');
    }

    /**
     * @throws DatabaseException When the stub schema cannot be dropped
     */
    protected function tearDown(): void
    {
        putenv(EnvConstants::HILOS_TRUSTED_PROXIES->name);
        Hilos::$ac = null;
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        $this->sockets = [];

        parent::tearDown();
    }

    /**
     * @throws HilosException When the request cannot be answered or its journal cannot be loaded
     */
    public function testTheVisitorBehindATrustedProxyIsStoredOnTheRequestAndNoSessionIsOpened(): void
    {
        [$accepted, $proxy] = $this->loopbackPair();
        $router = new HttpRouter();
        $router->addRoute(HttpConstants::METHOD_GET, self::PATH, static fn (): array => ['ok' => true]);
        $client = new HttpClient($accepted);
        $client->setRouter($router);
        $request = 'GET ' . self::PATH . " HTTP/1.1\r\nHost: daemon\r\nX-Real-IP: 203.0.113.7\r\n"
            . "User-Agent: Visitor/1.0\r\nAccept-Language: de-DE,de;q=0.9\r\n\r\n";

        $this->assertSame(strlen($request), socket_write($proxy, $request));
        $client->read();

        $this->assertStringStartsWith('HTTP/1.1 200 OK', (string)socket_read($proxy, self::PEER_READ_BYTES));
        $this->assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        Database::sql(
            'SELECT r.`path`, r.`status_code`, r.`browser_session_id`, INET_NTOA(r.`ipv4`) AS `ipv4`, r.`ipv6`,
                u.`value` AS `user_agent`, l.`value` AS `accept_language`
             FROM `hilos_analytics_api_request` r
             JOIN `hilos_analytics_user_agent` u ON u.`id` = r.`user_agent_id`
             JOIN `hilos_analytics_accept_language` l ON l.`id` = r.`accept_language_id`',
        );
        $this->assertEquals([[
            'path' => self::PATH,
            'status_code' => 200,
            'browser_session_id' => null,
            'ipv4' => '203.0.113.7',
            'ipv6' => null,
            'user_agent' => 'Visitor/1.0',
            'accept_language' => 'de-DE,de;q=0.9',
        ]], Database::rows());
        Database::sql('SELECT COUNT(*) AS `sessions` FROM `hilos_analytics_browser_session`');
        $this->assertEquals([['sessions' => 0]], Database::rows());
    }

    /**
     * @throws HilosException When the request cannot be answered or its journal cannot be loaded
     */
    public function testTheRelatedOriginsDocumentIsServedAndNoSessionIsOpened(): void
    {
        $previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://www.example.org,https://app.example.org:8443');
        try {
            [$accepted, $proxy] = $this->loopbackPair();
            $router = new HttpRouter();
            $router->addRoute(HttpConstants::METHOD_GET, '/.well-known/webauthn', new WebAuthnRelatedOriginsHandler());
            $client = new HttpClient($accepted);
            $client->setRouter($router);
            $request = "GET /.well-known/webauthn HTTP/1.1\r\nHost: www.example.org\r\n\r\n";

            $this->assertSame(strlen($request), socket_write($proxy, $request));
            $client->read();
            $response = (string)socket_read($proxy, self::PEER_READ_BYTES);
        } finally {
            putenv(EnvConstants::HILOS_ORIGINS->name . ($previousOrigins === false ? '' : '=' . $previousOrigins));
        }

        $this->assertStringStartsWith('HTTP/1.1 200 OK', $response);
        $this->assertStringEndsWith(
            "\r\n\r\n" . '{"origins":["https://www.example.org","https://app.example.org:8443"]}',
            $response,
        );
        $this->assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        Database::sql('SELECT `path`, `status_code`, `browser_session_id` FROM `hilos_analytics_api_request`');
        $this->assertEquals([[
            'path' => '/.well-known/webauthn',
            'status_code' => 200,
            'browser_session_id' => null,
        ]], Database::rows());
        Database::sql('SELECT COUNT(*) AS `sessions` FROM `hilos_analytics_browser_session`');
        $this->assertEquals([['sessions' => 0]], Database::rows());
    }

    /**
     * @throws HilosException When the request cannot be answered or its journal cannot be loaded
     */
    public function testARequestStillSentToTheFormerDomainIsRecordedAndOpensNoSession(): void
    {
        $previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://www.example.org');
        try {
            [$accepted, $proxy] = $this->loopbackPair();
            $router = new HttpRouter(installationAddressRequired: true);
            $router->addRoute(HttpConstants::METHOD_GET, self::PATH, static fn (): array => ['ok' => true]);
            $client = new HttpClient($accepted);
            $client->setRouter($router);
            $request = 'GET ' . self::PATH . " HTTP/1.1\r\nHost: old.example.org\r\n"
                . 'Cookie: ' . SessionCookieName::resolve() . '=' . SessionToken::mint() . "\r\n\r\n";

            $this->assertSame(strlen($request), socket_write($proxy, $request));
            $client->read();
            $response = (string)socket_read($proxy, self::PEER_READ_BYTES);
        } finally {
            putenv(EnvConstants::HILOS_ORIGINS->name . ($previousOrigins === false ? '' : '=' . $previousOrigins));
        }

        $this->assertStringStartsWith('HTTP/1.1 421 Misdirected Request', $response);
        $this->assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        Database::sql('SELECT `path`, `status_code`, `browser_session_id` FROM `hilos_analytics_api_request`');
        $this->assertEquals([[
            'path' => self::PATH,
            'status_code' => 421,
            'browser_session_id' => null,
        ]], Database::rows());
        Database::sql('SELECT COUNT(*) AS `sessions` FROM `hilos_analytics_browser_session`');
        $this->assertEquals([['sessions' => 0]], Database::rows());
    }

    /** @return array{Socket, Socket} The end the daemon accepted and the proxy's end, both nonblocking */
    private function loopbackPair(): array
    {
        $listener = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        $this->assertInstanceOf(Socket::class, $listener);
        $this->sockets[] = $listener;
        $this->assertTrue(socket_bind($listener, '127.0.0.1', 0));
        $this->assertTrue(socket_listen($listener, 1));
        $this->assertTrue(socket_getsockname($listener, $host, $port));

        $proxy = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        $this->assertInstanceOf(Socket::class, $proxy);
        $this->sockets[] = $proxy;
        $this->assertTrue(socket_connect($proxy, $host, $port));
        $this->assertTrue(socket_set_nonblock($proxy));
        $accepted = socket_accept($listener);
        $this->assertInstanceOf(Socket::class, $accepted);
        $this->sockets[] = $accepted;
        $this->assertTrue(socket_set_nonblock($accepted));

        return [$accepted, $proxy];
    }
}
