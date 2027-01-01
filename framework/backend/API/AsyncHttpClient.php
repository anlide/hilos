<?php

declare(strict_types=1);

namespace Hilos\API;

use Hilos\API\DTO\AsyncHttpResponse;
use Hilos\API\Exception\AsyncHttpBusyException;
use Hilos\API\Exception\AsyncHttpException;
use Hilos\API\Exception\AsyncHttpMalformedResponseException;
use Hilos\API\Exception\AsyncHttpResponseTooLargeException;
use Hilos\API\Exception\AsyncHttpResultUnavailableException;
use Hilos\API\Exception\AsyncHttpStatusException;
use Hilos\API\Exception\AsyncHttpTimeoutException;
use Hilos\API\Exception\AsyncHttpTlsHandshakeException;
use Hilos\Constants\ApiEndpoint;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Daemon\TickDrivenIo;
use Hilos\Core\Daemon\TickDrivenIoRegistry;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Socket\Exception\SocketConnectException;
use Hilos\Socket\Exception\SocketReadException;
use Hilos\Socket\Exception\SocketSelectException;
use Hilos\Socket\Exception\SocketWriteException;
use Hilos\Socket\SocketException;
use Hilos\Utils\Helpers\HttpHeaderHelper;

/**
 * Asynchronous non-blocking HTTP client.
 *
 * Provides non-blocking HTTP request capabilities using stream sockets and a
 * small state machine. Request failures are exposed as exceptions from
 * startNewRequest() or tick(); successful responses are consumed explicitly
 * with consumeResult().
 */
class AsyncHttpClient implements TickDrivenIo
{
    /**
     * User-Agent every request carries unless the caller names its own.
     *
     * The transport sets it, not the OAuth client, because GitHub asks for it on
     * every request to its API: without one the live api.github.com answers 403
     * text/html "Request forbidden by administrative rules. Please make sure your
     * request has a User-Agent header" (measured 17.09.2026, HIL-923) - sign-in
     * through GitHub failed on the userinfo step, and the next caller of its API
     * would fail the same way.
     */
    private const string USER_AGENT = 'Hilos';

    /** @var int Maximum bytes read from the socket in a single non-blocking tick */
    private const int READ_BUFFER_BYTES = 8192;

    /** @var int Radix used to parse HTTP chunk sizes */
    private const int HEX_RADIX = 16;

    /** @var int Bounded response body framing: read until socket close */
    private const int BODY_MODE_UNTIL_CLOSE = 0;

    /** @var int Bounded response body framing: fixed Content-Length */
    private const int BODY_MODE_CONTENT_LENGTH = 1;

    /** @var int Bounded response body framing: Transfer-Encoding chunked */
    private const int BODY_MODE_CHUNKED = 2;

    /** @var int Incremental chunked parser phase: reading chunk size line */
    private const int CHUNK_PHASE_SIZE_LINE = 0;

    /** @var int Incremental chunked parser phase: reading chunk payload data */
    private const int CHUNK_PHASE_DATA = 1;

    /** @var int Incremental chunked parser phase: expecting CRLF after chunk data */
    private const int CHUNK_PHASE_DATA_CRLF = 2;

    /** @var int Incremental chunked parser phase: reading optional trailers until terminating CRLF */
    private const int CHUNK_PHASE_TRAILERS = 3;

    /** @var int Incremental chunked parser phase: terminating chunk and trailers complete */
    private const int CHUNK_PHASE_DONE = 4;

    /** @var float Maximum HTTP request timeout in milliseconds */
    public float $timeout = 2000.0 {
        set {
            $this->timeout = $value;
        }
    }

    /** @var ?int Maximum response body bytes allowed, or null for unlimited */
    public ?int $maxResponseBytes = null {
        set {
            if ($value !== null && $value <= 0) {
                throw new InvalidArgumentException(
                    "maxResponseBytes must be a positive integer or null, got {$value}",
                );
            }

            $this->maxResponseBytes = $value;
        }
    }

    /** @var string Target host */
    private string $host;

    /** @var int Target port */
    private int $port;

    /** @var string Default request path from constructor */
    private string $defaultPath;

    /** @var bool Use TLS for HTTPS */
    private bool $useTls;

    /** @var string Request method for next/current request */
    private string $requestMethod = HttpConstants::METHOD_GET;

    /** @var string Request path for next/current request */
    private string $requestPath;

    /** @var ?string Request body for next/current request; null when the request carries no body */
    private ?string $requestBody = null;

    /** @var array<string, string> Extra headers for next/current request */
    private array $requestHeaders = [];

    /** @var string Pending data to write */
    private string $pendingWrite = '';

    /** @var AsyncHttpState Current state */
    private AsyncHttpState $state;

    /** @var ?resource Stream socket */
    private $socket = null;

    /** @var int Errno of the last failed socket creation */
    private int $connectErrno = 0;

    /** @var string Reason of the last failed socket creation */
    private string $connectError = '';

    /** @var string HTTP response buffer */
    private string $responseBuffer = '';

    /** @var float HTTP request start time for timeout tracking in milliseconds */
    private float $startTime = 0.0;

    /** @var ?AsyncHttpResponse Last completed response */
    private ?AsyncHttpResponse $lastResponse = null;

    /** @var bool Whether a completed response is available */
    private bool $hasNewResult = false;

    /** @var ?int Active response byte limit latched for the in-flight request */
    private ?int $activeMaxResponseBytes = null;

    /** @var bool Whether response headers have been parsed in bounded mode */
    private bool $responseHeadersParsed = false;

    /** @var string Raw HTTP response headers captured in bounded mode */
    private string $responseHeadersRaw = '';

    /** @var int Active bounded body framing mode */
    private int $responseBodyMode = self::BODY_MODE_UNTIL_CLOSE;

    /** @var ?int Declared Content-Length in bounded Content-Length mode */
    private ?int $responseDeclaredLength = null;

    /** @var string Decoded response body accumulated in bounded mode */
    private string $responseBodyBuffer = '';

    /** @var int Actual decoded body bytes received in bounded mode */
    private int $responseBodyBytes = 0;

    /** @var int Current incremental chunked parser phase */
    private int $chunkPhase = self::CHUNK_PHASE_SIZE_LINE;

    /** @var int Remaining data bytes in the current chunk */
    private int $chunkRemainingBytes = 0;

    /** @var string Unfinished chunked framing bytes */
    private string $chunkFramingBuffer = '';

    /** @var int Cumulative trailer bytes observed after the terminating zero-size chunk */
    private int $chunkTrailerBytes = 0;

    /** @var ?string Reason a bounded response was flagged malformed */
    private ?string $boundedMalformedReason = null;

    /**
     * Creates async HTTP client.
     *
     * @param string $host Target host
     * @param int $port Target port
     * @param ApiEndpoint|string $path Request path or enum
     * @param bool $useTls Use TLS/SSL
     */
    public function __construct(string $host, int $port, ApiEndpoint|string $path = '/', bool $useTls = false)
    {
        $this->host = $host;
        $this->port = $port;
        $this->useTls = $useTls;
        $pathStr = $path instanceof ApiEndpoint ? $path->value : $path;
        $this->defaultPath = $pathStr;
        $this->requestPath = $pathStr;
        $this->state = AsyncHttpState::DONE;
        TickDrivenIoRegistry::track($this);
    }

    /**
     * Sets request options for the next startNewRequest() call.
     *
     * Options reset to defaults after request completion or failure.
     *
     * @param string $method HTTP method
     * @param ?string $path Override path, or null to use default path
     * @param ?string $body Request body
     * @param array<string, string> $headers Request headers, including an optional Host value for HTTP routing
     * @return $this
     */
    public function setRequestOptions(
        string $method = HttpConstants::METHOD_GET,
        ?string $path = null,
        ?string $body = null,
        array $headers = [],
    ): self {
        $this->requestMethod = $method;
        $this->requestPath = $path ?? $this->defaultPath;
        $this->requestBody = $body;
        $this->requestHeaders = $headers;

        return $this;
    }

    /**
     * Advances the async HTTP state machine.
     *
     * @param float $currentTimeMs Current time in milliseconds
     * @throws AsyncHttpException When the request times out, the TLS handshake fails, response limits are exceeded, or parsing fails
     * @throws SocketException When an underlying stream socket operation fails
     */
    public function tick(float $currentTimeMs): void
    {
        if ($this->state !== AsyncHttpState::DONE && $this->startTime > 0) {
            if (($currentTimeMs - $this->startTime) >= $this->timeout) {
                $this->failRequest(new AsyncHttpTimeoutException($this->timeout, $this->state));
            }
        }

        switch ($this->state) {
            case AsyncHttpState::CONNECTING:
                $this->processConnecting();
                break;

            case AsyncHttpState::HANDSHAKING:
                $this->processHandshake();
                break;

            case AsyncHttpState::SENDING:
                $this->processSending();
                break;

            case AsyncHttpState::RECEIVING:
                $this->processReceiving();
                break;

            case AsyncHttpState::DONE:
                break;
        }
    }

    /**
     * Checks whether a successful response is ready to consume.
     *
     * @return bool True when consumeResult() can be called
     */
    public function hasResult(): bool
    {
        return $this->hasNewResult;
    }

    /**
     * Consumes the completed response and clears the result buffer.
     *
     * @return AsyncHttpResponse Completed response
     * @throws AsyncHttpResultUnavailableException When no response is ready
     */
    public function consumeResult(): AsyncHttpResponse
    {
        if (!$this->hasNewResult || $this->lastResponse === null) {
            throw new AsyncHttpResultUnavailableException();
        }

        $response = $this->lastResponse;
        $this->hasNewResult = false;
        $this->lastResponse = null;

        return $response;
    }

    /**
     * Checks whether a request is in progress.
     *
     * @return bool True when the client is busy
     */
    public function isBusy(): bool
    {
        return $this->state !== AsyncHttpState::DONE;
    }

    /** @return bool True while a request is in progress or its result has not been taken */
    public function isInFlight(): bool
    {
        return $this->isBusy() || $this->hasResult();
    }

    /**
     * Force closes the current connection and clears response state.
     */
    public function reset(): void
    {
        $this->closeSocket();
        $this->state = AsyncHttpState::DONE;
        $this->resetResponseState();
        $this->pendingWrite = '';
        $this->startTime = 0.0;
        $this->lastResponse = null;
        $this->hasNewResult = false;
        $this->resetRequestOptions();
    }

    /**
     * Starts a new HTTP request.
     *
     * @param float $currentTimeMs Current time in milliseconds
     * @throws AsyncHttpBusyException When a previous request is still in progress
     * @throws SocketException When socket creation or configuration fails
     */
    public function startNewRequest(float $currentTimeMs): void
    {
        if ($this->state !== AsyncHttpState::DONE) {
            throw new AsyncHttpBusyException();
        }

        $this->startRequest($currentTimeMs);
    }

    /**
     * Destructor - cleanup resources.
     */
    public function __destruct()
    {
        $this->closeSocket();
    }

    /**
     * Opens the non-blocking stream socket to the target host.
     *
     * A failure records its reason in connectErrno and connectError before returning: the caller
     * only learns that no socket came back, and without the reason every failure reads the same.
     *
     * @return resource|false Connected non-blocking socket, or false on failure
     */
    protected function establishSocket()
    {
        $errno = 0;
        $errstr = '';
        $warning = null;
        $address = "tcp://{$this->host}:{$this->port}";
        $context = $this->createStreamContext();

        $socket = $this->runStreamOperation(
            static function () use ($address, $context, &$errno, &$errstr) {
                return stream_socket_client(
                    $address,
                    $errno,
                    $errstr,
                    0,
                    STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
                    $context,
                );
            },
            $warning,
        );

        if (!is_resource($socket)) {
            $this->connectErrno = $errno;
            $this->connectError = $errstr !== '' ? $errstr : ($warning ?? 'stream_socket_client returned no socket');

            return false;
        }

        $nonBlocking = $this->runStreamOperation(
            static fn(): bool => stream_set_blocking($socket, false),
            $warning,
        );

        if ($nonBlocking !== true) {
            // Without the close the descriptor would leak: the caller only learns that no socket
            // came back, so nobody else is left holding this one.
            fclose($socket);
            $this->connectErrno = 0;
            $this->connectError = $warning ?? 'stream_set_blocking returned false';

            return false;
        }

        return $socket;
    }

    /**
     * Returns the TLS options the request context is built from.
     *
     * The seam is the option set and not the built context: a test overrides one key - its own
     * cafile - and still exercises the production assembly the peer name and verification live in.
     *
     * @return array<string, array<string, mixed>> Stream context options
     */
    protected function streamContextOptions(): array
    {
        return [
            'ssl' => [
                'peer_name' => $this->host,
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ];
    }

    /**
     * Drives the TLS handshake on the open socket one non-blocking step.
     *
     * The crypto seam: tests override it to script the handshake without a real TLS peer.
     *
     * @param ?string $warning First captured warning message, carrying the failure reason
     * @return int|bool True once secured, 0 while the handshake needs more steps, false on failure
     */
    protected function enableCrypto(?string &$warning): int|bool
    {
        return $this->runStreamOperation(
            fn(): int|bool => stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT),
            $warning,
        );
    }

    /**
     * Builds the stream context of the next request.
     *
     * @return ?resource Stream context for a TLS request, or null when the request is plain HTTP
     */
    private function createStreamContext()
    {
        if (!$this->useTls) {
            return null;
        }

        return stream_context_create($this->streamContextOptions());
    }

    /**
     * Starts the HTTP stream socket request.
     *
     * @param float $currentTimeMs Current time in milliseconds
     * @throws SocketException When socket creation or configuration fails
     */
    private function startRequest(float $currentTimeMs): void
    {
        $this->startTime = $currentTimeMs;
        $this->hasNewResult = false;
        $this->lastResponse = null;

        $socket = $this->establishSocket();

        if (!is_resource($socket)) {
            $this->failRequest(new SocketConnectException($this->connectErrno, $this->connectError));
        }

        $this->socket = $socket;
        $this->state = AsyncHttpState::CONNECTING;
        $this->resetResponseState();
        $this->activeMaxResponseBytes = $this->maxResponseBytes;
    }

    /**
     * Processes non-blocking connection progress.
     *
     * @throws SocketException When select fails or socket state is invalid
     */
    private function processConnecting(): void
    {
        if ($this->socket === null || !is_resource($this->socket)) {
            $this->failRequest(new SocketConnectException(0, 'Socket is not available while connecting'));
        }

        $read = [];
        $write = [$this->socket];
        $except = [];
        $warning = null;

        $result = $this->runStreamOperation(
            static function () use (&$read, &$write, &$except): int|false {
                return stream_select($read, $write, $except, 0, 0);
            },
            $warning,
        );

        if ($result === false) {
            $this->failRequest(new SocketSelectException(0, $warning ?? 'stream_select returned false while connecting'));
        }

        if ($result > 0 && $write !== []) {
            $this->state = $this->useTls ? AsyncHttpState::HANDSHAKING : AsyncHttpState::SENDING;
        }
    }

    /**
     * Advances the TLS handshake; the first request byte leaves only once crypto is up.
     *
     * @throws AsyncHttpTlsHandshakeException When the TLS handshake fails
     * @throws SocketException When the socket is gone while handshaking
     */
    private function processHandshake(): void
    {
        if ($this->socket === null || !is_resource($this->socket)) {
            $this->failRequest(new SocketConnectException(0, 'Socket is not available while handshaking'));
        }

        $warning = null;
        $enabled = $this->enableCrypto($warning);

        if ($enabled === 0) {
            return;
        }

        if ($enabled !== true) {
            $this->failRequest(new AsyncHttpTlsHandshakeException(
                $warning ?? 'stream_socket_enable_crypto returned false',
            ));
        }

        $this->state = AsyncHttpState::SENDING;
    }

    /**
     * Processes non-blocking request writes.
     *
     * @throws SocketException When socket write fails
     */
    private function processSending(): void
    {
        if ($this->socket === null || !is_resource($this->socket)) {
            $this->failRequest(new SocketWriteException(0, 'Socket is not available while sending'));
        }

        if ($this->pendingWrite === '') {
            $this->pendingWrite = $this->buildRequest();
        }

        $warning = null;
        $written = $this->runStreamOperation(
            fn(): int|false => fwrite($this->socket, $this->pendingWrite),
            $warning,
        );

        if ($written === false) {
            $this->failRequest(new SocketWriteException(0, $warning ?? 'fwrite returned false'));
        }

        $this->pendingWrite = substr($this->pendingWrite, $written);

        if ($this->pendingWrite === '') {
            $this->activeMaxResponseBytes = $this->maxResponseBytes;
            $this->state = AsyncHttpState::RECEIVING;
        }
    }

    /**
     * Builds HTTP request string from current options.
     *
     * @return string Raw HTTP request
     */
    private function buildRequest(): string
    {
        $path = $this->requestPath;
        if ($path === '' || !str_starts_with($path, '/')) {
            $path = '/' . ltrim($path, '/');
        }

        $authority = HttpHeaderHelper::get($this->requestHeaders, HttpConstants::HEADER_HOST) ?? $this->host;
        $lines = [
            $this->requestMethod . ' ' . $path . ' ' . HttpConstants::HTTP_VERSION,
            HttpConstants::HEADER_HOST . ': ' . $authority,
            HttpConstants::HEADER_CONNECTION . ': close',
        ];

        if (HttpHeaderHelper::get($this->requestHeaders, HttpConstants::HEADER_USER_AGENT) === null) {
            $lines[] = HttpConstants::HEADER_USER_AGENT . ': ' . self::USER_AGENT;
        }

        foreach ($this->requestHeaders as $name => $value) {
            if (strcasecmp((string)$name, HttpConstants::HEADER_HOST) !== 0) {
                $lines[] = $name . ': ' . $value;
            }
        }

        $body = $this->requestBody;
        if ($body !== null && !isset($this->requestHeaders[HttpConstants::HEADER_CONTENT_LENGTH])) {
            $lines[] = HttpConstants::HEADER_CONTENT_LENGTH . ': ' . strlen($body);
        }

        return implode(HttpConstants::HTTP_LINE_SEPARATOR, $lines)
            . HttpConstants::HTTP_DELIMITER
            . ($body === null ? '' : $body);
    }

    /**
     * Processes non-blocking response reads.
     *
     * @throws AsyncHttpException When response parsing fails or configured response size limits are exceeded
     * @throws SocketException When select or read fails
     */
    private function processReceiving(): void
    {
        if ($this->socket === null || !is_resource($this->socket)) {
            $this->failRequest(new SocketReadException(0, 'Socket is not available while receiving'));
        }

        $read = [$this->socket];
        $write = [];
        $except = [];
        $warning = null;

        $result = $this->runStreamOperation(
            static function () use (&$read, &$write, &$except): int|false {
                return stream_select($read, $write, $except, 0, 0);
            },
            $warning,
        );

        if ($result === false) {
            $this->failRequest(new SocketSelectException(0, $warning ?? 'stream_select returned false while receiving'));
        }

        if ($result > 0 && $read !== []) {
            $chunk = $this->runStreamOperation(
                fn(): string|false => fread($this->socket, self::READ_BUFFER_BYTES),
                $warning,
            );

            if ($chunk === false) {
                $this->failRequest(new SocketReadException(0, $warning ?? 'fread returned false'));
            }

            // An empty read on a non-blocking socket means "no data yet", never "the peer is
            // done": on TLS the socket is announced readable as soon as protocol bytes arrive,
            // while the decrypted application bytes are not there yet. The end of the response is
            // declared by a Content-Length, a terminating chunk, or a close — an empty read is
            // none of those.
            if ($this->activeMaxResponseBytes !== null) {
                if ($chunk !== '') {
                    $this->consumeBoundedChunk($chunk, $this->activeMaxResponseBytes);
                }
            } else {
                $this->responseBuffer .= $chunk;
            }
        }

        $completion = $this->responseCompletion();
        if ($completion === AsyncHttpResponseCompletion::MALFORMED) {
            $this->failRequest(new AsyncHttpMalformedResponseException($this->malformedResponseReason()));
        }
        if ($completion === AsyncHttpResponseCompletion::COMPLETE) {
            $this->parseResponse();
            return;
        }

        $closed = $this->runStreamOperation(
            fn(): bool => is_resource($this->socket) && feof($this->socket),
            $warning,
        );

        if ($closed) {
            if ($completion === AsyncHttpResponseCompletion::INCOMPLETE) {
                $this->failRequest(new AsyncHttpMalformedResponseException($this->incompleteResponseReason()));
            }
            $this->parseResponse();
        }
    }

    /**
     * Parses the completed HTTP response buffer.
     *
     * @throws AsyncHttpException When the response is malformed or has a non-success status
     */
    private function parseResponse(): void
    {
        if ($this->activeMaxResponseBytes !== null) {
            if (!$this->responseHeadersParsed) {
                if ($this->responseBuffer === '') {
                    $this->failRequest(new AsyncHttpMalformedResponseException('empty response buffer'));
                }

                $this->failRequest(new AsyncHttpMalformedResponseException('headers and body delimiter not found'));
            }

            $headersRaw = $this->responseHeadersRaw;
            $body = $this->responseBodyBuffer;
        } else {
            if ($this->responseBuffer === '') {
                $this->failRequest(new AsyncHttpMalformedResponseException('empty response buffer'));
            }

            $parts = explode(HttpConstants::HTTP_DELIMITER, $this->responseBuffer, 2);
            if (count($parts) < 2) {
                $this->failRequest(new AsyncHttpMalformedResponseException('headers and body delimiter not found'));
            }

            $headersRaw = $parts[0];
            $body = $parts[1];
            $declared = $this->headerValue($headersRaw, HttpConstants::HEADER_CONTENT_LENGTH);
            if ($declared !== null && ctype_digit($declared) && !$this->isChunkedEncoding($headersRaw)) {
                $body = substr($body, 0, (int)$declared);
            }
        }

        try {
            $statusCode = $this->parseStatusCode($headersRaw);
        } catch (AsyncHttpMalformedResponseException $e) {
            $this->failRequest($e);
        }

        if ($this->activeMaxResponseBytes === null && $this->isChunkedEncoding($headersRaw)) {
            $terminated = false;
            $body = $this->decodeChunkedBody($body, $terminated);
            if ($body === null) {
                $this->failRequest(new AsyncHttpMalformedResponseException('invalid chunked transfer body'));
            }
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $this->failRequest(new AsyncHttpStatusException($statusCode, $body));
        }

        $this->completeRequest(new AsyncHttpResponse($statusCode, $headersRaw, $body));
    }

    /**
     * Parses HTTP status code from raw headers.
     *
     * @param string $headersRaw Raw HTTP headers
     * @return int HTTP status code
     * @throws AsyncHttpMalformedResponseException When status line is missing or invalid
     */
    private function parseStatusCode(string $headersRaw): int
    {
        $statusLine = strtok($headersRaw, HttpConstants::HTTP_LINE_SEPARATOR);
        if (!is_string($statusLine) || !preg_match('/^HTTP\/\d(?:\.\d)?\s+(\d{3})(?:\s|$)/', $statusLine, $matches)) {
            throw new AsyncHttpMalformedResponseException('invalid HTTP status line');
        }

        return (int)$matches[1];
    }

    /**
     * Judges how far the current receive buffer has gone toward a complete response.
     *
     * In unlimited mode the verdict is computed from the raw buffer on every call; in bounded
     * mode it reflects the incremental response parser state.
     *
     * @return AsyncHttpResponseCompletion Completion of the buffered response
     */
    private function responseCompletion(): AsyncHttpResponseCompletion
    {
        if ($this->activeMaxResponseBytes !== null) {
            if ($this->boundedMalformedReason !== null) {
                return AsyncHttpResponseCompletion::MALFORMED;
            }

            if (!$this->responseHeadersParsed) {
                return AsyncHttpResponseCompletion::UNTIL_CLOSE;
            }

            return match ($this->responseBodyMode) {
                self::BODY_MODE_CHUNKED => $this->chunkPhase === self::CHUNK_PHASE_DONE
                    ? AsyncHttpResponseCompletion::COMPLETE
                    : AsyncHttpResponseCompletion::INCOMPLETE,
                self::BODY_MODE_CONTENT_LENGTH => $this->responseBodyBytes >= $this->responseDeclaredLength
                    ? AsyncHttpResponseCompletion::COMPLETE
                    : AsyncHttpResponseCompletion::INCOMPLETE,
                default => AsyncHttpResponseCompletion::UNTIL_CLOSE,
            };
        }

        if (!str_contains($this->responseBuffer, HttpConstants::HTTP_DELIMITER)) {
            return AsyncHttpResponseCompletion::UNTIL_CLOSE;
        }

        $parts = explode(HttpConstants::HTTP_DELIMITER, $this->responseBuffer, 2);
        $headersRaw = $parts[0];
        $body = $parts[1];

        if ($this->isChunkedEncoding($headersRaw)) {
            $terminated = false;
            $decoded = $this->decodeChunkedBody($body, $terminated);
            if ($decoded === null) {
                return AsyncHttpResponseCompletion::MALFORMED;
            }

            return $terminated
                ? AsyncHttpResponseCompletion::COMPLETE
                : AsyncHttpResponseCompletion::INCOMPLETE;
        }

        $value = $this->headerValue($headersRaw, HttpConstants::HEADER_CONTENT_LENGTH);
        if ($value === null) {
            return AsyncHttpResponseCompletion::UNTIL_CLOSE;
        }
        if (!ctype_digit($value)) {
            return AsyncHttpResponseCompletion::MALFORMED;
        }

        return strlen($body) >= (int)$value
            ? AsyncHttpResponseCompletion::COMPLETE
            : AsyncHttpResponseCompletion::INCOMPLETE;
    }

    /**
     * Consumes one received fragment while enforcing response head and body byte limits.
     *
     * @param string $chunk Bytes read from the socket
     * @param int $limit Configured maximum body bytes
     * @throws AsyncHttpException When response headers or body exceed configured limits
     */
    private function consumeBoundedChunk(string $chunk, int $limit): void
    {
        if (!$this->responseHeadersParsed) {
            $this->responseBuffer .= $chunk;
            $delimiterPos = strpos($this->responseBuffer, HttpConstants::HTTP_DELIMITER);
            if ($delimiterPos === false) {
                $bufferedBytes = strlen($this->responseBuffer);
                if ($bufferedBytes > HttpConstants::MAX_REQUEST_HEAD_BYTES) {
                    $this->failRequest(new AsyncHttpResponseTooLargeException(
                        HttpConstants::MAX_REQUEST_HEAD_BYTES,
                        $bufferedBytes,
                    ));
                }

                return;
            }

            $headBytes = $delimiterPos + strlen(HttpConstants::HTTP_DELIMITER);
            if ($headBytes > HttpConstants::MAX_REQUEST_HEAD_BYTES) {
                $this->failRequest(new AsyncHttpResponseTooLargeException(
                    HttpConstants::MAX_REQUEST_HEAD_BYTES,
                    $headBytes,
                ));
            }

            $headersRaw = substr($this->responseBuffer, 0, $delimiterPos);
            $initialBody = substr($this->responseBuffer, $headBytes);
            $this->responseBuffer = '';
            $this->initializeBoundedBody($headersRaw, $limit);

            if ($this->boundedMalformedReason !== null || $initialBody === '') {
                return;
            }

            $this->consumeBoundedBody($initialBody, $limit);
            return;
        }

        if ($this->boundedMalformedReason !== null) {
            return;
        }

        $this->consumeBoundedBody($chunk, $limit);
    }

    /**
     * Determines bounded body framing from parsed headers and checks declared Content-Length.
     *
     * @param string $headersRaw Raw HTTP response headers
     * @param int $limit Configured maximum body bytes
     * @throws AsyncHttpException When declared Content-Length exceeds the configured limit
     */
    private function initializeBoundedBody(string $headersRaw, int $limit): void
    {
        $this->responseHeadersRaw = $headersRaw;
        $this->responseHeadersParsed = true;

        if ($this->isChunkedEncoding($headersRaw)) {
            $this->responseBodyMode = self::BODY_MODE_CHUNKED;
            $this->chunkPhase = self::CHUNK_PHASE_SIZE_LINE;
            return;
        }

        $declaredRaw = $this->headerValue($headersRaw, HttpConstants::HEADER_CONTENT_LENGTH);
        if ($declaredRaw === null) {
            $this->responseBodyMode = self::BODY_MODE_UNTIL_CLOSE;
            return;
        }

        if (!ctype_digit($declaredRaw)) {
            $this->boundedMalformedReason = 'Content-Length is not a number: ' . $declaredRaw;
            return;
        }

        $declaredLength = $this->parseNonNegativeDecimal($declaredRaw);
        if ($declaredLength === null) {
            $this->failRequest(new AsyncHttpResponseTooLargeException($limit, PHP_INT_MAX));
        }

        if ($declaredLength > $limit) {
            $this->failRequest(new AsyncHttpResponseTooLargeException($limit, $declaredLength));
        }

        $this->responseBodyMode = self::BODY_MODE_CONTENT_LENGTH;
        $this->responseDeclaredLength = $declaredLength;
    }

    /**
     * Appends or incrementally parses body bytes in bounded mode.
     *
     * @param string $chunk Raw body bytes read from the socket
     * @param int $limit Configured maximum body bytes
     * @throws AsyncHttpException When actual body or unfinished framing exceeds the configured limit
     */
    private function consumeBoundedBody(string $chunk, int $limit): void
    {
        if ($this->responseBodyMode === self::BODY_MODE_CHUNKED) {
            $this->consumeBoundedChunkedBody($chunk, $limit);
            return;
        }

        if ($this->responseBodyMode === self::BODY_MODE_CONTENT_LENGTH) {
            $remaining = $this->responseDeclaredLength - $this->responseBodyBytes;
            if ($remaining <= 0) {
                return;
            }

            $take = substr($chunk, 0, $remaining);
            $this->responseBodyBuffer .= $take;
            $this->responseBodyBytes += strlen($take);
            return;
        }

        $chunkLength = strlen($chunk);
        if ($chunkLength > $limit - $this->responseBodyBytes) {
            $observed = $chunkLength > PHP_INT_MAX - $this->responseBodyBytes
                ? PHP_INT_MAX
                : $this->responseBodyBytes + $chunkLength;
            $this->failRequest(new AsyncHttpResponseTooLargeException($limit, $observed));
        }

        $this->responseBodyBuffer .= $chunk;
        $this->responseBodyBytes += $chunkLength;
    }

    /**
     * Incrementally decodes chunked body bytes while bounding payload and unfinished framing separately.
     *
     * @param string $incoming Raw bytes read from the socket
     * @param int $limit Configured maximum body bytes
     * @throws AsyncHttpException When decoded payload or unfinished framing exceeds the configured limit
     */
    private function consumeBoundedChunkedBody(string $incoming, int $limit): void
    {
        $offset = 0;
        $length = strlen($incoming);

        while ($offset < $length && $this->chunkPhase !== self::CHUNK_PHASE_DONE && $this->boundedMalformedReason === null) {
            switch ($this->chunkPhase) {
                case self::CHUNK_PHASE_SIZE_LINE:
                    $line = $this->consumeChunkFramingLine($incoming, $offset, $length, $limit, 0);
                    if ($line === null) {
                        return;
                    }

                    $chunkHex = trim(explode(';', $line)[0]);
                    if ($chunkHex === '' || !ctype_xdigit($chunkHex)) {
                        $this->boundedMalformedReason = 'invalid chunked transfer body';
                        return;
                    }

                    $chunkSize = $this->parseNonNegativeHex($chunkHex);
                    if ($chunkSize === null) {
                        $this->failRequest(new AsyncHttpResponseTooLargeException($limit, PHP_INT_MAX));
                    }

                    if ($chunkSize === 0) {
                        $this->chunkPhase = self::CHUNK_PHASE_TRAILERS;
                        break;
                    }

                    $remainingBudget = $limit - $this->responseBodyBytes;
                    if ($chunkSize > $remainingBudget) {
                        $observed = $chunkSize > PHP_INT_MAX - $this->responseBodyBytes
                            ? PHP_INT_MAX
                            : $this->responseBodyBytes + $chunkSize;
                        $this->failRequest(new AsyncHttpResponseTooLargeException($limit, $observed));
                    }

                    $this->chunkRemainingBytes = $chunkSize;
                    $this->chunkPhase = self::CHUNK_PHASE_DATA;
                    break;

                case self::CHUNK_PHASE_DATA:
                    $takeLength = min($this->chunkRemainingBytes, $length - $offset);
                    $this->responseBodyBuffer .= substr($incoming, $offset, $takeLength);
                    $this->responseBodyBytes += $takeLength;
                    $this->chunkRemainingBytes -= $takeLength;
                    $offset += $takeLength;

                    if ($this->chunkRemainingBytes === 0) {
                        $this->chunkPhase = self::CHUNK_PHASE_DATA_CRLF;
                    }
                    break;

                case self::CHUNK_PHASE_DATA_CRLF:
                    $needed = 2 - strlen($this->chunkFramingBuffer);
                    $take = substr($incoming, $offset, $needed);
                    $this->chunkFramingBuffer .= $take;
                    $offset += strlen($take);

                    if (strlen($this->chunkFramingBuffer) < 2) {
                        if ($this->chunkFramingBuffer !== "\r") {
                            $this->boundedMalformedReason = 'invalid chunked transfer body';
                        }
                        return;
                    }

                    if ($this->chunkFramingBuffer !== HttpConstants::HTTP_LINE_SEPARATOR) {
                        $this->boundedMalformedReason = 'invalid chunked transfer body';
                        return;
                    }

                    $this->chunkFramingBuffer = '';
                    $this->chunkPhase = self::CHUNK_PHASE_SIZE_LINE;
                    break;

                case self::CHUNK_PHASE_TRAILERS:
                    $line = $this->consumeChunkFramingLine($incoming, $offset, $length, $limit, $this->chunkTrailerBytes);
                    if ($line === null) {
                        return;
                    }

                    if ($line === '') {
                        $this->chunkTrailerBytes = 0;
                        $this->chunkPhase = self::CHUNK_PHASE_DONE;
                        break;
                    }

                    $trailerLineBytes = strlen($line) + strlen(HttpConstants::HTTP_LINE_SEPARATOR);
                    if ($trailerLineBytes > $limit - $this->chunkTrailerBytes) {
                        $observed = $trailerLineBytes > PHP_INT_MAX - $this->chunkTrailerBytes
                            ? PHP_INT_MAX
                            : $this->chunkTrailerBytes + $trailerLineBytes;
                        $this->failRequest(new AsyncHttpResponseTooLargeException($limit, $observed));
                    }

                    $this->chunkTrailerBytes += $trailerLineBytes;
                    break;
            }
        }
    }

    /**
     * Reads one CRLF-terminated chunk framing line while enforcing the unfinished-framing byte cap.
     *
     * @param string $incoming Raw bytes read from the socket
     * @param int $offset Current cursor into $incoming, advanced past the consumed bytes
     * @param int $length Total byte length of $incoming
     * @param int $limit Configured maximum framing bytes
     * @param int $alreadyCountedBytes Prior framing bytes already accumulated in the current section
     * @return ?string Complete line without CRLF, or null when more bytes are needed
     * @throws AsyncHttpException When the framing line or section exceeds the configured limit
     */
    private function consumeChunkFramingLine(
        string $incoming,
        int &$offset,
        int $length,
        int $limit,
        int $alreadyCountedBytes,
    ): ?string {
        if (
            $this->chunkFramingBuffer !== ''
            && str_ends_with($this->chunkFramingBuffer, "\r")
            && $incoming[$offset] === "\n"
        ) {
            $line = substr($this->chunkFramingBuffer, 0, -1);
            $this->chunkFramingBuffer = '';
            $offset++;

            return $line;
        }

        $crlfPos = strpos($incoming, HttpConstants::HTTP_LINE_SEPARATOR, $offset);
        if ($crlfPos !== false) {
            $segmentLength = $crlfPos - $offset;
            $lineLength = strlen($this->chunkFramingBuffer) + $segmentLength;
            if ($lineLength > $limit - $alreadyCountedBytes) {
                $observed = $lineLength > PHP_INT_MAX - $alreadyCountedBytes
                    ? PHP_INT_MAX
                    : $alreadyCountedBytes + $lineLength;
                $this->failRequest(new AsyncHttpResponseTooLargeException($limit, $observed));
            }

            $line = $this->chunkFramingBuffer . substr($incoming, $offset, $segmentLength);
            $this->chunkFramingBuffer = '';
            $offset = $crlfPos + strlen(HttpConstants::HTTP_LINE_SEPARATOR);

            return $line;
        }

        $tailLength = $length - $offset;
        $bufferedLength = strlen($this->chunkFramingBuffer) + $tailLength;
        $effectiveLength = $incoming[$length - 1] === "\r" ? $bufferedLength - 1 : $bufferedLength;
        if ($effectiveLength > $limit - $alreadyCountedBytes) {
            $observed = $effectiveLength > PHP_INT_MAX - $alreadyCountedBytes
                ? PHP_INT_MAX
                : $alreadyCountedBytes + $effectiveLength;
            $this->failRequest(new AsyncHttpResponseTooLargeException($limit, $observed));
        }

        $this->chunkFramingBuffer .= substr($incoming, $offset);
        $offset = $length;

        return null;
    }

    /**
     * Parses a non-negative decimal digit string without integer overflow.
     *
     * @param string $digits ASCII decimal digits
     * @return ?int Parsed integer, or null when the value exceeds PHP_INT_MAX
     */
    private function parseNonNegativeDecimal(string $digits): ?int
    {
        $normalized = ltrim($digits, '0');
        if ($normalized === '') {
            return 0;
        }

        $maxStr = (string)PHP_INT_MAX;
        if (strlen($normalized) > strlen($maxStr) || (strlen($normalized) === strlen($maxStr) && strcmp($normalized, $maxStr) > 0)) {
            return null;
        }

        return (int)$normalized;
    }

    /**
     * Parses a non-negative hexadecimal digit string without integer overflow.
     *
     * @param string $hex ASCII hexadecimal digits
     * @return ?int Parsed integer, or null when the value exceeds PHP_INT_MAX
     */
    private function parseNonNegativeHex(string $hex): ?int
    {
        $normalized = strtolower(ltrim($hex, '0'));
        if ($normalized === '') {
            return 0;
        }

        $maxHex = dechex(PHP_INT_MAX);
        if (strlen($normalized) > strlen($maxHex) || (strlen($normalized) === strlen($maxHex) && strcmp($normalized, $maxHex) > 0)) {
            return null;
        }

        return intval($normalized, self::HEX_RADIX);
    }

    /**
     * Reads one header value from a raw header block, matching the name case-insensitively.
     *
     * @param string $headersRaw Raw HTTP headers
     * @param string $name Header name to match
     * @return ?string Trimmed value, or null when the header is absent
     */
    private function headerValue(string $headersRaw, string $name): ?string
    {
        foreach (explode(HttpConstants::HTTP_LINE_SEPARATOR, $headersRaw) as $line) {
            $separator = strpos($line, ':');
            if ($separator === false) {
                continue;
            }
            if (strcasecmp(substr($line, 0, $separator), $name) === 0) {
                return trim(substr($line, $separator + 1));
            }
        }

        return null;
    }

    /**
     * Reason a closed incomplete response is refused.
     *
     * @return string Cut-short reason for AsyncHttpMalformedResponseException
     */
    private function incompleteResponseReason(): string
    {
        if ($this->activeMaxResponseBytes !== null) {
            if ($this->responseBodyMode === self::BODY_MODE_CHUNKED) {
                return 'chunked body ended without its final chunk';
            }

            return 'body cut short: ' . $this->responseBodyBytes . ' of ' . (string)$this->responseDeclaredLength . ' declared bytes';
        }

        $parts = explode(HttpConstants::HTTP_DELIMITER, $this->responseBuffer, 2);
        $headersRaw = $parts[0];
        $body = $parts[1];
        if ($this->isChunkedEncoding($headersRaw)) {
            return 'chunked body ended without its final chunk';
        }
        $declared = $this->headerValue($headersRaw, HttpConstants::HEADER_CONTENT_LENGTH);

        return 'body cut short: ' . strlen($body) . ' of ' . (string)$declared . ' declared bytes';
    }

    /**
     * Reason an unreadable end-declaration is refused.
     *
     * @return string Malformed-declaration reason for AsyncHttpMalformedResponseException
     */
    private function malformedResponseReason(): string
    {
        if ($this->activeMaxResponseBytes !== null && $this->boundedMalformedReason !== null) {
            return $this->boundedMalformedReason;
        }

        $parts = explode(HttpConstants::HTTP_DELIMITER, $this->responseBuffer, 2);
        $headersRaw = $parts[0];
        if ($this->isChunkedEncoding($headersRaw)) {
            return 'invalid chunked transfer body';
        }
        $value = $this->headerValue($headersRaw, HttpConstants::HEADER_CONTENT_LENGTH);

        return 'Content-Length is not a number: ' . (string)$value;
    }

    /**
     * Checks whether response uses chunked transfer encoding.
     *
     * @param string $headersRaw Raw HTTP headers
     * @return bool True if Transfer-Encoding header is chunked
     */
    private function isChunkedEncoding(string $headersRaw): bool
    {
        $value = $this->headerValue($headersRaw, HttpConstants::HEADER_TRANSFER_ENCODING);

        return $value !== null && strtolower($value) === 'chunked';
    }

    /**
     * Decodes HTTP chunked transfer encoding body.
     *
     * A missing size line or a chunk that has not arrived whole is not a parse
     * error: those return the bytes decoded so far with $terminated left false.
     *
     * @param string $chunkedBody Raw chunked body
     * @param bool $terminated Set true when the terminating zero-size chunk was seen
     * @return ?string Decoded body so far, or null on parse error
     */
    private function decodeChunkedBody(string $chunkedBody, bool &$terminated): ?string
    {
        $terminated = false;
        $result = '';
        $offset = 0;
        $len = strlen($chunkedBody);

        while ($offset < $len) {
            $lineEnd = strpos($chunkedBody, "\r\n", $offset);
            if ($lineEnd === false) {
                return $result;
            }

            $sizeLine = substr($chunkedBody, $offset, $lineEnd - $offset);
            $chunkHex = trim(explode(';', $sizeLine)[0]);
            if ($chunkHex === '' || !ctype_xdigit($chunkHex)) {
                return null;
            }

            $chunkSize = (int)hexdec($chunkHex);
            $offset = $lineEnd + 2;

            if ($chunkSize === 0) {
                $terminated = true;
                break;
            }

            if ($offset + $chunkSize > $len) {
                return $result;
            }

            $result .= substr($chunkedBody, $offset, $chunkSize);
            $offset += $chunkSize + 2;
        }

        return $result;
    }

    /**
     * Stores a successful response and resets active request state.
     *
     * @param AsyncHttpResponse $response Completed response
     */
    private function completeRequest(AsyncHttpResponse $response): void
    {
        $this->lastResponse = $response;
        $this->hasNewResult = true;
        $this->closeActiveRequest();
    }

    /**
     * Resets active request state and throws the provided failure.
     *
     * @param AsyncHttpException|SocketException $exception Failure to expose to caller
     * @throws AsyncHttpException When an HTTP lifecycle failure is provided
     * @throws SocketException When a socket failure is provided
     */
    private function failRequest(AsyncHttpException|SocketException $exception): never
    {
        $this->lastResponse = null;
        $this->hasNewResult = false;
        $this->closeActiveRequest();

        throw $exception;
    }

    /**
     * Closes active socket state after request completion or failure.
     */
    private function closeActiveRequest(): void
    {
        $this->closeSocket();
        $this->state = AsyncHttpState::DONE;
        $this->resetResponseState();
        $this->pendingWrite = '';
        $this->startTime = 0.0;
        $this->resetRequestOptions();
    }

    /**
     * Clears per-response buffers, counters, and incremental parser state.
     */
    private function resetResponseState(): void
    {
        $this->responseBuffer = '';
        $this->activeMaxResponseBytes = null;
        $this->responseHeadersParsed = false;
        $this->responseHeadersRaw = '';
        $this->responseBodyMode = self::BODY_MODE_UNTIL_CLOSE;
        $this->responseDeclaredLength = null;
        $this->responseBodyBuffer = '';
        $this->responseBodyBytes = 0;
        $this->chunkPhase = self::CHUNK_PHASE_SIZE_LINE;
        $this->chunkRemainingBytes = 0;
        $this->chunkFramingBuffer = '';
        $this->chunkTrailerBytes = 0;
        $this->boundedMalformedReason = null;
    }

    /**
     * Resets one-shot request options to constructor defaults.
     */
    private function resetRequestOptions(): void
    {
        $this->requestMethod = HttpConstants::METHOD_GET;
        $this->requestPath = $this->defaultPath;
        $this->requestBody = null;
        $this->requestHeaders = [];
    }

    /**
     * Closes HTTP socket.
     */
    private function closeSocket(): void
    {
        if ($this->socket !== null && is_resource($this->socket)) {
            fclose($this->socket);
        }

        $this->socket = null;
    }

    /**
     * Executes a stream operation while capturing PHP warnings as text.
     *
     * @param callable $operation Stream operation
     * @param ?string $warning First captured warning message
     * @return mixed Operation result
     */
    private function runStreamOperation(callable $operation, ?string &$warning): mixed
    {
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            // The first warning holds the reason: PHP reports a refused TLS handshake three times
            // over, and the last of them is the useless "Unable to connect ... (Unknown error)".
            $warning ??= $message;
            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
