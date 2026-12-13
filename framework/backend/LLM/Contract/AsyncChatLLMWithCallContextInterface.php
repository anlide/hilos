<?php

declare(strict_types=1);

namespace Hilos\LLM\Contract;

use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\Exception\LLMException;

/** An async chat client that accepts journal context for one generation. */
interface AsyncChatLLMWithCallContextInterface extends AsyncChatLLMInterface
{
    /**
     * @param list<Message|array{role: string, content: string}> $messages Chat messages
     * @param ChatGenerateOptions $options Generation options
     * @param ?ChatCallContext $context Initiator and journal routing for this call only
     * @throws LLMException When generation cannot be started
     */
    public function startGenerate(array $messages, ChatGenerateOptions $options, ?ChatCallContext $context = null): void;
}
