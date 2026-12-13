<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\CLI\Commands;

use Hilos\Constants\ExitCode;
use Hilos\Constants\LLMConstants;
use Hilos\Core\CLI\Commands\LlmPingCommand;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\LLM\DTO\ChatCallContext;
use Hilos\LLM\DTO\ChatGenerateOptions;
use Hilos\LLM\DTO\Message;
use Hilos\LLM\Local\Chat\AsyncOllamaChatProvider;
use Hilos\LLM\Routing\LlmRouter;
use Hilos\Tests\Fixtures\OllamaSocketPairHttpClient;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Profile resolution and the probe's own deadline, driven without an external endpoint. */
final class LlmPingCommandTest extends TestCase
{
    private ?EnvAccessor $previousEnv = null;
    private ?LlmRouter $previousLlm = null;

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousLlm = Hilos::$llm;
        Hilos::$env = new EnvAccessor();
        Hilos::$llm = new LlmRouter();
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        Hilos::$llm = $this->previousLlm;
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
        self::assertMatchesRegularExpression('/^Responsible env vars: .*LLM_OPENAI_API_KEY/m', $output['text']);
    }

    public function testExternalWithoutKeyIsConfigError(): void
    {
        putenv('LLM_CHAT_PROVIDER=' . LLMConstants::PROVIDER_EXTERNAL);
        putenv('LLM_EXTERNAL_API_KEY=');

        $output = $this->invoke([], ['default']);

        self::assertSame(ExitCode::CONFIG_ERROR, $output['exit']);
        self::assertStringContainsString('Configuration error', $output['text']);
    }

    public function testProbePollingDeadlineJournalsOneTimeoutBeforeCleanup(): void
    {
        $provider = new AsyncOllamaChatProvider('http://127.0.0.1', 'probe-model');
        OllamaSocketPairHttpClient::attach($provider);
        $lines = [];
        $context = ChatCallContext::forCliPing(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $options = new ChatGenerateOptions(timeoutSec: 1.0);
        $provider->startGenerate([new Message(Message::ROLE_USER, 'ping')], $options, $context);
        self::assertTrue($provider->isBusy());

        $poll = new ReflectionMethod(LlmPingCommand::class, 'pollProbe');
        $startedAt = microtime(true) - $options->timeoutSec * 2;
        ob_start();
        try {
            $exit = $poll->invoke(new LlmPingCommand(), $provider, $startedAt, $options->timeoutSec);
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
     * @return array{exit: int, text: string} Exit code and captured output
     */
    private function invoke(array $options, array $args): array
    {
        ob_start();
        $exit = new LlmPingCommand()->execute($options, $args);
        $text = (string) ob_get_clean();

        return ['exit' => $exit, 'text' => $text];
    }
}
