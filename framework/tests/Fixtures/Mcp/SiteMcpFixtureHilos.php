<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;

/** Test project that turned the Site MCP server on and nothing else. */
final class SiteMcpFixtureHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_SITE_MCP => [
            AgentRegistryKey::WORKER => SiteMcpFixtureAgent::class,
            AgentRegistryKey::DAEMON => SiteMcpFixtureAgentDaemon::class,
        ],
    ];

    /** @return HilosDbContext Never: the server reads no database */
    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('The Site MCP fixture has no database.');
    }
}
