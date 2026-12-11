<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\LibraryAgent;
use Demo\Chat\Constants\ChatSignalConstants;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\AdminBotsPage;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\TruthSource\RtTruthSourceRegistry;

/**
 * The bot create, update and delete actions of the bots admin page against their wire contract samples: the chat
 * client reads each request as the page's own payload, and the page answers through the real page router with the
 * frames of the samples. The answers are asked for by an administrator, the one person the page tells why an action
 * failed.
 */
final class AdminBotsPageActionTest extends IntegrationTestCase
{
    use ChatClientActionRequest;

    private const string ADMIN_KEY = 'admin-bots-action-admin';

    private const string CONNECTIONS_OWNER = 'admin-bots-action-connections';

    /** Bot id no case creates, so every action naming it is refused. */
    private const int MISSING_BOT_ID = 999999;

    private ?LibraryAgent $library = null;

    /** @var list<int> Bots this case created, removed with it */
    private array $botIds = [];

    public function testBotCreateAnswersTheFramesOfItsWireContractSample(): void
    {
        WireContract::read('action/bot_create.json', dirname(__DIR__) . '/wire-contracts')->prove([
            'request' => function (WireContractCase $case): void {
                $this->assertChatClientReceives($case, self::ADMIN_KEY);
            },
            'created' => function (WireContractCase $case): void {
                $frame = $this->answer(ChatSignalConstants::BOT_CREATE, [
                    'name' => 'Helper Bot',
                    'description' => 'Answers questions about the chat',
                    'style' => 'friendly',
                    'topics' => 'help',
                    'personality' => 'patient',
                    'active' => true,
                ]);
                // The bot is handed to the cleanup before the frame is compared, so a red comparison leaves no bot behind.
                $this->forgetBotNamed('Helper Bot');
                $case->assertSent($frame);
            },
            'refused' => function (WireContractCase $case): void {
                $case->assertSent($this->answer(ChatSignalConstants::BOT_CREATE, ['name' => '   ', 'active' => false]));
            },
        ]);
    }

    public function testBotUpdateAnswersTheFramesOfItsWireContractSample(): void
    {
        WireContract::read('action/bot_update.json', dirname(__DIR__) . '/wire-contracts')->prove([
            'request' => function (WireContractCase $case): void {
                $this->assertChatClientReceives($case, self::ADMIN_KEY);
            },
            'saved' => function (WireContractCase $case): void {
                $botId = $this->createBot('Old Helper Bot');
                $case->assertSent($this->answer(ChatSignalConstants::BOT_UPDATE, [
                    'id' => $botId,
                    'name' => 'Helper Bot',
                    'description' => '',
                    'style' => 'friendly',
                    'topics' => 'help',
                    'personality' => 'patient',
                    'active' => false,
                ]));
            },
            'refused' => function (WireContractCase $case): void {
                self::assertFalse(isset(Hilos::$db->bots[self::MISSING_BOT_ID]));
                $case->assertSent($this->answer(ChatSignalConstants::BOT_UPDATE, [
                    'id' => self::MISSING_BOT_ID,
                    'name' => 'Helper Bot',
                    'active' => false,
                ]));
            },
        ]);
    }

    public function testBotDeleteAnswersTheFramesOfItsWireContractSample(): void
    {
        WireContract::read('action/bot_delete.json', dirname(__DIR__) . '/wire-contracts')->prove([
            'request' => function (WireContractCase $case): void {
                $this->assertChatClientReceives($case, self::ADMIN_KEY);
            },
            'deleted' => function (WireContractCase $case): void {
                $case->assertSent($this->answer(ChatSignalConstants::BOT_DELETE, ['id' => $this->createBot('Helper Bot')]));
            },
            'refused' => function (WireContractCase $case): void {
                self::assertFalse(isset(Hilos::$db->bots[self::MISSING_BOT_ID]));
                $case->assertSent($this->answer(ChatSignalConstants::BOT_DELETE, ['id' => self::MISSING_BOT_ID]));
            },
        ]);
    }

    /** Starts the library serving the page and signs an administrator in behind one connection. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installProjectTriggers();
        Hilos::initBrowser();
        Hilos::initSignalRouter(new ChatSignalRouter());
        $this->library = new LibraryAgent();
        $this->startAgent($this->library);
        ExecutionContext::setCurrentAgentId(null);
        $this->botIds = [];
        $admin = Hilos::$db->users->actions->createWithName('Bots Admin');
        $admin->actions->setAdmin(true);
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::CONNECTIONS_OWNER);
        $this->underConnectionsOwner(static function () use ($admin): void {
            Hilos::$rt->connections[self::ADMIN_KEY]?->actions->unregister();
            Hilos::$rt->connections->actions->register(self::ADMIN_KEY, $admin->id);
        });
        $this->drainSignals();
    }

    /** Removes the bots and the connection of the case and releases the library's claims. */
    protected function tearDown(): void
    {
        $this->drainSignals();
        $this->underConnectionsOwner(static function (): void {
            Hilos::$rt->connections[self::ADMIN_KEY]?->actions->unregister();
        });
        RtTruthSourceRegistry::unregisterAgent(self::CONNECTIONS_OWNER);
        ExecutionContext::setCurrentAgentId(null);
        foreach ($this->botIds as $botId) {
            if (isset(Hilos::$db->bots[$botId])) {
                Hilos::$db->bots[$botId]->actions->delete();
            }
        }
        if ($this->library !== null) {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->library->getId()));
            TruthSourceRegistry::unregisterAgent($this->library->getId());
        }
        Hilos::$sr = null;
        parent::tearDown();
    }

    /**
     * Sends one tracked action of the page through the real page router, as the library serving it.
     *
     * @param string $action Bot action name
     * @param array<string, mixed> $payload Action payload as the browser sends it
     * @return string Text of the one frame the page answers the administrator with
     */
    private function answer(string $action, array $payload): string
    {
        $library = $this->library;
        self::assertNotNull($library);
        $router = new PageSignalRouter(
            new HilosPageFactory($library, Hilos::class),
            new ActionRouteConfig([$action => AdminBotsPage::PAGE]),
        );
        $this->underAgent(
            $library,
            static fn () => $router->dispatchAction(new WebSocketActionSignalDTO(self::ADMIN_KEY, $action, $payload, '1'), 'websocket'),
        );

        $answers = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if ($name === SignalConstants::ACTION_SUCCESS || $name === SignalConstants::ACTION_ERROR) {
                $answers[] = $signal;
            }
        }
        self::assertCount(1, $answers);

        return WireContractServer::frame($answers[0]);
    }

    /**
     * @param string $name Display name of an inactive bot
     * @return int Id of the created bot, removed with the case
     */
    private function createBot(string $name): int
    {
        $bot = Hilos::$db->bots->actions->create($name, 'Described for the card', 'plain', 'testing', 'patient', false);
        self::assertIsInt($bot->id);
        $this->botIds[] = $bot->id;

        return $bot->id;
    }

    /**
     * Hands the bot the page created to the case's cleanup.
     *
     * @param string $name Display name the bot was created with
     */
    private function forgetBotNamed(string $name): void
    {
        foreach (Hilos::$db->bots as $bot) {
            if ($bot->name === $name && !in_array($bot->id, $this->botIds, true)) {
                $this->botIds[] = (int) $bot->id;
            }
        }
    }

    /**
     * Runs one change of the connection table as the agent holding it.
     *
     * @param callable(): void $change Connection change
     */
    private function underConnectionsOwner(callable $change): void
    {
        $previous = ExecutionContext::currentAgentId();
        ExecutionContext::setCurrentAgentId(self::CONNECTIONS_OWNER);
        try {
            $change();
        } finally {
            ExecutionContext::setCurrentAgentId($previous);
        }
    }
}
