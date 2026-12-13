<?php

declare(strict_types=1);

namespace Hilos\LLM;

use Hilos\LLM\Contract\AsyncChatLLMInterface;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\External\Chat\AsyncClaudeMessagesChatProvider;
use Hilos\LLM\External\Chat\AsyncOpenAIChatProvider;
use Hilos\LLM\Local\Chat\AsyncOllamaChatProvider;
use Hilos\LLM\Routing\LlmProfile;
use Hilos\LLM\Routing\LlmProtocol;
use Hilos\LLM\Routing\LlmRouter;

/**
 * Builds an async chat client from a resolved LLM profile.
 *
 * The low-level provider constructor beneath the routing policy: the
 * {@see LlmRouter} resolves a profile and calls this to get a
 * ready client. The client is chosen by the protocol of the profile's explicit
 * provider, so every provider that speaks one protocol shares its client.
 */
class ClientFactory
{
    /**
     * Create an async chat client from a resolved LLM profile.
     *
     * @param LlmProfile $profile Resolved LLM profile
     * @return AsyncChatLLMInterface AsyncOllamaChatProvider, AsyncOpenAIChatProvider, or AsyncClaudeMessagesChatProvider
     * @throws LLMConfigurationException When a remote profile has no API key or the Claude base URL is invalid
     */
    public static function createChatClientForProfile(LlmProfile $profile): AsyncChatLLMInterface
    {
        return match ($profile->provider->protocol()) {
            LlmProtocol::OLLAMA => new AsyncOllamaChatProvider($profile->url, $profile->model, $profile->key),
            LlmProtocol::OPENAI_CHAT => self::openAiChatClient($profile),
            LlmProtocol::CLAUDE_MESSAGES => new AsyncClaudeMessagesChatProvider($profile->url, $profile->apiKey, $profile->model, $profile->key),
        };
    }

    /**
     * Builds the OpenAI chat client, refusing a profile without an API key.
     *
     * @param LlmProfile $profile Resolved profile whose provider speaks openai-chat
     * @return AsyncOpenAIChatProvider Client signed with the profile's API key
     * @throws LLMConfigurationException When the profile carries no API key
     */
    private static function openAiChatClient(LlmProfile $profile): AsyncOpenAIChatProvider
    {
        $apiKey = $profile->apiKey;
        if ($apiKey === null || $apiKey === '') {
            // The same invariant LlmRouter::resolveBase() holds; a profile assembled anywhere else
            // must not slip past it and reach the provider as an `Authorization: Bearer ` header.
            throw new LLMConfigurationException(
                "LLM profile '{$profile->key}' selects provider '{$profile->provider->value}' but has no API key",
            );
        }

        return new AsyncOpenAIChatProvider($profile->url, $apiKey, $profile->model, $profile->key, $profile->provider);
    }
}
