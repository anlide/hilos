<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Demo\BinanceBtcTracker\Database\Pages\PageCatalog as BinancePageCatalog;
use Demo\Chat\Database\Pages\PageCatalog as ChatPageCatalog;
use Demo\Tasks\Database\Pages\PageCatalog as TasksPageCatalog;
use Demo\EcommerceShop\Constants\PageConstants as EcommercePageConstants;
use Demo\EcommerceShop\Database\Pages\PageCatalog as EcommercePageCatalog;
use Demo\Polls\Database\Pages\PageCatalog as PollsPageCatalog;
use Demo\OnlineTesting\Database\Pages\PageCatalog as OnlineTestingPageCatalog;
use Hilos\Pages\Communications\AbstractHilosCommunicationsChannelFramePage;
use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\Pages\HilosPageCatalog;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Hilos;
use Hilos\I18n\Translation\HilosTranslationCatalog;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationKey;
use Hilos\I18n\Translation\TranslationReader;
use Hilos\I18n\Translation\TranslationTags;
use Hilos\Constants\HilosAgentType;
use Hilos\Cluster\ClusterContext;
use Hilos\Environment\EnvAccessor;
use Hilos\Pages\Maintenance\AbstractHilosMaintenanceNodesPage;
use Hilos\Pages\Status\AbstractHilosStatusPage;
use Hilos\Pages\Status\AbstractHilosStatusComponentsPage;
use Hilos\Pages\Status\AbstractHilosStatusSubscribersPage;
use Hilos\Pages\Legal\AbstractHilosLegalRevisionTextPage;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSignificance;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../demo/chat/backend/Constants/PageConstants.php';
require_once __DIR__ . '/../../../demo/chat/backend/Database/Pages/PageCatalog.php';
require_once __DIR__ . '/../../../demo/binance-btc-tracker/backend/Database/Pages/PageCatalog.php';
require_once __DIR__ . '/../../../demo/tasks/backend/Database/Pages/PageCatalog.php';
require_once __DIR__ . '/../../../demo/ecommerce-shop/backend/Constants/PageConstants.php';
require_once __DIR__ . '/../../../demo/ecommerce-shop/backend/Database/Pages/PageCatalog.php';
require_once __DIR__ . '/../../../demo/polls/backend/Database/Pages/PageCatalog.php';
require_once __DIR__ . '/../../../demo/online-testing/backend/Database/Pages/PageCatalog.php';

/**
 * Unit tests for the page catalog reader: the merge, a page's identity, its breadcrumb, its children.
 *
 * The project half is bound the way a running process binds it - a facade fixture naming its own
 * provider, captured by initBrowser() - because the merge rule is only interesting when there is
 * something to merge, and because a project entry under a framework key is the supported way to
 * rename a section rather than a collision.
 */
final class PageCatalogResolverTest extends TestCase
{
    private ?SignalRouter $previousRouter = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = new PageHeadTestSignalRouter();
    }

    /**
     * Restores the base facade so a later test sees the process as it found it.
     */
    protected function tearDown(): void
    {
        Hilos::initBrowser();
        Hilos::resetBrowser();
        Hilos::$sr = $this->previousRouter;

        parent::tearDown();
    }

    /** Chat, Tasks and Polls adopt the same Legal head: one owner, one breadcrumb, four tabs. */
    public function testLegalOptInHasFourTabsAndKeepsDocumentAndRevisionAsSeparateOwners(): void
    {
        foreach ([ChatLegalPageHeadTestHilos::class, TasksLegalPageHeadTestHilos::class, PollsLegalPageHeadTestHilos::class] as $facade) {
            $this->assertLegalSectionHead($facade);
        }
    }

    /** Tasks preserves the complete Legal entry beside its independent Revision owner. */
    public function testTasksLegalProviderKeepsTheCompleteFrameworkEntry(): void
    {
        self::assertSame(
            array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_LEGAL],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            TasksPageCatalog::pages()[HilosPageConstants::HILOS_LEGAL],
        );
        TasksLegalPageHeadTestHilos::initBrowser();
        self::assertSame(
            HilosPageConstants::HILOS_LEGAL_REVISION,
            PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_LEGAL_REVISION),
        );
    }

    /** Chat, Tasks, and Polls adopt the Document owner and its four pages beside the Legal section. */
    public function testDocumentHeadSharesFourTabsAndKeepsRevisionAsAnIndependentEntity(): void
    {
        $tabs = [
            ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT_SET, 'label' => 'Standard set'],
            ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT_DEVIATIONS, 'label' => 'Deviations'],
            ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT_REVISIONS, 'label' => 'Revisions'],
        ];
        foreach ([
            ChatLegalPageHeadTestHilos::class => ChatPageCatalog::class,
            TasksLegalPageHeadTestHilos::class => TasksPageCatalog::class,
            PollsLegalPageHeadTestHilos::class => PollsPageCatalog::class,
        ] as $facade => $catalog) {
            self::assertSame(
                array_replace(
                    HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_LEGAL_DOCUMENT],
                    [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
                ),
                $catalog::pages()[HilosPageConstants::HILOS_LEGAL_DOCUMENT],
                $facade,
            );
            $facade::initBrowser();
            foreach (array_column($tabs, 'page') as $page) {
                $head = PageCatalogResolver::head($page, new PageRouteParams(['documentKey' => 'terms']));
                self::assertSame(
                    HilosPageConstants::HILOS_LEGAL_DOCUMENT,
                    PageCatalogResolver::rowOwner($page),
                    $facade . ': ' . $page,
                );
                self::assertSame([
                    'page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT,
                    'label' => 'Document',
                    'lead' => 'The standard set, project deviations, and declared revisions.',
                ], $head->pageHeadOwner, $facade . ': ' . $page);
                self::assertSame([
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_LEGAL, 'label' => 'Legal'],
                    ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENTS, 'label' => 'Documents'],
                    ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT, 'label' => 'Document'],
                ], $head->pageBreadcrumb, $facade . ': ' . $page);
                self::assertSame($tabs, $head->pageTabs, $facade . ': ' . $page);
            }
            self::assertSame(
                HilosPageConstants::HILOS_LEGAL_REVISION,
                PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_LEGAL_REVISION),
                $facade,
            );
            $revisionHead = PageCatalogResolver::head(
                HilosPageConstants::HILOS_LEGAL_REVISION,
                new PageRouteParams(['documentKey' => 'terms', 'revisionId' => 'declared']),
            );
            self::assertNotNull($revisionHead, $facade);
        }
        ChatLegalPageHeadTestHilos::initBrowser();
        Hilos::$sr = $this->createStub(SignalRouter::class);
        Hilos::$sr->method('servesPage')->willReturnCallback(
            static fn (string $page): bool => $page !== HilosPageConstants::HILOS_LEGAL_DOCUMENT_DEVIATIONS,
        );
        self::assertSame([$tabs[0], $tabs[1], $tabs[3]],
            PageCatalogResolver::head(HilosPageConstants::HILOS_LEGAL_DOCUMENT, new PageRouteParams([]))->pageTabs);
    }

    /** Production Chat and Tasks providers adopt both pages and filter Text by the exact declaration. */
    public function testRevisionHeadsShareTheirTrailAndFilterTextByTheExactDeclaration(): void
    {
        foreach ([
            ChatLegalPageHeadTestHilos::class => ChatPageCatalog::class,
            TasksLegalPageHeadTestHilos::class => TasksPageCatalog::class,
        ] as $facade => $catalog) {
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_LEGAL_REVISION],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), $catalog::pages()[HilosPageConstants::HILOS_LEGAL_REVISION]);
            $facade::initBrowser();
            $params = new PageRouteParams(['documentKey' => 'terms', 'revisionId' => 'declared']);
            foreach ([HilosPageConstants::HILOS_LEGAL_REVISION, HilosPageConstants::HILOS_LEGAL_REVISION_TEXT] as $page) {
                self::assertSame(HilosPageConstants::HILOS_LEGAL_REVISION, PageCatalogResolver::rowOwner($page));
                $head = PageCatalogResolver::head($page, $params);
                self::assertSame([
                    'page' => HilosPageConstants::HILOS_LEGAL_REVISION,
                    'label' => 'Revision',
                    'lead' => 'The exact text, its changes, and its acceptances.',
                ], $head->pageHeadOwner);
                self::assertSame([
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_LEGAL, 'label' => 'Legal'],
                    ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENTS, 'label' => 'Documents'],
                    ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT, 'label' => 'Document'],
                    ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT_REVISIONS, 'label' => 'Revisions'],
                    ['page' => HilosPageConstants::HILOS_LEGAL_REVISION, 'label' => 'Revision'],
                ], $head->pageBreadcrumb);
                self::assertSame([
                    ['page' => HilosPageConstants::HILOS_LEGAL_REVISION, 'label' => 'Overview'],
                    ['page' => HilosPageConstants::HILOS_LEGAL_REVISION_TEXT, 'label' => 'Text'],
                ], $head->pageTabs);
            }
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_LEGAL_REVISION, 'label' => 'Overview'],
            ], PageCatalogResolver::head(HilosPageConstants::HILOS_LEGAL_REVISION,
                new PageRouteParams(['documentKey' => 'terms', 'revisionId' => 'recorded-only']))->pageTabs);
            self::assertSame(2, count(PageCatalogResolver::head(HilosPageConstants::HILOS_LEGAL_REVISION, $params)->pageTabs));
        }
    }

    /** Polls copies the complete framework Revision entry and opts in only its owner. */
    public function testPollsRevisionProviderKeepsTheCompleteFrameworkEntry(): void
    {
        self::assertSame(array_replace(
            HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_LEGAL_REVISION],
            [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
        ), PollsPageCatalog::pages()[HilosPageConstants::HILOS_LEGAL_REVISION]);
        self::assertArrayNotHasKey(HilosPageConstants::HILOS_LEGAL_REVISION_TEXT, PollsPageCatalog::pages());
    }

    /** Both Polls pages share Revision identity, with Text applicable only to declared revisions. */
    public function testPollsRevisionHeadSharesItsTrailAndFiltersTextByTheExactDeclaration(): void
    {
        PollsLegalPageHeadTestHilos::initBrowser();
        $params = new PageRouteParams(['documentKey' => 'terms', 'revisionId' => 'declared']);
        foreach ([HilosPageConstants::HILOS_LEGAL_REVISION, HilosPageConstants::HILOS_LEGAL_REVISION_TEXT] as $page) {
            self::assertSame(HilosPageConstants::HILOS_LEGAL_REVISION, PageCatalogResolver::rowOwner($page));
            $head = PageCatalogResolver::head($page, $params);
            self::assertSame([
                'page' => HilosPageConstants::HILOS_LEGAL_REVISION,
                'label' => 'Revision',
                'lead' => 'The exact text, its changes, and its acceptances.',
            ], $head->pageHeadOwner);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_LEGAL, 'label' => 'Legal'],
                ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENTS, 'label' => 'Documents'],
                ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT, 'label' => 'Document'],
                ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENT_REVISIONS, 'label' => 'Revisions'],
                ['page' => HilosPageConstants::HILOS_LEGAL_REVISION, 'label' => 'Revision'],
            ], $head->pageBreadcrumb);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_LEGAL_REVISION, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_LEGAL_REVISION_TEXT, 'label' => 'Text'],
            ], $head->pageTabs);
        }
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_LEGAL_REVISION, 'label' => 'Overview'],
        ], PageCatalogResolver::head(HilosPageConstants::HILOS_LEGAL_REVISION,
            new PageRouteParams(['documentKey' => 'terms', 'revisionId' => 'recorded-only']))->pageTabs);
        self::assertCount(2, PageCatalogResolver::head(HilosPageConstants::HILOS_LEGAL_REVISION, $params)->pageTabs);
    }

    /** The framework default keeps the legacy composition: no Legal page carries a head. */
    public function testLegalFrameworkDefaultKeepsItsLegacyHead(): void
    {
        LegacyLegalPageHeadTestHilos::initBrowser();
        foreach ([HilosPageConstants::HILOS_LEGAL, HilosPageConstants::HILOS_LEGAL_DOCUMENTS,
            HilosPageConstants::HILOS_LEGAL_DOCUMENT, HilosPageConstants::HILOS_LEGAL_REVISION,
            HilosPageConstants::HILOS_LEGAL_REVISION_TEXT,
            HilosPageConstants::HILOS_LEGAL_ACCEPTANCES, HilosPageConstants::HILOS_LEGAL_SETTINGS] as $page) {
            self::assertNull(PageCatalogResolver::head($page, new PageRouteParams([])), $page);
        }
    }

    public function testChangeLogTabsFollowCatalogOrderAndStopAtTheTrackedTableEntity(): void
    {
        ChangeLogHeadHilos::initBrowser();
        foreach ([HilosPageConstants::HILOS_CHANGE_LOG, HilosPageConstants::HILOS_CHANGE_LOG_FEED,
            HilosPageConstants::HILOS_CHANGE_LOG_TABLES, HilosPageConstants::HILOS_CHANGE_LOG_NOISY,
            HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE] as $page) {
            $head = PageCatalogResolver::head($page, new PageRouteParams([]));
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_FEED, 'label' => 'Feed'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLES, 'label' => 'Tracked tables'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_NOISY, 'label' => 'Noisy columns'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE, 'label' => 'Archive'],
            ], $head->pageTabs);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Change Log'],
            ], $head->pageBreadcrumb);
        }
        $entity = PageCatalogResolver::head(HilosPageConstants::HILOS_CHANGE_LOG_TABLE, new PageRouteParams([]));
        self::assertNull($entity);
        ChangeLogOverviewOnlyHeadHilos::initBrowser();
        self::assertSame([['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Overview']],
            PageCatalogResolver::head(HilosPageConstants::HILOS_CHANGE_LOG, new PageRouteParams([]))->pageTabs);
    }

    public function testSecurityHeadKeepsItsOrderedTabsAndOAuthProviderBreadcrumb(): void
    {
        SecurityPageHeadTestHilos::initBrowser();
        $securityPages = [
            ['page' => HilosPageConstants::HILOS_SECURITY, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_SECURITY_2FA, 'label' => 'Two-factor'],
            ['page' => HilosPageConstants::HILOS_SECURITY_STEP_UP, 'label' => 'Operations that ask for confirmation'],
            ['page' => HilosPageConstants::HILOS_SECURITY_OAUTH, 'label' => 'OAuth providers'],
            ['page' => HilosPageConstants::HILOS_SECURITY_SIGN_IN_METHODS, 'label' => 'Sign-in methods'],
            ['page' => HilosPageConstants::HILOS_SECURITY_IMPERSONATION, 'label' => 'Impersonation'],
        ];
        $securityBreadcrumb = [
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_SECURITY, 'label' => 'Security Center'],
        ];

        foreach (array_column($securityPages, 'page') as $page) {
            $head = PageCatalogResolver::head($page, new PageRouteParams([]));
            self::assertNotNull($head);
            self::assertSame($securityPages, $head->pageTabs);
            self::assertSame($securityBreadcrumb, $head->pageBreadcrumb);
        }

        $provider = HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER;
        self::assertSame($provider, PageCatalogResolver::rowOwner($provider));
        self::assertSame(
            HilosPageConstants::HILOS_SECURITY_OAUTH,
            HilosPageCatalog::CATALOG[$provider][PageCatalogConstants::CATALOG_ENTRY_PARENT],
        );
        $providerHead = PageCatalogResolver::head($provider, new PageRouteParams(['providerId' => 'github']));
        self::assertNotNull($providerHead);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_SECURITY, 'label' => 'Security Center'],
            ['page' => HilosPageConstants::HILOS_SECURITY_OAUTH, 'label' => 'OAuth providers'],
            ['page' => $provider, 'label' => 'OAuth provider'],
        ], $providerHead->pageBreadcrumb);
        self::assertSame([['page' => $provider, 'label' => 'Overview']], $providerHead->pageTabs);
    }

    public function testSecurityHeadFiltersAnUnservedSectionTab(): void
    {
        SecurityPageHeadTestHilos::initBrowser();
        Hilos::$sr = $this->createStub(SignalRouter::class);
        Hilos::$sr->method('servesPage')->willReturnCallback(
            static fn (string $page): bool => $page !== HilosPageConstants::HILOS_SECURITY_STEP_UP,
        );

        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_SECURITY, new PageRouteParams([]));

        self::assertNotNull($head);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_SECURITY, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_SECURITY_2FA, 'label' => 'Two-factor'],
            ['page' => HilosPageConstants::HILOS_SECURITY_OAUTH, 'label' => 'OAuth providers'],
            ['page' => HilosPageConstants::HILOS_SECURITY_SIGN_IN_METHODS, 'label' => 'Sign-in methods'],
            ['page' => HilosPageConstants::HILOS_SECURITY_IMPERSONATION, 'label' => 'Impersonation'],
        ], $head->pageTabs);
    }

    /** Chat adopts the complete Security section with its six pages. */
    public function testChatAdoptsTheSecuritySectionWithItsSixPages(): void
    {
        $owner = HilosPageConstants::HILOS_SECURITY;
        self::assertSame(
            array_replace(HilosPageCatalog::CATALOG[$owner], [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true]),
            ChatPageCatalog::pages()[$owner],
        );
        self::assertArrayNotHasKey(PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD, HilosPageCatalog::CATALOG[$owner]);
        foreach ([BinancePageCatalog::class, TasksPageCatalog::class, EcommercePageCatalog::class,
            PollsPageCatalog::class, OnlineTestingPageCatalog::class] as $provider) {
            self::assertSame(HilosPageCatalog::CATALOG[$owner], PageCatalogResolver::catalogOf($provider)[$owner]);
        }

        ChatSecurityPageHeadTestHilos::initBrowser();
        $tabs = [
            ['page' => $owner, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_SECURITY_2FA, 'label' => 'Two-factor'],
            ['page' => HilosPageConstants::HILOS_SECURITY_STEP_UP, 'label' => 'Operations that ask for confirmation'],
            ['page' => HilosPageConstants::HILOS_SECURITY_OAUTH, 'label' => 'OAuth providers'],
            ['page' => HilosPageConstants::HILOS_SECURITY_SIGN_IN_METHODS, 'label' => 'Sign-in methods'],
            ['page' => HilosPageConstants::HILOS_SECURITY_IMPERSONATION, 'label' => 'Impersonation'],
        ];
        foreach (array_column($tabs, 'page') as $page) {
            $head = PageCatalogResolver::head($page, new PageRouteParams([]));
            self::assertNotNull($head);
            self::assertSame($tabs, $head->pageTabs);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => $owner, 'label' => 'Security Center'],
            ], $head->pageBreadcrumb);
            self::assertSame($owner, $head->pageHeadOwner['page']);
        }
    }

    /** The actual Chat provider entry adopts its own head without adopting other projects. */
    public function testOnlyChatAdoptsTheOAuthProviderWithItsListAncestorAndSingletonOverview(): void
    {
        $owner = HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER;
        self::assertSame(
            array_replace(HilosPageCatalog::CATALOG[$owner], [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true]),
            ChatPageCatalog::pages()[$owner],
        );
        self::assertArrayNotHasKey(PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD, HilosPageCatalog::CATALOG[$owner]);
        foreach ([BinancePageCatalog::class, TasksPageCatalog::class, EcommercePageCatalog::class,
            PollsPageCatalog::class, OnlineTestingPageCatalog::class] as $provider) {
            self::assertSame(HilosPageCatalog::CATALOG[$owner], PageCatalogResolver::catalogOf($provider)[$owner]);
        }

        ChatSecurityPageHeadTestHilos::initBrowser();
        $head = PageCatalogResolver::head($owner, new PageRouteParams(['providerId' => 'github']));
        self::assertNotNull($head);
        self::assertSame([
            'page' => $owner,
            'label' => 'OAuth provider',
            'lead' => 'A single OAuth provider configuration.',
        ], $head->pageHeadOwner);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_SECURITY, 'label' => 'Security Center'],
            ['page' => HilosPageConstants::HILOS_SECURITY_OAUTH, 'label' => 'OAuth providers'],
            ['page' => $owner, 'label' => 'OAuth provider'],
        ], $head->pageBreadcrumb);
        self::assertSame([['page' => $owner, 'label' => 'Overview']], $head->pageTabs);
    }

    /** The four real Vue and Angular providers keep the section and table owners independent. */
    public function testProjectProvidersAdoptTheChangeLogSectionHeadOnAllFivePages(): void
    {
        self::assertArrayNotHasKey(PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD,
            HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG]);
        ChangeLogDefaultHeadHilos::initBrowser();
        self::assertNull(PageCatalogResolver::head(HilosPageConstants::HILOS_CHANGE_LOG, new PageRouteParams([])));

        foreach ([ChatChangeLogHeadHilos::class, BinanceChangeLogHeadHilos::class,
            PollsChangeLogHeadHilos::class, OnlineTestingChangeLogHeadHilos::class] as $hilos) {
            $hilos::initBrowser();
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[HilosPageConstants::HILOS_CHANGE_LOG]);
            foreach ([HilosPageConstants::HILOS_CHANGE_LOG, HilosPageConstants::HILOS_CHANGE_LOG_FEED,
                HilosPageConstants::HILOS_CHANGE_LOG_TABLES, HilosPageConstants::HILOS_CHANGE_LOG_NOISY,
                HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE] as $page) {
                self::assertSame(HilosPageConstants::HILOS_CHANGE_LOG, PageCatalogResolver::rowOwner($page));
                $head = PageCatalogResolver::head($page, new PageRouteParams([]));
                self::assertNotNull($head);
                self::assertSame([
                    'pageHeadOwner' => [
                        'page' => HilosPageConstants::HILOS_CHANGE_LOG,
                        'label' => 'Change Log',
                        'lead' => 'Who changed what in the tracked tables, and through which action.',
                    ],
                    'pageBreadcrumb' => [
                        ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Change Log'],
                    ],
                    'pageTabs' => [
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Overview'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG_FEED, 'label' => 'Feed'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLES, 'label' => 'Tracked tables'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG_NOISY, 'label' => 'Noisy columns'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE, 'label' => 'Archive'],
                    ],
                    'pageChildren' => [],
                ], $head->toArray());
                self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb($page));
            }
        }

        foreach ([
            PollsChangeLogHeadHilos::class => PollsPageCatalog::class,
            OnlineTestingChangeLogHeadHilos::class => OnlineTestingPageCatalog::class,
        ] as $hilos => $provider) {
            $hilos::initBrowser();
            $tableEntry = array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG_TABLE],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            );
            self::assertSame($tableEntry, $provider::pages()[HilosPageConstants::HILOS_CHANGE_LOG_TABLE]);
            self::assertSame($tableEntry, PageCatalogResolver::catalog()[HilosPageConstants::HILOS_CHANGE_LOG_TABLE]);
            self::assertSame(HilosPageConstants::HILOS_CHANGE_LOG_TABLE,
                PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_CHANGE_LOG_TABLE));
            $tableHead = PageCatalogResolver::head(
                HilosPageConstants::HILOS_CHANGE_LOG_TABLE,
                new PageRouteParams([]),
            );
            self::assertNotNull($tableHead);
            self::assertSame(HilosPageConstants::HILOS_CHANGE_LOG_TABLE, $tableHead->pageHeadOwner['page']);
        }
    }

    /** The real React providers adopt the section and nested table owner separately. */
    public function testReactProvidersAdoptTheChangeLogHeadOnAllFiveOwnerPages(): void
    {
        self::assertArrayNotHasKey(PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD,
            HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG]);
        foreach ([TasksChangeLogHeadHilos::class, EcommerceChangeLogHeadHilos::class] as $hilos) {
            $hilos::initBrowser();
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[HilosPageConstants::HILOS_CHANGE_LOG]);
            foreach ([HilosPageConstants::HILOS_CHANGE_LOG, HilosPageConstants::HILOS_CHANGE_LOG_FEED,
                HilosPageConstants::HILOS_CHANGE_LOG_TABLES, HilosPageConstants::HILOS_CHANGE_LOG_NOISY,
                HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE] as $page) {
                self::assertSame(HilosPageConstants::HILOS_CHANGE_LOG, PageCatalogResolver::rowOwner($page));
                $head = PageCatalogResolver::head($page, new PageRouteParams([]));
                self::assertNotNull($head);
                self::assertSame([
                    'pageHeadOwner' => [
                        'page' => HilosPageConstants::HILOS_CHANGE_LOG,
                        'label' => 'Change Log',
                        'lead' => 'Who changed what in the tracked tables, and through which action.',
                    ],
                    'pageBreadcrumb' => [
                        ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Change Log'],
                    ],
                    'pageTabs' => [
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Overview'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG_FEED, 'label' => 'Feed'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLES, 'label' => 'Tracked tables'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG_NOISY, 'label' => 'Noisy columns'],
                        ['page' => HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE, 'label' => 'Archive'],
                    ],
                    'pageChildren' => [],
                ], $head->toArray());
                self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb($page));
            }
            self::assertSame(HilosPageConstants::HILOS_CHANGE_LOG_TABLE,
                PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_CHANGE_LOG_TABLE));
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG_TABLE],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
                PageCatalogResolver::catalog()[HilosPageConstants::HILOS_CHANGE_LOG_TABLE]);
            $tableHead = PageCatalogResolver::head(
                HilosPageConstants::HILOS_CHANGE_LOG_TABLE,
                new PageRouteParams(['tableId' => 'tracked']),
            );
            self::assertNotNull($tableHead);
            self::assertSame(HilosPageConstants::HILOS_CHANGE_LOG_TABLE, $tableHead->pageHeadOwner['page']);
        }
    }

    /** Missing pages and an inapplicable tab have no links in all adopted project section rows. */
    public function testProjectChangeLogHeadsFilterUnservedAndInapplicableTabs(): void
    {
        foreach ([
            ChatChangeLogPartialHeadHilos::class,
            BinanceChangeLogPartialHeadHilos::class,
            TasksChangeLogPartialHeadHilos::class,
            EcommerceChangeLogPartialHeadHilos::class,
            PollsChangeLogPartialHeadHilos::class,
            OnlineTestingChangeLogPartialHeadHilos::class,
        ] as $hilos) {
            $hilos::initBrowser();
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLES, 'label' => 'Tracked tables'],
            ], PageCatalogResolver::head(HilosPageConstants::HILOS_CHANGE_LOG,
                new PageRouteParams(['variant' => 'disabled']))->pageTabs);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_FEED, 'label' => 'Feed'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLES, 'label' => 'Tracked tables'],
            ], PageCatalogResolver::head(HilosPageConstants::HILOS_CHANGE_LOG,
                new PageRouteParams(['variant' => 'enabled']))->pageTabs);
        }
    }

    public function testTrackedTableRowHasFourTabsOrTwoWithoutAJournalLabelAndStopsTheSectionRow(): void
    {
        foreach ([
            TableEntityHeadHilos::class,
            ChatChangeLogHeadHilos::class,
            BinanceChangeLogHeadHilos::class,
            TasksChangeLogHeadHilos::class,
            EcommerceChangeLogHeadHilos::class,
            PollsChangeLogHeadHilos::class,
            OnlineTestingChangeLogHeadHilos::class,
        ] as $hilos) {
            $hilos::initBrowser();
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG_TABLE],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[HilosPageConstants::HILOS_CHANGE_LOG_TABLE]);
            foreach ([HilosPageConstants::HILOS_CHANGE_LOG_TABLE, HilosPageConstants::HILOS_CHANGE_LOG_TABLE_COLUMNS,
                HilosPageConstants::HILOS_CHANGE_LOG_TABLE_TRIGGERS, HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY] as $page) {
                $head = PageCatalogResolver::head($page, new PageRouteParams(['tableId' => 'tracked']));
                self::assertSame(HilosPageConstants::HILOS_CHANGE_LOG_TABLE, PageCatalogResolver::rowOwner($page));
                self::assertSame(HilosPageConstants::HILOS_CHANGE_LOG_TABLE, $head->pageHeadOwner['page']);
                self::assertSame([
                    ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLE, 'label' => 'Overview'],
                    ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLE_COLUMNS, 'label' => 'Columns'],
                    ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLE_TRIGGERS, 'label' => 'Triggers'],
                    ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY, 'label' => 'History'],
                ], $head->pageTabs);
                self::assertSame([
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_CHANGE_LOG, 'label' => 'Change Log'],
                    ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLES, 'label' => 'Tracked tables'],
                    ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLE, 'label' => 'Tracked table'],
                ], $head->pageBreadcrumb);
            }
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLE, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_CHANGE_LOG_TABLE_TRIGGERS, 'label' => 'Triggers'],
            ], PageCatalogResolver::head(HilosPageConstants::HILOS_CHANGE_LOG_TABLE,
                new PageRouteParams(['tableId' => 'untracked']))->pageTabs);
        }
        foreach ([ChangeLogDefaultHeadHilos::class] as $hilos) {
            $hilos::initBrowser();
            self::assertNull(PageCatalogResolver::head(HilosPageConstants::HILOS_CHANGE_LOG_TABLE, new PageRouteParams(['tableId' => 'tracked'])));
            self::assertSame([
                HilosPageConstants::HILOS_CHANGE_LOG_TABLE_COLUMNS,
                HilosPageConstants::HILOS_CHANGE_LOG_TABLE_TRIGGERS,
                HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY,
            ], array_column(PageCatalogResolver::children(HilosPageConstants::HILOS_CHANGE_LOG_TABLE), 'page'));
        }
    }

    public function testStatusSharesItsCatalogHeadAndOmitsAnUnservedChild(): void
    {
        StatusPageCatalogHilos::initBrowser();
        foreach ([HilosPageConstants::HILOS_STATUS, HilosPageConstants::HILOS_STATUS_COMPONENTS,
            HilosPageConstants::HILOS_STATUS_SUBSCRIBERS] as $page) {
            $head = PageCatalogResolver::head($page, new PageRouteParams([]));
            self::assertSame([
                'page' => HilosPageConstants::HILOS_STATUS, 'label' => 'Status',
                'lead' => 'A public status page: service health, incidents, and planned work.',
            ], $head->pageHeadOwner);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_STATUS, 'label' => 'Status'],
            ], $head->pageBreadcrumb);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_STATUS, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_STATUS_COMPONENTS, 'label' => 'Components'],
                ['page' => HilosPageConstants::HILOS_STATUS_SUBSCRIBERS, 'label' => 'Subscribers'],
            ], $head->pageTabs);
        }
        StatusPageCatalogOverviewOnlyHilos::initBrowser();
        self::assertSame([['page' => HilosPageConstants::HILOS_STATUS, 'label' => 'Overview']],
            PageCatalogResolver::head(HilosPageConstants::HILOS_STATUS, new PageRouteParams([]))->pageTabs);
    }

    public function testProjectEntriesJoinTheFrameworkOnes(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        $catalog = PageCatalogResolver::catalog();

        self::assertArrayHasKey(HilosPageConstants::HILOS_LOGS_KEYS, $catalog);
        self::assertArrayHasKey(PageCatalogResolverTestCatalog::MODERATION, $catalog);
        self::assertSame(
            [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Queue',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Reports waiting for a moderator.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => PageCatalogResolverTestCatalog::MODERATION,
                PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Short queue',
                PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
            ],
            $catalog[PageCatalogResolverTestCatalog::MODERATION_QUEUE],
        );
    }

    public function testAProjectEntryUnderAFrameworkKeyRenamesThatSection(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame(
            [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Languages of the product',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Product copy in every language it ships in.',
            ],
            PageCatalogResolver::identity(HilosPageConstants::HILOS_I18N),
        );
    }

    /**
     * Identity is the entry without its place in the tree: the parent belongs to the breadcrumb,
     * and a page that sends it as its own would put its parent's key on the wire twice.
     */
    public function testIdentityCarriesNoParent(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame(
            [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'By key',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Log volume grouped by log key.',
            ],
            PageCatalogResolver::identity(HilosPageConstants::HILOS_LOGS_KEYS),
        );
    }

    public function testTheRootPageGetsAChainOfOneLink(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame(
            [
                [
                    PageCatalogConstants::WIRE_CRUMB_PAGE => HilosPageConstants::HILOS_DASHBOARD,
                    PageCatalogConstants::WIRE_CRUMB_LABEL => 'Hilos',
                ],
            ],
            PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_DASHBOARD),
        );
    }

    public function testAThirdLevelPageGetsTheWholeChainRootFirst(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame(
            [
                [
                    PageCatalogConstants::WIRE_CRUMB_PAGE => HilosPageConstants::HILOS_DASHBOARD,
                    PageCatalogConstants::WIRE_CRUMB_LABEL => 'Hilos',
                ],
                [
                    PageCatalogConstants::WIRE_CRUMB_PAGE => HilosPageConstants::HILOS_LOGS,
                    PageCatalogConstants::WIRE_CRUMB_LABEL => 'Logs',
                ],
                [
                    PageCatalogConstants::WIRE_CRUMB_PAGE => HilosPageConstants::HILOS_LOGS_KEYS,
                    PageCatalogConstants::WIRE_CRUMB_LABEL => 'By key',
                ],
            ],
            PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_LOGS_KEYS),
        );
    }

    /**
     * A project page reaches the framework root through its own section, which is the whole point
     * of letting a project name a framework key as its parent.
     */
    public function testAProjectPageWalksUpIntoTheFrameworkTree(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame(
            [
                HilosPageConstants::HILOS_DASHBOARD,
                PageCatalogResolverTestCatalog::MODERATION,
                PageCatalogResolverTestCatalog::MODERATION_QUEUE,
            ],
            array_column(
                PageCatalogResolver::breadcrumb(PageCatalogResolverTestCatalog::MODERATION_QUEUE),
                PageCatalogConstants::WIRE_CRUMB_PAGE,
            ),
        );
    }

    public function testTopSectionWalksThroughEntityOwnersToTheDashboard(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        foreach ([
            HilosPageConstants::HILOS_SETTINGS => HilosPageConstants::HILOS_SETTINGS,
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION => HilosPageConstants::HILOS_COMMUNICATIONS,
            HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER => HilosPageConstants::HILOS_SECURITY,
            PageCatalogResolverTestCatalog::MODERATION_QUEUE => PageCatalogResolverTestCatalog::MODERATION,
            HilosPageConstants::HILOS_DASHBOARD => null,
            HilosPageConstants::HILOS_PROFILE_SIGN_IN => null,
            HilosPageConstants::HILOS_SUPERFANS => null,
        ] as $page => $section) {
            self::assertSame($section, PageCatalogResolver::topSection($page), $page);
        }
    }

    /**
     * @return iterable<string, array{class-string<Hilos>, array<string, ?list<array{page: string, label: string}>>}>
     *     Facade and the refusal trail expected per requested page
     */
    public static function refusalTrails(): iterable
    {
        yield 'missing product' => [EcommerceRefusalTrailTestHilos::class, [
            EcommercePageConstants::ADMIN_PRODUCT => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => EcommercePageConstants::ADMIN_PRODUCTS, 'label' => 'Products'],
                ['page' => EcommercePageConstants::ADMIN_PRODUCT, 'label' => 'Product'],
            ],
        ]];
        yield 'stock tab under the product entity' => [EcommerceRefusalTrailTestHilos::class, [
            EcommercePageConstants::ADMIN_PRODUCT_STOCK => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => EcommercePageConstants::ADMIN_PRODUCTS, 'label' => 'Products'],
                ['page' => EcommercePageConstants::ADMIN_PRODUCT_STOCK, 'label' => 'Stock'],
            ],
        ]];
        yield 'catalog branch outside the admin tree' => [RefusalTrailTestHilos::class, [
            RefusalTrailTestCatalog::STOREFRONT_OFFERS => [
                ['page' => RefusalTrailTestCatalog::STOREFRONT, 'label' => 'Storefront'],
                ['page' => RefusalTrailTestCatalog::STOREFRONT_OFFERS, 'label' => 'Offers'],
            ],
        ]];
        yield 'no ancestor, no linked ancestor or no catalog key' => [EcommerceRefusalTrailTestHilos::class, [
            HilosPageConstants::HILOS_DASHBOARD => null,
            HilosPageConstants::HILOS_PROFILE_SIGN_IN => null,
            HilosPageConstants::HILOS_SUPERFANS => null,
        ]];
    }

    /**
     * A refusal names the static trail from its own branch root: the instance branch is left out
     * whole, an explicit empty caption drops its link, and the requested page closes the chain.
     *
     * @param class-string<Hilos> $facade Facade whose provider is merged
     * @param array<string, ?list<array{page: string, label: string}>> $expectations Expected trail per requested page
     */
    #[DataProvider('refusalTrails')]
    public function testARefusalTrailStopsBeforeTheInstanceBranchAndEndsAtTheRequestedPage(string $facade, array $expectations): void
    {
        $facade::initBrowser();

        foreach ($expectations as $page => $trail) {
            self::assertSame($trail, PageCatalogResolver::refusalBreadcrumb($page), $page);
        }
    }

    /**
     * A routed page the catalog does not carry is not an error: the superfans mirror gap answers
     * without identity until its own catalog leaf lands.
     */
    public function testAPageWithoutAnEntryHasNoIdentityAndNoBreadcrumb(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertNull(PageCatalogResolver::identity(HilosPageConstants::HILOS_SUPERFANS));
        self::assertSame([], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_SUPERFANS));
    }

    public function testASectionListsItsChildrenInCatalogOrder(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame(
            [
                HilosPageConstants::HILOS_LOGS_KEYS,
                HilosPageConstants::HILOS_LOGS_WORKERS,
                HilosPageConstants::HILOS_LOGS_ROTATIONS,
                HilosPageConstants::HILOS_LOGS_SETTINGS,
                HilosPageConstants::HILOS_LOGS_VIEW,
            ],
            array_column(
                PageCatalogResolver::children(HilosPageConstants::HILOS_LOGS),
                PageCatalogConstants::WIRE_CHILD_PAGE,
            ),
        );
    }

    /**
     * A card carries the identity of the page it points at, the same shape a dashboard card
     * travels in - so a port renders both from one template.
     */
    public function testAChildCarriesItsOwnIdentityBesideItsKey(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame(
            [
                PageCatalogConstants::WIRE_CHILD_PAGE => HilosPageConstants::HILOS_LOGS_KEYS,
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'By key',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Log volume grouped by log key.',
            ],
            PageCatalogResolver::children(HilosPageConstants::HILOS_LOGS)[0],
        );
    }

    public function testALeafHasNoChildren(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame([], PageCatalogResolver::children(HilosPageConstants::HILOS_LOGS_KEYS));
    }

    /**
     * A page with no entry answers the same empty list as a leaf: having no children and being
     * outside the catalog look alike to the frontend, and neither is an error.
     */
    public function testAPageWithoutAnEntryHasNoChildren(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame([], PageCatalogResolver::children(HilosPageConstants::HILOS_SUPERFANS));
    }

    /**
     * A project page naming a framework key as its parent shows up among that page's children,
     * which is how a project's screen reaches the panel as a card rather than as a second-class
     * link somewhere else.
     */
    public function testAProjectPageIsAChildOfTheFrameworkPageItNames(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertContains(
            PageCatalogResolverTestCatalog::MODERATION,
            array_column(
                PageCatalogResolver::children(HilosPageConstants::HILOS_DASHBOARD),
                PageCatalogConstants::WIRE_CHILD_PAGE,
            ),
        );
    }

    public function testNodePagesShareTheirOwnHeadAndOrderedTabs(): void
    {
        DaemonPageHeadTestHilos::initBrowser();
        $params = new PageRouteParams(['nodeId' => 'node /?#']);
        $expected = [
            'pageHeadOwner' => [
                'page' => HilosPageConstants::HILOS_DAEMON_NODE,
                'label' => 'Node',
                'lead' => 'One node: processor, memory, environment summary, and maintenance.',
            ],
            'pageBreadcrumb' => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_DAEMON, 'label' => 'Daemon'],
                ['page' => HilosPageConstants::HILOS_DAEMON_NODE, 'label' => 'Node'],
            ],
            'pageTabs' => [
                ['page' => HilosPageConstants::HILOS_DAEMON_NODE, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_DAEMON_WORKERS, 'label' => 'Workers'],
                ['page' => HilosPageConstants::HILOS_DAEMON_AGENTS, 'label' => 'Agents'],
                ['page' => HilosPageConstants::HILOS_DAEMON_CRON, 'label' => 'Cron'],
                ['page' => HilosPageConstants::HILOS_DAEMON_WEBSOCKETS, 'label' => 'WebSockets'],
                ['page' => HilosPageConstants::HILOS_DAEMON_HTTP_SERVER, 'label' => 'HTTP'],
                ['page' => HilosPageConstants::HILOS_DAEMON_ENV, 'label' => 'Environment'],
                ['page' => HilosPageConstants::HILOS_DAEMON_ENV_ORPHANS, 'label' => 'Env orphans'],
            ],
            'pageChildren' => [],
        ];
        foreach ([
            HilosPageConstants::HILOS_DAEMON_NODE,
            HilosPageConstants::HILOS_DAEMON_WORKERS,
            HilosPageConstants::HILOS_DAEMON_AGENTS,
            HilosPageConstants::HILOS_DAEMON_CRON,
            HilosPageConstants::HILOS_DAEMON_WEBSOCKETS,
            HilosPageConstants::HILOS_DAEMON_HTTP_SERVER,
            HilosPageConstants::HILOS_DAEMON_ENV,
            HilosPageConstants::HILOS_DAEMON_ENV_ORPHANS,
        ] as $page) {
            self::assertSame($expected, PageCatalogResolver::head($page, $params)?->toArray(), $page);
            self::assertSame(HilosPageConstants::HILOS_DAEMON_NODE, PageCatalogResolver::rowOwner($page));
        }
        foreach ([HilosPageConstants::HILOS_DAEMON, HilosPageConstants::HILOS_DAEMON_PLACEMENT,
            HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH] as $page) {
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_DAEMON, 'label' => 'Daemon',
                    'lead' => 'Nodes and their processes, with agent placement across them.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_DAEMON, 'label' => 'Daemon'],
                ],
                'pageTabs' => [
                    ['page' => HilosPageConstants::HILOS_DAEMON, 'label' => 'Overview'],
                    ['page' => HilosPageConstants::HILOS_DAEMON_PLACEMENT, 'label' => 'Agent placement'],
                    ['page' => HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH, 'label' => 'Env mismatch'],
                ],
                'pageChildren' => [],
            ], PageCatalogResolver::head($page, $params)?->toArray());
        }
        self::assertSame(HilosPageConstants::HILOS_DAEMON, PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH));
    }

    /** A project without adoption keeps both user owners on the legacy presentation. */
    public function testUserEntityAndItsChildrenStayLegacyWithoutAProjectOptIn(): void
    {
        UserPageHeadTestHilos::initBrowser();
        self::assertSame(HilosPageConstants::HILOS_USERS, PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_USERS));
        self::assertNull(PageCatalogResolver::head(HilosPageConstants::HILOS_USERS, new PageRouteParams([])));
        foreach ([
            HilosPageConstants::HILOS_USER,
            HilosPageConstants::HILOS_USER_ROLES,
            HilosPageConstants::HILOS_USER_ACCESS,
            HilosPageConstants::HILOS_USER_SESSIONS,
        ] as $page) {
            self::assertSame(HilosPageConstants::HILOS_USER, PageCatalogResolver::rowOwner($page));
            self::assertNull(PageCatalogResolver::head($page, new PageRouteParams(['userId' => '42'])));
        }
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Users'],
            ['page' => HilosPageConstants::HILOS_USER, 'label' => 'User'],
        ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_USER));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Users'],
            ['page' => HilosPageConstants::HILOS_USER, 'label' => 'User'],
            ['page' => HilosPageConstants::HILOS_USER_ROLES, 'label' => 'User roles'],
        ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_USER_ROLES));
    }

    /** Both real Vue providers adopt the Users and User heads with only served pages. */
    public function testVueProvidersAdoptTheUsersAndUserHeadsWithOnlyOverviewServed(): void
    {
        foreach ([ChatUserPageHeadTestHilos::class, BinanceUserPageHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_USERS],
                [
                    PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Users',
                    PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
                ],
            ), PageCatalogResolver::catalog()[HilosPageConstants::HILOS_USERS]);
            self::assertSame(HilosPageConstants::HILOS_USERS, PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_USERS));
            $usersHead = PageCatalogResolver::head(HilosPageConstants::HILOS_USERS, new PageRouteParams([]));
            self::assertNotNull($usersHead);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_USERS,
                    'label' => 'Users',
                    'lead' => 'Application users and panel operators: presence, roles, and access.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Users'],
                ],
                'pageTabs' => [['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $usersHead->toArray());

            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_USER],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[HilosPageConstants::HILOS_USER]);
            self::assertSame(HilosPageConstants::HILOS_USER, PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_USER));
            $head = PageCatalogResolver::head(HilosPageConstants::HILOS_USER, new PageRouteParams(['userId' => '42']));
            self::assertNotNull($head);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_USER,
                    'label' => 'User',
                    'lead' => 'A single user: profile, presence, and account actions.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Users'],
                    ['page' => HilosPageConstants::HILOS_USER, 'label' => 'User'],
                ],
                'pageTabs' => [['page' => HilosPageConstants::HILOS_USER, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $head->toArray());
            self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_USER));
        }
    }

    /** Both real Vue providers adopt all served Logs tabs without changing the framework default. */
    public function testVueProvidersAdoptTheSameLogsHeadOnAllSixPages(): void
    {
        foreach ([ChatLogsPageHeadTestHilos::class, BinanceLogsPageHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_LOGS],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[HilosPageConstants::HILOS_LOGS]);
            foreach ([
                HilosPageConstants::HILOS_LOGS,
                HilosPageConstants::HILOS_LOGS_KEYS,
                HilosPageConstants::HILOS_LOGS_WORKERS,
                HilosPageConstants::HILOS_LOGS_ROTATIONS,
                HilosPageConstants::HILOS_LOGS_SETTINGS,
                HilosPageConstants::HILOS_LOGS_VIEW,
            ] as $page) {
                self::assertSame(HilosPageConstants::HILOS_LOGS, PageCatalogResolver::rowOwner($page));
                $head = PageCatalogResolver::head($page, new PageRouteParams([
                    'state' => 'due', 'nodeId' => 'node-2', 'source' => 'live',
                    'stream' => 'worker-0.log', 'anchor' => '1792836000123',
                ]));
                self::assertNotNull($head);
                self::assertSame([
                    'pageHeadOwner' => [
                        'page' => HilosPageConstants::HILOS_LOGS,
                        'label' => 'Logs',
                        'lead' => 'Rotation stats, log keys, workers, and the viewer.',
                    ],
                    'pageBreadcrumb' => [
                        ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                        ['page' => HilosPageConstants::HILOS_LOGS, 'label' => 'Logs'],
                    ],
                    'pageTabs' => [
                        ['page' => HilosPageConstants::HILOS_LOGS, 'label' => 'Overview'],
                        ['page' => HilosPageConstants::HILOS_LOGS_KEYS, 'label' => 'By key'],
                        ['page' => HilosPageConstants::HILOS_LOGS_WORKERS, 'label' => 'By worker'],
                        ['page' => HilosPageConstants::HILOS_LOGS_ROTATIONS, 'label' => 'Rotations'],
                        ['page' => HilosPageConstants::HILOS_LOGS_SETTINGS, 'label' => 'Settings'],
                        ['page' => HilosPageConstants::HILOS_LOGS_VIEW, 'label' => 'Viewer'],
                    ],
                    'pageChildren' => [],
                ], $head->toArray());
                self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb($page));
            }
        }
    }

    /** A project serving only Logs Overview gets no links to absent child pages. */
    public function testVueLogsHeadFiltersUnservedTabs(): void
    {
        foreach ([ChatLogsOverviewHeadTestHilos::class, BinanceLogsOverviewHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            $head = PageCatalogResolver::head(HilosPageConstants::HILOS_LOGS, new PageRouteParams([]));
            self::assertNotNull($head);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_LOGS,
                    'label' => 'Logs',
                    'lead' => 'Rotation stats, log keys, workers, and the viewer.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_LOGS, 'label' => 'Logs'],
                ],
                'pageTabs' => [['page' => HilosPageConstants::HILOS_LOGS, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $head->toArray());
        }
    }

    /** Without project adoption the framework keeps the tab in the legacy breadcrumb. */
    public function testLogsStayLegacyInTheDefaultProvider(): void
    {
        LogsPageHeadTestHilos::initBrowser();
        foreach ([
            HilosPageConstants::HILOS_LOGS,
            HilosPageConstants::HILOS_LOGS_KEYS,
            HilosPageConstants::HILOS_LOGS_WORKERS,
            HilosPageConstants::HILOS_LOGS_ROTATIONS,
            HilosPageConstants::HILOS_LOGS_SETTINGS,
            HilosPageConstants::HILOS_LOGS_VIEW,
        ] as $page) {
            self::assertNull(PageCatalogResolver::head($page, new PageRouteParams([])));
        }
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_LOGS, 'label' => 'Logs'],
            ['page' => HilosPageConstants::HILOS_LOGS_KEYS, 'label' => 'By key'],
        ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_LOGS_KEYS));
    }

    /** Chat and Binance adopt Appearance; the framework facade and the other four providers stay legacy. */
    public function testVueProvidersAdoptTheAppearanceHeadWithOnlyOverviewServed(): void
    {
        AppearancePageHeadTestHilos::initBrowser();
        self::assertNull(PageCatalogResolver::head(HilosPageConstants::HILOS_APPEARANCE, new PageRouteParams([])));
        foreach ([
            TasksPageCatalog::class,
            EcommercePageCatalog::class,
            PollsPageCatalog::class,
            OnlineTestingPageCatalog::class,
        ] as $provider) {
            self::assertArrayNotHasKey(HilosPageConstants::HILOS_APPEARANCE, $provider::pages());
        }

        foreach ([ChatAppearancePageHeadTestHilos::class, BinanceAppearancePageHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_APPEARANCE],
                [
                    PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Appearance',
                    PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
                ],
            ), PageCatalogResolver::catalog()[HilosPageConstants::HILOS_APPEARANCE]);
            self::assertSame(
                HilosPageConstants::HILOS_APPEARANCE,
                PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_APPEARANCE),
            );
            $head = PageCatalogResolver::head(HilosPageConstants::HILOS_APPEARANCE, new PageRouteParams([]));
            self::assertNotNull($head);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_APPEARANCE,
                    'label' => 'Appearance',
                    'lead' => 'Theme switching and the default theme.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_APPEARANCE, 'label' => 'Appearance'],
                ],
                'pageTabs' => [['page' => HilosPageConstants::HILOS_APPEARANCE, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $head->toArray());
            self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_APPEARANCE));
            self::assertSame([], PageCatalogResolver::children(HilosPageConstants::HILOS_APPEARANCE));
        }
    }

    /** Chat, Binance and both React providers adopt Backups; Angular stays legacy. */
    public function testVueAndReactProvidersAdoptTheBackupsHeadWithOnlyOverviewServed(): void
    {
        BackupsPageHeadTestHilos::initBrowser();
        self::assertNull(PageCatalogResolver::head(HilosPageConstants::HILOS_BACKUP, new PageRouteParams([])));
        foreach ([PollsPageCatalog::class, OnlineTestingPageCatalog::class] as $provider) {
            self::assertArrayNotHasKey(HilosPageConstants::HILOS_BACKUP, $provider::pages());
        }

        foreach ([
            ChatBackupsPageHeadTestHilos::class,
            BinanceBackupsPageHeadTestHilos::class,
            TasksBackupsPageHeadTestHilos::class,
            EcommerceBackupsPageHeadTestHilos::class,
        ] as $hilos) {
            $hilos::initBrowser();
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_BACKUP],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[HilosPageConstants::HILOS_BACKUP]);
            self::assertSame(HilosPageConstants::HILOS_BACKUP,
                PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_BACKUP));
            $head = PageCatalogResolver::head(HilosPageConstants::HILOS_BACKUP, new PageRouteParams([]));
            self::assertNotNull($head);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_BACKUP,
                    'label' => 'Backups',
                    'lead' => 'Database and file backup jobs and their history.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_BACKUP, 'label' => 'Backups'],
                ],
                'pageTabs' => [['page' => HilosPageConstants::HILOS_BACKUP, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $head->toArray());
            self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_BACKUP));
            self::assertSame([], PageCatalogResolver::children(HilosPageConstants::HILOS_BACKUP));
        }
    }

    /** Future children share the user owner and follow catalog order regardless of registration order. */
    public function testServedUserTabsShareTheSameHeadInBothVueProviders(): void
    {
        foreach ([ChatUserTabsPageHeadTestHilos::class, BinanceUserTabsPageHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            foreach ([
                HilosPageConstants::HILOS_USER,
                HilosPageConstants::HILOS_USER_ROLES,
                HilosPageConstants::HILOS_USER_ACCESS,
                HilosPageConstants::HILOS_USER_SESSIONS,
            ] as $page) {
                self::assertSame(HilosPageConstants::HILOS_USER, PageCatalogResolver::rowOwner($page));
                $head = PageCatalogResolver::head($page, new PageRouteParams(['userId' => '42']));
                self::assertNotNull($head);
                self::assertSame([
                    'pageHeadOwner' => [
                        'page' => HilosPageConstants::HILOS_USER,
                        'label' => 'User',
                        'lead' => 'A single user: profile, presence, and account actions.',
                    ],
                    'pageBreadcrumb' => [
                        ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                        ['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Users'],
                        ['page' => HilosPageConstants::HILOS_USER, 'label' => 'User'],
                    ],
                    'pageTabs' => [
                        ['page' => HilosPageConstants::HILOS_USER, 'label' => 'Overview'],
                        ['page' => HilosPageConstants::HILOS_USER_ROLES, 'label' => 'Roles'],
                        ['page' => HilosPageConstants::HILOS_USER_ACCESS, 'label' => 'Access'],
                        ['page' => HilosPageConstants::HILOS_USER_SESSIONS, 'label' => 'Sessions'],
                    ],
                    'pageChildren' => [],
                ], $head->toArray());
                self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb($page));
            }
        }
    }

    public function testOverviewAndCircleShareTheExactMaintenanceHead(): void
    {
        MaintenancePageHeadTestHilos::initBrowser();

        self::assertSame([
            'label' => 'Circle',
            'lead' => 'Who will check the system after an operation.',
        ], PageCatalogResolver::identity(HilosPageConstants::HILOS_MAINTENANCE_CIRCLE));
        self::assertSame([
            'label' => 'Words',
            'lead' => 'The words used to announce maintenance.',
        ], PageCatalogResolver::identity(HilosPageConstants::HILOS_MAINTENANCE_WORDS));
        $heads = [];
        foreach ([
            HilosPageConstants::HILOS_MAINTENANCE,
            HilosPageConstants::HILOS_MAINTENANCE_CIRCLE,
            HilosPageConstants::HILOS_MAINTENANCE_WORDS,
        ] as $page) {
            self::assertSame(HilosPageConstants::HILOS_MAINTENANCE, PageCatalogResolver::rowOwner($page));
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_MAINTENANCE, 'label' => 'Maintenance'],
            ], PageCatalogResolver::breadcrumb($page));
            $head = PageCatalogResolver::head($page, new PageRouteParams([]));
            self::assertNotNull($head);
            $heads[] = $head;
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_MAINTENANCE,
                    'label' => 'Maintenance',
                    'lead' => 'Node freeze under a destructive operation and manual maintenance: '
                        . 'its state, the verifier circle, closing the system to visitors, and the way out of the window.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_MAINTENANCE, 'label' => 'Maintenance'],
                ],
                'pageTabs' => [
                    ['page' => HilosPageConstants::HILOS_MAINTENANCE, 'label' => 'Overview'],
                    ['page' => HilosPageConstants::HILOS_MAINTENANCE_CIRCLE, 'label' => 'Circle'],
                    ['page' => HilosPageConstants::HILOS_MAINTENANCE_WORDS, 'label' => 'Words'],
                ],
                'pageChildren' => [],
            ], $head->toArray());
        }
        self::assertNotSame($heads[0], $heads[1]);
        self::assertNotSame($heads[1], $heads[2]);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_MAINTENANCE_CIRCLE,
                'label' => 'Circle', 'lead' => 'Who will check the system after an operation.'],
            ['page' => HilosPageConstants::HILOS_MAINTENANCE_WORDS,
                'label' => 'Words', 'lead' => 'The words used to announce maintenance.'],
            ['page' => HilosPageConstants::HILOS_MAINTENANCE_NODES,
                'label' => 'Nodes', 'lead' => 'Maintenance reports from the cluster nodes.'],
        ], PageCatalogResolver::children(HilosPageConstants::HILOS_MAINTENANCE));
        self::assertSame([], PageCatalogResolver::children(HilosPageConstants::HILOS_MAINTENANCE_CIRCLE));
        self::assertSame([], PageCatalogResolver::children(HilosPageConstants::HILOS_MAINTENANCE_WORDS));
    }

    public function testNodesIsAClusterOnlyTabOnEveryMaintenancePage(): void
    {
        $previousCluster = Hilos::$cluster;
        $previousEnv = Hilos::$env;
        $previousEnabled = getenv('CLUSTER_ENABLED');
        try {
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = new ClusterContext();
            MaintenanceNodesHeadTestHilos::initBrowser();
            foreach ([false, true] as $cluster) {
                putenv('CLUSTER_ENABLED=' . ($cluster ? 'true' : 'false'));
                $tabs = [
                    ['page' => HilosPageConstants::HILOS_MAINTENANCE, 'label' => 'Overview'],
                    ['page' => HilosPageConstants::HILOS_MAINTENANCE_CIRCLE, 'label' => 'Circle'],
                    ['page' => HilosPageConstants::HILOS_MAINTENANCE_WORDS, 'label' => 'Words'],
                ];
                if ($cluster) {
                    $tabs[] = ['page' => HilosPageConstants::HILOS_MAINTENANCE_NODES, 'label' => 'Nodes'];
                }
                foreach ([HilosPageConstants::HILOS_MAINTENANCE, HilosPageConstants::HILOS_MAINTENANCE_CIRCLE,
                    HilosPageConstants::HILOS_MAINTENANCE_WORDS, HilosPageConstants::HILOS_MAINTENANCE_NODES] as $page) {
                    self::assertSame(HilosPageConstants::HILOS_MAINTENANCE, PageCatalogResolver::rowOwner($page));
                    $head = PageCatalogResolver::head($page, new PageRouteParams([]));
                    self::assertNotNull($head);
                    self::assertSame($tabs, $head->pageTabs);
                    self::assertSame([
                        ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                        ['page' => HilosPageConstants::HILOS_MAINTENANCE, 'label' => 'Maintenance'],
                    ], $head->pageBreadcrumb);
                }
            }
        } finally {
            Hilos::$cluster = $previousCluster;
            Hilos::$env = $previousEnv;
            putenv($previousEnabled === false ? 'CLUSTER_ENABLED' : 'CLUSTER_ENABLED=' . $previousEnabled);
        }
    }

    public function testAnUnregisteredCircleDoesNotBecomeAMaintenanceTab(): void
    {
        MaintenanceOverviewHeadTestHilos::initBrowser();
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_MAINTENANCE, new PageRouteParams([]));

        self::assertNotNull($head);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_MAINTENANCE, 'label' => 'Overview'],
        ], $head->pageTabs);
        self::assertSame([], $head->toArray()['pageChildren']);
    }

    /** Settings uses the framework section head with only its Overview tab. */
    public function testSettingsAdoptsOnlyTheOverviewFromTheFrameworkCatalog(): void
    {
        SettingsPageHeadTestHilos::initBrowser();
        self::assertSame(HilosPageConstants::HILOS_SETTINGS, PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_SETTINGS));
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_SETTINGS, new PageRouteParams([]));

        self::assertNotNull($head);
        self::assertSame([
            'pageHeadOwner' => [
                'page' => HilosPageConstants::HILOS_SETTINGS,
                'label' => 'Settings',
                'lead' => 'Application setting catalog: catalog defaults, overrides, and references.',
            ],
            'pageBreadcrumb' => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_SETTINGS, 'label' => 'Settings'],
            ],
            'pageTabs' => [
                ['page' => HilosPageConstants::HILOS_SETTINGS, 'label' => 'Overview'],
            ],
            'pageChildren' => [],
        ], $head->toArray());
        self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_SETTINGS));
    }

    public function testAnalyticsSharesItsListHeadsAndKeepsBothEntityHeadsLegacy(): void
    {
        AnalyticsPageHeadTestHilos::initBrowser();
        $params = new PageRouteParams([]);
        self::assertSame([
            'pageHeadOwner' => [
                'page' => HilosPageConstants::HILOS_ANALYTICS,
                'label' => 'Analytics',
                'lead' => 'What a browser session did, in order, and which sessions a person signed into.',
            ],
            'pageBreadcrumb' => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
            ],
            'pageTabs' => [
                ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, 'label' => 'Browser sessions'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_PEOPLE, 'label' => 'People'],
            ],
            'pageChildren' => [],
        ], PageCatalogResolver::head(HilosPageConstants::HILOS_ANALYTICS, $params)?->toArray());
        self::assertSame(
            PageCatalogResolver::head(HilosPageConstants::HILOS_ANALYTICS, $params)?->toArray(),
            PageCatalogResolver::head(HilosPageConstants::HILOS_ANALYTICS_PEOPLE, $params)?->toArray(),
        );
        self::assertSame(
            PageCatalogResolver::head(HilosPageConstants::HILOS_ANALYTICS, $params)?->toArray(),
            PageCatalogResolver::head(HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, $params)?->toArray(),
        );
        foreach ([
            HilosPageConstants::HILOS_ANALYTICS_PERSON => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_PEOPLE, 'label' => 'People'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_PERSON, 'label' => 'Person'],
            ],
            HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, 'label' => 'Browser sessions'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION, 'label' => 'Browser session'],
            ],
        ] as $page => $breadcrumb) {
            self::assertSame($page, PageCatalogResolver::rowOwner($page));
            self::assertNull(PageCatalogResolver::head($page, $params));
            self::assertSame($breadcrumb, PageCatalogResolver::breadcrumb($page));
        }
    }

    /** A project serving only Overview keeps the list tabs out through the normal eligibility check. */
    public function testUnservedAnalyticsListsDoNotBecomeTabsOrCards(): void
    {
        AnalyticsOverviewOnlyHeadTestHilos::initBrowser();
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_ANALYTICS, new PageRouteParams([]));
        self::assertNotNull($head);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Overview'],
        ], $head->pageTabs);
        self::assertSame([], $head->toArray()['pageChildren']);
    }

    /** React Analytics pages share only their registered navigation. */
    public function testReactAnalyticsOverviewBrowserSessionsAndPeopleShareOnlyEligibleNavigation(): void
    {
        foreach ([TasksAnalyticsPageHeadTestHilos::class, EcommerceAnalyticsPageHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            self::assertArrayHasKey(HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, $hilos::PAGES);

            $params = new PageRouteParams([]);
            $overviewPage = HilosPageConstants::HILOS_ANALYTICS;
            $sessionsPage = HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS;
            $peoplePage = HilosPageConstants::HILOS_ANALYTICS_PEOPLE;
            $overviewHead = PageCatalogResolver::head($overviewPage, $params);
            self::assertNotNull($overviewHead);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => $overviewPage,
                    'label' => 'Analytics',
                    'lead' => 'What a browser session did, in order, and which sessions a person signed into.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => $overviewPage, 'label' => 'Analytics'],
                ],
                'pageTabs' => [
                    ['page' => $overviewPage, 'label' => 'Overview'],
                    ['page' => $sessionsPage, 'label' => 'Browser sessions'],
                    ['page' => $peoplePage, 'label' => 'People'],
                ],
                'pageChildren' => [],
            ], $overviewHead->toArray());
            self::assertSame(
                $overviewHead->toArray(),
                PageCatalogResolver::head($sessionsPage, $params)?->toArray(),
            );
            self::assertSame(
                $overviewHead->toArray(),
                PageCatalogResolver::head($peoplePage, $params)?->toArray(),
            );
            self::assertSame($overviewPage, PageCatalogResolver::rowOwner($overviewPage));
            self::assertSame($overviewPage, PageCatalogResolver::rowOwner($sessionsPage));
            self::assertSame($overviewPage, PageCatalogResolver::rowOwner($peoplePage));
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => $overviewPage, 'label' => 'Analytics'],
                ['page' => $peoplePage, 'label' => 'People'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_PERSON, 'label' => 'Person'],
            ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_ANALYTICS_PERSON));
        }
    }

    /** Vue opts both Analytics entities into their own Overview-only heads. */
    public function testVueProvidersAdoptBothAnalyticsEntityHeadsWithOnlyOverview(): void
    {
        foreach ([ChatAnalyticsPageHeadTestHilos::class, BinanceAnalyticsPageHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            $page = HilosPageConstants::HILOS_ANALYTICS_PERSON;
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[$page],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[$page]);
            self::assertSame($page, PageCatalogResolver::rowOwner($page));
            $head = PageCatalogResolver::head($page, new PageRouteParams(['userId' => '42']));
            self::assertNotNull($head);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_ANALYTICS_PERSON,
                    'label' => 'Person',
                    'lead' => 'Browser sessions where this person signed in last. '
                        . 'Other people may have performed actions in the same browser.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS_PEOPLE, 'label' => 'People'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS_PERSON, 'label' => 'Person'],
                ],
                'pageTabs' => [['page' => HilosPageConstants::HILOS_ANALYTICS_PERSON, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $head->toArray());
            self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb($page));
            $sessionPage = HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION;
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[$sessionPage],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[$sessionPage]);
            self::assertSame($sessionPage, PageCatalogResolver::rowOwner($sessionPage));
            $sessionHead = PageCatalogResolver::head(
                $sessionPage,
                new PageRouteParams(['browserSessionId' => '58']),
            );
            self::assertNotNull($sessionHead);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => $sessionPage,
                    'label' => 'Browser session',
                    'lead' => 'Actions recorded in one browser session, in source-time order.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, 'label' => 'Browser sessions'],
                    ['page' => $sessionPage, 'label' => 'Browser session'],
                ],
                'pageTabs' => [['page' => $sessionPage, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $sessionHead->toArray());
            self::assertSame($sessionHead->pageBreadcrumb, PageCatalogResolver::breadcrumb($sessionPage));
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, 'label' => 'Browser sessions'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION, 'label' => 'Browser session'],
            ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION));
        }
    }

    /** React opts both Analytics entities into their own Overview-only heads. */
    public function testReactProvidersAdoptBothAnalyticsEntityHeadsWithOnlyOverview(): void
    {
        foreach ([TasksAnalyticsPageHeadTestHilos::class, EcommerceAnalyticsPageHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            $page = HilosPageConstants::HILOS_ANALYTICS_PERSON;
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[$page],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[$page]);
            self::assertSame($page, PageCatalogResolver::rowOwner($page));
            $head = PageCatalogResolver::head($page, new PageRouteParams(['userId' => '42']));
            self::assertNotNull($head);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_ANALYTICS_PERSON,
                    'label' => 'Person',
                    'lead' => 'Browser sessions where this person signed in last. '
                        . 'Other people may have performed actions in the same browser.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS_PEOPLE, 'label' => 'People'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS_PERSON, 'label' => 'Person'],
                ],
                'pageTabs' => [['page' => HilosPageConstants::HILOS_ANALYTICS_PERSON, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $head->toArray());
            self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb($page));
            $sessionPage = HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION;
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[$sessionPage],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[$sessionPage]);
            self::assertSame($sessionPage, PageCatalogResolver::rowOwner($sessionPage));
            $sessionHead = PageCatalogResolver::head(
                $sessionPage,
                new PageRouteParams(['browserSessionId' => '58']),
            );
            self::assertNotNull($sessionHead);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => $sessionPage,
                    'label' => 'Browser session',
                    'lead' => 'Actions recorded in one browser session, in source-time order.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, 'label' => 'Browser sessions'],
                    ['page' => $sessionPage, 'label' => 'Browser session'],
                ],
                'pageTabs' => [['page' => $sessionPage, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $sessionHead->toArray());
            self::assertSame($sessionHead->pageBreadcrumb, PageCatalogResolver::breadcrumb($sessionPage));
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, 'label' => 'Browser sessions'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION, 'label' => 'Browser session'],
            ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION));
        }
    }

    /** Angular opts both Analytics entities into their own heads. */
    public function testAngularProvidersAdoptBothAnalyticsEntityHeads(): void
    {
        foreach ([PollsAnalyticsPageHeadTestHilos::class, OnlineTestingAnalyticsPageHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            $personPage = HilosPageConstants::HILOS_ANALYTICS_PERSON;
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[$personPage],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[$personPage]);
            self::assertSame($personPage, PageCatalogResolver::rowOwner($personPage));
            $personHead = PageCatalogResolver::head($personPage, new PageRouteParams(['userId' => '42']));
            self::assertNotNull($personHead);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => $personPage,
                    'label' => 'Person',
                    'lead' => 'Browser sessions where this person signed in last. '
                        . 'Other people may have performed actions in the same browser.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS_PEOPLE, 'label' => 'People'],
                    ['page' => $personPage, 'label' => 'Person'],
                ],
                'pageTabs' => [['page' => $personPage, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $personHead->toArray());
            self::assertSame($personHead->pageBreadcrumb, PageCatalogResolver::breadcrumb($personPage));

            $browserSessionPage = HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION;
            self::assertSame(array_replace(
                HilosPageCatalog::CATALOG[$browserSessionPage],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ), PageCatalogResolver::catalog()[$browserSessionPage]);
            self::assertSame($browserSessionPage, PageCatalogResolver::rowOwner($browserSessionPage));
            $browserSessionHead = PageCatalogResolver::head(
                $browserSessionPage,
                new PageRouteParams(['browserSessionId' => '58']),
            );
            self::assertNotNull($browserSessionHead);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => $browserSessionPage,
                    'label' => 'Browser session',
                    'lead' => 'Actions recorded in one browser session, in source-time order.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                    ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, 'label' => 'Browser sessions'],
                    ['page' => $browserSessionPage, 'label' => 'Browser session'],
                ],
                'pageTabs' => [['page' => $browserSessionPage, 'label' => 'Overview']],
                'pageChildren' => [],
            ], $browserSessionHead->toArray());
            self::assertSame($browserSessionHead->pageBreadcrumb, PageCatalogResolver::breadcrumb($browserSessionPage));
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS, 'label' => 'Browser sessions'],
                ['page' => $browserSessionPage, 'label' => 'Browser session'],
            ], PageCatalogResolver::breadcrumb($browserSessionPage));
        }
    }

    /** Angular Analytics pages share their registered Overview, Browser sessions and People navigation. */
    public function testAngularAnalyticsOverviewBrowserSessionsAndPeopleShareOnlyEligibleNavigation(): void
    {
        foreach ([PollsAnalyticsPageHeadTestHilos::class, OnlineTestingAnalyticsPageHeadTestHilos::class] as $hilos) {
            $hilos::initBrowser();
            $browserSessionsPage = HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS;
            self::assertSame(PageHeadTestPage::class, $hilos::PAGES[$browserSessionsPage]);

            $params = new PageRouteParams([]);
            $overviewPage = HilosPageConstants::HILOS_ANALYTICS;
            $peoplePage = HilosPageConstants::HILOS_ANALYTICS_PEOPLE;
            $overviewHead = PageCatalogResolver::head($overviewPage, $params);
            self::assertNotNull($overviewHead);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => $overviewPage,
                    'label' => 'Analytics',
                    'lead' => 'What a browser session did, in order, and which sessions a person signed into.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => $overviewPage, 'label' => 'Analytics'],
                ],
                'pageTabs' => [
                    ['page' => $overviewPage, 'label' => 'Overview'],
                    ['page' => $browserSessionsPage, 'label' => 'Browser sessions'],
                    ['page' => $peoplePage, 'label' => 'People'],
                ],
                'pageChildren' => [],
            ], $overviewHead->toArray());
            self::assertSame(
                $overviewHead->toArray(),
                PageCatalogResolver::head($browserSessionsPage, $params)?->toArray(),
            );
            self::assertSame(
                $overviewHead->toArray(),
                PageCatalogResolver::head($peoplePage, $params)?->toArray(),
            );
            self::assertSame($overviewPage, PageCatalogResolver::rowOwner($overviewPage));
            self::assertSame($overviewPage, PageCatalogResolver::rowOwner($browserSessionsPage));
            self::assertSame($overviewPage, PageCatalogResolver::rowOwner($peoplePage));
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => $overviewPage, 'label' => 'Analytics'],
                ['page' => $peoplePage, 'label' => 'People'],
                ['page' => HilosPageConstants::HILOS_ANALYTICS_PERSON, 'label' => 'Person'],
            ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_ANALYTICS_PERSON));
        }
    }

    /** The framework default keeps Person on the legacy catalog path. */
    public function testFrameworkKeepsTheAnalyticsPersonHeadLegacy(): void
    {
        AnalyticsPageHeadTestHilos::initBrowser();
        $personPage = HilosPageConstants::HILOS_ANALYTICS_PERSON;
        self::assertSame(HilosPageCatalog::CATALOG[$personPage], PageCatalogResolver::catalog()[$personPage]);
        self::assertSame($personPage, PageCatalogResolver::rowOwner($personPage));
        self::assertNull(PageCatalogResolver::head($personPage, new PageRouteParams(['userId' => '42'])));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_ANALYTICS, 'label' => 'Analytics'],
            ['page' => HilosPageConstants::HILOS_ANALYTICS_PEOPLE, 'label' => 'People'],
            ['page' => $personPage, 'label' => 'Person'],
        ], PageCatalogResolver::breadcrumb($personPage));
    }

    public function testI18nRootAndListsShareTheHeadAndKeepServedFutureTabs(): void
    {
        I18nPageHeadTestHilos::initBrowser();
        foreach ([
            HilosPageConstants::HILOS_I18N,
            HilosPageConstants::HILOS_I18N_LANGUAGES,
            HilosPageConstants::HILOS_I18N_COUNTRIES,
        ] as $page) {
            self::assertSame(HilosPageConstants::HILOS_I18N, PageCatalogResolver::rowOwner($page));
            $head = PageCatalogResolver::head($page, new PageRouteParams([]));
            self::assertNotNull($head);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_I18N,
                    'label' => 'Internationalization',
                    'lead' => 'Languages, countries, locales, and translation screens.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Internationalization'],
                ],
                'pageTabs' => [
                    ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Overview'],
                    ['page' => HilosPageConstants::HILOS_I18N_LANGUAGES, 'label' => 'Languages'],
                    ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Countries'],
                    ['page' => HilosPageConstants::HILOS_I18N_GROUPS, 'label' => 'Groups'],
                ],
                'pageChildren' => [],
            ], $head->toArray());
            self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb($page));
        }
        self::assertSame([
            'label' => 'Languages',
            'lead' => 'Supported interface languages and their locales.',
        ], PageCatalogResolver::identity(HilosPageConstants::HILOS_I18N_LANGUAGES));
        self::assertSame([
            'label' => 'Countries',
            'lead' => 'Country catalog used for locale and formatting.',
        ], PageCatalogResolver::identity(HilosPageConstants::HILOS_I18N_COUNTRIES));
    }

    public function testLanguagePagesShareTheirEntityHeadAndOrderedTabs(): void
    {
        I18nPageHeadTestHilos::initBrowser();
        $params = new PageRouteParams(['languageId' => '42']);
        $expected = [
            'pageHeadOwner' => [
                'page' => HilosPageConstants::HILOS_I18N_LANGUAGE,
                'label' => 'Language',
                'lead' => 'A single language: code, native name, and writing direction.',
            ],
            'pageBreadcrumb' => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Internationalization'],
                ['page' => HilosPageConstants::HILOS_I18N_LANGUAGES, 'label' => 'Languages'],
                ['page' => HilosPageConstants::HILOS_I18N_LANGUAGE, 'label' => 'Language'],
            ],
            'pageTabs' => [
                ['page' => HilosPageConstants::HILOS_I18N_LANGUAGE, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES, 'label' => 'Names'],
                ['page' => HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES, 'label' => 'Locales'],
            ],
            'pageChildren' => [],
        ];

        foreach ([
            HilosPageConstants::HILOS_I18N_LANGUAGE,
            HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES,
            HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES,
        ] as $page) {
            self::assertSame(HilosPageConstants::HILOS_I18N_LANGUAGE, PageCatalogResolver::rowOwner($page));
            $head = PageCatalogResolver::head($page, $params);
            self::assertNotNull($head);
            self::assertSame($expected, $head->toArray(), $page);
            self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb($page));
        }
        self::assertSame([
            'label' => 'Language names',
            'lead' => 'How this language is named in each of the other languages.',
        ], PageCatalogResolver::identity(HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES));
        self::assertSame([
            'label' => 'Language locales',
            'lead' => 'Formats of this language, per country.',
        ], PageCatalogResolver::identity(HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES));
    }

    public function testUnservedLanguageTabIsOmittedFromTheSharedHead(): void
    {
        I18nPageHeadTestHilos::initBrowser();
        Hilos::$sr = $this->createStub(SignalRouter::class);
        Hilos::$sr->method('servesPage')->willReturnCallback(
            static fn (string $page): bool => $page !== HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES,
        );

        $head = PageCatalogResolver::head(
            HilosPageConstants::HILOS_I18N_LANGUAGE,
            new PageRouteParams(['languageId' => '42']),
        );

        self::assertNotNull($head);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N_LANGUAGE, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES, 'label' => 'Names'],
        ], $head->pageTabs);
    }

    /** Rules is intentionally unserved in this fixture. */
    public function testModerationKindOwnsItsSingletonOverviewOutsideTheSectionRow(): void
    {
        ModerationKindPageHeadTestHilos::initBrowser();
        $params = new PageRouteParams(['kind' => 'project_kind']);
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_MODERATION_KIND, $params);
        self::assertNotNull($head);
        self::assertSame([
            'pageHeadOwner' => [
                'page' => HilosPageConstants::HILOS_MODERATION_KIND,
                'label' => 'Kind',
                'lead' => 'One declared check and the rules in force.',
            ],
            'pageBreadcrumb' => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_MODERATION, 'label' => 'Moderation'],
                ['page' => HilosPageConstants::HILOS_MODERATION_KIND, 'label' => 'Kind'],
            ],
            'pageTabs' => [
                ['page' => HilosPageConstants::HILOS_MODERATION_KIND, 'label' => 'Overview'],
            ],
            'pageChildren' => [],
        ], $head->toArray());
        self::assertSame(
            HilosPageConstants::HILOS_MODERATION_KIND,
            PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_MODERATION_KIND),
        );
        $root = PageCatalogResolver::head(HilosPageConstants::HILOS_MODERATION, $params);
        self::assertNotNull($root);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_MODERATION, 'label' => 'Overview'],
        ], $root->pageTabs);
        self::assertSame([], $root->toArray()['pageChildren']);
    }

    public function testModerationKindAndRulesShareTheOwnerBreadcrumbAndTwoTabs(): void
    {
        ModerationKindRulesPageHeadTestHilos::initBrowser();
        $params = new PageRouteParams(['kind' => 'project_kind']);
        foreach ([HilosPageConstants::HILOS_MODERATION_KIND, HilosPageConstants::HILOS_MODERATION_KIND_RULES] as $page) {
            $head = PageCatalogResolver::head($page, $params);
            self::assertNotNull($head);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_MODERATION_KIND,
                    'label' => 'Kind',
                    'lead' => 'One declared check and the rules in force.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_MODERATION, 'label' => 'Moderation'],
                    ['page' => HilosPageConstants::HILOS_MODERATION_KIND, 'label' => 'Kind'],
                ],
                'pageTabs' => [
                    ['page' => HilosPageConstants::HILOS_MODERATION_KIND, 'label' => 'Overview'],
                    ['page' => HilosPageConstants::HILOS_MODERATION_KIND_RULES, 'label' => 'Rules'],
                ],
                'pageChildren' => [],
            ], $head->toArray());
            self::assertSame(HilosPageConstants::HILOS_MODERATION_KIND, PageCatalogResolver::rowOwner($page));
        }
        $root = PageCatalogResolver::head(HilosPageConstants::HILOS_MODERATION, $params);
        self::assertNotNull($root);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_MODERATION, 'label' => 'Overview'],
        ], $root->pageTabs);
        self::assertSame([], $root->toArray()['pageChildren']);
    }

    public function testCountryAndNamesShareTheExactHeadWithoutChangingTheirIdentity(): void
    {
        CountryPageHeadTestHilos::initBrowser();
        $params = new PageRouteParams(['countryId' => '42']);
        $country = PageCatalogResolver::head(HilosPageConstants::HILOS_I18N_COUNTRY, $params);
        $names = PageCatalogResolver::head(HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, $params);

        self::assertNotNull($country);
        self::assertNotNull($names);
        self::assertNotSame($country, $names);
        self::assertSame([
            'pageHeadOwner' => [
                'page' => HilosPageConstants::HILOS_I18N_COUNTRY,
                'label' => 'Country',
                'lead' => 'A single country: currency, default locale, and state.',
            ],
            'pageBreadcrumb' => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Internationalization'],
                ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Countries'],
                ['page' => HilosPageConstants::HILOS_I18N_COUNTRY, 'label' => 'Country'],
            ],
            'pageTabs' => [
                ['page' => HilosPageConstants::HILOS_I18N_COUNTRY, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, 'label' => 'Names'],
            ],
            'pageChildren' => [],
        ], $country->toArray());
        self::assertSame($country->toArray(), $names->toArray());
        self::assertSame([
            'label' => 'Country',
            'lead' => 'A single country: currency, default locale, and state.',
        ], PageCatalogResolver::identity(HilosPageConstants::HILOS_I18N_COUNTRY));
        self::assertSame([
            'label' => 'Country names',
            'lead' => 'How this country is named in each language.',
        ], PageCatalogResolver::identity(HilosPageConstants::HILOS_I18N_COUNTRY_NAMES));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES,
                'label' => 'Country names', 'lead' => 'How this country is named in each language.'],
        ], PageCatalogResolver::children(HilosPageConstants::HILOS_I18N_COUNTRY));
        self::assertSame(
            HilosPageConstants::HILOS_I18N_COUNTRY,
            PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_I18N_COUNTRY_NAMES),
        );
    }

    public function testCommunicationsTabsResolveToTheirEntityWithoutEnablingTheFrameworkHead(): void
    {
        Hilos::initBrowser();
        $params = new PageRouteParams(['channelId' => 'email']);

        foreach ([
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
            HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES,
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_FRAME,
        ] as $page) {
            self::assertSame(HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL, PageCatalogResolver::rowOwner($page));
            self::assertNull(PageCatalogResolver::head($page, $params));
        }
        self::assertNull(PageCatalogResolver::head(HilosPageConstants::HILOS_COMMUNICATIONS, $params));
        self::assertSame([
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
            HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES,
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_FRAME,
        ], array_column(PageCatalogResolver::children(HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL), 'page'));
    }

    /** Adopted providers give the channel one row and leave the hub without child tabs. */
    public function testCommunicationsOptInSharesTheChannelHeadAcrossAllThreeTabs(): void
    {
        foreach ([
            CommunicationsPageHeadTestHilos::class,
            ChatCommunicationsPageHeadTestHilos::class,
            BinanceCommunicationsPageHeadTestHilos::class,
            TasksCommunicationsPageHeadTestHilos::class,
            EcommerceCommunicationsPageHeadTestHilos::class,
            PollsCommunicationsPageHeadTestHilos::class,
            OnlineTestingCommunicationsPageHeadTestHilos::class,
        ] as $hilos) {
            $hilos::initBrowser();
            $params = new PageRouteParams(['channelId' => 'email']);

            foreach ([
                HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
                HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
                HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES,
                HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_FRAME,
            ] as $page) {
                $head = PageCatalogResolver::head($page, $params);
                self::assertNotNull($head);
                self::assertSame([
                    'pageHeadOwner' => [
                        'page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
                        'label' => 'Channel',
                        'lead' => 'A single communication channel and its configuration.',
                    ],
                    'pageBreadcrumb' => [
                        ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                        ['page' => HilosPageConstants::HILOS_COMMUNICATIONS, 'label' => 'Communications'],
                        ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL, 'label' => 'Channel'],
                    ],
                    'pageTabs' => [
                        ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL, 'label' => 'Overview'],
                        ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION, 'label' => 'Configuration'],
                        ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES, 'label' => 'Deliveries'],
                        ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_FRAME, 'label' => 'Letter frame'],
                    ],
                    'pageChildren' => [],
                ], $head->toArray());
            }

            $section = PageCatalogResolver::head(HilosPageConstants::HILOS_COMMUNICATIONS, $params);
            self::assertNotNull($section);
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_COMMUNICATIONS,
                    'label' => 'Communications',
                    'lead' => 'Email, SMS, push, and chat delivery channels.',
                ],
                'pageBreadcrumb' => [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => HilosPageConstants::HILOS_COMMUNICATIONS, 'label' => 'Communications'],
                ],
                'pageTabs' => [
                    ['page' => HilosPageConstants::HILOS_COMMUNICATIONS, 'label' => 'Overview'],
                ],
                'pageChildren' => [],
            ], $section->toArray());
        }
    }

    public function testLetterFrameTabIsOnlyServedForEmailAndRemainsOmittedWhenUnserved(): void
    {
        CommunicationsPageHeadTestHilos::initBrowser();
        foreach (['sms', 'push'] as $channel) {
            $head = PageCatalogResolver::head(HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
                new PageRouteParams(['channelId' => $channel]));
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION, 'label' => 'Configuration'],
                ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES, 'label' => 'Deliveries'],
            ], $head->pageTabs);
        }
        Hilos::$sr = $this->createStub(SignalRouter::class);
        Hilos::$sr->method('servesPage')->willReturnCallback(
            static fn (string $page): bool => $page !== HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_FRAME);
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL,
            new PageRouteParams(['channelId' => 'email']));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION, 'label' => 'Configuration'],
            ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES, 'label' => 'Deliveries'],
        ], $head->pageTabs);
    }

    /** A provider that did not adopt Communications keeps its legacy breadcrumb and child cards. */
    public function testRegisteredCommunicationsPagesKeepTheLegacyHeadWithoutOptIn(): void
    {
        LegacyCommunicationsPageHeadTestHilos::initBrowser();

        self::assertNull(PageCatalogResolver::head(
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
            new PageRouteParams(['channelId' => 'email']),
        ));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_COMMUNICATIONS, 'label' => 'Communications'],
            ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL, 'label' => 'Channel'],
            ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION, 'label' => 'Configuration'],
        ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION,
                'label' => 'Configuration', 'lead' => 'The fields of one channel.'],
            ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES,
                'label' => 'Deliveries', 'lead' => 'Delivery log for one channel.'],
            ['page' => HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_FRAME,
                'label' => 'Letter frame', 'lead' => 'Header, footer and styles around every letter.'],
        ], PageCatalogResolver::children(HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL));
    }

    public function testOwnerLookupUsesTheNamedProviderBeforeBindingIt(): void
    {
        Hilos::initBrowser();

        self::assertSame(
            HilosPageConstants::HILOS_ROLES,
            PageCatalogResolver::rowOwnerOf(PageHeadTestCatalog::ROLES_LIST, PageHeadTestCatalog::class),
        );
        self::assertSame(
            PageHeadTestCatalog::ROLE,
            PageCatalogResolver::rowOwnerOf(PageHeadTestCatalog::RIGHTS, PageHeadTestCatalog::class),
        );
        self::assertNull(PageCatalogResolver::rowOwner(PageHeadTestCatalog::ROLE));
    }

    public function testDepthFirstTabsStayInOneRowAndExcludeWholeEntityBranches(): void
    {
        PageHeadTestHilos::initBrowser();
        $params = new PageRouteParams(['variant' => 'enabled']);
        $head = PageCatalogResolver::head(PageHeadTestCatalog::MACHINE, $params);

        self::assertNotNull($head);
        self::assertSame([
            'page' => HilosPageConstants::HILOS_I18N,
            'label' => 'Translation workspace',
            'lead' => 'Translation workspace lead.',
        ], $head->pageHeadOwner);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
        ], $head->pageBreadcrumb);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Countries'],
            ['page' => PageHeadTestCatalog::GAPS, 'label' => 'Gaps'],
            ['page' => PageHeadTestCatalog::MACHINE, 'label' => 'Machine'],
            ['page' => PageHeadTestCatalog::FINDINGS, 'label' => 'Other findings'],
        ], $head->pageTabs);
        self::assertSame(HilosPageConstants::HILOS_I18N, PageCatalogResolver::rowOwner(PageHeadTestCatalog::GAPS));
        self::assertSame(
            $head->toArray(),
            PageCatalogResolver::head(HilosPageConstants::HILOS_I18N_COUNTRIES, $params)?->toArray(),
        );
    }

    public function testProjectPageTextWinsAsASetOverTheFrameworkVariant(): void
    {
        PageHeadTestHilos::initBrowser();
        $catalog = TranslationCatalog::fromDeclarations(
            [TranslationKey::PAGES => [
                PageHeadTestCatalog::GAPS => [TranslationKey::TEXT => [
                    'ru-RU' => [
                        TranslationKey::LABEL => 'Недостающие переводы',
                        TranslationKey::BREADCRUMB => 'Недостающие',
                        TranslationKey::LEAD => 'Список недостающих переводов.',
                    ],
                    'en' => [TranslationKey::LABEL => 'Translation gaps', TranslationKey::LEAD => 'Find missing translations.'],
                ]],
            ]],
            [TranslationKey::PAGES => [
                PageHeadTestCatalog::GAPS => [TranslationKey::TEXT => [
                    'ru' => [TranslationKey::LABEL => 'Пробелы в переводах'],
                ]],
            ]],
        );
        $russian = new TranslationReader($catalog, new TranslationTags('ru', 'ru-RU', 'en'));
        $english = new TranslationReader($catalog, new TranslationTags('en', null, 'en'));

        self::assertSame(
            ['label' => 'Пробелы в переводах', 'lead' => ''],
            PageCatalogResolver::identity(PageHeadTestCatalog::GAPS, $russian),
        );
        self::assertNull($russian->pageText(PageHeadTestCatalog::GAPS)?->breadcrumb);
        self::assertSame(
            ['label' => 'Translation gaps', 'lead' => 'Find missing translations.'],
            PageCatalogResolver::identity(PageHeadTestCatalog::GAPS, $english),
        );
        self::assertSame(['label' => 'Gaps title', 'lead' => 'Gaps title lead.'], PageCatalogResolver::identity(PageHeadTestCatalog::GAPS));
    }

    public function testAbsentPageTextUsesStaticIdentityAndIncompleteTextUsesThePageKey(): void
    {
        PageHeadTestHilos::initBrowser();
        $translationOnly = 'translation_only';
        $catalog = TranslationCatalog::fromDeclarations(HilosTranslationCatalog::getCatalog(), [
            TranslationKey::PAGES => [
                HilosPageConstants::HILOS_I18N => [TranslationKey::STRINGS => [
                    'welcome' => [TranslationKey::TEXT => ['en' => 'Welcome']],
                ]],
                PageHeadTestCatalog::GAPS => [TranslationKey::ENTITIES => ['session']],
                PageHeadTestCatalog::FINDINGS => [TranslationKey::TEXT => [
                    'en' => [
                        TranslationKey::LABEL => '',
                        TranslationKey::BREADCRUMB => 'Findings',
                        TranslationKey::LEAD => 'Review the findings.',
                    ],
                ]],
                $translationOnly => [TranslationKey::TEXT => ['en' => [TranslationKey::LABEL => 'Translation only']]],
            ],
        ]);
        $reader = new TranslationReader($catalog, new TranslationTags('en', null, 'en'));

        self::assertSame(
            ['label' => 'Translation workspace', 'lead' => 'Translation workspace lead.'],
            PageCatalogResolver::identity(HilosPageConstants::HILOS_I18N, $reader),
        );
        self::assertSame(
            ['label' => 'Gaps title', 'lead' => 'Gaps title lead.'],
            PageCatalogResolver::identity(PageHeadTestCatalog::GAPS, $reader),
        );
        self::assertSame(
            ['label' => 'Machine', 'lead' => 'Machine lead.'],
            PageCatalogResolver::identity(PageHeadTestCatalog::MACHINE, $reader),
        );
        self::assertSame(
            ['label' => PageHeadTestCatalog::FINDINGS, 'lead' => ''],
            PageCatalogResolver::identity(PageHeadTestCatalog::FINDINGS, $reader),
        );
        self::assertNull($reader->pageText(PageHeadTestCatalog::FINDINGS)?->breadcrumb);
        self::assertSame('', $reader->pageText(PageHeadTestCatalog::FINDINGS)?->lead);
        self::assertNotNull($reader->pageText($translationOnly));
        self::assertNull(PageCatalogResolver::identity($translationOnly, $reader));
        self::assertSame([], PageCatalogResolver::breadcrumb($translationOnly, $reader));
        self::assertNull(PageCatalogResolver::head($translationOnly, new PageRouteParams([]), $reader));
        self::assertSame([], PageCatalogResolver::children($translationOnly, $reader));
    }

    public function testTranslatedCrumbsFollowTheOwnerChainAndKeepRepeatedCaptions(): void
    {
        PageHeadTestHilos::initBrowser();
        $catalog = TranslationCatalog::fromDeclarations(HilosTranslationCatalog::getCatalog(), [
            TranslationKey::PAGES => [
                HilosPageConstants::HILOS_DASHBOARD => [TranslationKey::TEXT => [
                    'en' => [TranslationKey::LABEL => 'Administration', TranslationKey::BREADCRUMB => 'Directory'],
                    'ru' => [TranslationKey::LABEL => 'Управление', TranslationKey::BREADCRUMB => 'Роли'],
                ]],
                HilosPageConstants::HILOS_ROLES => [TranslationKey::TEXT => [
                    'en' => [TranslationKey::LABEL => 'Roles'],
                    'ru' => [TranslationKey::LABEL => 'Все роли', TranslationKey::BREADCRUMB => ''],
                ]],
                PageHeadTestCatalog::ROLES_LIST => [TranslationKey::TEXT => [
                    'en' => [TranslationKey::LABEL => 'Role list', TranslationKey::BREADCRUMB => 'Roles'],
                    'ru' => [TranslationKey::LABEL => 'Роли'],
                ]],
                PageHeadTestCatalog::ROLE => [TranslationKey::TEXT => [
                    'en' => [TranslationKey::LABEL => 'Role settings', TranslationKey::BREADCRUMB => 'Role'],
                    'ru' => [TranslationKey::LABEL => 'Настройки роли', TranslationKey::BREADCRUMB => 'Роль'],
                ]],
            ],
        ]);
        $english = new TranslationReader($catalog, new TranslationTags('en', null, 'en'));
        $russian = new TranslationReader($catalog, new TranslationTags('ru', null, 'en'));

        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Directory'],
            ['page' => HilosPageConstants::HILOS_ROLES, 'label' => 'Roles'],
            ['page' => PageHeadTestCatalog::ROLES_LIST, 'label' => 'Roles'],
            ['page' => PageHeadTestCatalog::ROLE, 'label' => 'Role'],
        ], PageCatalogResolver::breadcrumb(PageHeadTestCatalog::RIGHTS, $english));
        $russianCrumbs = PageCatalogResolver::breadcrumb(PageHeadTestCatalog::RIGHTS, $russian);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Роли'],
            ['page' => PageHeadTestCatalog::ROLES_LIST, 'label' => 'Роли'],
            ['page' => PageHeadTestCatalog::ROLE, 'label' => 'Роль'],
        ], $russianCrumbs);
        self::assertNotContains(HilosPageConstants::HILOS_ROLES, array_column($russianCrumbs, 'page'));
    }

    public function testOwnerTabUsesOverviewWhenNeitherReaderLanguageNorBaseHasATranslation(): void
    {
        CountryPageHeadTestHilos::initBrowser();
        $catalog = TranslationCatalog::fromDeclarations(HilosTranslationCatalog::getCatalog(), []);
        $reader = new TranslationReader($catalog, new TranslationTags('es', null, 'es'));
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, new PageRouteParams(['countryId' => '42']), $reader);

        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, 'label' => 'Names'],
        ], $head?->pageTabs);
    }

    public function testChildTabUsesFallbackHeadingWhenReaderHeadingIsUnicodeWhitespace(): void
    {
        CountryPageHeadTestHilos::initBrowser();
        $catalog = TranslationCatalog::fromDeclarations(HilosTranslationCatalog::getCatalog(), [
            TranslationKey::PAGES => [
                HilosPageConstants::HILOS_I18N_COUNTRY_NAMES => [TranslationKey::TEXT => [
                    'ru' => [TranslationKey::LABEL => "\u{00A0}"],
                    'en' => [TranslationKey::LABEL => ' Country names in English '],
                ]],
            ],
        ]);
        $reader = new TranslationReader($catalog, new TranslationTags('ru', null, 'en'));
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, new PageRouteParams(['countryId' => '42']), $reader);

        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY, 'label' => 'Обзор'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, 'label' => ' Country names in English '],
        ], $head?->pageTabs);
    }

    public function testOwnerTabUsesFrameworkOverviewWhenProjectOverviewIsUnicodeWhitespace(): void
    {
        CountryPageHeadTestHilos::initBrowser();
        $catalog = TranslationCatalog::fromDeclarations(HilosTranslationCatalog::getCatalog(), [
            TranslationKey::GROUPS => [HilosTranslationCatalog::GROUP_LAYOUT => [
                TranslationKey::STRINGS => [
                    HilosTranslationCatalog::TAB_OVERVIEW => [TranslationKey::TEXT => ['ru' => "\u{00A0}"]],
                ],
            ]],
        ]);
        $reader = new TranslationReader($catalog, new TranslationTags('ru', null, 'en'));
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, new PageRouteParams(['countryId' => '42']), $reader);

        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY, 'label' => 'Обзор'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, 'label' => 'Names'],
        ], $head?->pageTabs);
    }

    public function testTranslatedTabsKeepServingAndApplicabilityBoundaries(): void
    {
        PageHeadTestHilos::initBrowser();
        $pages = [
            HilosPageConstants::HILOS_I18N => [TranslationKey::TEXT => [
                'ru' => [TranslationKey::LABEL => 'Переводы', TranslationKey::LEAD => 'Настройки переводов.'],
            ]],
            HilosPageConstants::HILOS_I18N_COUNTRIES => [TranslationKey::TEXT => [
                'en' => [TranslationKey::LABEL => 'Country list', TranslationKey::BREADCRUMB => 'Countries'],
                'ru' => [TranslationKey::LABEL => 'Список стран', TranslationKey::BREADCRUMB => 'Страны'],
            ]],
            PageHeadTestCatalog::GAPS => [TranslationKey::TEXT => [
                'en' => [TranslationKey::LABEL => 'Translation gaps', TranslationKey::BREADCRUMB => 'Gaps'],
                'ru' => [TranslationKey::LABEL => 'Пробелы', TranslationKey::BREADCRUMB => ''],
            ]],
            PageHeadTestCatalog::MACHINE => [TranslationKey::TEXT => [
                'en' => [TranslationKey::LABEL => 'Machine translation'],
                'ru' => [TranslationKey::LABEL => 'Машинный перевод', TranslationKey::BREADCRUMB => '  '],
            ]],
            PageHeadTestCatalog::FINDINGS => [TranslationKey::TEXT => [
                'en' => [TranslationKey::LABEL => 'Other findings'],
                'ru' => [TranslationKey::LABEL => 'Другие замечания', TranslationKey::BREADCRUMB => "\u{00A0}"],
            ]],
        ];
        foreach ([
            HilosPageConstants::HILOS_I18N_COUNTRY,
            HilosPageConstants::HILOS_I18N_COUNTRY_NAMES,
            PageHeadTestCatalog::MISSING,
            PageHeadTestCatalog::MISSING_CHILD,
            PageHeadTestCatalog::UNSERVED,
            PageHeadTestCatalog::UNSERVED_CHILD,
        ] as $page) {
            $pages[$page] = [TranslationKey::TEXT => ['ru' => [TranslationKey::LABEL => 'Сведения']]];
        }
        $catalog = TranslationCatalog::fromDeclarations(HilosTranslationCatalog::getCatalog(), [
            TranslationKey::PAGES => $pages,
            TranslationKey::GROUPS => [HilosTranslationCatalog::GROUP_LAYOUT => [
                TranslationKey::STRINGS => [
                    HilosTranslationCatalog::TAB_OVERVIEW => [TranslationKey::TEXT => ['ru' => 'Главная']],
                ],
            ]],
        ]);
        $english = new TranslationReader($catalog, new TranslationTags('en', null, 'en'));
        $russian = new TranslationReader($catalog, new TranslationTags('ru', null, 'en'));
        $enabled = new PageRouteParams(['variant' => 'enabled']);
        $disabled = new PageRouteParams(['variant' => 'disabled']);

        $englishHead = PageCatalogResolver::head(PageHeadTestCatalog::MACHINE, $enabled, $english);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Countries'],
            ['page' => PageHeadTestCatalog::GAPS, 'label' => 'Gaps'],
            ['page' => PageHeadTestCatalog::MACHINE, 'label' => 'Machine translation'],
            ['page' => PageHeadTestCatalog::FINDINGS, 'label' => 'Other findings'],
        ], $englishHead?->pageTabs);

        $russianHead = PageCatalogResolver::head(PageHeadTestCatalog::MACHINE, $enabled, $russian);
        self::assertSame([
            'page' => HilosPageConstants::HILOS_I18N,
            'label' => 'Переводы',
            'lead' => 'Настройки переводов.',
        ], $russianHead?->pageHeadOwner);
        self::assertSame(
            ['label' => 'Машинный перевод', 'lead' => ''],
            PageCatalogResolver::identity(PageHeadTestCatalog::MACHINE, $russian),
        );
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Главная'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Страны'],
            ['page' => PageHeadTestCatalog::GAPS, 'label' => 'Пробелы'],
            ['page' => PageHeadTestCatalog::MACHINE, 'label' => 'Машинный перевод'],
            ['page' => PageHeadTestCatalog::FINDINGS, 'label' => 'Другие замечания'],
        ], $russianHead?->pageTabs);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Главная'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Страны'],
            ['page' => PageHeadTestCatalog::FINDINGS, 'label' => 'Другие замечания'],
        ], PageCatalogResolver::head(PageHeadTestCatalog::MACHINE, $disabled, $russian)?->pageTabs);
    }

    public function testTranslatedLegacyBreadcrumbUsesHeadingsAndChildrenUseTheirOwnText(): void
    {
        PageHeadTestHilos::initBrowser();
        $catalog = TranslationCatalog::fromDeclarations(HilosTranslationCatalog::getCatalog(), [
            TranslationKey::PAGES => [
                PageHeadTestCatalog::REGION => [TranslationKey::TEXT => [
                    'en' => [TranslationKey::LABEL => 'Region settings', TranslationKey::BREADCRUMB => 'Region'],
                    'ru' => [TranslationKey::LABEL => 'Настройки региона', TranslationKey::BREADCRUMB => ''],
                ]],
                PageHeadTestCatalog::REGION_HISTORY => [TranslationKey::TEXT => [
                    'en' => [TranslationKey::LABEL => 'Region changes', TranslationKey::LEAD => 'Past changes to the region.'],
                    'ru' => [TranslationKey::LABEL => 'Изменения региона', TranslationKey::LEAD => 'История изменений региона.'],
                ]],
            ],
        ]);
        $ancestors = [
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Translation workspace'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Countries'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY, 'label' => 'Country'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, 'label' => 'Country names'],
        ];

        foreach ([
            'en' => ['Region settings', 'Region changes', 'Past changes to the region.'],
            'ru' => ['Настройки региона', 'Изменения региона', 'История изменений региона.'],
        ] as $language => [$region, $history, $lead]) {
            $reader = new TranslationReader($catalog, new TranslationTags($language, null, 'en'));
            self::assertNull(PageCatalogResolver::head(PageHeadTestCatalog::REGION_HISTORY, new PageRouteParams([]), $reader));
            self::assertSame([
                ...$ancestors,
                ['page' => PageHeadTestCatalog::REGION, 'label' => $region],
                ['page' => PageHeadTestCatalog::REGION_HISTORY, 'label' => $history],
            ], PageCatalogResolver::breadcrumb(PageHeadTestCatalog::REGION_HISTORY, $reader));
            self::assertSame([
                ['page' => PageHeadTestCatalog::REGION_HISTORY, 'label' => $history, 'lead' => $lead],
            ], PageCatalogResolver::children(PageHeadTestCatalog::REGION, $reader));
        }
    }

    public function testEmptyAncestorCrumbDoesNotBreakTheChainAndMissingCaptionUsesLabel(): void
    {
        PageHeadTestHilos::initBrowser();

        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Countries'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY, 'label' => 'Country'],
        ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_I18N_COUNTRY_NAMES));
    }

    public function testRoleChainKeepsDifferentKeysWithRepeatedCaptionsEvenWithoutServedAncestors(): void
    {
        PageHeadTestHilos::initBrowser();

        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_ROLES, 'label' => 'Roles'],
            ['page' => PageHeadTestCatalog::ROLES_LIST, 'label' => 'Roles'],
            ['page' => PageHeadTestCatalog::ROLE, 'label' => 'Role'],
        ], PageCatalogResolver::breadcrumb(PageHeadTestCatalog::RIGHTS));
        self::assertFalse(Hilos::$sr->servesPage(PageHeadTestCatalog::ROLES_LIST));
    }

    public function testUsersIsItsOwnListAndASingleTabIsStillReturned(): void
    {
        PageHeadTestHilos::initBrowser();
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_USERS, new PageRouteParams([]));

        self::assertNotNull($head);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Users'],
        ], $head->pageBreadcrumb);
        self::assertSame([['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Overview']], $head->pageTabs);
    }

    public function testProfileTabsShareTheOwnerHeadInDepthFirstCatalogOrder(): void
    {
        ProfilePageHeadTestHilos::initBrowser();
        $params = new PageRouteParams([]);
        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_PROFILE, $params);

        self::assertNotNull($head);
        self::assertSame([
            'pageHeadOwner' => [
                'page' => HilosPageConstants::HILOS_PROFILE,
                'label' => 'Profile',
                'lead' => 'Your account and everything that belongs to it.',
            ],
            'pageBreadcrumb' => [['page' => HilosPageConstants::HILOS_PROFILE, 'label' => 'Profile']],
            'pageTabs' => [
                ['page' => HilosPageConstants::HILOS_PROFILE, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_PROFILE_SIGN_IN, 'label' => 'Ways to sign in'],
                ['page' => HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS, 'label' => 'Notifications'],
                ['page' => HilosPageConstants::HILOS_PROFILE_SESSIONS, 'label' => 'Sessions'],
                ['page' => HilosPageConstants::HILOS_PROFILE_DEVICES, 'label' => 'Devices'],
                ['page' => HilosPageConstants::HILOS_PROFILE_SECURITY, 'label' => 'Security'],
                ['page' => HilosPageConstants::HILOS_PROFILE_AGREEMENTS, 'label' => 'Agreements'],
                ['page' => HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY, 'label' => 'Revision history'],
                ['page' => HilosPageConstants::HILOS_PROFILE_DATA, 'label' => 'Your data'],
                ['page' => ProfilePageHeadTestCatalog::EXAMPLE, 'label' => 'Project section'],
            ],
            'pageChildren' => [],
        ], $head->toArray());
        foreach ($head->pageTabs as $tab) {
            self::assertSame(HilosPageConstants::HILOS_PROFILE, PageCatalogResolver::rowOwner($tab['page']));
            self::assertSame($head->toArray(), PageCatalogResolver::head($tab['page'], $params)?->toArray());
            self::assertSame($head->pageBreadcrumb, PageCatalogResolver::breadcrumb($tab['page']));
        }
        self::assertSame(
            HilosPageConstants::HILOS_PROFILE_AGREEMENTS,
            PageCatalogResolver::catalog()[HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY]
                [PageCatalogConstants::CATALOG_ENTRY_PARENT],
        );
        self::assertSame([
            'label' => 'Project profile example',
            'lead' => 'A project profile fixture.',
        ], PageCatalogResolver::identity(ProfilePageHeadTestCatalog::EXAMPLE));
    }

    public function testProfileEntityStartsItsOwnHeadAndIsExcludedFromTheProfileRow(): void
    {
        ProfilePageHeadTestHilos::initBrowser();
        $head = PageCatalogResolver::head(ProfilePageHeadTestCatalog::ENTITY_CHILD, new PageRouteParams([]));

        self::assertNotNull($head);
        self::assertSame(ProfilePageHeadTestCatalog::ENTITY, PageCatalogResolver::rowOwner(ProfilePageHeadTestCatalog::ENTITY_CHILD));
        self::assertSame([
            'page' => ProfilePageHeadTestCatalog::ENTITY,
            'label' => 'Project entity',
            'lead' => 'A nested profile entity.',
        ], $head->pageHeadOwner);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_PROFILE, 'label' => 'Profile'],
            ['page' => ProfilePageHeadTestCatalog::EXAMPLE, 'label' => 'Project section'],
            ['page' => ProfilePageHeadTestCatalog::ENTITY, 'label' => 'Entity'],
        ], $head->pageBreadcrumb);
        self::assertSame([
            ['page' => ProfilePageHeadTestCatalog::ENTITY, 'label' => 'Overview'],
            ['page' => ProfilePageHeadTestCatalog::ENTITY_CHILD, 'label' => 'Details'],
        ], $head->pageTabs);
        self::assertSame(
            $head->toArray(),
            PageCatalogResolver::head(ProfilePageHeadTestCatalog::ENTITY, new PageRouteParams([]))?->toArray(),
        );
    }

    public function testNotificationsKeepsTheProfileIdentityWithoutAServedOrRegisteredRoot(): void
    {
        foreach ([ProfileNotificationsOnlyHeadTestHilos::class, ProfileUnservedRootHeadTestHilos::class] as $facade) {
            $facade::initBrowser();
            Hilos::$sr = $this->createStub(SignalRouter::class);
            Hilos::$sr->method('servesPage')->willReturnCallback(
                static fn (string $page): bool => $page === HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS,
            );

            self::assertFalse(Hilos::$sr->servesPage(HilosPageConstants::HILOS_PROFILE));
            self::assertSame([
                'pageHeadOwner' => [
                    'page' => HilosPageConstants::HILOS_PROFILE,
                    'label' => 'Profile',
                    'lead' => 'Your account and everything that belongs to it.',
                ],
                'pageBreadcrumb' => [['page' => HilosPageConstants::HILOS_PROFILE, 'label' => 'Profile']],
                'pageTabs' => [['page' => HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS, 'label' => 'Notifications']],
                'pageChildren' => [],
            ], PageCatalogResolver::head(HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS, new PageRouteParams([]))?->toArray());
        }
    }

    public function testMissingProfileTabPrunesItsServedDescendants(): void
    {
        ProfilePageHeadTestHilos::initBrowser();
        Hilos::$sr = $this->createStub(SignalRouter::class);
        Hilos::$sr->method('servesPage')->willReturnCallback(
            static fn (string $page): bool => $page !== HilosPageConstants::HILOS_PROFILE_AGREEMENTS,
        );

        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY, new PageRouteParams([]));
        self::assertNotNull($head);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_PROFILE, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_PROFILE_SIGN_IN, 'label' => 'Ways to sign in'],
            ['page' => HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS, 'label' => 'Notifications'],
            ['page' => HilosPageConstants::HILOS_PROFILE_SESSIONS, 'label' => 'Sessions'],
            ['page' => HilosPageConstants::HILOS_PROFILE_DEVICES, 'label' => 'Devices'],
            ['page' => HilosPageConstants::HILOS_PROFILE_SECURITY, 'label' => 'Security'],
            ['page' => HilosPageConstants::HILOS_PROFILE_DATA, 'label' => 'Your data'],
            ['page' => ProfilePageHeadTestCatalog::EXAMPLE, 'label' => 'Project section'],
        ], $head->pageTabs);
    }

    public function testInapplicableProfileTabPrunesItsDescendantsForEachSubscription(): void
    {
        ProfileConditionalHeadTestHilos::initBrowser();
        $enabled = PageCatalogResolver::head(HilosPageConstants::HILOS_PROFILE, new PageRouteParams(['variant' => 'enabled']));
        $disabled = PageCatalogResolver::head(HilosPageConstants::HILOS_PROFILE, new PageRouteParams(['variant' => 'disabled']));

        self::assertNotNull($enabled);
        self::assertNotNull($disabled);
        self::assertSame([
            HilosPageConstants::HILOS_PROFILE,
            HilosPageConstants::HILOS_PROFILE_SIGN_IN,
            HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS,
            HilosPageConstants::HILOS_PROFILE_SESSIONS,
            HilosPageConstants::HILOS_PROFILE_DEVICES,
            HilosPageConstants::HILOS_PROFILE_SECURITY,
            HilosPageConstants::HILOS_PROFILE_AGREEMENTS,
            HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY,
            HilosPageConstants::HILOS_PROFILE_DATA,
            ProfilePageHeadTestCatalog::EXAMPLE,
        ], array_column($enabled->pageTabs, 'page'));
        self::assertSame([
            HilosPageConstants::HILOS_PROFILE,
            HilosPageConstants::HILOS_PROFILE_SIGN_IN,
            HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS,
            HilosPageConstants::HILOS_PROFILE_SESSIONS,
            HilosPageConstants::HILOS_PROFILE_DEVICES,
            HilosPageConstants::HILOS_PROFILE_SECURITY,
            HilosPageConstants::HILOS_PROFILE_DATA,
            ProfilePageHeadTestCatalog::EXAMPLE,
        ], array_column($disabled->pageTabs, 'page'));
        self::assertSame($enabled->pageBreadcrumb, $disabled->pageBreadcrumb);
    }

    public function testFrameworkProfileAdoptsTheSharedOwnerWithoutADashboardParent(): void
    {
        ProfilePageHeadTestHilos::initBrowser();
        self::assertSame(HilosPageConstants::HILOS_PROFILE, PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_PROFILE));
        self::assertSame(
            HilosPageConstants::HILOS_PROFILE,
            PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY),
        );
        self::assertSame(
            PageCatalogResolver::head(HilosPageConstants::HILOS_PROFILE, new PageRouteParams([]))?->toArray(),
            PageCatalogResolver::head(HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY, new PageRouteParams([]))?->toArray(),
        );
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_PROFILE, 'label' => 'Profile'],
        ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY));
        self::assertSame([
            HilosPageConstants::HILOS_PROFILE_SIGN_IN,
            HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS,
            HilosPageConstants::HILOS_PROFILE_SESSIONS,
            HilosPageConstants::HILOS_PROFILE_DEVICES,
            HilosPageConstants::HILOS_PROFILE_SECURITY,
            HilosPageConstants::HILOS_PROFILE_AGREEMENTS,
            HilosPageConstants::HILOS_PROFILE_DATA,
            ProfilePageHeadTestCatalog::EXAMPLE,
        ], array_column(PageCatalogResolver::children(HilosPageConstants::HILOS_PROFILE), 'page'));
    }

    public function testDisabledNestedEntityStopsAdoptionAndKeepsItsLegacyChain(): void
    {
        PageHeadTestHilos::initBrowser();

        self::assertSame(
            PageHeadTestCatalog::REGION,
            PageCatalogResolver::rowOwner(PageHeadTestCatalog::REGION_HISTORY),
        );
        self::assertNull(PageCatalogResolver::head(PageHeadTestCatalog::REGION, new PageRouteParams([])));
        self::assertNull(PageCatalogResolver::head(PageHeadTestCatalog::REGION_HISTORY, new PageRouteParams([])));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Translation workspace'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Countries'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY, 'label' => 'Country'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, 'label' => 'Country names'],
            ['page' => PageHeadTestCatalog::REGION, 'label' => 'Region title'],
            ['page' => PageHeadTestCatalog::REGION_HISTORY, 'label' => 'Region history'],
        ], PageCatalogResolver::breadcrumb(PageHeadTestCatalog::REGION_HISTORY));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, 'label' => 'Names'],
        ], PageCatalogResolver::head(HilosPageConstants::HILOS_I18N_COUNTRY, new PageRouteParams([]))?->pageTabs);
    }

    public function testUnknownExternalDashboardAndDisabledOwnersHaveNoHead(): void
    {
        PageHeadTestHilos::initBrowser();
        foreach (['unknown', HilosPageConstants::HILOS_DASHBOARD, PageHeadTestCatalog::OUTSIDE_ENTITY] as $page) {
            self::assertNull(PageCatalogResolver::rowOwner($page));
            self::assertNull(PageCatalogResolver::head($page, new PageRouteParams([])));
        }
        self::assertSame([], PageCatalogResolver::breadcrumb('unknown'));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_PROFILE, 'label' => 'Profile'],
        ], PageCatalogResolver::breadcrumb(HilosPageConstants::HILOS_PROFILE_SIGN_IN));

        PageCatalogResolverTestHilos::initBrowser();
        self::assertSame(
            PageCatalogResolverTestCatalog::MODERATION,
            PageCatalogResolver::rowOwner(PageCatalogResolverTestCatalog::MODERATION_QUEUE),
        );
        self::assertNull(PageCatalogResolver::head(PageCatalogResolverTestCatalog::MODERATION_QUEUE, new PageRouteParams([])));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
            ['page' => PageCatalogResolverTestCatalog::MODERATION, 'label' => 'Moderation'],
            ['page' => PageCatalogResolverTestCatalog::MODERATION_QUEUE, 'label' => 'Queue'],
        ], PageCatalogResolver::breadcrumb(PageCatalogResolverTestCatalog::MODERATION_QUEUE));
    }

    public function testTabApplicabilityIsRecomputedForEachSubscriptionAndPrunesDescendants(): void
    {
        PageHeadTestHilos::initBrowser();
        $enabled = PageCatalogResolver::head(HilosPageConstants::HILOS_I18N, new PageRouteParams(['variant' => 'enabled']));
        $disabled = PageCatalogResolver::head(HilosPageConstants::HILOS_I18N, new PageRouteParams(['variant' => 'disabled']));

        self::assertNotNull($enabled);
        self::assertNotNull($disabled);
        self::assertSame([
            HilosPageConstants::HILOS_I18N,
            HilosPageConstants::HILOS_I18N_COUNTRIES,
            PageHeadTestCatalog::GAPS,
            PageHeadTestCatalog::MACHINE,
            PageHeadTestCatalog::FINDINGS,
        ], array_column($enabled->pageTabs, 'page'));
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_I18N, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_I18N_COUNTRIES, 'label' => 'Countries'],
            ['page' => PageHeadTestCatalog::FINDINGS, 'label' => 'Other findings'],
        ], $disabled->pageTabs);
        self::assertSame($enabled->pageBreadcrumb, $disabled->pageBreadcrumb);
    }

    public function testAnUnregisteredPageIsOmittedEvenWhenTheRouterReportsItServed(): void
    {
        PageHeadTestHilos::initBrowser();
        Hilos::$sr = $this->createStub(SignalRouter::class);
        Hilos::$sr->method('servesPage')->willReturnCallback(
            static fn (string $page): bool => $page !== PageHeadTestCatalog::UNSERVED,
        );

        $head = PageCatalogResolver::head(HilosPageConstants::HILOS_I18N, new PageRouteParams(['variant' => 'enabled']));

        self::assertNotNull($head);
        self::assertNotContains(PageHeadTestCatalog::MISSING, array_column($head->pageTabs, 'page'));
        self::assertNotContains(PageHeadTestCatalog::MISSING_CHILD, array_column($head->pageTabs, 'page'));
    }

    public function testProjectSectionsComeBeforeTheFrameworkOnes(): void
    {
        PageCatalogResolverTestHilos::initBrowser();

        self::assertSame(
            [
                'Moderation',
                'People',
                'Product',
                'Platform',
                'Observability',
                'Intelligence',
                'Money',
            ],
            array_column(PageCatalogResolver::dashboardSections(), PageCatalogConstants::SECTION_TITLE),
        );
    }

    /**
     * Without a project provider the framework catalog is the whole of it, which is what the stub
     * on the base facade buys: a project owning no admin pages declares nothing.
     */
    public function testTheStubAddsNothing(): void
    {
        Hilos::initBrowser();

        self::assertArrayNotHasKey(PageCatalogResolverTestCatalog::MODERATION, PageCatalogResolver::catalog());
        self::assertSame(HilosPageCatalog::DASHBOARD_SECTIONS, PageCatalogResolver::dashboardSections());
    }

    /**
     * Holds the adopted Legal section of one facade: four tabs, one crumb trail, Revision as its own
     * owner, and Documents dropping out of the row once the server stops serving it.
     *
     * @param class-string<Hilos> $facade Facade whose provider adopts the Legal section
     */
    private function assertLegalSectionHead(string $facade): void
    {
        Hilos::$sr = new PageHeadTestSignalRouter();
        $facade::initBrowser();
        foreach ([HilosPageConstants::HILOS_LEGAL, HilosPageConstants::HILOS_LEGAL_DOCUMENTS,
            HilosPageConstants::HILOS_LEGAL_ACCEPTANCES, HilosPageConstants::HILOS_LEGAL_SETTINGS] as $page) {
            $head = PageCatalogResolver::head($page, new PageRouteParams([]));
            self::assertNotNull($head, $facade . ': ' . $page);
            self::assertSame([
                'page' => HilosPageConstants::HILOS_LEGAL,
                'label' => 'Legal',
                'lead' => 'What the project declares, and who accepted it.',
            ], $head->pageHeadOwner, $facade);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_LEGAL, 'label' => 'Legal'],
            ], $head->pageBreadcrumb, $facade);
            self::assertSame([
                ['page' => HilosPageConstants::HILOS_LEGAL, 'label' => 'Overview'],
                ['page' => HilosPageConstants::HILOS_LEGAL_DOCUMENTS, 'label' => 'Documents'],
                ['page' => HilosPageConstants::HILOS_LEGAL_ACCEPTANCES, 'label' => 'Acceptances'],
                ['page' => HilosPageConstants::HILOS_LEGAL_SETTINGS, 'label' => 'Settings'],
            ], $head->pageTabs, $facade);
        }
        self::assertSame(
            HilosPageConstants::HILOS_LEGAL_REVISION,
            PageCatalogResolver::rowOwner(HilosPageConstants::HILOS_LEGAL_REVISION),
            $facade,
        );
        $revisionHead = PageCatalogResolver::head(
            HilosPageConstants::HILOS_LEGAL_REVISION,
            new PageRouteParams(['documentKey' => 'terms', 'revisionId' => 'declared']),
        );
        self::assertSame(HilosPageConstants::HILOS_LEGAL_REVISION, $revisionHead->pageHeadOwner['page']);

        Hilos::$sr = $this->createStub(SignalRouter::class);
        Hilos::$sr->method('servesPage')->willReturnCallback(static fn (string $page): bool => $page !== HilosPageConstants::HILOS_LEGAL_DOCUMENTS);
        self::assertSame([
            ['page' => HilosPageConstants::HILOS_LEGAL, 'label' => 'Overview'],
            ['page' => HilosPageConstants::HILOS_LEGAL_ACCEPTANCES, 'label' => 'Acceptances'],
            ['page' => HilosPageConstants::HILOS_LEGAL_SETTINGS, 'label' => 'Settings'],
        ], PageCatalogResolver::head(HilosPageConstants::HILOS_LEGAL, new PageRouteParams([]))->pageTabs, $facade);
    }
}

/**
 * Page catalog fixture: one section of its own, one page under it, one framework page renamed.
 */
final class PageCatalogResolverTestCatalog implements PageCatalogProviderInterface
{
    public const string MODERATION = 'moderation';

    public const string MODERATION_QUEUE = 'moderation_queue';

    /**
     * @return array<string, array{
     *     label: string, lead: string, parent?: string,
     *     breadcrumb?: string, entity?: bool, pageHead?: bool
     * }> Pages of the fixture project
     */
    public static function pages(): array
    {
        return [
            self::MODERATION => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Moderation',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Reported messages and the operators who judge them.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            ],
            self::MODERATION_QUEUE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Queue',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Reports waiting for a moderator.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::MODERATION,
                PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Short queue',
                PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
            ],
            HilosPageConstants::HILOS_I18N => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Languages of the product',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Product copy in every language it ships in.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
                PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Workspace',
                PageCatalogConstants::CATALOG_ENTRY_ENTITY => false,
                PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => false,
            ],
        ];
    }

    /**
     * @return list<array{title: string, description: string, items: list<string>}> Sections of the fixture project
     */
    public static function dashboardSections(): array
    {
        return [
            [
                PageCatalogConstants::SECTION_TITLE => 'Moderation',
                PageCatalogConstants::SECTION_DESCRIPTION => 'What this product adds to the panel.',
                PageCatalogConstants::SECTION_ITEMS => [self::MODERATION],
            ],
        ];
    }
}

/**
 * Facade fixture naming a page catalog of its own.
 *
 * Abstract because the merge is answered from constants alone: no layer is built from this class,
 * and leaving createDb() unimplemented says so more plainly than a DB context no test would reach.
 */
abstract class PageCatalogResolverTestHilos extends Hilos
{
    protected const string PAGE_CATALOG = PageCatalogResolverTestCatalog::class;
}

/** The ecommerce-shop provider as its running facade binds it, with no page served. */
abstract class EcommerceRefusalTrailTestHilos extends Hilos
{
    protected const string PAGE_CATALOG = EcommercePageCatalog::class;
}

/**
 * Catalog fixture with a branch of its own outside the admin tree: a root, a section whose
 * explicit empty caption omits its link, and a leaf whose empty caption falls back to its label.
 */
final class RefusalTrailTestCatalog implements PageCatalogProviderInterface
{
    public const string STOREFRONT = 'storefront';

    public const string STOREFRONT_SHELF = 'storefront_shelf';

    public const string STOREFRONT_OFFERS = 'storefront_offers';

    /**
     * @return array<string, array{
     *     label: string, lead: string, parent?: string,
     *     breadcrumb?: string, entity?: bool, pageHead?: bool
     * }> Pages of the fixture project
     */
    public static function pages(): array
    {
        return [
            self::STOREFRONT => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Storefront',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'What buyers see.',
            ],
            self::STOREFRONT_SHELF => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Shelf',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Products on display.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::STOREFRONT,
                PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
            ],
            self::STOREFRONT_OFFERS => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Offers',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Products on sale this week.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::STOREFRONT_SHELF,
                PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => '',
            ],
        ];
    }

    /**
     * @return list<array{title: string, description: string, items: list<string>}> No dashboard sections
     */
    public static function dashboardSections(): array
    {
        return [];
    }
}

/** Facade binding the fixture with a branch outside the admin tree. */
abstract class RefusalTrailTestHilos extends Hilos
{
    protected const string PAGE_CATALOG = RefusalTrailTestCatalog::class;
}

/** Chat-like fixture: Security and its OAuth provider opt into the shared head locally. */
abstract class SecurityPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_SECURITY => PageHeadTestPage::class,
        HilosPageConstants::HILOS_SECURITY_2FA => PageHeadTestPage::class,
        HilosPageConstants::HILOS_SECURITY_STEP_UP => PageHeadTestPage::class,
        HilosPageConstants::HILOS_SECURITY_OAUTH => PageHeadTestPage::class,
        HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER => PageHeadTestPage::class,
        HilosPageConstants::HILOS_SECURITY_SIGN_IN_METHODS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_SECURITY_IMPERSONATION => PageHeadTestPage::class,
    ];

    protected const string PAGE_CATALOG = SecurityPageHeadTestCatalog::class;
}

/** Chat's complete section entry is used without the fixture's provider opt-in. */
abstract class ChatSecurityPageHeadTestHilos extends SecurityPageHeadTestHilos
{
    protected const string PAGE_CATALOG = ChatPageCatalog::class;
}

/** Security head adoption stays in this fixture rather than the framework catalog. */
final class SecurityPageHeadTestCatalog implements PageCatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Complete Security and provider entries for the fixture */
    public static function pages(): array
    {
        return [
            HilosPageConstants::HILOS_SECURITY => array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_SECURITY],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER => array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_SECURITY_OAUTH_PROVIDER],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
        ];
    }

    /** @return list<array{title: string, description: string, items: list<string>}> No additional dashboard groups */
    public static function dashboardSections(): array
    {
        return [];
    }
}

/** All Communications routes registered against the unadopted framework catalog. */
abstract class LegacyCommunicationsPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_COMMUNICATIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL => PageHeadTestPage::class,
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_CONFIGURATION => PageHeadTestPage::class,
        HilosPageConstants::HILOS_COMMUNICATIONS_DELIVERIES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL_FRAME => CommunicationsFramePageHeadTestPage::class,
    ];
}

/** The Vue adoption changes catalog metadata without changing registration or subscription ownership. */
abstract class CommunicationsPageHeadTestHilos extends LegacyCommunicationsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = CommunicationsPageHeadTestCatalog::class;
}

/** Full framework rows are required because the resolver replaces catalog entries as a whole. */
final class CommunicationsPageHeadTestCatalog implements PageCatalogProviderInterface
{
    /**
     * @return array<string, array{
     *     label: string, lead: string, parent?: string,
     *     breadcrumb?: string, entity?: bool, pageHead?: bool
     * }> Both Communications owners opted in
     */
    public static function pages(): array
    {
        return [
            HilosPageConstants::HILOS_COMMUNICATIONS => array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_COMMUNICATIONS],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
            HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL => array_replace(
                HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_COMMUNICATIONS_CHANNEL],
                [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
            ),
        ];
    }

    /** @return list<array{title: string, description: string, items: list<string>}> No additional sections */
    public static function dashboardSections(): array
    {
        return [];
    }
}

/** A legacy project serves the user overview without adopting its head. */
abstract class UserPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_USERS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_USER => PageHeadTestPage::class,
    ];
}

/** The chat provider supplies the full user row with the shared head enabled. */
abstract class ChatUserPageHeadTestHilos extends UserPageHeadTestHilos
{
    protected const string PAGE_CATALOG = ChatPageCatalog::class;
}

/** The Binance provider opts in independently of the chat provider. */
abstract class BinanceUserPageHeadTestHilos extends UserPageHeadTestHilos
{
    protected const string PAGE_CATALOG = BinancePageCatalog::class;
}

/** Test-only children are deliberately registered in reverse catalog order. */
abstract class ChatUserTabsPageHeadTestHilos extends ChatUserPageHeadTestHilos
{
    public const array PAGES = [
        ...parent::PAGES,
        HilosPageConstants::HILOS_USER_SESSIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_USER_ACCESS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_USER_ROLES => PageHeadTestPage::class,
    ];
}

/** The same future tabs use the Binance provider without adding production pages. */
abstract class BinanceUserTabsPageHeadTestHilos extends BinanceUserPageHeadTestHilos
{
    public const array PAGES = [
        ...parent::PAGES,
        HilosPageConstants::HILOS_USER_SESSIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_USER_ACCESS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_USER_ROLES => PageHeadTestPage::class,
    ];
}

/** All Logs pages, registered out of catalog order to exercise ordering independently. */
abstract class LogsPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_LOGS_VIEW => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LOGS_SETTINGS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LOGS_ROTATIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LOGS_WORKERS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LOGS_KEYS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LOGS => PageHeadTestPage::class,
    ];
}

/** Chat's real provider supplies the complete Logs opt-in. */
abstract class ChatLogsPageHeadTestHilos extends LogsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = ChatPageCatalog::class;
}

/** Binance's real provider supplies its own Logs opt-in. */
abstract class BinanceLogsPageHeadTestHilos extends LogsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = BinancePageCatalog::class;
}

/** Only Overview is served; the other catalog tabs must be absent. */
abstract class ChatLogsOverviewHeadTestHilos extends ChatLogsPageHeadTestHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_LOGS => PageHeadTestPage::class,
    ];
}

/** The Binance provider applies the same served-page filter. */
abstract class BinanceLogsOverviewHeadTestHilos extends BinanceLogsPageHeadTestHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_LOGS => PageHeadTestPage::class,
    ];
}

/** A legacy project serves Appearance without adopting its head. */
abstract class AppearancePageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_APPEARANCE => PageHeadTestPage::class,
    ];
}

/** The chat provider supplies the full Appearance row with the shared head enabled. */
abstract class ChatAppearancePageHeadTestHilos extends AppearancePageHeadTestHilos
{
    protected const string PAGE_CATALOG = ChatPageCatalog::class;
}

/** The Binance provider opts Appearance in independently of the chat provider. */
abstract class BinanceAppearancePageHeadTestHilos extends AppearancePageHeadTestHilos
{
    protected const string PAGE_CATALOG = BinancePageCatalog::class;
}

/** A legacy project serves Backups without adopting its head. */
abstract class BackupsPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_BACKUP => PageHeadTestPage::class,
    ];
}

/** The chat provider opts Backups into the shared head. */
abstract class ChatBackupsPageHeadTestHilos extends BackupsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = ChatPageCatalog::class;
}

/** The Binance provider opts Backups into the shared head independently. */
abstract class BinanceBackupsPageHeadTestHilos extends BackupsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = BinancePageCatalog::class;
}

/** The Tasks provider opts Backups into the shared head for React. */
abstract class TasksBackupsPageHeadTestHilos extends BackupsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = TasksPageCatalog::class;
}

/** The ecommerce-shop provider opts Backups into the shared head for React. */
abstract class EcommerceBackupsPageHeadTestHilos extends BackupsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = EcommercePageCatalog::class;
}

/** Settings is served directly from the framework catalog without a project override. */
abstract class SettingsPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_SETTINGS => PageHeadTestPage::class,
    ];
}

/** The Analytics overview and People share a row; its two entities never join it. */
abstract class AnalyticsPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_ANALYTICS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PEOPLE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PERSON => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION => PageHeadTestPage::class,
    ];
}

/** The Analytics section is served without either optional list page. */
abstract class AnalyticsOverviewOnlyHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_ANALYTICS => PageHeadTestPage::class,
    ];
}

/** Chat's real catalog supplies the Vue Analytics entity opt-ins. */
abstract class ChatAnalyticsPageHeadTestHilos extends AnalyticsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = ChatPageCatalog::class;
}

/** Binance's real catalog supplies the Vue Analytics entity opt-ins. */
abstract class BinanceAnalyticsPageHeadTestHilos extends AnalyticsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = BinancePageCatalog::class;
}

/** Tasks serves its React Analytics overview, Browser sessions, People, Person and session detail pages. */
abstract class TasksAnalyticsPageHeadTestHilos extends AnalyticsPageHeadTestHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_ANALYTICS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PEOPLE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PERSON => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION => PageHeadTestPage::class,
    ];

    protected const string PAGE_CATALOG = TasksPageCatalog::class;
}

/** Ecommerce Shop serves its React Analytics overview, Browser sessions, People, Person and session detail pages. */
abstract class EcommerceAnalyticsPageHeadTestHilos extends AnalyticsPageHeadTestHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_ANALYTICS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PEOPLE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PERSON => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION => PageHeadTestPage::class,
    ];

    protected const string PAGE_CATALOG = EcommercePageCatalog::class;
}

/** Polls serves its Angular Analytics overview, Browser sessions, People, Person and session detail pages. */
abstract class PollsAnalyticsPageHeadTestHilos extends AnalyticsPageHeadTestHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_ANALYTICS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PEOPLE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PERSON => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION => PageHeadTestPage::class,
    ];

    protected const string PAGE_CATALOG = PollsPageCatalog::class;
}

/** Online Testing serves its Angular Analytics overview, Browser sessions, People, Person and session detail pages. */
abstract class OnlineTestingAnalyticsPageHeadTestHilos extends AnalyticsPageHeadTestHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_ANALYTICS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PEOPLE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_PERSON => PageHeadTestPage::class,
        HilosPageConstants::HILOS_ANALYTICS_BROWSER_SESSION => PageHeadTestPage::class,
    ];

    protected const string PAGE_CATALOG = OnlineTestingPageCatalog::class;
}

/** The Maintenance owner is registered without its optional Circle view. */
abstract class MaintenanceOverviewHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_MAINTENANCE => PageHeadTestPage::class,
    ];
}

/** The same owner with both Maintenance pages registered. */
abstract class MaintenancePageHeadTestHilos extends MaintenanceOverviewHeadTestHilos
{
    public const array PAGES = [
        ...parent::PAGES,
        HilosPageConstants::HILOS_MAINTENANCE_CIRCLE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_MAINTENANCE_WORDS => PageHeadTestPage::class,
    ];
}

/** The framework catalog with both country pages registered. */
abstract class CountryPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_I18N_COUNTRY => PageHeadTestPage::class,
        HilosPageConstants::HILOS_I18N_COUNTRY_NAMES => PageHeadTestPage::class,
    ];
}

/** Real section metadata with entity branches and one served future frontend tab. */
abstract class I18nPageHeadTestHilos extends CountryPageHeadTestHilos
{
    public const array PAGES = [
        ...parent::PAGES,
        HilosPageConstants::HILOS_I18N => PageHeadTestPage::class,
        HilosPageConstants::HILOS_I18N_LANGUAGES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_I18N_LANGUAGE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_I18N_LANGUAGE_NAMES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_I18N_LANGUAGE_LOCALES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_I18N_COUNTRIES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_I18N_GROUPS => PageHeadTestPage::class,
    ];
}

/** Synthetic adoption boundaries and tabs; registration is separate from catalog membership. */
abstract class PageHeadTestHilos extends CountryPageHeadTestHilos
{
    public const array PAGES = [
        ...parent::PAGES,
        HilosPageConstants::HILOS_I18N => PageHeadTestPage::class,
        HilosPageConstants::HILOS_I18N_COUNTRIES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_USERS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_USER => PageHeadTestPage::class,
        PageHeadTestCatalog::ROLE => PageHeadTestPage::class,
        PageHeadTestCatalog::RIGHTS => PageHeadTestPage::class,
        PageHeadTestCatalog::REGION => PageHeadTestPage::class,
        PageHeadTestCatalog::REGION_HISTORY => PageHeadTestPage::class,
        PageHeadTestCatalog::GAPS => PageHeadTestConditionalTab::class,
        PageHeadTestCatalog::MACHINE => PageHeadTestPage::class,
        PageHeadTestCatalog::FINDINGS => PageHeadTestPage::class,
        PageHeadTestCatalog::MISSING_CHILD => PageHeadTestPage::class,
        PageHeadTestCatalog::UNSERVED => PageHeadTestUnservedTab::class,
        PageHeadTestCatalog::UNSERVED_CHILD => PageHeadTestPage::class,
    ];

    protected const string PAGE_CATALOG = PageHeadTestCatalog::class;
}

/** No head calculation may instantiate a page or its agent. */
class PageHeadTestPage extends AbstractPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = 'catalog-test';

    /** @param PageAgentInterface $agent Agent whose construction the resolver must never require */
    final public function __construct(PageAgentInterface $agent)
    {
        throw new LogicException('Tab eligibility must not construct pages.');
    }
}

final class PageHeadTestConditionalTab extends PageHeadTestPage
{
    /**
     * @param PageRouteParams $ownerParams Current owner's params; no separate child-tab params are needed
     * @return bool Whether this owner variant has the Gaps branch
     */
    public static function isTabApplicable(PageRouteParams $ownerParams): bool
    {
        return $ownerParams->getString('variant') === 'enabled';
    }
}

final class PageHeadTestUnservedTab extends PageHeadTestPage
{
    /**
     * @param PageRouteParams $ownerParams Unused because serving must be checked first
     * @return bool Never returned; an unserved tab must not be asked
     */
    public static function isTabApplicable(PageRouteParams $ownerParams): bool
    {
        throw new LogicException('Serving must be checked before applicability.');
    }
}

final class PageHeadTestSignalRouter extends SignalRouter
{
    /** @return class-string<Hilos> Facade bound by this test */
    protected function hilosClass(): string
    {
        return Hilos::appClass();
    }

    /**
     * @param string $page Candidate page key
     * @return bool Whether the registered page is served in this fixture
     */
    public function servesPage(string $page): bool
    {
        return $page !== PageHeadTestCatalog::UNSERVED && parent::servesPage($page);
    }
}

/** Catalog boundary fixture covering entity nesting, repeated captions and pruned tab branches. */
final class PageHeadTestCatalog implements PageCatalogProviderInterface
{
    public const string ROLES_LIST = 'roles_list';
    public const string ROLE = 'role';
    public const string RIGHTS = 'role_rights';
    public const string REGION = 'country_region';
    public const string REGION_HISTORY = 'country_region_history';
    public const string GAPS = 'i18n_gaps';
    public const string MACHINE = 'i18n_gaps_machine';
    public const string FINDINGS = 'i18n_findings';
    public const string MISSING = 'i18n_missing';
    public const string MISSING_CHILD = 'i18n_missing_child';
    public const string UNSERVED = 'i18n_unserved';
    public const string UNSERVED_CHILD = 'i18n_unserved_child';
    public const string OUTSIDE_ENTITY = 'outside_entity';

    /**
     * @return array<string, array{
     *     label: string, lead: string, parent?: string,
     *     breadcrumb?: string, entity?: bool, pageHead?: bool
     * }> Fixture catalog metadata
     */
    public static function pages(): array
    {
        return [
            HilosPageConstants::HILOS_I18N => self::entry(
                'Translation workspace', HilosPageConstants::HILOS_DASHBOARD, breadcrumb: '', pageHead: true,
            ),
            HilosPageConstants::HILOS_ROLES => self::entry('Roles', HilosPageConstants::HILOS_DASHBOARD, pageHead: true),
            self::ROLES_LIST => self::entry('Roles', HilosPageConstants::HILOS_ROLES),
            self::ROLE => self::entry('Role title', self::ROLES_LIST, breadcrumb: 'Role', entity: true, pageHead: true),
            self::RIGHTS => self::entry('Rights title', self::ROLE, breadcrumb: 'Rights'),
            HilosPageConstants::HILOS_USERS => self::entry('Users', HilosPageConstants::HILOS_DASHBOARD, pageHead: true),
            HilosPageConstants::HILOS_USER => self::entry('User', HilosPageConstants::HILOS_USERS, entity: true, pageHead: true),
            self::REGION => self::entry('Region title', HilosPageConstants::HILOS_I18N_COUNTRY_NAMES, breadcrumb: 'Region', entity: true),
            self::REGION_HISTORY => self::entry('Region history', self::REGION),
            self::GAPS => self::entry('Gaps title', HilosPageConstants::HILOS_I18N, breadcrumb: 'Gaps', pageHead: true),
            self::FINDINGS => self::entry('Other findings', HilosPageConstants::HILOS_I18N),
            self::MACHINE => self::entry('Machine', self::GAPS),
            self::MISSING => self::entry('Missing', HilosPageConstants::HILOS_I18N),
            self::MISSING_CHILD => self::entry('Missing child', self::MISSING),
            self::UNSERVED => self::entry('Unserved', HilosPageConstants::HILOS_I18N),
            self::UNSERVED_CHILD => self::entry('Unserved child', self::UNSERVED),
            self::OUTSIDE_ENTITY => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Outside entity',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'An entity outside the supported branches.',
                PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
                PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
            ],
        ];
    }

    /** @return list<array{title: string, description: string, items: list<string>}> No additional dashboard groups */
    public static function dashboardSections(): array
    {
        return [];
    }

    /**
     * @param string $label Page title
     * @param string $parent Parent page key
     * @param ?string $breadcrumb Explicit caption, or null to omit the field
     * @param bool $entity Entity boundary
     * @param bool $pageHead Shared head switch
     * @return array{label: string, lead: string, parent: string, breadcrumb?: string, entity: bool, pageHead: bool} Catalog entry
     */
    private static function entry(
        string $label,
        string $parent,
        ?string $breadcrumb = null,
        bool $entity = false,
        bool $pageHead = false,
    ): array {
        $entry = [
            PageCatalogConstants::CATALOG_ENTRY_LABEL => $label,
            PageCatalogConstants::CATALOG_ENTRY_LEAD => $label . ' lead.',
            PageCatalogConstants::CATALOG_ENTRY_PARENT => $parent,
            PageCatalogConstants::CATALOG_ENTRY_ENTITY => $entity,
            PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => $pageHead,
        ];
        if ($breadcrumb !== null) {
            $entry[PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB] = $breadcrumb;
        }

        return $entry;
    }
}

/** Register the whole Node owner while retaining the legacy Daemon root. */
abstract class DaemonPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_DAEMON => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_PLACEMENT => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_NODE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_WORKERS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_AGENTS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_CRON => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_WEBSOCKETS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_HTTP_SERVER => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_ENV => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_ENV_ORPHANS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_DAEMON_ENV_MISMATCH => PageHeadTestPage::class,
    ];
}

abstract class StatusPageCatalogHilos extends Hilos
{
    public const array PAGES = [StatusPageCatalogPage::PAGE => StatusPageCatalogPage::class,
        StatusPageCatalogComponentsPage::PAGE => StatusPageCatalogComponentsPage::class,
        StatusPageCatalogSubscribersPage::PAGE => StatusPageCatalogSubscribersPage::class];
}

abstract class StatusPageCatalogOverviewOnlyHilos extends Hilos
{
    public const array PAGES = [StatusPageCatalogPage::PAGE => StatusPageCatalogPage::class];
}

final class StatusPageCatalogPage extends AbstractHilosStatusPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class StatusPageCatalogComponentsPage extends AbstractHilosStatusComponentsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

/** Communications head adoption from the Chat project's full provider. */
abstract class ChatCommunicationsPageHeadTestHilos extends LegacyCommunicationsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = ChatPageCatalog::class;
}

/** Communications head adoption from the Binance project's full provider. */
abstract class BinanceCommunicationsPageHeadTestHilos extends LegacyCommunicationsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = BinancePageCatalog::class;
}

/** Communications head adoption from the Tasks project's full provider. */
abstract class TasksCommunicationsPageHeadTestHilos extends LegacyCommunicationsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = TasksPageCatalog::class;
}

/** Communications head adoption from the Ecommerce project's full provider. */
abstract class EcommerceCommunicationsPageHeadTestHilos extends LegacyCommunicationsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = EcommercePageCatalog::class;
}

/** Communications head adoption from the Polls project's full provider. */
abstract class PollsCommunicationsPageHeadTestHilos extends LegacyCommunicationsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = PollsPageCatalog::class;
}

/** Communications head adoption from the Online Testing project's full provider. */
abstract class OnlineTestingCommunicationsPageHeadTestHilos extends LegacyCommunicationsPageHeadTestHilos
{
    protected const string PAGE_CATALOG = OnlineTestingPageCatalog::class;
}

/** A served moderation section and kind overview with Rules intentionally unserved. */
abstract class ModerationKindPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_MODERATION => PageHeadTestPage::class,
        HilosPageConstants::HILOS_MODERATION_KIND => PageHeadTestPage::class,
    ];
}

/** Both kind tabs served without making either one a tab of the section. */
abstract class ModerationKindRulesPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_MODERATION => PageHeadTestPage::class,
        HilosPageConstants::HILOS_MODERATION_KIND => PageHeadTestPage::class,
        HilosPageConstants::HILOS_MODERATION_KIND_RULES => PageHeadTestPage::class,
    ];
}

final class CommunicationsFramePageHeadTestPage extends AbstractHilosCommunicationsChannelFramePage
{
}

/** Catalog-only adoption fixture; project adoption remains independent. */
abstract class ChangeLogHeadHilos extends Hilos
{
    protected const string PAGE_CATALOG = ChangeLogHeadCatalog::class;

    public const array PAGES = [
        HilosPageConstants::HILOS_CHANGE_LOG => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_FEED => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_TABLES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_NOISY => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_TABLE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_TABLE_COLUMNS => ConditionalTableHeadPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_TABLE_TRIGGERS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_TABLE_HISTORY => ConditionalTableHeadPage::class,
    ];
}

abstract class ChangeLogOverviewOnlyHeadHilos extends ChangeLogHeadHilos
{
    public const array PAGES = [HilosPageConstants::HILOS_CHANGE_LOG => PageHeadTestPage::class];
}

final class ChangeLogHeadCatalog implements PageCatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Complete framework owner opted in for the fixture */
    public static function pages(): array
    {
        return [HilosPageConstants::HILOS_CHANGE_LOG => array_replace(
            HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG],
            [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
        )];
    }

    /** @return array Empty project sections */
    public static function dashboardSections(): array
    {
        return [];
    }
}

/** All registered Change Log pages without project head adoption. */
abstract class ChangeLogDefaultHeadHilos extends Hilos
{
    public const array PAGES = ChangeLogHeadHilos::PAGES;
}

/** Chat's real complete owner entry. */
abstract class ChatChangeLogHeadHilos extends ChangeLogHeadHilos
{
    protected const string PAGE_CATALOG = ChatPageCatalog::class;
}

/** Binance's real complete owner entry. */
abstract class BinanceChangeLogHeadHilos extends ChangeLogHeadHilos
{
    protected const string PAGE_CATALOG = BinancePageCatalog::class;
}

/** Polls' real complete Change Log entries. */
abstract class PollsChangeLogHeadHilos extends ChangeLogHeadHilos
{
    protected const string PAGE_CATALOG = PollsPageCatalog::class;
}

/** Online Testing's real complete Change Log entries. */
abstract class OnlineTestingChangeLogHeadHilos extends ChangeLogHeadHilos
{
    protected const string PAGE_CATALOG = OnlineTestingPageCatalog::class;
}

/** Tasks' real React provider entry for the Change Log section. */
abstract class TasksChangeLogHeadHilos extends ChangeLogHeadHilos
{
    protected const string PAGE_CATALOG = TasksPageCatalog::class;
}

/** Ecommerce Shop's real React provider entry for the Change Log section. */
abstract class EcommerceChangeLogHeadHilos extends ChangeLogHeadHilos
{
    protected const string PAGE_CATALOG = EcommercePageCatalog::class;
}

/** Unserved Noisy and conditionally applicable Feed in Chat. */
abstract class ChatChangeLogPartialHeadHilos extends ChatChangeLogHeadHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_CHANGE_LOG_TABLES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_FEED => PageHeadTestConditionalTab::class,
        HilosPageConstants::HILOS_CHANGE_LOG => PageHeadTestPage::class,
    ];
}

/** The same serving boundary in Binance, independently of registration order. */
abstract class BinanceChangeLogPartialHeadHilos extends BinanceChangeLogHeadHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_CHANGE_LOG_TABLES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_FEED => PageHeadTestConditionalTab::class,
        HilosPageConstants::HILOS_CHANGE_LOG => PageHeadTestPage::class,
    ];
}

/** Unserved Noisy and conditionally applicable Feed in Polls. */
abstract class PollsChangeLogPartialHeadHilos extends PollsChangeLogHeadHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_CHANGE_LOG_TABLES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_FEED => PageHeadTestConditionalTab::class,
        HilosPageConstants::HILOS_CHANGE_LOG => PageHeadTestPage::class,
    ];
}

/** Unserved Noisy and conditionally applicable Feed in Tasks. */
abstract class TasksChangeLogPartialHeadHilos extends TasksChangeLogHeadHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_CHANGE_LOG_TABLES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_FEED => PageHeadTestConditionalTab::class,
        HilosPageConstants::HILOS_CHANGE_LOG => PageHeadTestPage::class,
    ];
}

/** Unserved Noisy and conditionally applicable Feed in Online Testing. */
abstract class OnlineTestingChangeLogPartialHeadHilos extends OnlineTestingChangeLogHeadHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_CHANGE_LOG_TABLES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_FEED => PageHeadTestConditionalTab::class,
        HilosPageConstants::HILOS_CHANGE_LOG => PageHeadTestPage::class,
    ];
}

/** The same serving boundary in Ecommerce Shop. */
abstract class EcommerceChangeLogPartialHeadHilos extends EcommerceChangeLogHeadHilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_CHANGE_LOG_TABLES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_CHANGE_LOG_FEED => PageHeadTestConditionalTab::class,
        HilosPageConstants::HILOS_CHANGE_LOG => PageHeadTestPage::class,
    ];
}

abstract class TableEntityHeadHilos extends ChangeLogHeadHilos
{
    protected const string PAGE_CATALOG = TableEntityHeadCatalog::class;
}

final class TableEntityHeadCatalog implements PageCatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Fixture adoption of the nested table owner */
    public static function pages(): array
    {
        return ChangeLogHeadCatalog::pages() + [HilosPageConstants::HILOS_CHANGE_LOG_TABLE => array_replace(
            HilosPageCatalog::CATALOG[HilosPageConstants::HILOS_CHANGE_LOG_TABLE],
            [PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true],
        )];
    }

    /** @return array Empty project sections */
    public static function dashboardSections(): array
    {
        return [];
    }
}

final class ConditionalTableHeadPage extends AbstractPage
{
    /**
     * @param PageRouteParams $ownerParams Fixture table address
     * @return bool Whether this fixture table carries a journal label
     */
    public static function isTabApplicable(PageRouteParams $ownerParams): bool
    {
        return $ownerParams->getString('tableId') === 'tracked';
    }
}

final class StatusPageCatalogSubscribersPage extends AbstractHilosStatusSubscribersPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

/** The installed Nodes page joins the existing owner only in cluster mode. */
abstract class MaintenanceNodesHeadTestHilos extends MaintenancePageHeadTestHilos
{
    public const array PAGES = [
        ...parent::PAGES,
        HilosPageConstants::HILOS_MAINTENANCE_NODES => MaintenanceNodesHeadTestPage::class,
    ];
}

final class MaintenanceNodesHeadTestPage extends AbstractHilosMaintenanceNodesPage
{
}

/** The real profile catalog extended only with test project pages and an entity boundary. */
final class ProfilePageHeadTestCatalog implements PageCatalogProviderInterface
{
    public const string EXAMPLE = 'project_profile_example';
    public const string ENTITY = 'project_profile_entity';
    public const string ENTITY_CHILD = 'project_profile_entity_details';

    /**
     * @return array<string, array<string, mixed>> Profile metadata and a project extension with an entity boundary
     */
    public static function pages(): array
    {
        $pages = array_intersect_key(HilosPageCatalog::CATALOG, array_flip([
            HilosPageConstants::HILOS_PROFILE,
            HilosPageConstants::HILOS_PROFILE_SIGN_IN,
            HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS,
            HilosPageConstants::HILOS_PROFILE_SESSIONS,
            HilosPageConstants::HILOS_PROFILE_DEVICES,
            HilosPageConstants::HILOS_PROFILE_SECURITY,
            HilosPageConstants::HILOS_PROFILE_AGREEMENTS,
            HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY,
            HilosPageConstants::HILOS_PROFILE_DATA,
        ]));

        return $pages + [
            self::EXAMPLE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Project profile example',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A project profile fixture.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_PROFILE,
                PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Project section',
            ],
            self::ENTITY => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Project entity',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A nested profile entity.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::EXAMPLE,
                PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Entity',
                PageCatalogConstants::CATALOG_ENTRY_ENTITY => true,
                PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
            ],
            self::ENTITY_CHILD => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Entity details',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'A tab of the nested entity.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => self::ENTITY,
                PageCatalogConstants::CATALOG_ENTRY_BREADCRUMB => 'Details',
            ],
        ];
    }

    /** @return list<array{title: string, description: string, items: list<string>}> No dashboard sections */
    public static function dashboardSections(): array
    {
        return [];
    }
}

/** All Legal pages served with the default, unadopted framework catalog. */
abstract class LegacyLegalPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_LEGAL => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENTS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENT => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENT_SET => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENT_DEVIATIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENT_REVISIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_REVISION => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_REVISION_TEXT => PageHeadLegalRevisionTextPage::class,
        HilosPageConstants::HILOS_LEGAL_ACCEPTANCES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_SETTINGS => PageHeadTestPage::class,
    ];
}

/** Tasks adopts Legal, Document and Revision through its production provider. */
abstract class TasksLegalPageHeadTestHilos extends LegacyLegalPageHeadTestHilos
{
    protected const string PAGE_CATALOG = TasksPageCatalog::class;
    protected const ?string LEGAL_CATALOG = RevisionPageHeadLegalCatalog::class;
}

/** Polls adopts Legal, Document and Revision through its production provider. */
abstract class PollsLegalPageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_LEGAL => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENTS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENT => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENT_SET => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENT_DEVIATIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_DOCUMENT_REVISIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_REVISION => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_REVISION_TEXT => PageHeadLegalRevisionTextPage::class,
        HilosPageConstants::HILOS_LEGAL_ACCEPTANCES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_LEGAL_SETTINGS => PageHeadTestPage::class,
    ];

    protected const string PAGE_CATALOG = PollsPageCatalog::class;
    protected const ?string LEGAL_CATALOG = RevisionPageHeadLegalCatalog::class;
}

/** Chat adopts Legal, Document and Revision through its production provider. */
abstract class ChatLegalPageHeadTestHilos extends LegacyLegalPageHeadTestHilos
{
    protected const string PAGE_CATALOG = ChatPageCatalog::class;
    protected const ?string LEGAL_CATALOG = RevisionPageHeadLegalCatalog::class;
}

/** Real Text policy served by an isolated catalog fixture. */
final class PageHeadLegalRevisionTextPage extends AbstractHilosLegalRevisionTextPage
{
}

/** Supplies one declaration beside requested revisions that exist only on record. */
final class RevisionPageHeadLegalCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> The declared revision */
    public static function revisions(): array
    {
        return ['terms' => [new LegalRevision(
            LegalDocument::TERMS, 'declared', '2026-01-01', 1, LegalSignificance::EDITORIAL, '2026-01-01', [],
        )]];
    }
}

/** Registers the test profile pages without changing any product facade. */
abstract class ProfilePageHeadTestHilos extends Hilos
{
    public const array PAGES = [
        HilosPageConstants::HILOS_PROFILE => PageHeadTestPage::class,
        HilosPageConstants::HILOS_PROFILE_SIGN_IN => PageHeadTestPage::class,
        HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_PROFILE_SESSIONS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_PROFILE_DEVICES => PageHeadTestPage::class,
        HilosPageConstants::HILOS_PROFILE_SECURITY => PageHeadTestPage::class,
        HilosPageConstants::HILOS_PROFILE_AGREEMENTS => PageHeadTestPage::class,
        HilosPageConstants::HILOS_PROFILE_AGREEMENTS_HISTORY => PageHeadTestPage::class,
        HilosPageConstants::HILOS_PROFILE_DATA => PageHeadTestPage::class,
        ProfilePageHeadTestCatalog::EXAMPLE => PageHeadTestPage::class,
        ProfilePageHeadTestCatalog::ENTITY => PageHeadTestPage::class,
        ProfilePageHeadTestCatalog::ENTITY_CHILD => PageHeadTestPage::class,
    ];

    protected const string PAGE_CATALOG = ProfilePageHeadTestCatalog::class;
}

abstract class ProfileConditionalHeadTestHilos extends ProfilePageHeadTestHilos
{
    public const array PAGES = [
        ...parent::PAGES,
        HilosPageConstants::HILOS_PROFILE_AGREEMENTS => PageHeadTestConditionalTab::class,
    ];
}

abstract class ProfileNotificationsOnlyHeadTestHilos extends ProfilePageHeadTestHilos
{
    public const array PAGES = [HilosPageConstants::HILOS_PROFILE_NOTIFICATIONS => PageHeadTestPage::class];
}

abstract class ProfileUnservedRootHeadTestHilos extends ProfileNotificationsOnlyHeadTestHilos
{
    public const array PAGES = [
        ...parent::PAGES,
        HilosPageConstants::HILOS_PROFILE => PageHeadTestUnservedTab::class,
    ];
}
