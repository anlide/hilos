<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Demo\SolarSystemModel\Agents\SolarSystemModelAgent;
use Demo\SolarSystemModel\Constants\SolarSystemModelSignalConstants;
use Demo\SolarSystemModel\Runtime\View\Context\SolarSystemModelRtContext;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Session\DTO\BrowserEraseActionDTO;
use Hilos\Auth\Session\DTO\GuestLanguageChoiceActionDTO;
use Hilos\Auth\Session\DTO\SessionRotateSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Weekday;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\View\Collection\HilosSessionConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/**
 * A guest's language choice crosses the real sessions library and the stamped handshake (HIL-2299).
 *
 * Browser actions go through the production router and serialize at every agent hop. One guest
 * browser has two tabs beside a stranger's guest tab and a signed-in tab of a person. The Solar
 * System Model agent settles their connections, stamps handshakes and answers tracked actions.
 */
final class GuestLanguageChoiceIntegrationTest extends HilosSessionIntegrationTestCase
{
    use LoadsSolarSystemModel;
    use PersonAgentFrames;
    use SessionActionWireProof;

    private const int PERSON = 7;
    private const string TOKEN_GUEST = '0123456789abcdef0123456789abcdef';
    private const string TOKEN_STRANGER = 'aaaabbbbccccddddaaaabbbbccccdddd';
    private const string TOKEN_PERSON = 'fedcba9876543210fedcba9876543210';
    private const string TAB_A = 'guest-tab-a';
    private const string TAB_B = 'guest-tab-b';
    private const string TAB_STRANGER = 'guest-tab-stranger';
    private const string TAB_PERSON = 'guest-tab-person';
    private const string REFERENCE_OWNER = 'fixture_reference_owner';
    private const string SWITCHED_ON = 'Choose a language that is switched on.';
    private const string REGION_SWITCHED_ON = 'Choose a region of this language that is switched on.';

    private const array I18N_TABLES = [
        'hilos_language',
        'hilos_country',
        'hilos_locale',
        'hilos_language_name',
        'hilos_country_name',
    ];

    private GuestLanguageChoiceTestSessionsLibrary $sessions;
    private SolarSystemModelAgent $host;
    private ?SignalRouter $previousRouter = null;
    private ?RtContext $previousRuntime = null;
    private ?string $previousAppClass = null;
    private string|false $previousDefaultLanguage = false;

    private int $enId;
    private int $enLocaleId;
    private int $ruId;
    private int $ruLocaleId;
    private int $ruUaId;
    private int $deId;

    public function testLanguageChoiceWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE;
        $read = fn (WireContractCase $case, ?int $localeId) => $this->assertWireRequest(
            $case,
            $this->sessions,
            self::TAB_A,
            $action,
            GuestLanguageChoiceActionDTO::class,
            '1',
            [GuestLanguageChoiceActionDTO::languageId => 2, GuestLanguageChoiceActionDTO::localeId => $localeId],
        );
        WireContract::read('action/hilos_guest_language_choice.json')->prove([
            'choose-region' => fn (WireContractCase $case) => $read($case, 7),
            'choose-language-only' => fn (WireContractCase $case) => $read($case, null),
            'accepted' => fn (WireContractCase $case) => $case->assertSent($this->languageChoiceReply($this->ruId, $this->ruUaId)),
            'language-only-accepted' => fn (WireContractCase $case) => $case->assertSent($this->languageChoiceReply($this->ruId, null)),
            'unavailable-language' => fn (WireContractCase $case) => $case->assertSent($this->languageChoiceReply($this->deId, null)),
        ]);
    }

    public function testLanguageFromOneTabIsStoredAndMovesEveryTabOfThatBrowserOnly(): void
    {
        $this->choose(self::TAB_A, $this->ruId, null, 'guest-language', [
            'sessionToken' => self::TOKEN_STRANGER, 'acceptKey' => self::TAB_STRANGER, 'userId' => self::PERSON,
        ]);
        $this->assertStoredChoice(self::TOKEN_GUEST, $this->ruId, null);
        $this->assertStoredChoice(self::TOKEN_STRANGER, null, null);

        $frames = $this->carryFrames();

        self::assertCount(2, $this->framesNamed($frames, HilosSignalConstants::HILOS_SESSION_STATE));
        $this->assertGuestHandshakes($frames, [self::TAB_A, self::TAB_B], $this->ruId, null, $this->ruId, $this->ruLocaleId);
        $this->assertAnswered($frames, self::TAB_A, 'guest-language');
        $this->assertNothingReached($frames, self::TAB_STRANGER);
        $this->assertNothingReached($frames, self::TAB_PERSON);
    }

    public function testRegionIsStoredWithItsLanguageAndBecomesTheTabRegion(): void
    {
        $this->choose(self::TAB_B, $this->ruId, $this->ruUaId, 'guest-region');
        $this->assertStoredChoice(self::TOKEN_GUEST, $this->ruId, $this->ruUaId);

        $frames = $this->carryFrames();

        $this->assertGuestHandshakes($frames, [self::TAB_A, self::TAB_B], $this->ruId, $this->ruUaId, $this->ruId, $this->ruUaId);
        $this->assertAnswered($frames, self::TAB_B, 'guest-region');
    }

    public function testANewTabAndAReconnectOfTheBrowserOpenOnTheChoice(): void
    {
        $this->choose(self::TAB_A, $this->ruId, $this->ruUaId, 'before-new-tab');
        $this->carryFrames();

        $this->handshake('guest-tab-new', self::TOKEN_GUEST);
        $first = $this->framesFor($this->handshakeFrames($this->carryFrames()), 'guest-tab-new');
        self::assertCount(1, $first);
        $this->assertGuestFrame($first[0], $this->ruId, $this->ruUaId, $this->ruId, $this->ruUaId);

        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => Hilos::$rt->connections[self::TAB_A]->actions->unregister(),
        );
        $this->handshake(self::TAB_A, self::TOKEN_GUEST);
        $again = $this->framesFor($this->handshakeFrames($this->carryFrames()), self::TAB_A);
        self::assertCount(1, $again);
        $this->assertGuestFrame($again[0], $this->ruId, $this->ruUaId, $this->ruId, $this->ruUaId);
    }

    public function testTheSameChoiceAgainWritesNothingButIsRestatedAndAnswered(): void
    {
        $this->choose(self::TAB_A, $this->ruId, $this->ruUaId, 'first-press');
        self::assertCount(1, $this->languageWrites($this->carryFrames()), 'The first press writes the pair');
        $this->choose(self::TAB_A, $this->ruId, $this->ruUaId, 'second-press');
        $frames = $this->carryFrames();

        self::assertSame([], $this->languageWrites($frames), 'The same pair again must not be written');
        $this->assertStoredChoice(self::TOKEN_GUEST, $this->ruId, $this->ruUaId);
        $this->assertGuestHandshakes($frames, [self::TAB_A, self::TAB_B], $this->ruId, $this->ruUaId, $this->ruId, $this->ruUaId);
        $this->assertAnswered($frames, self::TAB_A, 'second-press');
    }

    /** @return iterable<string, array{string, string}> Choices nobody may make now, with the server's words */
    public static function unavailableChoices(): iterable
    {
        yield 'switched off language' => ['switched-off-language', self::SWITCHED_ON];
        yield 'nonexistent language' => ['nonexistent-language', self::SWITCHED_ON];
        yield 'region of another language' => ['foreign-region', self::REGION_SWITCHED_ON];
        yield 'switched off region' => ['switched-off-region', self::REGION_SWITCHED_ON];
        yield 'region of a switched off country' => ['switched-off-country', self::REGION_SWITCHED_ON];
    }

    /**
     * @param string $kind What makes the choice unavailable
     * @param string $refusal Words the pressing tab is refused with
     */
    #[DataProvider('unavailableChoices')]
    public function testAnUnavailableChoiceIsRefusedAndLeavesTheRowAndEveryTabAlone(string $kind, string $refusal): void
    {
        $this->choose(self::TAB_A, $this->enId, null, 'earlier-choice');
        $this->carryFrames();
        [$languageId, $localeId] = match ($kind) {
            'switched-off-language' => [$this->deId, null],
            'nonexistent-language' => [999999, null],
            'foreign-region' => [$this->ruId, $this->enLocaleId],
            'switched-off-region' => [$this->ruId, $this->ruRegion('by', countryOn: true, localeOn: false)],
            'switched-off-country' => [$this->ruId, $this->ruRegion('kz', countryOn: false, localeOn: true)],
        };
        $this->carryFrames();

        try {
            $this->choose(self::TAB_A, $languageId, $localeId, 'refused-choice');
            self::fail('An unavailable choice must be refused');
        } catch (ValidationException $refused) {
            self::assertSame($refusal, $refused->getMessage());
        }

        self::assertSame([], $this->carryFrames(), 'A refusal must not move any tab');
        $this->assertStoredChoice(self::TOKEN_GUEST, $this->enId, null);
    }

    public function testASignedInTabIsRefusedAndTheGuestPairOfItsRowIsNotWritten(): void
    {
        try {
            $this->choose(self::TAB_PERSON, $this->ruId, null, 'signed-in-choice');
            self::fail('A signed-in tab chooses the language for the account');
        } catch (ValidationException $refused) {
            self::assertSame(AbstractSessionsLibraryAgent::GUEST_LANGUAGE_SIGNED_IN_MESSAGE, $refused->getMessage());
        }

        self::assertSame([], $this->carryFrames());
        $this->assertStoredChoice(self::TOKEN_PERSON, null, null);
    }

    public function testAChoiceOnTheOnlyVisitIsActivityTheNeverReturnedSweepLeaves(): void
    {
        $farFuture = TimeHelper::nowMs() + 86_400_000;
        self::assertContains(self::TOKEN_GUEST, $this->neverReturnedTokens($farFuture));

        $this->choose(self::TAB_A, $this->ruId, null, 'only-visit');
        $this->carryFrames();

        Database::sql('SELECT `created_at`, `last_seen_at` FROM `hilos_session` WHERE `token` = ?', [self::TOKEN_GUEST]);
        $row = Database::row();
        self::assertNotNull($row);
        self::assertNotSame((int)$row['created_at'], (int)$row['last_seen_at']);
        self::assertNotContains(self::TOKEN_GUEST, $this->neverReturnedTokens($farFuture));
    }

    public function testAChoiceSwitchedOffSinceOpensOnTheDefaultAndIsStillHandedOverAsStored(): void
    {
        $this->choose(self::TAB_A, $this->ruId, $this->ruUaId, 'before-switch-off');
        $this->carryFrames();
        ExecutionContext::run(
            new ExecutionFrame(agentId: self::REFERENCE_OWNER),
            fn () => Hilos::$db->languages[$this->ruId]->actions->switchOff(),
        );

        $this->handshake(self::TAB_A, self::TOKEN_GUEST);
        $frames = $this->framesFor($this->handshakeFrames($this->carryFrames()), self::TAB_A);

        self::assertCount(1, $frames);
        $this->assertGuestFrame($frames[0], $this->ruId, $this->ruUaId, $this->enId, $this->enLocaleId);
        $this->assertStoredChoice(self::TOKEN_GUEST, $this->ruId, $this->ruUaId);
    }

    public function testErasingTheBrowserHandsItANewSessionWithoutTheChoice(): void
    {
        $this->choose(self::TAB_A, $this->ruId, $this->ruUaId, 'before-erase');
        $this->carryFrames();

        $request = null;
        WireContract::read('action/hilos_browser_erase.json')->prove([
            'request' => function (WireContractCase $case) use (&$request): void {
                $request = $case->json();
                $this->dispatchBrowserErase($request);
            },
            'success' => fn (WireContractCase $case) => $this->assertBrowserEraseSuccess($case),
            'refused' => function (WireContractCase $case) use (&$request): void {
                self::assertNotNull($request);
                ExecutionContext::run(
                    new ExecutionFrame(agentId: $this->host->getId()),
                    static fn () => Hilos::$rt->connections->actions->repointSessionToken(self::TAB_A, '', null),
                );
                self::assertNotNull(Hilos::$rt->connections[self::TAB_A]);
                self::assertSame('', Hilos::$rt->connections[self::TAB_A]->sessionToken);
                $this->carryFrames();

                $this->dispatchBrowserErase($request);
                $frames = $this->carryFrames();
                self::assertSame([], $this->framesNamed($frames, HilosSignalConstants::HILOS_SESSION_STATE));
                self::assertSame([], $this->framesNamed($frames, HilosSignalConstants::HILOS_SESSION_ROTATE));
                $answer = $this->assertBrowserEraseAnswer($case, $frames, SignalConstants::ACTION_ERROR);
                self::assertInstanceOf(PageActionErrorSignalData::class, $answer->data->data);
                self::assertSame('1', $answer->data->data->requestId);
                self::assertArrayNotHasKey(PageActionErrorSignalData::errorCode, $answer->data->data->toArray());
            },
        ]);
    }

    public function testASignedInTabIsHandedTheAccountChoiceAndNotTheGuestPairOfItsRow(): void
    {
        Database::sqlRun('UPDATE `hilos_session` SET `language_id` = ?, `locale_id` = NULL WHERE `token` = ?', [
            $this->deId, self::TOKEN_PERSON,
        ]);
        $this->asPerson(self::PERSON, fn () => Hilos::$db->users[self::PERSON]->actions->setLanguage($this->ruId, $this->ruUaId));
        $this->carryFrames();

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON);
        $frames = $this->framesFor($this->handshakeFrames($this->carryFrames()), self::TAB_PERSON);

        self::assertCount(1, $frames);
        $payload = $frames[0]->data->toArray();
        self::assertSame(self::PERSON, $payload['entities']['currentUser']['id']);
        self::assertSame(['languageId' => $this->ruId, 'localeId' => $this->ruUaId], $payload['data']['languageChoice']);
        self::assertSame($this->ruId, $payload['data']['tabLanguage']['languageId']);
        self::assertSame($this->ruUaId, $payload['data']['tabLanguage']['localeId']);
    }

    public function testAGuestWithoutAChoiceIsToldNullAndTheDefaultLanguage(): void
    {
        $this->handshake(self::TAB_A, self::TOKEN_GUEST);
        $frames = $this->framesFor($this->handshakeFrames($this->carryFrames()), self::TAB_A);

        self::assertCount(1, $frames);
        $this->assertGuestFrame($frames[0], null, null, $this->enId, $this->enLocaleId);
    }

    public function testAProjectWithoutI18nRefusesTheChoiceAndHandsOverNull(): void
    {
        Database::sqlRun('UPDATE `hilos_session` SET `language_id` = ? WHERE `token` = ?', [$this->ruId, self::TOKEN_GUEST]);
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, GuestLanguageChoiceWithoutI18nTestHilos::class);

        try {
            $this->choose(self::TAB_A, $this->ruId, null, 'without-i18n');
            self::fail('A project without I18N has no language choice');
        } catch (ValidationException $refused) {
            self::assertSame('Language choice is not available here.', $refused->getMessage());
        }
        self::assertSame([], $this->carryFrames());

        $this->handshake(self::TAB_A, self::TOKEN_GUEST);
        $frames = $this->framesFor($this->handshakeFrames($this->carryFrames()), self::TAB_A);
        self::assertCount(1, $frames);
        $payload = $frames[0]->data->toArray();
        self::assertArrayHasKey('languageChoice', $payload['data']);
        self::assertNull($payload['data']['languageChoice']);
        self::assertNull($payload['data']['tabLanguage']);
    }

    public function testAProjectWithoutI18nHandsASignedInTabNullOverTheStoredAccountChoice(): void
    {
        $this->asPerson(self::PERSON, fn () => Hilos::$db->users[self::PERSON]->actions->setLanguage($this->ruId, $this->ruUaId));
        $this->carryFrames();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, GuestLanguageChoiceWithoutI18nTestHilos::class);

        $this->handshake(self::TAB_PERSON, self::TOKEN_PERSON);
        $frames = $this->framesFor($this->handshakeFrames($this->carryFrames()), self::TAB_PERSON);

        self::assertCount(1, $frames);
        $payload = $frames[0]->data->toArray();
        self::assertSame(self::PERSON, $payload['entities']['currentUser']['id']);
        self::assertArrayHasKey('languageChoice', $payload['data']);
        self::assertNull($payload['data']['languageChoice']);
        self::assertNull($payload['data']['tabLanguage']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDefaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');

        self::runI18nStubs(down: true);
        self::runI18nStubs(down: false);

        $this->previousAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, GuestLanguageChoiceTestHilos::class);

        foreach ([HilosDbContext::languages, HilosDbContext::countries, HilosDbContext::locales] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::REFERENCE_OWNER);
        }
        $this->seedI18nReference();

        Database::sqlRun('INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, ?)', [self::PERSON, 'Language person']);
        Hilos::$db->sessions->actions->createAnonymous(self::TOKEN_GUEST);
        Hilos::$db->sessions->actions->createAnonymous(self::TOKEN_STRANGER);
        Hilos::$db->sessions->actions->createAnonymous(self::TOKEN_PERSON)->actions->bindUser(self::PERSON);
        $this->previousRouter = Hilos::$sr;
        $this->previousRuntime = Hilos::$rt;
        Hilos::$sr = new GuestLanguageChoiceTestRouter();
        Hilos::$rt = new SolarSystemModelRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        Hilos::$rt->declareProcessWideReads();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $this->sessions = new GuestLanguageChoiceTestSessionsLibrary();
        $this->host = new SolarSystemModelAgent();
        foreach ([$this->sessions, $this->host] as $agent) {
            OwnershipDeclaration::claimAll($agent);
        }
        ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()), static function (): void {
            foreach ([
                self::TAB_A => self::TOKEN_GUEST,
                self::TAB_B => self::TOKEN_GUEST,
                self::TAB_STRANGER => self::TOKEN_STRANGER,
                self::TAB_PERSON => self::TOKEN_PERSON,
            ] as $acceptKey => $token) {
                $session = Hilos::$db->sessions->findByToken($token);
                Hilos::$rt->connections->actions->register($acceptKey, $session->userId, $token, (int)$session->id);
            }
        });
        $this->carryFrames();
    }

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
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRuntime;

        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        self::runI18nStubs(down: true);

        if ($this->previousDefaultLanguage === false) {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        } else {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $this->previousDefaultLanguage);
        }

        parent::tearDown();
    }

    private function seedI18nReference(): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), function (): void {
            $en = Hilos::$db->languages->actions->create('en', 'English', false);
            $en->actions->switchOn();
            $this->enId = $en->id;
            $enLocale = Hilos::$db->locales->actions->create($en, null, self::formats());
            $enLocale->actions->switchOn();
            $this->enLocaleId = $enLocale->id;

            $ru = Hilos::$db->languages->actions->create('ru', 'Русский', false);
            $ru->actions->switchOn();
            $this->ruId = $ru->id;
            $ruLocale = Hilos::$db->locales->actions->create($ru, null, self::formats());
            $ruLocale->actions->switchOn();
            $this->ruLocaleId = $ruLocale->id;

            $ua = Hilos::$db->countries->actions->create('ua', '₴', 'UAH');
            $ua->actions->switchOn();
            $ruUa = Hilos::$db->locales->actions->create($ru, $ua, self::formats());
            $ruUa->actions->switchOn();
            $this->ruUaId = $ruUa->id;

            $this->deId = Hilos::$db->languages->actions->create('de', 'Deutsch', false)->id;
        });
    }

    /**
     * @param string $countryCode Country the new region of Russian belongs to
     * @param bool $countryOn Whether that country is switched on
     * @param bool $localeOn Whether the region itself is switched on
     * @return int Primary id of the new region
     */
    private function ruRegion(string $countryCode, bool $countryOn, bool $localeOn): int
    {
        return ExecutionContext::run(
            new ExecutionFrame(agentId: self::REFERENCE_OWNER),
            function () use ($countryCode, $countryOn, $localeOn): int {
                $country = Hilos::$db->countries->actions->create($countryCode, '¤', 'XXX');
                if ($countryOn) {
                    $country->actions->switchOn();
                }
                $locale = Hilos::$db->locales->actions->create(Hilos::$db->languages[$this->ruId], $country, self::formats());
                if ($localeOn) {
                    $locale->actions->switchOn();
                }

                return $locale->id;
            },
        );
    }

    private static function formats(): LocaleFormats
    {
        return new LocaleFormats(
            'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
            'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
        );
    }

    private static function runI18nStubs(bool $down): void
    {
        foreach ($down ? array_reverse(self::I18N_TABLES) : self::I18N_TABLES as $table) {
            $filename = $down ? "create_{$table}_down.sql" : "create_{$table}.sql";
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$filename}";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }

    private function handshake(string $acceptKey, string $token): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: $this->sessions->getId()), fn () => $this->sessions->onSignalHandshake(
            new WebSocketHandshakeSignalDTO(headers: [], acceptKey: $acceptKey, cookies: [], clientIp: null, sessionToken: $token),
            'test',
            'handshake',
        ));
    }

    /**
     * @param string $acceptKey Pressing tab
     * @param int $languageId Chosen language ID
     * @param ?int $localeId Chosen locale ID, or null
     * @param string $requestId Browser correlation key
     * @param array<string, mixed> $extra Untrusted payload fields the server must ignore
     */
    private function choose(string $acceptKey, int $languageId, ?int $localeId, string $requestId, array $extra = []): void
    {
        $action = WebSocketActionSignalDTO::fromArray(new WebSocketActionSignalDTO(
            $acceptKey,
            HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE,
            [
                GuestLanguageChoiceActionDTO::languageId => $languageId,
                GuestLanguageChoiceActionDTO::localeId => $localeId,
                ...$extra,
            ],
            $requestId,
        )->toArray());
        $signal = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::ACTION),
            new SignalName($action->action),
            $action,
        );
        $destination = $this->agentDestination($signal);
        self::assertSame($this->sessions::AGENT_TYPE, $destination->agentType);
        $dto = Hilos::$sr->createAgentActionPayloadDTO($action->action, $action->data, $destination->agentType);
        self::assertInstanceOf(GuestLanguageChoiceActionDTO::class, $dto);
        self::assertSame(
            [GuestLanguageChoiceActionDTO::languageId => $languageId, GuestLanguageChoiceActionDTO::localeId => $localeId],
            $dto->toArray(),
        );
        $this->dispatch($acceptKey, $action->action, $dto, $requestId);
    }

    /** @param string $json Browser request from the shared sample */
    private function dispatchBrowserErase(string $json): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = self::TAB_A;
        $client->acceptedActions = array_keys($this->sessions::AGENT_ACTIONS);
        $client->acceptJson($json);

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        $request = $signal->data;
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
        self::assertSame(self::TAB_A, $request->acceptKey);
        self::assertSame(HilosSignalConstants::HILOS_BROWSER_ERASE, $request->action);
        self::assertSame('1', $request->requestId);
        self::assertSame([], $request->data);

        $destination = $this->agentDestination($signal);
        self::assertSame($this->sessions::AGENT_TYPE, $destination->agentType);
        self::assertInstanceOf(
            BrowserEraseActionDTO::class,
            Hilos::$sr->createAgentActionPayloadDTO($request->action, $request->data, $destination->agentType),
        );
        $router = new PageSignalRouter(new HilosPageFactory($this->sessions, GuestLanguageChoiceTestHilos::class), new ActionRouteConfig());
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->sessions->getId()),
            static fn () => $router->dispatchAction($request, SignalSource::describe($signal->signalSource)),
        );
    }

    /** @param WireContractCase $case Success to compare with the answer emitted after the new session */
    private function assertBrowserEraseSuccess(WireContractCase $case): void
    {
        $frames = $this->carryFrames();

        $states = $this->framesNamed($frames, HilosSignalConstants::HILOS_SESSION_STATE);
        self::assertCount(1, $states);
        self::assertInstanceOf(AgentSignalData::class, $states[0]->data);
        $state = $states[0]->data->data;
        self::assertInstanceOf(SessionStateSignalData::class, $state);
        self::assertNotNull($state->rotationTicket);
        self::assertNotSame(self::TOKEN_GUEST, $state->sessionToken);
        $this->assertStoredChoice($state->sessionToken, null, null);
        $session = Hilos::$db->sessions->findByToken($state->sessionToken);
        self::assertNotNull($session);
        $connection = Hilos::$rt->connections[self::TAB_A];
        self::assertNotNull($connection);
        self::assertSame((int) $session->id, $state->sessionId);
        self::assertSame($state->sessionToken, $connection->sessionToken);
        self::assertSame($state->sessionId, $connection->sessionId);
        self::assertNull($connection->userId);

        $erased = $this->framesFor($this->handshakeFrames($frames), self::TAB_A);
        self::assertCount(1, $erased);
        $this->assertGuestFrame($erased[0], null, null, $this->enId, $this->enLocaleId);

        $answer = $this->assertBrowserEraseAnswer($case, $frames, SignalConstants::ACTION_SUCCESS);
        $handover = $this->framesNamed($frames, HilosSignalConstants::HILOS_SESSION_ROTATE);
        self::assertCount(1, $handover);
        self::assertSame(SignalTypeConstants::WS_USER, $handover[0]->signalType->getType());
        self::assertInstanceOf(WebSocketSignalData::class, $handover[0]->data);
        self::assertSame(self::TAB_A, $handover[0]->data->targetAcceptKey);
        self::assertInstanceOf(SessionRotateSignalData::class, $handover[0]->data->data);
        self::assertSame($state->rotationTicket, $handover[0]->data->data->ticket);

        $handshakes = $this->framesNamed($frames, SolarSystemModelSignalConstants::HANDSHAKE_RESPONSE);
        self::assertCount(1, $handshakes);

        $rebindings = array_filter(
            $frames,
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === SignalConstants::RT_SYNC_UPDATED
                && $signal->data instanceof RtSyncUpdatedSignalData
                && $signal->data->collectionKey === SolarSystemModelRtContext::connections
                && $signal->data->stateId === self::TAB_A
                && array_key_exists(HilosSessionConnection::sessionToken, $signal->data->row),
        );
        self::assertCount(1, $rebindings, 'The erased tab must publish one session reassignment');
        $rebindIndex = array_key_first($rebindings);
        $rebindRow = $rebindings[$rebindIndex]->data->row;
        self::assertSame($state->sessionToken, $rebindRow[HilosSessionConnection::sessionToken]);
        self::assertArrayHasKey(HilosSessionConnection::sessionId, $rebindRow);
        self::assertSame($state->sessionId, $rebindRow[HilosSessionConnection::sessionId]);

        $rotationIndex = array_search($handover[0], $frames, true);
        self::assertGreaterThan(array_search($handshakes[0], $frames, true), $rotationIndex);
        self::assertGreaterThan($rebindIndex, $rotationIndex, 'The tab must change sessions before it receives the rotation ticket');
        self::assertGreaterThan($rotationIndex, array_search($answer, $frames, true));
    }

    /**
     * @param WireContractCase $case Expected server answer
     * @param list<SignalDTO> $frames Observed queue
     * @param string $name Expected answer signal name
     * @return SignalDTO The only answer emitted
     */
    private function assertBrowserEraseAnswer(WireContractCase $case, array $frames, string $name): SignalDTO
    {
        $answers = array_values(array_filter(
            $frames,
            static fn (SignalDTO $signal): bool => in_array(
                $signal->signalName->getName(),
                [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR],
                true,
            ),
        ));
        self::assertCount(1, $answers);
        self::assertSame($name, $answers[0]->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $answers[0]->data);
        self::assertSame(self::TAB_A, $answers[0]->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($answers[0]));

        return $answers[0];
    }

    /**
     * @param string $acceptKey Pressing tab
     * @param string $action Library action name
     * @param ActionPayloadDTO $dto Parsed payload
     * @param string $requestId Browser correlation key
     */
    private function dispatch(string $acceptKey, string $action, ActionPayloadDTO $dto, string $requestId): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->sessions->getId(), acceptKey: $acceptKey),
            function () use ($acceptKey, $action, $dto, $requestId): void {
                $this->sessions->beginActionDispatch($requestId);
                try {
                    self::assertNull($this->sessions->onAgentAction($acceptKey, $action, $dto));
                    self::assertTrue($this->sessions->actionReplyDeferred(), 'The answer must leave behind the handshakes');
                } finally {
                    $this->sessions->endActionDispatch();
                }
            },
        );
    }

    /**
     * @param int $languageId Language in the seeded catalog
     * @param ?int $localeId Chosen region, or null for a language-only choice
     * @return string The resulting action reply
     */
    private function languageChoiceReply(int $languageId, ?int $localeId): string
    {
        return $this->choiceReplyFrame($this->sessions, new WebSocketActionSignalDTO(
            self::TAB_A,
            HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE,
            [GuestLanguageChoiceActionDTO::languageId => $languageId, GuestLanguageChoiceActionDTO::localeId => $localeId],
            '1',
        ));
    }

    /** @return list<SignalDTO> All frames observed, including the real intermediate hops */
    private function carryFrames(): array
    {
        $frames = [];
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $frame = $queued->toArray();
            $signal = SignalDTO::fromArray($frame);
            $frames[] = $queued;
            if ($signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL) {
                continue;
            }
            $destination = $this->agentDestination($signal);
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            $agent = match ($destination->agentType) {
                GuestLanguageChoiceTestSessionsLibrary::AGENT_TYPE => $this->sessions,
                SolarSystemModelAgent::AGENT_TYPE => $this->host,
                default => self::fail('Unexpected destination: ' . $destination->agentType),
            };
            $name = $signal->signalName->getName();
            $payload = $signal->data;
            if ($name === HilosSignalConstants::HILOS_SESSION_STATE) {
                self::assertSame($agent->getType(), $destination->agentType, "Recipient type for {$name}");
                self::assertSame($agent->getIndex(), $destination->agentIndex, "Recipient index for {$name}");
                // Let the registered signal name select the inner DTO.
                $envelope = $frame[SignalDTO::FIELD_DATA];
                unset($envelope[SignalPayloadConstants::FIELD_DATA_TYPE]);
                $payload = Hilos::$sr->createAgentSignalPayloadDTO($name, AgentSignalData::fromArray($envelope));
            }
            ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static fn () => $agent->onSignalAgent(
                $payload,
                SignalSource::describe($signal->signalSource),
                $name,
            ));
        }

        return $frames;
    }

    private function agentDestination(SignalDTO $signal): AgentDestination
    {
        $destinations = Hilos::$sr->getDestinations($signal);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);

        return $destinations[0];
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param string $name Frame name
     * @return list<SignalDTO> Matching frames, in delivery order
     */
    private function framesNamed(array $frames, string $name): array
    {
        return array_values(array_filter($frames, static fn (SignalDTO $signal): bool => $signal->signalName->getName() === $name));
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @return list<WebSocketSignalData> Actual stamped handshake replies
     */
    private function handshakeFrames(array $frames): array
    {
        $handshakes = [];
        foreach ($this->framesNamed($frames, SolarSystemModelSignalConstants::HANDSHAKE_RESPONSE) as $signal) {
            self::assertSame(SignalTypeConstants::WS_USER, $signal->signalType->getType());
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertInstanceOf(HandshakeResponseSignalData::class, $signal->data->data);
            $handshakes[] = $signal->data;
        }

        return $handshakes;
    }

    /**
     * @param list<WebSocketSignalData> $handshakes Stamped handshake replies
     * @param string $acceptKey Tab whose replies are kept
     * @return list<WebSocketSignalData> Replies to that tab
     */
    private function framesFor(array $handshakes, string $acceptKey): array
    {
        return array_values(array_filter(
            $handshakes,
            static fn (WebSocketSignalData $frame): bool => $frame->targetAcceptKey === $acceptKey,
        ));
    }

    /**
     * The library sends two frames after a choice - the other tabs without an answer, the pressing one
     * with it - and the host widens each frame to every live tab of the session it knows
     * ({@see HilosSessionConnections::acceptKeysForSessionFrame()}), so each tab is told twice.
     *
     * @param list<SignalDTO> $frames Observed queue
     * @param list<string> $keys Tabs that must each get exactly two replies
     * @param ?int $languageId Choice expected in data.languageChoice
     * @param ?int $localeId Choice expected in data.languageChoice
     * @param int $tabLanguageId Language expected in data.tabLanguage
     * @param ?int $tabLocaleId Locale expected in data.tabLanguage
     */
    private function assertGuestHandshakes(
        array $frames,
        array $keys,
        ?int $languageId,
        ?int $localeId,
        int $tabLanguageId,
        ?int $tabLocaleId,
    ): void {
        $handshakes = $this->handshakeFrames($frames);
        $delivered = [];
        foreach ($handshakes as $frame) {
            $this->assertGuestFrame($frame, $languageId, $localeId, $tabLanguageId, $tabLocaleId);
            $delivered[] = $frame->targetAcceptKey;
        }
        sort($delivered);
        $expected = [...$keys, ...$keys];
        sort($expected);
        self::assertSame($expected, $delivered);
    }

    /**
     * @param WebSocketSignalData $frame Stamped handshake reply to a guest tab
     * @param ?int $languageId Choice expected in data.languageChoice, null for none
     * @param ?int $localeId Choice expected in data.languageChoice
     * @param int $tabLanguageId Language expected in data.tabLanguage
     * @param ?int $tabLocaleId Locale expected in data.tabLanguage
     */
    private function assertGuestFrame(
        WebSocketSignalData $frame,
        ?int $languageId,
        ?int $localeId,
        int $tabLanguageId,
        ?int $tabLocaleId,
    ): void {
        $payload = $frame->data->toArray();
        self::assertNull($payload['entities']['currentUser']);
        self::assertArrayHasKey('languageChoice', $payload['data']);
        self::assertSame(
            $languageId === null ? null : ['languageId' => $languageId, 'localeId' => $localeId],
            $payload['data']['languageChoice'],
        );
        self::assertNotNull($payload['data']['tabLanguage']);
        self::assertSame($tabLanguageId, $payload['data']['tabLanguage']['languageId']);
        self::assertSame($tabLocaleId, $payload['data']['tabLanguage']['localeId']);
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param string $acceptKey Tab that pressed
     * @param string $requestId Request that must be answered, without words
     */
    private function assertAnswered(array $frames, string $acceptKey, string $requestId): void
    {
        $answers = $this->framesNamed($frames, SignalConstants::ACTION_SUCCESS);
        self::assertCount(1, $answers);
        self::assertSame($acceptKey, $answers[0]->data->targetAcceptKey);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $answers[0]->data->data);
        self::assertSame($requestId, $answers[0]->data->data->requestId);
        self::assertSame(HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE, $answers[0]->data->data->action);
        self::assertNull($answers[0]->data->data->message);
        self::assertNull($answers[0]->data->data->reply);
        $lastHandshake = max(array_keys(array_filter(
            $frames,
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === SolarSystemModelSignalConstants::HANDSHAKE_RESPONSE,
        )));
        self::assertGreaterThan($lastHandshake, array_search($answers[0], $frames, true));
        self::assertSame([], $this->framesNamed($frames, SignalConstants::ACTION_ERROR));
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param string $acceptKey Tab that must hear nothing
     */
    private function assertNothingReached(array $frames, string $acceptKey): void
    {
        foreach ($frames as $signal) {
            if ($signal->data instanceof WebSocketSignalData) {
                self::assertNotSame($acceptKey, $signal->data->targetAcceptKey);
            }
        }
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @return list<SignalDTO> Database announcements of a session row whose language pair changed
     */
    private function languageWrites(array $frames): array
    {
        return array_values(array_filter(
            $this->framesNamed($frames, 'db_sync_updated'),
            static fn (SignalDTO $signal): bool => $signal->data instanceof DbSyncUpdatedSignalData
                && array_key_exists('language_id', $signal->data->row),
        ));
    }

    private function assertStoredChoice(string $token, ?int $languageId, ?int $localeId): void
    {
        Database::sql('SELECT `language_id`, `locale_id` FROM `hilos_session` WHERE `token` = ?', [$token]);
        $row = Database::row();
        self::assertNotNull($row);
        self::assertSame($languageId, $row['language_id'] === null ? null : (int)$row['language_id']);
        self::assertSame($localeId, $row['locale_id'] === null ? null : (int)$row['locale_id']);
    }

    /**
     * @param int $cutoffMs Latest first-handshake moment the sweep would take
     * @return list<string> Tokens of the rows the never-returned sweep would remove
     */
    private function neverReturnedTokens(int $cutoffMs): array
    {
        $tokens = [];
        foreach (Hilos::$db->sessions->findNeverReturned($cutoffMs, 100) as $session) {
            $tokens[] = $session->token;
        }

        return $tokens;
    }
}

/** Production sessions-library action, handshake and restatement handlers. */
final class GuestLanguageChoiceTestSessionsLibrary extends AbstractSessionsLibraryAgent
{
    public const string AGENT_TYPE = 'guest_language_test_sessions';
}

/** Production users library, present for the person agent the account choice is written through. */
final class GuestLanguageChoiceTestUsersLibrary extends AbstractUsersLibraryAgent
{
    public const string AGENT_TYPE = 'guest_language_test_users';
}

/** Fixture registry retains the inherited production action declarations. */
abstract class GuestLanguageChoiceTestHilos extends Hilos
{
    public const array FEATURES = [HilosFeature::I18N];

    public const array AGENTS = [
        GuestLanguageChoiceTestUsersLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => GuestLanguageChoiceTestUsersLibrary::class],
        GuestLanguageChoiceTestSessionsLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => GuestLanguageChoiceTestSessionsLibrary::class],
        IntegrationUserAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => IntegrationUserAgent::class,
            AgentRegistryKey::INDEXED => true,
        ],
        SolarSystemModelAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => SolarSystemModelAgent::class],
    ];
}

/** The same fixture project with the I18N feature off. */
abstract class GuestLanguageChoiceWithoutI18nTestHilos extends GuestLanguageChoiceTestHilos
{
    public const array FEATURES = [];
}

/** Uses ordinary topology resolution against the fixture project registry. */
final class GuestLanguageChoiceTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture topology owner */
    protected function hilosClass(): string
    {
        return GuestLanguageChoiceTestHilos::class;
    }
}
