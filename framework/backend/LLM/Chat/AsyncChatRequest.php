<?php

declare(strict_types=1);

namespace Hilos\LLM\Chat;

use Hilos\API\AsyncHttpClient;
use Hilos\API\Exception\AsyncHttpException;
use Hilos\API\Exception\AsyncHttpMalformedResponseException;
use Hilos\API\Exception\AsyncHttpResultUnavailableException;
use Hilos\API\Exception\AsyncHttpStatusException;
use Hilos\API\Exception\AsyncHttpTimeoutException;
use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\DTO\ChatGenerateResult;
use Hilos\LLM\Exception\LLMRequestException;
use Hilos\LLM\Exception\LLMResponseException;
use Hilos\LLM\Exception\LLMResultUnavailableException;
use Hilos\Socket\SocketException;

/** @internal HTTP attempt lifecycle and shared result buffer for the chat protocols. */
trait AsyncChatRequest
{
    private AsyncHttpClient $httpClient;

    private readonly ChatCallLog $callLog;

    private ChatGenerateResult|LLMResponseException|null $result = null;

    /**
     * @param float $currentTimeMs Current time in milliseconds
     * @throws LLMRequestException When the active request fails
     */
    public function tick(float $currentTimeMs): void
    {
        try {
            $this->httpClient->tick($currentTimeMs);
            $this->collectResponse();
        } catch (AsyncHttpException|SocketException $e) {
            $this->finishHttpFailure($e);
            throw new LLMRequestException(self::REQUEST_FAILED, $e);
        }
    }

    /** @return bool Whether a response is ready to consume */
    public function hasResult(): bool
    {
        return $this->result !== null || $this->httpClient->hasResult();
    }

    /**
     * @return string Text from the consumed response
     * @throws LLMResultUnavailableException When no response is ready
     * @throws LLMResponseException When the response is unusable
     */
    public function consumeResult(): string
    {
        return $this->consumeResultWithUsage()->text;
    }

    /**
     * Drains the same buffer as consumeResult(), including any response error.
     *
     * @return ChatGenerateResult Generated text and available token counts
     * @throws LLMResultUnavailableException When no response is ready
     * @throws LLMResponseException When the response is unusable
     */
    public function consumeResultWithUsage(): ChatGenerateResult
    {
        try {
            $this->collectResponse();
            $result = $this->result ?? throw new AsyncHttpResultUnavailableException();
        } catch (AsyncHttpResultUnavailableException $e) {
            throw new LLMResultUnavailableException(self::RESULT_UNAVAILABLE, previous: $e);
        }

        $this->result = null;
        if ($result instanceof LLMResponseException) {
            throw $result;
        }

        return $result;
    }

    /** @return bool Whether an HTTP request is in progress */
    public function isBusy(): bool
    {
        return $this->httpClient->isBusy();
    }

    /** @return bool Whether the worker still owes ticks to an active request or unread result */
    public function isInFlight(): bool
    {
        return $this->isBusy() || $this->hasResult();
    }

    /** Cancels an active attempt and discards any unread result. */
    public function reset(): void
    {
        $this->clearAttempt(ChatCallOutcome::CANCELED);
    }

    /** Ends an active attempt at the caller's deadline and discards any unread result. */
    public function timeout(): void
    {
        $this->clearAttempt(ChatCallOutcome::TIMEOUT);
    }

    /** @param ChatCallOutcome $outcome Terminal outcome of any pending attempt */
    private function clearAttempt(ChatCallOutcome $outcome): void
    {
        $this->httpClient->reset();
        $this->result = null;
        $this->callLog->finish($outcome);
    }

    /**
     * @param float $currentTimeMs Current time in milliseconds
     * @param string $model Effective request model
     * @param ?ChatCallContext $context Caller-supplied context for this attempt
     * @throws LLMRequestException When the HTTP request cannot start
     */
    private function startRequest(float $currentTimeMs, string $model, ?ChatCallContext $context): void
    {
        $this->result = null;
        $this->callLog->open($model, $context);
        try {
            $this->httpClient->startNewRequest($currentTimeMs);
        } catch (AsyncHttpException|SocketException $e) {
            $this->finishHttpFailure($e);
            throw new LLMRequestException('Failed to start ' . self::SERVICE_NAME . ' generation request', $e);
        }
    }

    /** @throws AsyncHttpResultUnavailableException When the HTTP result cannot be taken */
    private function collectResponse(): void
    {
        if ($this->httpClient->hasResult()) {
            $this->processResponse($this->httpClient->consumeResult()->body);
        }
    }

    /**
     * @param string|LLMResponseException $text Parsed text or the response error owed to the consumer
     * @param mixed $input Provider's reported input count
     * @param mixed $output Provider's reported output count
     */
    private function completeResponse(string|LLMResponseException $text, mixed $input, mixed $output): void
    {
        $inputTokens = is_int($input) && $input >= 0 ? $input : null;
        $outputTokens = is_int($output) && $output >= 0 ? $output : null;
        $this->result = is_string($text) ? new ChatGenerateResult($text, $inputTokens, $outputTokens) : $text;
        $this->callLog->finish(
            is_string($text) ? ChatCallOutcome::OK : ChatCallOutcome::INVALID_RESPONSE,
            $inputTokens,
            $outputTokens,
        );
    }

    private function finishHttpFailure(AsyncHttpException|SocketException $failure): void
    {
        $this->callLog->finish(match (true) {
            $failure instanceof AsyncHttpTimeoutException => ChatCallOutcome::TIMEOUT,
            $failure instanceof AsyncHttpStatusException => ChatCallOutcome::HTTP_ERROR,
            $failure instanceof AsyncHttpMalformedResponseException => ChatCallOutcome::INVALID_RESPONSE,
            default => ChatCallOutcome::TRANSPORT_ERROR,
        });
    }

    /** @param string $body Complete HTTP response to interpret and retain */
    abstract private function processResponse(string $body): void;
}
