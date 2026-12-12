<?php

declare(strict_types=1);

namespace Hilos\LLM\External\Chat;

use Hilos\API\AsyncHttpClient;
use Hilos\API\Exception\AsyncHttpException;
use Hilos\API\Exception\AsyncHttpResultUnavailableException;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\LLMConstants;
use Hilos\Constants\TimeConstants;
use Hilos\LLM\Constants\LLMApiConstants;
use Hilos\LLM\Contract\AsyncChatLLMWithUsageInterface;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\ChatGenerateResult;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\Exception\LLMClientBusyException;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\Exception\LLMMessageContentMissingException;
use Hilos\LLM\Exception\LLMPayloadEncodeException;
use Hilos\LLM\Exception\LLMRequestException;
use Hilos\LLM\Exception\LLMResponseException;
use Hilos\LLM\Exception\LLMResultUnavailableException;
use Hilos\Socket\SocketException;
use stdClass;

/** Non-blocking Claude Messages client over HTTPS. */
final class AsyncClaudeMessagesChatProvider implements AsyncChatLLMWithUsageInterface
{
    private const string VERSION_PATH = '/v1';
    private const string MESSAGES_PATH = '/messages';
    private const string HEADER_API_KEY = 'x-api-key';
    private const string HEADER_VERSION = 'anthropic-version';
    private const string API_VERSION = '2026-10-21';
    private const int DEFAULT_HTTPS_PORT = 443;
    private const int DEFAULT_MAX_TOKENS = 1024;

    private const string KEY_SYSTEM = 'system';
    private const string KEY_SOURCE = 'source';
    private const string KEY_MEDIA_TYPE = 'media_type';
    private const string KEY_DATA = 'data';
    private const string KEY_STOP_REASON = 'stop_reason';
    private const string KEY_INPUT_TOKENS = 'input_tokens';
    private const string KEY_OUTPUT_TOKENS = 'output_tokens';

    private const string CONTENT_TYPE_IMAGE = 'image';
    private const string SOURCE_TYPE_BASE64 = 'base64';
    private const string RESPONSE_TYPE_MESSAGE = 'message';
    private const string STOP_END_TURN = 'end_turn';
    private const string STOP_SEQUENCE = 'stop_sequence';
    private const string STOP_REFUSAL = 'refusal';

    private AsyncHttpClient $httpClient;

    private readonly string $apiKey;

    private readonly string $authority;

    /**
     * @param string $baseUrl HTTPS API base URL with an optional path prefix
     * @param ?string $apiKey Claude API key
     * @param ?string $defaultModel Model used when a request does not select one
     * @throws LLMConfigurationException When the API key is missing or the base URL is invalid
     */
    public function __construct(string $baseUrl, ?string $apiKey, private readonly ?string $defaultModel = null)
    {
        if ($apiKey === null || $apiKey === '') {
            throw new LLMConfigurationException('An API key is required for Claude Messages');
        }

        $url = parse_url($baseUrl);
        if (!isset($url['host'], $url['scheme']) || strtolower($url['scheme']) !== 'https') {
            throw new LLMConfigurationException('Claude Messages requires an HTTPS base URL');
        }

        $basePath = rtrim($url['path'] ?? '/', '/');
        if (!str_ends_with($basePath, self::VERSION_PATH)) {
            $basePath .= self::VERSION_PATH;
        }

        $port = $url['port'] ?? self::DEFAULT_HTTPS_PORT;
        $this->authority = $port === self::DEFAULT_HTTPS_PORT ? $url['host'] : "{$url['host']}:{$port}";
        $this->apiKey = $apiKey;
        $this->httpClient = new AsyncHttpClient($url['host'], $port, $basePath . self::MESSAGES_PATH, useTls: true);
    }

    /**
     * Starts one non-streaming Messages request.
     *
     * @param list<Message|array{role: string, content: string}> $messages Chat messages
     * @param ChatGenerateOptions $options Model, timeout and output token limit
     * @throws LLMClientBusyException When generation is already in progress
     * @throws LLMConfigurationException When the effective model or token limit is invalid
     * @throws LLMMessageContentMissingException When an array message carries no content
     * @throws LLMPayloadEncodeException When the request cannot be encoded as JSON
     * @throws LLMRequestException When the HTTP request cannot start
     */
    public function startGenerate(array $messages, ChatGenerateOptions $options): void
    {
        if ($this->httpClient->isBusy()) {
            throw new LLMClientBusyException();
        }

        $model = $options->model ?? $this->defaultModel;
        if ($model === null || $model === '') {
            throw new LLMConfigurationException('A model is required for Claude Messages');
        }

        $maxTokens = $options->maxTokens ?? self::DEFAULT_MAX_TOKENS;
        if ($maxTokens <= 0) {
            throw new LLMConfigurationException('The Claude Messages token limit must be positive');
        }

        $payload = [
            LLMApiConstants::KEY_MODEL => $model,
            LLMApiConstants::KEY_MAX_TOKENS => $maxTokens,
            LLMApiConstants::KEY_STREAM => false,
            LLMApiConstants::KEY_MESSAGES => [],
        ];
        foreach ($messages as $message) {
            $apiMessage = Message::toProviderFormat($message);
            $role = $apiMessage[LLMApiConstants::KEY_ROLE];
            $content = $apiMessage[LLMApiConstants::KEY_CONTENT];
            if ($role === Message::ROLE_SYSTEM) {
                $payload[self::KEY_SYSTEM][] = $this->textPart($content);
                continue;
            }

            if ($message instanceof Message && $message->images !== []) {
                $content = [$this->textPart($content)];
                foreach ($message->images as $image) {
                    $content[] = [
                        LLMApiConstants::KEY_TYPE => self::CONTENT_TYPE_IMAGE,
                        self::KEY_SOURCE => [
                            LLMApiConstants::KEY_TYPE => self::SOURCE_TYPE_BASE64,
                            self::KEY_MEDIA_TYPE => $image->mimeType,
                            self::KEY_DATA => $image->base64,
                        ],
                    ];
                }
            }

            $payload[LLMApiConstants::KEY_MESSAGES][] = [
                LLMApiConstants::KEY_ROLE => $role,
                LLMApiConstants::KEY_CONTENT => $content,
            ];
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            throw new LLMPayloadEncodeException(LLMApiConstants::LOG_FAILED_ENCODE_PAYLOAD . ': ' . json_last_error_msg());
        }

        $timeoutMs = $options->timeoutSec * TimeConstants::MS_PER_SECOND;
        $this->httpClient->timeout = is_finite($timeoutMs) && $timeoutMs > 0.0
            ? $timeoutMs
            : (float) LLMConstants::MIN_REQUEST_TIMEOUT_MS;
        $this->httpClient->setRequestOptions(
            HttpConstants::METHOD_POST,
            null,
            $body,
            [
                HttpConstants::HEADER_HOST => $this->authority,
                HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
                self::HEADER_API_KEY => $this->apiKey,
                self::HEADER_VERSION => self::API_VERSION,
            ],
        );

        try {
            $this->httpClient->startNewRequest(microtime(true) * TimeConstants::MS_PER_SECOND);
        } catch (AsyncHttpException|SocketException $e) {
            throw new LLMRequestException('Failed to start Claude Messages request', $e);
        }
    }

    /**
     * @param float $currentTimeMs Current time in milliseconds
     * @throws LLMRequestException When the active HTTP request fails
     */
    public function tick(float $currentTimeMs): void
    {
        try {
            $this->httpClient->tick($currentTimeMs);
        } catch (AsyncHttpException|SocketException $e) {
            throw new LLMRequestException('Claude Messages request failed', $e);
        }
    }

    /** @return bool Whether a response is ready to consume */
    public function hasResult(): bool
    {
        return $this->httpClient->hasResult();
    }

    /**
     * @return string Text from the consumed response
     * @throws LLMResultUnavailableException When no response is ready
     * @throws LLMResponseException When the response cannot supply completed text
     */
    public function consumeResult(): string
    {
        return $this->consumeResultWithUsage()->text;
    }

    /**
     * Consumes the same response buffer as consumeResult().
     *
     * @return ChatGenerateResult Completed text and independently reported counts
     * @throws LLMResultUnavailableException When no response is ready
     * @throws LLMResponseException When the response cannot supply completed text
     */
    public function consumeResultWithUsage(): ChatGenerateResult
    {
        try {
            $body = $this->httpClient->consumeResult()->body;
        } catch (AsyncHttpResultUnavailableException $e) {
            throw new LLMResultUnavailableException('No Claude Messages result is available', previous: $e);
        }

        $response = json_decode($body);
        if (!$response instanceof stdClass || ($response->{LLMApiConstants::KEY_TYPE} ?? null) !== self::RESPONSE_TYPE_MESSAGE) {
            throw new LLMResponseException('Claude Messages response is not a readable message');
        }

        $stopReason = $response->{self::KEY_STOP_REASON} ?? null;
        if ($stopReason === self::STOP_REFUSAL) {
            throw new LLMResponseException('Claude Messages refused generation');
        }
        if ($stopReason !== self::STOP_END_TURN && $stopReason !== self::STOP_SEQUENCE) {
            throw new LLMResponseException('Claude Messages generation did not complete');
        }

        $content = $response->{LLMApiConstants::KEY_CONTENT} ?? null;
        if (!is_array($content)) {
            throw new LLMResponseException('Claude Messages response has invalid content');
        }

        $text = '';
        foreach ($content as $part) {
            $partType = $part->{LLMApiConstants::KEY_TYPE} ?? null;
            if (!$part instanceof stdClass || !is_string($partType) || $partType === '') {
                throw new LLMResponseException('Claude Messages response has an invalid content block');
            }
            if ($partType !== LLMApiConstants::CONTENT_TYPE_TEXT) {
                continue;
            }
            $partText = $part->{LLMApiConstants::KEY_TEXT} ?? null;
            if (!is_string($partText)) {
                throw new LLMResponseException('Claude Messages response has an invalid text block');
            }
            $text .= $partText;
        }
        $text = trim($text);
        if ($text === '') {
            throw new LLMResponseException('Claude Messages response has no text');
        }

        $usage = $response->{LLMApiConstants::KEY_USAGE} ?? null;
        $inputTokens = $this->readTokenCount($usage, self::KEY_INPUT_TOKENS);
        $outputTokens = $this->readTokenCount($usage, self::KEY_OUTPUT_TOKENS);

        return new ChatGenerateResult($text, $inputTokens, $outputTokens);
    }

    /** @return bool Whether an HTTP request is in progress */
    public function isBusy(): bool
    {
        return $this->httpClient->isBusy();
    }

    /** Cancels the active request and discards any unread response. */
    public function reset(): void
    {
        $this->httpClient->reset();
    }

    /**
     * @param string $text System instruction or the text accompanying images
     * @return array{type: string, text: string} Claude text block
     */
    private function textPart(string $text): array
    {
        return [
            LLMApiConstants::KEY_TYPE => LLMApiConstants::CONTENT_TYPE_TEXT,
            LLMApiConstants::KEY_TEXT => $text,
        ];
    }

    /**
     * @param mixed $usage Decoded usage value, when present
     * @param string $key Wire key for one token count
     * @return ?int Zero or a positive count when reported as an integer
     */
    private function readTokenCount(mixed $usage, string $key): ?int
    {
        $count = $usage instanceof stdClass ? ($usage->{$key} ?? null) : null;

        return is_int($count) && $count >= 0 ? $count : null;
    }
}
