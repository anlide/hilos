<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Exception\AgentCreationFailedException;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsOverviewData;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use PHPUnit\Framework\TestCase;

/** An oauthProviders fact re-sends the integrations overview whole; a foreign collection does not. */
final class IntegrationsOverviewFanoutTest extends TestCase
{
    private ?HilosDbContext $previousDb;
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    private string $previousHilosClass;
    private IntegrationsOverviewFanoutBrowser $browser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousHilosClass = Hilos::appClass();
        Hilos::$db = null;
        Hilos::$env = new IntegrationsOverviewFanoutEnv();
        $this->browser = new IntegrationsOverviewFanoutBrowser();
        IntegrationsOverviewFanoutHilos::initBrowser($this->browser);
        $worker = new IntegrationsOverviewFanoutWorker(1);
        $this->browser->bindPageResender($worker);
        $this->subscribe();
    }

    protected function tearDown(): void
    {
        Database::transactionRollback();
        SourceInterestRegistry::releaseConsumer(SourceConsumer::page('overview'));
        Hilos::$db = $this->previousDb;
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
        $this->previousHilosClass::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testAnOAuthProviderFactResendsTheWholeOverview(): void
    {
        $this->browser->record(SourceChange::dbUpdated(HilosDbContext::oauthProviders, 'google', []));
        $this->flush();
        $this->assertOverview();
        $this->flush();
        self::assertSame([], $this->frames());
    }

    public function testAForeignCollectionDoesNotResendTheOverview(): void
    {
        $this->browser->record(SourceChange::dbUpdated(HilosDbContext::locales, '1', []));
        $this->flush();
        self::assertSame([], $this->frames());
    }

    private function subscribe(): void
    {
        Hilos::$sr->subscribeToPage(
            AbstractHilosIntegrationsPage::PAGE,
            new WebSocketPageSubscribeSignalDTO('overview', AbstractHilosIntegrationsPage::PAGE),
        );
        Hilos::$sr->bindPageAgent(
            'overview',
            AbstractHilosIntegrationsPage::PAGE,
            HilosAgentType::HILOS_SETTINGS_LIBRARY,
            null,
        );
    }

    private function flush(): void
    {
        self::assertSame([], $this->browser->flushToSignalRouter());
    }

    /** @return list<SignalDTO> All frames, without filtering duplicate or unexpected deliveries */
    private function frames(): array
    {
        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $frames[] = $frame;
        }

        return $frames;
    }

    private function assertOverview(): void
    {
        $frames = $this->frames();
        self::assertCount(1, $frames);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frames[0]->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $frames[0]->data);
        self::assertSame('overview', $frames[0]->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $frames[0]->data->data);
        $response = $frames[0]->data->data;
        $entry = HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_INTEGRATIONS];
        self::assertSame(AbstractHilosIntegrationsPage::PAGE, $response->pageKey);
        self::assertSame([
            HilosIntegrationsOverviewData::SERVICE_KEYS => [
                HilosIntegrationsOverviewData::COUNT => 3,
                HilosIntegrationsOverviewData::NOT_SET => 3,
            ],
        ], $response->payload->data[HilosIntegrationsOverviewData::DATA]);
        self::assertSame($entry[PageCatalogConstants::CATALOG_ENTRY_LABEL], $response->payload->data[PageCatalogConstants::WIRE_PAGE_LABEL]);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_INTEGRATIONS, 'label' => 'Integrations'],
        ], $response->payload->data[PageCatalogConstants::WIRE_PAGE_BREADCRUMB]);
        self::assertSame([], $response->payload->windows);
    }
}

abstract class IntegrationsOverviewFanoutHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_INTEGRATIONS => IntegrationsOverviewFanoutPage::class,
    ];
}

final class IntegrationsOverviewFanoutPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_SETTINGS_LIBRARY;
}

final class IntegrationsOverviewFanoutBrowser extends BrowserContext
{
    /**
     * @param string $acceptKey Connection being judged
     * @return ConnectionIdentity Current fixture identity
     */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved(1);
    }

    /**
     * @param int $userId Person being judged
     * @return bool Current privilege verdict
     */
    public function isAdmin(int $userId): bool
    {
        return true;
    }

    /**
     * @param PageAccessLevel $level Access level of the page
     * @param string $acceptKey Subscriber
     * @return bool Current view-mode verdict
     */
    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return false;
    }
}

/** Uses WorkerManager's real serving-agent lookup and execution frame without starting its loop. */
final class IntegrationsOverviewFanoutWorker extends WorkerManager
{
    /** @return SignalRouter Router bound to this test's topology */
    protected function createSignalRouter(): SignalRouter
    {
        return new IntegrationsOverviewFanoutRouter();
    }

    /** @return AgentManager Holds the real library, without running catalog reflow */
    protected function createAgentManager(): AgentManager
    {
        $manager = new IntegrationsOverviewFanoutAgentManager();
        $agent = new SettingsLibraryAgent();
        $manager->addAgent($agent->getId(), $agent);

        return $manager;
    }

    /**
     * @param AgentInterface $agent Serving library
     * @return PageSignalRouter Real page builder and access verdict
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        assert($agent instanceof PageAgentInterface);

        return new PageSignalRouter(new HilosPageFactory($agent, IntegrationsOverviewFanoutHilos::class), new ActionRouteConfig());
    }
}

final class IntegrationsOverviewFanoutAgentManager extends AgentManager
{
    /**
     * @param string $agentType Agent type
     * @param ?string $agentIndex Agent index
     * @return AgentInterface Never returns, only the pre-registered library is served
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        throw new AgentCreationFailedException($agentType, $agentIndex);
    }
}

final class IntegrationsOverviewFanoutRouter extends SignalRouter
{
    /** @return class-string<Hilos> Current test facade */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }
}

final class IntegrationsOverviewFanoutEnv extends EnvAccessor
{
    /**
     * @param string $key Environment variable being read
     * @return string Empty, so no catalog key counts as set
     */
    public function effectiveValueFor(string $key): mixed
    {
        return '';
    }
}
