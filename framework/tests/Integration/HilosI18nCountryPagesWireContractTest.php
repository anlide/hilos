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
use Hilos\Hilos;
use Hilos\I18n\Browser\CountryCardBrowserData;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tables\I18n\HilosI18nCountriesTable;
use Hilos\Tables\I18n\HilosI18nCountryNamesTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/HilosI18nCountryActionsWireContractTest.php';

/** The first subscribed page answer, including its catalog, country data and bound window. */
#[IntegrationTest]
final class HilosI18nCountryPagesWireContractTest extends CountryActionsWireEnvironment
{
    private const string ACCEPT_KEY = 'country-pages-admin';

    protected function setUpInTransaction(): void
    {
        $country = Hilos::$db->countries->actions->create('qx', '¤', 'XQX');
        $english = Hilos::$db->languages->actions->create('en', 'English', false);
        Hilos::$db->countryNames->actions->createManual($country, $english, null, 'Qxland');
    }

    /** @return iterable<string, array{string, string, array<string, string>}> Sample, page and independent route */
    public static function pages(): iterable
    {
        $params = [HilosPageRouteParams::HILOS_I18N_COUNTRY_ID => '141'];
        yield 'countries' => ['page/hilos_i18n_countries.json', WireCountriesListPage::PAGE, []];
        yield 'country' => ['page/hilos_i18n_country.json', WireCountryPage::PAGE, $params];
        yield 'country names' => ['page/hilos_i18n_country_names.json', WireCountryNamesPage::PAGE, $params];
    }

    /**
     * @param string $address Contract of the complete subscription reply
     * @param string $page Requested country page
     * @param array<string, string> $params Route captured by the subscription
     */
    #[DataProvider('pages')]
    public function testPageAnswer(string $address, string $page, array $params): void
    {
        $previousTable = Hilos::$table;
        try {
            CountryPagesWireHilos::initBrowser(Hilos::$browser);
            Hilos::$table = new CountryPagesWireTables();
            Hilos::$table->configure();
            Hilos::$sr = new CountryPagesWireRouter();

            $agent = $this->createStub(PageAgentInterface::class);
            $agent->method('getId')->willReturn(self::COUNTRY_WRITER);
            $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_I18N_LIBRARY));
            $router = new PageSignalRouter(new HilosPageFactory($agent, CountryPagesWireHilos::class), new ActionRouteConfig([]));
            $request = new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $page, $params);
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

/** Adds the production snapshot sources to the existing country page registrations. */
abstract class CountryPagesWireHilos extends CountryActionsWireHilos
{
    protected const array FEATURES = [HilosFeature::I18N];

    public const array BROWSER_DATA = [CountryCardBrowserData::DATA => CountryCardBrowserData::class];

    public const array PAGE_DATA = [
        WireCountryPage::PAGE => [CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING],
        WireCountryNamesPage::PAGE => [CountryCardBrowserData::DATA => CountryCardBrowserData::BINDING],
    ];

    public const array PAGE_TABLES = [
        WireCountriesListPage::PAGE => [HilosI18nCountriesTable::TABLE => []],
        WireCountryNamesPage::PAGE => [HilosI18nCountryNamesTable::TABLE => []],
    ];
}

/** Routes the admin subscription through this test project. */
final class CountryPagesWireRouter extends SignalRouter
{
    protected function hilosClass(): string
    {
        return CountryPagesWireHilos::class;
    }
}

/** The two country windows included in initial subscription answers. */
final class CountryPagesWireTables extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosI18nCountriesTable::TABLE, new HilosI18nCountriesTable());
        $this->register(HilosI18nCountryNamesTable::TABLE, new HilosI18nCountryNamesTable());
    }
}
