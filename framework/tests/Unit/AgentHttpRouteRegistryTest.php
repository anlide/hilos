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
        try {
            $binding->setValue(null, HttpRouteRegistryHilos::class);
            Hilos::$env = new EnvAccessor();
            Hilos::$rt = null;
            Hilos::$cluster = null;
            Hilos::$ac = null;
            putenv($backupFlag . '=false');

            $daemon->boot(new DaemonContext(__DIR__, __DIR__));
            self::assertInstanceOf(HttpRouter::class, $router);

            $request = [
                HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_POST,
                HttpConstants::REQUEST_KEY_BODY => "\x00\xff",
                HttpConstants::REQUEST_KEY_HEADERS => ['X-Label' => 'download label', '01' => 'status label', 0 => 'zero'],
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

final class HttpRouteRegistryAgentDaemon extends AbstractAgentDaemon
{
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}
