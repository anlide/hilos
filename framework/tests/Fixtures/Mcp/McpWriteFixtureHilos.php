<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpParameterType;

/**
 * Test project with one record. A guest can find or count it by label, a signed-in person can
 * change or delete it on the site, and an administrator can inspect it in the admin catalog.
 *
 * The Site MCP server hands the site operations to the record's agent.
 *
 * Change and delete differ in direct on purpose: one may be called by its own name, the other only
 * through the common tool.
 */
final class McpWriteFixtureHilos extends Hilos
{
    public const string CHANGE = 'fixture_record_change';
    public const string DELETE = 'fixture_record_delete';
    public const string FIND = 'fixture_record_find';
    public const string INSPECT = 'fixture_record_inspect';
    public const string COUNT = 'fixture_record_count';

    public const array AGENTS = [
        HilosAgentType::HILOS_SITE_MCP => [
            AgentRegistryKey::WORKER => McpDeliverySiteAgent::class,
            AgentRegistryKey::DAEMON => SiteMcpFixtureAgentDaemon::class,
        ],
        McpWriteFixtureAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => McpWriteFixtureAgent::class,
            AgentRegistryKey::DAEMON => McpWriteFixtureAgentDaemon::class,
        ],
    ];

    protected const array FEATURES = [HilosFeature::CHANGE_LOG];

    protected const array MCP_OPERATIONS = [
        [
            McpOperationKey::NAME => self::CHANGE,
            McpOperationKey::TITLE => 'Change a record',
            McpOperationKey::DESCRIPTION => 'Replace the label of one record.',
            McpOperationKey::ADDRESS => McpAddress::SITE->value,
            McpOperationKey::ACCESS => McpAccess::USER->value,
            McpOperationKey::LEVEL => McpLevel::CHANGE->value,
            McpOperationKey::PARAMETERS => [
                [McpOperationKey::NAME => 'id', McpOperationKey::TYPE => McpParameterType::INTEGER->value, McpOperationKey::REQUIRED => true],
                [McpOperationKey::NAME => 'label', McpOperationKey::TYPE => McpParameterType::STRING->value, McpOperationKey::REQUIRED => true],
            ],
            McpOperationKey::DIRECT => true,
            McpOperationKey::AGENT_TYPE => McpWriteFixtureAgent::AGENT_TYPE,
        ],
        [
            McpOperationKey::NAME => self::DELETE,
            McpOperationKey::TITLE => 'Delete a record',
            McpOperationKey::DESCRIPTION => 'Delete one record.',
            McpOperationKey::ADDRESS => McpAddress::SITE->value,
            McpOperationKey::ACCESS => McpAccess::USER->value,
            McpOperationKey::LEVEL => McpLevel::DELETE->value,
            McpOperationKey::PARAMETERS => [
                [McpOperationKey::NAME => 'id', McpOperationKey::TYPE => McpParameterType::INTEGER->value, McpOperationKey::REQUIRED => true],
            ],
            McpOperationKey::DIRECT => false,
            McpOperationKey::AGENT_TYPE => McpWriteFixtureAgent::AGENT_TYPE,
        ],
        [
            McpOperationKey::NAME => self::FIND,
            McpOperationKey::TITLE => 'Find records',
            McpOperationKey::DESCRIPTION => 'List the records with one label.',
            McpOperationKey::ADDRESS => McpAddress::SITE->value,
            McpOperationKey::ACCESS => McpAccess::GUEST->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::PARAMETERS => [
                [McpOperationKey::NAME => 'label', McpOperationKey::TYPE => McpParameterType::STRING->value, McpOperationKey::REQUIRED => true],
            ],
            McpOperationKey::DIRECT => false,
            McpOperationKey::AGENT_TYPE => McpWriteFixtureAgent::AGENT_TYPE,
        ],
        [
            McpOperationKey::NAME => self::INSPECT,
            McpOperationKey::TITLE => 'Inspect a record',
            McpOperationKey::DESCRIPTION => 'Read one record.',
            McpOperationKey::ADDRESS => McpAddress::ADMIN->value,
            McpOperationKey::ACCESS => McpAccess::ADMIN->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::PARAMETERS => [
                [McpOperationKey::NAME => 'id', McpOperationKey::TYPE => McpParameterType::INTEGER->value, McpOperationKey::REQUIRED => true],
            ],
            McpOperationKey::DIRECT => true,
            McpOperationKey::AGENT_TYPE => McpWriteFixtureAgent::AGENT_TYPE,
        ],
        [
            McpOperationKey::NAME => self::COUNT,
            McpOperationKey::TITLE => 'Число записей с меткой',
            McpOperationKey::DESCRIPTION => 'Считает записи с указанной меткой',
            McpOperationKey::ADDRESS => McpAddress::SITE->value,
            McpOperationKey::ACCESS => McpAccess::GUEST->value,
            McpOperationKey::LEVEL => McpLevel::READ->value,
            McpOperationKey::PARAMETERS => [
                [McpOperationKey::NAME => 'label', McpOperationKey::TYPE => McpParameterType::STRING->value, McpOperationKey::REQUIRED => true],
            ],
            McpOperationKey::DIRECT => true,
            McpOperationKey::AGENT_TYPE => McpWriteFixtureAgent::AGENT_TYPE,
        ],
    ];

    /** @return HilosDbContext Context that also mounts the fixture record */
    protected static function createDb(): HilosDbContext
    {
        return new McpWriteFixtureDb();
    }
}
