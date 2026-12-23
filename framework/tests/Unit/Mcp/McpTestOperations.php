<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationCatalog;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\McpParameterType;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureAgent;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureHilos;

/** Builds catalogs whose operations differ only in what admission looks at. */
final class McpTestOperations
{
    /**
     * @param list<array<string, mixed>> $project Project declarations
     * @param list<array<string, mixed>> $framework Hilos declarations
     * @return McpOperationCatalog Catalog of both lists
     */
    public static function catalog(array $project, array $framework = []): McpOperationCatalog
    {
        return McpOperationCatalog::fromDeclarations($framework, $project, McpWriteFixtureHilos::AGENTS);
    }

    /**
     * @param string $name Operation name
     * @param McpAddress $address Catalog address
     * @param McpAccess $access Minimum access
     * @param McpLevel $level Declared effect
     * @param bool $direct Whether the operation may be called by its own name
     * @param list<array<string, mixed>> $parameters Parameter declarations
     * @return array<string, mixed> Operation declaration
     */
    public static function operation(
        string $name,
        McpAddress $address,
        McpAccess $access,
        McpLevel $level = McpLevel::READ,
        bool $direct = true,
        array $parameters = [],
    ): array {
        return [
            McpOperationKey::NAME => $name,
            McpOperationKey::TITLE => 'Operation',
            McpOperationKey::DESCRIPTION => 'Operation of a test catalog.',
            McpOperationKey::ADDRESS => $address->value,
            McpOperationKey::ACCESS => $access->value,
            McpOperationKey::LEVEL => $level->value,
            McpOperationKey::PARAMETERS => $parameters,
            McpOperationKey::DIRECT => $direct,
            McpOperationKey::AGENT_TYPE => McpWriteFixtureAgent::AGENT_TYPE,
        ];
    }

    /**
     * @param string $name Reserved name of a Hilos service operation
     * @param McpLevel $level Level that name is declared with
     * @return array<string, mixed> Service operation declaration
     */
    public static function service(string $name, McpLevel $level): array
    {
        return self::operation($name, McpAddress::BOTH, McpAccess::GUEST, $level);
    }

    /**
     * @param string $name Parameter name
     * @param McpParameterType $type Declared type
     * @param bool $required Whether the caller must supply it
     * @return array<string, mixed> Parameter declaration
     */
    public static function parameter(string $name, McpParameterType $type, bool $required = true): array
    {
        return [
            McpOperationKey::NAME => $name,
            McpOperationKey::TYPE => $type->value,
            McpOperationKey::REQUIRED => $required,
        ];
    }
}
