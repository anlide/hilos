<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageRouteParams;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Hilos;
use Hilos\I18n\Browser\LanguageCardBrowserData;
use Hilos\I18n\LocaleTemplates;
use Hilos\Pages\AbstractHilosI18nPage;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\I18n\HilosI18nLanguageLocalesTable;
use Hilos\Tables\I18n\HilosI18nLanguageNamesTable;
use Hilos\Tables\I18n\HilosI18nLanguagesTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/HilosI18nLanguageActionsWireContractTest.php';

/** The first subscribed page answer, including its catalog, language data and bound window. */
#[IntegrationTest]
final class HilosI18nLanguagePagesWireContractTest extends LanguageActionsWireEnvironment
{
    private const string ACCEPT_KEY = 'language-pages-admin';

    protected function setUpInTransaction(): void
    {
        $english = Hilos::$db->languages->actions->create('en', 'English', false);
        $subject = Hilos::$db->languages->actions->create('qx', 'Subject', true);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $formats = LocaleTemplates::firsts();
        $englishLocale = Hilos::$db->locales->actions->create($english, $country, $formats);
        Hilos::$db->locales->actions->create($subject, $country, $formats);
        Hilos::$db->languageNames->actions->createManual($subject, $english, null, 'Sample language');
        Hilos::$db->languageNames->actions->createManual($subject, $english, $englishLocale, 'British name');
    }

    /** @return iterable<string, array{string, string, array<string, string>}> Sample, page and independent route */
    public static function pages(): iterable
    {
        $params = [HilosPageRouteParams::HILOS_I18N_LANGUAGE_ID => '20'];
        yield 'overview' => ['page/hilos_i18n.json', WireI18nOverviewPage::PAGE, []];
        yield 'languages' => ['page/hilos_i18n_languages.json', WireLanguagesListPage::PAGE, []];
        yield 'language' => ['page/hilos_i18n_language.json', WireLanguagePage::PAGE, $params];
        yield 'language names' => ['page/hilos_i18n_language_names.json', WireLanguageNamesPage::PAGE, $params];
        yield 'language locales' => ['page/hilos_i18n_language_locales.json', WireLanguageLocalesPage::PAGE, $params];
    }

    /**
     * @param string $address Contract of the complete subscription reply
     * @param string $page Requested language page
     * @param array<string, string> $params Route captured by the subscription
     */
    #[DataProvider('pages')]
    public function testPageAnswer(string $address, string $page, array $params): void
    {
        $previousTable = Hilos::$table;
        try {
            LanguagePagesWireHilos::initBrowser(Hilos::$browser);
            Hilos::$table = new LanguagePagesWireTables();
            Hilos::$table->configure();
            Hilos::$sr = new LanguagePagesWireRouter();

            $agent = $this->createStub(PageAgentInterface::class);
            $agent->method('getId')->willReturn(self::LANGUAGE_WRITER);
            $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_I18N_LIBRARY));
            $router = new PageSignalRouter(new HilosPageFactory($agent, LanguagePagesWireHilos::class), new ActionRouteConfig([]));
            $windows = match ($page) {
                WireLanguageNamesPage::PAGE => [
                    HilosI18nLanguageNamesTable::TABLE => new TableWindowDescriptorDTO(
                        filter: [HilosI18nLanguageNamesTable::FILTER_LANGUAGE => 20],
                        limit: 100,
                    ),
                ],
                WireLanguageLocalesPage::PAGE => [
                    HilosI18nLanguageLocalesTable::TABLE => new TableWindowDescriptorDTO(
                        filter: [HilosI18nLanguageLocalesTable::FILTER_LANGUAGE => 20],
                        limit: 100,
                    ),
                ],
                default => [],
            };
            $request = new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $page, $params, $windows);
            ExecutionContext::run(new ExecutionFrame(acceptKey: self::ACCEPT_KEY), static function () use ($router, $request, $page): void {
                Hilos::$sr->subscribeToPage($page, $request);
                $router->dispatchPageSubscribe($request, '', $page);
            });

            $signal = Hilos::$sr->getNextQueuedSignal();
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal?->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
            WireContract::read($address)->prove([
                'admin' => static fn (WireContractCase $case) => $case->assertSent(WireContractServer::frame($signal)),
            ]);
        } finally {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::page(self::ACCEPT_KEY));
            Hilos::$table = $previousTable;
        }
    }
}

/** Adds the production snapshot sources to the existing language page registrations. */
abstract class LanguagePagesWireHilos extends LanguageActionsWireHilos
{
    protected const array FEATURES = [HilosFeature::I18N];

    public const array PAGES = parent::PAGES + [WireI18nOverviewPage::PAGE => WireI18nOverviewPage::class];

    public const array BROWSER_DATA = [LanguageCardBrowserData::DATA => LanguageCardBrowserData::class];

    public const array PAGE_DATA = [
        WireLanguagePage::PAGE => [LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING],
        WireLanguageLocalesPage::PAGE => [LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING],
        WireLanguageNamesPage::PAGE => [LanguageCardBrowserData::DATA => LanguageCardBrowserData::BINDING],
    ];

    public const array PAGE_TABLES = [
        WireLanguagesListPage::PAGE => [HilosI18nLanguagesTable::TABLE => []],
        WireLanguageLocalesPage::PAGE => [HilosI18nLanguageLocalesTable::TABLE => []],
        WireLanguageNamesPage::PAGE => [HilosI18nLanguageNamesTable::TABLE => []],
    ];
}

/** The overview served by the language library. */
final class WireI18nOverviewPage extends AbstractHilosI18nPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

/** Routes the admin subscription through this test project. */
final class LanguagePagesWireRouter extends SignalRouter
{
    protected function hilosClass(): string
    {
        return LanguagePagesWireHilos::class;
    }
}

/** The language windows included in initial subscription answers. */
final class LanguagePagesWireTables extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosI18nLanguagesTable::TABLE, new HilosI18nLanguagesTable());
        $this->register(HilosI18nLanguageLocalesTable::TABLE, new HilosI18nLanguageLocalesTable());
        $this->register(HilosI18nLanguageNamesTable::TABLE, new HilosI18nLanguageNamesTable());
    }
}
