<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Unit;

use Demo\EcommerceShop\Hilos;
use Demo\EcommerceShop\ShopFront\ShopCheckAvailability;
use Demo\EcommerceShop\ShopFront\ShopOpenProduct;
use Hilos\Cluster\ClusterContext;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Environment\EnvAccessor;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use PHPUnit\Framework\TestCase;

final class ShopMcpClusterObservationTest extends TestCase
{
    private ?EnvAccessor $previousEnv;
    private ?ClusterContext $previousCluster;
    private ?AnalyticsCollector $previousCollector;
    private LogLevel $previousWriteLevel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        $this->previousCollector = Hilos::$ac;
        $this->previousWriteLevel = Logger::writeLevel();
        Logger::setWriteLevel(LogLevel::Info);
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$ac = $this->previousCollector;
        Logger::setWriteLevel($this->previousWriteLevel);
        parent::tearDown();
    }

    public function testTheClusterCollectorLogsOneFixedMarkerPerMarkedFact(): void
    {
        $this->configureNode(clustered: true, environment: AppEnv::TEST);
        Hilos::initAnalytics();
        $collector = Hilos::$ac;
        self::assertInstanceOf(AnalyticsCollector::class, $collector);

        $envelope = Logger::AGENT_LOG_MARKER . HilosAgentType::HILOS_SITE_MCP . Logger::AGENT_LOG_FIELD_SEPARATOR
            . Logger::LEVEL_INFO . Logger::AGENT_LOG_FIELD_SEPARATOR;
        $prefix = preg_quote($envelope, '~') . '\[\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\] ';
        $markers = [
            'MCP probe A ok', 'MCP probe A ok', 'MCP probe B ok', 'MCP probe C ok', 'MCP probe D ok', 'MCP probe E ok',
            'MCP probe A mismatch', 'MCP probe A mismatch', 'MCP probe A mismatch', 'MCP probe A mismatch',
            'MCP probe A mismatch', 'MCP probe A mismatch', 'MCP probe A mismatch',
        ];
        $this->expectOutputRegex('~\A' . implode('', array_map(
            static fn (string $marker): string => $prefix . preg_quote($marker, '~') . '\n',
            $markers,
        )) . '\z~');

        $fact = self::fact();
        $collector->logMcpCall($fact);
        $collector->logMcpCall($fact);
        foreach (['stand-stock-B', 'stand-stock-C', 'stand-stock-D', 'stand-stock-E'] as $clientName) {
            $collector->logMcpCall(self::fact(clientName: $clientName, durationMs: 42));
        }

        $collector->logMcpCall(self::fact(operation: ShopOpenProduct::NAME));
        $collector->logMcpCall(self::fact(level: McpLevel::CHANGE));
        $collector->logMcpCall(self::fact(outcome: AnalyticsMcpOutcome::ERROR));
        $collector->logMcpCall(self::fact(address: McpAddress::ADMIN));
        $collector->logMcpCall(self::fact(durationMs: -1));
        $collector->logMcpCall(self::fact(userId: 7));
        $collector->logMcpCall(self::fact(visitId: 'visit-7'));

        foreach ([null, 'Shop Browser', 'stand-stock-a', 'stand-stock-A-dev'] as $clientName) {
            $collector->logMcpCall(self::fact(clientName: $clientName));
        }
        self::assertFalse($collector->hasPendingData());
    }

    public function testDefaultCollectorIsQuietOffTheClusterStandAndAnExplicitCollectorIsKept(): void
    {
        $this->expectOutputString('');
        $fact = self::fact();
        foreach ([[false, AppEnv::TEST], [true, AppEnv::PROD], [true, AppEnv::STAGING]] as [$clustered, $environment]) {
            $this->configureNode($clustered, $environment);
            $previous = Hilos::$ac;
            Hilos::initAnalytics();
            $collector = Hilos::$ac;
            self::assertInstanceOf(AnalyticsCollector::class, $collector);
            self::assertNotSame($previous, $collector);
            $collector->logMcpCall($fact);
        }

        $this->configureNode(clustered: true, environment: AppEnv::TEST);
        $received = [];
        $explicit = new AnalyticsCollector(static function (AnalyticsMcpCall $call) use (&$received): void {
            $received[] = $call;
        });
        Hilos::initAnalytics($explicit);
        self::assertSame($explicit, Hilos::$ac);
        Hilos::$ac->logMcpCall($fact);
        self::assertSame([$fact], $received);
    }

    private function configureNode(bool $clustered, AppEnv $environment): void
    {
        $env = $this->createPartialMock(EnvAccessor::class, ['effectiveValueFor']);
        $env->method('effectiveValueFor')->willReturnMap([
            [EnvConstants::CLUSTER_ENABLED->name, $clustered],
            [EnvConstants::APP_ENV->name, $environment->value],
        ]);
        Hilos::$env = $env;
        Hilos::$cluster = new ClusterContext();
    }

    private static function fact(
        ?string $clientName = 'stand-stock-A',
        string $operation = ShopCheckAvailability::NAME,
        McpLevel $level = McpLevel::READ,
        AnalyticsMcpOutcome $outcome = AnalyticsMcpOutcome::OK,
        McpAddress $address = McpAddress::SITE,
        int $durationMs = 0,
        ?int $userId = null,
        ?string $visitId = null,
    ): AnalyticsMcpCall {
        return new AnalyticsMcpCall($operation, $level, $outcome, $durationMs, $clientName, $address, $visitId, $userId);
    }
}
