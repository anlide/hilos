<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\LLM;

use Hilos\API\AsyncHttpClient;
use Hilos\API\DTO\AsyncHttpResponse;
use Hilos\API\Exception\AsyncHttpTlsHandshakeException;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\TimeConstants;
use Hilos\LLM\Constants\LLMApiConstants;
use Hilos\LLM\Contract\AsyncChatLLMWithUsageInterface;
use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\DTO\MessageImage;
use Hilos\LLM\Exception\LLMRequestException;
use Hilos\LLM\Exception\LLMResponseException;
use Hilos\LLM\Exception\LLMResultUnavailableException;
use Hilos\LLM\Local\Chat\AsyncOllamaChatProvider;
use Hilos\Tests\Fixtures\OllamaSocketPairHttpClient;
use Hilos\Tests\Unit\AsyncHttpClientTest;
use Hilos\LLM\Routing\LlmProfileCatalogConstants;
use Hilos\LLM\Routing\LlmProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Tests request transport and completed responses for the local model.
 *
 * Both cases talk to one plain HTTP peer on purpose. The subject is the choice the provider makes
 * from its address, not the work of TLS itself. That work is held elsewhere: the answer of a real
 * TLS peer by the chat stand, where every sign-in through a provider reaches the stand gateway over
 * TLS (the HIL-732 scenario in demo/chat/tests/e2e/tests/auth.spec.ts), and the refusal of an
 * untrusted one by {@see AsyncHttpClientTest::testTlsHandshakeRejectsUntrustedCertificate()}. A plain
 * peer shows the choice both ways: an http address still reaches it, an https address cannot finish
 * a handshake with it (HIL-925).
 */
final class AsyncOllamaChatProviderTest extends TestCase
{
    /** Model name the calls carry; the peer does not read it. */
    private const string MODEL = 'stand';

    /** @return array<string, array{array<string, mixed>, ?int, ?int}> Usage fields and expected counts */
    public static function usageCases(): array
    {
        return [
            'both counts' => [['prompt_eval_count' => 12, 'eval_count' => 4], 12, 4],
            'zero input only' => [['prompt_eval_count' => 0], 0, null],
            'zero output only' => [['eval_count' => 0], null, 0],
            'missing counts' => [[], null, null],
            'null output' => [['prompt_eval_count' => 12, 'eval_count' => null], 12, null],
            'string output' => [['prompt_eval_count' => 12, 'eval_count' => '4'], 12, null],
            'fractional input' => [['prompt_eval_count' => 12.5, 'eval_count' => 4], null, 4],
            'float input' => [['prompt_eval_count' => 12.0, 'eval_count' => 4], null, 4],
            'boolean output' => [['prompt_eval_count' => 12, 'eval_count' => false], 12, null],
            'negative input' => [['prompt_eval_count' => -1, 'eval_count' => 4], null, 4],
        ];
    }

    /** @return array<string, array{?string, class-string, string}> Response body and expected refusal */
    public static function refusedResultCases(): array
    {
        return [
            'no response' => [null, LLMResultUnavailableException::class, 'No Ollama generation result is available'],
            'empty body' => ['', LLMResponseException::class, 'Ollama response body is empty'],
            'incomplete JSON' => ['{', LLMResponseException::class, LLMApiConstants::LOG_OLLAMA_RESPONSE_INVALID],
            'missing text' => [
                '{"prompt_eval_count":12,"eval_count":4}',
                LLMResponseException::class,
                LLMApiConstants::LOG_OLLAMA_RESPONSE_INVALID,
            ],
            'nonstring text' => ['{"response":42}', LLMResponseException::class, LLMApiConstants::LOG_OLLAMA_RESPONSE_INVALID],
        ];
    }

    /**
     * An http address is reached without encryption, and the answer still arrives.
     */
    public function testPlainAddressCarriesTheAnswer(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $provider = new AsyncOllamaChatProvider('http://127.0.0.1:' . $port, self::MODEL);
            $provider->startGenerate([['role' => 'user', 'content' => 'hello']], new ChatGenerateOptions());
            $this->serveUntilFinished($server, $provider, '{"response":"granted"}');

            $this->assertSame('granted', $provider->consumeResult());
        } finally {
            fclose($server);
        }
    }

    /** Ollama receives the base64 data of every picture in the request body. */
    public function testRequestCarriesPictures(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $provider = new AsyncOllamaChatProvider('http://127.0.0.1:' . $port, self::MODEL);
            $provider->startGenerate([
                new Message(Message::ROLE_USER, 'first', [new MessageImage('image/jpeg', 'AAEC')]),
                new Message(Message::ROLE_USER, 'second', [new MessageImage('image/png', 'AQID')]),
            ], new ChatGenerateOptions());
            $request = null;
            $this->serveUntilFinished($server, $provider, '{"response":"granted"}', $request);

            $this->assertIsString($request);
            $body = substr($request, strpos($request, HttpConstants::HTTP_DELIMITER) + strlen(HttpConstants::HTTP_DELIMITER));
            $decoded = json_decode($body, true);
            $this->assertSame(['AAEC', 'AQID'], $decoded['images']);
            $this->assertSame('granted', $provider->consumeResult());
        } finally {
            fclose($server);
        }
    }

    /** When temperature and maxTokens are omitted, options is not present in the body. */
    public function testRequestOmitsOptionsWhenTemperatureAndMaxTokensAreNull(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $provider = new AsyncOllamaChatProvider('http://127.0.0.1:' . $port, self::MODEL);
            $provider->startGenerate([['role' => 'user', 'content' => 'hello']], new ChatGenerateOptions());
            $request = null;
            $this->serveUntilFinished($server, $provider, '{"response":"granted"}', $request);

            $this->assertIsString($request);
            $body = substr($request, strpos($request, HttpConstants::HTTP_DELIMITER) + strlen(HttpConstants::HTTP_DELIMITER));
            $decoded = json_decode($body, true);
            $this->assertArrayNotHasKey('options', $decoded);
        } finally {
            fclose($server);
        }
    }

    /** When maxTokens is provided without temperature, options contains num_predict and no temperature. */
    public function testRequestCarriesNumPredictWithoutTemperatureWhenMaxTokensSet(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $provider = new AsyncOllamaChatProvider('http://127.0.0.1:' . $port, self::MODEL);
            $provider->startGenerate([['role' => 'user', 'content' => 'hello']], new ChatGenerateOptions(maxTokens: 50));
            $request = null;
            $this->serveUntilFinished($server, $provider, '{"response":"granted"}', $request);

            $this->assertIsString($request);
            $body = substr($request, strpos($request, HttpConstants::HTTP_DELIMITER) + strlen(HttpConstants::HTTP_DELIMITER));
            $decoded = json_decode($body, true);
            $this->assertArrayHasKey('options', $decoded);
            $this->assertSame(50, $decoded['options']['num_predict']);
            $this->assertArrayNotHasKey('temperature', $decoded['options']);
        } finally {
            fclose($server);
        }
    }

    /** An explicit 0.0 temperature is retained in options. */
    public function testRequestCarriesTemperatureWhenExplicitZero(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $provider = new AsyncOllamaChatProvider('http://127.0.0.1:' . $port, self::MODEL);
            $provider->startGenerate([['role' => 'user', 'content' => 'hello']], new ChatGenerateOptions(temperature: 0.0));
            $request = null;
            $this->serveUntilFinished($server, $provider, '{"response":"granted"}', $request);

            $this->assertIsString($request);
            $body = substr($request, strpos($request, HttpConstants::HTTP_DELIMITER) + strlen(HttpConstants::HTTP_DELIMITER));
            $decoded = json_decode($body, true);
            $this->assertArrayHasKey('options', $decoded);
            $this->assertEquals(0.0, $decoded['options']['temperature']);
            $this->assertArrayNotHasKey('num_predict', $decoded['options']);
        } finally {
            fclose($server);
        }
    }

    /**
     * An https address is reached over TLS: against a plain peer the request fails on the handshake.
     */
    public function testHttpsAddressEncryptsTheConnection(): void
    {
        [$server, $port] = $this->createServer();

        try {
            $provider = new AsyncOllamaChatProvider('https://127.0.0.1:' . $port, self::MODEL);
            $provider->startGenerate([['role' => 'user', 'content' => 'hello']], new ChatGenerateOptions());

            try {
                $this->serveUntilFinished($server, $provider, '{"response":"granted"}');
                $this->fail('A plain peer answered a request the provider was to send over TLS');
            } catch (LLMRequestException $failure) {
                $this->assertInstanceOf(AsyncHttpTlsHandshakeException::class, $failure->getPrevious());
            }
        } finally {
            fclose($server);
        }
    }

    /**
     * @param array<string, mixed> $usageFields Usage portion of the HTTP response
     * @param ?int $expectedInputTokens Expected input count
     * @param ?int $expectedOutputTokens Expected output count
     */
    #[DataProvider('usageCases')]
    public function testConsumesTextAndIndependentTokenCounts(
        array $usageFields,
        ?int $expectedInputTokens,
        ?int $expectedOutputTokens,
    ): void {
        $provider = new AsyncOllamaChatProvider('http://127.0.0.1', self::MODEL);
        $this->completeResponse($provider, json_encode(
            [LLMApiConstants::KEY_RESPONSE => "  reply\n"] + $usageFields,
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
        ));

        $result = $provider->consumeResultWithUsage();

        $this->assertSame('reply', $result->text);
        $this->assertSame($expectedInputTokens, $result->inputTokens);
        $this->assertSame($expectedOutputTokens, $result->outputTokens);
    }

    /** Both readers consume the same buffer, and each response supplies its own counts. */
    public function testTextAndUsageReadersShareOneResponse(): void
    {
        $provider = new AsyncOllamaChatProvider('http://127.0.0.1', self::MODEL);
        $this->assertInstanceOf(AsyncChatLLMWithUsageInterface::class, $provider);
        $withUsage = '{"response":"  reply  ","prompt_eval_count":12,"eval_count":4}';

        $this->completeResponse($provider, $withUsage);
        $this->assertTrue($provider->hasResult());
        $result = $provider->consumeResultWithUsage();
        $this->assertSame(12, $result->inputTokens);
        $this->assertSame(4, $result->outputTokens);
        $this->assertFalse($provider->hasResult());

        try {
            $provider->consumeResult();
            $this->fail('The text reader accepted an already consumed response');
        } catch (LLMResultUnavailableException) {
            $this->assertFalse($provider->hasResult());
        }

        $this->completeResponse($provider, '{"response":"next reply"}');
        $result = $provider->consumeResultWithUsage();
        $this->assertSame('next reply', $result->text);
        $this->assertNull($result->inputTokens);
        $this->assertNull($result->outputTokens);

        $this->completeResponse($provider, $withUsage);
        $this->assertSame('reply', $provider->consumeResult());
        $this->assertFalse($provider->hasResult());
        $this->expectException(LLMResultUnavailableException::class);
        $provider->consumeResultWithUsage();
    }

    /** Completion is journaled before consumption, and a reused client takes fresh call metadata. */
    public function testRecordsEachAttemptOnce(): void
    {
        $provider = new AsyncOllamaChatProvider('http://127.0.0.1', self::MODEL);
        $transport = OllamaSocketPairHttpClient::attach($provider);
        $messages = [[LLMApiConstants::KEY_ROLE => Message::ROLE_USER, LLMApiConstants::KEY_CONTENT => 'private prompt']];

        ob_start();
        try {
            $provider->timeout();
            $provider->reset();
            self::assertSame('', ob_get_contents());

            $provider->startGenerate($messages, new ChatGenerateOptions(), ChatCallContext::forUser(42));
            $this->deliverResponse($provider, $transport, '{"response":" reply ","prompt_eval_count":12,"eval_count":4}');
            self::assertStringContainsString('LLM call ', ob_get_contents());
            self::assertSame('reply', $provider->consumeResult());
            $provider->tick(OllamaSocketPairHttpClient::START_MS);

            $provider->startGenerate($messages, new ChatGenerateOptions());
            $this->deliverResponse($provider, $transport, '{"prompt_eval_count":0,"error":"private response detail"}');
            self::assertTrue($provider->hasResult());
            try {
                $provider->consumeResultWithUsage();
                self::fail('An unusable response was accepted');
            } catch (LLMResponseException) {
                self::assertFalse($provider->hasResult());
            }

            $provider->startGenerate($messages, new ChatGenerateOptions());
            $provider->reset();
            $provider->reset();
            $provider->tick(OllamaSocketPairHttpClient::START_MS);
            try {
                $provider->consumeResult();
                self::fail('A canceled response was available');
            } catch (LLMResultUnavailableException) {
                self::assertFalse($provider->hasResult());
            }

            $provider->startGenerate($messages, new ChatGenerateOptions());
            $provider->timeout();
            $provider->reset();
            $provider->timeout();
            self::assertFalse($provider->isBusy());
            self::assertFalse($provider->hasResult());
        } finally {
            $output = ob_get_clean();
        }

        self::assertStringNotContainsString('private', $output);
        preg_match_all('/LLM call (.+)$/m', $output, $matches);
        self::assertCount(4, $matches[1]);
        [$success, $invalid, $canceled, $timeout] = array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            $matches[1],
        );

        self::assertSame([
            'profile' => LlmProfileCatalogConstants::DEFAULT_PROFILE,
            'provider' => LlmProvider::LOCAL->value,
            'model' => self::MODEL,
            'initiator' => 'user:42',
            'outcome' => 'ok',
            'inputTokens' => 12,
            'outputTokens' => 4,
        ], $success);

        self::assertSame('app', $invalid['initiator']);
        self::assertSame('invalid_response', $invalid['outcome']);
        self::assertSame(0, $invalid['inputTokens']);
        self::assertNull($invalid['outputTokens']);
        self::assertSame('canceled', $canceled['outcome']);
        self::assertSame('app', $canceled['initiator']);
        self::assertNull($canceled['inputTokens']);
        self::assertNull($canceled['outputTokens']);
        self::assertSame('timeout', $timeout['outcome']);
        self::assertSame('app', $timeout['initiator']);
        self::assertNull($timeout['inputTokens']);
        self::assertNull($timeout['outputTokens']);
    }

    /**
     * @param ?string $body Completed response body, or null when no response is ready
     * @param class-string $exceptionClass Expected exception class
     * @param string $message Expected exception message prefix
     */
    #[DataProvider('refusedResultCases')]
    public function testRetainsResultRefusals(?string $body, string $exceptionClass, string $message): void
    {
        $provider = new AsyncOllamaChatProvider('http://127.0.0.1', self::MODEL);
        if ($body !== null) {
            $this->completeResponse($provider, $body);
        }

        $this->expectException($exceptionClass);
        $this->expectExceptionMessage($message);
        $provider->consumeResultWithUsage();
    }

    /**
     * @param AsyncOllamaChatProvider $provider Client to advance through connect, send and receive
     * @param OllamaSocketPairHttpClient $transport Peer sending the response
     * @param string $body Complete response body
     */
    private function deliverResponse(
        AsyncOllamaChatProvider $provider,
        OllamaSocketPairHttpClient $transport,
        string $body,
    ): void {
        $provider->tick(OllamaSocketPairHttpClient::START_MS);
        $provider->tick(OllamaSocketPairHttpClient::START_MS);
        $transport->reply($body);
        $provider->tick(OllamaSocketPairHttpClient::START_MS);
    }

    /**
     * @param AsyncOllamaChatProvider $provider Provider receiving the response
     * @param string $body Completed HTTP response body
     */
    private function completeResponse(AsyncOllamaChatProvider $provider, string $body): void
    {
        $client = new ReflectionProperty(AsyncOllamaChatProvider::class, 'httpClient')->getValue($provider);
        new ReflectionProperty(AsyncHttpClient::class, 'lastResponse')->setValue(
            $client,
            new AsyncHttpResponse(HttpConstants::HTTP_OK, '', $body),
        );
        new ReflectionProperty(AsyncHttpClient::class, 'hasNewResult')->setValue($client, true);
    }

    /**
     * Creates a non-blocking local TCP server.
     *
     * @return array{0: resource, 1: int} Server socket and port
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
     * Runs the provider against a plain HTTP peer until its result or its failure arrives.
     *
     * The peer behaves as a plain server does: a request is answered once its head has arrived, and
     * bytes that cannot open an HTTP request - a TLS handshake among them - get a 400 and a hang-up.
     *
     * @param resource $server Server socket
     * @param AsyncOllamaChatProvider $provider Provider under test
     * @param string $body Body of the answer to a well-formed request
     * @param ?string $receivedRequest Full request recorded by the peer
     */
    private function serveUntilFinished($server, AsyncOllamaChatProvider $provider, string $body, ?string &$receivedRequest = null): void
    {
        $connection = null;
        $requestBuffer = '';
        $deadline = microtime(true) + 2.0;

        try {
            while (!$provider->hasResult() && microtime(true) < $deadline) {
                $provider->tick(microtime(true) * 1000);

                if ($connection === null) {
                    $read = [$server];
                    $write = [];
                    $except = [];
                    if (stream_select($read, $write, $except, 0, 0) > 0) {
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

                    if ($requestBuffer !== '' && preg_match('/^[A-Z]/', $requestBuffer) !== 1) {
                        fwrite($connection, $this->response(400, 'Bad Request'));
                        fclose($connection);
                        $connection = null;
                    } elseif (str_contains($requestBuffer, HttpConstants::HTTP_DELIMITER)) {
                        [$head, $requestBody] = explode(HttpConstants::HTTP_DELIMITER, $requestBuffer, 2);
                        preg_match('/Content-Length:\s*(\d+)/i', $head, $lengthMatch);
                        if (strlen($requestBody) < (int)($lengthMatch[1] ?? 0)) {
                            continue;
                        }
                        $receivedRequest = $requestBuffer;
                        fwrite($connection, $this->response(200, $body));
                        fclose($connection);
                        $connection = null;
                    }
                }

                usleep(1000);
            }
        } finally {
            if (is_resource($connection)) {
                fclose($connection);
            }
        }

        $this->assertTrue($provider->hasResult(), 'Ollama provider did not finish within timeout');
    }

    /**
     * Builds a raw HTTP response.
     *
     * @param int $statusCode HTTP status code
     * @param string $body Response body
     * @return string Raw HTTP response
     */
    private function response(int $statusCode, string $body): string
    {
        return "HTTP/1.1 {$statusCode} Test" . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONTENT_LENGTH . ': ' . strlen($body) . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONNECTION . ': close'
            . HttpConstants::HTTP_DELIMITER
            . $body;
    }
}
