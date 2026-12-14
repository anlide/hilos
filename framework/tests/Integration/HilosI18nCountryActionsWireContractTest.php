<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Weekday;
use Hilos\Pages\I18n\Details\AbstractHilosI18nCountryNamesPage;
use Hilos\Pages\I18n\Details\AbstractHilosI18nCountryPage;
use Hilos\Pages\I18n\Details\DTO\HilosI18nCountryDeleteActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nCountryNameAddActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nCountryNameDeleteActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nCountryNameOverrideDeleteActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nCountryNameUpdateActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nCountrySwitchOffActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nCountrySwitchOnActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nCountryUpdateActionDTO;
use Hilos\Pages\I18n\Lists\AbstractHilosI18nCountriesListPage;
use Hilos\Pages\I18n\Lists\DTO\HilosI18nCountryAddActionDTO;
use Hilos\Pages\I18n\Lists\DTO\HilosI18nCountryRowDeleteActionDTO;
use Hilos\Pages\I18n\Lists\DTO\HilosI18nCountryRowUpdateActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Users\AccountStandingResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/** Country actions across the socket, page factory, handler and reply encoder. */
#[IntegrationTest]
final class HilosI18nCountryActionsWireContractTest extends CountryActionsWireEnvironment
{
    private const string ACCEPT_KEY = 'country-admin';

    /** A second submission of the same country code is refused. */
    public function testAdd(): void
    {
        $request = new HilosI18nCountryAddActionDTO('us', '$', 'USD');
        WireContract::read('action/hilos_i18n_country_add.json')->prove($this->repeatAction($request));
    }

    /** @return iterable<string, array{string, ActionPayloadDTO}> Card and row actions on the same country */
    public static function countryActions(): iterable
    {
        yield 'row-delete' => ['action/hilos_i18n_country_row_delete.json', new HilosI18nCountryRowDeleteActionDTO(141)];
        yield 'delete' => ['action/hilos_i18n_country_delete.json', new HilosI18nCountryDeleteActionDTO(141)];
        yield 'row-update' => ['action/hilos_i18n_country_row_update.json', new HilosI18nCountryRowUpdateActionDTO(141, 'IE€', 'EUR', null)];
        yield 'update' => ['action/hilos_i18n_country_update.json', new HilosI18nCountryUpdateActionDTO(141, 'IE€', 'EUR', null)];
        yield 'switch-on' => ['action/hilos_i18n_country_switch_on.json', new HilosI18nCountrySwitchOnActionDTO(141)];
        yield 'switch-off' => ['action/hilos_i18n_country_switch_off.json', new HilosI18nCountrySwitchOffActionDTO(141)];
    }

    /**
     * @param string $address Sample for the production action
     * @param ActionPayloadDTO $request Same input before and after the country exists
     */
    #[DataProvider('countryActions')]
    public function testCountryAction(string $address, ActionPayloadDTO $request): void
    {
        $refused = $this->reply($request);
        $country = Hilos::$db->countries->actions->create('qx', '$', 'USD');
        if ($request instanceof HilosI18nCountrySwitchOffActionDTO) {
            $country->actions->switchOn();
        }

        WireContract::read($address)->prove($this->proofs($request, $this->reply($request), $refused));
    }

    /** Adds a base and its locale correction, then refuses each occupied place. */
    public function testNameAdd(): void
    {
        $this->prepareNames();
        WireContract::read('action/hilos_i18n_country_name_add.json')->prove([
            ...$this->repeatAction(new HilosI18nCountryNameAddActionDTO(141, 47, null, null, 'Original'), 'base-'),
            ...$this->repeatAction(new HilosI18nCountryNameAddActionDTO(141, 47, 501, 301, 'Correction'), 'correction-'),
        ]);
    }

    /** After each edit, its former expected text is stale. */
    public function testNameUpdate(): void
    {
        $this->prepareNames(withNames: true);
        WireContract::read('action/hilos_i18n_country_name_update.json')->prove([
            ...$this->repeatAction(new HilosI18nCountryNameUpdateActionDTO(141, 47, null, 301, 'Edited', 'Original'), 'base-'),
            ...$this->repeatAction(new HilosI18nCountryNameUpdateActionDTO(141, 47, 501, 302, 'Edited', 'Correction'), 'correction-'),
        ]);
    }

    /** A deleted base name no longer answers at its captured address. */
    public function testNameDelete(): void
    {
        $this->prepareNames(withNames: true);
        WireContract::read('action/hilos_i18n_country_name_delete.json')->prove(
            $this->repeatAction(new HilosI18nCountryNameDeleteActionDTO(141, 47, 301, 'Original')),
        );
    }

    /** Removing the correction leaves its base and refuses a repeat removal. */
    public function testNameOverrideDelete(): void
    {
        $this->prepareNames(withNames: true);
        WireContract::read('action/hilos_i18n_country_name_override_delete.json')->prove(
            $this->repeatAction(new HilosI18nCountryNameOverrideDeleteActionDTO(141, 47, 501, 302, 'Correction')),
        );
    }

    /** @param bool $withNames Store the base and correction before editing or deleting them */
    private function prepareNames(bool $withNames = false): void
    {
        $country = Hilos::$db->countries->actions->create('qx', '$', 'USD');
        $language = Hilos::$db->languages->actions->create('qw', 'Writing', false);
        $locale = Hilos::$db->locales->actions->create($language, $country, new LocaleFormats(
            'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
            'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
        ));
        if ($withNames) {
            Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Original');
            Hilos::$db->countryNames->actions->createManual($country, $language, $locale, 'Correction');
        }
    }

    /**
     * @param ActionPayloadDTO $request Input captured before the first write
     * @param string $prefix Case prefix when an action has base and correction forms
     * @return array<string, callable(WireContractCase): void> Proofs in the order of the two submissions
     */
    private function repeatAction(ActionPayloadDTO $request, string $prefix = ''): array
    {
        $saved = $this->reply($request);
        $refused = $this->reply($request);

        return $this->proofs($request, $saved, $refused, $prefix);
    }

    /**
     * @param ActionPayloadDTO $request Independent input identifying the registered DTO class
     * @param string $saved Encoded acknowledgement
     * @param string $refused Encoded domain refusal
     * @param string $prefix Case prefix for base names or locale corrections
     * @return array<string, callable(WireContractCase): void> Proof of each browser and server frame
     */
    private function proofs(ActionPayloadDTO $request, string $saved, string $refused, string $prefix = ''): array
    {
        return [
            $prefix . 'request' => fn (WireContractCase $case) => $this->accept($case, $request::class),
            $prefix . 'saved' => static fn (WireContractCase $case) => $case->assertSent($saved),
            $prefix . 'refused' => static fn (WireContractCase $case) => $case->assertSent($refused),
        ];
    }

    /**
     * @param WireContractCase $case Browser sample delivered to the real JSON frame reader
     * @param class-string<ActionPayloadDTO> $expectedClass Registered DTO class for this action
     */
    private function accept(WireContractCase $case, string $expectedClass): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = self::ACCEPT_KEY;
        $client->acceptedActions = array_keys(CountryActionsWireHilos::getPageActionRoutes());
        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::ACTION, $signal?->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        $request = $signal->data;
        self::assertSame(self::ACCEPT_KEY, $request->acceptKey);
        $frame = $case->frame;
        self::assertSame($frame['requestId'], $request->requestId);
        self::assertSame($frame['action'], $request->action);
        $dto = $this->pageFactory()->createActionPayloadDTO($request->action, $request->data);
        self::assertInstanceOf($expectedClass, $dto);
        self::assertSame($frame['action'], $dto->getAction());
        $fields = $frame['data'];
        $decoded = $dto->toArray();
        ksort($fields);
        ksort($decoded);
        self::assertSame($fields, $decoded);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * @param ActionPayloadDTO $request Independent input to the real handler
     * @return string The encoded reply addressed to the admin connection
     */
    private function reply(ActionPayloadDTO $request): string
    {
        $router = new PageSignalRouter($this->pageFactory(), new ActionRouteConfig(CountryActionsWireHilos::getPageActionRoutes()));
        $router->dispatchAction(
            new WebSocketActionSignalDTO(self::ACCEPT_KEY, $request->getAction(), $request->toArray(), '1'),
            SignalSource::WEBSOCKET,
        );
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(WebSocketSignalData::class, $signal?->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return WireContractServer::frame($signal);
    }

    /** @return HilosPageFactory Project registry as served by the I18n library */
    private function pageFactory(): HilosPageFactory
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn(self::COUNTRY_WRITER);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_I18N_LIBRARY));

        return new HilosPageFactory($agent, CountryActionsWireHilos::class);
    }
}

/** Database and browser bindings for a country action on an administrator connection. */
abstract class CountryActionsWireEnvironment extends FrameworkRollbackIntegrationTestCase
{
    /** Agent owning the country fixtures and the page actions. */
    protected const string COUNTRY_WRITER = 'country-actions-wire-test';

    /** Tables created from their migration stubs beside the parent's, in creation order. */
    private const array TABLES = [
        'hilos_user_merge', 'hilos_account_deletion', 'hilos_language', 'hilos_country', 'hilos_locale', 'hilos_country_name',
    ];

    /** @var class-string<Hilos> Facade bound before the case */
    private string $previousFacade = Hilos::class;
    private string|false $previousDefaultLanguage;
    private ?int $writerToken = null;
    private ?BrowserContext $previousBrowser = null;
    private ?SettingsAccessor $previousSettings = null;
    /** @var list<string> Tables this environment created, including a partial setup */
    private array $createdTables = [];

    /** Mounts the I18n tables, their writer and the admin connection before the rollback scope. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousDefaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        $this->previousFacade = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousSettings = Hilos::$setting;
        parent::prepareIntegrationEnvironment();
        foreach (self::TABLES as $table) {
            self::runStub($table, down: false);
            $this->createdTables[] = $table;
        }
        // Distinct ID ranges make a transposed country, language, locale or name visible on the wire.
        Database::sqlRun('ALTER TABLE hilos_country AUTO_INCREMENT = 141');
        Database::sqlRun('ALTER TABLE hilos_language AUTO_INCREMENT = 47');
        Database::sqlRun('ALTER TABLE hilos_locale AUTO_INCREMENT = 501');
        Database::sqlRun('ALTER TABLE hilos_country_name AUTO_INCREMENT = 301');
        Schema::reset();
        Schema::initialize();
        foreach ([HilosDbContext::countries, HilosDbContext::languages, HilosDbContext::locales, HilosDbContext::countryNames] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::COUNTRY_WRITER);
        }
        $this->writerToken = ExecutionContext::push(new ExecutionFrame(agentId: self::COUNTRY_WRITER));
        Hilos::$sr = new SignalRouter();
        Hilos::$setting = new SettingsAccessor();
        AccountStandingResolver::forgetAll();
        CountryActionsWireHilos::initBrowser(new IdentityTestBrowser(1, true));
    }

    /** Releases the test schema and restores settings and browser bindings. */
    protected function releaseIntegrationEnvironment(): void
    {
        $failures = [];
        try {
            AccountStandingResolver::forgetAll();
            if ($this->writerToken !== null) {
                ExecutionContext::pop($this->writerToken);
            }
            TruthSourceRegistry::unregisterAgent(self::COUNTRY_WRITER);
            foreach (array_reverse($this->createdTables) as $table) {
                try {
                    self::runStub($table, down: true);
                } catch (Throwable $failure) {
                    $failures[] = $table . ': ' . $failure->getMessage();
                }
            }
        } finally {
            $this->createdTables = [];
            try {
                parent::releaseIntegrationEnvironment();
            } catch (Throwable $failure) {
                $failures[] = $failure->getMessage();
            } finally {
                putenv($this->previousDefaultLanguage === false
                    ? EnvConstants::HILOS_DEFAULT_LANGUAGE->name
                    : EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $this->previousDefaultLanguage);
                Hilos::$setting = $this->previousSettings;
                $this->previousFacade::initBrowser($this->previousBrowser);
                if ($this->previousBrowser === null) {
                    Hilos::resetBrowser();
                }
            }
        }
        if ($failures !== []) {
            throw new RuntimeException(implode("\n", $failures));
        }
    }

    /**
     * @param string $table Framework table with a migration stub
     * @param bool $down Whether to drop the table instead of creating it
     */
    private static function runStub(string $table, bool $down): void
    {
        $name = 'create_' . $table;
        if ($down) {
            $name .= '_down';
        }
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$name}.sql"));
    }
}

/** Registers the list, country card and names tab with their production action maps. */
abstract class CountryActionsWireHilos extends Hilos
{
    public const array PAGES = [
        WireCountriesListPage::PAGE => WireCountriesListPage::class,
        WireCountryPage::PAGE => WireCountryPage::class,
        WireCountryNamesPage::PAGE => WireCountryNamesPage::class,
    ];
}

/** The CountriesList page mounted on the I18n library. */
final class WireCountriesListPage extends AbstractHilosI18nCountriesListPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

/** The Country page mounted on the I18n library. */
final class WireCountryPage extends AbstractHilosI18nCountryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

/** The CountryNames page mounted on the I18n library. */
final class WireCountryNamesPage extends AbstractHilosI18nCountryNamesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}
