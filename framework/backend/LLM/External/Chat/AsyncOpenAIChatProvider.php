<?php

declare(strict_types=1);

namespace Hilos\LLM\External\Chat;

use Hilos\API\AsyncHttpClient;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\LLMConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\TickDrivenIo;
use Hilos\Core\Daemon\TickDrivenIoRegistry;
use Hilos\LLM\Chat\AsyncChatRequest;
use Hilos\LLM\Chat\ChatCallLog;
use Hilos\LLM\Constants\LLMApiConstants;
use Hilos\LLM\Contract\AsyncChatLLMWithCallContextInterface;
use Hilos\LLM\Contract\AsyncChatLLMWithDeadlineInterface;
use Hilos\LLM\Contract\AsyncChatLLMWithUsageInterface;
use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\Exception\LLMClientBusyException;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\Exception\LLMException;
use Hilos\LLM\Exception\LLMPayloadEncodeException;
use Hilos\LLM\Exception\LLMResponseException;
use Hilos\LLM\Routing\LlmProfileCatalogConstants;
use Hilos\LLM\Routing\LlmProvider;

/**
 * AsyncOpenAIChatProvider - Non-blocking external chat provider via OpenAI-compatible API.
 *
 * Uses /v1/chat/completions over AsyncHttpClient with HTTPS.
 * Compatible with OpenAI, OpenRouter, Azure OpenAI, etc.
 */
class AsyncOpenAIChatProvider implements
    AsyncChatLLMWithUsageInterface,
    AsyncChatLLMWithCallContextInterface,
    AsyncChatLLMWithDeadlineInterface,
    TickDrivenIo
{
    use AsyncChatRequest;

    private const string SERVICE_NAME = 'OpenAI-compatible';
    private const string REQUEST_FAILED = 'OpenAI-compatible generation request failed';
    private const string RESULT_UNAVAILABLE = 'No OpenAI-compatible generation result is available';
    /** @var ?string Default model name */
    private ?string $defaultModel;

    /** @var string API key for Bearer auth */
    private string $apiKey;

    /**
     * Creates OpenAI-compatible chat provider.
     *
     * @param string $baseUrl Base URL (e.g. https://api.openai.com)
     * @param string $apiKey API key for Bearer auth
     * @param ?string $defaultModel Default model name
     * @param string $profileKey Resolved journal profile key
     * @param LlmProvider $provider Resolved OpenAI-compatible provider
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        ?string $defaultModel = null,
        string $profileKey = LlmProfileCatalogConstants::DEFAULT_PROFILE,
        LlmProvider $provider = LlmProvider::EXTERNAL,
    ) {
        [$host, $port, $path] = $this->parseUrl($baseUrl);
        $this->httpClient = new AsyncHttpClient($host, $port, $path, useTls: true);
        $this->defaultModel = $defaultModel;
        $this->apiKey = $apiKey;
        $this->callLog = new ChatCallLog($profileKey, $provider, $apiKey);
        TickDrivenIoRegistry::track($this);
    }

    /**
     * Parses base URL into host, port and path.
     *
     * @param string $url Base URL of API (e.g. https://api.openai.com)
     * @return array{0: string, 1: int, 2: string} [host, port, path]
     */
    private function parseUrl(string $url): array
    {
        $url = rtrim($url, '/');
        $parsed = parse_url($url);
        $host = $parsed['host'] ?? 'api.openai.com';
        $port = $parsed['port'] ?? 443;
        // external-boundary: parse_url reads a configured URL, which usually carries no path at all
        $basePath = ($parsed['path'] ?? '') ?: '/v1';
        $path = rtrim($basePath, '/') . '/chat/completions';

        return [$host, $port, $path];
    }

    /**
     * Starts async generation request.
     *
     * @param list<Message|array{role: string, content: string}> $messages Chat messages
     * @param ChatGenerateOptions $options Generation options (model, temperature, etc.)
     * @param ?ChatCallContext $context Initiator and journal routing for this call only
     * @throws LLMException When request setup or start fails
     */
    public function startGenerate(array $messages, ChatGenerateOptions $options, ?ChatCallContext $context = null): void
    {
        if ($this->httpClient->isBusy()) {
            throw new LLMClientBusyException();
        }

        $model = $options->model ?? $this->defaultModel;
        if ($model === null || $model === '') {
            throw new LLMConfigurationException(LLMApiConstants::LOG_MODEL_REQUIRED_OPENAI);
        }

        $apiMessages = [];
        foreach ($messages as $msg) {
            $apiMessage = Message::toProviderFormat($msg);
            if ($msg instanceof Message && $msg->images !== []) {
                $parts = [[
                    LLMApiConstants::KEY_TYPE => LLMApiConstants::CONTENT_TYPE_TEXT,
                    LLMApiConstants::KEY_TEXT => $msg->content,
                ]];
                foreach ($msg->images as $image) {
                    $parts[] = [
                        LLMApiConstants::KEY_TYPE => LLMApiConstants::CONTENT_TYPE_IMAGE_URL,
                        LLMApiConstants::KEY_IMAGE_URL => [
                            LLMApiConstants::KEY_URL => 'data:' . $image->mimeType . ';base64,' . $image->base64,
                        ],
                    ];
                }
                $apiMessage[LLMApiConstants::KEY_CONTENT] = $parts;
                unset($apiMessage[LLMApiConstants::KEY_IMAGES]);
            }
            $apiMessages[] = $apiMessage;
        }

        $payload = [
            LLMApiConstants::KEY_MODEL => $model,
            LLMApiConstants::KEY_MESSAGES => $apiMessages,
            LLMApiConstants::KEY_STREAM => false,
        ];

        if ($options->temperature !== null) {
            $payload[LLMApiConstants::KEY_TEMPERATURE] = $options->temperature;
        }

        if ($options->maxTokens !== null) {
            $payload[LLMApiConstants::KEY_MAX_TOKENS] = $options->maxTokens;
        }

        if ($options->responseFormat !== null && $options->responseFormat !== []) {
            $payload[LLMApiConstants::KEY_RESPONSE_FORMAT] = $options->responseFormat;
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if (!is_string($body)) {
            throw new LLMPayloadEncodeException(
                LLMApiConstants::LOG_FAILED_ENCODE_PAYLOAD . ': ' . json_last_error_msg(),
            );
        }

        $timeoutMs = (int) ceil($options->timeoutSec * TimeConstants::MS_PER_SECOND);
        $this->httpClient->timeout = (float) max($timeoutMs, LLMConstants::MIN_REQUEST_TIMEOUT_MS);
        $this->httpClient->setRequestOptions(
            HttpConstants::METHOD_POST,
            null,
            $body,
            [
                HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
                'Authorization' => 'Bearer ' . $this->apiKey,
            ],
        );

        $this->startRequest(microtime(true) * TimeConstants::MS_PER_SECOND, $model, $context);
    }

    /** @param string $body Complete OpenAI-compatible response */
    private function processResponse(string $body): void
    {
        $decoded = json_decode($body, true);
        $text = $decoded[LLMApiConstants::KEY_CHOICES][0][LLMApiConstants::KEY_MESSAGE][LLMApiConstants::KEY_CONTENT] ?? null;
        $response = match (true) {
            is_string($text) => trim($text),
            $body === '' => new LLMResponseException('OpenAI-compatible response body is empty'),
            default => new LLMResponseException(LLMApiConstants::LOG_OPENAI_RESPONSE_INVALID . $this->truncateForLog($body)),
        };

        $usage = $decoded[LLMApiConstants::KEY_USAGE] ?? null;
        $this->completeResponse(
            $response,
            $usage[LLMApiConstants::KEY_PROMPT_TOKENS] ?? null,
            $usage[LLMApiConstants::KEY_COMPLETION_TOKENS] ?? null,
        );
    }

    /**
     * Truncates text for log output.
     *
     * @param string $text Text to truncate
     * @param int $limit Max length before truncation
     * @return string Original or truncated text with suffix
     */
    private function truncateForLog(string $text, int $limit = LLMApiConstants::TRUNCATE_LIMIT_DEFAULT): string
    {
        if ($limit <= 0 || strlen($text) <= $limit) {
            return $text;
        }

        return substr($text, 0, $limit) . LLMApiConstants::TRUNCATE_SUFFIX;
    }
}
