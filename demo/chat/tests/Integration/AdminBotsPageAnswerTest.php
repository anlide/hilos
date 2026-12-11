<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\LibraryAgent;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\AdminBotsPage;
use Demo\Chat\Tests\Fixtures\ChatDatabasePair;
use Demo\Chat\Tests\Fixtures\ChatPageRuntime;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;

/**
 * An administrator entering the bots admin page as the browser does — no window held yet, so the subscription reports
 * none — is answered one page response carrying the page's identity and the first window of the bots table, and that
 * answer is the frame of the page's wire contract sample, drawn on one bot.
 *
 * The window reads the whole bots table by name, and the shared test database holds the seeded bots and the ones
 * earlier cases left behind; so the case runs on a disposable database pair and a runtime of its own, where its bot is
 * the only one.
 */
final class AdminBotsPageAnswerTest extends IntegrationTestCase
{
    private const string ADMIN_KEY = 'admin-bots-page-answer-admin';

    private const string CONNECTIONS_OWNER = 'admin-bots-page-answer-connections';

    private ?ChatDatabasePair $pair = null;

    private ?ChatPageRuntime $runtime = null;

    private ?LibraryAgent $library = null;

    public function testAnAdminEnteringTheBotsPageIsAnsweredTheFrameOfItsWireContractSample(): void
    {
        WireContract::read('page/admin_bots.json', dirname(__DIR__) . '/wire-contracts')->prove([
            'admin' => function (WireContractCase $case): void {
                $runtime = $this->runtime ?? self::fail('The runtime of the case was not opened');
                Hilos::$db->bots->actions->create(
                    name: 'Helper Bot',
                    description: 'Helpful assistant',
                    style: 'formal',
                    topics: 'support,help',
                    personality: 'kind',
                    active: true,
                );
                $admin = Hilos::$db->users->actions->createWithName('Admin of the node');
                $admin->actions->setAdmin(true);
                $runtime->registerConnection(self::ADMIN_KEY, (int) $admin->id);
                $runtime->setAdminView(true);

                $case->assertSent(WireContractServer::frame($this->enter()));
            },
        ]);
    }

    /** Mounts a disposable database pair and a runtime of the case's own, and starts the library serving the page. */
    protected function setUp(): void
    {
        $this->runtime = new ChatPageRuntime();
        parent::setUp();
        $this->pair = new ChatDatabasePair();
        $this->pair->open();
        $this->pair->migrateProject();
        $this->runtime->open(self::CONNECTIONS_OWNER, new ChatSignalRouter(), self::INTEGRATION_WRITER);
        JournalTriggerInstaller::apply();
        $this->library = new LibraryAgent();
        $this->startAgent($this->library);
        ExecutionContext::setCurrentAgentId(null);
    }

    /** Lets the library's interest go and drops the pair with every row the case wrote, then returns the shared contexts. */
    protected function tearDown(): void
    {
        FixtureCleanup::run(
            function (): void {
                if ($this->library !== null) {
                    SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->library->getId()));
                }
            },
            fn () => $this->pair?->close(),
            fn () => parent::tearDown(),
            fn () => $this->runtime?->close(),
        );
    }

    /**
     * Opens the bots page for the administrator's connection through the real page router, as the library serving it.
     *
     * @return SignalDTO The one page response the subscribe queued, as the server queued it for the socket
     */
    private function enter(): SignalDTO
    {
        $library = $this->library ?? self::fail('The library agent was not started');
        while (Hilos::$sr->getNextQueuedSignal() !== null) {
        }
        $subscription = new WebSocketPageSubscribeSignalDTO(self::ADMIN_KEY, AdminBotsPage::PAGE, []);
        Hilos::$sr->subscribeToPage(AdminBotsPage::PAGE, $subscription);
        new PageSignalRouter(new HilosPageFactory($library, Hilos::class), new ActionRouteConfig())
            ->dispatchPageSubscribe($subscription, SignalSource::WEBSOCKET, AdminBotsPage::PAGE);

        $answers = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            self::assertNotSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $name);
            if ($name === SignalTypeConstants::PAGE_RESPONSE) {
                $answers[] = $signal;
            }
        }
        self::assertCount(1, $answers);

        return $answers[0];
    }
}
