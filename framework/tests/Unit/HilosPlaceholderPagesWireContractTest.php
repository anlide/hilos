<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageRouteParams;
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

final class HilosPlaceholderPagesWireContractTest extends PageAnswerWireContractTestCase
{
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

    /** @return class-string<Hilos> Facade registering the placeholder test pages */
    protected function facade(): string
    {
        return PlaceholderWirePageHilos::class;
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
