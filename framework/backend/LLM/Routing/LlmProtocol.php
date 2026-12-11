<?php

declare(strict_types=1);

namespace Hilos\LLM\Routing;

use Hilos\LLM\ClientFactory;

/**
 * The wire protocol an LLM provider speaks.
 *
 * A property of the provider, not of the profile: {@see LlmProvider::protocol()} names it, and
 * {@see ClientFactory} builds the chat client by it, so two providers that speak the same protocol
 * share one client.
 */
enum LlmProtocol: string
{
    /** Ollama's own chat API, spoken by the local provider. */
    case OLLAMA = 'ollama';

    /** OpenAI chat completions, spoken by OpenAI and by any OpenAI-compatible service. */
    case OPENAI_CHAT = 'openai-chat';

    /** Anthropic's Messages API, spoken by Claude. */
    case CLAUDE_MESSAGES = 'claude-messages';
}
