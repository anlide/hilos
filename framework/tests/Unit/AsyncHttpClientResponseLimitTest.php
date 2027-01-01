<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\API\AsyncHttpClient;
use Hilos\API\Exception\AsyncHttpMalformedResponseException;
use Hilos\API\Exception\AsyncHttpResponseTooLargeException;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Unit tests for AsyncHttpClient response size limits.
 */
final class AsyncHttpClientResponseLimitTest extends TestCase
{
    /**
     * A declared Content-Length above the configured limit fails before any body arrives and closes the socket.
     */
    public function testDeclaredContentLengthAboveLimitFailsBeforeBodyAndClosesSocket(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $client = new AsyncHttpClient('127.0.0.1', $port, '/limit');
            $client->maxResponseBytes = 16;

            $headersOnly = $this->headersWithRawContentLength(HttpConstants::HTTP_OK, '64');
            $caught = $this->runFragmentedFailure($server, $client, [$headersOnly], closeAfterFragments: false);

            $this->assertInstanceOf(AsyncHttpResponseTooLargeException::class, $caught);
            $this->assertSame(16, $caught->maxBytes);
            $this->assertSame(64, $caught->observedBytes);
            $this->assertFalse($client->isBusy());
            $this->assertFalse($client->hasResult());
            $this->assertFalse($client->isInFlight());

            $overflowHeaders = $this->headersWithRawContentLength(HttpConstants::HTTP_OK, '9223372036854775808');
            $overflowCaught = $this->runFragmentedFailure($server, $client, [$overflowHeaders], closeAfterFragments: false);

            $this->assertInstanceOf(AsyncHttpResponseTooLargeException::class, $overflowCaught);
            $this->assertSame(16, $overflowCaught->maxBytes);
            $this->assertSame(PHP_INT_MAX, $overflowCaught->observedBytes);
            $this->assertFalse($client->isBusy());

            $this->serveFragmentsUntilResult($server, $client, [$this->response(HttpConstants::HTTP_OK, 'done')]);
            $this->assertSame('done', $client->consumeResult()->body);
        } finally {
            fclose($server);
        }
    }

    /**
     * A response at the exact limit succeeds, and counters reset both between requests and on reset().
     */
    public function testExactLimitSucceedsAndResetsCountersBetweenRequests(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $client = new AsyncHttpClient('127.0.0.1', $port, '/limit');
            $client->maxResponseBytes = 16;

            $firstHeaders = $this->headersWithRawContentLength(HttpConstants::HTTP_OK, '16');
            $this->serveFragmentsUntilResult($server, $client, [$firstHeaders . '0123456789', 'abcdef']);
            $first = $client->consumeResult();
            $this->assertSame(HttpConstants::HTTP_OK, $first->statusCode);
            $this->assertSame('0123456789abcdef', $first->body);
            $this->assertSame(16, $client->maxResponseBytes);

            $secondHeaders = $this->headersWithRawContentLength(HttpConstants::HTTP_OK, '16');
            $this->serveFragmentsUntilResult($server, $client, [$secondHeaders, 'fedcba9876543210']);
            $this->assertSame('fedcba9876543210', $client->consumeResult()->body);

            $partialConnection = $this->startAndDeliverFragments(
                $server,
                $client,
                [$this->headersWithRawContentLength(HttpConstants::HTTP_OK, '16') . '0123456789'],
            );
            try {
                $this->assertTrue($client->isBusy());
                $client->reset();
                $this->assertFalse($client->isBusy());
                $this->assertFalse($client->hasResult());
                $this->assertSame(16, $client->maxResponseBytes);
                $this->assertPeerClosed($partialConnection);
            } finally {
                fclose($partialConnection);
            }

            $this->serveFragmentsUntilResult(
                $server,
                $client,
                [$this->response(HttpConstants::HTTP_OK, 'abcdefghijklmnop')],
            );
            $this->assertSame('abcdefghijklmnop', $client->consumeResult()->body);
        } finally {
            fclose($server);
        }
    }

    /**
     * Chunked transfer encoding tracks decoded payload bytes separately from discarded framing and caps unfinished framing.
     */
    public function testChunkedResponseEnforcesPayloadAndFramingLimitsSeparately(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $client = new AsyncHttpClient('127.0.0.1', $port, '/chunked');
            $client->maxResponseBytes = 10;

            $tenSingleByteChunks = str_repeat('1' . HttpConstants::HTTP_LINE_SEPARATOR . 'a' . HttpConstants::HTTP_LINE_SEPARATOR, 10)
                . '0' . HttpConstants::HTTP_LINE_SEPARATOR . HttpConstants::HTTP_LINE_SEPARATOR;
            $chunkedHead = $this->chunkedHeaders(HttpConstants::HTTP_OK);

            $this->serveFragmentsUntilResult($server, $client, [$chunkedHead . $tenSingleByteChunks]);
            $this->assertSame('aaaaaaaaaa', $client->consumeResult()->body);

            $splitFragments = array_merge([$chunkedHead], str_split($tenSingleByteChunks, 2));
            $this->serveFragmentsUntilResult($server, $client, $splitFragments);
            $this->assertSame('aaaaaaaaaa', $client->consumeResult()->body);

            $bodyOverLimit = $chunkedHead
                . '5' . HttpConstants::HTTP_LINE_SEPARATOR . 'hello' . HttpConstants::HTTP_LINE_SEPARATOR
                . '6' . HttpConstants::HTTP_LINE_SEPARATOR;
            $bodyCaught = $this->runFragmentedFailure($server, $client, [$bodyOverLimit], closeAfterFragments: false);
            $this->assertInstanceOf(AsyncHttpResponseTooLargeException::class, $bodyCaught);
            $this->assertSame(10, $bodyCaught->maxBytes);
            $this->assertSame(11, $bodyCaught->observedBytes);
            $this->assertFalse($client->isBusy());

            $unfinishedSizeLine = $chunkedHead . '1;ext=123456';
            $framingCaught = $this->runFragmentedFailure($server, $client, [$unfinishedSizeLine], closeAfterFragments: false);
            $this->assertInstanceOf(AsyncHttpResponseTooLargeException::class, $framingCaught);
            $this->assertSame(10, $framingCaught->maxBytes);
            $this->assertSame(12, $framingCaught->observedBytes);
            $this->assertFalse($client->isBusy());

            $oversizedTrailer = $chunkedHead
                . '1' . HttpConstants::HTTP_LINE_SEPARATOR . 'a' . HttpConstants::HTTP_LINE_SEPARATOR
                . '0' . HttpConstants::HTTP_LINE_SEPARATOR
                . 'X-Info: 12345' . HttpConstants::HTTP_LINE_SEPARATOR
                . HttpConstants::HTTP_LINE_SEPARATOR;
            $trailerCaught = $this->runFragmentedFailure($server, $client, [$oversizedTrailer], closeAfterFragments: false);
            $this->assertInstanceOf(AsyncHttpResponseTooLargeException::class, $trailerCaught);
            $this->assertSame(10, $trailerCaught->maxBytes);
            $this->assertGreaterThan(10, $trailerCaught->observedBytes);
            $this->assertFalse($client->isBusy());

            $badChunkCrlf = $chunkedHead
                . '1' . HttpConstants::HTTP_LINE_SEPARATOR . 'aXX'
                . '0' . HttpConstants::HTTP_LINE_SEPARATOR . HttpConstants::HTTP_LINE_SEPARATOR;
            $malformedCaught = $this->runFragmentedFailure($server, $client, [$badChunkCrlf], closeAfterFragments: false);
            $this->assertInstanceOf(AsyncHttpMalformedResponseException::class, $malformedCaught);
            $this->assertFalse($client->isBusy());
        } finally {
            fclose($server);
        }
    }

    /**
     * Until-close responses succeed at the exact byte limit and fail before close when one byte exceeds it.
     */
    public function testUntilCloseResponseAcceptsExactLimitAndRefusesOverflow(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $client = new AsyncHttpClient('127.0.0.1', $port, '/until-close');
            $client->maxResponseBytes = 12;

            $headers = $this->untilCloseHeaders(HttpConstants::HTTP_OK);
            $this->serveFragmentsUntilResult($server, $client, [$headers, '123456', '789012']);
            $this->assertSame('123456789012', $client->consumeResult()->body);

            $caught = $this->runFragmentedFailure(
                $server,
                $client,
                [$headers, '123456', '7890123'],
                closeAfterFragments: false,
            );
            $this->assertInstanceOf(AsyncHttpResponseTooLargeException::class, $caught);
            $this->assertSame(12, $caught->maxBytes);
            $this->assertSame(13, $caught->observedBytes);
            $this->assertFalse($client->isBusy());
            $this->assertFalse($client->hasResult());
        } finally {
            fclose($server);
        }
    }

    /**
     * Response headers are capped at MAX_REQUEST_HEAD_BYTES including the delimiter, both in the final fragment and before it.
     */
    public function testResponseHeadLimitAppliesWithDelimiterInFinalFragmentAndBefore(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $client = new AsyncHttpClient('127.0.0.1', $port, '/head-limit');
            $client->maxResponseBytes = 16;

            $exactHead = $this->buildResponseHeadOfExactBytes(HttpConstants::MAX_REQUEST_HEAD_BYTES, 2);
            $delimiterLength = strlen(HttpConstants::HTTP_DELIMITER);
            $exactPrefix = substr($exactHead, 0, HttpConstants::MAX_REQUEST_HEAD_BYTES - $delimiterLength);
            $exactFinalFragment = HttpConstants::HTTP_DELIMITER . 'ok';

            $this->serveFragmentsUntilResult($server, $client, [$exactPrefix, $exactFinalFragment]);
            $exactResponse = $client->consumeResult();
            $this->assertSame(HttpConstants::HTTP_OK, $exactResponse->statusCode);
            $this->assertSame('ok', $exactResponse->body);

            $oneOverHead = $this->buildResponseHeadOfExactBytes(HttpConstants::MAX_REQUEST_HEAD_BYTES + 1, 2);
            $oneOverPrefix = substr($oneOverHead, 0, HttpConstants::MAX_REQUEST_HEAD_BYTES + 1 - $delimiterLength);
            $oneOverFinalFragment = HttpConstants::HTTP_DELIMITER . 'ok';

            $finalFragmentCaught = $this->runFragmentedFailure(
                $server,
                $client,
                [$oneOverPrefix, $oneOverFinalFragment],
                closeAfterFragments: false,
            );
            $this->assertInstanceOf(AsyncHttpResponseTooLargeException::class, $finalFragmentCaught);
            $this->assertSame(HttpConstants::MAX_REQUEST_HEAD_BYTES, $finalFragmentCaught->maxBytes);
            $this->assertSame(HttpConstants::MAX_REQUEST_HEAD_BYTES + 1, $finalFragmentCaught->observedBytes);
            $this->assertFalse($client->isBusy());

            $unterminatedHead = substr($oneOverPrefix, 0, HttpConstants::MAX_REQUEST_HEAD_BYTES - 16)
                . str_repeat('a', 80);
            $beforeDelimiterCaught = $this->runFragmentedFailure(
                $server,
                $client,
                [$unterminatedHead],
                closeAfterFragments: false,
            );
            $this->assertInstanceOf(AsyncHttpResponseTooLargeException::class, $beforeDelimiterCaught);
            $this->assertSame(HttpConstants::MAX_REQUEST_HEAD_BYTES, $beforeDelimiterCaught->maxBytes);
            $this->assertGreaterThan(HttpConstants::MAX_REQUEST_HEAD_BYTES, $beforeDelimiterCaught->observedBytes);
            $this->assertFalse($client->isBusy());
        } finally {
            fclose($server);
        }
    }

    /**
     * Null keeps the unlimited mode intact, while zero and negative limits are refused with InvalidArgumentException.
     */
    public function testNullLimitPreservesUnlimitedBehaviorAndNonPositiveValuesAreRefused(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $client = new AsyncHttpClient('127.0.0.1', $port, '/unlimited');
            $this->assertNull($client->maxResponseBytes);

            $largeBody = str_repeat('x', 64);
            $largeHead = $this->buildResponseHeadOfExactBytes(
                HttpConstants::MAX_REQUEST_HEAD_BYTES + 64,
                strlen($largeBody),
            );
            $this->serveFragmentsUntilResult($server, $client, [$largeHead . $largeBody]);
            $this->assertSame($largeBody, $client->consumeResult()->body);

            $client->maxResponseBytes = 32;
            $this->assertSame(32, $client->maxResponseBytes);

            foreach ([0, -1, -500] as $invalidLimit) {
                $thrown = null;
                try {
                    $client->maxResponseBytes = $invalidLimit;
                } catch (InvalidArgumentException $e) {
                    $thrown = $e;
                }

                $this->assertInstanceOf(InvalidArgumentException::class, $thrown);
                $this->assertSame(32, $client->maxResponseBytes);
            }

            $client->maxResponseBytes = null;
            $this->assertNull($client->maxResponseBytes);
            $this->serveFragmentsUntilResult($server, $client, [$largeHead . $largeBody]);
            $this->assertSame($largeBody, $client->consumeResult()->body);
        } finally {
            fclose($server);
        }
    }

    /**
     * Creates a non-blocking local TCP server bound to an ephemeral loopback port.
     *
     * @return array{0: resource, 1: int} Server socket and bound port
     */
    private function createServer(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($server, $errstr);
        stream_set_blocking($server, false);

        $name = stream_socket_get_name($server, false);
        $this->assertIsString($name);
        $port = (int)substr($name, strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        return [$server, $port];
    }

    /**
     * Starts a request, delivers all response fragments, closes the peer, and waits for a result.
     *
     * @param resource $server Server socket
     * @param AsyncHttpClient $client Client under test
     * @param list<string> $fragments Ordered raw response fragments
     */
    private function serveFragmentsUntilResult($server, AsyncHttpClient $client, array $fragments): void
    {
        $connection = $this->startAndDeliverFragments($server, $client, $fragments);

        try {
            fclose($connection);
            $connection = null;

            $deadline = microtime(true) + 3.0;
            while (!$client->hasResult() && $client->isBusy() && microtime(true) < $deadline) {
                $client->tick(microtime(true) * 1000);
            }
        } finally {
            if (is_resource($connection)) {
                fclose($connection);
            }
        }

        $this->assertTrue($client->hasResult(), 'Async HTTP client did not produce a result within timeout');
    }

    /**
     * Starts a request, delivers fragments until the client fails, and verifies the client closed its socket.
     *
     * @param resource $server Server socket
     * @param AsyncHttpClient $client Client under test
     * @param list<string> $fragments Ordered raw response fragments
     * @param bool $closeAfterFragments Whether to close the peer socket after sending all fragments
     * @return Throwable Caught failure thrown by the client
     */
    private function runFragmentedFailure(
        $server,
        AsyncHttpClient $client,
        array $fragments,
        bool $closeAfterFragments,
    ): Throwable {
        $connection = $this->acceptAfterRequest($server, $client);
        $caught = null;

        try {
            $this->writeFragmentsAndTick($connection, $client, $fragments);

            if ($closeAfterFragments) {
                fclose($connection);
                $connection = null;
            }

            $deadline = microtime(true) + 3.0;
            while ($client->isBusy() && microtime(true) < $deadline) {
                $client->tick(microtime(true) * 1000);
                if (is_resource($connection)) {
                    $read = [$connection];
                    $write = [];
                    $except = [];
                    stream_select($read, $write, $except, 0, 5000);
                }
            }
        } catch (Throwable $e) {
            $caught = $e;
        } finally {
            if ($caught !== null && is_resource($connection)) {
                $this->assertPeerClosed($connection);
            }
            if (is_resource($connection)) {
                fclose($connection);
            }
        }

        $this->assertNotNull($caught, 'Expected client to fail while receiving response');

        return $caught;
    }

    /**
     * Starts a request, accepts the connection, delivers fragments, and returns the still-open server connection.
     *
     * @param resource $server Server socket
     * @param AsyncHttpClient $client Client under test
     * @param list<string> $fragments Ordered raw response fragments
     * @return resource Accepted server connection
     */
    private function startAndDeliverFragments($server, AsyncHttpClient $client, array $fragments)
    {
        $connection = $this->acceptAfterRequest($server, $client);

        try {
            $this->writeFragmentsAndTick($connection, $client, $fragments);
        } catch (Throwable $e) {
            fclose($connection);
            throw $e;
        }

        return $connection;
    }

    /**
     * Starts a request and drives ticks until the server accepts the connection and reads the full request head.
     *
     * @param resource $server Server socket
     * @param AsyncHttpClient $client Client under test
     * @return resource Accepted non-blocking server connection
     */
    private function acceptAfterRequest($server, AsyncHttpClient $client)
    {
        $client->startNewRequest(microtime(true) * 1000);
        $connection = null;
        $requestBuffer = '';
        $deadline = microtime(true) + 3.0;

        while (microtime(true) < $deadline) {
            $client->tick(microtime(true) * 1000);

            if ($connection === null) {
                $read = [$server];
                $write = [];
                $except = [];
                if (stream_select($read, $write, $except, 0, 5000) > 0) {
                    $accepted = stream_socket_accept($server, 0);
                    if (is_resource($accepted)) {
                        $connection = $accepted;
                        stream_set_blocking($connection, false);
                    }
                }
            }

            if (is_resource($connection)) {
                $chunk = fread($connection, 8192);
                if (is_string($chunk) && $chunk !== '') {
                    $requestBuffer .= $chunk;
                }

                if (str_contains($requestBuffer, HttpConstants::HTTP_DELIMITER)) {
                    return $connection;
                }

                $read = [$connection];
                $write = [];
                $except = [];
                stream_select($read, $write, $except, 0, 5000);
            }
        }

        if (is_resource($connection)) {
            fclose($connection);
        }

        $this->fail('Server did not receive HTTP request within timeout');
    }

    /**
     * Writes fragments sequentially to the peer socket, ticking the client so each fragment is drained before the next.
     *
     * @param resource $connection Accepted server connection
     * @param AsyncHttpClient $client Client under test
     * @param list<string> $fragments Ordered raw response fragments
     */
    private function writeFragmentsAndTick($connection, AsyncHttpClient $client, array $fragments): void
    {
        $deadline = microtime(true) + 3.0;

        foreach ($fragments as $fragment) {
            $offset = 0;
            $length = strlen($fragment);

            while ($offset < $length && microtime(true) < $deadline) {
                $written = $this->writeWithoutWarning($connection, substr($fragment, $offset));
                if ($written === false) {
                    return;
                }

                $offset += $written;
                $client->tick(microtime(true) * 1000);

                if (!$client->isBusy()) {
                    return;
                }

                if ($offset < $length) {
                    $read = [];
                    $write = [$connection];
                    $except = [];
                    stream_select($read, $write, $except, 0, 5000);
                }
            }

            $drainTicks = max(2, (int)ceil($length / 8192) + 1);
            for ($i = 0; $i < $drainTicks && $client->isBusy(); $i++) {
                $client->tick(microtime(true) * 1000);
            }

            if (!$client->isBusy()) {
                return;
            }
        }
    }

    /**
     * Writes bytes to a non-blocking socket while suppressing broken-pipe warnings when the client closes early.
     *
     * @param resource $connection Server socket
     * @param string $data Bytes to write
     * @return int|false Number of bytes written, or false on write failure
     */
    private function writeWithoutWarning($connection, string $data): int|false
    {
        set_error_handler(static fn(): bool => true);
        try {
            return fwrite($connection, $data);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Verifies that the server-side socket observes EOF after the client closes its end.
     *
     * @param resource $connection Accepted server connection
     */
    private function assertPeerClosed($connection): void
    {
        $deadline = microtime(true) + 2.0;

        while (microtime(true) < $deadline) {
            $read = [$connection];
            $write = [];
            $except = [];
            $ready = stream_select($read, $write, $except, 0, 50_000);
            if ($ready !== false && $ready > 0) {
                $data = fread($connection, 8192);
                if ($data === '' && feof($connection)) {
                    return;
                }
            }
        }

        $this->fail('Expected client to close the socket after rejecting or resetting the request');
    }

    /**
     * Builds a complete raw HTTP response with exact Content-Length.
     *
     * @param int $statusCode HTTP status code
     * @param string $body Response body
     * @return string Raw HTTP response
     */
    private function response(int $statusCode, string $body): string
    {
        return $this->headersWithRawContentLength($statusCode, (string)strlen($body)) . $body;
    }

    /**
     * Builds raw HTTP response headers ending with the delimiter and a supplied Content-Length value.
     *
     * @param int $statusCode HTTP status code
     * @param string $declaredLength Raw Content-Length value
     * @return string Raw HTTP headers including terminating delimiter
     */
    private function headersWithRawContentLength(int $statusCode, string $declaredLength): string
    {
        return HttpConstants::HTTP_VERSION . " {$statusCode} Test" . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONTENT_LENGTH . ': ' . $declaredLength . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONNECTION . ': ' . HttpConstants::CONNECTION_VALUE_CLOSE
            . HttpConstants::HTTP_DELIMITER;
    }

    /**
     * Builds raw HTTP response headers for a chunked transfer response.
     *
     * @param int $statusCode HTTP status code
     * @return string Raw HTTP headers including terminating delimiter
     */
    private function chunkedHeaders(int $statusCode): string
    {
        return HttpConstants::HTTP_VERSION . " {$statusCode} Test" . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_TRANSFER_ENCODING . ': chunked' . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONNECTION . ': ' . HttpConstants::CONNECTION_VALUE_CLOSE
            . HttpConstants::HTTP_DELIMITER;
    }

    /**
     * Builds raw HTTP response headers without Content-Length or Transfer-Encoding.
     *
     * @param int $statusCode HTTP status code
     * @return string Raw HTTP headers including terminating delimiter
     */
    private function untilCloseHeaders(int $statusCode): string
    {
        return HttpConstants::HTTP_VERSION . " {$statusCode} Test" . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONNECTION . ': ' . HttpConstants::CONNECTION_VALUE_CLOSE
            . HttpConstants::HTTP_DELIMITER;
    }

    /**
     * Builds an HTTP response head whose total length including the trailing delimiter equals $totalHeadBytes.
     *
     * @param int $totalHeadBytes Exact head length in bytes including CRLFCRLF
     * @param int $contentLength Declared body length in bytes
     * @return string Raw HTTP response head ending in CRLFCRLF
     */
    private function buildResponseHeadOfExactBytes(int $totalHeadBytes, int $contentLength): string
    {
        $base = HttpConstants::HTTP_VERSION . ' ' . HttpConstants::HTTP_OK . ' Test' . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONTENT_LENGTH . ': ' . $contentLength . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONNECTION . ': ' . HttpConstants::CONNECTION_VALUE_CLOSE
            . HttpConstants::HTTP_LINE_SEPARATOR;
        $headerPrefix = 'X-Pad: ';
        $overhead = strlen($base) + strlen($headerPrefix) + strlen(HttpConstants::HTTP_DELIMITER);
        $padLength = $totalHeadBytes - $overhead;
        $this->assertGreaterThan(0, $padLength);

        $head = $base . $headerPrefix . str_repeat('p', $padLength) . HttpConstants::HTTP_DELIMITER;
        $this->assertSame($totalHeadBytes, strlen($head));

        return $head;
    }
}
