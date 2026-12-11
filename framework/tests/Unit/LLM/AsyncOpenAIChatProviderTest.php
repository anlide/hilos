<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\LLM;

use Hilos\API\AsyncHttpClient;
use Hilos\API\DTO\AsyncHttpResponse;
use Hilos\Constants\HttpConstants;
use Hilos\LLM\Constants\LLMApiConstants;
use Hilos\LLM\Contract\AsyncChatLLMWithUsageInterface;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\DTO\MessageImage;
use Hilos\LLM\Exception\LLMResponseException;
use Hilos\LLM\Exception\LLMResultUnavailableException;
use Hilos\LLM\External\Chat\AsyncOpenAIChatProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class AsyncOpenAIChatProviderTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>, ?int, ?int}> Usage fields and expected counts */
    public static function usageCases(): array
    {
        return [
            'both counts' => [['usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4]], 12, 4],
            'zero input only' => [['usage' => ['prompt_tokens' => 0]], 0, null],
            'zero output only' => [['usage' => ['completion_tokens' => 0]], null, 0],
            'missing usage' => [[], null, null],
            'null usage' => [['usage' => null], null, null],
            'string usage' => [['usage' => 'unknown'], null, null],
            'list usage' => [['usage' => [12, 4]], null, null],
            'null input' => [['usage' => ['prompt_tokens' => null, 'completion_tokens' => 4]], null, 4],
            'string input' => [['usage' => ['prompt_tokens' => '12', 'completion_tokens' => 4]], null, 4],
            'fractional output' => [['usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4.5]], 12, null],
            'float output' => [['usage' => ['prompt_tokens' => 12, 'completion_tokens' => 4.0]], 12, null],
            'boolean input' => [['usage' => ['prompt_tokens' => true, 'completion_tokens' => 4]], null, 4],
            'negative output' => [['usage' => ['prompt_tokens' => 12, 'completion_tokens' => -1]], 12, null],
            'total only' => [['usage' => ['total_tokens' => 16]], null, null],
        ];
    }

    /** @return array<string, array{?string, class-string, string}> Response body and expected refusal */
    public static function refusedResultCases(): array
    {
        return [
            'no response' => [
                null,
                LLMResultUnavailableException::class,
                'No OpenAI-compatible generation result is available',
            ],
            'empty body' => ['', LLMResponseException::class, 'OpenAI-compatible response body is empty'],
            'incomplete JSON' => ['{', LLMResponseException::class, LLMApiConstants::LOG_OPENAI_RESPONSE_INVALID],
            'message without text' => [
                '{"choices":[{"message":{}}],"usage":{"prompt_tokens":12}}',
                LLMResponseException::class,
                LLMApiConstants::LOG_OPENAI_RESPONSE_INVALID,
            ],
            'nonstring text' => [
                '{"choices":[{"message":{"content":42}}]}',
                LLMResponseException::class,
                LLMApiConstants::LOG_OPENAI_RESPONSE_INVALID,
            ],
        ];
    }

    /** A picture becomes an image_url part while text-only turns stay strings. */
    public function testRequestCarriesImageParts(): void
    {
        $provider = new AsyncOpenAIChatProvider('https://127.0.0.1', 'test-key', 'vision');
        $client = new CapturedOpenAIHttpClient('127.0.0.1', 443, '/v1/chat/completions', useTls: true);
        new ReflectionProperty(AsyncOpenAIChatProvider::class, 'httpClient')->setValue($provider, $client);

        try {
            $provider->startGenerate([
                new Message(Message::ROLE_SYSTEM, 'Inspect the picture'),
                new Message(Message::ROLE_USER, 'What is shown?', [new MessageImage('image/jpeg', 'AAEC')]),
            ], new ChatGenerateOptions());

            $decoded = $this->captureJsonBody($provider, $client);
            $this->assertSame('Inspect the picture', $decoded['messages'][0]['content']);
            $this->assertSame([
                ['type' => 'text', 'text' => 'What is shown?'],
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,AAEC']],
            ], $decoded['messages'][1]['content']);
        } finally {
            $provider->reset();
            if (is_resource($client->peer)) {
                fclose($client->peer);
            }
        }
    }

    /** The request body omits temperature when options leave it unset. */
    public function testRequestOmitsTemperatureWhenNull(): void
    {
        $provider = new AsyncOpenAIChatProvider('https://127.0.0.1', 'test-key', 'gpt-4o-mini');
        $client = new CapturedOpenAIHttpClient('127.0.0.1', 443, '/v1/chat/completions', useTls: true);
        new ReflectionProperty(AsyncOpenAIChatProvider::class, 'httpClient')->setValue($provider, $client);

        try {
            $provider->startGenerate([
                new Message(Message::ROLE_USER, 'Hello'),
            ], new ChatGenerateOptions(maxTokens: 100));

            $decoded = $this->captureJsonBody($provider, $client);
            $this->assertArrayNotHasKey('temperature', $decoded);
            $this->assertSame('gpt-4o-mini', $decoded['model']);
            $this->assertFalse($decoded['stream']);
            $this->assertSame(100, $decoded['max_tokens']);
            $this->assertSame([['role' => 'user', 'content' => 'Hello']], $decoded['messages']);
        } finally {
            $provider->reset();
            if (is_resource($client->peer)) {
                fclose($client->peer);
            }
        }
    }

    /** An explicit 0.0 temperature is retained in the request body. */
    public function testRequestCarriesTemperatureWhenExplicitZero(): void
    {
        $provider = new AsyncOpenAIChatProvider('https://127.0.0.1', 'test-key', 'gpt-4o-mini');
        $client = new CapturedOpenAIHttpClient('127.0.0.1', 443, '/v1/chat/completions', useTls: true);
        new ReflectionProperty(AsyncOpenAIChatProvider::class, 'httpClient')->setValue($provider, $client);

        try {
            $provider->startGenerate([
                new Message(Message::ROLE_USER, 'Hello'),
            ], new ChatGenerateOptions(temperature: 0.0, maxTokens: 100));

            $decoded = $this->captureJsonBody($provider, $client);
            $this->assertArrayHasKey('temperature', $decoded);
            $this->assertEquals(0.0, $decoded['temperature']);
            $this->assertSame('gpt-4o-mini', $decoded['model']);
            $this->assertFalse($decoded['stream']);
            $this->assertSame(100, $decoded['max_tokens']);
        } finally {
            $provider->reset();
            if (is_resource($client->peer)) {
                fclose($client->peer);
            }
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
        $provider = new AsyncOpenAIChatProvider('https://127.0.0.1', 'test-key', 'gpt-4o-mini');
        $this->completeResponse($provider, json_encode([
            LLMApiConstants::KEY_CHOICES => [[
                LLMApiConstants::KEY_MESSAGE => [LLMApiConstants::KEY_CONTENT => "  reply\n"],
            ]],
        ] + $usageFields, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        $result = $provider->consumeResultWithUsage();

        $this->assertSame('reply', $result->text);
        $this->assertSame($expectedInputTokens, $result->inputTokens);
        $this->assertSame($expectedOutputTokens, $result->outputTokens);
    }

    /** Both readers consume the same buffer, and each response supplies its own counts. */
    public function testTextAndUsageReadersShareOneResponse(): void
    {
        $provider = new AsyncOpenAIChatProvider('https://127.0.0.1', 'test-key', 'gpt-4o-mini');
        $this->assertInstanceOf(AsyncChatLLMWithUsageInterface::class, $provider);
        $withUsage = '{"choices":[{"message":{"content":"  reply  "}}],"usage":{"prompt_tokens":12,"completion_tokens":4}}';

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

        $this->completeResponse($provider, '{"choices":[{"message":{"content":"next reply"}}]}');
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

    /**
     * @param ?string $body Completed response body, or null when no response is ready
     * @param class-string $exceptionClass Expected exception class
     * @param string $message Expected exception message prefix
     */
    #[DataProvider('refusedResultCases')]
    public function testRetainsResultRefusals(?string $body, string $exceptionClass, string $message): void
    {
        $provider = new AsyncOpenAIChatProvider('https://127.0.0.1', 'test-key', 'gpt-4o-mini');
        if ($body !== null) {
            $this->completeResponse($provider, $body);
        }

        $this->expectException($exceptionClass);
        $this->expectExceptionMessage($message);
        $provider->consumeResultWithUsage();
    }

    /**
     * @param AsyncOpenAIChatProvider $provider Provider receiving the response
     * @param string $body Completed HTTP response body
     */
    private function completeResponse(AsyncOpenAIChatProvider $provider, string $body): void
    {
        $client = new ReflectionProperty(AsyncOpenAIChatProvider::class, 'httpClient')->getValue($provider);
        new ReflectionProperty(AsyncHttpClient::class, 'lastResponse')->setValue(
            $client,
            new AsyncHttpResponse(HttpConstants::HTTP_OK, '', $body),
        );
        new ReflectionProperty(AsyncHttpClient::class, 'hasNewResult')->setValue($client, true);
    }

    /**
     * Ticks the provider until the full request has been written into the captured client.
     *
     * @param AsyncOpenAIChatProvider $provider Provider writing the request
     * @param CapturedOpenAIHttpClient $client Captured HTTP client
     * @return array<string, mixed> Decoded JSON body of the request
     */
    private function captureJsonBody(AsyncOpenAIChatProvider $provider, CapturedOpenAIHttpClient $client): array
    {
        $request = '';
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            $provider->tick(microtime(true) * 1000);
            $chunk = fread($client->peer, 8192);
            if (is_string($chunk)) {
                $request .= $chunk;
            }
            if (str_contains($request, HttpConstants::HTTP_DELIMITER)) {
                [$head, $body] = explode(HttpConstants::HTTP_DELIMITER, $request, 2);
                preg_match('/Content-Length:\s*(\d+)/i', $head, $lengthMatch);
                if (strlen($body) >= (int)($lengthMatch[1] ?? 0)) {
                    break;
                }
            }
            usleep(1000);
        }

        $this->assertStringContainsString(HttpConstants::HTTP_DELIMITER, $request);
        $body = explode(HttpConstants::HTTP_DELIMITER, $request, 2)[1];

        return (array) json_decode($body, true);
    }
}

/** Socket-pair peer records the raw TLS-bound request after a scripted handshake. */
final class CapturedOpenAIHttpClient extends AsyncHttpClient
{
    /** @var resource Peer end of the socket pair */
    public $peer;

    /** @return resource Client end of the socket pair */
    protected function establishSocket()
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);
        $this->peer = $pair[1];

        return $pair[0];
    }

    /** @return bool The scripted handshake has completed */
    protected function enableCrypto(?string &$warning): int|bool
    {
        return true;
    }
}
