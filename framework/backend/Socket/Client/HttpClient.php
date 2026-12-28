<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Closure;
use Hilos\API\Router\HttpRouter;
use Hilos\API\Router\ParkedHttpRequest;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Client\Interface\HttpClientInterface;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\RequestHeadScanner;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\SocketException;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Utils\Helpers\HttpHeaderHelper;
use Hilos\Utils\Logger;
use Random\RandomException;

/**
 * HttpClient - Represents a single HTTP client connection.
 *
 * Handles reading HTTP requests and writing responses for a single client.
 * Created by HttpServer when accepting new connections.
 *
 * Persistent connections (keep-alive) are controlled by {@see EnvConstants::HTTP_STATUS_KEEP_ALIVE}
 * and the client's Connection / HTTP version. When the server closes after a response, closing is
 * deferred until the outbound buffer is fully drained (avoids truncated bodies on partial writes).
 *
 * A request body is read by its declared Content-Length and handed to the route as a raw string;
 * the client decodes neither a form nor JSON. A chunked body and a body above
 * {@see self::MAX_REQUEST_BODY_BYTES} are refused before any route is chosen.
 *
 * A request the router parks for the agent that answers its address gets no response yet: the
 * client holds itself in its {@see HttpServer} under the request's correlation id, hands the request
 * to the agent as an HTTP_REQUEST signal and reads no further request of the connection until
 * {@see writeReply()} writes the agent's answer (docs/agents/architecture/agent-http-routes.md).
 *
 * The daemon's router refuses a request sent to an address outside HILOS_ORIGINS. Such a refusal
 * is a response like any other: it does not close a keep-alive connection by itself, and the next
 * request on the connection is checked again.
 */
class HttpClient extends AbstractClient implements HttpClientInterface
{
    /** @var array{status: string} Default JSON body when no router is assigned */
    private const array DEFAULT_RESPONSE_BODY = ['status' => 'ok'];

    /**
     * Largest request body the client accepts, in bytes.
     *
     * The HTTP server lives in the daemon's master process and a body is held whole in its memory
     * until it is routed, so the ceiling is fixed here rather than left to the sender.
     */
    private const int MAX_REQUEST_BODY_BYTES = 1048576;

    /** Largest input suffix held behind a parked request or a response still being written. */
    private const int MAX_RETAINED_INPUT_BYTES = HttpConstants::MAX_REQUEST_HEAD_BYTES + self::MAX_REQUEST_BODY_BYTES;

    /** @var ?HttpRouter Router for handling requests */
    private ?HttpRouter $router = null;

    /** @var bool Server policy: allow HTTP keep-alive when the client also allows it */
    private bool $serverAllowsPersistentConnections = true;

    /** @var ?HttpServer Owning server holding the parked-request registry, null for a client no server holds */
    private ?HttpServer $server;

    /** @var ?ParkedHttpRequest Request parked awaiting its agent's reply, or null when nothing is parked */
    private ?ParkedHttpRequest $parked = null;

    /** @var bool Whether the parked request's response may keep the connection open */
    private bool $parkedPersistent = false;

    /** Whether a keep-alive response must be followed by a refusal once it drains. */
    private bool $retainedInputRefusalPending = false;

    /** Scan progress for the current request, or null before a new request starts. */
    private ?RequestHeadScanner $requestHead = null;

    /** Validated body length once the head is complete, including zero for a request without a body. */
    private ?int $requestBodyLength = null;

    private readonly int $requestHeadTimeoutMs;

    /** Absolute monotonic milliseconds while receiving a head. */
    private ?float $requestHeadDeadlineMs = null;

    /** Native wake bound to the current loop, released before detaching the socket. */
    private ?EventLoopTimer $requestHeadTimer = null;

    /**
     * Start the first request head's budget when the accepted client is created.
     *
     * @param resource|object $socket Client socket resource or Socket object
     * @param ?SocketTransportInterface $transport Transport over that socket, the bare one when null
     * @param ?HttpServer $server Owning server that holds a parked request, null when none does
     * @throws EnvException When socket buffer, keep-alive policy or head timeout is missing or invalid
     */
    public function __construct($socket, ?SocketTransportInterface $transport = null, ?HttpServer $server = null)
    {
        $acceptedAtMs = $this->requestHeadNowMs();
        parent::__construct($socket, $transport);

        $this->requestHeadTimeoutMs = Hilos::$env[EnvConstants::HTTP_REQUEST_HEAD_TIMEOUT_MS]->int();
        $this->requestHeadDeadlineMs = $acceptedAtMs + $this->requestHeadTimeoutMs;
        $this->serverAllowsPersistentConnections = Hilos::$env[EnvConstants::HTTP_STATUS_KEEP_ALIVE]->bool();
        $this->server = $server;
    }

    /**
     * Binds the wake without moving the absolute request head deadline.
     *
     * @param EventLoop $loop Owning master's loop
     * @param Closure(): void $wake One bounded, guarded client portion
     * @throws SocketTlsHandshakeException When a live TLS session is rebound to another native base
     * @throws EventLoopException When the head deadline cannot bind to the native loop
     */
    public function attachEventLoop(EventLoop $loop, Closure $wake): void
    {
        parent::attachEventLoop($loop, $wake);
        if ($this->socket === null || $this->shouldClose) {
            return;
        }

        $this->requestHeadTimer = $loop->createTimer($this->markReady(...));
        $this->armRequestHeadTimer();
    }

    /** Cancels the native wake and any queued callback while preserving the original deadline. */
    public function detachEventLoop(): void
    {
        $this->requestHeadTimer?->close();
        $this->requestHeadTimer = null;
        parent::detachEventLoop();
    }

    /** Releases the request head wait before cueing the terminal client portion. */
    public function markShouldClose(): void
    {
        $this->requestHeadDeadlineMs = null;
        $this->requestHeadTimer?->close();
        $this->requestHeadTimer = null;
        parent::markShouldClose();
    }

    /**
     * Set router for handling HTTP requests.
     *
     * @param HttpRouter $router Router instance
     */
    public function setRouter(HttpRouter $router): void
    {
        $this->router = $router;
    }

    /**
     * Settles the request head deadline on every read portion, even when the wake has no input.
     *
     * @throws SocketException When the socket read fails
     * @throws SocketTlsHandshakeException When the transport refuses its peer
     * @throws HilosException When buffered input cannot be handled
     * @throws RandomException When the secure random source refuses a handshake secret
     * @throws EventLoopException When an early native wake cannot be rearmed
     */
    public function read(): void
    {
        $this->checkRequestHeadDeadline();
        parent::read();
    }

    /**
     * Settles the request head deadline for callers driving this client by ticks.
     *
     * @throws EventLoopException When an early native wake cannot be rearmed
     */
    public function onTick(): void
    {
        $this->checkRequestHeadDeadline();
    }

    /**
     * Check new bytes against the active request head or the limit on input waiting behind a response.
     *
     * @param string $bytes Application bytes received in this portion
     */
    protected function appendReadBytes(string $bytes): void
    {
        if ($this->canReadRequest()) {
            if ($this->isRequestHeadExpired()) {
                $this->markShouldClose();
                return;
            }

            $head = $this->requestHead ??= new RequestHeadScanner();
            $head->scan($this->readBuffer, $bytes);
            if ($head->tooLarge) {
                return;
            }
        } else {
            $this->checkRetainedInputLimit(strlen($bytes));
            if ($this->retainedInputRefusalPending) {
                return;
            }
        }

        parent::appendReadBytes($bytes);
    }

    /**
     * Parse one complete HTTP request when outbound data is fully sent.
     *
     * Nothing is parsed while a request is parked: its answer has to leave first, and a request
     * behind it waits in the buffer the way it waits behind a response not yet sent.
     *
     * @throws SocketException When outbound write fails during request handling
     * @throws InvalidFormatException When the request query string carries a non-string value
     * @throws InvalidArgumentException When a parked request's signal cannot be named
     * @throws EventLoopException When the request head timer cannot be updated
     * @throws EnvException When the trusted-proxy list cannot be read from the environment
     * @throws HilosException When a pipelined follow-up request refuses to become a response
     */
    protected function processReadBuffer(): void
    {
        if (!$this->canReadRequest()) {
            return;
        }

        $head = $this->requestHead ??= new RequestHeadScanner();
        $head->scan($this->readBuffer);
        if ($this->isRequestHeadExpired()) {
            $this->markShouldClose();
            return;
        }

        $end = $head->endOffset;
        if ($end === null && !$head->tooLarge) {
            return;
        }

        if ($this->requestHeadDeadlineMs !== null) {
            $this->requestHeadDeadlineMs = null;
            $this->armRequestHeadTimer();
        }
        if ($head->tooLarge) {
            $this->refuseRequest(HttpConstants::HTTP_REQUEST_HEADER_FIELDS_TOO_LARGE);
            return;
        }

        $this->requestBodyLength ??= $this->readDeclaredBodyLength(substr($this->readBuffer, 0, $end));
        if ($this->requestBodyLength === null || strlen($this->readBuffer) < $end + $this->requestBodyLength) {
            return;
        }

        $rawHeaders = substr($this->readBuffer, 0, $end);
        $body = substr($this->readBuffer, $end, $this->requestBodyLength);
        $this->readBuffer = substr($this->readBuffer, $end + $this->requestBodyLength);
        $this->requestHead = null;
        $this->requestBodyLength = null;
        // One response per portion: its drain schedules the next request without recursion.
        $this->processSingleHttpRequest($rawHeaders, $body);
    }

    /**
     * Peer address as it stands for the request in hand, or a blank string when the peer is gone.
     *
     * A client may reset the connection right after sending its request. That request is still
     * routed and recorded, so a missing address stays an unknown one instead of a socket error.
     *
     * @return string Peer address (IPv4 or IPv6), or an empty string when there is none
     */
    protected function getClientIp(): string
    {
        $ip = '';

        // warning-suppressed: a reset socket has no address, and the blank value it leaves in place says so
        @socket_getpeername($this->socket, $ip);

        return $ip;
    }

    /** @return bool Whether the request at the front of the buffer can proceed */
    private function canReadRequest(): bool
    {
        return !$this->shouldClose && !$this->closeWhenOutputDrained && $this->writeBuffer === '' && $this->parked === null;
    }

    /** @return int Monotonic milliseconds, overridable for deterministic connection tests */
    protected function requestHeadNowMs(): int
    {
        return intdiv(hrtime(true), TimeConstants::NS_PER_MILLISECOND);
    }

    /** @return bool Whether input for the active head is already out of time */
    private function isRequestHeadExpired(): bool
    {
        return $this->requestHeadDeadlineMs !== null && $this->requestHeadNowMs() >= $this->requestHeadDeadlineMs;
    }

    /** @throws EventLoopException When an early native wake cannot be rearmed */
    private function checkRequestHeadDeadline(): void
    {
        if ($this->isRequestHeadExpired()) {
            $this->markShouldClose();
        } elseif ($this->requestHeadDeadlineMs !== null && $this->requestHeadTimer?->getDeadline() === null) {
            $this->armRequestHeadTimer();
        }
    }

    /** @throws EventLoopException When the native head deadline cannot be armed */
    private function armRequestHeadTimer(): void
    {
        $this->requestHeadTimer?->armAt(
            $this->requestHeadDeadlineMs === null ? null : $this->requestHeadDeadlineMs / TimeConstants::MS_PER_SECOND,
        );
    }

    /**
     * Drop an over-limit suffix and stop accepting parser input while the first response finishes.
     * The server continues to hold any parked request until its reply or the client's departure.
     *
     * @param int $incomingBytes Bytes in the current portion that have yet to be appended
     */
    private function checkRetainedInputLimit(int $incomingBytes = 0): void
    {
        if (strlen($this->readBuffer) + $incomingBytes <= self::MAX_RETAINED_INPUT_BYTES) {
            return;
        }

        $this->readBuffer = '';
        $this->retainedInputRefusalPending = true;
        $this->stopReading();
    }

    /**
     * @param string $rawHeaders Complete accepted head including the blank line
     * @return ?int Body length, or null after sending a refusal
     * @throws SocketException When outbound write fails while sending the refusal
     * @throws HilosException When the client fails to send the refusal
     */
    private function readDeclaredBodyLength(string $rawHeaders): ?int
    {
        $headers = $this->parseHeaders(explode(HttpConstants::HTTP_LINE_SEPARATOR, $rawHeaders));

        // A chunked body has no length to wait for, and staying silent on it would leave
        // the sender hanging until its own timeout.
        if (HttpHeaderHelper::get($headers, HttpConstants::HEADER_TRANSFER_ENCODING) !== null) {
            $this->refuseRequest(HttpConstants::HTTP_LENGTH_REQUIRED);
            return null;
        }

        $declaredLength = HttpHeaderHelper::get($headers, HttpConstants::HEADER_CONTENT_LENGTH);
        if ($declaredLength !== null && !ctype_digit($declaredLength)) {
            $this->refuseRequest(HttpConstants::HTTP_BAD_REQUEST);
            return null;
        }

        // A length too long for an integer saturates to PHP_INT_MAX and is refused as too large.
        $bodyLength = $declaredLength === null ? 0 : (int)$declaredLength;
        if ($bodyLength > self::MAX_REQUEST_BODY_BYTES) {
            $this->refuseRequest(HttpConstants::HTTP_PAYLOAD_TOO_LARGE);
            return null;
        }

        return $bodyLength;
    }

    /**
     * Route one complete HTTP request and queue its response, or park it for the agent that answers it.
     *
     * The client address is worked out for this request alone and only while analytics collects: on a
     * connection a proxy keeps open, the next request may come from another visitor.
     *
     * @param string $rawHeaders Raw request line and headers including the header/body delimiter
     * @param string $body Request body, exactly as many bytes as the request declared
     * @throws SocketException When outbound write fails while sending the response
     * @throws InvalidArgumentException When a parked request's signal cannot be named
     * @throws EnvException When the trusted-proxy list cannot be read from the environment
     * @throws HilosException When a pipelined follow-up request refuses to become a response
     */
    private function processSingleHttpRequest(string $rawHeaders, string $body): void
    {
        $request = $this->parseRequest($rawHeaders, $body);
        $persistent = $this->effectivePersistentConnectionForResponse(
            $request[HttpConstants::REQUEST_KEY_HEADERS],
            $request[HttpConstants::REQUEST_KEY_VERSION],
        );

        if ($this->router !== null) {
            $clientIp = Hilos::$ac === null ? null : $this->resolveClientIp($request[HttpConstants::REQUEST_KEY_HEADERS]);
            $response = $this->router->route($request, $clientIp);
            if ($response instanceof ParkedHttpRequest) {
                $this->park($response, $persistent);

                return;
            }
        } else {
            $response = [
                HttpConstants::RESPONSE_KEY_STATUS => HttpConstants::HTTP_OK,
                HttpConstants::RESPONSE_KEY_HEADERS => [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON],
                HttpConstants::RESPONSE_KEY_BODY => json_encode(self::DEFAULT_RESPONSE_BODY),
            ];
        }

        $this->queueResponse($response, $persistent);
        $this->write();
    }

    /**
     * Holds the connection for the agent that answers the request, and hands the request to it.
     *
     * Held in the server first and signalled second, so a reply can never arrive for a request
     * nobody holds yet.
     *
     * @param ParkedHttpRequest $parked Request the router parked
     * @param bool $persistent Whether the eventual response may keep the connection open
     * @throws InvalidArgumentException When the request's signal cannot be named
     */
    private function park(ParkedHttpRequest $parked, bool $persistent): void
    {
        $request = $parked->request;
        $this->parked = $parked;
        $this->parkedPersistent = $persistent;
        $this->checkRetainedInputLimit();
        $this->server?->hold($request->correlationId, $this);
        Hilos::$sr->queueSignal(
            signalSource: $this->server?->heldRequestSource($request->correlationId) ?? new SignalSource(SignalSource::DAEMON),
            signalType: new SignalType(SignalTypeConstants::HTTP_REQUEST),
            signalName: new SignalName("{$request->method} {$request->path}"),
            signalData: $request,
        );
    }

    /**
     * Writes an agent's answer to the parked request and lets the connection read on.
     *
     * The response leaves on the server's next write, like every other one, and a request that
     * waited behind the parked one is parsed once it has drained. The analytics request the router
     * described becomes one journal record here, with the reply's status and elapsed time.
     *
     * A reply with nothing parked is dropped: the server delivers only to a client it holds, so
     * this is a reply that lost a race to the connection's own close.
     *
     * @param HttpReplyDTO $reply Agent reply to write
     */
    public function writeReply(HttpReplyDTO $reply): void
    {
        $parked = $this->parked;
        if ($parked === null) {
            return;
        }

        $this->parked = null;
        $durationMs = self::millisecondsSince($parked->startedAtNs);
        Hilos::$ac?->finishApiRequest($parked->analytics, $reply->status, $durationMs);
        $this->router?->traffic()->record($parked->request->method, $parked->request->path, $reply->status, $durationMs, time());
        $this->queueResponse([
            HttpConstants::RESPONSE_KEY_STATUS => $reply->status,
            HttpConstants::RESPONSE_KEY_HEADERS => $reply->headers,
            HttpConstants::RESPONSE_KEY_BODY => $reply->body,
        ], $this->parkedPersistent);
    }

    /**
     * Puts a response in the outbound buffer with the Connection header the connection is owed.
     *
     * @param array<string, mixed> $response Response payload keyed by HttpConstants::RESPONSE_KEY_*
     * @param bool $persistent Whether the connection stays open after the response
     */
    private function queueResponse(array $response, bool $persistent): void
    {
        $headers = $response[HttpConstants::RESPONSE_KEY_HEADERS] ?? [];
        if (!is_array($headers)) {
            $headers = [];
        }
        $headers[HttpConstants::HEADER_CONNECTION] = $persistent
            ? HttpConstants::CONNECTION_VALUE_KEEP_ALIVE
            : HttpConstants::CONNECTION_VALUE_CLOSE;
        $response[HttpConstants::RESPONSE_KEY_HEADERS] = $headers;

        $this->queueWrite($this->buildResponse($response), replace: true);
        $this->closeWhenOutputDrained = !$persistent;
        $this->checkRetainedInputLimit();
    }

    /**
     * Answer an unreadable request immediately when no earlier response is pending.
     *
     * @param int $status HTTP status of the refusal
     * @throws SocketException When outbound write fails while sending the refusal
     * @throws HilosException When the client fails to send the refusal
     */
    private function refuseRequest(int $status): void
    {
        $this->queueRefusal($status);
        $this->write();
    }

    /**
     * Queue an unrouted refusal with connection close. The outbound buffer must be empty.
     *
     * @param int $status HTTP status of the refusal
     */
    private function queueRefusal(int $status): void
    {
        $this->router?->traffic()->recordUnrouted($status, 0, time());
        $this->readBuffer = '';
        $this->requestHead = null;
        $this->requestBodyLength = null;
        $this->queueWrite($this->buildResponse([
            HttpConstants::RESPONSE_KEY_STATUS => $status,
            HttpConstants::RESPONSE_KEY_HEADERS => [
                HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
                HttpConstants::HEADER_CONNECTION => HttpConstants::CONNECTION_VALUE_CLOSE,
            ],
            HttpConstants::RESPONSE_KEY_BODY => json_encode(['error' => HttpConstants::HTTP_STATUS_TEXTS[$status]]),
        ]), replace: true);
        $this->closeWhenOutputDrained = true;
    }

    /**
     * Resolve whether the response may use a persistent TCP connection.
     *
     * @param array<string, string> $headers Request headers (lowercase header names)
     * @param string $version HTTP version from the request line
     * @return bool True when keep-alive is allowed for this response
     */
    private function effectivePersistentConnectionForResponse(array $headers, string $version): bool
    {
        if (!$this->serverAllowsPersistentConnections) {
            return false;
        }

        $connection = HttpHeaderHelper::get($headers, HttpConstants::HEADER_CONNECTION);
        if ($connection !== null) {
            $conn = strtolower(trim($connection));
            if (str_contains($conn, HttpConstants::CONNECTION_VALUE_CLOSE)) {
                return false;
            }
            if (str_contains($conn, HttpConstants::CONNECTION_VALUE_KEEP_ALIVE)) {
                return true;
            }
        }

        $ver = strtoupper(trim($version));

        return str_contains($ver, HttpConstants::HTTP_VERSION_NUMBER);
    }

    /**
     * Parse raw HTTP request into method, path, headers, body, and query params.
     *
     * @param string $rawHeaders Raw request line and headers
     * @param string $body Request body as it arrived, not decoded
     * @return array{
     *     method: string,
     *     path: string,
     *     version: string,
     *     headers: array<string, string>,
     *     body: string,
     *     query: string,
     *     queryParams: RequestQueryParams
     * } Parsed request keyed by HttpConstants::REQUEST_KEY_* constants
     */
    private function parseRequest(string $rawHeaders, string $body): array
    {
        $lines = explode(HttpConstants::HTTP_LINE_SEPARATOR, $rawHeaders);
        $firstLine = $lines[0];

        // Parse: GET /path?a=1 HTTP/1.1
        $parts = explode(' ', $firstLine);
        $rawPath = $parts[1] ?? HttpConstants::PATH_ROOT;
        $path = $rawPath;
        $queryString = '';
        $queryPos = strpos($rawPath, HttpConstants::QUERY_STRING_SEPARATOR);
        if ($queryPos !== false) {
            $path = substr($rawPath, 0, $queryPos);
            $queryString = substr($rawPath, $queryPos + 1);
        }

        return [
            HttpConstants::REQUEST_KEY_METHOD => $parts[0] ?? HttpConstants::METHOD_GET,
            HttpConstants::REQUEST_KEY_PATH => $path,
            HttpConstants::REQUEST_KEY_VERSION => $parts[2] ?? HttpConstants::HTTP_VERSION,
            HttpConstants::REQUEST_KEY_HEADERS => $this->parseHeaders($lines),
            HttpConstants::REQUEST_KEY_BODY => $body,
            HttpConstants::REQUEST_KEY_QUERY => $queryString,
            HttpConstants::REQUEST_KEY_QUERY_PARAMS => RequestQueryParams::fromQueryString($queryString),
        ];
    }

    /**
     * Build raw HTTP response string from status, headers, and body.
     *
     * @param array{status?: int, headers?: array<string, string>, body?: string} $response Response data
     * @return string Serialized HTTP response
     */
    private function buildResponse(array $response): string
    {
        $status = $response[HttpConstants::RESPONSE_KEY_STATUS] ?? HttpConstants::HTTP_OK;
        $statusText = HttpConstants::HTTP_STATUS_TEXTS[$status]
            ?? HttpConstants::HTTP_STATUS_TEXT_UNKNOWN;
        $headers = $response[HttpConstants::RESPONSE_KEY_HEADERS] ?? [];
        // external-boundary: "no body" and "an empty body" are one state — it is counted, then concatenated
        $body = $response[HttpConstants::RESPONSE_KEY_BODY] ?? '';

        $http = HttpConstants::HTTP_VERSION . " {$status} {$statusText}" . HttpConstants::HTTP_LINE_SEPARATOR;

        $headers[HttpConstants::HEADER_CONTENT_LENGTH] = strlen($body);
        foreach ($headers as $key => $value) {
            $http .= "{$key}: {$value}" . HttpConstants::HTTP_LINE_SEPARATOR;
        }

        $http .= HttpConstants::HTTP_LINE_SEPARATOR;
        $http .= $body;

        return $http;
    }

    /**
     * A keep-alive response drain releases the next request or queues its pending refusal.
     *
     * @throws EventLoopException When the next request head deadline cannot be armed
     */
    protected function onAfterOutboundDrained(): void
    {
        if ($this->retainedInputRefusalPending) {
            $this->retainedInputRefusalPending = false;
            $this->queueRefusal(HttpConstants::HTTP_PAYLOAD_TOO_LARGE);
            return;
        }

        $drainedAtMs = $this->requestHeadNowMs();
        if ($this->hasBufferedInput()) {
            $head = $this->requestHead ??= new RequestHeadScanner();
            $head->scan($this->readBuffer);
            if ($head->endOffset !== null || $head->tooLarge) {
                $this->continueReadBuffer();
                return;
            }
        }

        $this->requestHeadDeadlineMs = $drainedAtMs + $this->requestHeadTimeoutMs;
        $this->armRequestHeadTimer();
    }

    /**
     * Connection close hook: a request still parked is given up on.
     *
     * The browser left before the agent answered - its own timeout, or a closed tab. The server
     * drops the hold and tells the master, which drops a frame it keeps for a starting agent on
     * this request's behalf (HIL-1040); the reply, whenever it comes, finds nobody. The analytics
     * request becomes one journal record without a status: no response was ever written.
     *
     * @throws EventLoopException When the master cannot rearm remaining command deadlines
     */
    protected function onClose(): void
    {
        $this->requestHeadDeadlineMs = null;
        $this->retainedInputRefusalPending = false;
        $parked = $this->parked;
        if ($parked === null) {
            return;
        }

        $request = $parked->request;
        Logger::warning("HTTP: the browser left while {$request->method} {$request->path} #{$request->correlationId} was parked");
        $this->parked = null;
        $durationMs = self::millisecondsSince($parked->startedAtNs);
        Hilos::$ac?->finishApiRequest($parked->analytics, null, $durationMs);
        $this->router?->traffic()->record($request->method, $request->path, null, $durationMs, time());
        $this->server?->abandon($request->correlationId);
    }

    /**
     * Milliseconds since a moment read from hrtime(true).
     *
     * @param int $startedAtNs The moment, in nanoseconds
     * @return int Whole milliseconds since then
     */
    private static function millisecondsSince(int $startedAtNs): int
    {
        return (int)round((hrtime(true) - $startedAtNs) / TimeConstants::NS_PER_MILLISECOND);
    }
}
