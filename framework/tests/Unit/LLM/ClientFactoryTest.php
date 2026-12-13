<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\LLM;

use Hilos\LLM\ClientFactory;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\External\Chat\AsyncClaudeMessagesChatProvider;
use Hilos\LLM\External\Chat\AsyncOpenAIChatProvider;
use Hilos\LLM\Local\Chat\AsyncOllamaChatProvider;
use Hilos\LLM\Routing\LlmProfile;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\LLM\Routing\LlmRouter;
use PHPUnit\Framework\TestCase;

/**
 * Tests client selection by protocol and API key requirements for manually built profiles.
 *
 * {@see LlmRouter::resolveBase()} validates keys on profiles it assembles. Profiles
 * built by project overrides also need key validation during client construction.
 */
final class ClientFactoryTest extends TestCase
{
    public function testAnExternalProfileWithNoApiKeyIsRefused(): void
    {
        $this->expectOutputString('');
        $this->expectException(LLMConfigurationException::class);
        ClientFactory::createChatClientForProfile($this->profile(LlmProvider::EXTERNAL, null));
    }

    public function testAnExternalProfileWithAnEmptyApiKeyIsRefused(): void
    {
        $this->expectException(LLMConfigurationException::class);
        ClientFactory::createChatClientForProfile($this->profile(LlmProvider::EXTERNAL, ''));
    }

    public function testALocalProfileNeedsNoApiKey(): void
    {
        $client = ClientFactory::createChatClientForProfile($this->profile(LlmProvider::LOCAL, null));

        self::assertInstanceOf(AsyncOllamaChatProvider::class, $client);
    }

    public function testAnOpenAiProfileBuildsTheOpenAiChatClient(): void
    {
        $client = ClientFactory::createChatClientForProfile($this->profile(LlmProvider::OPENAI, 'sk-openai'));

        self::assertInstanceOf(AsyncOpenAIChatProvider::class, $client);
    }

    public function testAClaudeProfileBuildsTheClaudeMessagesChatClient(): void
    {
        $client = ClientFactory::createChatClientForProfile($this->profile(LlmProvider::CLAUDE, 'sk-claude'));

        self::assertInstanceOf(AsyncClaudeMessagesChatProvider::class, $client);
    }

    public function testAClaudeProfileWithNoApiKeyIsRefused(): void
    {
        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage('An API key is required for Claude Messages');

        ClientFactory::createChatClientForProfile($this->profile(LlmProvider::CLAUDE, null));
    }

    public function testAClaudeProfileWithAnEmptyApiKeyIsRefused(): void
    {
        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage('An API key is required for Claude Messages');

        ClientFactory::createChatClientForProfile($this->profile(LlmProvider::CLAUDE, ''));
    }

    /**
     * @param LlmProvider $provider Provider the profile selects
     * @param ?string $apiKey API key the profile carries
     * @return LlmProfile Profile under test
     */
    private function profile(LlmProvider $provider, ?string $apiKey): LlmProfile
    {
        return new LlmProfile('default', $provider, 'https://llm.example.com', 'qwen2.5:3b', $apiKey, 5.0);
    }
}
