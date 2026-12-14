<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Pages\Integrations;

use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\View\Collection\OAuthProviders;
use Hilos\Database\View\Item\OAuthProvider;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;
use Hilos\Pages\Integrations\DTO\HilosIntegrationsOverviewData;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Integrations\ServiceKey\ServiceKeyTestMailRegistry;
use Hilos\Tests\Unit\Integrations\ServiceKey\ServiceKeyTestProviderDirectory;
use Hilos\Tests\Unit\Integrations\ServiceKey\ServiceKeyTestRouter;
use PHPUnit\Framework\TestCase;

/** Counts from the real service-key catalog, and the viewer's copy of those counts. */
final class HilosIntegrationsOverviewPageTest extends TestCase
{
    private ?HilosDbContext $previousDb;
    private ?EnvAccessor $previousEnv;
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    private string $previousHilosClass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousEnv = Hilos::$env;
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousHilosClass = Hilos::appClass();
        Hilos::$db = null;
        Hilos::$env = new IntegrationsOverviewTestEnv();
        Hilos::$sr = new ServiceKeyTestRouter();
        IntegrationsOverviewTestHilos::mount();
    }

    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousRouter;
        $this->previousHilosClass::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testPageDeclaresRouteAdminAccessAndTheSubscriptionSignal(): void
    {
        self::assertSame(HilosPageConstants::HILOS_INTEGRATIONS, IntegrationsOverviewTestPage::PAGE);
        self::assertSame(PageReach::ROUTE, IntegrationsOverviewTestPage::REACH);
        self::assertSame(PageAccessLevel::ADMIN, IntegrationsOverviewTestPage::ACCESS_LEVEL);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_INTEGRATIONS,
        ], IntegrationsOverviewTestPage::BROWSER);
        self::assertSame([HilosDbContext::oauthProviders, HilosDbContext::llmProviderKeys], IntegrationsOverviewTestPage::READS_DB);
    }

    public function testObservesOAuthProviderFactsAndIgnoresSettingsAndRuntime(): void
    {
        self::assertTrue(AbstractHilosIntegrationsPage::observesOverviewChange(
            SourceChange::dbUpdated(HilosDbContext::oauthProviders, OAuthProviderPreset::GOOGLE->value, []),
        ));
        self::assertFalse(AbstractHilosIntegrationsPage::observesOverviewChange(
            SourceChange::dbUpdated(HilosDbContext::settings, '1', []),
        ));
        self::assertFalse(AbstractHilosIntegrationsPage::observesOverviewChange(
            SourceChange::rtUpdated(HilosDbContext::oauthProviders, OAuthProviderPreset::GOOGLE->value, []),
        ));
    }

    public function testEnvKeySetAndEmptyChangeTheNotSetCount(): void
    {
        $username = EnvConstants::MAIL_SMTP_USERNAME->name;
        $this->assertServiceKeys(7, 7);
        $this->assertPageAnswer(7, 7);

        Hilos::$env = new IntegrationsOverviewTestEnv([$username => '0']);
        $this->assertServiceKeys(7, 6);
        $this->assertPageAnswer(7, 6);

        Hilos::$env = new IntegrationsOverviewTestEnv([$username => '']);
        $this->assertServiceKeys(7, 7);

        Hilos::$env = new IntegrationsOverviewTestEnv([
            $username => '0',
            EnvConstants::MAIL_SMTP_PASSWORD->name => '0',
            EnvConstants::LLM_EXTERNAL_API_KEY->name => '0',
            EnvConstants::LLM_OPENAI_API_KEY->name => '0',
            EnvConstants::LLM_CLAUDE_API_KEY->name => '0',
            EnvConstants::WATCHDOG_ALERT_SMTP_USERNAME->name => '0',
            EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name => '0',
        ]);
        $this->assertServiceKeys(7, 0);
    }

    public function testOAuthProviderSecretInTheRowChangesTheNotSetCount(): void
    {
        $this->mountOAuth(googleSecret: false, githubSecret: false);
        $this->assertServiceKeys(8, 8);

        $this->mountOAuth(googleSecret: true, githubSecret: false);
        $this->assertServiceKeys(8, 7);
        $this->assertPageAnswer(8, 7);

        Hilos::$env = new IntegrationsOverviewTestEnv([
            EnvConstants::MAIL_SMTP_USERNAME->name => '0',
            EnvConstants::LLM_EXTERNAL_API_KEY->name => '0',
            EnvConstants::LLM_OPENAI_API_KEY->name => '0',
            EnvConstants::LLM_CLAUDE_API_KEY->name => '0',
            EnvConstants::WATCHDOG_ALERT_SMTP_USERNAME->name => '0',
            EnvConstants::WATCHDOG_ALERT_SMTP_PASSWORD->name => '0',
        ]);
        $this->mountOAuth(googleSecret: true, githubSecret: true);
        $this->assertServiceKeys(8, 0);
    }

    public function testViewerReceivesTheSameCounts(): void
    {
        Hilos::$env = new IntegrationsOverviewTestEnv([EnvConstants::MAIL_SMTP_USERNAME->name => '0']);
        $this->assertPageAnswer(7, 6);

        IntegrationsOverviewTestHilos::mount(new IntegrationsOverviewTestBrowser(viewer: true));
        $this->assertPageAnswer(7, 6);
    }

    /** Sends the overview and its page identity as one initial answer for an admin. */
    public function testOverviewPageWireContract(): void
    {
        Hilos::$env = new IntegrationsOverviewTestEnv([EnvConstants::MAIL_SMTP_USERNAME->name => 'example-user']);

        WireContract::read('page/hilos_integrations.json')->prove([
            'subscribed' => function (WireContractCase $case): void {
                $case->assertSent(WireContractServer::frame($this->assertPageAnswer(7, 6)));
            },
        ]);
    }

    private function assertServiceKeys(int $count, int $notSet): void
    {
        self::assertSame([
            HilosIntegrationsOverviewData::SERVICE_KEYS => [
                HilosIntegrationsOverviewData::COUNT => $count,
                HilosIntegrationsOverviewData::NOT_SET => $notSet,
            ],
        ], HilosIntegrationsOverviewData::fromCatalog()->toArray());
    }

    /**
     * @param int $count Expected number of keys
     * @param int $notSet Expected number of unconfigured keys
     * @return SignalDTO The queued initial answer after checking its projection
     */
    private function assertPageAnswer(int $count, int $notSet): SignalDTO
    {
        $this->page()->onSubscribe('integrations-reader', new PageRouteParams([]));
        $frame = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($frame);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $frame->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $frame->data);
        self::assertSame('integrations-reader', $frame->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $frame->data->data);
        $response = $frame->data->data;
        $entry = HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_INTEGRATIONS];
        self::assertSame(HilosPageConstants::HILOS_INTEGRATIONS, $response->pageKey);
        self::assertSame($entry[PageCatalogConstants::CATALOG_ENTRY_LABEL], $response->payload->data[PageCatalogConstants::WIRE_PAGE_LABEL]);
        self::assertSame($entry[PageCatalogConstants::CATALOG_ENTRY_LEAD], $response->payload->data[PageCatalogConstants::WIRE_PAGE_LEAD]);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_INTEGRATIONS, 'label' => 'Integrations'],
        ], $response->payload->data[PageCatalogConstants::WIRE_PAGE_BREADCRUMB]);
        self::assertSame([
            HilosIntegrationsOverviewData::SERVICE_KEYS => [
                HilosIntegrationsOverviewData::COUNT => $count,
                HilosIntegrationsOverviewData::NOT_SET => $notSet,
            ],
        ], $response->payload->data[HilosIntegrationsOverviewData::DATA]);
        self::assertSame([], $response->payload->windows);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $frame;
    }

    /** @return IntegrationsOverviewTestPage Real page served by a minimal agent double */
    private function page(): IntegrationsOverviewTestPage
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('integrations-agent');
        $agent->method('getAgentSignalSource')->willReturn(
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SETTINGS_LIBRARY),
        );

        return new IntegrationsOverviewTestPage($agent);
    }

    private function mountOAuth(bool $googleSecret, bool $githubSecret): void
    {
        IntegrationsOverviewOAuthTestHilos::mount();
        $rows = [
            OAuthProviderPreset::GOOGLE->value => $this->providerRow($googleSecret),
            OAuthProviderPreset::GITHUB->value => $this->providerRow($githubSecret),
        ];
        $providers = $this->createStub(OAuthProviders::class);
        $providers->method('offsetExists')->willReturnCallback(static fn (mixed $key): bool => is_string($key) && isset($rows[$key]));
        $providers->method('offsetGet')->willReturnCallback(static fn (mixed $key): OAuthProvider => $rows[$key]);
        $db = $this->createStub(HilosDbContext::class);
        $db->method('__get')->willReturnMap([[HilosDbContext::oauthProviders, $providers]]);
        Hilos::$db = $db;
    }

    /** @return OAuthProvider Provider row whose secret is present or absent, never readable */
    private function providerRow(bool $secretSet): OAuthProvider
    {
        $row = $this->createMock(OAuthProvider::class);
        $row->method('hasClientSecret')->willReturn($secretSet);
        $row->expects(self::never())->method('readClientSecret');

        return $row;
    }
}

abstract class IntegrationsOverviewTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_INTEGRATIONS => IntegrationsOverviewTestPage::class,
    ];

    protected const string NOTIFICATION_CHANNEL_REGISTRY = ServiceKeyTestMailRegistry::class;

    /** Captures this facade and the browser the overview is answered through. */
    public static function mount(?BrowserContext $browser = null): void
    {
        static::initBrowser($browser ?? new IntegrationsOverviewTestBrowser());
    }
}

abstract class IntegrationsOverviewOAuthTestHilos extends IntegrationsOverviewTestHilos
{
    protected const string OAUTH_PROVIDER_DIRECTORY = ServiceKeyTestProviderDirectory::class;
}

final class IntegrationsOverviewTestPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_SETTINGS_LIBRARY;
}

final class IntegrationsOverviewTestBrowser extends IdentityTestBrowser
{
    /** @param bool $viewer Whether this connection is an admin-view-mode viewer */
    public function __construct(private readonly bool $viewer = false)
    {
        parent::__construct(1, !$viewer);
    }

    /**
     * @param PageAccessLevel $level Access level of the subscribed page
     * @param string $acceptKey Connection receiving the frame
     * @return bool Scripted viewer verdict
     */
    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }
}

final class IntegrationsOverviewTestEnv extends EnvAccessor
{
    /**
     * @param array<string, string> $values Non-empty values count as set; every other key is empty
     */
    public function __construct(private readonly array $values = [])
    {
        parent::__construct();
    }

    /**
     * @param string $key Environment variable being read
     * @return string|false Fixture value, false for the cluster flag, or the empty string
     */
    public function effectiveValueFor(string $key): mixed
    {
        if ($key === EnvConstants::CLUSTER_ENABLED->name) {
            return false;
        }

        // external-boundary: missing env key; EnvAccessor answers ''
        return $this->values[$key] ?? '';
    }
}
