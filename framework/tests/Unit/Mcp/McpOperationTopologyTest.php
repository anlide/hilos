<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Constants\HttpConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpParameter;
use Hilos\Mcp\McpParameterType;
use Hilos\Mcp\McpSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/** Exercises the Site MCP catalog through the facade and startup topology validation. */
final class McpOperationTopologyTest extends TestCase
{
    public function testReadsBothSourcesInOrderAfterTopologyValidation(): void
    {
        McpTopologyProjectHilos::validateTopology();

        self::assertSame(
            [HttpConstants::METHOD_POST => ['/_test/stock' => McpTopologyStockAgent::AGENT_TYPE]],
            McpTopologyProjectHilos::getHttpAgentRoutes(),
        );
        $catalog = Hilos::mcpOperationsOf(McpTopologyProjectHilos::class);
        self::assertSame(['find_operation', 'fixture_stock'], array_column(iterator_to_array($catalog), 'name'));
        self::assertSame(McpSource::HILOS, $catalog->find('find_operation')?->source);
        $stock = $catalog->find('fixture_stock');
        self::assertNotNull($stock);
        self::assertSame(McpSource::PROJECT, $stock->source);
        self::assertEquals([new McpParameter('url', McpParameterType::STRING, true)], $stock->parameters);
    }

    public function testReadsTheActiveAndNamedFacadesAndAcceptsAnEmptyProject(): void
    {
        $previous = Hilos::appClass();
        $binding = new ReflectionProperty(Hilos::class, 'appClass');
        try {
            $binding->setValue(null, McpTopologyProjectHilos::class);
            self::assertSame(['find_operation', 'fixture_stock'], array_column(iterator_to_array(Hilos::mcpOperations()), 'name'));

            McpTopologyOtherHilos::validateTopology();
            $other = Hilos::mcpOperationsOf(McpTopologyOtherHilos::class);
            self::assertSame(['fixture_location'], array_column(iterator_to_array($other), 'name'));
            self::assertSame(McpTopologyLocationAgent::AGENT_TYPE, $other->find('fixture_location')?->agentType);

            McpTopologyEmptyHilos::validateTopology();
            self::assertSame([], iterator_to_array(Hilos::mcpOperationsOf(McpTopologyEmptyHilos::class)));

            // The named facade must validate even when the active facade's declarations are invalid.
            $binding->setValue(null, McpTopologyInvalidHilos::class);
            McpTopologyOtherHilos::validateTopology();
        } finally {
            $binding->setValue(null, $previous);
        }
    }

    /** @return iterable<string, array{McpTopologyProjectHilos, string}> Facades with unusable executor registrations */
    public static function invalidExecutors(): iterable
    {
        yield 'unknown type' => [
            new class extends McpTopologyProjectHilos {
                public const array AGENTS = [];
            },
            'is not registered in AGENTS.',
        ];
        yield 'missing worker' => [
            new class extends McpTopologyProjectHilos {
                public const array AGENTS = [
                    McpTopologyStockAgent::AGENT_TYPE => [AgentRegistryKey::DAEMON => McpTopologyAgentDaemon::class],
                ];
            },
            'must reference an AGENTS entry with a worker class.',
        ];
        yield 'missing daemon' => [
            new class extends McpTopologyProjectHilos {
                public const array AGENTS = [
                    McpTopologyStockAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => McpTopologyStockAgent::class],
                ];
            },
            'must reference an AGENTS entry with a daemon class.',
        ];
        yield 'indexed agent' => [
            new class extends McpTopologyProjectHilos {
                public const array AGENTS = [
                    McpTopologyStockAgent::AGENT_TYPE => self::STOCK_AGENT + [AgentRegistryKey::INDEXED => true],
                ];
            },
            'requires an index to select an agent instance.',
        ];
        yield 'node replica' => [
            new class extends McpTopologyProjectHilos {
                public const array AGENTS = [
                    McpTopologyStockAgent::AGENT_TYPE => self::STOCK_AGENT + [AgentRegistryKey::SCOPE => AgentScope::NODE],
                ];
            },
            'requires a node to select an agent instance.',
        ];
    }

    #[DataProvider('invalidExecutors')]
    public function testTopologyRefusesAnExecutorThatCannotBeAddressedByType(McpTopologyProjectHilos $facade, string $reason): void
    {
        $this->expectException(InvalidTopologyException::class);
        $this->expectExceptionMessage('project[0] ("fixture_stock"): agentType "fixture_stock_agent" ' . $reason);

        $facade::validateTopology();
    }

    public function testTopologyReportsCatalogErrorsAlongsideOtherTopologyErrors(): void
    {
        try {
            McpTopologyInvalidHilos::validateTopology();
            self::fail('Expected topology validation to reject the declarations.');
        } catch (InvalidTopologyException $exception) {
            self::assertStringContainsString('PAGES[fixture_page] class stdClass must extend', $exception->getMessage());
            self::assertStringContainsString(
                'AGENT_HTTP_ROUTES[POST] path /_test/stock must declare a list of header names',
                $exception->getMessage(),
            );
            self::assertStringContainsString(
                'project[1] ("fixture_stock"): parameters[1].type must be string, integer, number, boolean or object.',
                $exception->getMessage(),
            );
            self::assertStringContainsString('project[1]: name "fixture_stock" duplicates project[0].', $exception->getMessage());
        }
    }
}

class McpTopologyEmptyHilos extends Hilos
{
    /** @return HilosDbContext Unused database context */
    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('Topology validation must not create a database context.');
    }
}

abstract class McpTopologyFrameworkHilos extends McpTopologyEmptyHilos
{
    /** @return list<array<string, mixed>> Fixture framework declarations */
    protected static function frameworkMcpOperations(): array
    {
        return [[
            McpOperationKey::NAME => 'find_operation',
            McpOperationKey::TITLE => 'Find an operation',
            McpOperationKey::DESCRIPTION => 'Find an operation by its description.',
            McpOperationKey::ADDRESS => McpAddress::BOTH->value,
            McpOperationKey::ACCESS => McpAccess::GUEST->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::PARAMETERS => [],
            McpOperationKey::DIRECT => true,
            McpOperationKey::AGENT_TYPE => McpTopologyStockAgent::AGENT_TYPE,
        ]];
    }
}

class McpTopologyProjectHilos extends McpTopologyFrameworkHilos
{
    public const array AGENTS = [McpTopologyStockAgent::AGENT_TYPE => self::STOCK_AGENT];

    protected const array STOCK_AGENT = [
        AgentRegistryKey::WORKER => McpTopologyStockAgent::class,
        AgentRegistryKey::DAEMON => McpTopologyAgentDaemon::class,
    ];

    protected const array STOCK_OPERATION = [
        McpOperationKey::NAME => 'fixture_stock',
        McpOperationKey::TITLE => 'Stock record',
        McpOperationKey::DESCRIPTION => 'Read a stock record by URL.',
        McpOperationKey::ADDRESS => McpAddress::SITE->value,
        McpOperationKey::ACCESS => McpAccess::USER->value,
        McpOperationKey::LEVEL => McpLevel::READ->value,
        McpOperationKey::PARAMETERS => [
            [McpOperationKey::NAME => 'url', McpOperationKey::TYPE => McpParameterType::STRING->value, McpOperationKey::REQUIRED => true],
        ],
        McpOperationKey::DIRECT => false,
        McpOperationKey::AGENT_TYPE => McpTopologyStockAgent::AGENT_TYPE,
    ];

    protected const array MCP_OPERATIONS = [self::STOCK_OPERATION];
}

final class McpTopologyOtherHilos extends McpTopologyEmptyHilos
{
    public const array AGENTS = [
        McpTopologyLocationAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => McpTopologyLocationAgent::class,
            AgentRegistryKey::DAEMON => McpTopologyAgentDaemon::class,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ];

    protected const array MCP_OPERATIONS = [[
        McpOperationKey::NAME => 'fixture_location',
        McpOperationKey::TITLE => 'Location',
        McpOperationKey::DESCRIPTION => 'Read the inventory location.',
        McpOperationKey::ADDRESS => McpAddress::SITE->value,
        McpOperationKey::ACCESS => McpAccess::GUEST->value,
        McpOperationKey::LEVEL => McpLevel::READ->value,
        McpOperationKey::PARAMETERS => [],
        McpOperationKey::DIRECT => false,
        McpOperationKey::AGENT_TYPE => McpTopologyLocationAgent::AGENT_TYPE,
    ]];
}

final class McpTopologyInvalidHilos extends McpTopologyProjectHilos
{
    public const array PAGES = ['fixture_page' => stdClass::class];

    public const array AGENTS = [
        McpTopologyStockAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => McpTopologyInvalidHttpAgent::class,
            AgentRegistryKey::DAEMON => McpTopologyAgentDaemon::class,
        ],
    ];

    protected const array MCP_OPERATIONS = [
        self::STOCK_OPERATION,
        [
            ...self::STOCK_OPERATION,
            McpOperationKey::PARAMETERS => [
                [McpOperationKey::NAME => 'url', McpOperationKey::TYPE => McpParameterType::STRING->value, McpOperationKey::REQUIRED => true],
                [McpOperationKey::NAME => 'since', McpOperationKey::TYPE => 'date', McpOperationKey::REQUIRED => false],
            ],
        ],
    ];
}

class McpTopologyStockAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'fixture_stock_agent';

    public const array AGENT_HTTP_ROUTES = [HttpConstants::METHOD_POST => ['/_test/stock' => [HttpConstants::HEADER_CONTENT_TYPE]]];

    public function onStop(): void
    {
    }
}

final class McpTopologyLocationAgent extends McpTopologyStockAgent
{
    public const string AGENT_TYPE = 'fixture_location_agent';

    public const array AGENT_HTTP_ROUTES = [];
}

final class McpTopologyInvalidHttpAgent extends McpTopologyStockAgent
{
    public const array AGENT_HTTP_ROUTES = [HttpConstants::METHOD_POST => ['/_test/stock' => ['alias' => 'X-Label']]];
}

final class McpTopologyAgentDaemon extends AbstractAgentDaemon
{
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}
