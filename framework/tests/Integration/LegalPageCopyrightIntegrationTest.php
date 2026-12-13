<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Copyright\CopyrightSettingsCatalog;
use Hilos\Copyright\PageCopyright;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Legal\Deviation;
use Hilos\Legal\DeviationDirection;
use Hilos\Legal\LegalAgreementsProjector;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSignificance;
use Hilos\Legal\StandardSetCatalog;
use Hilos\Pages\AbstractHilosPrivacyHistoryPage;
use Hilos\Pages\AbstractHilosPrivacyPage;
use Hilos\Pages\AbstractHilosProfileAgreementsHistoryPage;
use Hilos\Pages\AbstractHilosTermsHistoryPage;
use Hilos\Pages\AbstractHilosTermsPage;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\Legal\HilosPrivacyHistoryTable;
use Hilos\Tables\Legal\HilosTermsHistoryTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use PHPUnit\Framework\Attributes\DataProvider;

/** Public legal page answers, their copyright and reads of individual revisions. */
#[IntegrationTest]
final class LegalPageCopyrightIntegrationTest extends FrameworkRollbackIntegrationTestCase
{
    private const string ACCEPT_KEY = 'legal-copyright-reader';
    private const string TEXT = 'The current revision has project wording.';

    /** @return iterable<string, array{class-string<AbstractPage>, string}> Public page and its legal data section */
    public static function legalPages(): iterable
    {
        yield 'Terms' => [LegalCopyrightTermsPage::class, LegalAgreementsProjector::TERMS_SECTION];
        yield 'Privacy' => [LegalCopyrightPrivacyPage::class, LegalAgreementsProjector::PRIVACY_SECTION];
    }

    /**
     * @param class-string<AbstractPage> $pageClass Real framework page with its test binding
     * @param string $section Data section that carries the current revision text
     */
    #[DataProvider('legalPages')]
    public function testCompleteAnswersClearAndRestoreCopyrightOnTheSameSubscription(string $pageClass, string $section): void
    {
        $this->withPublishedDocuments(function () use ($pageClass, $section): void {
            $textFile = LegalCopyrightCatalog::textFile();
            $page = $this->subscribe($pageClass::PAGE);

            $first = $this->answerData($page);
            self::assertContains(self::TEXT, array_column($first[$section]['clauses'], 'text'));
            self::assertSame([
                'holder' => 'Legal Copyright Project',
                'notice' => 'year',
                'createdOn' => '2020-01-01',
                'modifiedOn' => '2020-02-01',
            ], $first[PageCopyright::WIRE_KEY]);

            FsPath::delete($textFile);
            $missing = $this->answerData($page);
            self::assertArrayHasKey($section, $missing);
            self::assertNull($missing[$section]);
            self::assertArrayHasKey(PageCopyright::WIRE_KEY, $missing);
            self::assertNull($missing[PageCopyright::WIRE_KEY]);

            FsPath::write($textFile, self::TEXT);
            $restored = $this->answerData($page);
            self::assertSame($first[$section], $restored[$section]);
            self::assertSame($first[PageCopyright::WIRE_KEY], $restored[PageCopyright::WIRE_KEY]);
        });
    }

    public function testProfileRevisionChangesWireContract(): void
    {
        $this->proveRevisionAction(
            WireContract::read('action/hilos_legal_revision_changes.json'),
            HilosSignalConstants::HILOS_LEGAL_REVISION_CHANGES,
            signedIn: true,
        );
    }

    public function testProfileRevisionTextWireContract(): void
    {
        $this->proveRevisionAction(
            WireContract::read('action/hilos_legal_revision_text.json'),
            HilosSignalConstants::HILOS_LEGAL_REVISION_TEXT,
            signedIn: true,
        );
    }

    public function testPrivacyRevisionTextWireContract(): void
    {
        $this->proveRevisionAction(
            WireContract::read('action/hilos_privacy_revision_text.json'),
            HilosSignalConstants::HILOS_PRIVACY_REVISION_TEXT,
        );
    }

    public function testTermsRevisionTextWireContract(): void
    {
        $this->proveRevisionAction(
            WireContract::read('action/hilos_terms_revision_text.json'),
            HilosSignalConstants::HILOS_TERMS_REVISION_TEXT,
        );
    }

    public function testPrivacyPageWireContract(): void
    {
        $this->provePublicPage(WireContract::read('page/hilos_privacy.json'), LegalCopyrightPrivacyPage::PAGE);
    }

    public function testPrivacyHistoryPageWireContract(): void
    {
        $this->provePublicPage(WireContract::read('page/hilos_privacy_history.json'), LegalCopyrightPrivacyHistoryPage::PAGE);
    }

    public function testTermsPageWireContract(): void
    {
        $this->provePublicPage(WireContract::read('page/hilos_terms.json'), LegalCopyrightTermsPage::PAGE);
    }

    public function testTermsHistoryPageWireContract(): void
    {
        $this->provePublicPage(WireContract::read('page/hilos_terms_history.json'), LegalCopyrightTermsHistoryPage::PAGE);
    }

    /**
     * @param WireContract $contract Requests for a readable and an unavailable revision read, and their replies
     * @param string $action Action declared by the real page
     * @param bool $signedIn Whether the request comes from the authenticated history
     */
    private function proveRevisionAction(WireContract $contract, string $action, bool $signedIn = false): void
    {
        $userId = $signedIn ? Hilos::$db->users->actions->createWithName('Revision Reader')->id : null;
        $this->withPublishedDocuments(function () use ($contract, $action): void {
            $factory = $this->pageFactory();
            $router = new PageSignalRouter($factory, new ActionRouteConfig(LegalCopyrightHilos::getPageActionRoutes()));
            $dispatch = static function (WireContractCase $case) use ($action, $factory, $router): void {
                $client = WebSocketClientTestProbe::createSocketless();
                $client->acceptKey = self::ACCEPT_KEY;
                $client->acceptedActions = array_keys(LegalCopyrightHilos::getPageActionRoutes());
                $client->acceptJson($case->json());

                $signal = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(SignalTypeConstants::ACTION, $signal?->signalType->getType());
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
                self::assertSame(self::ACCEPT_KEY, $signal->data->acceptKey);
                self::assertSame($action, $signal->data->action);
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_REQUEST_ID], $signal->data->requestId);
                $dto = $factory->createActionPayloadDTO($signal->data->action, $signal->data->data);
                self::assertInstanceOf(LegalCopyrightHilos::getActionDtoRoutes()[$action], $dto);
                self::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $dto->toArray());
                $router->dispatchAction($signal->data, SignalSource::describe($signal->signalSource));
            };
            $contract->prove([
                'request' => $dispatch,
                'success' => fn (WireContractCase $case) => $this->assertWireAnswer($case, SignalConstants::ACTION_SUCCESS),
                'refused-request' => $dispatch,
                'refused' => fn (WireContractCase $case) => $this->assertWireAnswer($case, SignalConstants::ACTION_ERROR),
            ]);
        }, $userId);
    }

    /**
     * @param WireContract $contract Complete guest page response
     * @param string $page Page opened by the guest
     */
    private function provePublicPage(WireContract $contract, string $page): void
    {
        $this->withPublishedDocuments(function () use ($contract, $page): void {
            $contract->prove([
                'published' => function (WireContractCase $case) use ($page): void {
                    $this->answerSubscription($this->subscribe($page));
                    $this->assertWireAnswer($case, SignalTypeConstants::PAGE_RESPONSE);
                },
            ]);
        });
    }

    /**
     * @param WireContractCase $case Expected frame
     * @param string $name Signal that must answer
     */
    private function assertWireAnswer(WireContractCase $case, string $name): void
    {
        $case->assertSent(WireContractServer::frame($this->takeAnswer($name)));
    }

    /**
     * @param Closure(): void $proof Case run with a published catalog and mounted browser
     * @param ?int $userId Reader's account for private actions
     */
    private function withPublishedDocuments(Closure $proof, ?int $userId = null): void
    {
        $previousApp = Hilos::appClass();
        $previousBrowser = Hilos::$browser;
        $previousSetting = Hilos::$setting;
        $previousTable = Hilos::$table;
        $directory = LegalCopyrightCatalog::textDirectory();
        $textFile = LegalCopyrightCatalog::textFile();
        FsPath::ensureDirectory($directory);
        try {
            FsPath::write($textFile, self::TEXT);
            LegalCopyrightHilos::initBrowser(new IdentityTestBrowser($userId, false));
            Hilos::$setting = new SettingsAccessor(LegalCopyrightSettingsCatalog::class);
            Hilos::$sr = new SignalRouter();
            Hilos::$table = new LegalCopyrightTableContext();
            Hilos::$table->configure();
            $proof();
        } finally {
            Hilos::$table = $previousTable;
            Hilos::$setting = $previousSetting;
            $previousApp::initBrowser($previousBrowser);
            if ($previousBrowser === null) {
                Hilos::resetBrowser();
            }
            FsPath::delete($textFile);
            FsPath::removeDirectory($directory);
        }
    }

    /** @return HilosPageFactory Project factory with a local page agent */
    private function pageFactory(): HilosPageFactory
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('legal-pages-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return new HilosPageFactory($agent, LegalCopyrightHilos::class);
    }

    /**
     * @param string $page Page in the guest's subscription
     * @return AbstractPage Subscribed framework page
     */
    private function subscribe(string $page): AbstractPage
    {
        Hilos::$sr->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $page));

        return $this->pageFactory()->getPage($page);
    }

    /** @param AbstractPage $page Page answering the existing subscription */
    private function answerSubscription(AbstractPage $page): void
    {
        ExecutionContext::run(new ExecutionFrame(acceptKey: self::ACCEPT_KEY), static function () use ($page): void {
            $page->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        });
    }

    /**
     * @param AbstractPage $page Page answering the existing subscription
     * @return array<string, mixed> Wire data carried by its only queued frame
     */
    private function answerData(AbstractPage $page): array
    {
        $this->answerSubscription($page);
        $signal = $this->takeAnswer(SignalTypeConstants::PAGE_RESPONSE);
        self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
        $answer = $signal->data->data->toArray();
        self::assertSame($page::PAGE, $answer[PageResponseSignalData::page]);

        return $answer[PageResponseSignalData::payload][PagePayload::data];
    }

    /**
     * @param string $name Signal that must answer
     * @return SignalDTO The only queued answer to the current connection
     */
    private function takeAnswer(string $name): SignalDTO
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame($name, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal;
    }
}

/** Both current revisions read a deviation from the process's temporary fixture directory. */
final class LegalCopyrightCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Published revisions for the two public pages */
    public static function revisions(): array
    {
        $revisions = [];
        foreach ([
            LegalDocument::TERMS->value => StandardSetCatalog::CLAUSE_RETENTION,
            LegalDocument::PRIVACY->value => StandardSetCatalog::CLAUSE_ACCESS_LOG,
        ] as $name => $clause) {
            $document = LegalDocument::from($name);
            $revisions[$name] = [
                new LegalRevision($document, '2020-01-01', '2020-01-01', 1, LegalSignificance::SUBSTANTIAL, '2020-01-01', []),
                new LegalRevision($document, '2020-02-01', '2020-02-01', 1, LegalSignificance::SUBSTANTIAL, '2020-02-01', [
                    new Deviation($clause, DeviationDirection::LOOSER, 'Project wording', self::textFile()),
                ]),
            ];
        }

        return $revisions;
    }

    /** @return string Process-local directory, stable across cases because validated declarations are cached */
    public static function textDirectory(): string
    {
        return sys_get_temp_dir() . '/hilos-legal-copyright-' . getmypid();
    }

    /** @return string Path of the text referenced by the deviations */
    public static function textFile(): string
    {
        return self::textDirectory() . '/revision.txt';
    }
}

/** The project mounts the normal copyright settings fragment. */
final class LegalCopyrightSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Types and defaults for the copyright settings */
    public static function getCatalog(): array
    {
        return CopyrightSettingsCatalog::entriesFor('Legal Copyright Project');
    }
}

/** Test facade publishing the two legal documents. */
abstract class LegalCopyrightHilos extends Hilos
{
    public const array PAGES = [
        LegalCopyrightTermsPage::PAGE => LegalCopyrightTermsPage::class,
        LegalCopyrightPrivacyPage::PAGE => LegalCopyrightPrivacyPage::class,
        LegalCopyrightTermsHistoryPage::PAGE => LegalCopyrightTermsHistoryPage::class,
        LegalCopyrightPrivacyHistoryPage::PAGE => LegalCopyrightPrivacyHistoryPage::class,
        LegalCopyrightProfileHistoryPage::PAGE => LegalCopyrightProfileHistoryPage::class,
    ];

    public const array TABLES = [
        HilosTermsHistoryTable::TABLE => HilosTermsHistoryTable::class,
        HilosPrivacyHistoryTable::TABLE => HilosPrivacyHistoryTable::class,
    ];

    public const array PAGE_TABLES = [
        LegalCopyrightTermsHistoryPage::PAGE => [HilosTermsHistoryTable::TABLE => []],
        LegalCopyrightPrivacyHistoryPage::PAGE => [HilosPrivacyHistoryTable::TABLE => []],
    ];

    protected const ?string LEGAL_CATALOG = LegalCopyrightCatalog::class;
}

/** Mounts the framework's two public history tables from the fixture's topology. */
final class LegalCopyrightTableContext extends TableContext
{
    /** Registers the history tables bound to the fixture's public pages. */
    public function configure(): void
    {
        foreach (LegalCopyrightHilos::TABLES as $key => $tableClass) {
            $this->register($key, new $tableClass());
        }
    }
}

final class LegalCopyrightTermsPage extends AbstractHilosTermsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class LegalCopyrightPrivacyPage extends AbstractHilosPrivacyPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class LegalCopyrightTermsHistoryPage extends AbstractHilosTermsHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class LegalCopyrightPrivacyHistoryPage extends AbstractHilosPrivacyHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class LegalCopyrightProfileHistoryPage extends AbstractHilosProfileAgreementsHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_USERS_LIBRARY;
}
