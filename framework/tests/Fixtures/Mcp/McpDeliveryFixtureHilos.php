<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpParameterType;

/**
 * Test project that runs the Site MCP server and two executors without a database.
 *
 * A guest calls the quote by its own name; a signed-in person changes a note only through a runner of
 * the change level. Each operation has an agent of its own, so a misrouted call is seen.
 */
class McpDeliveryFixtureHilos extends Hilos
{
    public const string QUOTE = 'fixture_quote';
    public const string NOTE_CHANGE = 'fixture_note_change';

    public const array AGENTS = [
        HilosAgentType::HILOS_SITE_MCP => [
            AgentRegistryKey::WORKER => McpDeliverySiteAgent::class,
            AgentRegistryKey::DAEMON => SiteMcpFixtureAgentDaemon::class,
        ],
        McpDeliveryFixtureQuoteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => McpDeliveryFixtureQuoteAgent::class,
            AgentRegistryKey::DAEMON => McpDeliveryFixtureQuoteAgentDaemon::class,
        ],
        McpDeliveryFixtureNoteAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => McpDeliveryFixtureNoteAgent::class,
            AgentRegistryKey::DAEMON => McpDeliveryFixtureNoteAgentDaemon::class,
        ],
    ];

    protected const array MCP_OPERATIONS = [
        [
            McpOperationKey::NAME => self::QUOTE,
            McpOperationKey::TITLE => 'Quote a price',
            McpOperationKey::DESCRIPTION => 'Quote the price of an order.',
            McpOperationKey::ADDRESS => McpAddress::SITE->value,
            McpOperationKey::ACCESS => McpAccess::GUEST->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::PARAMETERS => [
                [McpOperationKey::NAME => 'amount', McpOperationKey::TYPE => McpParameterType::NUMBER->value, McpOperationKey::REQUIRED => true],
                [McpOperationKey::NAME => 'copies', McpOperationKey::TYPE => McpParameterType::INTEGER->value, McpOperationKey::REQUIRED => false],
                [McpOperationKey::NAME => 'express', McpOperationKey::TYPE => McpParameterType::BOOLEAN->value, McpOperationKey::REQUIRED => false],
                [McpOperationKey::NAME => 'options', McpOperationKey::TYPE => McpParameterType::OBJECT->value, McpOperationKey::REQUIRED => false],
            ],
            McpOperationKey::DIRECT => true,
            McpOperationKey::AGENT_TYPE => McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
        ],
        [
            McpOperationKey::NAME => self::NOTE_CHANGE,
            McpOperationKey::TITLE => 'Change a note',
            McpOperationKey::DESCRIPTION => 'Replace the text of one note.',
            McpOperationKey::ADDRESS => McpAddress::SITE->value,
            McpOperationKey::ACCESS => McpAccess::USER->value,
            McpOperationKey::LEVEL => McpLevel::CHANGE->value,
            McpOperationKey::PARAMETERS => [
                [McpOperationKey::NAME => 'id', McpOperationKey::TYPE => McpParameterType::INTEGER->value, McpOperationKey::REQUIRED => true],
                [McpOperationKey::NAME => 'text', McpOperationKey::TYPE => McpParameterType::STRING->value, McpOperationKey::REQUIRED => true],
            ],
            McpOperationKey::DIRECT => false,
            McpOperationKey::AGENT_TYPE => McpDeliveryFixtureNoteAgent::AGENT_TYPE,
        ],
    ];

    /** @return HilosDbContext Never: nothing in the project reads a database */
    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('The MCP delivery fixture has no database.');
    }
}
