<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidStateException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\UnsupportedOperationException;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\SocketException;
use Hilos\Socket\WebSocket\Delivery\DeliveryFrame;
use Hilos\Socket\WebSocket\Exception\HandshakeFailedException;
use Hilos\Socket\WebSocket\Exception\InvalidFrameException;
use Hilos\Socket\WebSocket\Exception\InvalidFrameSequenceException;
use Hilos\Socket\WebSocket\Exception\ReservedOpcodeException;
use Hilos\Socket\WebSocket\Exception\UnknownOpcodeException;
use Hilos\Socket\WebSocket\Exception\UnsupportedProtocolVersionException;
use ReflectionClass;
use ReflectionException;

/**
 * WebSocketClientTestProbe - socketless WebSocketClient for unit tests.
 *
 * Skips the socket and env wiring of the real client so tests can drive the
 * handshake and the shared AbstractClient header parsing with raw wire bytes.
 */
class WebSocketClientTestProbe extends WebSocketClient
{
    /** @var array<string, string> Headers captured from onHandshake() */
    public array $capturedHeaders = [];

    /** @var array<string, string> Cookies captured from onHandshake() */
    public array $capturedCookies = [];

    /** @var string Accept key captured from onHandshake() */
    public string $capturedAcceptKey = '';

    /** @var ?string Client IP captured from onHandshake() */
    public ?string $capturedClientIp = null;

    /** @var string Peer address the probe reports; blank stands for "no peer name" */
    public string $peerIp = '127.0.0.1';

    /** @var list<string> Action names the probe lets through */
    public array $acceptedActions = [];

    /** @var list<DeliveryFrame> Application deliveries queued beyond the socketless transport buffer */
    public array $deliveryFrames = [];

    /** @param DeliveryFrame $frame Prepared application delivery observed by this socketless probe */
    public function sendDeliveryFrame(DeliveryFrame $frame): void
    {
        parent::sendDeliveryFrame($frame);
        $this->deliveryFrames[] = $frame;
    }

    /**
     * Build a probe without invoking the socket/env constructor chain.
     *
     * The real client constructor requires a live socket and Hilos::$env;
     * header parsing and handshake tests need neither, so the probe is
     * instantiated without running any constructor.
     *
     * @return static Socketless probe instance
     * @throws InvalidStateException When reflection cannot instantiate the probe
     */
    public static function createSocketless(): static
    {
        try {
            return new ReflectionClass(static::class)->newInstanceWithoutConstructor();
        } catch (ReflectionException $exception) {
            throw new InvalidStateException('Cannot instantiate the socketless probe', 0, $exception);
        }
    }

    /**
     * Append raw wire bytes and run read-buffer processing once.
     *
     * @param string $bytes Raw bytes as received from the socket
     * @throws HandshakeFailedException If WebSocket handshake fails
     * @throws InvalidFrameSequenceException If frame sequence is invalid
     * @throws ReservedOpcodeException If reserved opcode is received
     * @throws SocketException If socket read fails
     * @throws UnknownOpcodeException If unknown opcode is received
     * @throws UnsupportedProtocolVersionException If WebSocket version is unsupported
     * @throws InvalidFrameException If frame payload is invalid
     * @throws AgentUnknownActionException When action name is not allowed
     * @throws UnsupportedOperationException When an internal signal branch is unreachable
     */
    public function feed(string $bytes): void
    {
        $this->readBuffer .= $bytes;
        $this->processReadBuffer();
    }

    /** @param string $json Complete text message passed to the real inbound JSON handler */
    public function acceptJson(string $json): void
    {
        $this->onFrame($json);
    }

    /**
     * @param ?string $origin Origin header the browser sends
     * @param string $nextBytes Optional first frame already in the read buffer
     */
    public function feedBrowserUpgrade(?string $origin, string $nextBytes = ''): void
    {
        $key = base64_encode('0123456789abcdef');
        $head = "GET /ws HTTP/1.1\r\n"
            . "Host: ws.example\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n";
        if ($origin !== null) {
            $head .= "Origin: {$origin}\r\n";
        }
        $this->feed($head . "Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n" . $nextBytes);
    }

    /**
     * @param string $payload Text payload of up to 65535 bytes
     * @return string Final masked frame as received from the browser
     */
    public static function browserTextFrame(string $payload): string
    {
        $length = strlen($payload);
        $mask = 'mask';
        $lengthBytes = $length <= 125 ? chr(0x80 | $length) : "\xfe" . pack('n', $length);

        return "\x81" . $lengthBytes . $mask . ($payload ^ str_repeat($mask, intdiv($length + 3, 4)));
    }

    /**
     * @return string Bytes queued for the client so far (e.g. the 101 response)
     */
    public function outboundBytes(): string
    {
        return $this->writeBuffer;
    }

    /** @return string Raw bytes still retained by the actual parser */
    public function inputBytes(): string
    {
        return $this->readBuffer;
    }

    /**
     * Announce the socketless close through the real parser's cleanup entrypoint.
     *
     * @throws InvalidArgumentException When the close signal cannot be named
     * @throws LogicException When an internal unused-capacity invariant is broken
     */
    public function announceClose(): void
    {
        $this->onClose();
    }

    /**
     * Stand in for the read loop's write: pretend the queued bytes reached the kernel.
     *
     * A socketless probe cannot write, but everything that waits for the buffer to empty
     * (the drops a spent rotation holds) hangs off {@see WebSocketClient::write()} and not
     * off the socket, so emptying the buffer and calling it reproduces the real drain.
     *
     * @return string Bytes the flush carried away
     * @throws SocketException If socket write fails
     */
    public function flushOutbound(): string
    {
        $flushed = $this->writeBuffer;
        $this->writeBuffer = '';
        $this->write();

        return $flushed;
    }

    /**
     * @return bool True when the WebSocket handshake completed
     */
    public function handshakeDone(): bool
    {
        return $this->handshakeCompleted;
    }

    /**
     * Expose the protected AbstractClient::parseHeaders() for direct testing.
     *
     * @param list<string> $lines Request lines from explode of raw request
     * @return array<string, string> Lowercase header name to value map
     */
    public function exposeParseHeaders(array $lines): array
    {
        return $this->parseHeaders($lines);
    }

    /**
     * Expose the protected AbstractClient::parseCookies() for direct testing.
     *
     * @param array<string, string> $headers HTTP headers map
     * @return array<string, string> Cookie name => value pairs
     */
    public function exposeParseCookies(array $headers): array
    {
        return $this->parseCookies($headers);
    }

    /**
     * Fixed IP for tests; no socket access.
     *
     * @return string Loopback client IP
     */
    protected function getClientIp(): string
    {
        return $this->peerIp;
    }

    /**
     * Lets explicitly accepted test actions pass; all others keep the framework refusal.
     *
     * @param string $actionName Action name from the frame
     * @throws AgentUnknownActionException When the test has not accepted the action
     */
    protected function onActionValidated(string $actionName): void
    {
        if (!in_array($actionName, $this->acceptedActions, true)) {
            parent::onActionValidated($actionName);
        }
    }

    /**
     * Captures handshake headers, cookies, and the accept key for assertions.
     *
     * @param array<string, string> $headers HTTP headers from handshake request (lowercase header names)
     * @param string $acceptKey Daemon-minted connection identifier (not the RFC Sec-WebSocket-Accept value)
     * @param array<string, string> $cookies Parsed cookies from Cookie header
     * @param ?string $clientIp Client IP (IPv4 or IPv6), or null when the peer name is unavailable
     * @param RequestQueryParams $queryParams Query parameters from request URL
     */
    protected function onHandshake(
        array $headers,
        string $acceptKey,
        array $cookies,
        ?string $clientIp,
        RequestQueryParams $queryParams,
    ): void {
        $this->capturedHeaders = $headers;
        $this->capturedCookies = $cookies;
        $this->capturedAcceptKey = $acceptKey;
        $this->capturedClientIp = $clientIp;
    }
}
