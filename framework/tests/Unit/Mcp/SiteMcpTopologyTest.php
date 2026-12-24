<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureHilos;
use PHPUnit\Framework\TestCase;

/** What a project gets by registering the Site MCP server's agent pair. */
final class SiteMcpTopologyTest extends TestCase
{
    public function testRegisteringThePairIsAValidTopology(): void
    {
        $this->expectNotToPerformAssertions();

        SiteMcpFixtureHilos::validateTopology();
    }

    public function testTheServerAnswersThePostAddressWithItsProtocolHeaders(): void
    {
        self::assertSame(['POST' => ['/mcp' => 'hilos_site_mcp']], SiteMcpFixtureHilos::getHttpAgentRoutes());
        self::assertSame(
            ['MCP-Protocol-Version', 'Mcp-Method', 'Mcp-Name'],
            AgentHttpRouteRegistry::postHeaders(SiteMcpFixtureHilos::AGENTS, HilosAgentType::HILOS_SITE_MCP, '/mcp'),
        );
    }

    public function testTheAddressIsMarkedAsMcp(): void
    {
        self::assertSame(['POST' => ['/mcp' => 'hilos_site_mcp']], SiteMcpFixtureHilos::getMcpHttpAgentRoutes());
    }
}
