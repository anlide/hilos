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
use Hilos\Pages\I18n\Details\AbstractHilosI18nLanguageLocalesPage;
use Hilos\Pages\I18n\Details\AbstractHilosI18nLanguageNamesPage;
use Hilos\Pages\I18n\Details\AbstractHilosI18nLanguagePage;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageDeleteActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageNameAddActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageNameDeleteActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageNameOverrideDeleteActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageNameUpdateActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageSwitchOffActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageSwitchOnActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageUpdateActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLocaleAddActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLocaleDeleteActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLocaleSwitchOffActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLocaleSwitchOnActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLocaleUpdateActionDTO;
use Hilos\Pages\I18n\Lists\AbstractHilosI18nLanguagesListPage;
use Hilos\Pages\I18n\Lists\DTO\HilosI18nLanguageAddActionDTO;
use Hilos\Pages\I18n\Lists\DTO\HilosI18nLanguageRowDeleteActionDTO;
use Hilos\Pages\I18n\Lists\DTO\HilosI18nLanguageRowUpdateActionDTO;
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

/** Language actions across the socket, page factory, handler and reply encoder. */
#[IntegrationTest]
final class HilosI18nLanguageActionsWireContractTest extends LanguageActionsWireEnvironment
{
    private const string ACCEPT_KEY = 'language-admin';

    /** A second submission of the same language code is refused. */
    public function testAdd(): void
    {
        $request = new HilosI18nLanguageAddActionDTO('ar', 'العربية', true);
        $saved = $this->reply($request);
        $refused = $this->reply($request);

        WireContract::read('action/hilos_i18n_language_add.json')->prove($this->proofs($request, $saved, $refused));
    }

    /** @return iterable<string, array{string, ActionPayloadDTO}> Card and row actions on the same language */
    public static function languageActions(): iterable
    {
        yield 'row-delete' => ['action/hilos_i18n_language_row_delete.json', new HilosI18nLanguageRowDeleteActionDTO(19)];
        yield 'delete' => ['action/hilos_i18n_language_delete.json', new HilosI18nLanguageDeleteActionDTO(19)];
        yield 'row-update' => ['action/hilos_i18n_language_row_update.json', new HilosI18nLanguageRowUpdateActionDTO(19, 'Edited name', true)];
        yield 'update' => ['action/hilos_i18n_language_update.json', new HilosI18nLanguageUpdateActionDTO(19, 'Edited name', true)];
        yield 'switch-on' => ['action/hilos_i18n_language_switch_on.json', new HilosI18nLanguageSwitchOnActionDTO(19)];
        yield 'switch-off' => ['action/hilos_i18n_language_switch_off.json', new HilosI18nLanguageSwitchOffActionDTO(19)];
    }

    /**
     * @param string $address Sample for the production action
     * @param ActionPayloadDTO $request Same input before and after the language exists
     */
    #[DataProvider('languageActions')]
    public function testLanguageAction(string $address, ActionPayloadDTO $request): void
    {
        $refused = $this->reply($request);
        $language = Hilos::$db->languages->actions->create('uk', 'Українська', false);
        self::assertSame(19, $language->id);
        if ($request instanceof HilosI18nLanguageSwitchOffActionDTO) {
            $language->actions->switchOn();
        }

        WireContract::read($address)->prove($this->proofs($request, $this->reply($request), $refused));
    }

    /** Base name and correction are separate submissions against the same language pair. */
    public function testNameAdd(): void
    {
        $this->createNameCoordinates();
        $base = new HilosI18nLanguageNameAddActionDTO(19, 20, null, null, 'Original');
        $correction = new HilosI18nLanguageNameAddActionDTO(19, 20, 501, 301, 'Correction');
        WireContract::read('action/hilos_i18n_language_name_add.json')->prove([
            ...$this->repeatNameAction($base, 'base-'),
            ...$this->repeatNameAction($correction, 'correction-'),
        ]);
    }

    /** Repeating either edit after it succeeded presents the previous text. */
    public function testNameUpdate(): void
    {
        $this->createNames();
        WireContract::read('action/hilos_i18n_language_name_update.json')->prove([
            ...$this->repeatNameAction(new HilosI18nLanguageNameUpdateActionDTO(19, 20, null, 301, 'Edited', 'Original'), 'base-'),
            ...$this->repeatNameAction(new HilosI18nLanguageNameUpdateActionDTO(19, 20, 501, 302, 'Edited', 'Correction'), 'correction-'),
        ]);
    }

    /** @return iterable<string, array{string, ActionPayloadDTO}> The two deletion actions */
    public static function nameDeletions(): iterable
    {
        yield 'base' => ['action/hilos_i18n_language_name_delete.json', new HilosI18nLanguageNameDeleteActionDTO(19, 20, 301, 'Original')];
        yield 'correction' => [
            'action/hilos_i18n_language_name_override_delete.json',
            new HilosI18nLanguageNameOverrideDeleteActionDTO(19, 20, 501, 302, 'Correction'),
        ];
    }

    /**
     * @param string $address Sample for the deletion
     * @param ActionPayloadDTO $request Confirmed text and coordinates
     */
    #[DataProvider('nameDeletions')]
    public function testNameDelete(string $address, ActionPayloadDTO $request): void
    {
        $this->createNames();
        WireContract::read($address)->prove($this->repeatNameAction($request));
    }

    /** Creates the subject and writing language, with one country locale for a correction. */
    private function createNameCoordinates(): void
    {
        $subject = Hilos::$db->languages->actions->create('qx', 'Subject', false);
        $writing = Hilos::$db->languages->actions->create('qw', 'Writing', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = Hilos::$db->locales->actions->create($writing, $country, self::formats());
        self::assertSame([19, 20, 501], [$subject->id, $writing->id, $locale->id]);
    }

    /** Stores the two independently addressed names before an edit or a deletion. */
    private function createNames(): void
    {
        $this->createNameCoordinates();
        $subject = Hilos::$db->languages[19];
        $writing = Hilos::$db->languages[20];
        $base = Hilos::$db->languageNames->actions->createManual($subject, $writing, null, 'Original');
        $correction = Hilos::$db->languageNames->actions->createManual($subject, $writing, Hilos::$db->locales[501], 'Correction');
        self::assertSame([301, 302], [$base->id, $correction->id]);
    }

    /**
     * @param ActionPayloadDTO $request Same captured input for success and the later refusal
     * @param string $prefix Case name prefix
     * @return array<string, callable(WireContractCase): void> Proofs for the two submissions
     */
    private function repeatNameAction(ActionPayloadDTO $request, string $prefix = ''): array
    {
        $saved = $this->reply($request);
        return $this->proofs($request, $saved, $this->reply($request), $prefix);
    }

    /** @return iterable<string, array{string, ActionPayloadDTO, ActionPayloadDTO}> Countryless and country-specific requests */
    public static function localeActions(): iterable
    {
        yield 'add' => [
            'action/hilos_i18n_locale_add.json',
            new HilosI18nLocaleAddActionDTO(19, null, self::formats()),
            new HilosI18nLocaleAddActionDTO(19, 101, self::formats()),
        ];
        yield 'update' => [
            'action/hilos_i18n_locale_update.json',
            new HilosI18nLocaleUpdateActionDTO(19, null, 501, self::formats('YYYY-MM-DD')),
            new HilosI18nLocaleUpdateActionDTO(19, 101, 502, self::formats('YYYY-MM-DD')),
        ];
        yield 'switch-on' => [
            'action/hilos_i18n_locale_switch_on.json',
            new HilosI18nLocaleSwitchOnActionDTO(19, null, 501),
            new HilosI18nLocaleSwitchOnActionDTO(19, 101, 502),
        ];
        yield 'switch-off' => [
            'action/hilos_i18n_locale_switch_off.json',
            new HilosI18nLocaleSwitchOffActionDTO(19, null, 501),
            new HilosI18nLocaleSwitchOffActionDTO(19, 101, 502),
        ];
        yield 'delete' => [
            'action/hilos_i18n_locale_delete.json',
            new HilosI18nLocaleDeleteActionDTO(19, null, 501),
            new HilosI18nLocaleDeleteActionDTO(19, 101, 502),
        ];
    }

    /**
     * @param string $address Sample shared by both locale shapes
     * @param ActionPayloadDTO $countryless Request for the language alone
     * @param ActionPayloadDTO $pair Request for the language and country
     */
    #[DataProvider('localeActions')]
    public function testLocaleAction(string $address, ActionPayloadDTO $countryless, ActionPayloadDTO $pair): void
    {
        $language = Hilos::$db->languages->actions->create('qx', 'Subject', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        self::assertSame([19, 101], [$language->id, $country->id]);
        $proofs = [];
        foreach (['language-' => $countryless, 'country-' => $pair] as $prefix => $request) {
            if ($request instanceof HilosI18nLocaleAddActionDTO) {
                $saved = $this->reply($request);
                $refused = $this->reply($request);
            } else {
                $refused = $this->reply($request);
                $locale = Hilos::$db->locales->actions->create($language, $request === $pair ? $country : null, self::formats());
                self::assertSame($request->localeId, $locale->id);
                if ($request instanceof HilosI18nLocaleSwitchOffActionDTO) {
                    $locale->actions->switchOn();
                }
                $saved = $this->reply($request);
            }
            $proofs += $this->proofs($request, $saved, $refused, $prefix);
        }
        WireContract::read($address)->prove($proofs);
    }

    /**
     * @param string $date Date template submitted with the other seven formats
     * @return LocaleFormats Formats accepted by the locale actions
     */
    private static function formats(string $date = 'DD/MM/YYYY'): LocaleFormats
    {
        return new LocaleFormats(
            $date, 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX', 'Street, House, City, Index',
            MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
        );
    }

    /**
     * @param ActionPayloadDTO $expected Independently prepared request to the registered action
     * @param string $saved Encoded acknowledgement
     * @param string $refused Encoded domain refusal
     * @param string $prefix Case name prefix for an address with two forms
     * @return array<string, callable(WireContractCase): void> Proof for each direction
     */
    private function proofs(ActionPayloadDTO $expected, string $saved, string $refused, string $prefix = ''): array
    {
        return [
            $prefix . 'request' => fn (WireContractCase $case) => $this->assertRequest($case, $expected),
            $prefix . 'saved' => static fn (WireContractCase $case) => $case->assertSent($saved),
            $prefix . 'refused' => static fn (WireContractCase $case) => $case->assertSent($refused),
        ];
    }

    /**
     * @param WireContractCase $case Browser sample delivered to the real socket reader
     * @param ActionPayloadDTO $expected Independently prepared DTO for this action
     */
    private function assertRequest(WireContractCase $case, ActionPayloadDTO $expected): void
    {
        $request = $this->accept($case->json());
        $frame = $case->frame;
        self::assertSame($frame['requestId'], $request->requestId);
        self::assertSame($frame['action'], $request->action);
        $dto = $this->pageFactory()->createActionPayloadDTO($request->action, $request->data);
        self::assertSame($expected::class, $dto::class);
        self::assertSame($request->action, $dto->getAction());
        self::assertSame($expected->toArray(), $dto->toArray());
        $fields = $frame['data'];
        $decoded = $dto->toArray();
        ksort($fields);
        ksort($decoded);
        self::assertSame($fields, $decoded);
    }

    /**
     * @param string $json Complete browser request for the socket reader
     * @return WebSocketActionSignalDTO Signal queued for the page router
     */
    private function accept(string $json): WebSocketActionSignalDTO
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = self::ACCEPT_KEY;
        $client->acceptedActions = array_keys(LanguageActionsWireHilos::getPageActionRoutes());
        $client->acceptJson($json);

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::ACTION, $signal?->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        $request = $signal->data;
        self::assertSame(self::ACCEPT_KEY, $request->acceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $request;
    }

    /**
     * @param ActionPayloadDTO $request Independent input to the socket reader and page handler
     * @return string Reply from the admin connection's queue
     */
    private function reply(ActionPayloadDTO $request): string
    {
        $json = json_encode([
            'type' => SignalTypeConstants::ACTION,
            'action' => $request->getAction(),
            'data' => $request->toArray(),
            'requestId' => '1',
        ], JSON_THROW_ON_ERROR);
        $router = new PageSignalRouter($this->pageFactory(), new ActionRouteConfig(LanguageActionsWireHilos::getPageActionRoutes()));
        $router->dispatchAction($this->accept($json), SignalSource::WEBSOCKET);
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
        $agent->method('getId')->willReturn(self::LANGUAGE_WRITER);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_I18N_LIBRARY));

        return new HilosPageFactory($agent, LanguageActionsWireHilos::class);
    }
}

/** Database and browser bindings for a language action on an administrator connection. */
abstract class LanguageActionsWireEnvironment extends FrameworkRollbackIntegrationTestCase
{
    /** Agent owning the language fixtures and the page actions. */
    protected const string LANGUAGE_WRITER = 'language-actions-wire-test';

    /** Tables created from their migration stubs beside the parent's, in creation order. */
    private const array TABLES = [
        'hilos_user_merge', 'hilos_account_deletion', 'hilos_language', 'hilos_country', 'hilos_locale', 'hilos_country_name', 'hilos_language_name',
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
        Database::sqlRun('ALTER TABLE hilos_language AUTO_INCREMENT = 19');
        Database::sqlRun('ALTER TABLE hilos_country AUTO_INCREMENT = 101');
        Database::sqlRun('ALTER TABLE hilos_locale AUTO_INCREMENT = 501');
        Database::sqlRun('ALTER TABLE hilos_language_name AUTO_INCREMENT = 301');
        Schema::reset();
        Schema::initialize();
        foreach ([HilosDbContext::languages, HilosDbContext::countries, HilosDbContext::locales, HilosDbContext::languageNames] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::LANGUAGE_WRITER);
        }
        $this->writerToken = ExecutionContext::push(new ExecutionFrame(agentId: self::LANGUAGE_WRITER));
        Hilos::$sr = new SignalRouter();
        Hilos::$setting = new SettingsAccessor();
        AccountStandingResolver::forgetAll();
        LanguageActionsWireHilos::initBrowser(new IdentityTestBrowser(1, true));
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
            TruthSourceRegistry::unregisterAgent(self::LANGUAGE_WRITER);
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

/** Registers the list, language card and its tabs with their production action maps. */
abstract class LanguageActionsWireHilos extends Hilos
{
    public const array PAGES = [
        WireLanguagesListPage::PAGE => WireLanguagesListPage::class,
        WireLanguageNamesPage::PAGE => WireLanguageNamesPage::class,
        WireLanguageLocalesPage::PAGE => WireLanguageLocalesPage::class,
        WireLanguagePage::PAGE => WireLanguagePage::class,
    ];
}

/** The LanguagesList page mounted on the I18n library. */
final class WireLanguagesListPage extends AbstractHilosI18nLanguagesListPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

/** The Language page mounted on the I18n library. */
final class WireLanguagePage extends AbstractHilosI18nLanguagePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

/** The language names tab mounted on the I18n library. */
final class WireLanguageNamesPage extends AbstractHilosI18nLanguageNamesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

/** The language locales tab mounted on the I18n library. */
final class WireLanguageLocalesPage extends AbstractHilosI18nLanguageLocalesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}
