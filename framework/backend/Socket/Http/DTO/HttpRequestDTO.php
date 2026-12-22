<?php

declare(strict_types=1);

namespace Hilos\Socket\Http\DTO;

use Hilos\API\Router\HttpRouter;
use Hilos\BaseDTO;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\NonArrayPayloadException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use stdClass;

/**
 * HttpRequestDTO - an HTTP request the master hands to the agent that declares its address.
 *
 * The HTTP server lives in the daemon's master process, where the database and the files may
 * not be touched (docs/agents/antipatterns/heavy-work-in-master.md). A request to an address an
 * agent declares is therefore parked by the master under a correlation id and travels to that
 * agent as the HTTP_REQUEST signal payload; the agent's {@see HttpReplyDTO} comes back addressed
 * by the same id (docs/agents/architecture/agent-http-routes.md).
 *
 * The POST wire payload also carries raw body bytes and selected header values as base64
 * strings so JSON preserves them. The GET token rides the frame the way
 * {@see WebSocketHandshakeSignalDTO::$sessionToken} does: the router took it from the header or
 * the cookie and never from the url (docs/agents/antipatterns/secret-in-query.md).
 */
final class HttpRequestDTO extends BaseDTO implements SignalDataInterface
{
    /** @var string Wire key of the correlation id */
    public const string FIELD_CORRELATION_ID = 'correlationId';

    /** @var string Wire key of the request method */
    public const string FIELD_METHOD = 'method';

    /** @var string Wire key of the request path */
    public const string FIELD_PATH = 'path';

    /** @var string Wire key of the query map */
    public const string FIELD_QUERY = 'query';

    /** @var string Wire key of the session token */
    public const string FIELD_SESSION_TOKEN = 'sessionToken';

    /** @var string Wire key of the node holding the connection */
    public const string FIELD_ORIGIN_NODE_ID = 'originNodeId';

    /** @var string Wire key of the base64 POST body */
    public const string FIELD_BODY = 'body';

    /** @var string Wire key of the lowercase POST header map with base64 values */
    public const string FIELD_HEADERS = 'headers';

    /** @var string HTTP field name token in lowercase ASCII */
    public const string LOWERCASE_HEADER_NAME_PATTERN = '/\A[a-z0-9!#$%&\'*+.^_`|~\-]+\z/';

    /**
     * Creates an HTTP request routed to an agent.
     *
     * @param string $correlationId Id the master parked the connection under, 32 hex digits
     * @param string $method Request method, upper case
     * @param string $path Request path without the query string
     * @param array<string, string> $query Query parameters by name
     * @param ?string $sessionToken Session token the request presented, already checked for shape by
     *     {@see HttpRouter}, or null for POST or when the request presented none
     * @param ?string $originNodeId Id of the node holding the connection, null off a cluster
     * @param string $body Raw POST body bytes
     * @param array<int|string, string> $headers Selected POST header values by lowercase name
     *     (PHP stores names such as '0' as integer array keys)
     */
    public function __construct(
        public readonly string $correlationId,
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly ?string $sessionToken,
        public readonly ?string $originNodeId,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    /**
     * Serializes the request, adding base64 body and header values for POST.
     *
     * @return array<string, mixed> Wire payload
     */
    public function toArray(): array
    {
        $data = [
            self::FIELD_CORRELATION_ID => $this->correlationId,
            self::FIELD_METHOD => $this->method,
            self::FIELD_PATH => $this->path,
            self::FIELD_QUERY => $this->query,
            self::FIELD_SESSION_TOKEN => $this->sessionToken,
            self::FIELD_ORIGIN_NODE_ID => $this->originNodeId,
        ];
        if ($this->method === HttpConstants::METHOD_POST) {
            $data[self::FIELD_BODY] = base64_encode($this->body);
            $data[self::FIELD_HEADERS] = (object) array_map(base64_encode(...), $this->headers);
        }

        return $data;
    }

    /**
     * Restores a request from JSON, preserving the shape of the POST header object.
     *
     * @param string $json JSON request payload
     * @return static Restored request
     * @throws InvalidJsonException When the string does not decode as JSON
     * @throws NonArrayPayloadException When the string decodes into something other than an array
     * @throws InvalidFormatException When a required field is absent or malformed
     */
    public static function fromJson(string $json): static
    {
        return static::fromArray(self::restoreJsonHeaders(self::decodePayload($json), $json));
    }

    /**
     * Recovers a POST header object in an agent frame before the signal hydrates its DTO.
     *
     * @internal For worker and peer envelope factories.
     * @param array<string, mixed> $frame Associatively decoded envelope
     * @param string $json Original, already validated JSON envelope
     * @param string $signalField Envelope member that carries the signal
     * @return array<string, mixed> Envelope with the POST header shape restored
     */
    public static function restoreSignalJsonHeaders(array $frame, string $json, string $signalField): array
    {
        $signal = $frame[$signalField] ?? null;
        if (($signal['signalType'] ?? null) === SignalTypeConstants::HTTP_REQUEST
            && ($signal[SignalDTO::FIELD_DATA_TYPE] ?? null) === self::class
            && is_array($signal[SignalDTO::FIELD_DATA] ?? null)) {
            $frame[$signalField][SignalDTO::FIELD_DATA] = self::restoreJsonHeaders(
                $signal[SignalDTO::FIELD_DATA],
                $json,
                [$signalField, SignalDTO::FIELD_DATA],
            );
        }

        return $frame;
    }

    /**
     * Restores a request from its wire payload.
     *
     * The token and origin may be null. POST requires both its body and header map even when
     * empty. Other methods leave those properties empty.
     *
     * @param array<string, mixed> $data Wire payload
     * @return static Restored request
     * @throws InvalidFormatException When a required field is absent or a wire field has an invalid type or format
     */
    public static function fromArray(array $data): static
    {
        $correlationId = self::requireString($data, self::FIELD_CORRELATION_ID);
        $method = self::requireString($data, self::FIELD_METHOD);
        $body = '';
        $headers = [];
        if ($method === HttpConstants::METHOD_POST) {
            $body = self::decodeBase64(self::requireString($data, self::FIELD_BODY), self::FIELD_BODY);
            $headers = self::decodeHeaders($data);
        }

        return new static(
            correlationId: $correlationId,
            method: $method,
            path: self::requireString($data, self::FIELD_PATH),
            query: self::requireStringMap($data, self::FIELD_QUERY),
            sessionToken: self::optionalString($data, self::FIELD_SESSION_TOKEN),
            originNodeId: self::optionalString($data, self::FIELD_ORIGIN_NODE_ID),
            body: $body,
            headers: $headers,
        );
    }

    /**
     * @param array<string, mixed> $data Associatively decoded request
     * @param string $json Original, already validated JSON
     * @param list<string> $path Object keys leading to the request inside the JSON
     * @return array<string, mixed> Request with its header object recovered
     */
    private static function restoreJsonHeaders(array $data, string $json, array $path = []): array
    {
        $headers = $data[self::FIELD_HEADERS] ?? null;
        if (($data[self::FIELD_METHOD] ?? null) !== HttpConstants::METHOD_POST || !is_array($headers)) {
            return $data;
        }

        if (array_is_list($headers)) {
            // Only a list-shaped array is ambiguous. PHP's object decoder forbids NUL-prefixed
            // properties. Replace the escape in this shape check only, keeping all original data.
            $wire = json_decode(str_replace('\u0000', '\ufffd', $json));
            foreach ($path as $key) {
                $wire = $wire->{$key} ?? null;
            }
            if (!(($wire->{self::FIELD_HEADERS} ?? null) instanceof stdClass)) {
                return $data;
            }
        }

        $data[self::FIELD_HEADERS] = (object) $headers;

        return $data;
    }

    /**
     * @param array<string, mixed> $data Wire payload
     * @return array<int|string, string> Header values by lowercase HTTP field name
     * @throws InvalidFormatException When the header object, a name or an encoded value is malformed
     */
    private static function decodeHeaders(array $data): array
    {
        $wireHeaders = $data[self::FIELD_HEADERS] ?? null;
        if (!$wireHeaders instanceof stdClass) {
            throw new InvalidFormatException('Payload carries no object under key ' . self::FIELD_HEADERS);
        }

        $headers = [];
        foreach ((array) $wireHeaders as $name => $encodedValue) {
            if (preg_match(self::LOWERCASE_HEADER_NAME_PATTERN, (string) $name) !== 1) {
                throw new InvalidFormatException('Payload carries an invalid header name under key ' . self::FIELD_HEADERS);
            }
            if (!is_string($encodedValue)) {
                throw new InvalidFormatException('Payload carries no map of strings under key ' . self::FIELD_HEADERS);
            }
            $headers[$name] = self::decodeBase64($encodedValue, self::FIELD_HEADERS);
        }

        return $headers;
    }

    /**
     * @param string $encoded Bytes encoded for the wire
     * @param string $field Fixed wire key for the refusal
     * @return string Decoded bytes
     * @throws InvalidFormatException When the value cannot be base64 decoded
     */
    private static function decodeBase64(string $encoded, string $field): string
    {
        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            throw new InvalidFormatException('Payload carries an invalid base64 value under key ' . $field);
        }

        return $decoded;
    }
}
