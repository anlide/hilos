<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Pages\AbstractHilosDashboardPage;
use Hilos\Pages\AbstractHilosSuperfanPage;
use Hilos\Pages\AbstractHilosSuperfansPage;
use Hilos\Pages\Billing\AbstractHilosBillingPage;
use Hilos\Pages\Billing\AbstractHilosBillingPaymentsPage;
use Hilos\Pages\Billing\AbstractHilosBillingProviderPage;
use Hilos\Pages\Billing\AbstractHilosBillingRefundsPage;
use Hilos\Pages\McpSkills\AbstractHilosMcpSkillsDashboardPage;
use Hilos\Pages\McpSkills\AbstractHilosMcpSkillsMcpLogsPage;
use Hilos\Pages\McpSkills\AbstractHilosMcpSkillsMcpLogsViewPage;
use Hilos\Pages\McpSkills\AbstractHilosMcpSkillsMcpPage;
use Hilos\Pages\Roles\AbstractHilosRolesPage;
use Hilos\Pages\Sil\AbstractHilosSilDashboardPage;
use Hilos\Pages\Sil\AbstractHilosSilRequestsPage;
use Hilos\Pages\Sil\AbstractHilosSilUserHistoryPage;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HilosPlaceholderPagesWireContractTest extends TestCase
{
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    private ?RtContext $previousRt;

    /** @var class-string<Hilos> Facade bound before the test */
    private string $previousFacade;

    /** @return iterable<string, array{string, string, array<string, string>}> Sample, page key and subscription params */
    public static function pages(): iterable
    {
        yield 'hilos' => ['page/hilos.json', PlaceholderWireDashboardPage::PAGE, []];
        yield 'hilos_billing' => ['page/hilos_billing.json', PlaceholderWireBillingPage::PAGE, []];
        yield 'hilos_billing_payments' => [
            'page/hilos_billing_payments.json',
            PlaceholderWireBillingPaymentsPage::PAGE,
            ['providerId' => 'example-provider'],
        ];
        yield 'hilos_billing_provider' => [
            'page/hilos_billing_provider.json',
            PlaceholderWireBillingProviderPage::PAGE,
            ['providerId' => 'example-provider'],
        ];
        yield 'hilos_billing_refunds' => [
            'page/hilos_billing_refunds.json',
            PlaceholderWireBillingRefundsPage::PAGE,
            ['providerId' => 'example-provider'],
        ];
        yield 'hilos_mcp_skills' => ['page/hilos_mcp_skills.json', PlaceholderWireMcpSkillsDashboardPage::PAGE, []];
        yield 'hilos_mcp_skills_mcp' => [
            'page/hilos_mcp_skills_mcp.json',
            PlaceholderWireMcpSkillsMcpPage::PAGE,
            ['mcpId' => 'example-server'],
        ];
        yield 'hilos_mcp_skills_mcp_logs' => [
            'page/hilos_mcp_skills_mcp_logs.json',
            PlaceholderWireMcpSkillsMcpLogsPage::PAGE,
            ['mcpId' => 'example-server'],
        ];
        yield 'hilos_mcp_skills_mcp_logs_view' => [
            'page/hilos_mcp_skills_mcp_logs_view.json',
            PlaceholderWireMcpSkillsMcpLogsViewPage::PAGE,
            ['mcpId' => 'example-server'],
        ];
        yield 'hilos_roles' => ['page/hilos_roles.json', PlaceholderWireRolesPage::PAGE, []];
        yield 'hilos_sil' => ['page/hilos_sil.json', PlaceholderWireSilDashboardPage::PAGE, []];
        yield 'hilos_sil_requests' => ['page/hilos_sil_requests.json', PlaceholderWireSilRequestsPage::PAGE, []];
        yield 'hilos_sil_user_history' => [
            'page/hilos_sil_user_history.json',
            PlaceholderWireSilUserHistoryPage::PAGE,
            ['userId' => '42'],
        ];
        yield 'hilos_superfan' => [
            'page/hilos_superfan.json',
            PlaceholderWireSuperfanPage::PAGE,
            [HilosPageRouteParams::HILOS_SUPERFAN_AGENT_ID => 'example-agent'],
        ];
        yield 'hilos_superfans' => ['page/hilos_superfans.json', PlaceholderWireSuperfansPage::PAGE, []];
    }

    /**
     * @param string $sample Sample address of the page's full response
     * @param string $page Page registered in the fixture facade
     * @param array<string, string> $params Route params of the admin subscription
     */
    #[DataProvider('pages')]
    public function testSendsThePageAnswerOfItsWireContractSample(string $sample, string $page, array $params): void
    {
        WireContract::read($sample)->prove([
            'admin' => function (WireContractCase $case) use ($page, $params): void {
                $case->assertSent(WireContractServer::frame($this->pageAnswerFrame($page, new PageRouteParams($params))));
            },
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousRt = Hilos::$rt;
        $this->previousFacade = Hilos::appClass();
        Hilos::$sr = new PlaceholderWirePageRouter();
        Hilos::$rt = null;
        PlaceholderWirePageHilos::initBrowser(new IdentityTestBrowser(1, true));
    }

    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRt;
        $this->previousFacade::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }

        parent::tearDown();
    }

    /**
     * @param string $page Page registered in the fixture facade
     * @param PageRouteParams $params Route params of the admin subscription
     * @return SignalDTO The queued response addressed to the subscriber
     */
    private function pageAnswerFrame(string $page, PageRouteParams $params): SignalDTO
    {
        $acceptKey = 'placeholder-page-reader';
        $pageClass = PlaceholderWirePageHilos::PAGES[$page];
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('placeholder-page-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, $pageClass::SUBSCRIPTION_AGENT_TYPE));

        new $pageClass($agent)->onSubscribe($acceptKey, $params);

        $answer = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() !== SignalTypeConstants::PAGE_RESPONSE) {
                continue;
            }

            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame($acceptKey, $signal->data->targetAcceptKey);
            self::assertNull($answer, 'The subscription must answer with a single page response.');
            $answer = $signal;
        }

        self::assertNotNull($answer);

        return $answer;
    }
}

/** Test-only registrations over the framework's built-in page catalog. */
abstract class PlaceholderWirePageHilos extends Hilos
{
    public const array PAGES = [
        PlaceholderWireDashboardPage::PAGE => PlaceholderWireDashboardPage::class,
        PlaceholderWireBillingPage::PAGE => PlaceholderWireBillingPage::class,
        PlaceholderWireBillingPaymentsPage::PAGE => PlaceholderWireBillingPaymentsPage::class,
        PlaceholderWireBillingProviderPage::PAGE => PlaceholderWireBillingProviderPage::class,
        PlaceholderWireBillingRefundsPage::PAGE => PlaceholderWireBillingRefundsPage::class,
        PlaceholderWireMcpSkillsDashboardPage::PAGE => PlaceholderWireMcpSkillsDashboardPage::class,
        PlaceholderWireMcpSkillsMcpPage::PAGE => PlaceholderWireMcpSkillsMcpPage::class,
        PlaceholderWireMcpSkillsMcpLogsPage::PAGE => PlaceholderWireMcpSkillsMcpLogsPage::class,
        PlaceholderWireMcpSkillsMcpLogsViewPage::PAGE => PlaceholderWireMcpSkillsMcpLogsViewPage::class,
        PlaceholderWireRolesPage::PAGE => PlaceholderWireRolesPage::class,
        PlaceholderWireSilDashboardPage::PAGE => PlaceholderWireSilDashboardPage::class,
        PlaceholderWireSilRequestsPage::PAGE => PlaceholderWireSilRequestsPage::class,
        PlaceholderWireSilUserHistoryPage::PAGE => PlaceholderWireSilUserHistoryPage::class,
        PlaceholderWireSuperfanPage::PAGE => PlaceholderWireSuperfanPage::class,
        PlaceholderWireSuperfansPage::PAGE => PlaceholderWireSuperfansPage::class,
    ];
}

final class PlaceholderWirePageRouter extends SignalRouter
{
    /** @return class-string<Hilos> Facade supplying the fixture's served page routes */
    protected function hilosClass(): string
    {
        return PlaceholderWirePageHilos::class;
    }
}

final class PlaceholderWireDashboardPage extends AbstractHilosDashboardPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireBillingPage extends AbstractHilosBillingPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireBillingPaymentsPage extends AbstractHilosBillingPaymentsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireBillingProviderPage extends AbstractHilosBillingProviderPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireBillingRefundsPage extends AbstractHilosBillingRefundsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireMcpSkillsDashboardPage extends AbstractHilosMcpSkillsDashboardPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireMcpSkillsMcpPage extends AbstractHilosMcpSkillsMcpPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireMcpSkillsMcpLogsPage extends AbstractHilosMcpSkillsMcpLogsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireMcpSkillsMcpLogsViewPage extends AbstractHilosMcpSkillsMcpLogsViewPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireRolesPage extends AbstractHilosRolesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireSilDashboardPage extends AbstractHilosSilDashboardPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireSilRequestsPage extends AbstractHilosSilRequestsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireSilUserHistoryPage extends AbstractHilosSilUserHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class PlaceholderWireSuperfanPage extends AbstractHilosSuperfanPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_SUPERFANS;
}

final class PlaceholderWireSuperfansPage extends AbstractHilosSuperfansPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_SUPERFANS;
}
