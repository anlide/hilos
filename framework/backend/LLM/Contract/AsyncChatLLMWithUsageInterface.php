<?php

declare(strict_types=1);

namespace Hilos\LLM\Contract;

use Hilos\LLM\DTO\ChatGenerateResult;
use Hilos\LLM\Exception\LLMException;

/**
 * Async chat provider that can report token usage alongside generated text.
 */
interface AsyncChatLLMWithUsageInterface extends AsyncChatLLMInterface
{
    /**
     * Consume the ready response from the buffer shared with consumeResult().
     *
     * @return ChatGenerateResult Generated text and available token counts
     * @throws LLMException When no result is available or the provider response is invalid
     */
    public function consumeResultWithUsage(): ChatGenerateResult;
}
