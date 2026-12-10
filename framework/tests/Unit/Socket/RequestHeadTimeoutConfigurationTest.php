<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\NodeRole;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Server\WebSocketServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** Startup and operator reloads at the HTTP and Upgrade listening boundaries. */
final class RequestHeadTimeoutConfigurationTest extends TestCase
{
    private ?EnvAccessor $previousEnv;

    /** @var array<string, string|false> Original process overrides */
    private array $process = [];

    private string $activeFile;

    /** @return iterable<string, array{class-string<HttpServer|WebSocketServer>}> Daemon server types */
    public static function listeners(): iterable
    {
        yield 'HTTP' => [HttpServer::class];
        yield 'Upgrade' => [HeadTimeoutUpgradeServer::class];
    }

    /**
     * @param class-string<HttpServer|WebSocketServer> $serverClass Server the daemon would construct before binding
     */
    #[DataProvider('listeners')]
    public function testTheActiveFileIsCheckedBeforeOpeningTheListener(string $serverClass): void
    {
        $this->writeActiveFile('10 seconds');
        Hilos::$env->load($this->activeFile);

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage(EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS->name);
        new $serverClass('127.0.0.1', 0);
    }

    public function testStartsWithTheDefaultAndThenUsesTheActiveFileAndProcessOverride(): void
    {
        $key = EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS;
        $this->assertSame(10_000, $this->readStartupTimeout());
        $this->writeActiveFile('2000');
        $this->assertSame(2_000, $this->readStartupTimeout());
        putenv($key->name . '=3000');
        $this->assertSame(3_000, $this->readStartupTimeout());
        putenv($key->name . '=');
        $this->assertSame(10_000, $this->readStartupTimeout());
    }

    public function testClusterReloadKeepsTheLastAcceptedDeadlineAndPublishesTheCorrection(): void
    {
        putenv('CLUSTER_NODE_ID=local');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_PEER_ADVERTISE=127.0.0.1:7000');
        $this->writeActiveFile('2000');
        Hilos::$env->load($this->activeFile);
        $cluster = new ClusterContext();
        $registry = $cluster->registry();
        $server = new HeadTimeoutUpgradeServer('127.0.0.1', 0);
        self::assertTrue($server->start());

        try {
            $first = $this->connect($server);
            $this->assertDeadline($first, 2_000);
            $this->writeActiveFile('10 seconds');
            $key = EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS;
            try {
                $cluster->reload();
                self::fail('The cluster accepted an invalid request head timeout');
            } catch (EnvInvalidValueException $error) {
                self::assertStringContainsString($key->name, $error->getMessage());
            }

            self::assertSame('10 seconds', Hilos::$env->resolutionOnDisk($key, Hilos::$env->readFilesFromDisk())->value);
            $this->assertDeadline($this->connect($server), 2_000);

            $this->writeActiveFile('3000', NodeRole::Slave);
            try {
                $cluster->reload();
                self::fail('The cluster accepted a change to the startup role');
            } catch (ClusterConfigurationException $error) {
                self::assertStringContainsString(EnvConstants::CLUSTER_NODE_ROLE->name, $error->getMessage());
            }
            self::assertSame(NodeRole::Master->value, Hilos::$env[EnvConstants::CLUSTER_NODE_ROLE]->string());
            self::assertSame(NodeRole::Master, $cluster->identity()->role);
            self::assertSame($registry, $cluster->registry());
            $this->assertDeadline($this->connect($server), 2_000);

            $this->writeActiveFile('3000', clusterEnabled: false);
            try {
                $cluster->reload();
                self::fail('The reload accepted a disabled cluster');
            } catch (ClusterDisabledException $error) {
                self::assertStringContainsString('cluster mode is disabled', $error->getMessage());
            }
            self::assertSame($registry, $cluster->registry());
            $this->assertDeadline($this->connect($server), 2_000);

            $this->writeActiveFile('3000');
            putenv($key->name . '=incorrect');
            try {
                $cluster->reload();
                self::fail('The cluster accepted an invalid process override');
            } catch (EnvInvalidValueException $error) {
                self::assertStringContainsString($key->name, $error->getMessage());
            }
            $this->assertDeadline($this->connect($server), 2_000);
            putenv($key->name);

            self::assertFalse($cluster->reload(), 'A deadline-only change leaves membership unchanged');
            $this->assertDeadline($this->connect($server), 3_000);
            $this->assertDeadline($first, 2_000);
        } finally {
            $server->stop();
        }
    }

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        foreach ([
            EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS,
            EnvConstants::CLUSTER_ENABLED,
            EnvConstants::CLUSTER_NODE_ID,
            EnvConstants::CLUSTER_NODE_NAME,
            EnvConstants::CLUSTER_NODE_ROLE,
            EnvConstants::CLUSTER_PEER_ADVERTISE,
        ] as $key) {
            $this->process[$key->name] = getenv($key->name);
            putenv($key->name);
        }
        $this->activeFile = tempnam(sys_get_temp_dir(), 'hilos-head-timeout-');
        Hilos::$env = new EnvAccessor();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        foreach ($this->process as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        unlink($this->activeFile);
        parent::tearDown();
    }

    /**
     * @param string $timeout Timeout text written by the operator
     * @param NodeRole $role Configured cluster role
     * @param bool $clusterEnabled Whether the file enables cluster mode
     */
    private function writeActiveFile(string $timeout, NodeRole $role = NodeRole::Master, bool $clusterEnabled = true): void
    {
        $timeoutKey = EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS->name;
        $roleKey = EnvConstants::CLUSTER_NODE_ROLE->name;
        $enabledKey = EnvConstants::CLUSTER_ENABLED->name;
        $enabled = $clusterEnabled ? 'true' : 'false';
        self::assertNotFalse(file_put_contents($this->activeFile, "$timeoutKey=$timeout\n$roleKey={$role->value}\n$enabledKey=$enabled\n"));
    }

    /** @return int Timeout the HTTP client captured during construction */
    private function readStartupTimeout(): int
    {
        Hilos::$env->load($this->activeFile);
        $server = new HttpServer('127.0.0.1', 0);
        self::assertTrue($server->start());
        try {
            $client = $this->connect($server);
            try {
                self::assertInstanceOf(HttpClient::class, $client);
                return new ReflectionProperty(HttpClient::class, 'requestHeadTimeoutMs')->getValue($client);
            } finally {
                $server->dropClient($client);
            }
        } finally {
            $server->stop();
        }
    }

    /**
     * @param AbstractServer $server A listening loopback server
     * @return HttpClient|WebSocketClient Newly accepted connection
     */
    private function connect(AbstractServer $server): HttpClient|WebSocketClient
    {
        self::assertTrue(socket_getsockname($server->getSocket(), $host, $port));
        $peer = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertNotFalse($peer);
        try {
            self::assertTrue(socket_connect($peer, $host, $port));
            $client = $server->acceptConnection();
            self::assertTrue($client instanceof HttpClient || $client instanceof WebSocketClient);
            return $client;
        } finally {
            socket_close($peer);
        }
    }

    /**
     * @param HttpClient|WebSocketClient $client Connection accepted on the controlled clock
     * @param int $timeoutMs Expected duration from accept
     */
    private function assertDeadline(HttpClient|WebSocketClient $client, int $timeoutMs): void
    {
        self::assertInstanceOf(WebSocketClient::class, $client);
        self::assertSame(
            (float)(HeadTimeoutUpgradeServer::ACCEPTED_AT_MS + $timeoutMs),
            new ReflectionProperty(WebSocketClient::class, 'requestHeadDeadlineMs')->getValue($client),
        );
    }
}

/** Upgrade listener whose clients share a fixed accept time. */
final class HeadTimeoutUpgradeServer extends WebSocketServer
{
    public const int ACCEPTED_AT_MS = 40_000;

    /**
     * @param resource|object $socket Accepted connection
     * @return WebSocketClientInterface Upgrade client using the controlled clock
     */
    protected function onCreateClient($socket): WebSocketClientInterface
    {
        return new class ($socket) extends WebSocketClient {
            /** @return int Fixed monotonic accept time in milliseconds */
            protected function deliveryNowMs(): int
            {
                return HeadTimeoutUpgradeServer::ACCEPTED_AT_MS;
            }

            /**
             * The test leaves every connection in its Upgrade head phase.
             *
             * @param array<string, string> $headers Upgrade request headers
             * @param string $acceptKey Connection identifier
             * @param array<string, string> $cookies Request cookies
             * @param ?string $clientIp Peer address when available
             * @param RequestQueryParams $queryParams Upgrade request query
             */
            protected function onHandshake(
                array $headers,
                string $acceptKey,
                array $cookies,
                ?string $clientIp,
                RequestQueryParams $queryParams,
            ): void {
            }
        };
    }

    /** This listener just opens the socket. */
    protected function onStart(): void
    {
    }
}
