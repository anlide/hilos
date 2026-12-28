<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\API\Router\HttpRouter;
use Hilos\API\Router\ParkedHttpRequest;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Daemon\DaemonContext;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Tests AgentHttpRouteRegistry aggregation of AGENT_HTTP_ROUTES into method -> path -> agent type.
 */
final class AgentHttpRouteRegistryTest extends TestCase
{
    public function testRoutesAggregateEveryDeclaredAddressToItsAgentType(): void
    {
        $this->assertSame([
            HttpConstants::METHOD_GET => [
                '/_test/download' => 'download_agent',
                '/_test/preview' => 'download_agent',
                '/_test/status' => 'status_agent',
                '/_test/health' => 'status_agent',
            ],
            HttpConstants::METHOD_POST => [
                '/_test/download' => 'download_agent',
                '/_test/plain' => 'download_agent',
                '/_test/preview' => 'download_agent',
                '/_test/status' => 'status_agent',
            ],
        ], HttpRouteRegistryHilos::getHttpAgentRoutes());
    }

    public function testRoutesSkipNonAgentRegistryEntries(): void
    {
        $this->assertSame([], AgentHttpRouteRegistry::routes([
            'not_agent' => [AgentRegistryKey::WORKER => HttpRequestDTO::class],
            0 => [AgentRegistryKey::WORKER => HttpDownloadRouteAgent::class],
        ]));
    }

    public function testMcpRoutesAggregateDeclaredGetAndPostSubsetViaHilosFacade(): void
    {
        $this->assertSame([], HttpRouteRegistryHilos::getMcpHttpAgentRoutes());

        $this->assertSame([
            HttpConstants::METHOD_GET => [
                '/_test/mcp-stream' => HttpMcpPrimaryRouteAgent::AGENT_TYPE,
            ],
            HttpConstants::METHOD_POST => [
                '/_test/mcp' => HttpMcpPrimaryRouteAgent::AGENT_TYPE,
                '/_test/mcp-admin' => HttpMcpSecondaryRouteAgent::AGENT_TYPE,
            ],
        ], HttpMcpRouteRegistryHilos::getMcpHttpAgentRoutes());
    }

    public function testMcpRoutesSkipNonAgentEntriesMalformedDeclarationsAndUndeclaredRoutes(): void
    {
        $this->assertSame([
            HttpConstants::METHOD_GET => [
                '/_test/own-get' => HttpMalformedMcpRouteAgent::AGENT_TYPE,
            ],
            HttpConstants::METHOD_POST => [
                '/_test/own-post' => HttpMalformedMcpRouteAgent::AGENT_TYPE,
            ],
        ], AgentHttpRouteRegistry::mcpRoutes([
            'not_agent' => [AgentRegistryKey::WORKER => HttpRequestDTO::class],
            'missing_worker' => [],
            0 => [AgentRegistryKey::WORKER => HttpMcpPrimaryRouteAgent::class],
            HttpDownloadRouteAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => HttpDownloadRouteAgent::class],
            HttpMalformedMcpRouteAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => HttpMalformedMcpRouteAgent::class],
            HttpNonListMcpRouteAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => HttpNonListMcpRouteAgent::class],
        ]));
    }

    public function testBootMountsEachPostWithItsOwnHeaderListBeforeApplyingProjectRoutes(): void
    {
        HttpRouteRegistryHilos::validateTopology();

        $daemon = $this->getMockBuilder(DaemonManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createSignalRouter', 'createAgentManagerDaemon', 'httpRoutes', 'registerHttpRouter'])
            ->getMock();
        $daemon->method('httpRoutes')->willReturn([
            [HttpConstants::METHOD_POST, '/_test/preview', static fn (): string => 'Project preview'],
        ]);
        $router = null;
        $daemon->expects(self::once())->method('registerHttpRouter')->willReturnCallback(
            static function (HttpRouter $mountedRouter) use (&$router): void {
                $router = $mountedRouter;
            },
        );

        $binding = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $previousEnv = Hilos::$env;
        $previousRt = Hilos::$rt;
        $previousCluster = Hilos::$cluster;
        $previousAnalytics = Hilos::$ac;
        $backupFlag = EnvConstants::BACKUP_ENABLED->name;
        $previousBackup = getenv($backupFlag);
        $originsKey = EnvConstants::HILOS_ORIGINS->name;
        $previousOrigins = getenv($originsKey);
        try {
            $binding->setValue(null, HttpRouteRegistryHilos::class);
            Hilos::$env = new EnvAccessor();
            Hilos::$rt = null;
            Hilos::$cluster = null;
            Hilos::$ac = null;
            putenv($backupFlag . '=false');
            putenv($originsKey . '=https://example.org');

            $daemon->boot(new DaemonContext(__DIR__, __DIR__));
            self::assertInstanceOf(HttpRouter::class, $router);

            $request = [
                HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_POST,
                HttpConstants::REQUEST_KEY_BODY => "\x00\xff",
                HttpConstants::REQUEST_KEY_HEADERS => [
                    HttpConstants::HEADER_HOST => 'example.org',
                    'X-Label' => 'download label',
                    '01' => 'status label',
                    0 => 'zero',
                ],
            ];
            $download = $router->route($request + [HttpConstants::REQUEST_KEY_PATH => '/_test/download']);
            self::assertInstanceOf(ParkedHttpRequest::class, $download);
            self::assertSame(['x-label' => 'download label', 0 => 'zero'], $download->request->headers);
            self::assertSame('download_agent', $router->agentTypeAt(HttpConstants::METHOD_POST, '/_test/download'));

            $status = $router->route($request + [HttpConstants::REQUEST_KEY_PATH => '/_test/status']);
            self::assertInstanceOf(ParkedHttpRequest::class, $status);
            self::assertSame(['01' => 'status label'], $status->request->headers);
            self::assertSame('status_agent', $router->agentTypeAt(HttpConstants::METHOD_POST, '/_test/status'));

            $plain = $router->route($request + [HttpConstants::REQUEST_KEY_PATH => '/_test/plain']);
            self::assertInstanceOf(ParkedHttpRequest::class, $plain);
            self::assertSame([], $plain->request->headers);
            self::assertSame("\x00\xff", $plain->request->body);

            $get = $router->route([
                HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_GET,
                HttpConstants::REQUEST_KEY_PATH => '/_test/download',
                HttpConstants::REQUEST_KEY_HEADERS => [HttpConstants::HEADER_HOST => 'example.org'],
            ]);
            self::assertInstanceOf(ParkedHttpRequest::class, $get);
            self::assertSame(HttpConstants::METHOD_GET, $get->request->method);

            $preview = $router->route($request + [HttpConstants::REQUEST_KEY_PATH => '/_test/preview']);
            self::assertIsArray($preview);
            self::assertSame('Project preview', $preview[HttpConstants::RESPONSE_KEY_BODY]);
            self::assertNull($router->agentTypeAt(HttpConstants::METHOD_POST, '/_test/preview'));
            self::assertSame('download_agent', $router->agentTypeAt(HttpConstants::METHOD_GET, '/_test/preview'));
        } finally {
            $binding->setValue(null, $previousApp);
            Hilos::$env = $previousEnv;
            Hilos::$rt = $previousRt;
            Hilos::$cluster = $previousCluster;
            Hilos::$ac = $previousAnalytics;
            putenv($previousBackup === false ? $backupFlag : $backupFlag . '=' . $previousBackup);
            putenv($previousOrigins === false ? $originsKey : $originsKey . '=' . $previousOrigins);
        }
    }

    public function testBootAnswersOnlyAtTheAddressesOfTheInstallation(): void
    {
        $handled = 0;
        $daemon = $this->getMockBuilder(DaemonManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['createSignalRouter', 'createAgentManagerDaemon', 'httpRoutes', 'registerHttpRouter'])
            ->getMock();
        $daemon->method('httpRoutes')->willReturn([
            [HttpConstants::METHOD_GET, '/_test/catalog', static function () use (&$handled): string {
                $handled++;

                return 'Project catalog';
            }],
        ]);
        $router = null;
        $daemon->expects(self::once())->method('registerHttpRouter')->willReturnCallback(
            static function (HttpRouter $mountedRouter) use (&$router): void {
                $router = $mountedRouter;
            },
        );

        $binding = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $previousEnv = Hilos::$env;
        $previousRt = Hilos::$rt;
        $previousCluster = Hilos::$cluster;
        $previousAnalytics = Hilos::$ac;
        $backupFlag = EnvConstants::BACKUP_ENABLED->name;
        $previousBackup = getenv($backupFlag);
        $originsKey = EnvConstants::HILOS_ORIGINS->name;
        $previousOrigins = getenv($originsKey);
        try {
            $binding->setValue(null, HttpRouteRegistryHilos::class);
            Hilos::$env = new EnvAccessor();
            Hilos::$rt = null;
            Hilos::$cluster = null;
            Hilos::$ac = null;
            putenv($backupFlag . '=false');
            putenv($originsKey . '=https://example.org');

            $daemon->boot(new DaemonContext(__DIR__, __DIR__));
            self::assertInstanceOf(HttpRouter::class, $router);

            $request = static fn (string $path, string $host): array => [
                HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_GET,
                HttpConstants::REQUEST_KEY_PATH => $path,
                HttpConstants::REQUEST_KEY_HEADERS => [HttpConstants::HEADER_HOST => $host],
            ];
            foreach (['/', '/status', '/_test/download', '/_test/catalog', '/_test/unknown'] as $path) {
                self::assertSame(
                    [
                        'status' => 421,
                        'headers' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
                        'body' => '{"error":"Misdirected Request"}',
                    ],
                    $router->route($request($path, 'old.example.org')),
                    "{$path} asked for at the former domain, left out of HILOS_ORIGINS",
                );
            }
            self::assertSame(0, $handled);

            self::assertInstanceOf(ParkedHttpRequest::class, $router->route($request('/_test/download', 'example.org')));
            $catalog = $router->route($request('/_test/catalog', 'example.org'));
            self::assertIsArray($catalog);
            self::assertSame('Project catalog', $catalog[HttpConstants::RESPONSE_KEY_BODY]);
            self::assertSame(1, $handled);
        } finally {
            $binding->setValue(null, $previousApp);
            Hilos::$env = $previousEnv;
            Hilos::$rt = $previousRt;
            Hilos::$cluster = $previousCluster;
            Hilos::$ac = $previousAnalytics;
            putenv($previousBackup === false ? $backupFlag : $backupFlag . '=' . $previousBackup);
            putenv($previousOrigins === false ? $originsKey : $originsKey . '=' . $previousOrigins);
        }
    }

    public function testBootMarksDeclaredMcpRoutesAndProjectOverrideClearsMark(): void
    {
        HttpMcpRouteRegistryHilos::validateTopology();

        $binding = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $previousEnv = Hilos::$env;
        $previousRt = Hilos::$rt;
        $previousCluster = Hilos::$cluster;
        $previousAnalytics = Hilos::$ac;
        $backupFlag = EnvConstants::BACKUP_ENABLED->name;
        $previousBackup = getenv($backupFlag);
        $originsKey = EnvConstants::HILOS_ORIGINS->name;
        $previousOrigins = getenv($originsKey);
        try {
            $binding->setValue(null, HttpMcpRouteRegistryHilos::class);
            Hilos::$env = new EnvAccessor();
            Hilos::$rt = null;
            Hilos::$cluster = null;
            Hilos::$ac = null;
            putenv($backupFlag . '=false');
            putenv($originsKey . '=https://example.org');

            $routerWithoutOverride = null;
            $plainDaemon = $this->getMockBuilder(DaemonManager::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['createSignalRouter', 'createAgentManagerDaemon', 'httpRoutes', 'registerHttpRouter'])
                ->getMock();
            $plainDaemon->method('httpRoutes')->willReturn([]);
            $plainDaemon->expects(self::once())->method('registerHttpRouter')->willReturnCallback(
                static function (HttpRouter $mountedRouter) use (&$routerWithoutOverride): void {
                    $routerWithoutOverride = $mountedRouter;
                },
            );
            $plainDaemon->boot(new DaemonContext(__DIR__, __DIR__));
            self::assertInstanceOf(HttpRouter::class, $routerWithoutOverride);

            self::assertTrue($routerWithoutOverride->isMcpRoute(HttpConstants::METHOD_POST, '/_test/mcp'));
            self::assertTrue($routerWithoutOverride->isMcpRoute(HttpConstants::METHOD_GET, '/_test/mcp-stream'));
            self::assertTrue($routerWithoutOverride->isMcpRoute(HttpConstants::METHOD_POST, '/_test/mcp-admin'));
            self::assertSame(
                HttpMcpSecondaryRouteAgent::AGENT_TYPE,
                $routerWithoutOverride->agentTypeAt(HttpConstants::METHOD_POST, '/_test/mcp-admin'),
            );
            self::assertFalse($routerWithoutOverride->isMcpRoute(HttpConstants::METHOD_GET, '/_test/mcp-docs'));
            self::assertFalse($routerWithoutOverride->isMcpRoute(HttpConstants::METHOD_POST, '/_test/mcp-hook'));
            self::assertFalse($routerWithoutOverride->isMcpRoute(HttpConstants::METHOD_POST, '/_test/download'));

            $routerWithOverride = null;
            $overrideDaemon = $this->getMockBuilder(DaemonManager::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['createSignalRouter', 'createAgentManagerDaemon', 'httpRoutes', 'registerHttpRouter'])
                ->getMock();
            $overrideDaemon->method('httpRoutes')->willReturn([
                [HttpConstants::METHOD_POST, '/_test/mcp-admin', static fn (): string => 'Project MCP override'],
            ]);
            $overrideDaemon->expects(self::once())->method('registerHttpRouter')->willReturnCallback(
                static function (HttpRouter $mountedRouter) use (&$routerWithOverride): void {
                    $routerWithOverride = $mountedRouter;
                },
            );
            $overrideDaemon->boot(new DaemonContext(__DIR__, __DIR__));
            self::assertInstanceOf(HttpRouter::class, $routerWithOverride);

            self::assertTrue($routerWithOverride->isMcpRoute(HttpConstants::METHOD_POST, '/_test/mcp'));
            self::assertTrue($routerWithOverride->isMcpRoute(HttpConstants::METHOD_GET, '/_test/mcp-stream'));
            self::assertSame(
                HttpMcpPrimaryRouteAgent::AGENT_TYPE,
                $routerWithOverride->agentTypeAt(HttpConstants::METHOD_POST, '/_test/mcp'),
            );
            $parkedMcp = $routerWithOverride->route([
                HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_POST,
                HttpConstants::REQUEST_KEY_PATH => '/_test/mcp',
                HttpConstants::REQUEST_KEY_BODY => '{}',
                HttpConstants::REQUEST_KEY_HEADERS => [HttpConstants::HEADER_HOST => 'example.org', 'MCP-Protocol-Version' => '2026-07-28'],
            ]);
            self::assertInstanceOf(ParkedHttpRequest::class, $parkedMcp);
            self::assertSame(['mcp-protocol-version' => '2026-07-28'], $parkedMcp->request->headers);

            self::assertFalse($routerWithOverride->isMcpRoute(HttpConstants::METHOD_POST, '/_test/mcp-admin'));
            self::assertNull($routerWithOverride->agentTypeAt(HttpConstants::METHOD_POST, '/_test/mcp-admin'));
            $overridden = $routerWithOverride->route([
                HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_POST,
                HttpConstants::REQUEST_KEY_PATH => '/_test/mcp-admin',
                HttpConstants::REQUEST_KEY_HEADERS => [HttpConstants::HEADER_HOST => 'example.org'],
            ]);
            self::assertIsArray($overridden);
            self::assertSame('Project MCP override', $overridden[HttpConstants::RESPONSE_KEY_BODY]);
        } finally {
            $binding->setValue(null, $previousApp);
            Hilos::$env = $previousEnv;
            Hilos::$rt = $previousRt;
            Hilos::$cluster = $previousCluster;
            Hilos::$ac = $previousAnalytics;
            putenv($previousBackup === false ? $backupFlag : $backupFlag . '=' . $previousBackup);
            putenv($previousOrigins === false ? $originsKey : $originsKey . '=' . $previousOrigins);
        }
    }
}

final class HttpDownloadRouteAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'download_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/download', '/_test/preview'],
        HttpConstants::METHOD_POST => [
            '/_test/download' => ['X-Label', '0'],
            '/_test/plain' => [],
            '/_test/preview' => ['X-Label'],
        ],
    ];

    public function onStop(): void
    {
    }
}

final class HttpStatusRouteAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'status_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/status', '/_test/health'],
        HttpConstants::METHOD_POST => ['/_test/status' => ['01']],
    ];

    public function onStop(): void
    {
    }
}

final class HttpSilentRouteAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'silent_agent';

    public function onStop(): void
    {
    }
}

final class HttpMcpPrimaryRouteAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'mcp_primary_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/mcp-stream', '/_test/mcp-docs'],
        HttpConstants::METHOD_POST => [
            '/_test/mcp' => ['MCP-Protocol-Version'],
            '/_test/mcp-hook' => [],
        ],
    ];

    public const array MCP_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/mcp-stream'],
        HttpConstants::METHOD_POST => ['/_test/mcp'],
    ];

    public function onStop(): void
    {
    }
}

final class HttpMcpSecondaryRouteAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'mcp_secondary_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_POST => [
            '/_test/mcp-admin' => [],
        ],
    ];

    public const array MCP_HTTP_ROUTES = [
        HttpConstants::METHOD_POST => ['/_test/mcp-admin'],
    ];

    public function onStop(): void
    {
    }
}

final class HttpMalformedMcpRouteAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'malformed_mcp_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/own-get'],
        HttpConstants::METHOD_POST => [
            '/_test/own-post' => [],
        ],
    ];

    public const array MCP_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/own-get', '', 42, '/_test/missing', '/_test/download'],
        HttpConstants::METHOD_POST => ['/_test/own-post', '/_test/own-get', '/_test/plain'],
    ];

    public function onStop(): void
    {
    }
}

final class HttpNonListMcpRouteAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'non_list_mcp_agent';

    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_GET => ['/_test/non-list-get'],
        HttpConstants::METHOD_POST => [
            '/_test/scalar-post' => [],
        ],
    ];

    public const array MCP_HTTP_ROUTES = [
        0 => ['/_test/non-list-get'],
        '' => ['/_test/non-list-get'],
        HttpConstants::METHOD_GET => ['alias' => '/_test/non-list-get'],
        HttpConstants::METHOD_POST => '/_test/scalar-post',
    ];

    public function onStop(): void
    {
    }
}

final class HttpRouteRegistryHilos extends Hilos
{
    public const array AGENTS = [
        HttpDownloadRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => HttpDownloadRouteAgent::class,
            AgentRegistryKey::DAEMON => HttpRouteRegistryAgentDaemon::class,
        ],
        HttpStatusRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => HttpStatusRouteAgent::class,
            AgentRegistryKey::DAEMON => HttpRouteRegistryAgentDaemon::class,
        ],
        HttpSilentRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => HttpSilentRouteAgent::class,
            AgentRegistryKey::DAEMON => HttpRouteRegistryAgentDaemon::class,
        ],
    ];

    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('HTTP route composition needs no database context');
    }
}

final class HttpMcpRouteRegistryHilos extends Hilos
{
    public const array AGENTS = [
        HttpDownloadRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => HttpDownloadRouteAgent::class,
            AgentRegistryKey::DAEMON => HttpRouteRegistryAgentDaemon::class,
        ],
        HttpMcpPrimaryRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => HttpMcpPrimaryRouteAgent::class,
            AgentRegistryKey::DAEMON => HttpRouteRegistryAgentDaemon::class,
        ],
        HttpMcpSecondaryRouteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => HttpMcpSecondaryRouteAgent::class,
            AgentRegistryKey::DAEMON => HttpRouteRegistryAgentDaemon::class,
        ],
    ];

    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('MCP HTTP route composition needs no database context');
    }
}

final class HttpRouteRegistryAgentDaemon extends AbstractAgentDaemon
{
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}
