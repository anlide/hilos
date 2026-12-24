<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use JsonException;
use stdClass;

/** One JSON-RPC request that passed the protocol checks of the 2026-07-28 revision. */
final readonly class McpRpcRequest
{
    public const string JSON_RPC_VERSION = '2.0';

    /**
     * @param string|int $id Request id in the type the client chose
     * @param string $method Requested method, supported or not
     * @param stdClass $params Parameters with their JSON objects kept apart from JSON lists
     * @param string $protocolVersion Supported revision the request is made in
     */
    private function __construct(
        public string|int $id,
        public string $method,
        public stdClass $params,
        public string $protocolVersion,
    ) {
    }

    /**
     * Checks one POST in a fixed order; the first failed check is the answer.
     *
     * The order goes from the form of the body to its agreement with the headers and only then to
     * the version, so a version is called unsupported only when header and body name the same one.
     *
     * @param HttpRequestDTO $http Parked POST with lowercase header keys
     * @return self Accepted request
     * @throws McpRpcRefusedException When a check fails
     */
    public static function fromHttp(HttpRequestDTO $http): self
    {
        $message = self::decode($http->body);
        $id = $message->id;
        $method = $message->method;
        $callsTool = $method === McpRpcMethod::TOOLS_CALL;

        $versionHeader = self::requireHeader($http, McpHttpHeader::PROTOCOL_VERSION, $id);
        $methodHeader = self::requireHeader($http, McpHttpHeader::METHOD, $id);
        $nameHeader = $callsTool ? self::requireHeader($http, McpHttpHeader::NAME, $id) : null;

        $params = $message->params ?? null;
        if (!$params instanceof stdClass) {
            throw self::invalidParams('params must be an object.', $id);
        }
        $meta = $params->_meta ?? null;
        if (!$meta instanceof stdClass) {
            throw self::invalidParams('params._meta must be an object.', $id);
        }
        $protocolVersion = $meta->{McpMetaKey::PROTOCOL_VERSION} ?? null;
        if (!is_string($protocolVersion) || $protocolVersion === '') {
            throw self::invalidParams('params._meta must name the protocol version in ' . McpMetaKey::PROTOCOL_VERSION . '.', $id);
        }
        if (!($meta->{McpMetaKey::CLIENT_CAPABILITIES} ?? null) instanceof stdClass) {
            throw self::invalidParams('params._meta must carry an object in ' . McpMetaKey::CLIENT_CAPABILITIES . '.', $id);
        }
        $toolName = $params->name ?? null;
        if ($callsTool && !is_string($toolName)) {
            throw self::invalidParams('params.name must be a string.', $id);
        }

        if ($versionHeader !== $protocolVersion) {
            throw self::headerMismatch(McpHttpHeader::PROTOCOL_VERSION, 'the protocol version in params._meta', $id);
        }
        if ($methodHeader !== $method) {
            throw self::headerMismatch(McpHttpHeader::METHOD, 'method', $id);
        }
        if ($nameHeader !== null && !McpHttpHeader::carriesName($nameHeader, $toolName)) {
            throw self::headerMismatch(McpHttpHeader::NAME, 'params.name', $id);
        }

        if (!in_array($protocolVersion, McpProtocolVersion::supported(), true)) {
            throw new McpRpcRefusedException(
                McpRpcError::UNSUPPORTED_PROTOCOL_VERSION,
                'The protocol version is not supported.',
                $id,
                ['supported' => McpProtocolVersion::supported(), 'requested' => $protocolVersion],
            );
        }

        return new self($id, $method, $params, $protocolVersion);
    }

    /**
     * @param string $body Raw request body
     * @return stdClass Message with a string method and a string or integer id
     * @throws McpRpcRefusedException When the body is not JSON or not one JSON-RPC request
     */
    private static function decode(string $body): stdClass
    {
        try {
            $message = json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new McpRpcRefusedException(McpRpcError::PARSE_ERROR, 'The request body is not valid JSON.');
        }

        $id = $message->id ?? null;
        if (
            !$message instanceof stdClass
            || ($message->jsonrpc ?? null) !== self::JSON_RPC_VERSION
            || !is_string($message->method ?? null)
            || (!is_string($id) && !is_int($id))
            || property_exists($message, 'result')
            || property_exists($message, 'error')
        ) {
            throw new McpRpcRefusedException(
                McpRpcError::INVALID_REQUEST,
                'The request body must be one JSON-RPC 2.0 request with a string method and a string or integer id.',
            );
        }

        return $message;
    }

    /**
     * @param HttpRequestDTO $http Parked POST with lowercase header keys
     * @param string $name Header to read
     * @param string|int $id Id of the request being checked
     * @return string Non-empty header value
     * @throws McpRpcRefusedException When the header is absent or empty
     */
    private static function requireHeader(HttpRequestDTO $http, string $name, string|int $id): string
    {
        $value = $http->headers[strtolower($name)] ?? null;
        if ($value === null || $value === '') {
            throw new McpRpcRefusedException(
                McpRpcError::HEADER_MISMATCH,
                "The {$name} header is required. Supported protocol versions: " . implode(', ', McpProtocolVersion::supported()) . '.',
                $id,
            );
        }

        return $value;
    }

    /**
     * @param string $message What the parameters must carry
     * @param string|int $id Id of the request being checked
     * @return McpRpcRefusedException Refusal to throw
     */
    private static function invalidParams(string $message, string|int $id): McpRpcRefusedException
    {
        return new McpRpcRefusedException(McpRpcError::INVALID_PARAMS, $message, $id);
    }

    /**
     * @param string $header Header that disagrees with the body
     * @param string $field Body field the header repeats
     * @param string|int $id Id of the request being checked
     * @return McpRpcRefusedException Refusal to throw
     */
    private static function headerMismatch(string $header, string $field, string|int $id): McpRpcRefusedException
    {
        return new McpRpcRefusedException(McpRpcError::HEADER_MISMATCH, "The {$header} header does not match {$field} in the body.", $id);
    }
}
