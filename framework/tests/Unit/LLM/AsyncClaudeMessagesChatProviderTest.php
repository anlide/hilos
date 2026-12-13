<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\LLM;

use Hilos\API\AsyncHttpClient;
use Hilos\API\Exception\AsyncHttpStatusException;
use Hilos\API\Exception\AsyncHttpTimeoutException;
use Hilos\API\Exception\AsyncHttpTlsHandshakeException;
use Hilos\Constants\HttpConstants;
use Hilos\LLM\Constants\LLMApiConstants;
use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\DTO\MessageImage;
use Hilos\LLM\Exception\LLMClientBusyException;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\Exception\LLMRequestException;
use Hilos\LLM\Exception\LLMResponseException;
use Hilos\LLM\Exception\LLMResultUnavailableException;
use Hilos\LLM\External\Chat\AsyncClaudeMessagesChatProvider;
use Hilos\Socket\Exception\SocketConnectException;
use Hilos\LLM\Routing\LlmProfileCatalogConstants;
use Hilos\LLM\Routing\LlmProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class AsyncClaudeMessagesChatProviderTest extends TestCase
{
    private const string BASE_URL = 'https://api.anthropic.com';
    private const string API_KEY = 'test-claude-key';
    private const string MODEL = 'profile-model';
    private const string REPLY = '{"type":"message","stop_reason":"end_turn","content":[{"type":"text","text":"  Reply  "}]}';

    private ?CapturedClaudeHttpClient $transport = null;

    /** @return array<string, array{string, string, string, int, string}> Base URL and expected request target */
    public static function endpoints(): array
    {
        return [
            'default' => [self::BASE_URL, '/v1/messages', 'api.anthropic.com', 443, 'api.anthropic.com'],
            'stand prefix' => [
                'https://stand.example:8443/external-model/claude/',
                '/external-model/claude/v1/messages',
                'stand.example',
                8443,
                'stand.example:8443',
            ],
            'versioned prefix' => [
                'https://stand.example/external-model/claude/v1/',
                '/external-model/claude/v1/messages',
                'stand.example',
                443,
                'stand.example',
            ],
        ];
    }

    /** @return array<string, array{?string, ?string, ?int}> Invalid model and token options */
    public static function invalidOptions(): array
    {
        return [
            'missing model' => [null, null, null],
            'empty profile model' => ['', null, null],
            'empty override' => [self::MODEL, '', null],
            'zero limit' => [self::MODEL, null, 0],
            'negative limit' => [self::MODEL, null, -1],
        ];
    }

    /** @return array<string, array{array<string, mixed>, ?int, ?int}> Optional usage and expected counts */
    public static function usageCases(): array
    {
        return [
            'both counts' => [['usage' => ['input_tokens' => 12, 'output_tokens' => 4]], 12, 4],
            'zero input only' => [['usage' => ['input_tokens' => 0]], 0, null],
            'zero output only' => [['usage' => ['output_tokens' => 0]], null, 0],
            'no usage' => [[], null, null],
            'non-object usage' => [['usage' => 'unavailable'], null, null],
            'string input' => [['usage' => ['input_tokens' => '12', 'output_tokens' => 4]], null, 4],
            'boolean input' => [['usage' => ['input_tokens' => true, 'output_tokens' => 4]], null, 4],
            'float output' => [['usage' => ['input_tokens' => 12, 'output_tokens' => 4.0]], 12, null],
            'negative output' => [['usage' => ['input_tokens' => 12, 'output_tokens' => -1]], 12, null],
        ];
    }

    /** @return array<string, array{string, string}> Response body and safe diagnostic */
    public static function failedResponses(): array
    {
        return [
            'empty body' => ['', 'Claude Messages response is not a readable message'],
            'broken JSON' => ['{"data":"private response detail"', 'Claude Messages response is not a readable message'],
            'wrong type' => ['{"type":"error","content":"private response detail"}', 'Claude Messages response is not a readable message'],
            'missing content' => ['{"type":"message","stop_reason":"end_turn"}', 'Claude Messages response has invalid content'],
            'content serialized as an empty object' => [
                '{"type":"message","stop_reason":"end_turn","content":{}}',
                'Claude Messages response has invalid content',
            ],
            'content block missing its type' => [
                '{"type":"message","stop_reason":"end_turn","content":[{"text":"Reply"}]}',
                'Claude Messages response has an invalid content block',
            ],
            'non-text content' => [
                '{"type":"message","stop_reason":"end_turn","content":[{"type":"thinking","text":"private response detail"}]}',
                'Claude Messages response has no text',
            ],
            'blank text' => [
                '{"type":"message","stop_reason":"end_turn","content":[{"type":"text","text":"  "}]}',
                'Claude Messages response has no text',
            ],
            'malformed text block' => [
                '{"type":"message","stop_reason":"end_turn","content":[{"type":"text","text":42}]}',
                'Claude Messages response has an invalid text block',
            ],
            'refusal' => [
                '{"type":"message","stop_reason":"refusal","content":[{"type":"text","text":"private response detail"}]}',
                'Claude Messages refused generation',
            ],
            'token limit stop' => [
                '{"type":"message","stop_reason":"max_tokens","content":[{"type":"text","text":"private response detail"}]}',
                'Claude Messages generation did not complete',
            ],
            'missing stop reason' => [
                '{"type":"message","content":[{"type":"text","text":"private response detail"}]}',
                'Claude Messages generation did not complete',
            ],
        ];
    }

    /**
     * @param string $baseUrl Configured base URL
     * @param string $path Expected request path
     * @param string $host Expected connection host and TLS peer name
     * @param int $port Expected transport port
     * @param string $authority Expected value of the HTTP Host field
     */
    #[DataProvider('endpoints')]
    public function testSendsMessagesToResolvedEndpoint(string $baseUrl, string $path, string $host, int $port, string $authority): void
    {
        $provider = $this->createProvider($baseUrl);
        self::assertSame($host, new ReflectionProperty(AsyncHttpClient::class, 'host')->getValue($this->transport));
        self::assertSame($port, new ReflectionProperty(AsyncHttpClient::class, 'port')->getValue($this->transport));

        $provider->startGenerate([new Message(Message::ROLE_USER, 'Hello')], new ChatGenerateOptions());
        self::assertTrue($provider->isBusy());
        self::assertFalse($provider->hasResult());

        [$head, $body] = $this->captureRequest($provider);
        self::assertSame($host, $this->transport->tlsPeerName);
        self::assertStringStartsWith(HttpConstants::METHOD_POST . ' ' . $path . ' ' . HttpConstants::HTTP_VERSION, $head);
        self::assertSame(1, preg_match_all('/^' . HttpConstants::HEADER_HOST . ':/mi', $head));
        self::assertStringContainsString(HttpConstants::HEADER_HOST . ': ' . $authority . HttpConstants::HTTP_LINE_SEPARATOR, $head);
        self::assertStringContainsString('x-api-key: ' . self::API_KEY . HttpConstants::HTTP_LINE_SEPARATOR, $head);
        self::assertStringContainsString('anthropic-version: 2026-10-21' . HttpConstants::HTTP_LINE_SEPARATOR, $head);
        self::assertStringContainsString('Content-Type: application/json' . HttpConstants::HTTP_LINE_SEPARATOR, $head);
        self::assertStringNotContainsString('Authorization:', $head);

        self::assertSame([
            'model' => self::MODEL,
            'max_tokens' => 1024,
            'stream' => false,
            'messages' => [['role' => Message::ROLE_USER, 'content' => 'Hello']],
        ], $body);
    }

    /** System prompts move to ordered text blocks and images retain their MIME type and data. */
    public function testSerializesInstructionsAndImagesWithRequestModel(): void
    {
        $provider = $this->createProvider();
        $provider->startGenerate([
            new Message(Message::ROLE_SYSTEM, 'Inspect the pictures.'),
            new Message(Message::ROLE_USER, 'What is shown?', [
                new MessageImage('image/jpeg', 'AAEC'),
                new MessageImage('image/png', 'AwQF'),
            ]),
            [LLMApiConstants::KEY_ROLE => Message::ROLE_SYSTEM, LLMApiConstants::KEY_CONTENT => 'Answer briefly.'],
            [LLMApiConstants::KEY_ROLE => Message::ROLE_ASSISTANT, LLMApiConstants::KEY_CONTENT => 'I will.'],
        ], new ChatGenerateOptions(
            model: 'request-model',
            temperature: 0.0,
            maxTokens: 25,
            responseFormat: [LLMApiConstants::KEY_TYPE => 'json_object'],
        ));

        [, $body] = $this->captureRequest($provider);
        self::assertSame([
            'model' => 'request-model',
            'max_tokens' => 25,
            'stream' => false,
            'messages' => [
                ['role' => Message::ROLE_USER, 'content' => [
                    ['type' => 'text', 'text' => 'What is shown?'],
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'AAEC']],
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'AwQF']],
                ]],
                ['role' => Message::ROLE_ASSISTANT, 'content' => 'I will.'],
            ],
            'system' => [
                ['type' => 'text', 'text' => 'Inspect the pictures.'],
                ['type' => 'text', 'text' => 'Answer briefly.'],
            ],
        ], $body);
    }

    /** Missing and empty credentials are refused during construction. */
    public function testRequiresApiKey(): void
    {
        foreach ([null, ''] as $key) {
            try {
                new AsyncClaudeMessagesChatProvider(self::BASE_URL, $key);
                self::fail('Construction accepted a missing API key');
            } catch (LLMConfigurationException $e) {
                self::assertSame('An API key is required for Claude Messages', $e->getMessage());
            }
        }
    }

    /**
     * @param ?string $defaultModel Profile model
     * @param ?string $requestModel Explicit model
     * @param ?int $maxTokens Explicit output budget
     */
    #[DataProvider('invalidOptions')]
    public function testRefusesInvalidOptionsBeforeOpeningSocket(?string $defaultModel, ?string $requestModel, ?int $maxTokens): void
    {
        $provider = $this->createProvider(defaultModel: $defaultModel);
        $this->expectException(LLMConfigurationException::class);

        try {
            $provider->startGenerate([new Message(Message::ROLE_USER, 'Hello')], new ChatGenerateOptions($requestModel, maxTokens: $maxTokens));
        } finally {
            self::assertNull($this->transport->peer);
            self::assertFalse($provider->isBusy());
        }
    }

    /**
     * @param array<string, mixed> $usage Reported usage fields
     * @param ?int $inputTokens Expected input count
     * @param ?int $outputTokens Expected output count
     */
    #[DataProvider('usageCases')]
    public function testJoinsTextBlocksAndReadsIndependentUsage(array $usage, ?int $inputTokens, ?int $outputTokens): void
    {
        $provider = $this->createProvider();
        $this->startRequest($provider);
        $this->sendResponse($provider, json_encode([
            'type' => 'message',
            'stop_reason' => 'stop_sequence',
            'content' => [
                ['type' => 'text', 'text' => '  One '],
                ['type' => 'thinking', 'text' => 'ignored'],
                ['type' => 'text', 'text' => "two\n "],
            ],
        ] + $usage, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        self::assertFalse($provider->isBusy());
        self::assertTrue($provider->hasResult());
        self::assertTrue($provider->isInFlight());
        $result = $provider->consumeResultWithUsage();
        self::assertSame('One two', $result->text);
        self::assertSame($inputTokens, $result->inputTokens);
        self::assertSame($outputTokens, $result->outputTokens);
        self::assertFalse($provider->hasResult());
        self::assertFalse($provider->isInFlight());
        $this->expectException(LLMResultUnavailableException::class);
        $provider->consumeResult();
    }

    /** Text-only consumption drains the same response as the usage-aware method. */
    public function testConsumingTextLeavesNoUsageResult(): void
    {
        $provider = $this->createProvider();
        $this->startRequest($provider);
        $this->sendResponse($provider, self::REPLY);

        self::assertSame('Reply', $provider->consumeResult());
        self::assertFalse($provider->hasResult());
        $this->expectException(LLMResultUnavailableException::class);
        $provider->consumeResultWithUsage();
    }

    /** Completion is journaled before consumption, and a reused client takes fresh call metadata. */
    public function testRecordsEachAttemptOnce(): void
    {
        $provider = $this->createProvider();
        $messages = [[LLMApiConstants::KEY_ROLE => Message::ROLE_USER, LLMApiConstants::KEY_CONTENT => 'private prompt']];

        ob_start();
        try {
            $provider->startGenerate($messages, new ChatGenerateOptions());
            $this->advanceToReceive($provider);
            $this->sendResponse($provider, '{"type":"message","stop_reason":"end_turn","content":[{"type":"text","text":" reply "}]'
                . ',"usage":{"input_tokens":12,"output_tokens":4}}');
            self::assertStringContainsString('LLM call ', ob_get_contents());
            self::assertSame('reply', $provider->consumeResult());
            $provider->tick(CapturedClaudeHttpClient::START_MS);

            $provider->startGenerate($messages, new ChatGenerateOptions());
            $this->advanceToReceive($provider);
            $this->sendResponse(
                $provider,
                '{"type":"message","stop_reason":"end_turn","usage":{"input_tokens":0},"error":"private response detail"}',
            );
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
            $provider->tick(CapturedClaudeHttpClient::START_MS);
            try {
                $provider->consumeResult();
                self::fail('A canceled response was available');
            } catch (LLMResultUnavailableException) {
                self::assertFalse($provider->hasResult());
            }
        } finally {
            $output = ob_get_clean();
        }

        self::assertStringNotContainsString('private', $output);
        preg_match_all('/LLM call (.+)$/m', $output, $matches);
        self::assertCount(3, $matches[1]);
        [$success, $invalid, $canceled] = array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            $matches[1],
        );

        self::assertSame([
            'profile' => LlmProfileCatalogConstants::DEFAULT_PROFILE,
            'provider' => LlmProvider::CLAUDE->value,
            'model' => self::MODEL,
            'initiator' => 'app',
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
    }

    /**
     * @param string $body Provider response
     * @param string $diagnostic Expected safe message
     */
    #[DataProvider('failedResponses')]
    public function testRejectsUnusableResponseAndDrainsBuffer(string $body, string $diagnostic): void
    {
        $provider = $this->createProvider();
        $this->startRequest($provider);
        $this->sendResponse($provider, $body);

        try {
            $provider->consumeResultWithUsage();
            self::fail('The provider accepted an unusable response');
        } catch (LLMResponseException $e) {
            self::assertSame($diagnostic, $e->getMessage());
            self::assertFalse($provider->hasResult());
        }
    }

    /** A non-success status retains its cause without exposing the key or response body in the message. */
    public function testWrapsHttpStatusFailure(): void
    {
        $this->expectOutputRegex('/LLM call .*"outcome":"http_error","inputTokens":null,"outputTokens":null\}\n$/');
        $provider = $this->createProvider();
        $this->startRequest($provider);

        try {
            $this->sendResponse($provider, self::API_KEY . ' private response detail', HttpConstants::HTTP_SERVICE_UNAVAILABLE);
            self::fail('The provider accepted a failed HTTP request');
        } catch (LLMRequestException $e) {
            self::assertSame('Claude Messages request failed', $e->getMessage());
            $cause = $e->getPrevious();
            self::assertInstanceOf(AsyncHttpStatusException::class, $cause);
            self::assertSame(HttpConstants::HTTP_SERVICE_UNAVAILABLE, $cause->statusCode);
            self::assertFalse($provider->isBusy());
            self::assertFalse($provider->hasResult());
        }
    }

    /** A TLS failure is exposed as a request failure and ends the active request. */
    public function testWrapsTlsFailure(): void
    {
        $provider = $this->createProvider();
        $this->transport->handshakeSucceeds = false;
        $provider->startGenerate([new Message(Message::ROLE_USER, 'Hello')], new ChatGenerateOptions());
        $provider->tick(CapturedClaudeHttpClient::START_MS);

        try {
            $provider->tick(CapturedClaudeHttpClient::START_MS);
            self::fail('The provider accepted a failed TLS handshake');
        } catch (LLMRequestException $e) {
            self::assertInstanceOf(AsyncHttpTlsHandshakeException::class, $e->getPrevious());
            self::assertFalse($provider->isBusy());
        }
    }

    /** The configured timeout is measured from request start in milliseconds. */
    public function testWrapsTimeoutAtConfiguredDeadline(): void
    {
        $provider = $this->createProvider();
        $lines = [];
        $context = ChatCallContext::forCliPing(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $this->expectOutputString('');
        $provider->startGenerate([new Message(Message::ROLE_USER, 'Hello')], new ChatGenerateOptions(timeoutSec: 0.25), $context);

        $provider->tick(CapturedClaudeHttpClient::START_MS + 249);
        self::assertSame([], $lines);
        self::assertTrue($provider->isBusy());
        try {
            $provider->tick(CapturedClaudeHttpClient::START_MS + 250);
            self::fail('The request remained active at its deadline');
        } catch (LLMRequestException $e) {
            self::assertInstanceOf(AsyncHttpTimeoutException::class, $e->getPrevious());
            self::assertFalse($provider->isBusy());
            self::assertFalse($provider->hasResult());
        }
        $provider->reset();
        self::assertCount(1, $lines);
        self::assertMatchesRegularExpression(
            '/^\[.+\] LLM call .*"initiator":"cli:llm:ping","outcome":"timeout","inputTokens":null,"outputTokens":null\}$/',
            $lines[0],
        );
    }

    /** A connection failure at start is exposed as a request failure. */
    public function testWrapsConnectionFailure(): void
    {
        $this->expectOutputRegex('/LLM call .*"outcome":"transport_error","inputTokens":null,"outputTokens":null\}\n$/');
        $provider = $this->createProvider();
        $this->transport->connectionSucceeds = false;

        try {
            $provider->startGenerate([new Message(Message::ROLE_USER, 'Hello')], new ChatGenerateOptions());
            self::fail('The provider accepted a failed connection');
        } catch (LLMRequestException $e) {
            self::assertInstanceOf(SocketConnectException::class, $e->getPrevious());
            self::assertFalse($provider->isBusy());
        }
    }

    /** An in-flight request excludes a second start, and reset frees the client for reuse. */
    public function testCancelsInFlightRequestAndDiscardsUnreadResponse(): void
    {
        $this->expectOutputRegex('/^[^\n]+LLM call .*"outcome":"canceled".*\n[^\n]+LLM call .*"outcome":"ok".*\n\z/');
        $provider = $this->createProvider();
        $messages = [new Message(Message::ROLE_USER, 'Hello')];
        $provider->startGenerate($messages, new ChatGenerateOptions());
        try {
            $provider->startGenerate($messages, new ChatGenerateOptions());
            self::fail('A second request started while the client was busy');
        } catch (LLMClientBusyException) {
            self::assertTrue($provider->isBusy());
        }

        $provider->reset();
        self::assertSame('', stream_get_contents($this->transport->peer));
        self::assertTrue(feof($this->transport->peer));
        self::assertFalse($provider->isBusy());
        self::assertFalse($provider->hasResult());

        $this->startRequest($provider);
        $this->sendResponse($provider, self::REPLY);
        self::assertTrue($provider->hasResult());
        $provider->reset();
        self::assertFalse($provider->hasResult());
        $this->expectException(LLMResultUnavailableException::class);
        $provider->consumeResult();
    }

    /** Closes the peer even if an assertion fails before the response is sent. */
    protected function tearDown(): void
    {
        $this->transport?->closePeer();
    }

    /**
     * @param string $baseUrl Configured base URL
     * @param ?string $defaultModel Profile model
     * @return AsyncClaudeMessagesChatProvider Client with captured socket operations
     */
    private function createProvider(string $baseUrl = self::BASE_URL, ?string $defaultModel = self::MODEL): AsyncClaudeMessagesChatProvider
    {
        $provider = new AsyncClaudeMessagesChatProvider($baseUrl, self::API_KEY, $defaultModel);
        $property = new ReflectionProperty(AsyncClaudeMessagesChatProvider::class, 'httpClient');
        $configuredTransport = $property->getValue($provider);
        $this->transport = new CapturedClaudeHttpClient(
            new ReflectionProperty(AsyncHttpClient::class, 'host')->getValue($configuredTransport),
            new ReflectionProperty(AsyncHttpClient::class, 'port')->getValue($configuredTransport),
            new ReflectionProperty(AsyncHttpClient::class, 'defaultPath')->getValue($configuredTransport),
            new ReflectionProperty(AsyncHttpClient::class, 'useTls')->getValue($configuredTransport),
        );
        $property->setValue($provider, $this->transport);

        return $provider;
    }

    /** @param AsyncClaudeMessagesChatProvider $provider Client advancing through connect, handshake and send */
    private function advanceToReceive(AsyncClaudeMessagesChatProvider $provider): void
    {
        $provider->tick(CapturedClaudeHttpClient::START_MS);
        $provider->tick(CapturedClaudeHttpClient::START_MS);
        $provider->tick(CapturedClaudeHttpClient::START_MS);
    }

    /**
     * @param AsyncClaudeMessagesChatProvider $provider Client writing the request
     * @return array{string, array<string, mixed>} Request head and decoded body
     */
    private function captureRequest(AsyncClaudeMessagesChatProvider $provider): array
    {
        $this->advanceToReceive($provider);
        $request = stream_get_contents($this->transport->peer);
        self::assertIsString($request);
        self::assertStringContainsString(HttpConstants::HTTP_DELIMITER, $request);
        [$head, $body] = explode(HttpConstants::HTTP_DELIMITER, $request, 2);

        return [$head, json_decode($body, true, flags: JSON_THROW_ON_ERROR)];
    }

    /** @param AsyncClaudeMessagesChatProvider $provider Client ready for a scripted response */
    private function startRequest(AsyncClaudeMessagesChatProvider $provider): void
    {
        $provider->startGenerate([new Message(Message::ROLE_USER, 'Hello')], new ChatGenerateOptions());
        $this->advanceToReceive($provider);
    }

    /**
     * @param AsyncClaudeMessagesChatProvider $provider Client receiving the response
     * @param string $body Response body
     * @param int $status HTTP status code
     */
    private function sendResponse(AsyncClaudeMessagesChatProvider $provider, string $body, int $status = HttpConstants::HTTP_OK): void
    {
        $response = HttpConstants::HTTP_VERSION . ' ' . $status . ' ' . HttpConstants::HTTP_STATUS_TEXTS[$status]
            . HttpConstants::HTTP_LINE_SEPARATOR . HttpConstants::HEADER_CONTENT_LENGTH . ': ' . strlen($body)
            . HttpConstants::HTTP_DELIMITER . $body;
        self::assertSame(strlen($response), fwrite($this->transport->peer, $response));
        $provider->tick(CapturedClaudeHttpClient::START_MS);
    }
}

/** Exercises AsyncHttpClient with a socket pair and a scripted TLS handshake. */
final class CapturedClaudeHttpClient extends AsyncHttpClient
{
    public const float START_MS = 10000.0;

    /** @var resource|null Peer end of the socket pair */
    public $peer = null;

    public bool $connectionSucceeds = true;

    public bool $handshakeSucceeds = true;

    public ?string $tlsPeerName = null;

    /** @param float $currentTimeMs Provider's time, replaced with a fixed test clock */
    public function startNewRequest(float $currentTimeMs): void
    {
        parent::startNewRequest(self::START_MS);
    }

    /** Closes the current peer, if any. */
    public function closePeer(): void
    {
        if (is_resource($this->peer)) {
            fclose($this->peer);
        }
        $this->peer = null;
    }

    /** @return resource|false Client end of the socket pair, or a scripted connection failure */
    protected function establishSocket()
    {
        $this->closePeer();
        if (!$this->connectionSucceeds) {
            return false;
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);
        $this->peer = $pair[1];

        return $pair[0];
    }

    /**
     * @param ?string $warning TLS warning output
     * @return bool Scripted handshake result
     */
    protected function enableCrypto(?string &$warning): int|bool
    {
        $this->tlsPeerName = $this->streamContextOptions()['ssl']['peer_name'];

        return $this->handshakeSucceeds;
    }
}
