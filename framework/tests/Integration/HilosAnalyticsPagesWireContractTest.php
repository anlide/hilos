<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Database\Database;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Hilos;
use Hilos\Pages\AbstractHilosAnalyticsPage;
use Hilos\Pages\Analytics\AbstractHilosAnalyticsBrowserSessionPage;
use Hilos\Pages\Analytics\AbstractHilosAnalyticsBrowserSessionsPage;
use Hilos\Pages\Analytics\AbstractHilosAnalyticsPeoplePage;
use Hilos\Pages\Analytics\AbstractHilosAnalyticsPersonPage;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionListTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsPeopleTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/BrowserContextAdminViewModeWireIntegrationTest.php';

/** Prepares the analytics schema and the admin browser before the rollback scope opens. */
abstract class AnalyticsPagesWireEnvironment extends BrowserContextAdminViewModeWireIntegrationEnvironment
{
    private const string ACCEPT_KEY = 'analytics-page-wire';

    private bool $analyticsSchemaPrepared = false;

    protected function prepareIntegrationEnvironment(): void
    {
        parent::prepareIntegrationEnvironment();
        $this->analyticsSchemaPrepared = true;
        self::analyticsSchema(false);

        AnalyticsWireHilos::initBrowser(new AnalyticsWireBrowser());
        Hilos::$table = new AnalyticsWireTables();
        Hilos::$table->configure();
        Hilos::$sr = new AnalyticsWireRouter();
    }

    protected function releaseIntegrationEnvironment(): void
    {
        FixtureCleanup::run(
            function (): void {
                if ($this->analyticsSchemaPrepared) {
                    self::analyticsSchema(true);
                }
            },
            parent::releaseIntegrationEnvironment(...),
        );
    }

    protected function setUpInTransaction(): void
    {
        Database::sql(
            'INSERT INTO hilos_user (id, name, admin, block) VALUES (?, ?, 1, 0), (8, ?, 0, 0)',
            [self::USER_ID, 'Analytics admin', 'Olena Kovalenko'],
        );
        $userAgent = 'Windows NT 10.0 Chrome/128.0 Safari/537.36';
        Database::sql(
            'INSERT INTO hilos_analytics_user_agent (id, sha1_hash, value, created_ts) VALUES (1, UNHEX(SHA1(?)), ?, 100)',
            [$userAgent, $userAgent],
        );
        Database::sql(
            'INSERT INTO hilos_analytics_browser_session
                (id, session_token, user_identity_type, user_identity_value, current_user_agent_id, first_seen_ts, last_seen_ts)
             VALUES (41, ?, ?, ?, 1, ?, ?), (42, ?, NULL, NULL, NULL, ?, ?), (43, ?, NULL, NULL, NULL, ?, ?)',
            [
                'signed-in-browser', 'user_id', '8', 1_735_866_000_000, 1_735_866_600_000,
                'week-browser', 1_735_646_400_000, 1_735_646_400_000,
                'day-browser', 1_735_819_200_000, 1_735_819_200_000,
            ],
        );
    }

    /**
     * @param class-string<AbstractPage> $pageClass Subscribed page
     * @param PageRouteParams $params Requested route
     * @return string Complete encoded reply
     */
    protected function pageAnswer(string $pageClass, PageRouteParams $params): string
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_ANALYTICS));
        $factory = new HilosPageFactory($agent, AnalyticsWireHilos::class);
        $router = new PageSignalRouter($factory, new ActionRouteConfig([]));
        $request = new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $pageClass::PAGE, $params->toArray());

        ExecutionContext::run(new ExecutionFrame(acceptKey: self::ACCEPT_KEY), static function () use ($router, $request, $pageClass): void {
            Hilos::$sr->subscribeToPage($pageClass::PAGE, $request);
            $router->dispatchPageSubscribe($request, '', $pageClass::PAGE);
        });

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return WireContractServer::frame($signal);
    }

    /** @param bool $down Whether to release the shipped analytics schema */
    private static function analyticsSchema(bool $down): void
    {
        $stub = $down ? 'create_hilos_analytics_down.sql' : 'create_hilos_analytics.sql';
        Database::sqlRun((string)file_get_contents(
            dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/' . $stub,
        ));
    }
}

/** Checks the first Analytics replies from the registered admin pages. */
#[IntegrationTest]
final class HilosAnalyticsPagesWireContractTest extends AnalyticsPagesWireEnvironment
{
    /** @return iterable<string, array{string, string, class-string<AbstractPage>, array<string, string>}> Cases and route inputs */
    public static function pageContracts(): iterable
    {
        yield 'overview' => [
            'page/hilos_analytics.json',
            'attendance',
            AnalyticsWireOverviewPage::class,
            // Friday 01:15 UTC is still Thursday in New York.
            [
                HilosPageRouteParams::HILOS_ANALYTICS_TIME_ZONE => 'America/New_York',
                HilosPageRouteParams::HILOS_ANALYTICS_WEEK_START_TS => '1735534800000',
                HilosPageRouteParams::HILOS_ANALYTICS_DAY_START_TS => '1735794000000',
                HilosPageRouteParams::HILOS_ANALYTICS_HOUR_START_TS => '1735866000000',
            ],
        ];
        yield 'browser-session' => [
            'page/hilos_analytics_browser_session.json',
            'signed-in-browser',
            AnalyticsWireBrowserSessionPage::class,
            [HilosPageRouteParams::HILOS_ANALYTICS_BROWSER_SESSION_ID => '41'],
        ];
        yield 'person' => [
            'page/hilos_analytics_person.json',
            'person-with-sessions',
            AnalyticsWirePersonPage::class,
            [HilosPageRouteParams::HILOS_ANALYTICS_PERSON_USER_ID => '8'],
        ];
        yield 'browser-sessions' => [
            'page/hilos_analytics_browser_sessions.json',
            'cold-browser-sessions',
            AnalyticsWireBrowserSessionsPage::class,
            [],
        ];
        yield 'people' => [
            'page/hilos_analytics_people.json',
            'cold-people',
            AnalyticsWirePeoplePage::class,
            [],
        ];
    }

    /**
     * @param string $address Contract address
     * @param string $caseName Case within the contract
     * @param class-string<AbstractPage> $pageClass Subscribed page
     * @param array<string, string> $params Route inputs independent of the sample
     */
    #[DataProvider('pageContracts')]
    public function testSendsAnalyticsPageAnswer(string $address, string $caseName, string $pageClass, array $params): void
    {
        $json = $this->pageAnswer($pageClass, new PageRouteParams($params));
        WireContract::read($address)->prove([
            $caseName => static fn (WireContractCase $case) => $case->assertSent($json),
        ]);
    }
}

abstract class AnalyticsWireHilos extends Hilos
{
    protected const string PAGE_CATALOG = AnalyticsWireCatalog::class;

    protected const array FEATURES = [HilosFeature::ANALYTICS];

    public const array PAGES = [
        AnalyticsWireOverviewPage::PAGE => AnalyticsWireOverviewPage::class,
        AnalyticsWireBrowserSessionPage::PAGE => AnalyticsWireBrowserSessionPage::class,
        AnalyticsWirePersonPage::PAGE => AnalyticsWirePersonPage::class,
        AnalyticsWireBrowserSessionsPage::PAGE => AnalyticsWireBrowserSessionsPage::class,
        AnalyticsWirePeoplePage::PAGE => AnalyticsWirePeoplePage::class,
    ];

    public const array PAGE_TABLES = [
        AnalyticsWireBrowserSessionPage::PAGE => [HilosAnalyticsActionsTable::TABLE => []],
        AnalyticsWirePersonPage::PAGE => [HilosAnalyticsBrowserSessionsTable::TABLE => []],
        AnalyticsWireBrowserSessionsPage::PAGE => [HilosAnalyticsBrowserSessionListTable::TABLE => []],
        AnalyticsWirePeoplePage::PAGE => [HilosAnalyticsPeopleTable::TABLE => []],
    ];
}

final class AnalyticsWireCatalog implements PageCatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Detail page heads enabled by the project */
    public static function pages(): array
    {
        $pages = [];
        foreach ([AnalyticsWireBrowserSessionPage::PAGE, AnalyticsWirePersonPage::PAGE] as $page) {
            $pages[$page] = array_replace(
                HilosPageCatalog::CATALOG[$page],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            );
        }

        return $pages;
    }

    /** @return array Empty project sections */
    public static function dashboardSections(): array
    {
        return [];
    }
}

final class AnalyticsWireBrowser extends BrowserContext
{
    /** @inheritDoc */
    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return ConnectionIdentity::resolved(7);
    }
}

final class AnalyticsWireRouter extends SignalRouter
{
    /** @inheritDoc */
    protected function hilosClass(): string
    {
        return AnalyticsWireHilos::class;
    }
}

final class AnalyticsWireTables extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosAnalyticsActionsTable::TABLE, new HilosAnalyticsActionsTable());
        $this->register(HilosAnalyticsBrowserSessionsTable::TABLE, new HilosAnalyticsBrowserSessionsTable());
        $this->register(HilosAnalyticsBrowserSessionListTable::TABLE, new HilosAnalyticsBrowserSessionListTable());
        $this->register(HilosAnalyticsPeopleTable::TABLE, new HilosAnalyticsPeopleTable());
    }
}

final class AnalyticsWireOverviewPage extends AbstractHilosAnalyticsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS;
}

final class AnalyticsWireBrowserSessionPage extends AbstractHilosAnalyticsBrowserSessionPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS;
}

final class AnalyticsWirePersonPage extends AbstractHilosAnalyticsPersonPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS;
}

final class AnalyticsWireBrowserSessionsPage extends AbstractHilosAnalyticsBrowserSessionsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS;
}

final class AnalyticsWirePeoplePage extends AbstractHilosAnalyticsPeoplePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS;
}
