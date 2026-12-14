<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\ChatContextAnalyzerAgent;
use Demo\Chat\Constants\ChatEventType;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Object\Item\Event;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Demo\Chat\Runtime\View\DTO\ChatContextUpdateData;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Hilos\API\AsyncHttpClient;
use Hilos\API\DTO\AsyncHttpResponse;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\LLM\Constants\LLMApiConstants;
use Hilos\LLM\External\Chat\AsyncOpenAIChatProvider;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\Testing\IntegrationTest;
use Hilos\Testing\RollbackIntegrationTestCase;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;

/** Supplies the Chat database before the runner opens a rollback scope. */
abstract class ChatContextAnalyzerAgentKeyRotationEnvironment extends RollbackIntegrationTestCase
{
    private ?ChatDatabaseReader $databaseReader = null;

    protected function prepareIntegrationEnvironment(): void
    {
        $this->databaseReader = new ChatDatabaseReader();
        $this->databaseReader->open();
    }

    protected function releaseIntegrationEnvironment(): void
    {
        $this->databaseReader?->restore();
    }
}

#[IntegrationTest]
final class ChatContextAnalyzerAgentKeyRotationTest extends ChatContextAnalyzerAgentKeyRotationEnvironment
{
    private const string WRITER = 'test-analyzer-key-rotation';

    #[TestWith([false], 'rotation while the first request is active')]
    #[TestWith([true], 'next request waits for a key after a refusal')]
    public function testTheNextRequestUsesTheRotatedKeyAfterTheFirstResultIsApplied(bool $temporarilyWithoutKey): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($listener);
        $provider = LlmProvider::EXTERNAL;
        $keyEnv = EnvConstants::LLM_EXTERNAL_API_KEY->name;
        $modelEnv = EnvConstants::CHAT_CONTEXT_ANALYZER_MODEL->name;
        $timeoutEnv = EnvConstants::CHAT_CONTEXT_ANALYZER_TIMEOUT_SEC->name;
        $environment = [
            EnvConstants::CHAT_CONTEXT_ANALYZER_PROVIDER->name => $provider->value,
            EnvConstants::LLM_EXTERNAL_URL->name => 'https://' . stream_socket_get_name($listener, false),
            $keyEnv => 'analyzer-env-test-key',
            $modelEnv => 'original-analyzer-model',
            $timeoutEnv => '5',
        ];
        $previousEnvironment = [];
        $previousRuntime = Hilos::$rt;
        $agent = null;
        try {
            foreach ($environment as $name => $value) {
                $previousEnvironment[$name] = getenv($name);
                putenv("{$name}={$value}");
            }
            Hilos::$rt = new ChatRtContext();
            Hilos::$rt->configure();
            Hilos::$rt->bindStateCollectionNames();
            RtTruthSourceRegistry::register(ChatRtContext::chatContext, TruthSourceKeys::all(), self::WRITER);
            foreach ([ChatDbContext::users, ChatDbContext::events, ChatDbContext::eventMessages, ChatDbContext::llmProviderKeys] as $key) {
                TruthSourceRegistry::register($key, TruthSourceKeys::all(), self::WRITER);
            }

            $agent = new ChatContextAnalyzerAgent();
            $user = Hilos::$db->users->actions->createWithName('Analyzer test user');
            $this->queueMessage($agent, $user->id, 'First message');
            $agent->onTick();
            $first = self::transport($agent);
            $headers = new ReflectionProperty(AsyncHttpClient::class, 'requestHeaders');
            self::assertTrue($first->isBusy());
            self::assertSame('Bearer analyzer-env-test-key', $headers->getValue($first)['Authorization']);

            if ($temporarilyWithoutKey) {
                putenv("{$keyEnv}=");
            } else {
                Hilos::$db->llmProviderKeys->actions->createApiKey($provider, 'analyzer-db-test-key');
            }
            putenv("{$modelEnv}=updated-analyzer-model");
            putenv("{$timeoutEnv}=7");
            $this->queueMessage($agent, $user->id, 'Second message');
            self::completeSummary($first, 'First summary');
            $agent->onTick();

            self::assertSame('First summary', Hilos::$rt->chatContext->summary);
            if ($temporarilyWithoutKey) {
                self::assertFalse(self::transport($agent)->isBusy());
                Hilos::$db->llmProviderKeys->actions->createApiKey($provider, 'analyzer-db-test-key');
                $agent->onTick();
            }
            $second = self::transport($agent);
            self::assertNotSame($first, $second);
            self::assertTrue($second->isBusy());
            self::assertSame('Bearer analyzer-db-test-key', $headers->getValue($second)['Authorization']);
            $body = new ReflectionProperty(AsyncHttpClient::class, 'requestBody')->getValue($second);
            self::assertSame('updated-analyzer-model', json_decode($body, true, flags: JSON_THROW_ON_ERROR)[LLMApiConstants::KEY_MODEL]);
            self::assertSame(7000.0, $second->timeout);
            self::completeSummary($second, 'Second summary');
            $agent->onTick();
            self::assertSame('Second summary', Hilos::$rt->chatContext->summary);
        } finally {
            $agent?->onStop();
            fclose($listener);
            Hilos::$rt = $previousRuntime;
            TruthSourceRegistry::unregisterAgent(self::WRITER);
            RtTruthSourceRegistry::unregisterAgent(self::WRITER);
            foreach ($previousEnvironment as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    private function queueMessage(ChatContextAnalyzerAgent $agent, int $userId, string $text): void
    {
        $event = Hilos::$db->events->actions->addMessage($text, userId: $userId);
        $agent->onSignalDbSyncCreated(
            new DbSyncCreatedSignalData(ChatDbContext::events, (string)$event->id, [Event::type => ChatEventType::MESSAGE_SENT->value]),
            SignalSource::DB,
            SignalConstants::DB_SYNC_CREATED,
        );
    }

    private static function transport(ChatContextAnalyzerAgent $agent): AsyncHttpClient
    {
        $client = new ReflectionProperty(ChatContextAnalyzerAgent::class, 'chatClient')->getValue($agent);
        self::assertInstanceOf(AsyncOpenAIChatProvider::class, $client);
        $transport = new ReflectionProperty(AsyncOpenAIChatProvider::class, 'httpClient')->getValue($client);
        self::assertInstanceOf(AsyncHttpClient::class, $transport);

        return $transport;
    }

    /** Completes the transport under the test's control, leaving the provider to parse the response on tick. */
    private static function completeSummary(AsyncHttpClient $transport, string $summary): void
    {
        $body = json_encode([
            LLMApiConstants::KEY_CHOICES => [[
                LLMApiConstants::KEY_MESSAGE => [
                    LLMApiConstants::KEY_CONTENT => json_encode([ChatContextUpdateData::summary => $summary], JSON_THROW_ON_ERROR),
                ],
            ]],
        ], JSON_THROW_ON_ERROR);
        new ReflectionMethod(AsyncHttpClient::class, 'completeRequest')->invoke(
            $transport,
            new AsyncHttpResponse(HttpConstants::HTTP_OK, '', $body),
        );
    }
}
