<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Generator;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\AdminViewMode\WireField;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Session\BrowserTimeZone;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Copyright\PageCopyright;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\TableViewportSubscription;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Database\Schema\Schema;
use Hilos\Database\View\Item\Language;
use Hilos\Database\View\Item\Locale;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Country\IpCountryFile;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\DTO\PageTranslations;
use Hilos\I18n\DTO\TabLadderInputs;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\I18n\DTO\TabLanguage;
use Hilos\I18n\DTO\TabLanguageAddresses;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Translation\TabTranslations;
use Hilos\I18n\Translation\TranslationKey;
use Hilos\I18n\Weekday;
use Hilos\Pages\AbstractHilosAboutPage;
use Hilos\Pages\AbstractHilosDashboardPage;
use Hilos\Runtime\DTO\RtStalenessSignalData;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections as StateSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection as StateSessionConnection;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\HilosSessionConnectionsActions;
use Hilos\Runtime\View\Actions\Item\HilosConnectionActions;
use Hilos\Runtime\View\Collection\HilosSessionConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosSessionConnection;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\PageSubscriptionProof;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\PageTranslationSocket;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Logger;
use LogicException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/**
 * Every handshake response tells its tab the language and the region, and the connection row keeps them (HIL-109).
 *
 * A guest and a signed-in person each hold one tab. The harness carries queued frames through the
 * ordinary declarative router from the real sessions library to a minimal project host, which sends
 * through the framework's stamped handshake, as every demo does. The reference is seeded through its
 * own actions; the choice of a person is not read yet, so the ladder takes what the tab's browser
 * asks for (HIL-2309), and the default language when it asks for nothing available.
 *
 * The country of a connection (HIL-2311) is looked up by the library in MaxMind's
 * GeoIP2-Country-Test.mmdb from framework/tests/Fixtures/Mmdb, copied into a temporary ip_country
 * directory before the library's first handshake; its source data place 2001:218:: in Japan.
 *
 * The address of a page (HIL-2313) is the Origin the browser sends with the handshake; the case declares
 * two language addresses, de=de.example.org and ru=ru.example.org, in HILOS_LANGUAGE_HOSTS and the main
 * host example.org in HILOS_LANGUAGE_MAIN_HOST (HIL-2314), and gives the earlier values back after. A tab
 * whose language is set by its address is handed both hosts and the main host; every other tab, null.
 */
final class TabLanguageHandshakeIntegrationTest extends HilosSessionIntegrationTestCase
{
    use PersonAgentFrames;

    private const array TABLES = ['hilos_language', 'hilos_country', 'hilos_locale', 'hilos_country_name'];
    private const string REFERENCE_OWNER = 'test-agent:tab-language-reference';
    private const int PERSON = 7;
    private const string TOKEN_GUEST = '0123456789abcdef0123456789abcdef';
    private const string TOKEN_PERSON = 'fedcba9876543210fedcba9876543210';
    private const string TAB_GUEST = 'tab-language-guest';
    private const string TAB_PERSON = 'tab-language-person';
    private const string TAB_PERSON_SECOND = 'tab-language-person-second';
    private const string TAB_PERSON_RECONNECTED = 'tab-language-person-reconnected';
    private const string ADDRESS_JP = '2001:218::1';
    private const string ADDRESS_GB = '81.2.69.160';
    private const string LANGUAGE_HOSTS = 'de=de.example.org,ru=ru.example.org';
    private const string MAIN_HOST = 'example.org';
    private const string ORIGIN_DE = 'https://de.example.org';
    private const string ORIGIN_MAIN = 'https://example.org';
    private const string HOST_DE = 'de.example.org';
    private const array LANGUAGE_ADDRESSES = [
        TabLanguageAddresses::hosts => ['de' => self::HOST_DE, 'ru' => 'ru.example.org'],
        TabLanguageAddresses::mainHost => self::MAIN_HOST,
    ];
    private const string LOG_LINE = 'The tab language could not be decided';
    private const string WRITE_LOG_LINE = 'The tab language could not be written on its connection row';
    private const string ADDRESSES_LOG_LINE = 'The language addresses of the tab could not be read';

    private TabLanguageHandshakeTestSessionsLibrary $sessions;
    private TabLanguageHandshakeTestHost $host;
    private ?SignalRouter $previousRouter = null;
    private ?RtContext $previousRuntime = null;
    private string $previousAppClass;
    private string|false $previousDefaultLanguage;
    private string|false $previousLanguageHosts;
    private string|false $previousLanguageMainHost;
    private ?FsContext $previousFs = null;

    /** Temporary ip_country directory of the case. */
    private string $ipCountryDirectory;

    /** @return iterable<string, array{string, string, bool}> Default languages written either way */
    public static function defaultLanguages(): iterable
    {
        yield 'left to right' => ['es', 'Español', false];
        yield 'right to left' => ['ar', 'العربية', true];
    }

    /**
     * @param string $code Default language code
     * @param string $nativeName Its native name
     * @param bool $rtl Its writing direction
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    #[DataProvider('defaultLanguages')]
    public function testGuestAndSignedInTabsAreToldTheDefaultLanguageAndTheRowKeepsIt(string $code, string $nativeName, bool $rtl): void
    {
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $code);
        [$language, $locale] = $this->seedLanguage($code, $nativeName, $rtl);
        $expected = new TabLanguage($language->id, $code, $rtl, $locale->id, $locale->code, LocaleFormats::ofLocale($locale))->toArray();

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST);
        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON);
        $handshakes = $this->handshakeFrames($this->carryFrames());

        self::assertSame([self::TAB_GUEST, self::TAB_PERSON], array_map(
            static fn (WebSocketSignalData $frame): ?string => $frame->targetAcceptKey,
            $handshakes,
        ));
        $guest = $handshakes[0]->data->toArray()[HandshakeResponseSignalData::entities][HandshakeResponseSignalData::currentUser];
        $person = $handshakes[1]->data->toArray()[HandshakeResponseSignalData::entities][HandshakeResponseSignalData::currentUser];
        self::assertNull($guest);
        self::assertSame(self::PERSON, $person[HandshakeResponseSignalData::id]);
        foreach ($handshakes as $frame) {
            $tabLanguage = self::tabLanguageOf($frame);
            self::assertSame($expected, $tabLanguage);
            self::assertSame($rtl, $tabLanguage[TabLanguage::rtl]);
            self::assertSame(1, $frame->data->translationRevision);
            self::assertSame([
                LocaleFormats::date, LocaleFormats::time, LocaleFormats::number, LocaleFormats::phone,
                LocaleFormats::address, LocaleFormats::measurement, LocaleFormats::collation, LocaleFormats::firstWeekday,
            ], array_keys($tabLanguage[TabLanguage::formats]));
            self::assertSame(Weekday::MONDAY->value, $tabLanguage[TabLanguage::formats][LocaleFormats::firstWeekday]);
        }
        foreach ([self::TAB_GUEST, self::TAB_PERSON] as $acceptKey) {
            $row = Hilos::$rt->tabLanguageConnections[$acceptKey];
            self::assertSame($language->id, $row->languageId);
            self::assertSame($locale->id, $row->localeId);
            self::assertSame(1, $row->translationRevision);
            self::assertSame(0, $row->translationGeneration);
            self::assertNull($row->translationVariantId);
        }
    }

    /** @throws HilosException When the reference, a handshake or a delivery hop fails */
    public function testARepeatedFrameWithTheSameLanguageLeavesTheRowAlone(): void
    {
        [$language, $locale] = $this->seedLanguage('es', 'Español', false);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON);
        $first = $this->carryFrames();
        self::assertCount(1, $this->languageWrites($first), 'The first frame writes the language on the new row');

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON);
        $repeat = $this->carryFrames();

        self::assertSame([], $this->languageWrites($repeat));
        $handshakes = $this->handshakeFrames($repeat);
        self::assertCount(1, $handshakes);
        self::assertSame(1, $handshakes[0]->data->translationRevision);
        self::assertSame($language->id, self::tabLanguageOf($handshakes[0])[TabLanguage::languageId]);
        self::assertSame($locale->id, Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->localeId);
    }

    /** @throws HilosException When the reference, a handshake or a delivery hop fails */
    public function testAProjectWithoutI18nIsToldNullAndTheRowStaysEmpty(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$russian, $russianLocale] = $this->seedLanguage('ru', 'Русский', false);
        $decidedPair = [$russian->id, $russianLocale->id];

        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON, 'ru');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [self::TAB_PERSON_SECOND => $decidedPair]);
        self::assertLogoutTranslation(self::TAB_PERSON_SECOND, 'ru', 'Выйти');

        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, TabLanguageHandshakeWithoutI18nTestHilos::class);

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'es', self::ADDRESS_JP, self::ORIGIN_DE);
        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'es-MX,es;q=0.9', self::ADDRESS_GB, self::ORIGIN_DE);
        $frames = $this->carryFrames();

        $this->assertToldNull($frames, [self::TAB_GUEST, self::TAB_PERSON, self::TAB_PERSON_SECOND], [
            self::TAB_PERSON_SECOND => $decidedPair,
        ]);
        self::assertSame([], $this->languageWrites($frames));
        foreach ([self::TAB_GUEST, self::TAB_PERSON] as $acceptKey) {
            self::assertNull(TabTranslations::forConnection($acceptKey));
            self::assertNull(Hilos::$rt->tabLanguageConnections[$acceptKey]->browserLanguages);
            self::assertNull(Hilos::$rt->tabLanguageConnections[$acceptKey]->connectionCountry);
            self::assertNull(Hilos::$rt->tabLanguageConnections[$acceptKey]->addressLanguage);
        }
        self::assertNull(TabTranslations::forConnection(self::TAB_PERSON_SECOND));
        self::assertSame($decidedPair, self::connectionLanguagePair(self::TAB_PERSON_SECOND));
        self::assertSame([], $this->carryFrames(), 'Reading translations queues no writes');
    }

    /**
     * The tab that connected is told the first available language its browser names by weight, and
     * its row keeps the request beside the language, in the one write that settles both.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testATabIsToldTheLanguageItsBrowserAsksForAndTheRowKeepsTheRequest(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$russian, $russianLocale] = $this->seedLanguage('ru', 'Русский', false);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'ru-UA,ru;q=0.9,en;q=0.5');
        $frames = $this->carryFrames();

        $handshakes = $this->handshakeFrames($frames);
        self::assertCount(1, $handshakes);
        $tabLanguage = self::tabLanguageOf($handshakes[0]);
        self::assertSame($russian->id, $tabLanguage[TabLanguage::languageId]);
        self::assertSame($russianLocale->id, $tabLanguage[TabLanguage::localeId]);
        $row = Hilos::$rt->tabLanguageConnections[self::TAB_PERSON];
        self::assertSame('ru-UA,ru,en', $row->browserLanguages);
        self::assertSame($russian->id, $row->languageId);
        self::assertSame($russianLocale->id, $row->localeId);
        $writes = $this->languageWrites($frames);
        self::assertCount(1, $writes);
        self::assertSame('ru-UA,ru,en', $writes[0]->row[StateSessionConnection::browserLanguages]);
        self::assertSame(1, $writes[0]->row[StateSessionConnection::translationRevision]);
        self::assertSame(0, $writes[0]->row[StateSessionConnection::translationGeneration]);
    }

    /**
     * The handshake of a second tab reaches every tab of the session, and a restatement names them
     * all without any header: each tab keeps the language of its own browser and its own row, and
     * only the tab that connected is written.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testEachTabOfASessionKeepsItsOwnBrowserLanguageOnFramesThatReachThemAll(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$russian] = $this->seedLanguage('ru', 'Русский', false);
        [$german] = $this->seedLanguage('de', 'Deutsch', false);
        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'ru-UA,ru;q=0.9,en;q=0.5');
        $this->carryFrames();
        $expected = [
            self::TAB_PERSON => [$russian->id, 'ru-UA,ru,en'],
            self::TAB_PERSON_SECOND => [$german->id, 'de'],
        ];

        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON, 'de');
        $second = $this->carryFrames();

        $this->assertTabsKeepTheirBrowserLanguage($second, $expected);
        $writes = $this->languageWrites($second);
        self::assertCount(1, $writes, 'Only the tab that connected is written');
        self::assertSame(self::TAB_PERSON_SECOND, $writes[0]->stateId);

        $restated = $this->restate(self::TOKEN_PERSON, [self::TAB_PERSON, self::TAB_PERSON_SECOND]);

        $this->assertTabsKeepTheirBrowserLanguage($restated, $expected);
        self::assertSame([], $this->languageWrites($restated));
    }

    public function testTranslationsFollowEachTabOfTheSameSessionWithoutWritingItsLanguage(): void
    {
        $this->openPageTabs();

        $before = [
            self::TAB_PERSON => self::connectionLanguagePair(self::TAB_PERSON),
            self::TAB_PERSON_SECOND => self::connectionLanguagePair(self::TAB_PERSON_SECOND),
        ];
        $readings = [
            [self::TAB_PERSON, 'ru', 'Выйти', 'Поиск пользователей…', 'Сессии'],
            [self::TAB_PERSON_SECOND, 'he', 'התנתקות', 'חיפוש משתמשים…', 'הפעלות'],
            [self::TAB_PERSON, 'ru', 'Выйти', 'Поиск пользователей…', 'Сессии'],
        ];
        foreach ($readings as [$acceptKey, $tag, $logoutText, $searchText, $sessionTitle]) {
            $translations = TabTranslations::forConnection($acceptKey);
            self::assertNotNull($translations);
            self::assertSame($before[$acceptKey][0], $translations->languageId, $acceptKey);
            self::assertNull($translations->variantLocaleId, $acceptKey);
            self::assertSame([[$tag], ['es']], $translations->tags->byLanguage(), $acceptKey);

            $logout = $translations->reader->groupString('layout', 'menu_logout');
            $search = $translations->reader->pageString(HilosPageConstants::HILOS_USERS, 'search_placeholder');
            $session = $translations->reader->noun('session');
            self::assertSame([$tag, $logoutText], [$logout->tag, $logout->text], $acceptKey);
            self::assertSame([$tag, $searchText], [$search->tag, $search->text], $acceptKey);
            self::assertSame([$tag, $sessionTitle], [$session->tag, $session->title], $acceptKey);
        }

        foreach ($before as $acceptKey => $pair) {
            self::assertSame($pair, self::connectionLanguagePair($acceptKey));
        }
        self::assertSame([], $this->carryFrames(), 'Reading translations queues no writes');
    }

    public function testFullPageHeadsUseTheLanguageOfEachTabAndKeepViewerMasking(): void
    {
        $this->openPageTabs();
        $page = new TabLanguageHandshakeTestReportsPage($this->host);
        $russian = [
            PageCatalogConstants::WIRE_PAGE_LABEL => 'Отчёты',
            PageCatalogConstants::WIRE_PAGE_LEAD => 'Отчёты проекта.',
            PageCatalogConstants::WIRE_PAGE_BREADCRUMB => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Панель'],
                ['page' => $page::PAGE, 'label' => 'Отчёты проекта'],
            ],
            PageCatalogConstants::WIRE_PAGE_CHILDREN => [],
            PageCatalogConstants::WIRE_PAGE_HEAD_OWNER => ['page' => $page::PAGE, 'label' => 'Отчёты', 'lead' => 'Отчёты проекта.'],
            PageCatalogConstants::WIRE_PAGE_TABS => [
                ['page' => $page::PAGE, 'label' => 'Обзор'],
                ['page' => TabLanguageHandshakeTestReportHistoryPage::PAGE, 'label' => 'История'],
            ],
            'reportOwnerName' => HiddenValue::mark(),
        ];
        $hebrew = [
            PageCatalogConstants::WIRE_PAGE_LABEL => 'דוחות',
            PageCatalogConstants::WIRE_PAGE_LEAD => 'דוחות הפרויקט.',
            PageCatalogConstants::WIRE_PAGE_BREADCRUMB => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'לוח ניהול'],
                ['page' => $page::PAGE, 'label' => 'דוחות הפרויקט'],
            ],
            PageCatalogConstants::WIRE_PAGE_CHILDREN => [],
            PageCatalogConstants::WIRE_PAGE_HEAD_OWNER => ['page' => $page::PAGE, 'label' => 'דוחות', 'lead' => 'דוחות הפרויקט.'],
            PageCatalogConstants::WIRE_PAGE_TABS => [
                ['page' => $page::PAGE, 'label' => 'סקירה כללית'],
                ['page' => TabLanguageHandshakeTestReportHistoryPage::PAGE, 'label' => 'היסטוריה'],
            ],
            'reportOwnerName' => HiddenValue::mark(),
        ];

        self::assertSame($russian, $this->pageData($page, self::TAB_PERSON, viewer: true));
        self::assertSame($hebrew, $this->pageData($page, self::TAB_PERSON_SECOND, viewer: true));
        self::assertSame($russian, $this->pageData($page, self::TAB_PERSON, viewer: true));
        self::assertSame(
            [PageCatalogConstants::WIRE_PAGE_LABEL => 'Quarterly report', 'reportOwnerName' => 'Tab language person'] + $russian,
            $this->pageData($page, self::TAB_PERSON, viewer: false),
        );
    }

    public function testTheDashboardTranslatesServedCardsInSectionOrderForEachTab(): void
    {
        $this->openPageTabs();
        $page = new TabLanguageHandshakeTestDashboardPage($this->host);
        $readings = [
            [
                self::TAB_PERSON, 'Панель', 'Отчёты', 'Отчёты проекта.',
                'Пользователи', 'Пользователи приложения и операторы панели: присутствие, роли и доступ.',
            ],
            [
                self::TAB_PERSON_SECOND, 'לוח ניהול', 'דוחות', 'דוחות הפרויקט.',
                'משתמשים', 'משתמשי האפליקציה ומפעילי לוח הניהול: נוכחות, תפקידים וגישה.',
            ],
        ];
        foreach ($readings as [$acceptKey, $dashboard, $reports, $reportsLead, $users, $usersLead]) {
            $reportsCard = ['page' => TabLanguageHandshakeTestReportsPage::PAGE, 'label' => $reports, 'lead' => $reportsLead];
            $usersCard = ['page' => HilosPageConstants::HILOS_USERS, 'label' => $users, 'lead' => $usersLead];
            $data = $this->pageData($page, $acceptKey, viewer: true);

            self::assertSame([
                ['title' => 'Project', 'description' => 'Tools for the project.', 'items' => [$reportsCard]],
                [
                    'title' => 'People',
                    'description' => 'Who uses the project, what they may do, and what they agreed to.',
                    'items' => [$usersCard],
                ],
            ], $data[PageCatalogConstants::WIRE_DASHBOARD_SECTIONS]);
            self::assertSame([$usersCard, $reportsCard], $data[PageCatalogConstants::WIRE_PAGE_CHILDREN]);
            self::assertSame(
                [['page' => $page::PAGE, 'label' => $dashboard]],
                $data[PageCatalogConstants::WIRE_PAGE_BREADCRUMB],
            );
        }
    }

    public function testFirstFullPageResponseCarriesOnlyThePageStringsAndWordsInEachTabLanguage(): void
    {
        $this->openPageTabs();
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $page = new TabLanguageHandshakeTestUsersPage($this->host);
        $browser = $this->createPartialMock(BrowserContext::class, ['isAdminViewModeViewer']);
        $browser->method('isAdminViewModeViewer')->willReturn(false);
        $previousBrowser = Hilos::$browser;
        try {
            TabLanguageHandshakeTestHilos::initBrowser($browser);
            foreach ([self::TAB_PERSON, self::TAB_PERSON_SECOND] as $acceptKey) {
                Hilos::$sr->subscribeToPage($page::PAGE, new WebSocketPageSubscribeSignalDTO($acceptKey, $page::PAGE, []));
                ExecutionContext::run(
                    new ExecutionFrame(agentId: $this->host->getId()),
                    static fn () => $page->onSubscribe($acceptKey, new PageRouteParams([])),
                );
            }
            $queued = $this->carryFrames();
        } finally {
            Hilos::$browser = $previousBrowser;
        }

        self::assertCount(2, $queued);
        $byRecipient = [];
        foreach ($queued as $signal) {
            self::assertSame(SignalTypeConstants::WS_USER, $signal->signalType->getType());
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertNotNull($signal->data->targetAcceptKey);
            self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
            $byRecipient[$signal->data->targetAcceptKey][] = $signal->data->data->toArray();
        }

        self::assertSame([self::TAB_PERSON, self::TAB_PERSON_SECOND], array_keys($byRecipient));
        self::assertCount(1, $byRecipient[self::TAB_PERSON]);
        self::assertCount(1, $byRecipient[self::TAB_PERSON_SECOND]);
        self::assertNull(Hilos::$sr->groupSubscriptionName(self::TAB_PERSON, 'hilos_strings:layout'));
        self::assertNull(Hilos::$sr->groupSubscriptionName(self::TAB_PERSON_SECOND, 'hilos_strings:layout'));

        self::assertSame([
            PageResponseSignalData::page => HilosPageConstants::HILOS_USERS,
            PageResponseSignalData::payload => [
                PagePayload::data => [
                    'directoryScope' => 'active',
                    PageCatalogConstants::WIRE_PAGE_LABEL => 'Пользователи',
                    PageCatalogConstants::WIRE_PAGE_LEAD => 'Пользователи приложения и операторы панели: присутствие, роли и доступ.',
                    PageCatalogConstants::WIRE_PAGE_BREADCRUMB => [
                        ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Панель'],
                        ['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Пользователи'],
                    ],
                    PageCatalogConstants::WIRE_PAGE_CHILDREN => [],
                    'pageTranslations' => [
                        'strings' => [
                            [
                                'key' => 'search_placeholder',
                                'tag' => 'ru',
                                'params' => [],
                                'number' => null,
                                'text' => 'Поиск пользователей…',
                            ],
                        ],
                        'nouns' => [
                            [
                                'key' => 'session',
                                'tag' => 'ru',
                                'title' => 'Сессии',
                                'forms' => ['one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий'],
                            ],
                        ],
                    ],
                ],
            ],
            PageResponseSignalData::translationRevision => 1,
        ], $byRecipient[self::TAB_PERSON][0]);

        self::assertSame([
            PageResponseSignalData::page => HilosPageConstants::HILOS_USERS,
            PageResponseSignalData::payload => [
                PagePayload::data => [
                    'directoryScope' => 'active',
                    PageCatalogConstants::WIRE_PAGE_LABEL => 'משתמשים',
                    PageCatalogConstants::WIRE_PAGE_LEAD => 'משתמשי האפליקציה ומפעילי לוח הניהול: נוכחות, תפקידים וגישה.',
                    PageCatalogConstants::WIRE_PAGE_BREADCRUMB => [
                        ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'לוח ניהול'],
                        ['page' => HilosPageConstants::HILOS_USERS, 'label' => 'משתמשים'],
                    ],
                    PageCatalogConstants::WIRE_PAGE_CHILDREN => [],
                    'pageTranslations' => [
                        'strings' => [
                            [
                                'key' => 'search_placeholder',
                                'tag' => 'he',
                                'params' => [],
                                'number' => null,
                                'text' => 'חיפוש משתמשים…',
                            ],
                        ],
                        'nouns' => [
                            [
                                'key' => 'session',
                                'tag' => 'he',
                                'title' => 'הפעלות',
                                'forms' => ['one' => 'הפעלה', 'two' => 'הפעלות', 'other' => 'הפעלות'],
                            ],
                        ],
                    ],
                ],
            ],
            PageResponseSignalData::translationRevision => 1,
        ], $byRecipient[self::TAB_PERSON_SECOND][0]);

        foreach ($byRecipient as $responses) {
            $translations = $responses[0][PageResponseSignalData::payload][PagePayload::data][PageTranslations::WIRE_KEY];
            self::assertNotContains('menu_logout', array_column($translations[PageTranslations::STRINGS], 'key'));
            self::assertNotContains('member_heading', array_column($translations[PageTranslations::STRINGS], 'key'));
            self::assertNotContains('report', array_column($translations[PageTranslations::NOUNS], 'key'));
        }
    }

    public function testPageTranslationTemplatesKeepOnlyParameterNamesAndRespectViewerMasking(): void
    {
        $this->openPageTabs();
        $page = new TabLanguageHandshakeTestMemberPage($this->host);
        $memberName = Hilos::$db->users[self::PERSON]->name;
        self::assertSame('Tab language person', $memberName);
        $expectedTranslations = [
            PageTranslations::STRINGS => [
                [
                    'key' => 'member_heading',
                    'tag' => 'ru',
                    'params' => ['name'],
                    'number' => null,
                    'text' => 'Профиль [[:name]]',
                ],
            ],
            PageTranslations::NOUNS => [
                [
                    'key' => 'report',
                    'tag' => 'ru',
                    'title' => 'Отчёты',
                    'forms' => ['one' => 'отчёт', 'few' => 'отчёта', 'many' => 'отчётов'],
                ],
            ],
        ];

        $adminSignal = $this->subscribePage($page, self::TAB_PERSON, viewer: false, params: ['name' => $memberName]);
        self::assertInstanceOf(WebSocketSignalData::class, $adminSignal->data);
        $adminPayload = $adminSignal->data->data->toArray()[PageResponseSignalData::payload];
        self::assertSame([
            PagePayload::entities => ['member' => ['id' => self::PERSON, 'name' => $memberName]],
            PagePayload::data => [
                'name' => $memberName,
                'roleCode' => 'auditor',
                PageCatalogConstants::WIRE_PAGE_LABEL => $memberName,
                PageCatalogConstants::WIRE_PAGE_LEAD => 'Профиль и сводка участника.',
                PageCatalogConstants::WIRE_PAGE_BREADCRUMB => [
                    ['page' => $page::PAGE, 'label' => 'Карточка участника'],
                ],
                PageCatalogConstants::WIRE_PAGE_CHILDREN => [],
                PageTranslations::WIRE_KEY => $expectedTranslations,
            ],
        ], $adminPayload);
        self::assertStringNotContainsString(
            $memberName,
            $adminPayload[PagePayload::data][PageTranslations::WIRE_KEY][PageTranslations::STRINGS][0]['text'],
        );

        $viewerSignal = $this->subscribePage($page, self::TAB_PERSON, viewer: true, params: ['name' => $memberName]);
        self::assertInstanceOf(WebSocketSignalData::class, $viewerSignal->data);
        $viewerPayload = $viewerSignal->data->data->toArray()[PageResponseSignalData::payload];
        self::assertSame([
            PagePayload::entities => ['member' => HiddenValue::mark()],
            PagePayload::data => [
                PageCatalogConstants::WIRE_PAGE_LABEL => 'Карточка участника',
                PageCatalogConstants::WIRE_PAGE_LEAD => 'Профиль и сводка участника.',
                PageCatalogConstants::WIRE_PAGE_BREADCRUMB => [
                    ['page' => $page::PAGE, 'label' => 'Карточка участника'],
                ],
                PageCatalogConstants::WIRE_PAGE_CHILDREN => [],
                'name' => HiddenValue::mark(),
                'roleCode' => 'auditor',
                PageTranslations::WIRE_KEY => $expectedTranslations,
            ],
        ], $viewerPayload);
        self::assertStringNotContainsString($memberName, WireContractServer::addressed($viewerSignal, self::TAB_PERSON));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testLeavingAndReopeningPagesRebuildsOwnTranslationsWithFreshLanguageAndSupportsIdentitylessPages(): void
    {
        $this->openPageTabs();
        $usersPage = new TabLanguageHandshakeTestUsersPage($this->host);
        $memberPage = new TabLanguageHandshakeTestMemberPage($this->host);
        $barePage = new TabLanguageHandshakeTestBareStringsPage($this->host);

        $initialUsers = $this->pageData($usersPage, self::TAB_PERSON, viewer: false);
        self::assertSame(HilosPageConstants::HILOS_USERS, Hilos::$sr->pageSubscription(self::TAB_PERSON)?->page);
        self::assertSame(['search_placeholder'], array_column($initialUsers[PageTranslations::WIRE_KEY][PageTranslations::STRINGS], 'key'));
        self::assertSame(['session'], array_column($initialUsers[PageTranslations::WIRE_KEY][PageTranslations::NOUNS], 'key'));
        self::assertSame('Поиск пользователей…', $initialUsers[PageTranslations::WIRE_KEY][PageTranslations::STRINGS][0]['text']);

        Hilos::$sr->unsubscribeFromPage($usersPage::PAGE, new WebSocketPageUnsubscribeSignalDTO(self::TAB_PERSON));
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => $usersPage->onUnsubscribe(self::TAB_PERSON),
        );
        self::assertNull(Hilos::$sr->pageSubscription(self::TAB_PERSON));
        self::assertSame([self::TAB_PERSON], $usersPage->unsubscribed);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $memberData = $this->pageData($memberPage, self::TAB_PERSON, viewer: false);
        self::assertSame($memberPage::PAGE, Hilos::$sr->pageSubscription(self::TAB_PERSON)?->page);
        self::assertSame([
            PageTranslations::STRINGS => [
                [
                    'key' => 'member_heading',
                    'tag' => 'ru',
                    'params' => ['name'],
                    'number' => null,
                    'text' => 'Профиль [[:name]]',
                ],
            ],
            PageTranslations::NOUNS => [
                [
                    'key' => 'report',
                    'tag' => 'ru',
                    'title' => 'Отчёты',
                    'forms' => ['one' => 'отчёт', 'few' => 'отчёта', 'many' => 'отчётов'],
                ],
            ],
        ], $memberData[PageTranslations::WIRE_KEY]);

        Hilos::$sr->unsubscribeFromPage($memberPage::PAGE, new WebSocketPageUnsubscribeSignalDTO(self::TAB_PERSON));
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => $memberPage->onUnsubscribe(self::TAB_PERSON),
        );
        self::assertNull(Hilos::$sr->pageSubscription(self::TAB_PERSON));

        self::assertNull(PageCatalogResolver::identity($barePage::PAGE));
        self::assertFalse($barePage::SUPPLIES_DATES);
        $bareData = $this->pageData($barePage, self::TAB_PERSON, viewer: false);
        self::assertSame([
            PageTranslations::WIRE_KEY => [
                PageTranslations::STRINGS => [
                    [
                        'key' => 'bare_notice',
                        'tag' => 'ru',
                        'params' => [],
                        'number' => null,
                        'text' => 'Отдельное уведомление',
                    ],
                ],
                PageTranslations::NOUNS => [],
            ],
        ], $bareData);

        Hilos::$sr->unsubscribeFromPage($barePage::PAGE, new WebSocketPageUnsubscribeSignalDTO(self::TAB_PERSON));
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => $barePage->onUnsubscribe(self::TAB_PERSON),
        );
        self::assertNull(Hilos::$sr->pageSubscription(self::TAB_PERSON));

        [$hebrewLanguageId, $hebrewLocaleId] = self::connectionLanguagePair(self::TAB_PERSON_SECOND);
        self::assertNotNull($hebrewLanguageId);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => Hilos::$rt->tabLanguageConnections->actions->setTabLanguage(
                self::TAB_PERSON,
                TabLadderInputs::fromRow(Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]),
                $hebrewLanguageId,
                $hebrewLocaleId,
            ),
        );
        $this->carryFrames();
        self::assertSame([$hebrewLanguageId, $hebrewLocaleId], self::connectionLanguagePair(self::TAB_PERSON));

        $returnedUsers = $this->pageData($usersPage, self::TAB_PERSON, viewer: false);
        self::assertSame('משתמשים', $returnedUsers[PageCatalogConstants::WIRE_PAGE_LABEL]);
        self::assertSame([
            PageTranslations::STRINGS => [
                [
                    'key' => 'search_placeholder',
                    'tag' => 'he',
                    'params' => [],
                    'number' => null,
                    'text' => 'חיפוש משתמשים…',
                ],
            ],
            PageTranslations::NOUNS => [
                [
                    'key' => 'session',
                    'tag' => 'he',
                    'title' => 'הפעלות',
                    'forms' => ['one' => 'הפעלה', 'two' => 'הפעלות', 'other' => 'הפעלות'],
                ],
            ],
        ], $returnedUsers[PageTranslations::WIRE_KEY]);
    }

    public function testFullPageResponseOmitsPageTranslationsWithoutI18nWithoutDeclarationOrWithNavigationOnly(): void
    {
        $this->openPageTabs();
        self::assertNotNull(TabTranslations::forConnection(self::TAB_PERSON));

        $undeclaredPage = new TabLanguageHandshakeTestUndeclaredPage($this->host);
        self::assertNull(Hilos::translationCatalog()?->page($undeclaredPage::PAGE));
        $undeclaredData = $this->pageData($undeclaredPage, self::TAB_PERSON, viewer: false);
        self::assertSame([
            'plainNote' => 'kept',
            PageCatalogConstants::WIRE_PAGE_LABEL => 'Plain note',
            PageCatalogConstants::WIRE_PAGE_LEAD => 'Page outside translation declarations.',
            PageCatalogConstants::WIRE_PAGE_BREADCRUMB => [
                ['page' => $undeclaredPage::PAGE, 'label' => 'Plain note'],
            ],
            PageCatalogConstants::WIRE_PAGE_CHILDREN => [],
        ], $undeclaredData);
        self::assertArrayNotHasKey(PageTranslations::WIRE_KEY, $undeclaredData);
        self::assertSame(1, Hilos::$sr->pageSubscription(self::TAB_PERSON)->translationRevision);

        $navigationOnlyPage = new TabLanguageHandshakeTestReportsPage($this->host);
        $declaredNavigationOnly = Hilos::translationCatalog()?->page($navigationOnlyPage::PAGE);
        self::assertNotNull($declaredNavigationOnly);
        self::assertTrue($declaredNavigationOnly->strings->isEmpty());
        self::assertSame([], $declaredNavigationOnly->nounKeys);
        $navigationOnlyData = $this->pageData($navigationOnlyPage, self::TAB_PERSON, viewer: false);
        self::assertSame(
            ['page' => $navigationOnlyPage::PAGE, 'label' => 'Отчёты', 'lead' => 'Отчёты проекта.'],
            $navigationOnlyData[PageCatalogConstants::WIRE_PAGE_HEAD_OWNER],
        );
        self::assertArrayNotHasKey(PageTranslations::WIRE_KEY, $navigationOnlyData);

        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, TabLanguageHandshakeWithoutI18nTestHilos::class);
        self::assertNull(Hilos::translationCatalog());
        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'ru');
        $this->carryFrames();

        $usersPage = new TabLanguageHandshakeTestUsersPage($this->host);
        $expectedWithoutI18n = [
            'directoryScope' => 'active',
            PageCatalogConstants::WIRE_PAGE_LABEL => 'Users',
            PageCatalogConstants::WIRE_PAGE_LEAD => 'Application users and panel operators: presence, roles, and access.',
            PageCatalogConstants::WIRE_PAGE_BREADCRUMB => [
                ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                ['page' => HilosPageConstants::HILOS_USERS, 'label' => 'Users'],
            ],
            PageCatalogConstants::WIRE_PAGE_CHILDREN => [],
        ];
        foreach ([self::TAB_GUEST, self::TAB_PERSON] as $acceptKey) {
            self::assertNull(TabTranslations::forConnection($acceptKey));
            $withoutI18nData = $this->pageData($usersPage, $acceptKey, viewer: false);
            self::assertSame($expectedWithoutI18n, $withoutI18nData);
            self::assertArrayNotHasKey(PageTranslations::WIRE_KEY, $withoutI18nData);
            self::assertNull(Hilos::$sr->pageSubscription($acceptKey)->translationRevision);
        }
    }

    public function testAboutPageWireContractProvesTranslatedAndClearedResponsesAndPreservesProof(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$russian, $russianLocale] = $this->seedLanguage('ru', 'Русский', false);
        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'ru');
        $initial = $this->carryFrames();
        $this->assertHandshakeLanguagePairs($initial, [self::TAB_GUEST => [$russian->id, $russianLocale->id]]);

        $aboutPage = new TabLanguageHandshakeTestAboutPage($this->host);
        self::assertNull(PageCatalogResolver::identity($aboutPage::PAGE));
        $expectedTranslations = [
            PageTranslations::STRINGS => [
                [
                    'key' => 'hint',
                    'tag' => 'ru',
                    'params' => ['name'],
                    'number' => null,
                    'text' => 'О проекте [[:name]]',
                ],
            ],
            PageTranslations::NOUNS => [
                [
                    'key' => 'session',
                    'tag' => 'ru',
                    'title' => 'Сессии',
                    'forms' => ['one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий'],
                ],
            ],
        ];

        $socket = PageTranslationSocket::createSocketless();
        $socket->connectTab(self::TAB_GUEST);
        $previousBrowser = Hilos::$browser;
        $worker = new TabLanguagePageWorker($this->host);
        try {
            TabLanguageHandshakeTestHilos::initBrowser(new class extends BrowserContext {});
            Hilos::$browser->bindPageResender($worker);
            WireContract::read('page/hilos_about.json')->prove([
                'translated' => function (WireContractCase $case) use ($socket, $worker, $expectedTranslations, $initial): void {
                    $request = $socket->subscribe(HilosPageConstants::HILOS_ABOUT);
                    $worker->open($request);
                    $subscription = Hilos::$sr->pageSubscription(self::TAB_GUEST);
                    self::assertNotNull($subscription);
                    self::assertSame($request->data->deliveryId, $subscription->openingToken());
                    self::assertNull($subscription->translationRevision);
                    $writes = $this->languageWrites($initial);
                    self::assertCount(1, $writes);
                    $worker->record($writes[0]);
                    self::assertSame([], Hilos::$browser->flushToSignalRouter());

                    $answer = $this->takePageAnswer(1, $expectedTranslations);
                    self::assertSame(1, $subscription->translationRevision);
                    $completion = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalConstants::DELIVERY_COMPLETE);
                    self::assertInstanceOf(WebSocketSignalData::class, $completion->data);
                    self::assertSame(self::TAB_GUEST, $completion->data->targetAcceptKey);
                    self::assertInstanceOf(DeliveryCompleteSignalData::class, $completion->data->data);
                    self::assertSame($request->data->deliveryId, $completion->data->data->deliveryId);
                    self::assertNull(Hilos::$sr->getNextQueuedSignal());
                    $case->assertSent($socket->deliver($answer, HilosPageConstants::HILOS_ABOUT));
                },
                'cleared' => function (WireContractCase $case) use ($socket, $worker): void {
                    $subscription = Hilos::$sr->pageSubscription(self::TAB_GUEST);
                    self::assertSame(HilosPageConstants::HILOS_ABOUT, $subscription?->page);
                    $write = $this->acceptPageLanguage(null, null, 2);
                    self::assertNull(TabTranslations::forConnection(self::TAB_GUEST));
                    $worker->record($write);
                    self::assertSame([], Hilos::$browser->flushToSignalRouter());
                    self::assertSame(1, $subscription->translationRevision);

                    $answer = $this->takePageAnswer(2, null);
                    self::assertSame($subscription, Hilos::$sr->pageSubscription(self::TAB_GUEST));
                    self::assertSame(2, $subscription->translationRevision);
                    $case->assertSent($socket->deliver($answer, HilosPageConstants::HILOS_ABOUT));

                    $worker->record($write);
                    self::assertSame([], Hilos::$browser->flushToSignalRouter());
                    self::assertNull(Hilos::$sr->getNextQueuedSignal());
                },
            ]);
        } finally {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::page(self::TAB_GUEST));
            Hilos::$browser = $previousBrowser;
        }

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'ru');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [self::TAB_PERSON => [$russian->id, $russianLocale->id]]);
        $proof = str_repeat('a', 64);
        $barePage = new TabLanguageHandshakeTestBareStringsPage($this->host);
        $barePage->pageSubscriptionProof = $proof;
        $restoredWithProof = $this->subscribePage($barePage, self::TAB_PERSON, viewer: false);
        self::assertInstanceOf(WebSocketSignalData::class, $restoredWithProof->data);
        self::assertSame(self::TAB_PERSON, $restoredWithProof->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $restoredWithProof->data->data);
        $proofAnswer = $restoredWithProof->data->data;
        self::assertSame($barePage::PAGE, $proofAnswer->pageKey);
        self::assertSame($proof, $proofAnswer->pageSubscriptionProof);
        self::assertSame([
            PageResponseSignalData::page => $barePage::PAGE,
            PageResponseSignalData::payload => [
                PagePayload::data => [
                    PageTranslations::WIRE_KEY => [
                        PageTranslations::STRINGS => [
                            [
                                'key' => 'bare_notice',
                                'tag' => 'ru',
                                'params' => [],
                                'number' => null,
                                'text' => 'Отдельное уведомление',
                            ],
                        ],
                        PageTranslations::NOUNS => [],
                    ],
                ],
            ],
            PageSubscriptionProof::pageSubscriptionProof => $proof,
            PageResponseSignalData::translationRevision => 1,
        ], $proofAnswer->toArray());
    }

    public function testFirstAnswerRebuildsIfTheDecisionChangesDuringProjection(): void
    {
        $this->seedLanguage('es', 'Español', false);
        $this->seedLanguage('ru', 'Русский', false);
        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'ru');
        $this->carryFrames();
        $socket = PageTranslationSocket::createSocketless();
        $socket->connectTab(self::TAB_GUEST);
        $worker = new TabLanguagePageWorker($this->host);
        $previousBrowser = Hilos::$browser;
        $browser = $this->getMockBuilder(BrowserContext::class)->onlyMethods(['isAdminViewModeViewer'])->getMock();
        $builds = 0;
        $browser->method('isAdminViewModeViewer')->willReturnCallback(static function () use (&$builds): bool {
            if (++$builds === 1) {
                $tabs = Hilos::$rt->tabLanguageConnections;
                $inputs = TabLadderInputs::fromRow($tabs[self::TAB_GUEST]);
                self::assertSame(2, $tabs->actions->setTabLanguage(self::TAB_GUEST, $inputs, null, null));
            }

            return false;
        });
        try {
            TabLanguageHandshakeTestHilos::initBrowser($browser);
            $browser->bindPageResender($worker);
            $request = $socket->subscribe(HilosPageConstants::HILOS_ABOUT);
            $worker->open($request);
            $queued = Hilos::$sr->getNextQueuedSignal();
            self::assertInstanceOf(SignalDTO::class, $queued);
            $change = SignalDTO::fromArray($queued->toArray());
            self::assertSame(SignalConstants::RT_SYNC_UPDATED, $change->signalType->getType());
            self::assertInstanceOf(RtSyncUpdatedSignalData::class, $change->data);
            self::assertSame(2, $change->data->row[StateSessionConnection::translationRevision]);
            $answer = $this->takePageAnswer(2, null);
            PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalConstants::DELIVERY_COMPLETE);
            self::assertSame(2, $builds);
            $frame = json_decode($socket->deliver($answer, HilosPageConstants::HILOS_ABOUT), flags: JSON_THROW_ON_ERROR);
            self::assertSame(1, $frame->data->translationOpening);
            self::assertSame(2, $frame->data->translationRevision);
            $worker->record($change->data);
            self::assertSame([], $browser->flushToSignalRouter());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::page(self::TAB_GUEST));
            Hilos::$browser = $previousBrowser;
        }
    }

    public function testOnlyTheFinalDecisionRefreshesTheCurrentOpeningAndOnlyItsExitConfirmsIt(): void
    {
        [$spanish, $formats] = $this->seedLanguage('es', 'Español', false);
        [$russian, $locale] = $this->seedLanguage('ru', 'Русский', false);
        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'ru');
        $this->carryFrames();
        $page = HilosPageConstants::HILOS_ABOUT;
        $socket = PageTranslationSocket::createSocketless();
        $socket->connectTab(self::TAB_GUEST);
        $worker = new TabLanguagePageWorker($this->host);
        $previousBrowser = Hilos::$browser;
        try {
            TabLanguageHandshakeTestHilos::initBrowser(new class extends BrowserContext {});
            Hilos::$browser->bindPageResender($worker);
            $request = $socket->subscribe($page);
            $worker->open($request);
            $first = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::PAGE_RESPONSE);
            PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalConstants::DELIVERY_COMPLETE);
            $firstFrame = json_decode($socket->deliver($first, $page), flags: JSON_THROW_ON_ERROR);
            self::assertSame(1, $firstFrame->data->translationOpening);
            self::assertSame(1, $firstFrame->data->translationRevision);

            $socket->acceptJson(json_encode([
                'type' => SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION, 'page' => $page, 'params' => ['tab' => 'history'],
            ], JSON_THROW_ON_ERROR));
            $update = PageTranslationSocket::take(SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION, $page);
            self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $update->data);
            $worker->dispatch($update);
            PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalConstants::DELIVERY_COMPLETE);
            $socket->completeDelivery($page, $update->data->deliveryId);
            $subscription = Hilos::$sr->pageSubscription(self::TAB_GUEST);
            self::assertSame(['tab' => 'history'], $subscription->params);
            self::assertSame($request->data->deliveryId, $subscription->openingToken());
            self::assertSame(1, $subscription->translationRevision);
            $window = new TableViewportSubscription(tableKey: 'history', filter: ['name' => 'Ada'], limit: 10, pageIndex: 2);
            Hilos::$sr->setTableViewport(self::TAB_GUEST, $window);

            $formatOnly = $this->acceptPageLanguage($russian->id, $formats->id, 1);
            self::assertSame([StateSessionConnection::localeId => $formats->id], $formatOnly->row);
            $worker->record($formatOnly);
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            $away = $this->acceptPageLanguage($spanish->id, $formats->id, 2);
            $back = $this->acceptPageLanguage($russian->id, $locale->id, 3);
            $worker->record(new RtSyncUpdatedSignalData($away->collectionKey, self::TAB_PERSON, $away->row));
            $worker->record(new RtSyncUpdatedSignalData('other', self::TAB_GUEST, $back->row));
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            $worker->record($away);
            $worker->record($back);
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            $held = Hilos::$sr->takeNextQueuedSignal();
            self::assertNotNull($held);
            self::assertTrue(Hilos::$sr->isSignalApplicable($held));
            self::assertSame(3, $held->data->data->translationRevision);
            self::assertSame(1, $subscription->translationRevision);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            Hilos::$sr->rejectPageAnswerExit($held);
            self::assertFalse(Hilos::$sr->isSignalApplicable($held));
            self::assertSame(1, $subscription->translationRevision);

            $worker->record($back);
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            $retry = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::PAGE_RESPONSE);
            $delivered = json_decode($socket->deliver($retry, $page), flags: JSON_THROW_ON_ERROR);
            self::assertSame(3, $delivered->data->translationRevision);
            self::assertSame(1, $delivered->data->translationOpening);
            self::assertEquals($firstFrame->data->payload, $delivered->data->payload);
            self::assertSame(3, $subscription->translationRevision);
            self::assertSame($window, Hilos::$sr->getTableViewport(self::TAB_GUEST, 'history'));

            Hilos::$browser->publishPageData($page, self::TAB_GUEST, static fn () => new PagePayload(data: ['note' => 'changed']), []);
            $delta = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::PAGE_RESPONSE);
            self::assertSame(['page' => $page, 'payload' => ['data' => ['note' => 'changed']]], $delta->data->data->toArray());
            self::assertSame(3, $subscription->translationRevision);

            $worker->record($this->acceptPageLanguage(null, null, 4));
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            $superseded = Hilos::$sr->takeNextQueuedSignal();
            self::assertTrue(Hilos::$sr->isSignalApplicable($superseded));
            $worker->record($this->acceptPageLanguage($russian->id, $locale->id, 5));
            Hilos::$sr->decidePageAnswerExit($superseded);
            self::assertFalse(Hilos::$sr->isSignalApplicable($superseded));
            self::assertSame(3, $subscription->translationRevision);
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            $latest = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::PAGE_RESPONSE);
            self::assertSame(5, $latest->data->data->translationRevision);
            self::assertSame(5, $subscription->translationRevision);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());

            $worker->record($this->acceptPageLanguage(null, null, 6));
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            $priorMembership = Hilos::$sr->takeNextQueuedSignal();
            self::assertTrue(Hilos::$sr->isSignalApplicable($priorMembership));
            ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()), static function (): void {
                Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->actions->bindUser(null, resetMemberships: true);
            });
            Hilos::$sr->decidePageAnswerExit($priorMembership);
            self::assertFalse(Hilos::$sr->isSignalApplicable($priorMembership));
            self::assertSame(5, $subscription->translationRevision);
            $this->carryFrames();
            $worker->record($back);
            self::assertSame([], Hilos::$browser->flushToSignalRouter());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::page(self::TAB_GUEST));
            Hilos::$browser = $previousBrowser;
        }
    }

    public function testTranslationsUseTheEnglishVariantOfEachTab(): void
    {
        [$spanish] = $this->seedLanguage('es', 'Español', false);
        [$english] = $this->seedLanguage('en', 'English', false);
        $british = $this->seedCountry('gb', $english);
        $american = $this->seedCountry('us', $english);
        $unitedKingdom = $british->country;
        $unitedStates = $american->country;
        self::assertNotNull($unitedKingdom);
        self::assertNotNull($unitedStates);
        ExecutionContext::run(
            new ExecutionFrame(agentId: self::REFERENCE_OWNER),
            static function () use ($spanish, $english, $british, $american, $unitedKingdom, $unitedStates): void {
                Hilos::$db->countryNames->actions->createCatalogBase($unitedKingdom, $english, 'United Kingdom');
                Hilos::$db->countryNames->actions->createCatalogBase($unitedStates, $english, 'United States');
                Hilos::$db->countryNames->actions->createCatalogBase($unitedStates, $spanish, 'Estados Unidos');
                Hilos::$db->countryNames->actions->createManual($unitedStates, $english, $british, '');
                Hilos::$db->countryNames->actions->createManual($unitedStates, $english, $american, 'USA');
            },
        );

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'en-GB');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [self::TAB_PERSON => [$english->id, $british->id]]);
        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON, 'en-US');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [
            self::TAB_PERSON_SECOND => [$english->id, $american->id],
            self::TAB_PERSON => [$english->id, $british->id],
        ]);

        $before = [
            self::TAB_PERSON => self::connectionLanguagePair(self::TAB_PERSON),
            self::TAB_PERSON_SECOND => self::connectionLanguagePair(self::TAB_PERSON_SECOND),
        ];
        $readings = [
            [self::TAB_PERSON, 'en-GB', $british->id, 'Hello from Britain', null],
            [self::TAB_PERSON_SECOND, 'en-US', $american->id, 'Hello from America', 'USA'],
            [self::TAB_PERSON, 'en-GB', $british->id, 'Hello from Britain', null],
        ];
        foreach ($readings as [$acceptKey, $variant, $variantLocaleId, $greetingText, $countryName]) {
            self::assertNull(Hilos::$rt->tabLanguageConnections[$acceptKey]->connectionCountry);
            $translations = TabTranslations::forConnection($acceptKey);
            self::assertNotNull($translations);
            self::assertSame($english->id, $translations->languageId, $acceptKey);
            self::assertSame($variantLocaleId, $translations->variantLocaleId, $acceptKey);
            self::assertSame([[$variant, 'en'], ['es']], $translations->tags->byLanguage(), $acceptKey);

            $greeting = $translations->reader->groupString('layout', 'regional_greeting');
            self::assertSame([$variant, $greetingText], [$greeting->tag, $greeting->text], $acceptKey);

            self::assertSame($countryName, Hilos::$db->countries->nameForReader($unitedStates->id, $translations), $acceptKey);
            $expectedNames = [$unitedKingdom->id => 'United Kingdom'];
            if ($countryName !== null) {
                $expectedNames[$unitedStates->id] = $countryName;
            }
            $names = Hilos::$db->countries->namesForReader($translations);
            ksort($expectedNames);
            ksort($names);
            self::assertSame($expectedNames, $names, $acceptKey);
        }

        foreach ($before as $acceptKey => $pair) {
            self::assertSame($pair, self::connectionLanguagePair($acceptKey));
        }
        self::assertSame([], $this->carryFrames(), 'Reading country names and translations queues no frames');
    }

    public function testTheRevisionFollowsTheVariantAndLanguageEvenOnAReturnToTheFirstPair(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$english] = $this->seedLanguage('en', 'English', false);
        $british = $this->seedCountry('gb', $english);
        $american = $this->seedCountry('us', $english);
        foreach ([
            ['en-GB', $british->id, 1],
            ['en-GB,en', $british->id, 1],
            ['en-US', $american->id, 2],
            ['en-GB', $british->id, 3],
            ['en', null, 4],
            ['es', null, 5],
            ['en', null, 6],
        ] as [$request, $variantId, $revision]) {
            $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, $request);
            $frames = $this->carryFrames();
            $reply = $this->handshakeFrameFor($frames, self::TAB_GUEST);
            self::assertSame($revision, $reply->data->translationRevision, $request);
            $row = Hilos::$rt->tabLanguageConnections[self::TAB_GUEST];
            self::assertSame($revision, $row->translationRevision);
            self::assertSame($variantId, $row->translationVariantId);
            self::assertSame($request, $row->browserLanguages);
            $translations = TabTranslations::forConnection(self::TAB_GUEST);
            self::assertNotNull($translations);
            self::assertSame($variantId, $translations->variantLocaleId);
            self::assertCount(1, $this->languageWrites($frames));
        }
    }

    public function testGuestTranslationsKeepHebrewWithEnglishFormats(): void
    {
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        [$english, $englishLocale] = $this->seedLanguage('en', 'English', false);
        $british = $this->seedCountry('gb', $english);
        $hebrew = ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), static function (): Language {
            $language = Hilos::$db->languages->actions->create('he', 'עברית', true);
            $language->actions->switchOn();

            return $language;
        });

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'he');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [self::TAB_GUEST => [$hebrew->id, $englishLocale->id]]);
        $countryless = TabTranslations::forConnection(self::TAB_GUEST);
        self::assertNotNull($countryless);
        self::assertSame($hebrew->id, $countryless->languageId);
        self::assertNull($countryless->variantLocaleId);
        self::assertSame([['he'], ['en']], $countryless->tags->byLanguage());
        $logout = $countryless->reader->groupString('layout', 'menu_logout');
        self::assertSame(['he', 'התנתקות'], [$logout->tag, $logout->text]);

        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => Hilos::$rt->tabLanguageConnections->actions->setTabLanguage(
                self::TAB_GUEST,
                TabLadderInputs::fromRow(Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]),
                $hebrew->id,
                $british->id,
            ),
        );
        self::assertSame([$hebrew->id, $british->id], self::connectionLanguagePair(self::TAB_GUEST));
        self::assertSame(1, Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->translationRevision);
        self::assertNull(Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->translationVariantId);
        $regional = TabTranslations::forConnection(self::TAB_GUEST);
        self::assertNotNull($regional);
        self::assertSame($hebrew->id, $regional->languageId);
        self::assertNull($regional->variantLocaleId);
        self::assertSame([['he'], ['en']], $regional->tags->byLanguage());
        $logout = $regional->reader->groupString('layout', 'menu_logout');
        self::assertSame(['he', 'התנתקות'], [$logout->tag, $logout->text]);

        $frames = $this->restate(self::TOKEN_GUEST, [self::TAB_GUEST]);
        $this->assertHandshakeLanguagePairs($frames, [self::TAB_GUEST => [$hebrew->id, $englishLocale->id]]);
        self::assertSame(1, $this->handshakeFrameFor($frames, self::TAB_GUEST)->data->translationRevision);
    }

    /** A decided language still supplies texts when the guest has no stored formats. */
    public function testGuestWithoutALocaleReadsBaseAndDefaultTranslations(): void
    {
        $hebrew = ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), static function (): Language {
            Hilos::$db->languages->actions->create('es', 'Español', false)->actions->switchOn();
            $language = Hilos::$db->languages->actions->create('he', 'עברית', true);
            $language->actions->switchOn();

            return $language;
        });

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'he');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [self::TAB_GUEST => [$hebrew->id, null]]);

        $translations = TabTranslations::forConnection(self::TAB_GUEST);
        self::assertNotNull($translations);
        self::assertSame($hebrew->id, $translations->languageId);
        self::assertNull($translations->variantLocaleId);
        $logout = $translations->reader->groupString('layout', 'menu_logout');
        self::assertSame(['he', 'התנתקות'], [$logout->tag, $logout->text]);
        $spanish = $translations->reader->groupString('layout', 'spanish_only');
        self::assertSame(['es', 'Solo en español'], [$spanish->tag, $spanish->text]);
        $untranslated = $translations->reader->groupString('layout', 'regional_greeting');
        self::assertNull($untranslated->tag);
        self::assertNull($untranslated->text);
        self::assertSame('regional_greeting', $untranslated->render());
    }

    /** A fresh read follows the language each connection was just told. */
    public function testTranslationsFollowAChangedDecisionAndAReconnectedTab(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$russian, $russianLocale] = $this->seedLanguage('ru', 'Русский', false);
        [$english, $englishLocale] = $this->seedLanguage('en', 'English', false);
        [$hebrew, $hebrewLocale] = $this->seedLanguage('he', 'עברית', true);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'ru');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [self::TAB_PERSON => [$russian->id, $russianLocale->id]]);
        self::assertLogoutTranslation(self::TAB_PERSON, 'ru', 'Выйти');

        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON, 'en');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [
            self::TAB_PERSON_SECOND => [$english->id, $englishLocale->id],
            self::TAB_PERSON => [$russian->id, $russianLocale->id],
        ]);
        self::assertLogoutTranslation(self::TAB_PERSON_SECOND, 'en', 'Sign out');
        self::assertLogoutTranslation(self::TAB_PERSON, 'ru', 'Выйти');

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'he');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [
            self::TAB_PERSON => [$hebrew->id, $hebrewLocale->id],
            self::TAB_PERSON_SECOND => [$english->id, $englishLocale->id],
        ]);
        self::assertLogoutTranslation(self::TAB_PERSON, 'he', 'התנתקות');
        self::assertLogoutTranslation(self::TAB_PERSON_SECOND, 'en', 'Sign out');

        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->actions->unregister(),
        );
        self::assertFalse(isset(Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]));
        self::assertNull(TabTranslations::forConnection(self::TAB_PERSON));

        $this->handshake(self::TAB_PERSON_RECONNECTED, self::TOKEN_PERSON, 'ru');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [
            self::TAB_PERSON_RECONNECTED => [$russian->id, $russianLocale->id],
            self::TAB_PERSON_SECOND => [$english->id, $englishLocale->id],
        ]);
        self::assertLogoutTranslation(self::TAB_PERSON_RECONNECTED, 'ru', 'Выйти');
        self::assertLogoutTranslation(self::TAB_PERSON_SECOND, 'en', 'Sign out');
        self::assertNull(TabTranslations::forConnection(self::TAB_PERSON));
    }

    /** The reader uses the base tag with a missing locale and requires both language rows. */
    public function testTranslationsRequireBothLanguageRowsButTolerateAMissingLocaleRow(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$english] = $this->seedLanguage('en', 'English', false);
        $british = $this->seedCountry('gb', $english);

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'en-GB');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [self::TAB_GUEST => [$english->id, $british->id]]);

        $inputs = TabLadderInputs::fromRow(Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]);
        $storePair = function (int $languageId, int $localeId) use ($inputs): void {
            ExecutionContext::run(
                new ExecutionFrame(agentId: $this->host->getId()),
                static fn () => Hilos::$rt->tabLanguageConnections->actions->setTabLanguage(
                    self::TAB_GUEST, $inputs, $languageId, $localeId,
                ),
            );
            self::assertSame([$languageId, $localeId], self::connectionLanguagePair(self::TAB_GUEST));
        };

        $missingLocaleId = $british->id + 1;
        self::assertFalse(isset(Hilos::$db->locales[$missingLocaleId]));
        $storePair($english->id, $missingLocaleId);
        $translations = TabTranslations::forConnection(self::TAB_GUEST);
        self::assertNotNull($translations);
        self::assertSame($english->id, $translations->languageId);
        self::assertNull($translations->variantLocaleId);
        $greeting = $translations->reader->groupString('layout', 'regional_greeting');
        self::assertSame(['en', 'Hello'], [$greeting->tag, $greeting->text]);

        $missingLanguageId = $english->id + 1;
        self::assertFalse(isset(Hilos::$db->languages[$missingLanguageId]));
        $storePair($missingLanguageId, $british->id);
        self::assertNull(TabTranslations::forConnection(self::TAB_GUEST));

        $storePair($english->id, $british->id);
        $restored = TabTranslations::forConnection(self::TAB_GUEST);
        self::assertNotNull($restored);
        self::assertSame($english->id, $restored->languageId);
        self::assertSame($british->id, $restored->variantLocaleId);
        $greeting = $restored->reader->groupString('layout', 'regional_greeting');
        self::assertSame(['en-GB', 'Hello from Britain'], [$greeting->tag, $greeting->text]);

        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=de');
        self::assertFalse(isset(Hilos::$db->languages['de']));
        self::assertNull(TabTranslations::forConnection(self::TAB_GUEST));
        self::assertSame([$english->id, $british->id], self::connectionLanguagePair(self::TAB_GUEST));
    }

    /**
     * The tab that connected from an address the file places in Japan, whose browser asks for nothing
     * available, is told the language and the region of Japan's default locale, and its row keeps the
     * country beside them, in the one write that settles all of them.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testATabIsToldTheLanguageOfItsCountryAndTheRowKeepsTheCountry(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$japanese] = $this->seedLanguage('ja', '日本語', false);
        $japan = $this->seedCountry('jp', $japanese);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'fr-FR,fr;q=0.9', self::ADDRESS_JP);
        $frames = $this->carryFrames();

        $handshakes = $this->handshakeFrames($frames);
        self::assertCount(1, $handshakes);
        $tabLanguage = self::tabLanguageOf($handshakes[0]);
        self::assertSame($japanese->id, $tabLanguage[TabLanguage::languageId]);
        self::assertSame($japan->id, $tabLanguage[TabLanguage::localeId]);
        self::assertSame('ja-JP', $tabLanguage[TabLanguage::localeCode]);
        $row = Hilos::$rt->tabLanguageConnections[self::TAB_PERSON];
        self::assertSame('JP', $row->connectionCountry);
        self::assertSame($japanese->id, $row->languageId);
        self::assertSame($japan->id, $row->localeId);
        $writes = $this->languageWrites($frames);
        self::assertCount(1, $writes);
        self::assertSame('JP', $writes[0]->row[StateSessionConnection::connectionCountry]);
        self::assertSame('fr-FR,fr', $writes[0]->row[StateSessionConnection::browserLanguages]);
    }

    /**
     * The row keeps the code the file answered even when the reference has no such country: the
     * ladders skip both of its rungs and the tab is told the default language.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testACountryOutsideTheReferenceIsKeptAndTheTabIsToldTheDefaultLanguage(): void
    {
        [$spanish, $spanishLocale] = $this->seedLanguage('es', 'Español', false);

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, null, self::ADDRESS_GB);
        $handshakes = $this->handshakeFrames($this->carryFrames());

        self::assertCount(1, $handshakes);
        self::assertSame($spanish->id, self::tabLanguageOf($handshakes[0])[TabLanguage::languageId]);
        $row = Hilos::$rt->tabLanguageConnections[self::TAB_GUEST];
        self::assertSame('GB', $row->connectionCountry);
        self::assertSame($spanishLocale->id, $row->localeId);
    }

    /**
     * The handshake of a second tab, which connected without an address, reaches every tab of the
     * session, and a restatement names them all without a country: each tab keeps the country of its
     * own connection and the language decided from it, and only the tab that connected is written.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testEachTabOfASessionKeepsItsOwnCountryOnFramesThatReachThemAll(): void
    {
        [$spanish] = $this->seedLanguage('es', 'Español', false);
        [$japanese] = $this->seedLanguage('ja', '日本語', false);
        $this->seedCountry('jp', $japanese);
        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, null, self::ADDRESS_JP);
        $this->carryFrames();
        $expected = [
            self::TAB_PERSON => [$japanese->id, 'JP'],
            self::TAB_PERSON_SECOND => [$spanish->id, null],
        ];

        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON);
        $second = $this->carryFrames();

        $this->assertTabsKeepTheirCountry($second, $expected);
        $writes = $this->languageWrites($second);
        self::assertCount(1, $writes, 'Only the tab that connected is written');
        self::assertSame(self::TAB_PERSON_SECOND, $writes[0]->stateId);
        self::assertArrayNotHasKey(StateSessionConnection::connectionCountry, $writes[0]->row, 'A new row starts without a country');

        $restated = $this->restate(self::TOKEN_PERSON, [self::TAB_PERSON, self::TAB_PERSON_SECOND]);

        $this->assertTabsKeepTheirCountry($restated, $expected);
        self::assertSame([], $this->languageWrites($restated));
    }

    /**
     * The handshake of a second tab, which connected from another country, reaches every tab of the
     * session carrying that country: the first tab keeps the country of its own connection and the
     * language decided from it, and only the tab that connected is written.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testATabConnectingFromAnotherCountryLeavesTheFirstTabItsOwn(): void
    {
        [$spanish] = $this->seedLanguage('es', 'Español', false);
        [$japanese] = $this->seedLanguage('ja', '日本語', false);
        $this->seedCountry('jp', $japanese);
        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, null, self::ADDRESS_JP);
        $this->carryFrames();
        $expected = [
            self::TAB_PERSON => [$japanese->id, 'JP'],
            self::TAB_PERSON_SECOND => [$spanish->id, 'GB'],
        ];

        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON, null, self::ADDRESS_GB);
        $second = $this->carryFrames();

        $this->assertTabsKeepTheirCountry($second, $expected);
        $writes = $this->languageWrites($second);
        self::assertCount(1, $writes, 'Only the tab that connected is written');
        self::assertSame(self::TAB_PERSON_SECOND, $writes[0]->stateId);
        self::assertSame('GB', $writes[0]->row[StateSessionConnection::connectionCountry]);

        $restated = $this->restate(self::TOKEN_PERSON, [self::TAB_PERSON, self::TAB_PERSON_SECOND]);

        $this->assertTabsKeepTheirCountry($restated, $expected);
        self::assertSame([], $this->languageWrites($restated));
    }

    /**
     * A substituted country is what a handshake keeps when the IP-to-country catalog and the
     * address are both absent, and a value that is not two uppercase letters is refused.
     *
     * @throws HilosException When a handshake or a delivery hop fails
     */
    public function testASubstitutedConnectionCountryIsWhatAHandshakeWithoutACatalogKeeps(): void
    {
        unlink($this->ipCountryDirectory . '/' . IpCountryFile::FILE_NAME);
        Hilos::$fs = new TabLanguageHandshakeWithoutCatalogFsContext();
        Hilos::$fs->configure();

        $set = $this->connectionCountryCommand([I18nTestCommandConstants::FIELD_COUNTRY => 'AT']);
        self::assertTrue($set->isOk());
        self::assertSame([
            I18nTestCommandConstants::FIELD_COUNTRY => 'AT',
            I18nTestCommandConstants::FIELD_PREVIOUS => null,
        ], $set->payload);

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST);
        $this->carryFrames();
        self::assertSame('AT', Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->connectionCountry);

        $cleared = $this->connectionCountryCommand([I18nTestCommandConstants::FIELD_COUNTRY => null]);
        self::assertTrue($cleared->isOk());
        self::assertNull($cleared->payload[I18nTestCommandConstants::FIELD_COUNTRY]);
        self::assertSame('AT', $cleared->payload[I18nTestCommandConstants::FIELD_PREVIOUS]);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON);
        $this->carryFrames();
        self::assertNull(Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->connectionCountry);

        foreach ([
            [I18nTestCommandConstants::FIELD_COUNTRY => 'at'],
            [I18nTestCommandConstants::FIELD_COUNTRY => 'AT', 'other' => 1],
        ] as $payload) {
            $refused = $this->connectionCountryCommand($payload);
            self::assertFalse($refused->isOk());
            self::assertSame(
                'Connection country must be two uppercase letters or null',
                $refused->payload[CommandConstants::FIELD_MESSAGE],
            );
        }
    }

    /**
     * The tab whose page is on the address declared for German is told German although its browser asks
     * for Russian, and its row keeps the language of the address beside the result, in the one write.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testATabOnALanguageAddressIsToldThatLanguageAndTheRowKeepsIt(): void
    {
        $this->seedLanguage('es', 'Español', false);
        $this->seedLanguage('ru', 'Русский', false);
        [$german, $germanLocale] = $this->seedLanguage('de', 'Deutsch', false);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'ru-UA,ru;q=0.9', origin: self::ORIGIN_DE);
        $frames = $this->carryFrames();

        $handshakes = $this->handshakeFrames($frames);
        self::assertCount(1, $handshakes);
        $tabLanguage = self::tabLanguageOf($handshakes[0]);
        self::assertSame($german->id, $tabLanguage[TabLanguage::languageId]);
        self::assertSame($germanLocale->id, $tabLanguage[TabLanguage::localeId]);
        self::assertSame(self::LANGUAGE_ADDRESSES, self::languageAddressesOf($handshakes[0]));
        $row = Hilos::$rt->tabLanguageConnections[self::TAB_PERSON];
        self::assertSame('de', $row->addressLanguage);
        self::assertSame('ru-UA,ru', $row->browserLanguages);
        self::assertSame($german->id, $row->languageId);
        $writes = $this->languageWrites($frames);
        self::assertCount(1, $writes);
        self::assertSame('de', $writes[0]->row[StateSessionConnection::addressLanguage]);
    }

    /**
     * The row keeps the language declared for the address, not the outcome: German is not in the
     * reference, so the address rung is skipped and the ladder goes on to the browser.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testAnAddressLanguageOutsideTheReferenceIsKeptAndTheLadderGoesOn(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$russian] = $this->seedLanguage('ru', 'Русский', false);

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'ru', origin: self::ORIGIN_DE);
        $frames = $this->carryFrames();

        $handshakes = $this->handshakeFrames($frames);
        self::assertCount(1, $handshakes);
        self::assertSame($russian->id, self::tabLanguageOf($handshakes[0])[TabLanguage::languageId]);
        self::assertNull(self::languageAddressesOf($handshakes[0]), 'The language of the address did not set the tab\'s');
        self::assertSame('de', Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->addressLanguage);
        self::assertSame($russian->id, Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->languageId);
    }

    /**
     * The address of the page is the Origin, not the Host: a socket on the German host opened by a page
     * on the main address is not on a language address, and its ladder runs from the browser.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testTheHostOfTheSocketIsNotALanguageAddress(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$russian] = $this->seedLanguage('ru', 'Русский', false);
        $this->seedLanguage('de', 'Deutsch', false);

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'ru', origin: self::ORIGIN_MAIN, host: self::HOST_DE);
        $frames = $this->carryFrames();

        $handshakes = $this->handshakeFrames($frames);
        self::assertCount(1, $handshakes);
        self::assertSame($russian->id, self::tabLanguageOf($handshakes[0])[TabLanguage::languageId]);
        self::assertNull(self::languageAddressesOf($handshakes[0]), 'A page on the main address is handed no addresses');
        self::assertNull(Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->addressLanguage);
        self::assertSame($russian->id, Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->languageId);
    }

    /**
     * The handshake of a second tab, whose page is on the main address, reaches every tab of the
     * session carrying that Origin, and a restatement names them all without one: the first tab keeps
     * the language of its own address and the language addresses with it, and the second runs its own
     * ladder and is handed none; only the tab that connected is written, and the restatement writes nothing.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testEachTabOfASessionKeepsItsOwnAddressLanguageOnFramesThatReachThemAll(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$russian] = $this->seedLanguage('ru', 'Русский', false);
        [$german] = $this->seedLanguage('de', 'Deutsch', false);
        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'ru', origin: self::ORIGIN_DE);
        $this->carryFrames();
        $expected = [
            self::TAB_PERSON => [$german->id, 'de', self::LANGUAGE_ADDRESSES],
            self::TAB_PERSON_SECOND => [$russian->id, null, null],
        ];

        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON, 'ru', origin: self::ORIGIN_MAIN);
        $second = $this->carryFrames();

        $this->assertTabsKeepTheirAddressLanguage($second, $expected);
        $writes = $this->languageWrites($second);
        self::assertCount(1, $writes, 'Only the tab that connected is written');
        self::assertSame(self::TAB_PERSON_SECOND, $writes[0]->stateId);
        self::assertArrayNotHasKey(StateSessionConnection::addressLanguage, $writes[0]->row, 'A new row starts on the main address');

        $restated = $this->restate(self::TOKEN_PERSON, [self::TAB_PERSON, self::TAB_PERSON_SECOND]);

        $this->assertTabsKeepTheirAddressLanguage($restated, $expected);
        self::assertSame([], $this->languageWrites($restated));
    }

    /** @throws HilosException When a handshake or a delivery hop fails */
    public function testATabBeforeTheDefaultLanguageHasARowIsToldNull(): void
    {
        $this->seedLanguage('en', 'English', false);
        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST);
        $frames = $this->carryFrames();

        $this->assertToldNull($frames, [self::TAB_GUEST], revision: 1);
        $writes = $this->languageWrites($frames);
        self::assertCount(1, $writes);
        self::assertEquals([
            StateSessionConnection::translationGeneration => 0,
            StateSessionConnection::translationRevision => 1,
        ], $writes[0]->rowValues()->toNative());
        self::assertNull(TabTranslations::forConnection(self::TAB_GUEST));
        self::assertSame([], $this->carryFrames(), 'Reading translations queues no writes');

        [$spanish, $spanishLocale] = $this->seedLanguage('es', 'Español', false);
        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST);
        $frames = $this->carryFrames();
        $this->assertHandshakeLanguagePairs($frames, [self::TAB_GUEST => [$spanish->id, $spanishLocale->id]]);
        self::assertSame(2, $this->handshakeFrameFor($frames, self::TAB_GUEST)->data->translationRevision);
        $translations = TabTranslations::forConnection(self::TAB_GUEST);
        self::assertNotNull($translations);
        $text = $translations->reader->groupString('layout', 'spanish_only');
        self::assertSame(['es', 'Solo en español'], [$text->tag, $text->text]);

        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=de');
        $this->assertToldNull($this->restate(self::TOKEN_GUEST, [self::TAB_GUEST]), [self::TAB_GUEST], revision: 3);
        $repeat = $this->restate(self::TOKEN_GUEST, [self::TAB_GUEST]);
        $this->assertToldNull($repeat, [self::TAB_GUEST], revision: 3);
        self::assertSame([], $this->languageWrites($repeat));
    }

    /** @throws HilosException When the reference, a handshake or a delivery hop fails */
    public function testALadderFailureIsLoggedAndTheResponseStillGoesOut(): void
    {
        [$language, $locale] = $this->seedLanguage('es', 'Español', false);
        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST);
        $this->carryFrames();
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=ez');

        [$frames, $journal] = $this->journalOf(function (): array {
            $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST);

            return $this->carryFrames();
        });

        $this->assertToldNull($frames, [self::TAB_GUEST], [self::TAB_GUEST => [$language->id, $locale->id]]);
        self::assertSame([], $this->languageWrites($frames));
        self::assertSame(1, Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->translationRevision);
        self::assertStringContainsString(self::LOG_LINE, $journal);
        self::assertStringContainsString(EnvConstants::HILOS_DEFAULT_LANGUAGE->name, $journal);
    }

    public function testARefusedVariantReadKeepsThePreviousDecisionAndDoesNotNumberTheAnswer(): void
    {
        [$spanish, $locale] = $this->seedLanguage('es', 'Español', false);
        [$english] = $this->seedLanguage('en', 'English', false);
        $this->seedCountry('gb', $english);
        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'es');
        $this->carryFrames();

        Hilos::$rt->tabLanguageConnections->actions->awaitLocaleSnapshot = true;
        [$frames, $journal] = $this->journalOf(function (): array {
            $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'en-GB');

            return $this->carryFrames();
        });

        $this->assertToldNull($frames, [self::TAB_GUEST], [self::TAB_GUEST => [$spanish->id, $locale->id]]);
        self::assertSame([], $this->languageWrites($frames));
        $row = Hilos::$rt->tabLanguageConnections[self::TAB_GUEST];
        self::assertSame('es', $row->browserLanguages);
        self::assertSame(1, $row->translationRevision);
        self::assertNull($row->translationVariantId);
        self::assertStringContainsString(self::LOG_LINE, $journal);
    }

    public function testADecisionWithoutAConnectionRowHasNoRevision(): void
    {
        [$spanish] = $this->seedLanguage('es', 'Español', false);
        $frame = new SessionStateSignalData(self::TOKEN_GUEST, null, null, [self::TAB_GUEST]);
        ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()), fn () => $this->host->sendHandshakeResponse(
            TabLanguageHandshakeTestHost::HANDSHAKE_RESPONSE, self::TAB_GUEST, new HandshakeResponseSignalData(), $frame,
        ));
        $reply = $this->handshakeFrameFor($this->carryFrames(), self::TAB_GUEST);
        self::assertSame($spanish->id, self::tabLanguageOf($reply)[TabLanguage::languageId]);
        self::assertArrayNotHasKey('translationRevision', $reply->data->toArray()[HandshakeResponseSignalData::data]);
        self::assertNull(Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]);
    }

    /**
     * The main host is spoiled after the start check, which this case never runs. The ladder does not
     * read it, so the tab is still told the language of its address and its row keeps it; the language
     * addresses cannot be read, the tab is handed none, and the log says why.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testALanguageAddressReadFailureIsLoggedAndTheResponseStillGoesOut(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$german] = $this->seedLanguage('de', 'Deutsch', false);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=https://example.org');

        [$frames, $journal] = $this->journalOf(function (): array {
            $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, origin: self::ORIGIN_DE);

            return $this->carryFrames();
        });

        $handshakes = $this->handshakeFrames($frames);
        self::assertCount(1, $handshakes);
        self::assertSame($german->id, self::tabLanguageOf($handshakes[0])[TabLanguage::languageId]);
        self::assertNull(self::languageAddressesOf($handshakes[0]), 'Addresses that cannot be read are not handed out');
        self::assertSame($german->id, Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->languageId);
        self::assertStringContainsString(self::ADDRESSES_LOG_LINE, $journal);
        self::assertStringContainsString(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name, $journal);
        self::assertStringNotContainsString(self::LOG_LINE, $journal, 'The ladder decided; only the addresses were not read');
    }

    /**
     * The frame's own connection write takes the last room of the host's RT FIFO, as when the
     * stream sender has none, so the language write of each tab is refused. Every tab of the
     * frame is still answered, each is told null rather than a language its row does not hold,
     * and each row keeps what it held - the second tab its earlier language.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testARefusedLanguageWriteIsLoggedAndEveryTabOfTheFrameIsStillAnswered(): void
    {
        [$language, $locale] = $this->seedLanguage('es', 'Español', false);
        $this->seedLanguage('ar', 'العربية', true);
        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON);
        $this->carryFrames();
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=ar');
        ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()), static function (): void {
            RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
        });
        RtOrdinaryAdmission::consumeBy(static fn (): bool => false);

        [$frames, $journal] = $this->journalOf(function (): array {
            $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON);

            return $this->carryFrames();
        });

        $this->assertToldNull($frames, [self::TAB_PERSON_SECOND, self::TAB_PERSON], [
            self::TAB_PERSON_SECOND => [null, null],
            self::TAB_PERSON => [$language->id, $locale->id],
        ]);
        self::assertSame([], $this->languageWrites($frames));
        self::assertSame(1, Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->translationRevision);
        self::assertNull(Hilos::$rt->tabLanguageConnections[self::TAB_PERSON_SECOND]->translationRevision);
        self::assertSame(2, substr_count($journal, self::WRITE_LOG_LINE));
        self::assertStringNotContainsString(self::LOG_LINE, $journal, 'The ladder decided; only the write was refused');
    }

    /**
     * When the IP country and the browser time zone's country are both known and differ, the IP
     * country is dropped to null and skipped on both the language and region ladders (HIL-2917).
     */
    public function testMismatchedBrowserTimeZoneSkipsIpCountryOnLanguageAndRegionLadders(): void
    {
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        [$english, $englishLocale] = $this->seedLanguage('en', 'English', false);
        [$german] = $this->seedLanguage('de', 'Deutsch', false);
        $austria = $this->seedCountry('at', $german);
        $this->connectionCountryCommand([I18nTestCommandConstants::FIELD_COUNTRY => 'AT']);

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'ja', browserTimeZone: 'Asia/Tokyo');
        $mismatch = $this->carryFrames();

        $mismatchFrame = $this->handshakeFrameFor($mismatch, self::TAB_GUEST);
        $mismatchTabLanguage = self::tabLanguageOf($mismatchFrame);
        self::assertSame($english->id, $mismatchTabLanguage[TabLanguage::languageId]);
        self::assertSame($englishLocale->id, $mismatchTabLanguage[TabLanguage::localeId]);
        self::assertSame('en', $mismatchTabLanguage[TabLanguage::localeCode]);
        $guestRow = Hilos::$rt->tabLanguageConnections[self::TAB_GUEST];
        self::assertNull($guestRow->connectionCountry);
        self::assertSame($english->id, $guestRow->languageId);
        self::assertSame($englishLocale->id, $guestRow->localeId);
        self::assertSame('Asia/Tokyo', Hilos::$db->sessions->findByToken(self::TOKEN_GUEST)?->browserTimeZone);

        $this->handshake('tab-guest-backward-alias', self::TOKEN_GUEST, 'ja', browserTimeZone: 'Asia/Calcutta');
        $aliasMismatch = $this->carryFrames();

        $aliasFrame = $this->handshakeFrameFor($aliasMismatch, 'tab-guest-backward-alias');
        $aliasTabLanguage = self::tabLanguageOf($aliasFrame);
        self::assertSame($english->id, $aliasTabLanguage[TabLanguage::languageId]);
        self::assertSame($englishLocale->id, $aliasTabLanguage[TabLanguage::localeId]);
        self::assertSame('en', $aliasTabLanguage[TabLanguage::localeCode]);
        $aliasRow = Hilos::$rt->tabLanguageConnections['tab-guest-backward-alias'];
        self::assertNull($aliasRow->connectionCountry);
        self::assertSame($english->id, $aliasRow->languageId);
        self::assertSame($englishLocale->id, $aliasRow->localeId);
        self::assertSame('Asia/Calcutta', Hilos::$db->sessions->findByToken(self::TOKEN_GUEST)?->browserTimeZone);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'ja', browserTimeZone: 'Europe/Vienna');
        $match = $this->carryFrames();

        $matchFrame = $this->handshakeFrameFor($match, self::TAB_PERSON);
        $matchTabLanguage = self::tabLanguageOf($matchFrame);
        self::assertSame($german->id, $matchTabLanguage[TabLanguage::languageId]);
        self::assertSame($austria->id, $matchTabLanguage[TabLanguage::localeId]);
        self::assertSame('de-AT', $matchTabLanguage[TabLanguage::localeCode]);
        $personRow = Hilos::$rt->tabLanguageConnections[self::TAB_PERSON];
        self::assertSame('AT', $personRow->connectionCountry);
        self::assertSame($german->id, $personRow->languageId);
        self::assertSame($austria->id, $personRow->localeId);
        self::assertSame('Europe/Vienna', Hilos::$db->sessions->findByToken(self::TOKEN_PERSON)?->browserTimeZone);
    }

    /**
     * A country mismatch skips IP on the region ladder for both automatic language picks and a
     * language-only choice, while an explicitly chosen available variant keeps its priority.
     */
    public function testMismatchedBrowserTimeZoneSkipsIpCountryOnRegionLadderAndPreservesExplicitChoice(): void
    {
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        [$english] = $this->seedLanguage('en', 'English', false);
        $enGb = $this->seedCountry('gb', $english);
        $enUs = $this->seedCountry('us', $english);
        $this->connectionCountryCommand([I18nTestCommandConstants::FIELD_COUNTRY => 'US']);

        $this->handshake('tab-guest-region-mismatch', self::TOKEN_GUEST, 'en-GB', browserTimeZone: 'Europe/London');
        $guestMismatch = $this->carryFrames();
        $guestMismatchLanguage = self::tabLanguageOf($this->handshakeFrameFor($guestMismatch, 'tab-guest-region-mismatch'));
        self::assertSame($english->id, $guestMismatchLanguage[TabLanguage::languageId]);
        self::assertSame($enGb->id, $guestMismatchLanguage[TabLanguage::localeId]);
        self::assertSame('en-GB', $guestMismatchLanguage[TabLanguage::localeCode]);
        self::assertNull(Hilos::$rt->tabLanguageConnections['tab-guest-region-mismatch']->connectionCountry);

        $this->handshake('tab-guest-region-match', self::TOKEN_GUEST, 'en-GB', browserTimeZone: 'America/New_York');
        $guestMatch = $this->carryFrames();
        $guestMatchLanguage = self::tabLanguageOf($this->handshakeFrameFor($guestMatch, 'tab-guest-region-match'));
        self::assertSame($english->id, $guestMatchLanguage[TabLanguage::languageId]);
        self::assertSame($enUs->id, $guestMatchLanguage[TabLanguage::localeId]);
        self::assertSame('en-US', $guestMatchLanguage[TabLanguage::localeCode]);
        self::assertSame('US', Hilos::$rt->tabLanguageConnections['tab-guest-region-match']->connectionCountry);

        $this->asPerson(self::PERSON, static function () use ($english): void {
            Hilos::$db->users[self::PERSON]->actions->setLanguage($english->id, null);
        });
        $this->carryFrames();

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'en-GB', browserTimeZone: 'Europe/London');
        $chosenLanguageMismatch = $this->carryFrames();
        $chosenMismatch = self::tabLanguageOf($this->handshakeFrameFor($chosenLanguageMismatch, self::TAB_PERSON));
        self::assertSame($english->id, $chosenMismatch[TabLanguage::languageId]);
        self::assertSame($enGb->id, $chosenMismatch[TabLanguage::localeId]);
        self::assertSame('en-GB', $chosenMismatch[TabLanguage::localeCode]);
        self::assertNull(Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->connectionCountry);

        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON, 'en-GB', browserTimeZone: 'America/New_York');
        $chosenLanguageMatch = $this->carryFrames();
        $chosenMatch = self::tabLanguageOf($this->handshakeFrameFor($chosenLanguageMatch, self::TAB_PERSON_SECOND));
        self::assertSame($english->id, $chosenMatch[TabLanguage::languageId]);
        self::assertSame($enUs->id, $chosenMatch[TabLanguage::localeId]);
        self::assertSame('en-US', $chosenMatch[TabLanguage::localeCode]);
        self::assertSame('US', Hilos::$rt->tabLanguageConnections[self::TAB_PERSON_SECOND]->connectionCountry);

        $this->asPerson(self::PERSON, static function () use ($english, $enUs): void {
            Hilos::$db->users[self::PERSON]->actions->setLanguage($english->id, $enUs->id);
        });
        $this->carryFrames();

        $this->handshake('tab-person-explicit-variant', self::TOKEN_PERSON, 'en-GB', browserTimeZone: 'Europe/London');
        $explicitVariant = $this->carryFrames();
        $explicitLanguage = self::tabLanguageOf($this->handshakeFrameFor($explicitVariant, 'tab-person-explicit-variant'));
        self::assertSame($english->id, $explicitLanguage[TabLanguage::languageId]);
        self::assertSame($enUs->id, $explicitLanguage[TabLanguage::localeId]);
        self::assertSame('en-US', $explicitLanguage[TabLanguage::localeCode]);
        self::assertNull(Hilos::$rt->tabLanguageConnections['tab-person-explicit-variant']->connectionCountry);
    }

    /**
     * Missing, invalid, countryless and multi-country browser time zones preserve the IP country,
     * while an unknown IP stays null even when the browser time zone belongs to a known country.
     */
    public function testUnknownTimeZoneCountryKeepsIpCountryAndUnknownIpStaysNullWithKnownTimeZone(): void
    {
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        [$english, $englishLocale] = $this->seedLanguage('en', 'English', false);
        [$japanese] = $this->seedLanguage('ja', '日本語', false);
        $japan = $this->seedCountry('jp', $japanese);
        [$german] = $this->seedLanguage('de', 'Deutsch', false);
        $this->seedCountry('at', $german);

        foreach ([null, 'Mars/Olympus_Mons', 'UTC', 'Etc/GMT-3', 'GMT', 'CET'] as $index => $timeZone) {
            $acceptKey = "tab-unknown-tz-{$index}";
            $this->handshake($acceptKey, self::TOKEN_GUEST, 'fr', self::ADDRESS_JP, browserTimeZone: $timeZone);
            $frames = $this->carryFrames();
            $tabLanguage = self::tabLanguageOf($this->handshakeFrameFor($frames, $acceptKey));

            self::assertSame($japanese->id, $tabLanguage[TabLanguage::languageId]);
            self::assertSame($japan->id, $tabLanguage[TabLanguage::localeId]);
            self::assertSame('ja-JP', $tabLanguage[TabLanguage::localeCode]);
            self::assertSame('JP', Hilos::$rt->tabLanguageConnections[$acceptKey]->connectionCountry);
        }

        foreach ([null, '10.0.0.1'] as $index => $unknownIp) {
            $acceptKey = "tab-unknown-ip-{$index}";
            $this->handshake($acceptKey, self::TOKEN_GUEST, 'fr', $unknownIp, browserTimeZone: 'Europe/Vienna');
            $frames = $this->carryFrames();
            $tabLanguage = self::tabLanguageOf($this->handshakeFrameFor($frames, $acceptKey));

            self::assertSame($english->id, $tabLanguage[TabLanguage::languageId]);
            self::assertSame($englishLocale->id, $tabLanguage[TabLanguage::localeId]);
            self::assertSame('en', $tabLanguage[TabLanguage::localeCode]);
            self::assertNull(Hilos::$rt->tabLanguageConnections[$acceptKey]->connectionCountry);
        }
    }

    /**
     * Country matching compares ISO 3166-1 alpha-2 codes, not UTC offsets: an Austrian IP with
     * Europe/Berlin (same CET/CEST offset, different country DE) skips the IP country.
     */
    public function testConnectionCountryComparesIsoCountryCodesRatherThanUtcOffsets(): void
    {
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        [$english, $englishLocale] = $this->seedLanguage('en', 'English', false);
        [$german] = $this->seedLanguage('de', 'Deutsch', false);
        $austria = $this->seedCountry('at', $german);
        $this->seedCountry('de', $german);
        $this->connectionCountryCommand([I18nTestCommandConstants::FIELD_COUNTRY => 'AT']);

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'fr', browserTimeZone: 'Europe/Berlin');
        $differentCountry = $this->carryFrames();
        $differentLanguage = self::tabLanguageOf($this->handshakeFrameFor($differentCountry, self::TAB_GUEST));
        self::assertSame($english->id, $differentLanguage[TabLanguage::languageId]);
        self::assertSame($englishLocale->id, $differentLanguage[TabLanguage::localeId]);
        self::assertNull(Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->connectionCountry);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'fr', browserTimeZone: 'Europe/Vienna');
        $sameCountry = $this->carryFrames();
        $sameLanguage = self::tabLanguageOf($this->handshakeFrameFor($sameCountry, self::TAB_PERSON));
        self::assertSame($german->id, $sameLanguage[TabLanguage::languageId]);
        self::assertSame($austria->id, $sameLanguage[TabLanguage::localeId]);
        self::assertSame('de-AT', $sameLanguage[TabLanguage::localeCode]);
        self::assertSame('AT', Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->connectionCountry);
    }

    /**
     * Each connection keeps its own decision across sibling tabs and restatements, and neither the
     * previous session zone nor the account's profile time zone substitutes for the current handshake.
     */
    public function testConnectionCountryIsBoundPerConnectionAndIgnoresPreviousSessionAndProfileTimeZone(): void
    {
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        [$english, $englishLocale] = $this->seedLanguage('en', 'English', false);
        [$german] = $this->seedLanguage('de', 'Deutsch', false);
        $austria = $this->seedCountry('at', $german);
        $this->asPerson(self::PERSON, static function (): void {
            Hilos::$db->users[self::PERSON]->actions->setTimeZone('Asia/Tokyo');
        });
        $this->carryFrames();
        $this->connectionCountryCommand([I18nTestCommandConstants::FIELD_COUNTRY => 'AT']);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'ja', browserTimeZone: 'Europe/Vienna');
        $this->carryFrames();
        self::assertSame('AT', Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->connectionCountry);
        self::assertSame($german->id, Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->languageId);
        self::assertSame($austria->id, Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->localeId);
        self::assertSame('Europe/Vienna', Hilos::$db->sessions->findByToken(self::TOKEN_PERSON)?->browserTimeZone);

        $expected = [
            self::TAB_PERSON => [$german->id, 'AT'],
            self::TAB_PERSON_SECOND => [$english->id, null],
        ];
        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON, 'ja', browserTimeZone: 'Asia/Tokyo');
        $second = $this->carryFrames();

        $this->assertTabsKeepTheirCountry($second, $expected);
        self::assertSame(
            $austria->id,
            self::tabLanguageOf($this->handshakeFrameFor($second, self::TAB_PERSON))[TabLanguage::localeId],
        );
        self::assertSame(
            $englishLocale->id,
            self::tabLanguageOf($this->handshakeFrameFor($second, self::TAB_PERSON_SECOND))[TabLanguage::localeId],
        );
        $writes = $this->languageWrites($second);
        self::assertCount(1, $writes, 'Only the connecting tab is written');
        self::assertSame(self::TAB_PERSON_SECOND, $writes[0]->stateId);
        self::assertArrayNotHasKey(StateSessionConnection::connectionCountry, $writes[0]->row);
        self::assertSame('Asia/Tokyo', Hilos::$db->sessions->findByToken(self::TOKEN_PERSON)?->browserTimeZone);
        self::assertSame('Asia/Tokyo', Hilos::$db->users[self::PERSON]->lastBrowserTimeZone);

        $restated = $this->restate(self::TOKEN_PERSON, [self::TAB_PERSON, self::TAB_PERSON_SECOND]);
        $this->assertTabsKeepTheirCountry($restated, $expected);
        self::assertSame(
            $austria->id,
            self::tabLanguageOf($this->handshakeFrameFor($restated, self::TAB_PERSON))[TabLanguage::localeId],
        );
        self::assertSame(
            $englishLocale->id,
            self::tabLanguageOf($this->handshakeFrameFor($restated, self::TAB_PERSON_SECOND))[TabLanguage::localeId],
        );
        self::assertSame([], $this->languageWrites($restated));

        // A new connection without a browser time zone keeps IP AT despite Asia/Tokyo on the
        // previous session row, on last_browser_time_zone, and on the account's profile time_zone.
        $this->handshake('tab-person-without-tz', self::TOKEN_PERSON, 'ja', browserTimeZone: null);
        $withoutTz = $this->carryFrames();

        $withoutTzLanguage = self::tabLanguageOf($this->handshakeFrameFor($withoutTz, 'tab-person-without-tz'));
        self::assertSame($german->id, $withoutTzLanguage[TabLanguage::languageId]);
        self::assertSame($austria->id, $withoutTzLanguage[TabLanguage::localeId]);
        self::assertSame('de-AT', $withoutTzLanguage[TabLanguage::localeCode]);
        self::assertSame('AT', Hilos::$rt->tabLanguageConnections['tab-person-without-tz']->connectionCountry);
        self::assertNull(Hilos::$db->sessions->findByToken(self::TOKEN_PERSON)?->browserTimeZone);
        self::assertSame('Asia/Tokyo', Hilos::$db->users[self::PERSON]->lastBrowserTimeZone);
        self::assertSame('Asia/Tokyo', Hilos::$db->users[self::PERSON]->timeZone);
    }

    /**
     * On a language address, the address keeps priority on the language ladder even when a
     * browser time zone mismatch drops the IP country on the region ladder.
     */
    public function testLanguageAddressKeepsLanguagePriorityWhileMismatchedTimeZoneSkipsIpOnRegion(): void
    {
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        $this->seedLanguage('en', 'English', false);
        [$german] = $this->seedLanguage('de', 'Deutsch', false);
        $deAt = $this->seedCountry('at', $german);
        $deDe = $this->seedCountry('de', $german);
        $this->connectionCountryCommand([I18nTestCommandConstants::FIELD_COUNTRY => 'AT']);

        $this->handshake(self::TAB_GUEST, self::TOKEN_GUEST, 'de-DE', origin: self::ORIGIN_DE, browserTimeZone: 'Asia/Tokyo');
        $mismatch = $this->carryFrames();
        $mismatchFrame = $this->handshakeFrameFor($mismatch, self::TAB_GUEST);
        $mismatchLanguage = self::tabLanguageOf($mismatchFrame);

        self::assertSame($german->id, $mismatchLanguage[TabLanguage::languageId]);
        self::assertSame($deDe->id, $mismatchLanguage[TabLanguage::localeId]);
        self::assertSame('de-DE', $mismatchLanguage[TabLanguage::localeCode]);
        self::assertSame(self::LANGUAGE_ADDRESSES, self::languageAddressesOf($mismatchFrame));
        self::assertNull(Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->connectionCountry);
        self::assertSame('de', Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]->addressLanguage);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'de-DE', origin: self::ORIGIN_DE, browserTimeZone: 'Europe/Vienna');
        $match = $this->carryFrames();
        $matchFrame = $this->handshakeFrameFor($match, self::TAB_PERSON);
        $matchLanguage = self::tabLanguageOf($matchFrame);

        self::assertSame($german->id, $matchLanguage[TabLanguage::languageId]);
        self::assertSame($deAt->id, $matchLanguage[TabLanguage::localeId]);
        self::assertSame('de-AT', $matchLanguage[TabLanguage::localeCode]);
        self::assertSame(self::LANGUAGE_ADDRESSES, self::languageAddressesOf($matchFrame));
        self::assertSame('AT', Hilos::$rt->tabLanguageConnections[self::TAB_PERSON]->connectionCountry);
    }

    /** @throws HilosException When the schema or fixture setup fails */
    protected function setUp(): void
    {
        parent::setUp();

        self::runStubs(down: true);
        self::runStubs(down: false);
        Schema::reset();
        Schema::initialize();
        $this->previousDefaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=es');
        $this->previousLanguageHosts = getenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name);
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::LANGUAGE_HOSTS);
        $this->previousLanguageMainHost = getenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=' . self::MAIN_HOST);
        $this->previousAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, TabLanguageHandshakeTestHilos::class);
        $this->previousFs = Hilos::$fs;
        $this->ipCountryDirectory = sys_get_temp_dir() . '/hilos-tab-language-ip-country-' . bin2hex(random_bytes(8));
        mkdir($this->ipCountryDirectory);
        copy(
            dirname(__DIR__) . '/Fixtures/Mmdb/GeoIP2-Country-Test.mmdb',
            $this->ipCountryDirectory . '/' . IpCountryFile::FILE_NAME,
        );
        Hilos::$fs = new TabLanguageHandshakeTestFsContext($this->ipCountryDirectory);
        Hilos::$fs->configure();

        Database::sqlRun('INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, ?)', [self::PERSON, 'Tab language person']);
        Hilos::$db->sessions->actions->createAnonymous(self::TOKEN_GUEST);
        Hilos::$db->sessions->actions->createAnonymous(self::TOKEN_PERSON)->actions->bindUser(self::PERSON);
        foreach ([HilosDbContext::languages, HilosDbContext::countries, HilosDbContext::locales, HilosDbContext::countryNames] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::REFERENCE_OWNER);
        }
        $this->previousRouter = Hilos::$sr;
        $this->previousRuntime = Hilos::$rt;
        Hilos::$sr = new TabLanguageHandshakeTestRouter();
        Hilos::$rt = new TabLanguageHandshakeTestRuntime();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $this->sessions = new TabLanguageHandshakeTestSessionsLibrary();
        $this->host = new TabLanguageHandshakeTestHost();
        foreach ([$this->sessions, $this->host] as $agent) {
            OwnershipDeclaration::claimAll($agent);
        }
    }

    /** @throws HilosException When the parent schema teardown fails */
    protected function tearDown(): void
    {
        $this->releasePersonAgents();
        foreach ([$this->sessions, $this->host] as $agent) {
            TruthSourceRegistry::unregisterAgent($agent->getId());
            RtTruthSourceRegistry::unregisterAgent($agent->getId());
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($agent->getId()));
        }
        TruthSourceRegistry::unregisterAgent(self::REFERENCE_OWNER);
        SourceChangeBus::reset();
        RtOrdinaryAdmission::reset();
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRuntime;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        Hilos::$fs = $this->previousFs;
        foreach ((array)glob($this->ipCountryDirectory . '/*') as $file) {
            unlink((string)$file);
        }
        rmdir($this->ipCountryDirectory);
        if ($this->previousDefaultLanguage === false) {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        } else {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $this->previousDefaultLanguage);
        }
        if ($this->previousLanguageHosts === false) {
            putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name);
        } else {
            putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . $this->previousLanguageHosts);
        }
        if ($this->previousLanguageMainHost === false) {
            putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name);
        } else {
            putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=' . $this->previousLanguageMainHost);
        }
        self::runStubs(down: true);
        Schema::reset();

        parent::tearDown();
    }

    /**
     * @param WebSocketSignalData $frame Delivered handshake reply
     * @return ?array<string, mixed> Its tab language node, as the wire carries it
     */
    private static function tabLanguageOf(WebSocketSignalData $frame): ?array
    {
        $section = $frame->data->toArray()[HandshakeResponseSignalData::data];
        self::assertArrayHasKey(HandshakeResponseSignalData::tabLanguage, $section, 'The key is written on every response');

        return $section[HandshakeResponseSignalData::tabLanguage];
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param array<string, array{int, ?int}> $expected Language and locale ids by tab, in delivery order
     */
    private function assertHandshakeLanguagePairs(array $frames, array $expected): void
    {
        $handshakes = $this->handshakeFrames($frames);
        self::assertSame(array_keys($expected), array_map(
            static fn (WebSocketSignalData $frame): ?string => $frame->targetAcceptKey,
            $handshakes,
        ));
        foreach ($handshakes as $frame) {
            $acceptKey = $frame->targetAcceptKey;
            self::assertNotNull($acceptKey);
            $tabLanguage = self::tabLanguageOf($frame);
            self::assertNotNull($tabLanguage, $acceptKey);
            $stored = self::connectionLanguagePair($acceptKey);
            self::assertSame($expected[$acceptKey], $stored, $acceptKey);
            self::assertSame([$tabLanguage[TabLanguage::languageId], $tabLanguage[TabLanguage::localeId]], $stored, $acceptKey);
        }
    }

    /**
     * @param string $acceptKey Key of the connected tab
     * @return array{?int, ?int} Language and locale ids recorded on its row
     */
    private static function connectionLanguagePair(string $acceptKey): array
    {
        $row = Hilos::$rt->tabLanguageConnections[$acceptKey];
        self::assertNotNull($row, $acceptKey);

        return [$row->languageId, $row->localeId];
    }

    /**
     * Checks the sign-out label with a fresh context for the delivered reply.
     *
     * @param string $acceptKey Reply recipient
     * @param string $tag Expected language tag
     * @param string $text Expected sign-out label
     */
    private static function assertLogoutTranslation(string $acceptKey, string $tag, string $text): void
    {
        $translations = TabTranslations::forConnection($acceptKey);
        self::assertNotNull($translations, $acceptKey);
        $logout = $translations->reader->groupString('layout', 'menu_logout');
        self::assertSame([$tag, $text], [$logout->tag, $logout->text], $acceptKey);
    }

    /**
     * @param WebSocketSignalData $frame Delivered handshake reply
     * @return ?array<string, mixed> Its language addresses node, as the wire carries it
     */
    private static function languageAddressesOf(WebSocketSignalData $frame): ?array
    {
        $section = $frame->data->toArray()[HandshakeResponseSignalData::data];
        self::assertArrayHasKey(HandshakeResponseSignalData::languageAddresses, $section, 'The key is written on every response');

        return $section[HandshakeResponseSignalData::languageAddresses];
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param list<string> $acceptKeys Tabs that must each be told null, in delivery order
     * @param array<string, array{?int, ?int}> $rows Language and locale ids each row keeps; an empty row when not named
     * @param ?int $revision Accepted absence of language, or null for a response without acceptance
     */
    private function assertToldNull(array $frames, array $acceptKeys, array $rows = [], ?int $revision = null): void
    {
        $handshakes = $this->handshakeFrames($frames);
        self::assertSame($acceptKeys, array_map(
            static fn (WebSocketSignalData $frame): ?string => $frame->targetAcceptKey,
            $handshakes,
        ));
        foreach ($handshakes as $frame) {
            self::assertNull(self::tabLanguageOf($frame));
            $data = $frame->data->toArray()[HandshakeResponseSignalData::data];
            if ($revision === null) {
                self::assertArrayNotHasKey('translationRevision', $data);
            } else {
                self::assertSame($revision, $data['translationRevision']);
                self::assertSame($revision, Hilos::$rt->tabLanguageConnections[$frame->targetAcceptKey]->translationRevision);
            }
            self::assertNull(self::languageAddressesOf($frame), 'A tab told no language is handed no addresses');
        }
        foreach ($acceptKeys as $acceptKey) {
            [$languageId, $localeId] = $rows[$acceptKey] ?? [null, null];
            self::assertSame($languageId, Hilos::$rt->tabLanguageConnections[$acceptKey]->languageId);
            self::assertSame($localeId, Hilos::$rt->tabLanguageConnections[$acceptKey]->localeId);
        }
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param array<string, array{int, string}> $tabs Language id each tab is told and the request its row keeps
     */
    private function assertTabsKeepTheirBrowserLanguage(array $frames, array $tabs): void
    {
        $told = [];
        foreach ($this->handshakeFrames($frames) as $frame) {
            $told[(string)$frame->targetAcceptKey] = self::tabLanguageOf($frame)[TabLanguage::languageId];
        }
        ksort($told);
        $expected = array_map(static fn (array $tab): int => $tab[0], $tabs);
        ksort($expected);
        self::assertSame($expected, $told);
        foreach ($tabs as $acceptKey => [$languageId, $browserLanguages]) {
            self::assertSame($languageId, Hilos::$rt->tabLanguageConnections[$acceptKey]->languageId);
            self::assertSame($browserLanguages, Hilos::$rt->tabLanguageConnections[$acceptKey]->browserLanguages);
        }
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param array<string, array{int, ?string}> $tabs Language id each tab is told and the country its row keeps
     */
    private function assertTabsKeepTheirCountry(array $frames, array $tabs): void
    {
        $told = [];
        foreach ($this->handshakeFrames($frames) as $frame) {
            $told[(string)$frame->targetAcceptKey] = self::tabLanguageOf($frame)[TabLanguage::languageId];
        }
        ksort($told);
        $expected = array_map(static fn (array $tab): int => $tab[0], $tabs);
        ksort($expected);
        self::assertSame($expected, $told);
        foreach ($tabs as $acceptKey => [$languageId, $country]) {
            self::assertSame($languageId, Hilos::$rt->tabLanguageConnections[$acceptKey]->languageId);
            self::assertSame($country, Hilos::$rt->tabLanguageConnections[$acceptKey]->connectionCountry);
        }
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param array<string, array{int, ?string, ?array<string, mixed>}> $tabs Language id each tab is told, the address
     *     language its row keeps and the language addresses it is handed
     */
    private function assertTabsKeepTheirAddressLanguage(array $frames, array $tabs): void
    {
        $told = [];
        $handed = [];
        foreach ($this->handshakeFrames($frames) as $frame) {
            $told[(string)$frame->targetAcceptKey] = self::tabLanguageOf($frame)[TabLanguage::languageId];
            $handed[(string)$frame->targetAcceptKey] = self::languageAddressesOf($frame);
        }
        ksort($told);
        ksort($handed);
        $expected = array_map(static fn (array $tab): int => $tab[0], $tabs);
        ksort($expected);
        self::assertSame($expected, $told);
        $expectedHanded = array_map(static fn (array $tab): ?array => $tab[2], $tabs);
        ksort($expectedHanded);
        self::assertSame($expectedHanded, $handed);
        foreach ($tabs as $acceptKey => [$languageId, $addressLanguage]) {
            self::assertSame($languageId, Hilos::$rt->tabLanguageConnections[$acceptKey]->languageId);
            self::assertSame($addressLanguage, Hilos::$rt->tabLanguageConnections[$acceptKey]->addressLanguage);
        }
    }

    /**
     * Hands the host a restatement of the session, as the library sends one: every named tab, no header.
     *
     * @param string $token Session cookie token
     * @param list<string> $acceptKeys Tabs the frame names
     * @return list<SignalDTO> All frames observed while it is carried
     * @throws HilosException When the session cannot be read or a delivery hop fails
     */
    private function restate(string $token, array $acceptKeys): array
    {
        $session = Hilos::$db->sessions->findByToken($token);
        self::assertNotNull($session);
        $frame = new SessionStateSignalData(
            sessionToken: $token,
            sessionId: $session->id,
            userId: $session->userId,
            acceptKeys: $acceptKeys,
        );
        ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()), fn () => $this->host->onSignalAgent(
            new AgentSignalData($frame), 'test', HilosSignalConstants::HILOS_SESSION_STATE,
        ));

        return $this->carryFrames();
    }

    /**
     * @template T
     * @param Closure(): T $during Work whose journal is wanted
     * @return array{T, string} What the work returned, and every line it logged in any file
     */
    private function journalOf(Closure $during): array
    {
        $logDirectory = sys_get_temp_dir() . '/hilos-tab-language-log-' . bin2hex(random_bytes(8));
        mkdir($logDirectory);
        Logger::setLogFile($logDirectory . '/daemon.log');

        try {
            $result = $during();
            $journal = '';
            foreach (array_diff((array)scandir($logDirectory), ['.', '..']) as $entry) {
                $journal .= (string)file_get_contents($logDirectory . '/' . $entry);
            }
        } finally {
            Logger::resetLogFile();
            foreach (array_diff((array)scandir($logDirectory), ['.', '..']) as $entry) {
                unlink($logDirectory . '/' . $entry);
            }
            rmdir($logDirectory);
        }

        return [$result, $journal];
    }

    /**
     * @param string $code Language code
     * @param string $nativeName Native name
     * @param bool $rtl Writing direction
     * @return array{Language, Locale} Switched-on language and its switched-on countryless locale
     * @throws HilosException When an action refuses
     */
    private function seedLanguage(string $code, string $nativeName, bool $rtl): array
    {
        return ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), static function () use ($code, $nativeName, $rtl): array {
            $language = Hilos::$db->languages->actions->create($code, $nativeName, $rtl);
            $language->actions->switchOn();
            $locale = Hilos::$db->locales->actions->create(
                $language,
                null,
                new LocaleFormats(
                    'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                    'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                ),
            );
            $locale->actions->switchOn();

            return [$language, $locale];
        });
    }

    /**
     * @param string $code Country code
     * @param Language $language Language of the country's default locale
     * @return Locale The switched-on default locale of the switched-on country
     * @throws HilosException When an action refuses
     */
    private function seedCountry(string $code, Language $language): Locale
    {
        return ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), static function () use ($code, $language): Locale {
            $country = Hilos::$db->countries->actions->create($code, '¥', 'JPY');
            $locale = Hilos::$db->locales->actions->create(
                $language,
                $country,
                new LocaleFormats(
                    'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                    'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                ),
            );
            $locale->actions->switchOn();
            $country->actions->update('¥', 'JPY', $locale->id);
            $country->actions->switchOn();

            return $locale;
        });
    }

    /**
     * @param string $acceptKey Tab arriving or reconnecting
     * @param string $token Browser cookie token
     * @param ?string $acceptLanguage What the browser sent in Accept-Language, or null when it sent no header
     * @param ?string $clientIp Address the transport saw the connection come from, or null when it saw none
     * @param ?string $origin What the browser sent in Origin - the address of the page - or null when it sent no header
     * @param ?string $host What the browser sent in Host - the address of the socket - or null when it sent no header
     * @param ?string $browserTimeZone What the browser sent in browserTimeZone, or null when it sent none
     */
    private function handshake(
        string $acceptKey,
        string $token,
        ?string $acceptLanguage = null,
        ?string $clientIp = null,
        ?string $origin = null,
        ?string $host = null,
        ?string $browserTimeZone = null,
    ): void {
        $headers = array_filter([
            strtolower(HttpConstants::HEADER_ACCEPT_LANGUAGE) => $acceptLanguage,
            strtolower(HttpConstants::HEADER_ORIGIN) => $origin,
            strtolower(HttpConstants::HEADER_HOST) => $host,
        ], static fn (?string $value): bool => $value !== null);
        $path = $browserTimeZone === null
            ? '/ws'
            : '/ws?' . BrowserTimeZone::QUERY_PARAM . '=' . rawurlencode($browserTimeZone);
        $handshake = WebSocketHandshakeSignalDTO::fromArray(new WebSocketHandshakeSignalDTO(
            headers: $headers,
            acceptKey: $acceptKey,
            cookies: [],
            clientIp: $clientIp,
            queryParams: RequestQueryParams::fromPath($path),
            sessionToken: $token,
        )->toArray());
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->sessions->getId()),
            fn () => $this->sessions->onSignalHandshake($handshake, 'test', 'handshake'),
        );
    }

    /**
     * @param int $revision Decision used to build the About page
     * @param ?array<string, mixed> $translations Expected raw strings and noun forms, or the explicit reset
     * @return SignalDTO Restored full response after worker admission
     */
    private function takePageAnswer(int $revision, ?array $translations): SignalDTO
    {
        $restored = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::PAGE_RESPONSE);
        self::assertInstanceOf(WebSocketSignalData::class, $restored->data);
        self::assertSame(self::TAB_GUEST, $restored->data->targetAcceptKey);
        self::assertInstanceOf(PageResponseSignalData::class, $restored->data->data);
        $answer = $restored->data->data;
        self::assertSame(HilosPageConstants::HILOS_ABOUT, $answer->pageKey);
        self::assertSame($revision, $answer->translationRevision);
        self::assertNull($answer->pageSubscriptionProof);
        self::assertSame([
            PagePayload::data => [
                PageCopyright::WIRE_KEY => null,
                PageTranslations::WIRE_KEY => $translations,
            ],
        ], $answer->payload->toArray());

        return $restored;
    }

    /**
     * @param ?int $languageId Language accepted by the connection owner
     * @param ?int $localeId Locale used for formats
     * @param int $revision Expected decision number
     * @return RtSyncUpdatedSignalData Actual update emitted by the owner
     */
    private function acceptPageLanguage(?int $languageId, ?int $localeId, int $revision): RtSyncUpdatedSignalData
    {
        $inputs = TabLadderInputs::fromRow(Hilos::$rt->tabLanguageConnections[self::TAB_GUEST]);
        self::assertSame($revision, ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => Hilos::$rt->tabLanguageConnections->actions->setTabLanguage(self::TAB_GUEST, $inputs, $languageId, $localeId),
        ));
        $writes = $this->languageWrites($this->carryFrames());
        self::assertCount(1, $writes);
        self::assertSame(self::TAB_GUEST, $writes[0]->stateId);

        return $writes[0];
    }

    /** Opens two tabs on the same session through the usual language handshake. */
    private function openPageTabs(): void
    {
        $this->seedLanguage('es', 'Español', false);
        [$russian, $russianLocale] = $this->seedLanguage('ru', 'Русский', false);
        [$hebrew, $hebrewLocale] = $this->seedLanguage('he', 'עברית', true);
        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON, 'ru');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [self::TAB_PERSON => [$russian->id, $russianLocale->id]]);
        $this->handshake(self::TAB_PERSON_SECOND, self::TOKEN_PERSON, 'he');
        $this->assertHandshakeLanguagePairs($this->carryFrames(), [
            self::TAB_PERSON_SECOND => [$hebrew->id, $hebrewLocale->id],
            self::TAB_PERSON => [$russian->id, $russianLocale->id],
        ]);
    }

    /**
     * @param AbstractPage $page Page served by the fixture host
     * @param string $acceptKey Subscribing tab
     * @param bool $viewer Whether to apply the viewer's page projection
     * @param array<string, string> $params Route params for the subscription
     * @return SignalDTO Restored full response signal addressed to that tab
     */
    private function subscribePage(AbstractPage $page, string $acceptKey, bool $viewer, array $params = []): SignalDTO
    {
        $browser = $this->createPartialMock(BrowserContext::class, ['isAdminViewModeViewer']);
        $browser->method('isAdminViewModeViewer')->willReturn($viewer);
        $previousBrowser = Hilos::$browser;
        $appClass = Hilos::appClass();
        try {
            $appClass::initBrowser($browser);
            Hilos::$sr->subscribeToPage($page::PAGE, new WebSocketPageSubscribeSignalDTO($acceptKey, $page::PAGE, $params));
            ExecutionContext::run(
                new ExecutionFrame(agentId: $this->host->getId()),
                static fn () => $page->onSubscribe($acceptKey, new PageRouteParams($params)),
            );

            return SignalDTO::fromArray(WireContractServer::pageResponse($acceptKey, $page::PAGE)->toArray());
        } finally {
            Hilos::$browser = $previousBrowser;
        }
    }

    /**
     * @param AbstractPage $page Page served by the fixture host
     * @param string $acceptKey Subscribing tab
     * @param bool $viewer Whether to apply the viewer's page projection
     * @return array<string, mixed> Data from the full response addressed to that tab
     */
    private function pageData(AbstractPage $page, string $acceptKey, bool $viewer): array
    {
        $signal = $this->subscribePage($page, $acceptKey, $viewer);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);

        return $signal->data->data->toArray()[PageResponseSignalData::payload][PagePayload::data];
    }

    /** @return list<SignalDTO> All frames observed, including the real intermediate hops */
    private function carryFrames(): array
    {
        $frames = [];
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signal = SignalDTO::fromArray($queued->toArray());
            $frames[] = $signal;
            if ($signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL) {
                continue;
            }
            $destinations = Hilos::$sr->getDestinations($signal);
            self::assertCount(1, $destinations);
            self::assertInstanceOf(AgentDestination::class, $destinations[0]);
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            if ($destinations[0]->agentType === IntegrationUserAgent::AGENT_TYPE) {
                $this->deliverToPerson($signal);
                continue;
            }
            $agent = match ($destinations[0]->agentType) {
                TabLanguageHandshakeTestSessionsLibrary::AGENT_TYPE => $this->sessions,
                TabLanguageHandshakeTestHost::AGENT_TYPE => $this->host,
                default => self::fail('Unexpected destination: ' . $destinations[0]->agentType),
            };
            ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static fn () => $agent->onSignalAgent(
                $signal->data, SignalSource::describe($signal->signalSource), $signal->signalName->getName(),
            ));
        }

        return $frames;
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param string $acceptKey Tab whose stamped handshake reply is expected
     * @return WebSocketSignalData The single stamped handshake reply addressed to that tab
     */
    private function handshakeFrameFor(array $frames, string $acceptKey): WebSocketSignalData
    {
        $matched = array_values(array_filter(
            $this->handshakeFrames($frames),
            static fn (WebSocketSignalData $frame): bool => $frame->targetAcceptKey === $acceptKey,
        ));
        self::assertCount(1, $matched, "Expected one handshake response for {$acceptKey}");

        return $matched[0];
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @return list<WebSocketSignalData> Actual stamped handshake replies
     */
    private function handshakeFrames(array $frames): array
    {
        $handshakes = [];
        foreach ($frames as $signal) {
            if ($signal->signalName->getName() !== TabLanguageHandshakeTestHost::HANDSHAKE_RESPONSE) {
                continue;
            }
            self::assertSame(SignalTypeConstants::WS_USER, $signal->signalType->getType());
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertInstanceOf(HandshakeResponseSignalData::class, $signal->data->data);
            $handshakes[] = $signal->data;
        }

        return $handshakes;
    }

    /**
     * @param array<string, mixed> $payload Command boundary
     * @return CommandReplyDTO The one reply the library queued
     */
    private function connectionCountryCommand(array $payload): CommandReplyDTO
    {
        ExecutionContext::run(new ExecutionFrame(agentId: $this->sessions->getId()), fn () => $this->sessions->onSignalCommand(
            new CommandRequestDTO('country-cid', CliCommands::I18N_TEST_CONNECTION_COUNTRY, $payload), '', '',
        ));
        $replies = [];
        foreach ($this->carryFrames() as $frame) {
            if ($frame->data instanceof CommandReplyDTO) {
                $replies[] = $frame->data;
            }
        }
        self::assertCount(1, $replies);
        self::assertSame('country-cid', $replies[0]->correlationId);

        return $replies[0];
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @return list<RtSyncUpdatedSignalData> Updates of a connection row that carry its language, region, browser request,
     *     country, address language or translation decision
     */
    private function languageWrites(array $frames): array
    {
        $writes = [];
        foreach ($frames as $signal) {
            if ($signal->signalType->getType() !== SignalConstants::RT_SYNC_UPDATED) {
                continue;
            }
            self::assertInstanceOf(RtSyncUpdatedSignalData::class, $signal->data);
            if ($signal->data->collectionKey !== TabLanguageHandshakeTestRuntime::tabLanguageConnections) {
                continue;
            }
            if (array_key_exists(StateSessionConnection::languageId, $signal->data->row)
                || array_key_exists(StateSessionConnection::localeId, $signal->data->row)
                || array_key_exists(StateSessionConnection::browserLanguages, $signal->data->row)
                || array_key_exists(StateSessionConnection::connectionCountry, $signal->data->row)
                || array_key_exists(StateSessionConnection::addressLanguage, $signal->data->row)
                || array_key_exists(StateSessionConnection::translationRevision, $signal->data->row)
                || array_key_exists(StateSessionConnection::translationGeneration, $signal->data->row)
                || array_key_exists(StateSessionConnection::translationVariantId, $signal->data->row)
            ) {
                $writes[] = $signal->data;
            }
        }

        return $writes;
    }

    /**
     * @param bool $down Whether to drop the tables instead of creating them
     * @throws DatabaseException When a stub fails
     */
    private static function runStubs(bool $down): void
    {
        // external-boundary: the up stub carries no suffix.
        $suffix = $down ? '_down' : '';
        foreach ($down ? array_reverse(self::TABLES) : self::TABLES as $table) {
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }
}

/** The sessions library's production handshake behavior, without overrides. */
final class TabLanguageHandshakeTestSessionsLibrary extends AbstractSessionsLibraryAgent
{
    public const string AGENT_TYPE = 'tab_language_test_sessions';
}

/** Minimal project session receiver, using the framework's identity builder and stamped send. */
final class TabLanguageHandshakeTestHost extends AbstractAgent
{
    public const string AGENT_TYPE = 'tab_language_test_host';
    public const string HANDSHAKE_RESPONSE = 'handshake_response';
    public const array AGENT_SIGNALS = [HilosSignalConstants::HILOS_SESSION_STATE => SessionStateSignalData::class];
    public const array OWNS_RT = [TabLanguageHandshakeTestRuntime::tabLanguageConnections => TruthSourceOperation::ALL];

    /** No lifecycle cleanup is needed in this in-process fixture. */
    public function onStop(): void
    {
    }

    /**
     * @param AgentSignalData $data Serialized session-state wrapper
     * @param string $sender Sender identity, unused by the fixture
     * @param string $name Session-state signal name
     * @throws HilosException When identity construction or runtime settlement fails
     * @throws LogicException When a collection's class constants are not configured
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_SESSION_STATE:
                if (!$data->data instanceof SessionStateSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, SessionStateSignalData::class, $data->data);
                }
                $state = $data->data;
                $identity = $this->handshakeIdentity($state);
                $connections = Hilos::$rt->tabLanguageConnections;
                foreach ($connections->acceptKeysForSessionFrame($state->acceptKeys, $state->sessionToken) as $acceptKey) {
                    if (!isset($connections[$acceptKey])) {
                        $connections->actions->register($acceptKey, $state->userId, $state->sessionToken, $state->sessionId);
                    } else {
                        $connections[$acceptKey]->actions->bindUser($state->userId);
                    }
                    $this->sendHandshakeResponse(self::HANDSHAKE_RESPONSE, $acceptKey, $identity, $state);
                }
                return;
            default:
                throw new AgentUnknownSignalException($name);
        }
    }
}

final class TabLanguageHandshakeTestDashboardPage extends AbstractHilosDashboardPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = TabLanguageHandshakeTestHost::AGENT_TYPE;
}

final class TabLanguageHandshakeTestUsersPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_USERS;
    public const string SUBSCRIPTION_AGENT_TYPE = TabLanguageHandshakeTestHost::AGENT_TYPE;

    /** @var list<string> Connections released through onUnsubscribe */
    public array $unsubscribed = [];

    /**
     * @param string $acceptKey Connection leaving the page
     */
    public function onUnsubscribe(string $acceptKey): void
    {
        $this->unsubscribed[] = $acceptKey;
    }

    /**
     * @param string $acceptKey Subscribing tab
     * @param PageRouteParams $params Subscription params
     * @return PagePayload Page scope data for the users directory
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        return new PagePayload(data: ['directoryScope' => 'active']);
    }

    /**
     * @return array<string, WireField> Non-personal directory scope declaration
     */
    protected function dataFields(): array
    {
        return ['directoryScope' => WireField::notPersonal()];
    }
}

final class TabLanguageHandshakeTestMemberPage extends AbstractHilosPage
{
    public const string PAGE = 'test_member';
    public const string SUBSCRIPTION_AGENT_TYPE = TabLanguageHandshakeTestHost::AGENT_TYPE;

    private const int PERSON = 7;

    /**
     * @param string $acceptKey Subscribing tab
     * @param PageRouteParams $params Subscription params
     * @return PagePayload Member entity and page data carrying a personal name
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        return new PagePayload(
            entities: ['member' => ['id' => self::PERSON, 'name' => Hilos::$db->users[self::PERSON]->name]],
            data: [
                'name' => Hilos::$db->users[self::PERSON]->name,
                'roleCode' => 'auditor',
                PageCatalogConstants::WIRE_PAGE_LABEL => Hilos::$db->users[self::PERSON]->name,
            ],
        );
    }

    /**
     * @return array<string, WireField> Column verdict for name and non-personal role code
     */
    protected function dataFields(): array
    {
        return [
            'name' => WireField::column(HilosDbContext::users, 'name'),
            'roleCode' => WireField::notPersonal(),
        ];
    }
}

final class TabLanguageHandshakeTestAboutPage extends AbstractHilosAboutPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = TabLanguageHandshakeTestHost::AGENT_TYPE;
}

final class TabLanguageHandshakeTestBareStringsPage extends AbstractHilosPage
{
    public const string PAGE = 'test_bare_strings';
    public const string SUBSCRIPTION_AGENT_TYPE = TabLanguageHandshakeTestHost::AGENT_TYPE;

    public ?string $pageSubscriptionProof = null;

    /**
     * @param string $acceptKey Subscribing tab
     * @param PageRouteParams $params Subscription params
     * @return ?PagePayload Optional subscription proof without extra data
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        return $this->pageSubscriptionProof === null
            ? null
            : new PagePayload(pageSubscriptionProof: $this->pageSubscriptionProof);
    }
}

final class TabLanguageHandshakeTestUndeclaredPage extends AbstractHilosPage
{
    public const string PAGE = 'test_undeclared';
    public const string SUBSCRIPTION_AGENT_TYPE = TabLanguageHandshakeTestHost::AGENT_TYPE;

    /**
     * @param string $acceptKey Subscribing tab
     * @param PageRouteParams $params Subscription params
     * @return PagePayload Plain data on a page absent from the translation catalog
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        return new PagePayload(data: ['plainNote' => 'kept']);
    }
}

final class TabLanguageHandshakeTestReportsPage extends AbstractHilosPage
{
    public const string PAGE = 'test_reports';
    public const string SUBSCRIPTION_AGENT_TYPE = TabLanguageHandshakeTestHost::AGENT_TYPE;

    /**
     * @param string $acceptKey Subscribing tab
     * @param PageRouteParams $params Subscription params
     * @return PagePayload Instance name and private data owned by the page
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): PagePayload
    {
        return new PagePayload(data: [
            PageCatalogConstants::WIRE_PAGE_LABEL => 'Quarterly report',
            'reportOwnerName' => 'Tab language person',
        ]);
    }
}

final class TabLanguageHandshakeTestReportHistoryPage extends AbstractHilosPage
{
    public const string PAGE = 'test_report_history';
    public const string SUBSCRIPTION_AGENT_TYPE = TabLanguageHandshakeTestHost::AGENT_TYPE;
}

final class TabLanguageHandshakeTestPageCatalog implements PageCatalogProviderInterface
{
    /** @return array<string, array<string, string|bool>> Fixture page identities and parent links */
    public static function pages(): array
    {
        return [
            TabLanguageHandshakeTestReportsPage::PAGE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Reports',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Project reports.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
                PageCatalogConstants::CATALOG_ENTRY_PAGE_HEAD => true,
            ],
            TabLanguageHandshakeTestReportHistoryPage::PAGE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Report history',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Earlier reports.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => TabLanguageHandshakeTestReportsPage::PAGE,
            ],
            TabLanguageHandshakeTestMemberPage::PAGE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Member card',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Member profile and summary.',
            ],
            TabLanguageHandshakeTestUndeclaredPage::PAGE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Plain note',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Page outside translation declarations.',
            ],
        ];
    }

    /** @return list<array{title: string, description: string, items: list<string>}> The fixture dashboard section */
    public static function dashboardSections(): array
    {
        return [
            [
                PageCatalogConstants::SECTION_TITLE => 'Project',
                PageCatalogConstants::SECTION_DESCRIPTION => 'Tools for the project.',
                PageCatalogConstants::SECTION_ITEMS => [HilosPageConstants::HILOS_ROLES, TabLanguageHandshakeTestReportsPage::PAGE],
            ],
        ];
    }
}

/** Fixture project with the I18N feature, holding the two agents of the harness. */
abstract class TabLanguageHandshakeTestHilos extends Hilos
{
    public const array AGENTS = [
        TabLanguageHandshakeTestSessionsLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => TabLanguageHandshakeTestSessionsLibrary::class],
        IntegrationUserAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => IntegrationUserAgent::class,
            AgentRegistryKey::INDEXED => true,
        ],
        TabLanguageHandshakeTestHost::AGENT_TYPE => [AgentRegistryKey::WORKER => TabLanguageHandshakeTestHost::class],
    ];

    public const array PAGES = [
        TabLanguageHandshakeTestDashboardPage::PAGE => TabLanguageHandshakeTestDashboardPage::class,
        TabLanguageHandshakeTestAboutPage::PAGE => TabLanguageHandshakeTestAboutPage::class,
        TabLanguageHandshakeTestUsersPage::PAGE => TabLanguageHandshakeTestUsersPage::class,
        TabLanguageHandshakeTestMemberPage::PAGE => TabLanguageHandshakeTestMemberPage::class,
        TabLanguageHandshakeTestBareStringsPage::PAGE => TabLanguageHandshakeTestBareStringsPage::class,
        TabLanguageHandshakeTestUndeclaredPage::PAGE => TabLanguageHandshakeTestUndeclaredPage::class,
        TabLanguageHandshakeTestReportsPage::PAGE => TabLanguageHandshakeTestReportsPage::class,
        TabLanguageHandshakeTestReportHistoryPage::PAGE => TabLanguageHandshakeTestReportHistoryPage::class,
    ];

    protected const string PAGE_CATALOG = TabLanguageHandshakeTestPageCatalog::class;
    protected const array FEATURES = [HilosFeature::I18N];
    protected const ?string TRANSLATION_CATALOG = TabLanguageHandshakeTestCatalog::class;
}

/** The same fixture project without the I18N feature. */
abstract class TabLanguageHandshakeWithoutI18nTestHilos extends TabLanguageHandshakeTestHilos
{
    protected const array FEATURES = [];
}

/** Project navigation and layout strings for connection-scoped translation reads. */
final class TabLanguageHandshakeTestCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Fixture project declaration */
    public static function getCatalog(): array
    {
        return [
            TranslationKey::PAGES => [
                HilosPageConstants::HILOS_DASHBOARD => [
                    TranslationKey::TEXT => [
                        'ru' => [TranslationKey::LABEL => 'Панель'],
                        'he' => [TranslationKey::LABEL => 'לוח ניהול'],
                    ],
                ],
                HilosPageConstants::HILOS_ABOUT => [
                    TranslationKey::STRINGS => [
                        'hint' => [
                            TranslationKey::PARAMS => ['name'],
                            TranslationKey::TEXT => [
                                'en' => 'About [[:name]]',
                                'ru' => 'О проекте [[:name]]',
                                'he' => 'אודות [[:name]]',
                            ],
                        ],
                    ],
                    TranslationKey::ENTITIES => ['session'],
                ],
                TabLanguageHandshakeTestReportsPage::PAGE => [
                    TranslationKey::TEXT => [
                        'ru' => [
                            TranslationKey::LABEL => 'Отчёты',
                            TranslationKey::BREADCRUMB => 'Отчёты проекта',
                            TranslationKey::LEAD => 'Отчёты проекта.',
                        ],
                        'he' => [
                            TranslationKey::LABEL => 'דוחות',
                            TranslationKey::BREADCRUMB => 'דוחות הפרויקט',
                            TranslationKey::LEAD => 'דוחות הפרויקט.',
                        ],
                    ],
                ],
                TabLanguageHandshakeTestReportHistoryPage::PAGE => [
                    TranslationKey::TEXT => [
                        'ru' => [TranslationKey::LABEL => 'История отчётов', TranslationKey::BREADCRUMB => 'История'],
                        'he' => [TranslationKey::LABEL => 'היסטוריית דוחות', TranslationKey::BREADCRUMB => 'היסטוריה'],
                    ],
                ],
                TabLanguageHandshakeTestMemberPage::PAGE => [
                    TranslationKey::TEXT => [
                        'ru' => [
                            TranslationKey::LABEL => 'Карточка участника',
                            TranslationKey::BREADCRUMB => 'Карточка участника',
                            TranslationKey::LEAD => 'Профиль и сводка участника.',
                        ],
                        'he' => [
                            TranslationKey::LABEL => 'כרטיס חבר',
                            TranslationKey::BREADCRUMB => 'כרטיס חבר',
                            TranslationKey::LEAD => 'פרופיל וסיכום חבר.',
                        ],
                    ],
                    TranslationKey::STRINGS => [
                        'member_heading' => [
                            TranslationKey::PARAMS => ['name'],
                            TranslationKey::TEXT => [
                                'en' => 'Account of [[:name]]',
                                'ru' => 'Профиль [[:name]]',
                                'he' => 'פרופיל [[:name]]',
                            ],
                        ],
                    ],
                    TranslationKey::ENTITIES => ['report'],
                ],
                TabLanguageHandshakeTestBareStringsPage::PAGE => [
                    TranslationKey::STRINGS => [
                        'bare_notice' => [
                            TranslationKey::TEXT => [
                                'en' => 'Standalone notice',
                                'ru' => 'Отдельное уведомление',
                                'he' => 'הודעה עצמאית',
                            ],
                        ],
                    ],
                ],
            ],
            TranslationKey::ENTITIES => [
                'report' => [
                    'en' => [
                        TranslationKey::TITLE => 'Reports',
                        TranslationKey::ONE => 'report',
                        TranslationKey::OTHER => 'reports',
                    ],
                    'ru' => [
                        TranslationKey::TITLE => 'Отчёты',
                        TranslationKey::ONE => 'отчёт',
                        TranslationKey::FEW => 'отчёта',
                        TranslationKey::MANY => 'отчётов',
                    ],
                    'he' => [
                        TranslationKey::TITLE => 'דוחות',
                        TranslationKey::ONE => 'דוח',
                        TranslationKey::TWO => 'דוחות',
                        TranslationKey::OTHER => 'דוחות',
                    ],
                ],
            ],
            TranslationKey::GROUPS => [
                'layout' => [
                    TranslationKey::STRINGS => [
                        'regional_greeting' => [
                            TranslationKey::TEXT => [
                                'en-GB' => 'Hello from Britain',
                                'en-US' => 'Hello from America',
                                'en' => 'Hello',
                            ],
                        ],
                        'spanish_only' => [TranslationKey::TEXT => ['es' => 'Solo en español']],
                    ],
                ],
            ],
        ];
    }
}

/** Uses ordinary topology resolution against the fixture project registry. */
final class TabLanguageHandshakeTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture topology owner */
    protected function hilosClass(): string
    {
        return TabLanguageHandshakeTestHilos::class;
    }
}

/** @property-read TabLanguageHandshakeTestConnections $tabLanguageConnections Fixture sockets */
final class TabLanguageHandshakeTestRuntime extends RtContext
{
    public const string tabLanguageConnections = 'tabLanguageConnections';

    /**
     * Mounts a fully represented session-stage collection; every mutation uses actions.
     *
     * @throws HilosException When the fixture collection cannot be represented
     */
    public function configure(): void
    {
        $this->_stateCollections[self::tabLanguageConnections] = TabLanguageHandshakeTestConnectionStates::init();
        $this->setRepresent(self::tabLanguageConnections, TabLanguageHandshakeTestConnections::class,
            TabLanguageHandshakeTestConnectionsActions::class, TabLanguageHandshakeTestConnectionActions::class);
    }
}

/** Session-stage rows, with no extra fields. */
final class TabLanguageHandshakeTestConnectionStates extends StateSessionConnections
{
    public const string STATE_CLASS = TabLanguageHandshakeTestConnectionState::class;
}

/** Session-stage row with an empty project half. */
final class TabLanguageHandshakeTestConnectionState extends StateSessionConnection
{
    /** The fixture adds no project defaults. */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $row Incoming row, with no project fields */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowWriter $out Destination, given no project fields */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $diff Incoming diff, with no project fields */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/**
 * Fully represented fixture sockets, inheriting the production session lookups.
 *
 * @extends HilosSessionConnections<TabLanguageHandshakeTestConnection, TabLanguageHandshakeTestConnectionsActions>
 */
final class TabLanguageHandshakeTestConnections extends HilosSessionConnections
{
    /**
     * @param RtState $state Session-stage state row
     * @return TabLanguageHandshakeTestConnection Read-only fixture connection
     */
    protected function createRtItem(RtState $state): TabLanguageHandshakeTestConnection
    {
        return new TabLanguageHandshakeTestConnection($state);
    }
}

/** @extends HilosSessionConnection<TabLanguageHandshakeTestConnectionState> */
final class TabLanguageHandshakeTestConnection extends HilosSessionConnection
{
}

/**
 * Session registration and the tab language use the inherited guarded collection actions.
 *
 * @property-read TabLanguageHandshakeTestConnectionStates $stateCollection Backing fixture sockets
 */
final class TabLanguageHandshakeTestConnectionsActions extends HilosSessionConnectionsActions
{
    public bool $awaitLocaleSnapshot = false;

    /**
     * Use the worker's read guard for the variant lookup after the ladder has finished.
     *
     * @param string $acceptKey Connection receiving the decision
     * @param TabLadderInputs $inputs Tab's language preferences
     * @param ?int $languageId Decided language
     * @param ?int $localeId Decided locale
     * @return ?int Revision accepted by the connection, if present
     */
    public function setTabLanguage(string $acceptKey, TabLadderInputs $inputs, ?int $languageId, ?int $localeId): ?int
    {
        if (!$this->awaitLocaleSnapshot) {
            return parent::setTabLanguage($acceptKey, $inputs, $languageId, $localeId);
        }
        SourceInterestRegistry::readsWhatIsDelivered();
        try {
            return parent::setTabLanguage($acceptKey, $inputs, $languageId, $localeId);
        } finally {
            SourceInterestRegistry::readsWhatItMounts();
        }
    }
}

/** Connection changes and removal use the inherited guarded item actions. */
final class TabLanguageHandshakeTestConnectionActions extends HilosConnectionActions
{
}

/** A context with no ip_country directory, so a lookup has no catalog. */
final class TabLanguageHandshakeWithoutCatalogFsContext extends FsContext
{
    /** Registers nothing: this case's handshake must not have an IP-to-country catalog. */
    public function configure(): void
    {
    }
}

/** A context registering the case's temporary ip_country directory as the cluster's. */
final class TabLanguageHandshakeTestFsContext extends FsContext
{
    /**
     * @param string $directory The ip_country directory of the case
     */
    public function __construct(private readonly string $directory)
    {
    }

    /** Registers the ip_country directory of the case. */
    public function configure(): void
    {
        $this->registerDirectory(FsContext::IP_COUNTRY, $this->directory, DirectoryScope::CLUSTER);
    }
}


/** Drives the worker's real subscribe, source recording and full-page recovery in one process. */
final class TabLanguagePageWorker extends WorkerManager
{
    /** @param TabLanguageHandshakeTestHost $host Existing connection owner serving the fixture pages */
    public function __construct(private readonly TabLanguageHandshakeTestHost $host)
    {
        parent::__construct(1);
    }

    /** @param SignalDTO $request Restored socket request */
    public function open(SignalDTO $request): void
    {
        $this->dispatch($request);
        $status = PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::RT_STALENESS);
        Assert::assertInstanceOf(WebSocketSignalData::class, $status->data);
        Assert::assertSame($request->data->acceptKey, $status->data->targetAcceptKey);
        Assert::assertInstanceOf(RtStalenessSignalData::class, $status->data->data);
    }

    /** @param SignalDTO $request Restored socket request to the page host */
    public function dispatch(SignalDTO $request): void
    {
        $dispatch = Closure::bind(static function (self $worker, DaemonAgentMessageDTO $message): void {
            $worker->handleAgentMessage($message);
        }, null, WorkerManager::class);
        $id = $this->host->getId();
        ExecutionContext::run(new ExecutionFrame(agentId: $id, acceptKey: $request->data->acceptKey),
            fn () => $dispatch($this, new DaemonAgentMessageDTO($id, $request)));
    }

    /** @param RtSyncUpdatedSignalData $change Restored RT write of the connection owner */
    public function record(RtSyncUpdatedSignalData $change): void
    {
        $record = Closure::bind(static function (self $worker, RtSyncUpdatedSignalData $change): void {
            $worker->recordBrowserSourceChange($change);
        }, null, WorkerManager::class);
        $record($this, $change);
    }

    /** @return SignalRouter Same queue used by the handshake */
    protected function createSignalRouter(): SignalRouter
    {
        return Hilos::$sr;
    }

    /** @return AgentManager Page host already holding the session connections */
    protected function createAgentManager(): AgentManager
    {
        $manager = new class extends AgentManager {
            /**
             * @param string $agentType Requested agent
             * @param ?string $agentIndex Requested instance
             * @return AgentInterface No agent creation is expected
             */
            protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
            {
                throw new LogicException('The page host is already registered');
            }
        };
        $manager->addAgent($this->host->getId(), $this->host);

        return $manager;
    }

    /**
     * @param AgentInterface $agent Registered fixture host
     * @return PageSignalRouter Page handlers from the fixture topology
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        return new PageSignalRouter(new HilosPageFactory($agent, TabLanguageHandshakeTestHilos::class), new ActionRouteConfig());
    }
}
