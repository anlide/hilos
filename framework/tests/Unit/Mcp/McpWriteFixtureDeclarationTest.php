<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Constants\HilosAgentType;
use Hilos\Hilos;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationDefinition;
use Hilos\Mcp\McpParameter;
use Hilos\Mcp\McpParameterType;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureHilos;
use PHPUnit\Framework\TestCase;

/** The service and project declarations of the write fixture, read through the facade without a database. */
final class McpWriteFixtureDeclarationTest extends TestCase
{
    public function testTheProjectServesItsSiteOperationsInAValidTopology(): void
    {
        $this->expectNotToPerformAssertions();

        McpWriteFixtureHilos::validateTopology();
    }

    public function testTheFourServiceOperationsPrecedeTheFiveProjectOperations(): void
    {
        self::assertSame(
            [
                ['find_operation', McpAddress::BOTH, McpAccess::GUEST, McpLevel::READ, true, HilosAgentType::HILOS_SITE_MCP],
                ['run_read', McpAddress::BOTH, McpAccess::GUEST, McpLevel::READ, true, HilosAgentType::HILOS_SITE_MCP],
                ['run_change', McpAddress::BOTH, McpAccess::GUEST, McpLevel::CHANGE, true, HilosAgentType::HILOS_SITE_MCP],
                ['run_delete', McpAddress::BOTH, McpAccess::GUEST, McpLevel::DELETE, true, HilosAgentType::HILOS_SITE_MCP],
                ['fixture_record_change', McpAddress::SITE, McpAccess::USER, McpLevel::CHANGE, true, 'fixture_record_agent'],
                ['fixture_record_delete', McpAddress::SITE, McpAccess::USER, McpLevel::DELETE, false, 'fixture_record_agent'],
                ['fixture_record_find', McpAddress::SITE, McpAccess::GUEST, McpLevel::READ, false, 'fixture_record_agent'],
                ['fixture_record_inspect', McpAddress::ADMIN, McpAccess::ADMIN, McpLevel::READ, true, 'fixture_record_agent'],
                ['fixture_record_count', McpAddress::SITE, McpAccess::GUEST, McpLevel::READ, true, 'fixture_record_agent'],
            ],
            array_map(
                static fn (McpOperationDefinition $operation): array => [
                    $operation->name,
                    $operation->address,
                    $operation->access,
                    $operation->level,
                    $operation->direct,
                    $operation->agentType,
                ],
                self::operations(),
            ),
        );
    }

    public function testServiceAndProjectParameterListsPreserveOrderAndRequiredFlags(): void
    {
        self::assertEquals(
            [
                [new McpParameter('query', McpParameterType::STRING, true)],
                [new McpParameter('operation', McpParameterType::STRING, true), new McpParameter('params', McpParameterType::OBJECT, false)],
                [new McpParameter('operation', McpParameterType::STRING, true), new McpParameter('params', McpParameterType::OBJECT, false)],
                [new McpParameter('operation', McpParameterType::STRING, true), new McpParameter('params', McpParameterType::OBJECT, false)],
                [new McpParameter('id', McpParameterType::INTEGER, true), new McpParameter('label', McpParameterType::STRING, true)],
                [new McpParameter('id', McpParameterType::INTEGER, true)],
                [new McpParameter('label', McpParameterType::STRING, true)],
                [new McpParameter('id', McpParameterType::INTEGER, true)],
                [new McpParameter('label', McpParameterType::STRING, true)],
            ],
            array_column(self::operations(), 'parameters'),
        );
    }

    /** @return list<McpOperationDefinition> Fixture operations in declaration order */
    private static function operations(): array
    {
        return iterator_to_array(Hilos::mcpOperationsOf(McpWriteFixtureHilos::class), false);
    }
}
