<?php

declare(strict_types=1);

namespace Hilos\Mcp;

use Hilos\Constants\HilosAgentType;

/**
 * Permanent Site MCP operations and their reserved names.
 *
 * @internal
 */
final class McpServiceOperations
{
    public const string FIND_OPERATION = 'find_operation';
    public const string RUN_READ = 'run_read';
    public const string RUN_CHANGE = 'run_change';
    public const string RUN_DELETE = 'run_delete';
    public const string RUNNER_PARAMS = 'params';

    private const array OPERATIONS = [
        self::FIND_OPERATION => [
            McpOperationKey::LEVEL => McpLevel::READ,
            McpOperationKey::TITLE => 'Find an operation',
            McpOperationKey::DESCRIPTION => 'Search for operations available to you and get their exact names, descriptions and parameters.',
        ],
        self::RUN_READ => [
            McpOperationKey::LEVEL => McpLevel::READ,
            McpOperationKey::TITLE => 'Run a read operation',
            McpOperationKey::DESCRIPTION => 'Run an operation at the read level by its exact name from find_operation.'
                . ' Access to the target is checked separately.',
        ],
        self::RUN_CHANGE => [
            McpOperationKey::LEVEL => McpLevel::CHANGE,
            McpOperationKey::TITLE => 'Run a change operation',
            McpOperationKey::DESCRIPTION => 'Run an operation at the change level by its exact name from find_operation.'
                . ' Access to the target is checked separately.',
        ],
        self::RUN_DELETE => [
            McpOperationKey::LEVEL => McpLevel::DELETE,
            McpOperationKey::TITLE => 'Run a delete operation',
            McpOperationKey::DESCRIPTION => 'Run an operation at the delete level by its exact name from find_operation.'
                . ' Access to the target is checked separately.',
        ],
    ];

    private const array SEARCH_PARAMETERS = [
        [McpOperationKey::NAME => 'query', McpOperationKey::TYPE => McpParameterType::STRING->value, McpOperationKey::REQUIRED => true],
    ];

    private const array RUNNER_PARAMETERS = [
        [McpOperationKey::NAME => 'operation', McpOperationKey::TYPE => McpParameterType::STRING->value, McpOperationKey::REQUIRED => true],
        [
            McpOperationKey::NAME => self::RUNNER_PARAMS,
            McpOperationKey::TYPE => McpParameterType::OBJECT->value,
            McpOperationKey::REQUIRED => false,
        ],
    ];

    /**
     * @param string $name Exact operation name
     * @return ?McpLevel Reserved level, or null for a name that is not reserved
     */
    public static function levelOf(string $name): ?McpLevel
    {
        return self::OPERATIONS[$name][McpOperationKey::LEVEL] ?? null;
    }

    /** @return list<array<string, mixed>> Framework operation declarations in catalog order */
    public static function declarations(): array
    {
        $declarations = [];
        foreach (self::OPERATIONS as $name => $operation) {
            $declarations[] = [
                McpOperationKey::NAME => $name,
                McpOperationKey::TITLE => $operation[McpOperationKey::TITLE],
                McpOperationKey::DESCRIPTION => $operation[McpOperationKey::DESCRIPTION],
                McpOperationKey::ADDRESS => McpAddress::BOTH->value,
                McpOperationKey::ACCESS => McpAccess::GUEST->value,
                McpOperationKey::LEVEL => $operation[McpOperationKey::LEVEL]->value,
                McpOperationKey::PARAMETERS => $name === self::FIND_OPERATION ? self::SEARCH_PARAMETERS : self::RUNNER_PARAMETERS,
                McpOperationKey::DIRECT => true,
                McpOperationKey::AGENT_TYPE => HilosAgentType::HILOS_SITE_MCP,
            ];
        }

        return $declarations;
    }
}
