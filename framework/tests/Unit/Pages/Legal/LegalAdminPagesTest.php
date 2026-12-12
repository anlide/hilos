<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Pages\Legal;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\Exception\PageResourceNotFoundException;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\AdminViewMode\WireField;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Database\View\Collection\LegalAcceptances;
use Hilos\Hilos;
use Hilos\Legal\DTO\LegalOverviewData;
use Hilos\Legal\DTO\LegalOverviewDocumentData;
use Hilos\Legal\Exception\UnknownRevisionException;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSignificance;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Legal\LegalTally;
use Hilos\Legal\StandardSet;
use Hilos\Legal\StandardSetCatalog;
use Hilos\Pages\Legal\AbstractHilosLegalAcceptancesPage;
use Hilos\Pages\Legal\AbstractHilosLegalDocumentPage;
use Hilos\Pages\Legal\AbstractHilosLegalDocumentSetPage;
use Hilos\Pages\Legal\AbstractHilosLegalDocumentDeviationsPage;
use Hilos\Pages\Legal\AbstractHilosLegalDocumentRevisionsPage;
use Hilos\Pages\Legal\AbstractHilosLegalDocumentsPage;
use Hilos\Pages\Legal\AbstractHilosLegalPage;
use Hilos\Pages\Legal\AbstractHilosLegalRevisionPage;
use Hilos\Pages\Legal\AbstractHilosLegalRevisionTextPage;
use Hilos\Pages\Legal\AbstractHilosLegalSettingsPage;
use Hilos\Pages\Legal\DTO\HilosLegalSettingSetActionDTO;
use Hilos\Pages\Legal\LegalAdminAudience;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tables\Legal\HilosLegalChecksTable;
use Hilos\Tables\Legal\HilosLegalDocumentsTable;
use Hilos\Tables\Legal\HilosLegalRevisionsTable;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/** First-response contents, catalog refusal and validation at the read-only admin boundary. */
final class LegalAdminPagesTest extends LegalAdminTestCase
{
    private const string SETTINGS_ACCEPT_KEY = 'legal-settings-admin';
    private const string SETTINGS_REQUEST_ID = '1';

    /** @return array<string, array{class-string<AbstractHilosLegalDocumentPage>}> All document pages */
    public static function documentPages(): array
    {
        return [
            'overview' => [LegalDocumentPageFixture::class],
            'set' => [LegalDocumentSetPageFixture::class],
            'deviations' => [LegalDocumentDeviationsPageFixture::class],
            'revisions' => [LegalDocumentRevisionsPageFixture::class],
        ];
    }

    /** @return array<string, array{string, class-string<AbstractHilosPage>, array<string, string>}> Page answers and their routes */
    public static function pageWireContracts(): array
    {
        $document = ['documentKey' => 'terms'];
        $revision = [...$document, 'revisionId' => 'current'];

        return [
            'overview' => ['page/hilos_legal.json', LegalRootPageFixture::class, []],
            'documents' => ['page/hilos_legal_documents.json', LegalDocumentsPageFixture::class, []],
            'document' => ['page/hilos_legal_document.json', LegalDocumentPageFixture::class, $document],
            'document-set' => ['page/hilos_legal_document_set.json', LegalDocumentSetPageFixture::class, $document],
            'document-deviations' => ['page/hilos_legal_document_deviations.json', LegalDocumentDeviationsPageFixture::class, $document],
            'document-revisions' => ['page/hilos_legal_document_revisions.json', LegalDocumentRevisionsPageFixture::class, $document],
            'revision' => ['page/hilos_legal_revision.json', LegalRevisionPageFixture::class, $revision],
            'revision-text' => ['page/hilos_legal_revision_text.json', LegalRevisionTextPageFixture::class, $revision],
            'settings' => ['page/hilos_legal_settings.json', LegalSettingsPageFixture::class, []],
        ];
    }

    /**
     * @param string $sample Wire contract address
     * @param class-string<AbstractHilosPage> $pageClass Page answering the subscription
     * @param array<string, string> $params Route keys of the subscription
     */
    #[DataProvider('pageWireContracts')]
    public function testSendsThePageAnswerOfItsWireContractSample(string $sample, string $pageClass, array $params): void
    {
        LegalPageWireHilos::initBrowser(Hilos::$browser);

        WireContract::read($sample)->prove([
            'admin' => function (WireContractCase $case) use ($pageClass, $params): void {
                $case->assertSent(WireContractServer::frame($this->pageAnswerFrame($pageClass, $params)));
            },
        ]);
    }

    public function testEveryLegalPageRequiresAdmin(): void
    {
        foreach ([
            AbstractHilosLegalPage::class,
            AbstractHilosLegalDocumentsPage::class,
            AbstractHilosLegalDocumentPage::class,
            AbstractHilosLegalDocumentSetPage::class,
            AbstractHilosLegalDocumentDeviationsPage::class,
            AbstractHilosLegalDocumentRevisionsPage::class,
            AbstractHilosLegalRevisionPage::class,
            AbstractHilosLegalRevisionTextPage::class,
            AbstractHilosLegalAcceptancesPage::class,
            AbstractHilosLegalSettingsPage::class,
        ] as $page) {
            self::assertSame(PageAccessLevel::ADMIN, $page::ACCESS_LEVEL);
        }
    }

    public function testDocumentsIsAReadOnlyRouteWithOnlyItsBrowserSubscription(): void
    {
        self::assertSame(PageReach::ROUTE, AbstractHilosLegalDocumentsPage::REACH);
        self::assertSame('hilos_legal_documents', AbstractHilosLegalDocumentsPage::PAGE);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENTS,
        ], AbstractHilosLegalDocumentsPage::BROWSER);
        self::assertSame('subscription_page_hilos_legal_documents', HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENTS);
        self::assertSame([], AbstractHilosLegalDocumentsPage::ACTIONS);
        self::assertSame([], AbstractHilosLegalDocumentsPage::READING_ACTIONS);
        self::assertSame([], AbstractHilosLegalDocumentsPage::SIGNALS);
        self::assertTrue(new HilosPageFactory($this->createMock(PageAgentInterface::class), Hilos::class)
            ->hasPage(AbstractHilosLegalDocumentsPage::PAGE));
        self::assertSame(['legalCatalogRefusal' => null], $this->payload(LegalDocumentsPageFixture::class, [])->data);
        self::assertSame(0, $this->reads->reads);

        $page = new LegalDocumentsPageFixture($this->createMock(PageAgentInterface::class));
        new ReflectionMethod($page, 'onSubscribeAfterResponse')->invoke($page, 'documents', new PageRouteParams([]));
        self::assertSame(['documents' => 'hilos_legal_documents'], new ReflectionProperty(LegalAdminAudience::class, 'subscribers')->getValue());
        $page->onUnsubscribe('documents');
        self::assertSame([], new ReflectionProperty(LegalAdminAudience::class, 'subscribers')->getValue());
    }

    /** All tabs reuse the exact declaration contract and own no mutation or extra first-render signal. */
    public function testDocumentTabsShareTheParserPayloadAndReadonlyBoundary(): void
    {
        $expected = $this->payload(LegalDocumentPageFixture::class, ['documentKey' => 'terms'])->data;
        foreach ([
            LegalDocumentSetPageFixture::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT_SET,
            LegalDocumentDeviationsPageFixture::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT_DEVIATIONS,
            LegalDocumentRevisionsPageFixture::class => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_DOCUMENT_REVISIONS,
        ] as $page => $signal) {
            self::assertSame($expected, $this->payload($page, ['documentKey' => 'terms'])->data);
            self::assertSame([BrowserConfigKey::SIGNAL => $signal], $page::BROWSER);
            self::assertSame(PageReach::ROUTE, $page::REACH);
            self::assertSame([], $page::ACTIONS);
            self::assertSame([], $page::READING_ACTIONS);
            self::assertSame([], $page::SIGNALS);
            self::assertTrue(new HilosPageFactory($this->createMock(PageAgentInterface::class), Hilos::class)->hasPage($page::PAGE));
            self::assertSame(AbstractHilosLegalDocumentPage::class, new ReflectionMethod($page, 'buildPagePayload')->getDeclaringClass()->name);
            $instance = new $page($this->createMock(PageAgentInterface::class));
            new ReflectionMethod($instance, 'onSubscribeAfterResponse')->invoke($instance, 'tab', new PageRouteParams(['documentKey' => 'terms']));
            self::assertSame(['tab' => $page::PAGE], new ReflectionProperty(LegalAdminAudience::class, 'subscribers')->getValue());
            $instance->onUnsubscribe('tab');
        }
        self::assertSame([], new ReflectionProperty(LegalAdminAudience::class, 'subscribers')->getValue());
        self::assertSame(3, $this->reads->reads);
    }

    public function testRootPayloadCarriesTheSharedOverviewOnItsFirstRead(): void
    {
        $payload = $this->payload(LegalRootPageFixture::class, []);
        self::assertSame([
            'legalCatalogRefusal' => null,
            'legalOverview' => [
                'documentCount' => 1,
                'documents' => [['document' => 'terms', 'documentLabel' => 'Terms of use', 'window' => 0, 'lapsed' => 3]],
                'newerSetCount' => 0,
            ],
        ], $payload->data);
        new HilosLegalDocumentsTable()->getFullSnapshot();
        self::assertSame(3, $this->reads->reads);
    }

    public function testRootKeepsIndependentCountsForBothDocuments(): void
    {
        LegalOverviewTestHilos::initBrowser();
        new ReflectionProperty(LegalAdminAudience::class, 'cache')->setValue(null, [
            'privacy' => new LegalTally('privacy', true, 0, 0, 1, [], [], []),
            'terms' => new LegalTally('terms', true, 0, 1, 0, [], [], []),
        ]);
        new ReflectionProperty(LegalAdminAudience::class, 'cacheDate')->setValue(null, LegalStandingResolver::today());
        $overview = $this->payload(LegalRootPageFixture::class, [])->data['legalOverview'];
        self::assertSame([
            'documentCount' => 2,
            'documents' => [
                ['document' => 'terms', 'documentLabel' => 'Terms of use', 'window' => 1, 'lapsed' => 0],
                ['document' => 'privacy', 'documentLabel' => 'Privacy policy', 'window' => 0, 'lapsed' => 1],
            ],
            'newerSetCount' => 0,
        ], $overview);
        self::assertArrayNotHasKey('legalOverview', $this->payload(LegalDocumentsPageFixture::class, [])->data);
    }

    /** The overview keeps separate counts and catalog order, excluding recorded-only documents. */
    public function testLegalOverviewProjectsOnlyDeclaredDocuments(): void
    {
        LegalOverviewTestHilos::initBrowser();
        $overview = LegalOverviewData::fromTallies([
            'privacy' => new LegalTally('privacy', true, 10, 2, 3, [], [], []),
            'retired' => new LegalTally('retired', false, 0, 20, 30, [], [], []),
            'terms' => new LegalTally('terms', true, 10, 2, 3, [], [], []),
        ]);
        self::assertSame(2, $overview->documentCount);
        self::assertCount(2, $overview->documents);
        self::assertInstanceOf(LegalOverviewDocumentData::class, $overview->documents[0]);
        self::assertInstanceOf(LegalOverviewDocumentData::class, $overview->documents[1]);
        self::assertSame('legalOverview', LegalOverviewData::DATA);
        self::assertSame([
            'documentCount' => 2,
            'documents' => [
                ['document' => 'terms', 'documentLabel' => 'Terms of use', 'window' => 2, 'lapsed' => 3],
                ['document' => 'privacy', 'documentLabel' => 'Privacy policy', 'window' => 2, 'lapsed' => 3],
            ],
            'newerSetCount' => 0,
        ], $overview->toArray());
    }

    /** Declared documents remain present with zero counters when nobody has accepted them. */
    public function testLegalOverviewRetainsZeroDocumentCounts(): void
    {
        LegalOverviewTestHilos::initBrowser();
        $overview = LegalOverviewData::fromTallies([
            'terms' => LegalTally::of('terms', [], [], '2026-10-01'),
            'privacy' => LegalTally::of('privacy', [], [], '2026-10-01'),
        ]);
        self::assertSame([
            'documentCount' => 2,
            'documents' => [
                ['document' => 'terms', 'documentLabel' => 'Terms of use', 'window' => 0, 'lapsed' => 0],
                ['document' => 'privacy', 'documentLabel' => 'Privacy policy', 'window' => 0, 'lapsed' => 0],
            ],
            'newerSetCount' => 0,
        ], $overview->toArray());
        new ReflectionProperty(LegalAdminAudience::class, 'cache')->setValue(null, [
            'terms' => LegalTally::of('terms', [], [], '2026-10-01'),
            'privacy' => LegalTally::of('privacy', [], [], '2026-10-01'),
        ]);
        self::assertSame($overview->toArray(), $this->payload(LegalRootPageFixture::class, [])->data['legalOverview']);
    }

    /** An installation without declarations has no invented overview documents, even with historical records. */
    public function testLegalOverviewWithoutACatalogIsEmpty(): void
    {
        Hilos::initBrowser();
        self::assertSame([
            'documentCount' => 0,
            'documents' => [],
            'newerSetCount' => 0,
        ], LegalOverviewData::fromTallies([
            'retired' => LegalTally::of('retired', [], ['old' => 10], '2026-10-01'),
        ])->toArray());
        self::assertSame([
            'documentCount' => 0,
            'documents' => [],
            'newerSetCount' => 0,
        ], LegalOverviewData::fromTallies([])->toArray());
        self::assertSame([
            'legalCatalogRefusal' => null,
            'legalOverview' => ['documentCount' => 0, 'documents' => [], 'newerSetCount' => 0],
        ], $this->payload(LegalRootPageFixture::class, [])->data);
    }

    /** Version gaps contribute one count per document, rather than the number of skipped versions. */
    public function testLegalOverviewCountsDocumentsWithNewerStandardSets(): void
    {
        LegalOverviewTestHilos::initBrowser();
        $previousSets = new ReflectionProperty(StandardSetCatalog::class, 'sets')->getValue();
        try {
            $terms = StandardSetCatalog::set(LegalDocument::TERMS, 1);
            $privacy = StandardSetCatalog::set(LegalDocument::PRIVACY, 1);
            $sets = [
                'terms' => [$terms, new StandardSet(LegalDocument::TERMS, 5, '2026-10-01', LegalSignificance::EDITORIAL, $terms->clauses)],
                'privacy' => [
                    $privacy,
                    new StandardSet(LegalDocument::PRIVACY, 8, '2026-10-01', LegalSignificance::EDITORIAL, $privacy->clauses),
                ],
            ];
            new ReflectionProperty(StandardSetCatalog::class, 'sets')->setValue(null, $sets);
            $tallies = [
                'terms' => LegalTally::of('terms', [], [], '2026-10-01'),
                'privacy' => LegalTally::of('privacy', [], [], '2026-10-01'),
            ];
            self::assertSame(2, LegalOverviewData::fromTallies($tallies)->newerSetCount);
            self::assertSame(2, LegalOverviewData::fromTallies($tallies)->toArray()['newerSetCount']);
            new ReflectionProperty(LegalAdminAudience::class, 'cache')->setValue(null, $tallies);
            self::assertSame(2, $this->payload(LegalRootPageFixture::class, [])->data['legalOverview']['newerSetCount']);
            $sets['privacy'] = [$privacy];
            new ReflectionProperty(StandardSetCatalog::class, 'sets')->setValue(null, $sets);
            self::assertSame(1, LegalOverviewData::fromTallies($tallies)->newerSetCount);
        } finally {
            new ReflectionProperty(StandardSetCatalog::class, 'sets')->setValue(null, $previousSets);
        }
    }

    /** A faulty declaration remains a refusal rather than an empty successful overview. */
    public function testLegalOverviewPropagatesCatalogRefusal(): void
    {
        LegalBrokenCatalogHilos::initBrowser();
        $this->expectException(UnknownRevisionException::class);
        LegalOverviewData::fromTallies([]);
    }

    public function testDocumentResponseContainsTheSetAndTheCurrentRevision(): void
    {
        $payload = $this->payload(LegalDocumentPageFixture::class, ['documentKey' => 'terms']);
        self::assertNull($payload->data['legalCatalogRefusal']);
        self::assertArrayNotHasKey('legalOverview', $payload->data);
        $document = $payload->data['legalDocument'];
        self::assertTrue($document['declared']);
        self::assertSame('current', $document['revision']['revisionId']);
        self::assertSame(1, $document['set']['version']);
        self::assertCount(6, $document['set']['clauses']);
        self::assertSame([], $document['deviations']);
        self::assertNull($document['newerSet']);
        self::assertSame([2, 0, 3], [$document['covered'], $document['window'], $document['lapsed']]);
        self::assertSame(StandardSetCatalog::class, $document['standardSetCatalogClass']);
        self::assertSame(LegalAdminTestCatalog::class, $document['projectCatalogClass']);
        new HilosLegalDocumentsTable()->getFullSnapshot();
        self::assertSame(3, $this->reads->reads);
        self::assertSame([], AbstractHilosLegalDocumentPage::ACTIONS);
        self::assertSame([], AbstractHilosLegalDocumentPage::READING_ACTIONS);
        self::assertEquals(
            WireField::notPersonal(),
            new ReflectionMethod(LegalDocumentPageFixture::class, 'dataFields')->invoke(
                new ReflectionClass(LegalDocumentPageFixture::class)->newInstanceWithoutConstructor(),
            )['legalDocument'],
        );
    }

    /** Zero coverage is successful catalog data, with the same declaration and sources. */
    public function testDocumentResponsePreservesRealZeroCounters(): void
    {
        $this->reads->held = [];
        $this->reads->accepted = [];
        $this->reads->documents = [];
        foreach ([LegalDocumentPageFixture::class, LegalDocumentSetPageFixture::class,
            LegalDocumentDeviationsPageFixture::class, LegalDocumentRevisionsPageFixture::class] as $page) {
            $payload = $this->payload($page, ['documentKey' => 'terms']);
            self::assertNull($payload->data['legalCatalogRefusal']);
            $document = $payload->data['legalDocument'];
            self::assertTrue($document['declared']);
            self::assertSame([0, 0, 0], [$document['covered'], $document['window'], $document['lapsed']]);
            self::assertSame('current', $document['revision']['revisionId']);
        }
    }

    /** @param class-string<AbstractHilosLegalDocumentPage> $pageClass Page serving an undeclared enum key */
    #[DataProvider('documentPages')]
    public function testAnUndeclaredEnumDocumentWithoutRecordsIsRefused(string $pageClass): void
    {
        $this->expectException(PageResourceNotFoundException::class);
        $this->expectExceptionMessage('No such legal document');
        $this->payload($pageClass, ['documentKey' => 'privacy']);
    }

    /** @param class-string<AbstractHilosLegalDocumentPage> $pageClass Page serving a recorded enum key outside the project catalog */
    #[DataProvider('documentPages')]
    public function testHistoricalEnumDocumentResponseHasNoInventedMetadata(string $pageClass): void
    {
        $acceptances = $this->createStub(LegalAcceptances::class);
        $acceptances->method('documentsOnRecord')->willReturn(['privacy']);
        $acceptances->method('acceptedCounts')->willReturnMap([['terms', []], ['privacy', ['old' => 7]]]);
        Hilos::$db->legalAcceptances = $acceptances;

        self::assertSame([
            'legalCatalogRefusal' => null,
            'legalDocument' => [
                'document' => 'privacy', 'declared' => false, 'revision' => null, 'set' => null,
                'newerSet' => null, 'deviations' => [], 'covered' => 0, 'window' => 0, 'lapsed' => 0,
                'standardSetCatalogClass' => StandardSetCatalog::class, 'projectCatalogClass' => LegalAdminTestCatalog::class,
            ],
        ], $this->payload($pageClass, ['documentKey' => 'privacy'])->data);
    }

    /** @param class-string<AbstractHilosLegalDocumentPage> $pageClass Page whose catalog must refuse before deciding existence */
    #[DataProvider('documentPages')]
    public function testAnUnrecordedEnumDocumentPreservesCatalogRefusal(string $pageClass): void
    {
        LegalBrokenCatalogHilos::initBrowser();
        self::assertSame([
            'legalCatalogRefusal' => SignalConstants::ACTION_FAILED_REASON,
            'legalDocument' => null,
        ], $this->payload($pageClass, ['documentKey' => 'privacy'])->data);
    }

    /** A recorded key survives without a catalog, revision or invented standard set. */
    public function testHistoricalDocumentResponseHasNullMetadataAndZeroCoverage(): void
    {
        Hilos::initBrowser();
        $acceptances = $this->createStub(LegalAcceptances::class);
        $acceptances->method('documentsOnRecord')->willReturn(['retired']);
        $acceptances->method('acceptedCounts')->willReturn(['old' => 7]);
        Hilos::$db->legalAcceptances = $acceptances;
        foreach ([LegalDocumentPageFixture::class, LegalDocumentSetPageFixture::class,
            LegalDocumentDeviationsPageFixture::class, LegalDocumentRevisionsPageFixture::class] as $page) {
            $payload = $this->payload($page, ['documentKey' => 'retired']);
            self::assertSame([
                'legalCatalogRefusal' => null,
                'legalDocument' => [
                    'document' => 'retired', 'declared' => false, 'revision' => null, 'set' => null,
                    'newerSet' => null, 'deviations' => [], 'covered' => 0, 'window' => 0, 'lapsed' => 0,
                    'standardSetCatalogClass' => StandardSetCatalog::class, 'projectCatalogClass' => null,
                ],
            ], $payload->data);
        }
    }

    /**
     * Every document tab rejects foreign and exact-revision reports, while retaining its own search and address.
     *
     * @param class-string<AbstractHilosLegalDocumentPage> $pageClass Document page checking the reported scope
     */
    #[DataProvider('documentPages')]
    public function testDocumentSubscriptionsKeepOnlyTheirOwnReportedListWindows(string $pageClass): void
    {
        $page = new $pageClass($this->createMock(PageAgentInterface::class));
        $settings = new TableWindowDescriptorDTO(limit: 2);
        foreach ([
            [[], false],
            [['document' => 'privacy'], false],
            [['document' => 'terms', 'revision' => 'current'], false],
            [['document' => 'terms', 'search' => 'retention'], true],
        ] as [$filter, $retained]) {
            $window = new TableWindowDescriptorDTO(filter: $filter, limit: 1, pageIndex: 2);
            $windows = [
                'hilosLegalDocumentSet' => $window,
                'hilosLegalDocumentDeviations' => $window,
                'hilosLegalRevisions' => $window,
            ];
            Hilos::$sr->reportTableWindows('document', ['hilosLegalSettings' => $settings, ...$windows]);
            new ReflectionMethod($page, 'onSubscribeBeforeResponse')->invoke(
                $page,
                'document',
                new PageRouteParams(['documentKey' => 'terms']),
            );
            self::assertSame(
                ['hilosLegalSettings' => $settings, ...($retained ? $windows : [])],
                Hilos::$sr->takeReportedTableWindows('document'),
            );
        }
    }

    /** Reconnect retains the exact window; a list or a different instance opens from its route. */
    public function testRevisionSubscriptionKeepsOnlyItsOwnReportedWindow(): void
    {
        $page = new LegalRevisionPageFixture($this->createMock(PageAgentInterface::class));
        $settings = new TableWindowDescriptorDTO(limit: 2);
        foreach ([
            [['document' => 'terms'], false],
            [['document' => 'privacy', 'revision' => 'current'], false],
            [['document' => 'terms', 'revision' => 'first'], false],
            [['document' => 'terms', 'revision' => 'current'], true],
        ] as [$filter, $retained]) {
            $revision = new TableWindowDescriptorDTO(filter: $filter, limit: 1, pageIndex: 0);
            Hilos::$sr->reportTableWindows('revision', [
                'hilosLegalSettings' => $settings,
                'hilosLegalRevisions' => $revision,
            ]);
            new ReflectionMethod($page, 'onSubscribeBeforeResponse')->invoke(
                $page,
                'revision',
                new PageRouteParams(['documentKey' => 'terms', 'revisionId' => 'current']),
            );
            self::assertSame(
                $retained
                    ? ['hilosLegalSettings' => $settings, 'hilosLegalRevisions' => $revision]
                    : ['hilosLegalSettings' => $settings],
                Hilos::$sr->takeReportedTableWindows('revision'),
            );
        }
    }

    public function testRevisionResponseCarriesTextAndComparisonWithoutAFollowupAction(): void
    {
        $payload = $this->payload(LegalRevisionPageFixture::class, ['documentKey' => 'terms', 'revisionId' => 'current']);
        self::assertArrayNotHasKey('legalOverview', $payload->data);
        $revision = $payload->data['legalRevision'];
        self::assertTrue($revision['declared']);
        self::assertTrue($revision['current']);
        self::assertSame('first', $revision['predecessorId']);
        self::assertCount(6, $revision['clauses']);
        self::assertSame([], $revision['changes']);
        $first = $this->payload(LegalRevisionPageFixture::class, ['documentKey' => 'terms', 'revisionId' => 'first']);
        self::assertNull($first->data['legalRevision']['changes']);
        self::assertNull($first->data['legalRevision']['predecessorId']);
    }

    /** Text reuses the complete initial projection and adds no reading action or parser. */
    public function testRevisionTextSharesThePayloadAndReadonlyBoundary(): void
    {
        $params = ['documentKey' => 'terms', 'revisionId' => 'current'];
        self::assertSame(
            $this->payload(LegalRevisionPageFixture::class, $params)->data,
            $this->payload(LegalRevisionTextPageFixture::class, $params)->data,
        );
        self::assertSame('hilos_legal_revision_text', AbstractHilosLegalRevisionTextPage::PAGE);
        self::assertSame('subscription_page_hilos_legal_revision_text', HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_REVISION_TEXT);
        self::assertSame([
            BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_LEGAL_REVISION_TEXT,
        ], AbstractHilosLegalRevisionTextPage::BROWSER);
        self::assertSame(PageReach::ROUTE, AbstractHilosLegalRevisionTextPage::REACH);
        self::assertSame([], AbstractHilosLegalRevisionTextPage::ACTIONS);
        self::assertSame([], AbstractHilosLegalRevisionTextPage::READING_ACTIONS);
        self::assertSame([], AbstractHilosLegalRevisionTextPage::SIGNALS);
        self::assertTrue(new HilosPageFactory($this->createMock(PageAgentInterface::class), Hilos::class)
            ->hasPage(AbstractHilosLegalRevisionTextPage::PAGE));
        self::assertSame(AbstractHilosLegalRevisionPage::class,
            new ReflectionMethod(AbstractHilosLegalRevisionTextPage::class, 'buildPagePayload')->getDeclaringClass()->name);
        self::assertTrue(new ReflectionMethod(AbstractHilosLegalRevisionTextPage::class, 'onUpdateSubscription')->isFinal());
    }

    public function testRevisionTextAppliesOnlyToTheRequestedDeclaredRevision(): void
    {
        foreach (['first', 'current'] as $revisionId) {
            self::assertTrue(AbstractHilosLegalRevisionTextPage::isTabApplicable(
                new PageRouteParams(['documentKey' => 'terms', 'revisionId' => $revisionId]),
            ));
        }
        foreach ([['terms', 'gone'], ['terms', 'unknown'], ['retired', 'current'], ['privacy', 'current']] as [$documentKey, $revisionId]) {
            self::assertFalse(AbstractHilosLegalRevisionTextPage::isTabApplicable(new PageRouteParams([
                'documentKey' => $documentKey, 'revisionId' => $revisionId,
            ])));
        }
    }

    public function testDirectRevisionTextRefusesUndeclaredAndUnknownRevisions(): void
    {
        self::assertFalse($this->payload(LegalRevisionPageFixture::class,
            ['documentKey' => 'terms', 'revisionId' => 'gone'])->data['legalRevision']['declared']);
        foreach ([['terms', 'gone'], ['terms', 'unknown'], ['unknown', 'current']] as [$documentKey, $revisionId]) {
            try {
                $this->payload(LegalRevisionTextPageFixture::class, ['documentKey' => $documentKey, 'revisionId' => $revisionId]);
                self::fail('Undeclared text must refuse the subscription');
            } catch (PageResourceNotFoundException $e) {
                self::assertSame('No such legal revision', $e->getMessage());
            }
        }
    }

    public function testRevisionTextKeepsAFaultyCatalogApplicableAndDeliversItsRefusal(): void
    {
        LegalBrokenCatalogHilos::initBrowser();
        $params = ['documentKey' => 'terms', 'revisionId' => 'unknown'];
        self::assertTrue(AbstractHilosLegalRevisionTextPage::isTabApplicable(new PageRouteParams($params)));
        foreach ([LegalRevisionPageFixture::class, LegalRevisionTextPageFixture::class] as $page) {
            self::assertSame([
                'legalCatalogRefusal' => SignalConstants::ACTION_FAILED_REASON,
                'legalRevision' => null,
            ], $this->payload($page, $params)->data);
        }
    }

    public function testAnUndeclaredRevisionWithRecordsHasNoInventedText(): void
    {
        $payload = $this->payload(LegalRevisionPageFixture::class, ['documentKey' => 'terms', 'revisionId' => 'gone']);
        self::assertFalse($payload->data['legalRevision']['declared']);
        self::assertNull($payload->data['legalRevision']['clauses']);
        self::assertNull($payload->data['legalRevision']['revision']);
    }

    public function testAnUnknownDocumentIsRefused(): void
    {
        $this->expectException(PageResourceNotFoundException::class);
        $this->expectExceptionMessage('No such legal document');
        $this->payload(LegalDocumentPageFixture::class, ['documentKey' => 'unknown']);
    }

    public function testARevisionWithNeitherDeclarationNorRecordsIsRefused(): void
    {
        $this->expectException(PageResourceNotFoundException::class);
        $this->expectExceptionMessage('No such legal revision');
        $this->payload(LegalRevisionPageFixture::class, ['documentKey' => 'terms', 'revisionId' => 'unknown']);
    }

    public function testCatalogFailureReachesAllThreePagesAndEmptiesTheirTables(): void
    {
        LegalBrokenCatalogHilos::initBrowser();
        foreach ([LegalRootPageFixture::class, LegalDocumentsPageFixture::class,
            LegalDocumentPageFixture::class, LegalDocumentSetPageFixture::class, LegalDocumentDeviationsPageFixture::class,
            LegalDocumentRevisionsPageFixture::class, LegalRevisionPageFixture::class] as $page) {
            $payload = $this->payload($page, ['documentKey' => 'terms', 'revisionId' => 'first']);
            self::assertSame(
                SignalConstants::ACTION_FAILED_REASON,
                $payload->data['legalCatalogRefusal'],
                'A non-admin viewer receives the fallback failure text; an admin receives the raw exception in chat integration test',
            );
            if ($page === LegalRootPageFixture::class) {
                self::assertArrayHasKey('legalOverview', $payload->data);
                self::assertNull($payload->data['legalOverview']);
            } else {
                self::assertArrayNotHasKey('legalOverview', $payload->data);
            }
            if (is_a($page, AbstractHilosLegalDocumentPage::class, true)) {
                self::assertNull($payload->data['legalDocument']);
            }
        }
        foreach ([new HilosLegalDocumentsTable(), new HilosLegalChecksTable(), new HilosLegalRevisionsTable()] as $table) {
            self::assertSame(0, $table->getFullSnapshot()->totalCount);
        }
    }

    public function testTheSettingActionRoundtripKeepsItsKeyAndValue(): void
    {
        $dto = new HilosLegalSettingSetActionDTO('legal.consent_form', 'line');
        self::assertSame(HilosSignalConstants::LEGAL_SETTING_SET, $dto->getAction());
        self::assertSame($dto->toArray(), HilosLegalSettingSetActionDTO::fromArray($dto->toArray())->toArray());
    }

    /** Reads the browser request and proves both replies from separately prepared requests. */
    public function testLegalSettingWriteWireContract(): void
    {
        $action = HilosSignalConstants::LEGAL_SETTING_SET;
        Hilos::$browser->method('connectionIdentity')->willReturn(ConnectionIdentity::resolved(1));
        $factory = new HilosPageFactory($this->legalPageAgent(), LegalSettingsWireHilos::class);
        $router = new PageSignalRouter(
            $factory,
            new ActionRouteConfig(LegalSettingsWireHilos::getPageActionRoutes()),
            new SignalRouteConfig(LegalSettingsWireHilos::getPageSignalRoutes()),
        );

        WireContract::read('action/legal_setting_set.json')->prove([
            'request' => function (WireContractCase $case) use ($action, $factory): void {
                $client = WebSocketClientTestProbe::createSocketless();
                $client->acceptKey = self::SETTINGS_ACCEPT_KEY;
                $client->acceptedActions = [$action];
                $client->acceptJson($case->json());

                $signal = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($signal);
                self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
                self::assertSame(self::SETTINGS_ACCEPT_KEY, $signal->data->acceptKey);
                self::assertSame($action, $signal->data->action);
                self::assertSame(self::SETTINGS_REQUEST_ID, $signal->data->requestId);
                $dto = $factory->createActionPayloadDTO($signal->data->action, $signal->data->data);
                self::assertInstanceOf(HilosLegalSettingSetActionDTO::class, $dto);
                self::assertSame('legal.consent_form', $dto->key);
                self::assertSame('line', $dto->value);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            },
            'saved' => function (WireContractCase $case) use ($action, $router): void {
                $this->dispatchLegalSettingWrite($router, 'legal.consent_form');

                $signal = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($signal);
                self::assertSame(HilosSignalConstants::HILOS_SETTING_WRITE, $signal->signalName->getName());
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $ask = $signal->data->data;
                self::assertInstanceOf(SettingWriteSignalData::class, $ask);
                self::assertSame('legal.consent_form', $ask->key);
                self::assertSame('line', $ask->value);
                self::assertSame(self::SETTINGS_ACCEPT_KEY, $ask->acceptKey);
                self::assertSame(self::SETTINGS_REQUEST_ID, $ask->requestId);
                self::assertSame($action, $ask->action);
                self::assertSame(HilosSignalConstants::HILOS_LEGAL_SETTING_WRITE_DONE, $ask->replySignal);
                self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The reply waits for the settings writer.');

                $router->dispatchAgentSignal(new AgentSignalData(HandoverAnswerSignalData::to($ask, null)), 'writer', $ask->replySignal);
                $case->assertSent($this->legalSettingReplyFrame());
            },
            'refused' => function (WireContractCase $case) use ($router): void {
                $this->dispatchLegalSettingWrite($router, 'legal.consent_forms');
                $case->assertSent($this->legalSettingReplyFrame());
            },
        ]);
    }

    /**
     * @param PageSignalRouter $router Router of the Legal page agent
     * @param string $key Requested setting key
     */
    private function dispatchLegalSettingWrite(PageSignalRouter $router, string $key): void
    {
        $router->dispatchAction(
            new WebSocketActionSignalDTO(
                self::SETTINGS_ACCEPT_KEY,
                HilosSignalConstants::LEGAL_SETTING_SET,
                [HilosLegalSettingSetActionDTO::key => $key, HilosLegalSettingSetActionDTO::value => 'line'],
                self::SETTINGS_REQUEST_ID,
            ),
            'websocket',
        );
    }

    /** @return string Serialized action reply to the initiating administrator */
    private function legalSettingReplyFrame(): string
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::SETTINGS_ACCEPT_KEY, $signal->data->targetAcceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return WireContractServer::frame($signal);
    }

    /**
     * @param class-string<AbstractHilosPage> $pageClass Page fixture
     * @param array<string, string> $params Route keys
     * @return SignalDTO Page response addressed to this subscriber
     */
    private function pageAnswerFrame(string $pageClass, array $params): SignalDTO
    {
        $acceptKey = 'legal-admin';
        Hilos::$browser->method('buildSubscribeSnapshot')->willReturn(new PagePayload());
        (new $pageClass($this->legalPageAgent()))->onSubscribe($acceptKey, new PageRouteParams($params));

        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($frame->signalName->getName() === SignalTypeConstants::PAGE_RESPONSE
                && $frame->data instanceof WebSocketSignalData
                && $frame->data->targetAcceptKey === $acceptKey
                && $frame->data->data instanceof PageResponseSignalData
                && $frame->data->data->pageKey === $pageClass::PAGE
            ) {
                return $frame;
            }
        }

        self::fail('No page response for ' . $pageClass::PAGE . " addressed to {$acceptKey}");
    }

    /** @return PageAgentInterface Agent serving the Legal pages in this test */
    private function legalPageAgent(): PageAgentInterface
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('legal-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_LEGAL));

        return $agent;
    }

    /**
     * @param class-string<AbstractHilosLegalPage> $pageClass Page fixture
     * @param array<string, string> $params Route keys
     * @return PagePayload First-response data
     */
    private function payload(string $pageClass, array $params): PagePayload
    {
        return new ReflectionMethod($pageClass, 'buildPagePayload')->invoke(
            new ReflectionClass($pageClass)->newInstanceWithoutConstructor(),
            'viewer',
            new PageRouteParams($params),
        );
    }
}

/** Concrete root for projection calls only. */
final class LegalRootPageFixture extends AbstractHilosLegalPage
{
}

/** Concrete Documents page without a project activation. */
final class LegalDocumentsPageFixture extends AbstractHilosLegalDocumentsPage
{
}

/** Concrete document for projection calls only. */
final class LegalDocumentPageFixture extends AbstractHilosLegalDocumentPage
{
}

/** Concrete revision for projection calls only. */
final class LegalRevisionPageFixture extends AbstractHilosLegalRevisionPage
{
}

/** Concrete text tab for shared-payload and declaration-policy checks. */
final class LegalRevisionTextPageFixture extends AbstractHilosLegalRevisionTextPage
{
}

/** Deliberate catalog refusal; structural catalog checks have their own suite. */
final class LegalBrokenCatalog implements LegalCatalogProviderInterface
{
    /**
     * @return array<string, list<LegalRevision>> Never returns
     * @throws UnknownRevisionException Always, to exercise the page refusal boundary
     */
    public static function revisions(): array
    {
        throw new UnknownRevisionException('Broken catalog fixture');
    }
}

/** Binds the faulty declaration provider. */
abstract class LegalBrokenCatalogHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = LegalBrokenCatalog::class;
}

/** Declarations deliberately listed opposite the catalog's document order. */
final class LegalOverviewTestCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> One current revision per declared document */
    public static function revisions(): array
    {
        return [
            'privacy' => [
                new LegalRevision(LegalDocument::PRIVACY, 'current', '2020-01-01', 1, LegalSignificance::SUBSTANTIAL, '2020-01-01', []),
            ],
            'terms' => [
                new LegalRevision(LegalDocument::TERMS, 'current', '2020-01-01', 1, LegalSignificance::SUBSTANTIAL, '2020-01-01', []),
            ],
        ];
    }
}

/** Binds both documents without changing the page-delivery fixtures. */
abstract class LegalOverviewTestHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = LegalOverviewTestCatalog::class;
}

/** Gives the wire fixture a deadline independent of the test date. */
final class LegalPageWireCatalog extends LegalAdminTestCatalog
{
    protected const ?string CURRENT_EFFECTIVE_ON = '2020-03-01';
}

/** Binds the wire catalog separately from the tests of standing transitions. */
abstract class LegalPageWireHilos extends LegalAdminTestHilos
{
    protected const ?string LEGAL_CATALOG = LegalPageWireCatalog::class;
}

/** Concrete document tab for shared-payload checks. */
final class LegalDocumentSetPageFixture extends AbstractHilosLegalDocumentSetPage
{
}

/** Concrete document tab for shared-payload checks. */
final class LegalDocumentDeviationsPageFixture extends AbstractHilosLegalDocumentDeviationsPage
{
}

/** Concrete document tab for shared-payload checks. */
final class LegalDocumentRevisionsPageFixture extends AbstractHilosLegalDocumentRevisionsPage
{
}

/** Mounts the settings page for its action and signal DTO routes. */
abstract class LegalSettingsWireHilos extends Hilos
{
    public const array PAGES = [LegalSettingsPageFixture::PAGE => LegalSettingsPageFixture::class];
}

/** Concrete Settings page for the subscription and action wire proofs. */
final class LegalSettingsPageFixture extends AbstractHilosLegalSettingsPage
{
}
