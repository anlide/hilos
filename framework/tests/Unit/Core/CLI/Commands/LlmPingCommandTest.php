<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\ExitCode;
use Hilos\Constants\LLMConstants;
use Hilos\Core\CLI\Commands\LlmPingCommand;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\View\Collection\LlmProviderKeys;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\LLM\Contract\AsyncChatLLMInterface;
use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\Local\Chat\AsyncOllamaChatProvider;
use Hilos\LLM\Routing\LlmApiKeySource;
use Hilos\LLM\Routing\LlmProfile;
use Hilos\LLM\Routing\LlmProfileCatalogConstants;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\LLM\Routing\LlmRouter;
use Hilos\Tests\Fixtures\LlmModerationTestHilos;
use Hilos\Tests\Fixtures\OllamaSocketPairHttpClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/** Profile resolution and the probe's own deadline, driven without an external endpoint. */
final class LlmPingCommandTest extends TestCase
{
    private ?EnvAccessor $previousEnv = null;
    private ?LlmRouter $previousLlm = null;
    private ?HilosDbContext $previousDb = null;
    /** @var class-string<Hilos> Facade bound before the test */
    private string $previousAppClass = Hilos::class;

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousLlm = Hilos::$llm;
        $this->previousDb = Hilos::$db;
        $this->previousAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, Hilos::class);
        Hilos::$env = new EnvAccessor();
        Hilos::$llm = new LlmRouter();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        Hilos::$llm = $this->previousLlm;
        Hilos::$db = $this->previousDb;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        foreach ([
            'LLM_CHAT_PROVIDER', 'LLM_EXTERNAL_API_KEY',
            'LLM_OPENAI_API_KEY', 'LLM_CLAUDE_API_KEY', 'LLM_PROVIDER_ENDPOINT_URL',
        ] as $key) {
            putenv($key);
        }
    }

    public function testNoArgumentListsProfilesAndSucceeds(): void
    {
        $output = $this->invoke([], []);

        self::assertSame(ExitCode::SUCCESS, $output['exit']);
        self::assertStringContainsString('default', $output['text']);
    }

    public function testUnknownProfileIsInvalidArgument(): void
    {
        $output = $this->invoke([], ['does-not-exist']);

        self::assertSame(ExitCode::INVALID_ARGUMENT, $output['exit']);
        self::assertStringContainsString('Unknown profile', $output['text']);
    }

    public function testSuccessfulResolutionPrintsFieldsWithoutTheKey(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('LLM_EXTERNAL_API_KEY=sk-super-secret-value');

        $output = $this->invoke([], ['default']);

        self::assertSame(ExitCode::SUCCESS, $output['exit']);
        self::assertStringContainsString('provider:', $output['text']);
        self::assertStringContainsString(LLMConstants::PROVIDER_EXTERNAL, $output['text']);
        self::assertStringContainsString('present (fp ', $output['text']);
        self::assertStringNotContainsString('sk-super-secret-value', $output['text']);
    }

    public function testAnOpenAiResolutionNamesItsProtocolAddressAndKeyVariableWithoutTheKey(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_OPENAI);
        putenv('LLM_OPENAI_API_KEY=sk-openai-secret-value');

        $output = $this->invoke([], ['default']);

        self::assertSame(ExitCode::SUCCESS, $output['exit']);
        self::assertStringContainsString('provider:  openai', $output['text']);
        self::assertStringContainsString('protocol:  openai-chat', $output['text']);
        self::assertStringContainsString('url:       https://api.openai.com', $output['text']);
        self::assertStringContainsString('env LLM_OPENAI_API_KEY', $output['text']);
        self::assertStringNotContainsString('sk-openai-secret-value', $output['text']);
    }

    public function testOpenAiWithoutItsKeyIsConfigErrorNamingItsKeyVariable(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_OPENAI);
        putenv('LLM_OPENAI_API_KEY=');

        $output = $this->invoke([], ['default']);

        self::assertSame(ExitCode::CONFIG_ERROR, $output['exit']);
        self::assertMatchesRegularExpression('/^Responsible env vars: .*, LLM_PROVIDER_ENDPOINT_URL, LLM_OPENAI_API_KEY$/m', $output['text']);
    }

    public function testExternalWithoutKeyIsConfigError(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('LLM_EXTERNAL_API_KEY=');

        $output = $this->invoke([], ['default']);

        self::assertSame(ExitCode::CONFIG_ERROR, $output['exit']);
        self::assertStringContainsString('Configuration error', $output['text']);
        self::assertMatchesRegularExpression('/^Responsible env vars: .*, LLM_EXTERNAL_URL, LLM_EXTERNAL_API_KEY$/m', $output['text']);
    }

    public function testProbeUsesTheDbOnlyEffectiveKeyWhenTheBaseKeyIsEmpty(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LlmProvider::OPENAI->value);
        putenv('LLM_OPENAI_API_KEY=');
        $storedKey = 'fixture-db-only-key';
        $keys = $this->mountKeyStorage();
        $keys->expects(self::once())->method('readApiKey')->with(LlmProvider::OPENAI)->willReturn($storedKey);

        $client = $this->createMock(AsyncChatLLMInterface::class);
        $client->expects(self::once())->method('startGenerate');
        $client->method('hasResult')->willReturn(true);
        $client->method('consumeResult')->willReturn("pong\n{$storedKey}");
        $command = $this->getMockBuilder(LlmPingCommand::class)->onlyMethods(['createProbeClient'])->getMock();
        $command->expects(self::once())->method('createProbeClient')->with(self::callback(
            static fn (LlmProfile $profile): bool => $profile->provider === LlmProvider::OPENAI
                && $profile->apiKey === $storedKey && $profile->apiKeySource === LlmApiKeySource::DATABASE,
        ))->willReturn($client);

        $output = $this->invoke(['probe' => true], ['default'], $command);

        self::assertSame(ExitCode::SUCCESS, $output['exit']);
        self::assertMatchesRegularExpression('/Base profile \(env\):\n.*LLM_OPENAI_API_KEY is empty/', $output['text']);
        self::assertStringContainsString('Effective profile:', $output['text']);
        self::assertStringContainsString('fp ' . substr(hash('sha256', $storedKey), 0, 8) . ', database override', $output['text']);
        self::assertStringContainsString('probe: ok', $output['text']);
        self::assertStringContainsString("reply: pong [redacted]\n", $output['text']);
        self::assertStringNotContainsString($storedKey, $output['text']);
    }

    public function testUnavailableKeyStorageIsAConfigErrorEvenWithAnEnvKey(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LlmProvider::OPENAI->value);
        putenv('LLM_OPENAI_API_KEY=fixture-env-key');
        $keys = $this->mountKeyStorage();
        $keys->expects(self::once())->method('readApiKey')->with(LlmProvider::OPENAI)
            ->willThrowException(new DatabaseException('fixture database connection details'));
        $command = $this->getMockBuilder(LlmPingCommand::class)->onlyMethods(['createProbeClient'])->getMock();
        $command->expects(self::never())->method('createProbeClient');

        $output = $this->invoke(['probe' => true], ['default'], $command);

        self::assertSame(ExitCode::CONFIG_ERROR, $output['exit']);
        self::assertStringContainsString("Could not read the stored API key for LLM provider 'openai'.", $output['text']);
        self::assertStringNotContainsString('fixture database connection details', $output['text']);
        self::assertStringNotContainsString('fixture-env-key', $output['text']);
    }

    public function testProbePollingDeadlineJournalsOneTimeoutBeforeCleanup(): void
    {
        $profile = new LlmProfile(LlmProfileCatalogConstants::DEFAULT_PROFILE, LlmProvider::LOCAL, 'http://127.0.0.1', 'probe-model', null, 1.0);
        $provider = new AsyncOllamaChatProvider($profile->url, $profile->model);
        OllamaSocketPairHttpClient::attach($provider);
        $lines = [];
        $context = ChatCallContext::forCliPing(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $options = new ChatGenerateOptions(timeoutSec: $profile->timeoutSec);
        $provider->startGenerate([new Message(Message::ROLE_USER, 'ping')], $options, $context);
        self::assertTrue($provider->isBusy());

        $poll = new ReflectionMethod(LlmPingCommand::class, 'pollProbe');
        $startedAt = microtime(true) - $options->timeoutSec * 2;
        ob_start();
        try {
            $exit = $poll->invoke(new LlmPingCommand(), $provider, $startedAt, $profile);
            self::assertFalse($provider->isBusy());
        } finally {
            $provider->reset();
            $output = ob_get_clean();
        }

        self::assertSame(ExitCode::TIMEOUT, $exit);
        self::assertSame("probe: timeout after 1s\n", $output);
        self::assertCount(1, $lines);
        self::assertMatchesRegularExpression(
            '/LLM call .*"initiator":"cli:llm:ping","outcome":"timeout","inputTokens":null,"outputTokens":null\}$/',
            $lines[0],
        );
    }

    /**
     * Runs the command capturing its stdout.
     *
     * @param array<string, mixed> $options Parsed options
     * @param list<string> $args Positional args
     * @param ?LlmPingCommand $command Command to run, with an optional probe client double
     * @return array{exit: int, text: string} Exit code and captured output
     */
    private function invoke(array $options, array $args, ?LlmPingCommand $command = null): array
    {
        ob_start();
        try {
            $exit = ($command ?? new LlmPingCommand())->execute($options, $args);
        } finally {
            $text = (string) ob_get_clean();
        }

        return ['exit' => $exit, 'text' => $text];
    }

    /** @return LlmProviderKeys&MockObject Mock read surface */
    private function mountKeyStorage(): LlmProviderKeys&MockObject
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, LlmModerationTestHilos::class);
        $keys = $this->createMock(LlmProviderKeys::class);
        $db = $this->createMock(HilosDbContext::class);
        $db->method('__get')->with(HilosDbContext::llmProviderKeys)->willReturn($keys);
        Hilos::$db = $db;

        return $keys;
    }
}
