<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use JsonException;
use stdClass;

/** One JSON-RPC request that passed the protocol checks of the revision it is made in. */
final readonly class McpRpcRequest
{
    public const string JSON_RPC_VERSION = '2.0';

    /**
     * @param string|int $id Request id in the type the client chose
     * @param string $method Requested method, supported or not
     * @param stdClass $params Parameters with their JSON objects kept apart from JSON lists; empty when none were sent
     * @param string $protocolVersion Supported revision the request is made in, not the one initialize proposes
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
     * The version header chooses the revision whose checks apply, and a failed check never tries the
     * other one. Only initialize may come without the header, because it is what selects the version.
     *
     * @param HttpRequestDTO $http Parked POST with lowercase header keys
     * @return self|McpInitializedNotification Accepted request, or the judged notification that has no id
     * @throws McpRpcRefusedException When a check of a request fails
     */
    public static function fromHttp(HttpRequestDTO $http): self|McpInitializedNotification
    {
        $message = self::decode($http->body);
        $versionHeader = self::header($http, McpHttpHeader::PROTOCOL_VERSION);
        $isNegotiated = $versionHeader === McpProtocolVersion::REVISION_2025_11_25;

        if ($message->method === McpRpcMethod::INITIALIZED) {
            return $isNegotiated ? self::judgeInitialized($http, $message) : McpInitializedNotification::REFUSED;
        }
        if ($isNegotiated || ($versionHeader === null && $message->method === McpRpcMethod::INITIALIZE)) {
            return new self(
                $message->id,
                $message->method,
                self::negotiatedParams($http, $message, $message->id),
                McpProtocolVersion::REVISION_2025_11_25,
            );
        }

        return self::selfContained($http, $message);
    }

    /**
     * Checks a request that names its version, method and client itself, as the 2026-07-28 revision requires.
     *
     * The order goes from the form of the body to its agreement with the headers and only then to
     * the version, so a version is called unsupported only when header and body name the same one.
     *
     * @param HttpRequestDTO $http Parked POST with lowercase header keys
     * @param stdClass $message Decoded request
     * @return self Accepted request
     * @throws McpRpcRefusedException When a check fails
     */
    private static function selfContained(HttpRequestDTO $http, stdClass $message): self
    {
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

        if ($protocolVersion !== McpProtocolVersion::REVISION_2026_07_28) {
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
     * @param HttpRequestDTO $http Parked POST that names the negotiated version
     * @param stdClass $message Decoded notification
     * @return McpInitializedNotification Refused when its params are not an object or it contradicts itself
     */
    private static function judgeInitialized(HttpRequestDTO $http, stdClass $message): McpInitializedNotification
    {
        try {
            self::negotiatedParams($http, $message, null);
        } catch (McpRpcRefusedException) {
            return McpInitializedNotification::REFUSED;
        }

        return McpInitializedNotification::ACCEPTED;
    }

    /**
     * Checks a message of the 2025-11-25 exchange. It owes neither the method and name headers nor
     * params._meta, but whatever of them it repeats must agree with the message.
     *
     * @param HttpRequestDTO $http Parked POST with lowercase header keys
     * @param stdClass $message Decoded message
     * @param string|int|null $id Id of the request being checked, or null for a notification
     * @return stdClass Its parameters, empty when it sent none
     * @throws McpRpcRefusedException When a check fails
     */
    private static function negotiatedParams(HttpRequestDTO $http, stdClass $message, string|int|null $id): stdClass
    {
        $params = property_exists($message, 'params') ? $message->params : new stdClass();
        if (!$params instanceof stdClass) {
            throw self::invalidParams('params must be an object.', $id);
        }
        $version = $message->method === McpRpcMethod::INITIALIZE
            ? self::proposedVersion($params, $id)
            : McpProtocolVersion::REVISION_2025_11_25;
        $callsTool = $message->method === McpRpcMethod::TOOLS_CALL;
        if ($callsTool && !is_string($params->name ?? null)) {
            throw self::invalidParams('params.name must be a string.', $id);
        }

        $versionHeader = self::header($http, McpHttpHeader::PROTOCOL_VERSION);
        if ($versionHeader !== null && $versionHeader !== $version) {
            throw self::headerMismatch(McpHttpHeader::PROTOCOL_VERSION, 'params.protocolVersion', $id);
        }
        $methodHeader = self::header($http, McpHttpHeader::METHOD);
        if ($methodHeader !== null && $methodHeader !== $message->method) {
            throw self::headerMismatch(McpHttpHeader::METHOD, 'method', $id);
        }
        $nameHeader = $callsTool ? self::header($http, McpHttpHeader::NAME) : null;
        if ($nameHeader !== null && !McpHttpHeader::carriesName($nameHeader, $params->name)) {
            throw self::headerMismatch(McpHttpHeader::NAME, 'params.name', $id);
        }
        $meta = $params->_meta ?? null;
        if (
            $meta instanceof stdClass
            && property_exists($meta, McpMetaKey::PROTOCOL_VERSION)
            && $meta->{McpMetaKey::PROTOCOL_VERSION} !== $version
        ) {
            throw $versionHeader !== null
                ? self::headerMismatch(McpHttpHeader::PROTOCOL_VERSION, 'the protocol version in params._meta', $id)
                : new McpRpcRefusedException(
                    McpRpcError::HEADER_MISMATCH,
                    'params.protocolVersion does not match the protocol version in params._meta.',
                    $id,
                );
        }

        return $params;
    }

    /**
     * Checks what a client must say about itself in initialize. None of it gives the client any right.
     *
     * @param stdClass $params Parameters of initialize
     * @param string|int|null $id Id of the request being checked
     * @return string Version the client proposes, supported or not
     * @throws McpRpcRefusedException When a required field is absent or has another type
     */
    private static function proposedVersion(stdClass $params, string|int|null $id): string
    {
        $version = $params->protocolVersion ?? null;
        if (!is_string($version) || $version === '') {
            throw self::invalidParams('params.protocolVersion must be a non-empty string.', $id);
        }
        if (!($params->capabilities ?? null) instanceof stdClass) {
            throw self::invalidParams('params.capabilities must be an object.', $id);
        }
        $client = $params->clientInfo ?? null;
        if (!$client instanceof stdClass || !is_string($client->name ?? null) || !is_string($client->version ?? null)) {
            throw self::invalidParams('params.clientInfo must be an object with a string name and a string version.', $id);
        }

        return $version;
    }

    /**
     * @param string $body Raw request body
     * @return stdClass Request with a string method and a string or integer id, or notifications/initialized without an id
     * @throws McpRpcRefusedException When the body is not JSON or not one such message
     */
    private static function decode(string $body): stdClass
    {
        try {
            $message = json_decode($body, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new McpRpcRefusedException(McpRpcError::PARSE_ERROR, 'The request body is not valid JSON.');
        }

        $id = $message->id ?? null;
        $isInitialized = ($message->method ?? null) === McpRpcMethod::INITIALIZED;
        if (
            !$message instanceof stdClass
            || ($message->jsonrpc ?? null) !== self::JSON_RPC_VERSION
            || !is_string($message->method ?? null)
            || (!$isInitialized && !is_string($id) && !is_int($id))
            || property_exists($message, 'result')
            || property_exists($message, 'error')
        ) {
            throw new McpRpcRefusedException(
                McpRpcError::INVALID_REQUEST,
                'The request body must be one JSON-RPC 2.0 request with a string method and a string or integer id.',
            );
        }
        if ($isInitialized && property_exists($message, 'id')) {
            throw new McpRpcRefusedException(
                McpRpcError::INVALID_REQUEST,
                McpRpcMethod::INITIALIZED . ' is a notification and must not have an id.',
            );
        }

        return $message;
    }

    /**
     * @param HttpRequestDTO $http Parked POST with lowercase header keys
     * @param string $name Header to read
     * @return ?string Header value, empty when the client sent it empty, or null when the client did not send it
     */
    private static function header(HttpRequestDTO $http, string $name): ?string
    {
        return $http->headers[strtolower($name)] ?? null;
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
        $value = self::header($http, $name);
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
     * @param string|int|null $id Id of the request being checked, or null for a notification
     * @return McpRpcRefusedException Refusal to throw
     */
    private static function invalidParams(string $message, string|int|null $id): McpRpcRefusedException
    {
        return new McpRpcRefusedException(McpRpcError::INVALID_PARAMS, $message, $id);
    }

    /**
     * @param string $header Header that disagrees with the body
     * @param string $field Body field the header repeats
     * @param string|int|null $id Id of the request being checked, or null for a notification
     * @return McpRpcRefusedException Refusal to throw
     */
    private static function headerMismatch(string $header, string $field, string|int|null $id): McpRpcRefusedException
    {
        return new McpRpcRefusedException(McpRpcError::HEADER_MISMATCH, "The {$header} header does not match {$field} in the body.", $id);
    }
}
