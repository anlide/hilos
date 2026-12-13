<?php

declare(strict_types=1);

namespace Hilos\LLM\Chat;

use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\Utils\Logger;
use SensitiveParameter;

/** @internal Journal metadata for the active attempt of one chat client. */
final class ChatCallLog
{
    private const int MAX_LABEL_BYTES = 256;
    private const string REDACTED = '[redacted]';

    private ?string $model = null;
    private ?ChatCallContext $context = null;

    /**
     * @param string $profile Resolved profile key
     * @param LlmProvider $provider Resolved provider
     * @param ?string $apiKey Already configured key, used only for redaction
     */
    public function __construct(
        private readonly string $profile,
        private readonly LlmProvider $provider,
        #[SensitiveParameter] private readonly ?string $apiKey = null,
    ) {
    }

    /**
     * @param string $model Effective request model
     * @param ?ChatCallContext $context Caller-supplied journal context
     */
    public function open(string $model, ?ChatCallContext $context): void
    {
        $this->model = $model;
        $this->context = $context;
    }

    /**
     * Take the active attempt before writing so subsequent calls cannot write it twice.
     *
     * @param ChatCallOutcome $outcome Terminal outcome of the attempt
     * @param ?int $inputTokens Known input count
     * @param ?int $outputTokens Known output count
     */
    public function finish(ChatCallOutcome $outcome, ?int $inputTokens = null, ?int $outputTokens = null): void
    {
        if ($this->model === null) {
            return;
        }

        $model = $this->model;
        $context = $this->context;
        $this->model = null;
        $this->context = null;

        $json = json_encode([
            'profile' => $this->safeLabel($this->profile),
            'provider' => $this->provider->value,
            'model' => $this->safeLabel($model),
            'initiator' => $this->safeLabel($context?->initiator ?? ChatCallContext::APP_INITIATOR),
            'outcome' => $outcome->value,
            'inputTokens' => $inputTokens,
            'outputTokens' => $outputTokens,
        ], JSON_INVALID_UTF8_SUBSTITUTE);

        if (is_string($json)) {
            $agentId = $context?->agentId;
            Logger::logLlmCall($json, $agentId === null ? null : $this->safeLabel($agentId), $context?->writeCliLine);
        }
    }

    private function safeLabel(string $value): string
    {
        if ($this->apiKey !== null && $this->apiKey !== '') {
            $value = str_replace($this->apiKey, self::REDACTED, $value);
        }

        return mb_strcut($value, 0, self::MAX_LABEL_BYTES, 'UTF-8');
    }
}
