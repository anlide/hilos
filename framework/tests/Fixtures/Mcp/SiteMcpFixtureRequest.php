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
use Hilos\Mcp\Site\AbstractSiteMcpAgent;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use PHPUnit\Framework\Assert;
use stdClass;

/**
 * One POST of a 2026-07-28 client: the headers and the JSON-RPC body that agree with each other.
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

        return new self($headers, json_encode($message, JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $version Protocol version
     * @return array<string, mixed> The two fields every request carries in params._meta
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
     * Hands the request to the server as its worker does and takes the one reply it queued.
     *
     * @param AbstractSiteMcpAgent $agent Server to ask
     * @return HttpReplyDTO Its reply
     */
    public function answerFrom(AbstractSiteMcpAgent $agent): HttpReplyDTO
    {
        $request = new HttpRequestDTO(
            str_repeat('c', 32),
            HttpConstants::METHOD_POST,
            SiteMcpHttp::PATH,
            [],
            null,
            null,
            $this->body,
            array_change_key_case($this->headers),
        );
        $previous = Hilos::$sr;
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
            Hilos::$sr = $previous;
        }
    }
}
