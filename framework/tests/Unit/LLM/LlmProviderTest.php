<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\LLM;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\LLMConstants;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\Routing\LlmProtocol;
use Hilos\LLM\Routing\LlmProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Unit tests for the closed provider list (HIL-332): each provider's protocol, address and API key variable.
 */
final class LlmProviderTest extends TestCase
{
    private const string STAND_BASE = 'https://emulator.test:18000/llm';

    private const string EXTERNAL_URL = 'https://compatible.test/v1';

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        Hilos::$env = new EnvAccessor();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
    }

    /**
     * @return array<string, array{string, LlmProvider, LlmProtocol, ?EnvConstants}> Value, provider, protocol and key variable
     */
    public static function providers(): array
    {
        return [
            'local' => ['local', LlmProvider::LOCAL, LlmProtocol::OLLAMA, null],
            'external' => ['external', LlmProvider::EXTERNAL, LlmProtocol::OPENAI_CHAT, EnvConstants::LLM_EXTERNAL_API_KEY],
            'openai' => ['openai', LlmProvider::OPENAI, LlmProtocol::OPENAI_CHAT, EnvConstants::LLM_OPENAI_API_KEY],
            'claude' => ['claude', LlmProvider::CLAUDE, LlmProtocol::CLAUDE_MESSAGES, EnvConstants::LLM_CLAUDE_API_KEY],
        ];
    }

    #[DataProvider('providers')]
    public function testEachValueParsesToItsProviderWithItsProtocolAndKeyVariable(
        string $value,
        LlmProvider $provider,
        LlmProtocol $protocol,
        ?EnvConstants $keyEnv,
    ): void {
        self::assertSame($provider, LlmProvider::fromValue($value));
        self::assertSame($protocol, $provider->protocol());
        self::assertSame($keyEnv, $provider->apiKeyEnv());
    }

    public function testAnUnknownValueIsRefusedWithTheListOfKnownOnes(): void
    {
        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage("Unknown LLM provider 'frontier'; expected one of: local, external, openai, claude");

        LlmProvider::fromValue('frontier');
    }

    public function testOpenAiAndClaudeAreOnTheirOwnAddressesWithoutAStandBase(): void
    {
        self::assertSame('https://api.openai.com', LlmProvider::OPENAI->remoteUrl());
        self::assertSame('https://api.anthropic.com', LlmProvider::CLAUDE->remoteUrl());
    }

    public function testAStandBaseMovesOpenAiAndClaudeUnderIt(): void
    {
        putenv('LLM_PROVIDER_ENDPOINT_URL=' . self::STAND_BASE);

        self::assertSame(self::STAND_BASE . '/openai/v1', LlmProvider::OPENAI->remoteUrl());
        self::assertSame(self::STAND_BASE . '/claude', LlmProvider::CLAUDE->remoteUrl());
    }

    public function testATrailingSlashOnTheStandBaseIsForgiven(): void
    {
        putenv('LLM_PROVIDER_ENDPOINT_URL=' . self::STAND_BASE . '/');

        self::assertSame(self::STAND_BASE . '/openai/v1', LlmProvider::OPENAI->remoteUrl());
    }

    public function testExternalIsWhereItsOwnUrlPointsAndTheStandBaseDoesNotMoveIt(): void
    {
        self::assertSame(LLMConstants::DEFAULT_EXTERNAL_URL, LlmProvider::EXTERNAL->remoteUrl());

        putenv('LLM_EXTERNAL_URL=' . self::EXTERNAL_URL);
        putenv('LLM_PROVIDER_ENDPOINT_URL=' . self::STAND_BASE);

        self::assertSame(self::EXTERNAL_URL, LlmProvider::EXTERNAL->remoteUrl());
    }

    public function testARemoteProviderReadsItsOwnKey(): void
    {
        putenv('LLM_EXTERNAL_API_KEY=sk-external');
        putenv('LLM_OPENAI_API_KEY=sk-openai');
        putenv('LLM_CLAUDE_API_KEY=sk-claude');

        self::assertSame('sk-external', LlmProvider::EXTERNAL->requireApiKey('default'));
        self::assertSame('sk-openai', LlmProvider::OPENAI->requireApiKey('default'));
        self::assertSame('sk-claude', LlmProvider::CLAUDE->requireApiKey('default'));
    }

    public function testAnEmptyOwnKeyIsRefusedByItsVariableEvenWhenAnotherProviderHasOne(): void
    {
        putenv('LLM_EXTERNAL_API_KEY=sk-external');
        putenv('LLM_OPENAI_API_KEY=');

        $this->expectException(LLMConfigurationException::class);
        $this->expectExceptionMessage("LLM profile 'default' selects provider 'openai', but LLM_OPENAI_API_KEY is empty");

        LlmProvider::OPENAI->requireApiKey('default');
    }

    public function testProviderKeyStorageIsSkippedInAProjectWithoutModeration(): void
    {
        $appClass = Hilos::appClass();
        $previousDb = Hilos::$db;
        $db = $this->createMock(HilosDbContext::class);
        $db->expects(self::never())->method('__get');
        Hilos::$db = $db;
        $binding = new ReflectionProperty(Hilos::class, 'appClass');
        $binding->setValue(null, Hilos::class);
        try {
            self::assertNull(LlmProvider::OPENAI->readStoredApiKey());
        } finally {
            Hilos::$db = $previousDb;
            $binding->setValue(null, $appClass);
        }
    }
}
