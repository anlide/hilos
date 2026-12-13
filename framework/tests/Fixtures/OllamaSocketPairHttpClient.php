<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures;

use Hilos\API\AsyncHttpClient;
use Hilos\Constants\HttpConstants;
use Hilos\LLM\Local\Chat\AsyncOllamaChatProvider;
use PHPUnit\Framework\Assert;
use ReflectionProperty;

/** Runs the real HTTP state machine against a peer driven by the test. */
final class OllamaSocketPairHttpClient extends AsyncHttpClient
{
    public const float START_MS = 10000.0;

    /** @var resource|null Peer end of the current socket pair */
    private $peer = null;

    /**
     * @param AsyncOllamaChatProvider $provider Client that will use the scripted peer
     * @return self Transport whose response the test controls
     */
    public static function attach(AsyncOllamaChatProvider $provider): self
    {
        $property = new ReflectionProperty(AsyncOllamaChatProvider::class, 'httpClient');
        $configured = $property->getValue($provider);
        $transport = new self(
            new ReflectionProperty(AsyncHttpClient::class, 'host')->getValue($configured),
            new ReflectionProperty(AsyncHttpClient::class, 'port')->getValue($configured),
            new ReflectionProperty(AsyncHttpClient::class, 'defaultPath')->getValue($configured),
        );
        $property->setValue($provider, $transport);

        return $transport;
    }

    /** Closes the peer even when the test leaves a request in flight. */
    public function __destruct()
    {
        $this->closePeer();
        parent::__destruct();
    }

    /** @param float $currentTimeMs Provider time, replaced by the fixed request start */
    public function startNewRequest(float $currentTimeMs): void
    {
        parent::startNewRequest(self::START_MS);
    }

    /** @param string $body Complete HTTP success body to send from the peer */
    public function reply(string $body): void
    {
        $response = HttpConstants::HTTP_VERSION . ' ' . HttpConstants::HTTP_OK
            . ' ' . HttpConstants::HTTP_STATUS_TEXTS[HttpConstants::HTTP_OK]
            . HttpConstants::HTTP_LINE_SEPARATOR . HttpConstants::HEADER_CONTENT_LENGTH . ': ' . strlen($body)
            . HttpConstants::HTTP_DELIMITER . $body;
        Assert::assertSame(strlen($response), fwrite($this->peer, $response));
    }

    /** @return resource Client end of the socket pair */
    protected function establishSocket()
    {
        $this->closePeer();
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        Assert::assertIsArray($pair);
        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);
        $this->peer = $pair[1];

        return $pair[0];
    }

    private function closePeer(): void
    {
        if (is_resource($this->peer)) {
            fclose($this->peer);
        }
        $this->peer = null;
    }
}
