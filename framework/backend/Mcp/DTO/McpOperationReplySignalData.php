<?php

declare(strict_types=1);

namespace Hilos\Mcp\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\ReceiptFreeSignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\McpOperationReplyStatus;
use Hilos\Mcp\McpOutcome;

/**
 * Executor → Site MCP server: how the call it was handed ended.
 *
 * The status decides which other fields are filled. The result travels as text, like the arguments
 * of {@see McpOperationRequestSignalData}, and only the server reads what is inside.
 */
final class McpOperationReplySignalData extends BaseDTO implements ReceiptFreeSignalData
{
    public const string correlationId = 'correlationId';
    public const string operation = 'operation';
    public const string status = 'status';
    public const string resultJson = 'resultJson';
    public const string outcome = 'outcome';
    public const string errors = 'errors';

    /**
     * @param string $correlationId Id of the answered call
     * @param string $operation Name of the operation the call asked for
     * @param McpOperationReplyStatus $status How the call ended
     * @param ?string $resultJson One JSON value under the status ok, otherwise null
     * @param ?McpOutcome $outcome Reason of a refusal, otherwise null
     * @param list<string> $errors Diagnostics of a refusal in check order, otherwise empty
     * @throws InvalidFormatException When the filled fields do not fit the status
     */
    private function __construct(
        public readonly string $correlationId,
        public readonly string $operation,
        public readonly McpOperationReplyStatus $status,
        public readonly ?string $resultJson = null,
        public readonly ?McpOutcome $outcome = null,
        public readonly array $errors = [],
    ) {
        $fits = match ($status) {
            McpOperationReplyStatus::OK => $resultJson !== null && $outcome === null && $errors === [],
            McpOperationReplyStatus::REFUSED => $resultJson === null && $outcome !== null && $errors !== [],
            McpOperationReplyStatus::NOT_DELIVERED,
            McpOperationReplyStatus::UNKNOWN => $resultJson === null && $outcome === null && $errors === [],
        };
        if (!$fits) {
            throw new InvalidFormatException("The filled fields of an MCP operation reply do not fit the status {$status->value}");
        }
    }

    /**
     * @param string $correlationId Id of the executed call
     * @param string $operation Name of its operation
     * @param string $resultJson Its result as one JSON value
     * @return self Reply with the result
     * @throws InvalidFormatException When the reply contradicts its status
     */
    public static function ok(string $correlationId, string $operation, string $resultJson): self
    {
        return new self($correlationId, $operation, McpOperationReplyStatus::OK, $resultJson);
    }

    /**
     * @param string $correlationId Id of the refused call
     * @param string $operation Name of the operation it asked for
     * @param McpCallRefusedException $refusal Why it was refused
     * @return self Reply with the outcome and the diagnostics of the refusal
     * @throws InvalidFormatException When the refusal carries no diagnostics
     */
    public static function refused(string $correlationId, string $operation, McpCallRefusedException $refusal): self
    {
        return new self(
            $correlationId,
            $operation,
            McpOperationReplyStatus::REFUSED,
            outcome: $refusal->outcome,
            errors: $refusal->errors,
        );
    }

    /**
     * @param string $correlationId Id of a call whose operation did not run
     * @param string $operation Name of that operation
     * @return self Reply without content
     * @throws InvalidFormatException When the reply contradicts its status
     */
    public static function notDelivered(string $correlationId, string $operation): self
    {
        return new self($correlationId, $operation, McpOperationReplyStatus::NOT_DELIVERED);
    }

    /**
     * @param string $correlationId Id of a call whose operation may have run
     * @param string $operation Name of that operation
     * @return self Reply without content
     * @throws InvalidFormatException When the reply contradicts its status
     */
    public static function unknown(string $correlationId, string $operation): self
    {
        return new self($correlationId, $operation, McpOperationReplyStatus::UNKNOWN);
    }

    /** @return array<string, string|list<string>|null> Reply for transport */
    public function toArray(): array
    {
        return [
            self::correlationId => $this->correlationId,
            self::operation => $this->operation,
            self::status => $this->status->value,
            self::resultJson => $this->resultJson,
            self::outcome => $this->outcome?->value,
            self::errors => $this->errors,
        ];
    }

    /**
     * @param array<string, mixed> $data Reply from transport
     * @return static Restored reply, its result still as text
     * @throws InvalidFormatException When a field is absent, has the wrong type, is unknown or does not fit the status
     */
    public static function fromArray(array $data): static
    {
        $outcome = self::requireNullableString($data, self::outcome);

        return new static(
            correlationId: self::requireString($data, self::correlationId),
            operation: self::requireString($data, self::operation),
            status: McpOperationReplyStatus::tryFrom(self::requireString($data, self::status))
                ?? throw new InvalidFormatException('Payload carries no MCP reply status under key ' . self::status),
            resultJson: self::requireNullableString($data, self::resultJson),
            outcome: $outcome === null ? null : (McpOutcome::tryFrom($outcome)
                ?? throw new InvalidFormatException('Payload carries no MCP outcome or null under key ' . self::outcome)),
            errors: self::optionalStringList($data, self::errors)
                ?? throw new InvalidFormatException('Payload carries no list of strings under key ' . self::errors),
        );
    }
}
