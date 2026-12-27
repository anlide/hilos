<?php

declare(strict_types=1);

namespace Hilos\Mcp\Site;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationCatalog;
use Hilos\Mcp\McpOperationDefinition;
use Hilos\Mcp\Protocol\McpToolDescription;

/** Builds Site MCP catalog results using the rights of the current request. */
final class McpToolCatalog
{
    private const string OPERATIONS = 'operations';
    private const string TEXT_ENCODING = 'UTF-8';
    private const string WORD_SEPARATOR = '/(*UCP)\s+/u';

    /**
     * @param McpOperationCatalog $catalog Operations of the installation
     * @param McpCaller $caller Who asks and at which address
     * @return array{tools: list<array{name: string, title: string, description: string, inputSchema: array<string, mixed>}>}
     *     Direct tools in declaration order
     * @throws DatabaseException When reading the caller's rights fails
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     */
    public static function listTools(McpOperationCatalog $catalog, McpCaller $caller): array
    {
        $tools = [];
        foreach ($catalog->visibleTo($caller) as $operation) {
            if ($operation->direct && self::passesGuestRestriction($caller, $operation)) {
                $tools[] = McpToolDescription::describe($operation);
            }
        }

        return ['tools' => $tools];
    }

    /**
     * @param McpOperationCatalog $catalog Operations of the installation
     * @param McpCaller $caller Who asks and at which address
     * @param string $query UTF-8 words to match against the operation metadata
     * @return array{operations: list<array{name: string, title: string, description: string, inputSchema: array<string, mixed>,
     *     level: string, direct: bool}>} Matching subject operations in declaration order
     * @throws DatabaseException When reading the caller's rights fails
     * @throws InvalidArgumentException When a loaded user object does not match the collection
     * @throws LogicException When the user collection is not configured
     */
    public static function findOperations(McpOperationCatalog $catalog, McpCaller $caller, string $query): array
    {
        $words = preg_split(self::WORD_SEPARATOR, $query, flags: PREG_SPLIT_NO_EMPTY);
        if (!$words) {
            return [self::OPERATIONS => []];
        }

        $operations = [];
        foreach ($catalog->visibleTo($caller) as $operation) {
            if ($operation->isService() || !self::passesGuestRestriction($caller, $operation) || !self::matchesAllWords($operation, $words)) {
                continue;
            }

            $operations[] = McpToolDescription::describe($operation) + [
                'level' => $operation->level->value,
                'direct' => $operation->direct,
            ];
        }

        return [self::OPERATIONS => $operations];
    }

    /**
     * Applies the additional public Site restriction after resolving the operation at the caller's address.
     * For a runner, apply it to the target definition.
     *
     * @param McpCaller $caller Established caller at the operation's address
     * @param McpOperationDefinition $operation Definition being listed or considered for admission
     * @return bool Whether the operation passes the public guest restriction
     */
    public static function passesGuestRestriction(McpCaller $caller, McpOperationDefinition $operation): bool
    {
        return $caller->address !== McpAddress::SITE
            || $caller->userId !== null
            || $operation->isService()
            || ($operation->access === McpAccess::GUEST && $operation->level === McpLevel::READ);
    }

    /** @param list<string> $words Non-empty words from the query */
    private static function matchesAllWords(McpOperationDefinition $operation, array $words): bool
    {
        foreach ($words as $word) {
            if (mb_stripos($operation->name, $word, 0, self::TEXT_ENCODING) === false
                && mb_stripos($operation->title, $word, 0, self::TEXT_ENCODING) === false
                && mb_stripos($operation->description, $word, 0, self::TEXT_ENCODING) === false) {
                return false;
            }
        }

        return true;
    }
}
