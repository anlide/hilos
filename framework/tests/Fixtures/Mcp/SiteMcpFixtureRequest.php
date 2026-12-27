<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Hilos;
use Hilos\Mcp\Protocol\McpHttpHeader;
use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpProtocolVersion;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Site\AbstractSiteMcpAgent;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use PHPUnit\Framework\Assert;
use ReflectionProperty;
use stdClass;

/**
 * One POST of an MCP client: the headers and the JSON-RPC body that agree with each other.
 *
 * modern() writes everything the 2026-07-28 revision requires. initialize(), initialized() and
 * negotiated() write the 2025-11-25 exchange and nothing that only the modern one has.
 *
 * Each with*() returns a changed copy and leaves the other half as it was, so a test states only
 * what its client got wrong.
 */
final readonly class SiteMcpFixtureRequest
{
    /**
     * @param array<string, string> $headers Header values by the name the client writes
     * @param string $body Raw request body
     */
    private function __construct(public array $headers, public string $body)
    {
    }

    /**
     * @param string $method JSON-RPC method
     * @param array<string, mixed> $params Parameters besides _meta; a name is repeated in Mcp-Name
     * @param string|int $id Request id
     * @param string $version Protocol version named in the header and in the body
     * @return self Request a correct client sends
     */
    public static function modern(
        string $method,
        array $params = [],
        string|int $id = 1,
        string $version = McpProtocolVersion::REVISION_2026_07_28,
    ): self {
        $headers = [McpHttpHeader::PROTOCOL_VERSION => $version, McpHttpHeader::METHOD => $method];
        if (isset($params['name'])) {
            $headers[McpHttpHeader::NAME] = $params['name'];
        }
        $message = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params + ['_meta' => self::meta($version)],
        ];

        return new self($headers, json_encode($message, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param string $version Protocol version proposed in the body; the first request has no version header
     * @param string|int $id Request id
     * @return self Request that opens the 2025-11-25 exchange
     */
    public static function initialize(string $version = McpProtocolVersion::REVISION_2025_11_25, string|int $id = 1): self
    {
        return self::negotiated(McpRpcMethod::INITIALIZE, self::introduction($version), $id)
            ->withoutHeader(McpHttpHeader::PROTOCOL_VERSION);
    }

    /** @return self Notification that the client of the 2025-11-25 exchange is ready */
    public static function initialized(): self
    {
        return new self(
            [McpHttpHeader::PROTOCOL_VERSION => McpProtocolVersion::REVISION_2025_11_25],
            json_encode(['jsonrpc' => '2.0', 'method' => McpRpcMethod::INITIALIZED], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param string $method JSON-RPC method
     * @param array<string, mixed>|null $params Parameters, or null for a request without them
     * @param string|int $id Request id
     * @return self Request a client sends after it has negotiated the 2025-11-25 revision
     */
    public static function negotiated(string $method, ?array $params = null, string|int $id = 1): self
    {
        $message = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method] + ($params === null ? [] : ['params' => $params]);

        return new self(
            [McpHttpHeader::PROTOCOL_VERSION => McpProtocolVersion::REVISION_2025_11_25],
            json_encode($message, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        );
    }

    /**
     * @param string $version Protocol version the client proposes
     * @return array<string, mixed> Required parameters of initialize
     */
    public static function introduction(string $version = McpProtocolVersion::REVISION_2025_11_25): array
    {
        return [
            'protocolVersion' => $version,
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'Example', 'version' => '1.0'],
        ];
    }

    /**
     * @param string $version Protocol version
     * @return array<string, mixed> The two fields every modern request carries in params._meta
     */
    public static function meta(string $version = McpProtocolVersion::REVISION_2026_07_28): array
    {
        return [McpMetaKey::PROTOCOL_VERSION => $version, McpMetaKey::CLIENT_CAPABILITIES => new stdClass()];
    }

    /**
     * @param string $name Header name
     * @param string $value Value to send in it
     * @return self Request with that header
     */
    public function withHeader(string $name, string $value): self
    {
        return new self([$name => $value] + $this->headers, $this->body);
    }

    /**
     * @param string $name Header name
     * @return self Request without that header
     */
    public function withoutHeader(string $name): self
    {
        return new self(array_diff_key($this->headers, [$name => true]), $this->body);
    }

    /**
     * @param mixed $params Value to send as params
     * @return self Request with those parameters
     */
    public function withParams(mixed $params): self
    {
        $message = json_decode($this->body, flags: JSON_THROW_ON_ERROR);
        $message->params = $params;

        return $this->withBody(json_encode($message, JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $body Raw body to send
     * @return self Request with that body
     */
    public function withBody(string $body): self
    {
        return new self($this->headers, $body);
    }

    /**
     * @param string $correlationId Id the master parks the connection under
     * @param ?string $originNodeId Node that holds the connection, or null off a cluster
     * @return HttpRequestDTO The request as the server's agent receives it
     */
    public function parked(string $correlationId, ?string $originNodeId = null): HttpRequestDTO
    {
        return new HttpRequestDTO(
            $correlationId,
            HttpConstants::METHOD_POST,
            SiteMcpHttp::PATH,
            [],
            null,
            $originNodeId,
            $this->body,
            array_change_key_case($this->headers),
        );
    }

    /**
     * Hands the request to the server as its worker does and takes the one reply it queued.
     *
     * @param AbstractSiteMcpAgent $agent Server to ask
     * @return HttpReplyDTO Its reply
     */
    public function answerFrom(AbstractSiteMcpAgent $agent): HttpReplyDTO
    {
        $request = $this->parked(str_repeat('c', 32));
        $previousRouter = Hilos::$sr;
        $previousApp = Hilos::appClass();
        $binding = new ReflectionProperty(Hilos::class, 'appClass');
        $binding->setValue(null, SiteMcpFixtureHilos::class);
        Hilos::$sr = new SignalRouter();
        try {
            $agent->onSignalHttpRequest($request, SignalSource::DAEMON, HttpConstants::METHOD_POST . ' ' . SiteMcpHttp::PATH);

            $signal = Hilos::$sr->getNextQueuedSignal();
            Assert::assertSame(SignalTypeConstants::HTTP_REPLY, $signal?->signalType->getType());
            Assert::assertInstanceOf(HttpReplyDTO::class, $signal->data);
            Assert::assertSame($request->correlationId, $signal->data->correlationId);
            Assert::assertNull(Hilos::$sr->getNextQueuedSignal(), 'one request, one reply');

            return $signal->data;
        } finally {
            Hilos::$sr = $previousRouter;
            $binding->setValue(null, $previousApp);
        }
    }
}
