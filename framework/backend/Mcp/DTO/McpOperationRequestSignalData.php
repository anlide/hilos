<?php

declare(strict_types=1);

namespace Hilos\Mcp\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\NonArrayPayloadException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;

/**
 * Site MCP server → executor: one admitted call to check again and execute.
 *
 * The arguments travel as text. The master and a forwarding node restore this payload to route it,
 * and only the executor reads what is inside.
 */
final class McpOperationRequestSignalData extends BaseDTO implements SignalDataInterface
{
    public const string correlationId = 'correlationId';
    public const string operation = 'operation';
    public const string address = 'address';
    public const string userId = 'userId';
    public const string runLevel = 'runLevel';
    public const string argumentsJson = 'argumentsJson';

    /**
     * @param string $correlationId Id the calling HTTP request is parked under
     * @param string $operation Exact name of the operation to execute, the target when it was called through a runner
     * @param McpAddress $address Address the call came through
     * @param ?int $userId Durable id of the person who calls, or null for a guest
     * @param ?McpLevel $runLevel Level of the runner, or null when the operation was called by its own name
     * @param string $argumentsJson Checked argument map as JSON
     * @throws InvalidFormatException When the address is not the site
     */
    public function __construct(
        public readonly string $correlationId,
        public readonly string $operation,
        public readonly McpAddress $address,
        public readonly ?int $userId,
        public readonly ?McpLevel $runLevel,
        public readonly string $argumentsJson,
    ) {
        if ($address !== McpAddress::SITE) {
            throw new InvalidFormatException('An MCP operation signal carries only the site under key ' . self::address);
        }
    }

    /**
     * Reads the arguments for the executor; nobody on the way looks inside.
     *
     * @return array<array-key, mixed> Argument map, nested objects as maps too
     * @throws InvalidJsonException When the text is not JSON
     * @throws NonArrayPayloadException When the text holds a single value
     */
    public function arguments(): array
    {
        return self::decodePayload($this->argumentsJson);
    }

    /** @return array<string, int|string|null> Call for transport */
    public function toArray(): array
    {
        return [
            self::correlationId => $this->correlationId,
            self::operation => $this->operation,
            self::address => $this->address->value,
            self::userId => $this->userId,
            self::runLevel => $this->runLevel?->value,
            self::argumentsJson => $this->argumentsJson,
        ];
    }

    /**
     * @param array<string, mixed> $data Call from transport
     * @return static Restored call, its arguments still as text
     * @throws InvalidFormatException When a field is absent, has the wrong type or names an unknown address or level
     */
    public static function fromArray(array $data): static
    {
        $runLevel = self::requireNullableString($data, self::runLevel);

        return new static(
            correlationId: self::requireString($data, self::correlationId),
            operation: self::requireString($data, self::operation),
            address: McpAddress::tryFrom(self::requireString($data, self::address))
                ?? throw new InvalidFormatException('Payload carries no MCP address under key ' . self::address),
            userId: self::requireNullableInt($data, self::userId),
            runLevel: $runLevel === null ? null : (McpLevel::tryFrom($runLevel)
                ?? throw new InvalidFormatException('Payload carries no MCP level or null under key ' . self::runLevel)),
            argumentsJson: self::requireString($data, self::argumentsJson),
        );
    }
}
