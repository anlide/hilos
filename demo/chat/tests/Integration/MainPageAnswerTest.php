<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Constants\PageConstants;
use Demo\Chat\Hilos;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\ChatPageRuntime;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;

/**
 * The main chat page answers a signed-in person's subscription with one page response — the people, the active
 * bots, the feed and the person's own connection — and that answer is the frame of the page's wire contract
 * sample, drawn on the smallest set that fills every list: the person, one bot and one message of theirs.
 *
 * The lists read their whole tables, and the shared test database holds the people and bots earlier cases left
 * behind; so the case runs on a disposable database pair and a runtime of its own, where its rows are the only ones.
 */
final class MainPageAnswerTest extends IntegrationTestCase
{
    private const string ACCEPT_KEY = 'main-page-answer-person';

    private const string CONNECTIONS_OWNER = 'main-page-answer-connections';

    private ?ChatDatabasePair $pair = null;

    private ?ChatPageRuntime $runtime = null;

    private ?ChatAgent $chat = null;

    public function testASignedInPersonIsAnsweredTheFrameOfItsWireContractSample(): void
    {
        WireContract::read('page/main.json', dirname(__DIR__) . '/wire-contracts')->prove([
            'signed-in' => function (WireContractCase $case): void {
                $runtime = $this->runtime ?? self::fail('The runtime of the case was not opened');
                $chat = $this->chat ?? self::fail('The chat agent was not started');
                $userId = (int)Hilos::$db->users->actions->createWithName('Main page person')->id;
                Hilos::$db->bots->actions->create('Main page bot', 'Answers on the main page', 'plain', 'testing', 'patient', true);
                Hilos::$db->events->actions->addMessage('Hello from the main page', userId: $userId);
                $runtime->registerConnection(self::ACCEPT_KEY, $userId);
                // The chat agent keeps a signed-in connection's composer state from its handshake on.
                $this->underAgent($chat, static fn () => Hilos::$rt->userStates->actions->ensure($userId));

                $case->assertSent(WireContractServer::frame($this->pageResponseSignal($this->subscribe())));
            },
        ]);
    }

    /** Mounts a disposable database pair and a runtime of the case's own, and starts the chat agent serving the page. */
    protected function setUp(): void
    {
        $this->runtime = new ChatPageRuntime();
        parent::setUp();
        $this->pair = new ChatDatabasePair();
        $this->pair->open();
        $this->pair->migrateProject();
        $this->runtime->open(self::CONNECTIONS_OWNER, new SignalRouter(), self::INTEGRATION_WRITER, adminView: false);
        JournalTriggerInstaller::apply();
        $this->chat = new ChatAgent();
        $this->startAgent($this->chat);
        ExecutionContext::setCurrentAgentId(null);
    }

    /** Lets the agent's interest go and drops the pair with every row the case wrote, then returns the shared contexts. */
    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                if ($this->chat !== null) {
                    SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->chat->getId()));
                }
            },
            fn () => $this->pair?->close(),
            fn () => parent::tearDown(),
            fn () => $this->runtime?->close(),
        );
    }

    /**
     * Opens the main page for the case's connection through the real page router, as the chat agent serving it.
     *
     * @return list<SignalDTO> Signals the subscribe queued
     */
    private function subscribe(): array
    {
        $chat = $this->chat ?? self::fail('The chat agent was not started');
        while (Hilos::$sr->getNextQueuedSignal() !== null) {
        }
        $subscription = new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, PageConstants::MAIN, []);
        Hilos::$sr->subscribeToPage(PageConstants::MAIN, $subscription);
        new PageSignalRouter(new HilosPageFactory($chat, Hilos::class), new ActionRouteConfig())
            ->dispatchPageSubscribe($subscription, SignalSource::WEBSOCKET, PageConstants::MAIN);

        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }

        return $signals;
    }

    /**
     * @param list<SignalDTO> $signals Signals one subscribe queued
     * @return SignalDTO The one page response among them, as the server queued it for the socket
     */
    private function pageResponseSignal(array $signals): SignalDTO
    {
        $response = null;
        foreach ($signals as $signal) {
            $name = $signal->signalName->getName();
            self::assertNotSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $name);
            if ($name !== SignalTypeConstants::PAGE_RESPONSE) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
            self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
            self::assertSame(PageConstants::MAIN, $signal->data->data->pageKey);
            self::assertNull($response);
            $response = $signal;
        }
        self::assertInstanceOf(SignalDTO::class, $response);

        return $response;
    }
}
