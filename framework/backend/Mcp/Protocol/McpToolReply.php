<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Hilos\Core\Exception\LogicException;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Mcp\McpOperationReplyStatus;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\Site\McpOperationReplyFormatter;
use JsonException;
use stdClass;

/** Formats the result of a recognized tool in the revision of the call that asked for it. */
final readonly class McpToolReply implements McpOperationReplyFormatter
{
    /**
     * @param string $protocolVersion Revision of the call
     * @param bool $isSearch Whether the success already carries the search result object
     */
    private function __construct(private string $protocolVersion, private bool $isSearch)
    {
    }

    /**
     * @param McpRpcRequest $request Parsed tools/call request
     * @param bool $isSearch Whether the call is for the local search tool
     * @return self Formatter for this call
     */
    public static function forRequest(McpRpcRequest $request, bool $isSearch = false): self
    {
        return new self($request->protocolVersion, $isSearch);
    }

    /**
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @return array{status: int, headers: array<string, string>, body: string} HTTP answer without its address
     * @throws LogicException When the error cannot be encoded
     */
    public static function unknown(string|int $rpcId): array
    {
        return self::technicalFailure(
            $rpcId,
            McpOperationReplyStatus::UNKNOWN,
            'The operation outcome is unknown. Repeating the call may repeat its effects.',
        );
    }

    /**
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpOperationReplySignalData $reply How the recognized tool ended
     * @return array{status: int, headers: array<string, string>, body: string} HTTP answer without its address
     * @throws LogicException When the answer cannot be encoded or the search result is not an object
     * @throws JsonException When the result cannot be read or the answer cannot be written as JSON
     */
    public function format(string|int $rpcId, McpOperationReplySignalData $reply): array
    {
        return match ($reply->status) {
            McpOperationReplyStatus::OK => $this->result($rpcId, $this->successContent($reply->resultJson), false),
            McpOperationReplyStatus::REFUSED => $this->refused($rpcId, $reply->outcome),
            McpOperationReplyStatus::NOT_DELIVERED => self::technicalFailure(
                $rpcId,
                McpOperationReplyStatus::NOT_DELIVERED,
                'The operation did not start.',
            ),
            McpOperationReplyStatus::UNKNOWN => self::unknown($rpcId),
        };
    }

    /**
     * Use for a refusal raised by admission at Site. A reply received from an executor can contain
     * arbitrary diagnostics and goes through {@see format()} instead.
     *
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpCallRefusedException $refusal Refusal raised by the local McpAdmittedCall check
     * @return array{status: int, headers: array<string, string>, body: string} HTTP answer without its address
     * @throws LogicException When the answer cannot be encoded
     * @throws JsonException When the content cannot be written as JSON
     */
    public function formatAdmissionRefusal(string|int $rpcId, McpCallRefusedException $refusal): array
    {
        return $this->refused(
            $rpcId,
            $refusal->outcome,
            $refusal->outcome === McpOutcome::INVALID_PARAMETERS ? $refusal->errors : null,
        );
    }

    /**
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpOperationReplyStatus $status Technical outcome of the call
     * @param string $message Public explanation of the technical outcome
     * @return array{status: int, headers: array<string, string>, body: string} HTTP answer without its address
     * @throws LogicException When the error cannot be encoded
     */
    private static function technicalFailure(string|int $rpcId, McpOperationReplyStatus $status, string $message): array
    {
        return McpRpcReply::refusalPayload(
            new McpRpcRefusedException(McpRpcError::INTERNAL_ERROR, $message, $rpcId, ['status' => $status->value]),
        );
    }

    /**
     * @param string $resultJson One JSON value produced by the tool
     * @return array{value: mixed}|stdClass The object to send in both representations
     * @throws JsonException When the result is not readable JSON
     * @throws LogicException When the search result is not an object
     */
    private function successContent(string $resultJson): array|stdClass
    {
        $value = json_decode($resultJson, flags: JSON_THROW_ON_ERROR);
        if (!$this->isSearch) {
            return ['value' => $value];
        }
        if (!$value instanceof stdClass) {
            throw new LogicException('An MCP search result must be an object.');
        }

        return $value;
    }

    /**
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpOutcome $outcome Outcome the caller is owed
     * @param list<string>|null $parameterErrors Diagnostics from the local argument checker, if available
     * @return array{status: int, headers: array<string, string>, body: string} HTTP answer without its address
     * @throws LogicException When the answer cannot be encoded
     * @throws JsonException When the content cannot be written as JSON
     */
    private function refused(string|int $rpcId, McpOutcome $outcome, ?array $parameterErrors = null): array
    {
        $errors = $parameterErrors ?? [match ($outcome) {
            McpOutcome::SIGN_IN_REQUIRED => 'Sign in to call this operation.',
            McpOutcome::FORBIDDEN => 'You do not have access to this operation.',
            McpOutcome::WRONG_LEVEL => 'The operation cannot be called this way.',
            McpOutcome::INVALID_PARAMETERS => 'The arguments do not match the operation parameters.',
            McpOutcome::NOT_FOUND => 'The requested operation or object was not found.',
        }];

        return $this->result($rpcId, ['outcome' => $outcome->value, 'errors' => $errors], true);
    }

    /**
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param array<string, mixed>|stdClass $content Object carried as structured content and as text
     * @param bool $isError Whether the tool refused the call
     * @return array{status: int, headers: array<string, string>, body: string} HTTP answer without its address
     * @throws LogicException When the answer cannot be encoded
     * @throws JsonException When the content cannot be written as JSON
     */
    private function result(string|int $rpcId, array|stdClass $content, bool $isError): array
    {
        $result = [
            'content' => [[
                'type' => 'text',
                'text' => json_encode(
                    $content,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
                ),
            ]],
            'structuredContent' => $content,
            'isError' => $isError,
        ];
        if ($this->protocolVersion === McpProtocolVersion::REVISION_2026_07_28) {
            $result += McpRpcReply::COMPLETE_RESULT;
        }

        return McpRpcReply::successPayload($rpcId, $result);
    }
}
