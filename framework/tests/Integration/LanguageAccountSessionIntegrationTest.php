<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Generator;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\DTO\LanguageChoiceActionDTO;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\Definition\I18nFeature;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\DTO\TabLadderInputs;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Weekday;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections as StateSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection as StateSessionConnection;
use Hilos\Runtime\State\Item\HilosUsedStringGroup;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\HilosSessionConnectionsActions;
use Hilos\Runtime\View\Actions\Item\HilosConnectionActions;
use Hilos\Runtime\View\Collection\HilosSessionConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosSessionConnection;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\DTO\UserLanguageWriteDoneSignalData;
use Hilos\Users\DTO\UserLanguageWriteSignalData;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

require_once __DIR__ . '/TranslationDeliveryFixture.php';

/**
 * Account language choices cross the real owner, sessions library and stamped handshake (HIL-2298).
 *
 * Browser actions and internal handover asks use the production router and serialize at every agent hop.
 * Two tokens of one person have three sockets beside a stranger. The fixture host builds identity
 * from the database and uses the real handshake stamps.
 */
final class LanguageAccountSessionIntegrationTest extends HilosSessionIntegrationTestCase
{
    use PersonAgentFrames;
    use SessionActionWireProof;

    private const int PERSON = 7;
    private const int STRANGER = 9;
    private const string TOKEN_A = '0123456789abcdef0123456789abcdef';
    private const string TOKEN_B = 'fedcba9876543210fedcba9876543210';
    private const string TOKEN_STRANGER = 'aaaabbbbccccddddaaaabbbbccccdddd';
    private const string TAB_A = 'language-tab-a';
    private const string TAB_B = 'language-tab-b';
    private const string TAB_C = 'language-tab-c';
    private const string TAB_STRANGER = 'language-tab-stranger';
    private const string HANDOVER_ACTION = 'fixture_language_handover';
    private const string REFERENCE_OWNER = 'fixture_reference_owner';

    private const array I18N_TABLES = [
        'hilos_language',
        'hilos_country',
        'hilos_locale',
        'hilos_language_name',
        'hilos_country_name',
    ];

    private LanguageAccountSessionTestUsersLibrary $users;
    private LanguageAccountSessionTestSessionsLibrary $sessions;
    private LanguageAccountSessionTestHost $host;
    private ?SignalRouter $previousRouter = null;
    private ?RtContext $previousRuntime = null;
    private ?string $previousAppClass = null;
    private string|false $previousDefaultLanguage = false;

    private int $enId;
    private int $enLocaleId;
    private int $ruId;
    private int $ruLocaleId;
    private int $uaCountryId;
    private int $ruUaId;
    private int $deId;

    /** @return iterable<string, array{?int, ?int, int, ?int}> Stored personal choices and expected tab languages */
    public static function storedLanguages(): iterable
    {
        yield 'chosen with variant' => [2, 3, 2, 3];
        yield 'chosen without variant' => [2, null, 2, 2];
        yield 'default without choice' => [null, null, 1, 1];
    }

    /**
     * @param ?int $languageOffset 1 for en, 2 for ru, null for none
     * @param ?int $localeOffset 1 for en countryless, 2 for ru countryless, 3 for ru-UA, null for none
     * @param int $tabLanguageOffset Expected tab language offset
     * @param ?int $tabLocaleOffset Expected tab locale offset
     */
    #[DataProvider('storedLanguages')]
    public function testInitialNewAndResumedConnectionsCarryChoiceAndTabLanguage(
        ?int $languageOffset,
        ?int $localeOffset,
        int $tabLanguageOffset,
        ?int $tabLocaleOffset,
    ): void {
        $languageId = $this->resolveLanguageOffset($languageOffset);
        $localeId = $this->resolveLocaleOffset($localeOffset);
        $tabLanguageId = $this->resolveLanguageOffset($tabLanguageOffset);
        $tabLocaleId = $this->resolveLocaleOffset($tabLocaleOffset);

        if ($languageId !== null) {
            $this->asPerson(self::PERSON, fn () => Hilos::$db->users[self::PERSON]->actions->setLanguage($languageId, $localeId));
        }

        $this->handshake(self::TAB_A, self::TOKEN_A);
        $this->handshake(self::TAB_C, self::TOKEN_B);
        $this->assertHandshakeLanguage($this->carryFrames(), $languageId, $localeId, $tabLanguageId, $tabLocaleId);

        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => Hilos::$rt->languageConnections[self::TAB_A]->actions->unregister(),
        );
        $this->carryFrames();
        $this->handshake(self::TAB_A, self::TOKEN_A);
        $this->assertHandshakeLanguage($this->carryFrames(), $languageId, $localeId, $tabLanguageId, $tabLocaleId, [self::TAB_A, self::TAB_B]);

        $this->handshake('language-new-tab', self::TOKEN_B);
        $this->assertHandshakeLanguage(
            $this->carryFrames(),
            $languageId,
            $localeId,
            $tabLanguageId,
            $tabLocaleId,
            [self::TAB_C, 'language-new-tab'],
        );
    }

    public function testLanguageChoiceWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_LANGUAGE_CHOICE;
        $read = fn (WireContractCase $case, ?int $localeId) => $this->assertWireRequest(
            $case,
            $this->users,
            self::TAB_A,
            $action,
            LanguageChoiceActionDTO::class,
            '1',
            [LanguageChoiceActionDTO::languageId => 2, LanguageChoiceActionDTO::localeId => $localeId],
        );
        WireContract::read('action/hilos_language_choice.json')->prove([
            'choose-region' => fn (WireContractCase $case) => $read($case, 7),
            'choose-language-only' => fn (WireContractCase $case) => $read($case, null),
            'accepted' => fn (WireContractCase $case) => $case->assertSent($this->languageChoiceReply($this->ruId, $this->ruUaId)),
            'language-only-accepted' => fn (WireContractCase $case) => $case->assertSent($this->languageChoiceReply($this->ruId, null)),
            'unavailable-language' => fn (WireContractCase $case) => $case->assertSent($this->languageChoiceReply($this->deId, null)),
        ]);
    }

    /** Each session keeps its own page and its original layout admission when the account changes language. */
    public function testAccountChoiceDeliversEachOpenPageAndLayoutOnlyToTheOwnersTabs(): void
    {
        $consumer = SourceConsumer::feature(HilosUsedStringGroup::RT_COLLECTION);
        $newReader = SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT) === [];
        new I18nFeature()->mount(Hilos::$rt);
        Hilos::$rt->bindStateCollectionNames();
        $library = new I18nLibraryAgent();
        OwnershipDeclaration::claimRt($library::class, $library->getId());
        $delivery = new TranslationDeliveryFixture($library);
        $pages = [
            self::TAB_A => HilosPageConstants::HILOS_USERS,
            self::TAB_B => HilosPageConstants::HILOS_USERS,
            self::TAB_C => HilosPageConstants::HILOS_PROFILE,
            self::TAB_STRANGER => HilosPageConstants::HILOS_PROFILE,
        ];
        try {
            // Session B has already accepted an earlier decision. Copying A's number to it would be observable.
            ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()), function (): void {
                $tabs = Hilos::$rt->languageConnections;
                self::assertSame(1, $tabs->actions->setTabLanguage(
                    self::TAB_C, TabLadderInputs::fromRow($tabs[self::TAB_C]), $this->ruId, $this->ruUaId,
                ));
            });
            $this->carryFrames();
            foreach ([self::TAB_A => self::TOKEN_A, self::TAB_C => self::TOKEN_B, self::TAB_STRANGER => self::TOKEN_STRANGER] as $key => $token) {
                $this->handshake($key, $token);
                foreach ($this->carryFrames() as $queued) {
                    $signal = SignalDTO::fromArray($queued->toArray());
                    if ($signal->data instanceof RtSyncUpdatedSignalData) {
                        ExecutionContext::run(new ExecutionFrame(agentId: $this->sessions->getId()), fn () =>
                            $this->sessions->onSignalRtSyncUpdated($signal->data, SignalSource::RT, SignalConstants::RT_SYNC_UPDATED));
                    }
                    if ($signal->data instanceof WebSocketSignalData && $signal->data->data instanceof HandshakeResponseSignalData) {
                        $delivery->sockets->open($signal->data->targetAcceptKey);
                        $delivery->send($signal);
                    }
                }
            }
            $joins = $openings = [];
            foreach ($pages as $key => $page) {
                $delivery->send(...$delivery->open($key, $page));
                $openings[$key] = Hilos::$sr->pageSubscription($key);
                $answer = $delivery->startJoin($key, TranslationDeliveryFixture::LAYOUT)();
                $joins[$key] = $answer->meta[SignalDTO::GROUP_OPERATION_ID];
                $delivery->send($answer);
                $first = $delivery->read($key);
                self::assertCount(3, $first);
                $initial = $key === self::TAB_C ? 2 : 1;
                self::assertSame($initial, $first[LanguageAccountSessionTestHost::HANDSHAKE_RESPONSE]['data']['translationRevision']);
                self::assertSame($page, $first['page_response']['page']);
                self::assertSame($initial, $first['page_response']['translationRevision']);
                self::assertSame($initial, $first['group_response']['translationRevision']);
                self::assertSame('en', $first['page_response']['payload']['data']['pageTranslations']['strings'][0]['tag']);
                self::assertSame('Sign out', $first['group_response']['payload']['strings'][0]['text']);
            }
            $this->submitPick(self::TAB_A, $this->ruId, null, 'choose-russian');
            $events = $this->carryFrames();
            $this->assertStoredLanguage($this->ruId, null);
            $this->assertHandshakeLanguage($events, $this->ruId, null, $this->ruId, $this->ruLocaleId);
            self::assertCount(2, $this->framesNamed($events, HilosSignalConstants::HILOS_SESSION_STATE));
            foreach ($events as $event) {
                if ($event->data instanceof WebSocketSignalData) {
                    self::assertNotSame(self::TAB_STRANGER, $event->data->targetAcceptKey);
                }
            }
            $answers = $delivery->responses($events);
            self::assertCount(6, $answers);
            $delivery->send(...$answers);
            foreach ($pages as $key => $page) {
                $frames = $delivery->read($key);
                $join = $delivery->membership($key, TranslationDeliveryFixture::LAYOUT, $joins[$key]);
                self::assertSame($openings[$key], Hilos::$sr->pageSubscription($key));
                if ($key === self::TAB_STRANGER) {
                    self::assertSame([], $frames);
                    self::assertSame(1, TabTranslationDecision::capture($key)->revision);
                    self::assertSame(1, $openings[$key]->translationRevision);
                    self::assertNull($join->translations->requestedRevision);
                    self::assertSame(1, $join->translations->queuedRevision);
                    self::assertSame(1, $join->translations->deliveredRevision);
                    continue;
                }
                self::assertCount(3, $frames);
                $revision = $frames[LanguageAccountSessionTestHost::HANDSHAKE_RESPONSE]['data']['translationRevision'];
                self::assertSame($key === self::TAB_C ? 3 : 2, $revision);
                self::assertSame($revision, TabTranslationDecision::capture($key)->revision);
                self::assertSame($revision, $join->translations->deliveredRevision);
                self::assertSame($revision, $openings[$key]->translationRevision);
                self::assertSame($revision, $frames['page_response']['translationRevision']);
                self::assertSame(1, $frames['page_response']['translationOpening']);
                self::assertSame($page, $frames['page_response']['page']);
                $data = $frames['page_response']['payload']['data'];
                $directory = $page === HilosPageConstants::HILOS_USERS;
                $label = $directory ? 'Пользователи' : 'Профиль';
                self::assertSame($label, $data['pageLabel']);
                self::assertSame($directory ? [
                    ['page' => HilosPageConstants::HILOS_DASHBOARD, 'label' => 'Hilos'],
                    ['page' => $page, 'label' => $label],
                ] : [['page' => $page, 'label' => $label]], $data['pageBreadcrumb']);
                self::assertSame([
                    'strings' => [[
                        'key' => $directory ? 'search_placeholder' : 'profile_heading',
                        'tag' => 'ru', 'params' => [], 'number' => null, 'text' => $directory ? 'Поиск пользователей…' : 'Мой аккаунт',
                    ]],
                    'nouns' => $directory ? [[
                        'key' => 'session', 'tag' => 'ru', 'title' => 'Сессии',
                        'forms' => ['one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий'],
                    ]] : [],
                ], $data['pageTranslations']);
                self::assertSame([
                    'group' => 'hilos_strings:layout', 'translationRevision' => $revision,
                    'payload' => ['strings' => [
                        ['key' => 'menu_logout', 'tag' => 'ru', 'params' => [], 'number' => null, 'text' => 'Выйти'],
                        ['key' => 'tab_overview', 'tag' => 'ru', 'params' => [], 'number' => null, 'text' => 'Обзор'],
                    ]],
                ], $frames['group_response']);
            }
            self::assertSame([], $delivery->refreshes());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $delivery->close();
            RtTruthSourceRegistry::unregisterAgent($library->getId());
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($library->getId()));
            if ($newReader) {
                SourceInterestRegistry::releaseConsumer($consumer);
            }
        }
    }

    public function testVariantChoiceFromSessionARestatesAllTabsOfBothSessions(): void
    {
        $this->submitPick(self::TAB_A, $this->ruId, $this->ruUaId, 'variant-choice', [
            'userId' => self::STRANGER, 'acceptKey' => self::TAB_STRANGER, 'sessionToken' => self::TOKEN_STRANGER,
        ]);
        $this->assertStoredLanguage(null, null);

        $frames = $this->carryFrames();

        $asks = $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE);
        self::assertCount(1, $asks);
        self::assertInstanceOf(UserLanguageWriteSignalData::class, $asks[0]->data->data);
        $ask = $asks[0]->data->data;
        self::assertSame(self::PERSON, $ask->userId);
        self::assertSame($this->ruId, $ask->languageId);
        self::assertSame($this->ruUaId, $ask->localeId);
        self::assertSame(self::TAB_A, $ask->acceptKey);
        self::assertSame('variant-choice', $ask->requestId);
        self::assertSame(HilosSignalConstants::HILOS_LANGUAGE_CHOICE, $ask->action);
        self::assertSame(HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE, $ask->replySignal);
        self::assertNull($ask->successMessage);

        self::assertCount(1, $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE));
        self::assertCount(2, $this->framesNamed($frames, HilosSignalConstants::HILOS_SESSION_STATE));
        $this->assertHandshakeLanguage($frames, $this->ruId, $this->ruUaId, $this->ruId, $this->ruUaId);

        $answers = $this->framesNamed($frames, SignalConstants::ACTION_SUCCESS);
        self::assertCount(1, $answers);
        self::assertSame(self::TAB_A, $answers[0]->data->targetAcceptKey);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $answers[0]->data->data);
        self::assertSame('success', $answers[0]->data->data->getEnvelopeOutcome());
        self::assertSame('variant-choice', $answers[0]->data->data->getEnvelopeRequestId());
        self::assertSame(HilosSignalConstants::HILOS_LANGUAGE_CHOICE, $answers[0]->data->data->action);
        self::assertSame('variant-choice', $answers[0]->data->data->requestId);
        self::assertNull($answers[0]->data->data->message);
        self::assertNull($answers[0]->data->data->reply);

        $done = $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE);
        self::assertCount(1, $done);
        self::assertNull($done[0]->data->data->error);
        self::assertEquals($ask, $done[0]->data->data->ask);
        self::assertLessThan(array_search($answers[0], $frames, true), array_search($done[0], $frames, true));
        self::assertSame([], $this->framesNamed($frames, SignalConstants::ACTION_ERROR));
        $this->assertStoredLanguage($this->ruId, $this->ruUaId);

        foreach ($frames as $signal) {
            if ($signal->data instanceof WebSocketSignalData) {
                self::assertNotSame(self::TAB_STRANGER, $signal->data->targetAcceptKey);
            }
        }
    }

    public function testLanguageWithoutVariantClearsLocaleIdAndTakesCountrylessLocale(): void
    {
        $this->asPerson(self::PERSON, fn () => Hilos::$db->users[self::PERSON]->actions->setLanguage($this->ruId, $this->ruUaId));
        $this->carryFrames();

        $this->submitPick(self::TAB_A, $this->ruId, null, 'no-variant');
        $this->assertStoredLanguage($this->ruId, $this->ruUaId);

        $frames = $this->carryFrames();

        self::assertCount(1, $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE));
        self::assertCount(1, $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE));
        $this->assertHandshakeLanguage($frames, $this->ruId, null, $this->ruId, $this->ruLocaleId);

        $answers = $this->framesNamed($frames, SignalConstants::ACTION_SUCCESS);
        self::assertCount(1, $answers);
        self::assertSame(self::TAB_A, $answers[0]->data->targetAcceptKey);
        $this->assertStoredLanguage($this->ruId, null);
    }

    public function testRepeatChoiceDoesNotWriteRowButRestatesAndSucceeds(): void
    {
        $this->asPerson(self::PERSON, fn () => Hilos::$db->users[self::PERSON]->actions->setLanguage($this->ruId, $this->ruUaId));
        $this->carryFrames();

        $this->submitPick(self::TAB_A, $this->ruId, $this->ruUaId, 'repeat-choice');

        $frames = $this->carryFrames();

        self::assertCount(1, $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE));
        $this->assertHandshakeLanguage($frames, $this->ruId, $this->ruUaId, $this->ruId, $this->ruUaId);
        $answers = $this->framesNamed($frames, SignalConstants::ACTION_SUCCESS);
        self::assertCount(1, $answers);
        self::assertSame(self::TAB_A, $answers[0]->data->targetAcceptKey);
        $done = $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE);
        self::assertCount(1, $done);
        self::assertNull($done[0]->data->data->error);
        $this->assertStoredLanguage($this->ruId, $this->ruUaId);
    }

    /** @return iterable<string, array{int, ?int, string}> Invalid language choices and expected refusals */
    public static function invalidLanguagePicks(): iterable
    {
        yield 'switched off language' => [3, null, 'Choose a language that is switched on.'];
        yield 'nonexistent language' => [999999, null, 'Choose a language that is switched on.'];
        yield 'variant of foreign language' => [2, 1, 'Choose a region of this language that is switched on.'];
        yield 'switched off variant' => [2, 4, 'Choose a region of this language that is switched on.'];
        yield 'switched off country of variant' => [2, 5, 'Choose a region of this language that is switched on.'];
    }

    /**
     * @param int $languageCodeOffset Language index
     * @param ?int $localeCodeOffset Locale index
     * @param string $expectedError Expected refusal text
     */
    #[DataProvider('invalidLanguagePicks')]
    public function testRefusalsKeepPreviousRowAndDoNotRestate(
        int $languageCodeOffset,
        ?int $localeCodeOffset,
        string $expectedError,
    ): void {
        $this->asPerson(self::PERSON, fn () => Hilos::$db->users[self::PERSON]->actions->setLanguage($this->ruId, null));
        $this->carryFrames();

        $languageId = match ($languageCodeOffset) {
            2 => $this->ruId,
            3 => $this->deId,
            default => 999999,
        };

        $localeId = null;
        if ($localeCodeOffset === 1) {
            $localeId = $this->enLocaleId;
        } elseif ($localeCodeOffset === 4) {
            // Disabled variant of ru
            $localeId = ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), function (): int {
                $country = Hilos::$db->countries->actions->create('by', 'Br', 'BYN');
                $country->actions->switchOn();
                $locale = Hilos::$db->locales->actions->create(
                    Hilos::$db->languages[$this->ruId],
                    $country,
                    new LocaleFormats(
                        'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                        'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                    ),
                );
                return $locale->id;
            });
        } elseif ($localeCodeOffset === 5) {
            // Variant whose country is switched off
            $localeId = ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), function (): int {
                $country = Hilos::$db->countries->actions->create('kz', '₸', 'KZT');
                $locale = Hilos::$db->locales->actions->create(
                    Hilos::$db->languages[$this->ruId],
                    $country,
                    new LocaleFormats(
                        'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                        'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                    ),
                );
                $locale->actions->switchOn();
                return $locale->id;
            });
        }

        $this->submitPick(self::TAB_A, $languageId, $localeId, 'invalid-pick');
        $this->assertStoredLanguage($this->ruId, null);

        $frames = $this->carryFrames();

        $done = $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE);
        self::assertCount(1, $done);
        self::assertSame($expectedError, $done[0]->data->data->error);

        $failures = $this->framesNamed($frames, SignalConstants::ACTION_ERROR);
        self::assertCount(1, $failures);
        self::assertInstanceOf(PageActionErrorSignalData::class, $failures[0]->data->data);
        self::assertSame('fail', $failures[0]->data->data->getEnvelopeOutcome());
        self::assertSame('invalid-pick', $failures[0]->data->data->getEnvelopeRequestId());
        self::assertSame(self::TAB_A, $failures[0]->data->targetAcceptKey);
        self::assertSame(HilosSignalConstants::HILOS_LANGUAGE_CHOICE, $failures[0]->data->data->action);
        self::assertSame('invalid-pick', $failures[0]->data->data->requestId);
        self::assertSame($expectedError, $failures[0]->data->data->reason);
        self::assertLessThan(array_search($failures[0], $frames, true), array_search($done[0], $frames, true));

        self::assertSame([], $this->framesNamed($frames, SignalConstants::ACTION_SUCCESS));
        self::assertSame([], $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE));
        self::assertSame([], $this->handshakeFrames($frames));
        $this->assertStoredLanguage($this->ruId, null);
    }

    /** @return iterable<string, array{string}> Session and connection defects */
    public static function refusedSessions(): iterable
    {
        foreach (['anonymous', 'signed-out-session', 'expired', 'deleted', 'impersonated', 'changed-session-person',
            'changed-connection-person', 'no-session-token', 'closed'] as $kind
        ) {
            yield $kind => [$kind];
        }
    }

    /** @param string $kind Session or connection defect */
    #[DataProvider('refusedSessions')]
    public function testSessionRefusalsRequireLiveOrdinarySession(string $kind): void
    {
        switch ($kind) {
            case 'anonymous':
                Hilos::$db->sessions->findByToken(self::TOKEN_A)->actions->unbindUser();
                ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()),
                    static fn () => Hilos::$rt->languageConnections[self::TAB_A]->actions->bindUser(null));
                break;
            case 'signed-out-session':
                Hilos::$db->sessions->findByToken(self::TOKEN_A)->actions->unbindUser();
                break;
            case 'expired':
                Hilos::$db->sessions->findByToken(self::TOKEN_A)->actions->expire();
                break;
            case 'deleted':
                Hilos::$db->sessions->findByToken(self::TOKEN_A)->actions->delete();
                break;
            case 'impersonated':
                Hilos::$db->sessions->findByToken(self::TOKEN_A)->actions->setImpersonator(self::STRANGER);
                break;
            case 'changed-session-person':
                Hilos::$db->sessions->findByToken(self::TOKEN_A)->actions->bindUser(self::STRANGER);
                break;
            case 'changed-connection-person':
                ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()),
                    static fn () => Hilos::$rt->languageConnections[self::TAB_A]->actions->bindUser(self::STRANGER));
                break;
            case 'no-session-token':
                ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()), static function (): void {
                    Hilos::$rt->languageConnections[self::TAB_A]->actions->unregister();
                    Hilos::$rt->languageConnections->actions->register(self::TAB_A, self::PERSON);
                });
                break;
            case 'closed':
                ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()),
                    static fn () => Hilos::$rt->languageConnections[self::TAB_A]->actions->unregister());
                break;
        }
        $this->carryFrames();

        try {
            $this->submitPick(self::TAB_A, $this->ruId, null, 'refused');
            self::fail('A language choice requires the live ordinary session of this accept key');
        } catch (ValidationException $refusal) {
            self::assertSame('Language choice requires your current signed-in session', $refusal->getMessage());
        }

        self::assertSame([], $this->carryFrames(), 'A refusal must neither ask the writer nor announce success');
        $this->assertStoredLanguage(null, null);
    }

    public function testSwitchedOffLanguageAfterWriteFallsBackToDefaultLanguageWhileKeepingAccountChoice(): void
    {
        $this->asPerson(self::PERSON, fn () => Hilos::$db->users[self::PERSON]->actions->setLanguage($this->ruId, $this->ruUaId));
        $this->assertStoredLanguage($this->ruId, $this->ruUaId);

        ExecutionContext::run(
            new ExecutionFrame(agentId: self::REFERENCE_OWNER),
            fn () => Hilos::$db->languages[$this->ruId]->actions->switchOff(),
        );

        $this->handshake(self::TAB_A, self::TOKEN_A);

        $frames = $this->handshakeFrames($this->carryFrames());
        self::assertCount(2, $frames);
        foreach ($frames as $frame) {
            $payload = $frame->data->toArray();
            self::assertSame(
                ['languageId' => $this->ruId, 'localeId' => $this->ruUaId],
                $payload['data']['languageChoice'],
            );
            self::assertSame($this->enId, $payload['data']['tabLanguage']['languageId']);
            self::assertSame($this->enLocaleId, $payload['data']['tabLanguage']['localeId']);
        }

        $this->assertStoredLanguage($this->ruId, $this->ruUaId);
    }

    public function testGuestHasNoCurrentUserOrPersonalLanguage(): void
    {
        Hilos::$db->sessions->findByToken(self::TOKEN_A)->actions->unbindUser();
        $this->handshake(self::TAB_A, self::TOKEN_A);

        $frames = $this->handshakeFrames($this->carryFrames());
        self::assertCount(2, $frames);
        foreach ($frames as $frame) {
            $payload = $frame->data->toArray();
            self::assertNull($payload['entities']['currentUser']);
            self::assertNull($payload['data']['languageChoice']);
            self::assertArrayNotHasKey('languageId', $payload['data']);
            self::assertArrayNotHasKey('localeId', $payload['data']);
            self::assertSame($this->enId, $payload['data']['tabLanguage']['languageId']);
            self::assertSame($this->enLocaleId, $payload['data']['tabLanguage']['localeId']);
        }
    }

    public function testHandoverWriteAndRestateWorksWithoutBrowserAction(): void
    {
        $this->submitWrite($this->ruId, $this->ruUaId);
        $this->assertStoredLanguage(null, null);

        $frames = $this->carryFrames();

        $asks = $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE);
        self::assertCount(1, $asks);
        self::assertCount(1, $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE));
        $this->assertHandshakeLanguage($frames, $this->ruId, $this->ruUaId, $this->ruId, $this->ruUaId);
        $this->assertWriteDone($frames, $this->ruId, $this->ruUaId);
        $this->assertStoredLanguage($this->ruId, $this->ruUaId);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDefaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');

        self::runI18nStubs(down: true);
        self::runI18nStubs(down: false);

        $this->previousAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, LanguageAccountSessionTestHilos::class);

        foreach ([HilosDbContext::languages, HilosDbContext::countries, HilosDbContext::locales] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::REFERENCE_OWNER);
        }
        $this->seedI18nReference();

        Database::sqlRun('INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, ?), (?, ?)', [
            self::PERSON, 'Language person', self::STRANGER, 'Stranger',
        ]);
        foreach ([self::TOKEN_A => self::PERSON, self::TOKEN_B => self::PERSON, self::TOKEN_STRANGER => self::STRANGER] as $token => $userId) {
            Hilos::$db->sessions->actions->createAnonymous($token)->actions->bindUser($userId);
        }
        $this->previousRouter = Hilos::$sr;
        $this->previousRuntime = Hilos::$rt;
        Hilos::$sr = new LanguageAccountSessionTestRouter();
        Hilos::$rt = new LanguageAccountSessionTestRuntime();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        Hilos::$rt->declareProcessWideReads();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $this->users = new LanguageAccountSessionTestUsersLibrary();
        $this->sessions = new LanguageAccountSessionTestSessionsLibrary();
        $this->host = new LanguageAccountSessionTestHost();
        foreach ([$this->users, $this->sessions, $this->host] as $agent) {
            OwnershipDeclaration::claimAll($agent);
        }
        ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()), static function (): void {
            foreach ([
                self::TAB_A => self::TOKEN_A,
                self::TAB_B => self::TOKEN_A,
                self::TAB_C => self::TOKEN_B,
                self::TAB_STRANGER => self::TOKEN_STRANGER,
            ] as $acceptKey => $token) {
                $session = Hilos::$db->sessions->findByToken($token);
                Hilos::$rt->languageConnections->actions->register($acceptKey, $session->userId, $token, (int)$session->id);
            }
        });
        $this->carryFrames();
    }

    protected function tearDown(): void
    {
        $this->releasePersonAgents();
        foreach ([$this->users, $this->sessions, $this->host] as $agent) {
            TruthSourceRegistry::unregisterAgent($agent->getId());
            RtTruthSourceRegistry::unregisterAgent($agent->getId());
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($agent->getId()));
        }
        foreach ([HilosDbContext::languages, HilosDbContext::countries, HilosDbContext::locales] as $collection) {
            TruthSourceRegistry::unregisterAgent(self::REFERENCE_OWNER);
        }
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

    private function resolveLanguageOffset(?int $offset): ?int
    {
        return match ($offset) {
            1 => $this->enId,
            2 => $this->ruId,
            default => null,
        };
    }

    private function resolveLocaleOffset(?int $offset): ?int
    {
        return match ($offset) {
            1 => $this->enLocaleId,
            2 => $this->ruLocaleId,
            3 => $this->ruUaId,
            default => null,
        };
    }

    private function seedI18nReference(): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), function (): void {
            $en = Hilos::$db->languages->actions->create('en', 'English', false);
            $en->actions->switchOn();
            $this->enId = $en->id;

            $enLocale = Hilos::$db->locales->actions->create(
                $en,
                null,
                new LocaleFormats(
                    'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                    'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                ),
            );
            $enLocale->actions->switchOn();
            $this->enLocaleId = $enLocale->id;

            $ru = Hilos::$db->languages->actions->create('ru', 'Русский', false);
            $ru->actions->switchOn();
            $this->ruId = $ru->id;

            $ruLocale = Hilos::$db->locales->actions->create(
                $ru,
                null,
                new LocaleFormats(
                    'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                    'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                ),
            );
            $ruLocale->actions->switchOn();
            $this->ruLocaleId = $ruLocale->id;

            $ua = Hilos::$db->countries->actions->create('ua', '₴', 'UAH');
            $ua->actions->switchOn();
            $this->uaCountryId = $ua->id;

            $ruUa = Hilos::$db->locales->actions->create(
                $ru,
                $ua,
                new LocaleFormats(
                    'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                    'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                ),
            );
            $ruUa->actions->switchOn();
            $this->ruUaId = $ruUa->id;

            $de = Hilos::$db->languages->actions->create('de', 'Deutsch', false);
            $this->deId = $de->id;
        });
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
     * @param int $languageId Language in the seeded catalog
     * @param ?int $localeId Chosen region, or null for a language-only choice
     * @return string The resulting action reply
     */
    private function languageChoiceReply(int $languageId, ?int $localeId): string
    {
        return $this->choiceReplyFrame($this->users, new WebSocketActionSignalDTO(
            self::TAB_A,
            HilosSignalConstants::HILOS_LANGUAGE_CHOICE,
            [LanguageChoiceActionDTO::languageId => $languageId, LanguageChoiceActionDTO::localeId => $localeId],
            '1',
        ));
    }

    /** @return list<SignalDTO> All frames observed, including the real intermediate hops */
    private function carryFrames(): array
    {
        $frames = [];
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $frames[] = $queued;
            $signal = SignalDTO::fromArray($queued->toArray());
            if ($signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL) {
                continue;
            }
            $destination = $this->agentDestination($signal);
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            if ($destination->agentType === IntegrationUserAgent::AGENT_TYPE) {
                self::assertInstanceOf(UserLanguageWriteSignalData::class, $signal->data->data);
                self::assertSame((string)$signal->data->data->userId, $destination->agentIndex);
                $this->deliverToPerson($signal);
                continue;
            }
            $agent = match ($destination->agentType) {
                LanguageAccountSessionTestUsersLibrary::AGENT_TYPE => $this->users,
                LanguageAccountSessionTestSessionsLibrary::AGENT_TYPE => $this->sessions,
                LanguageAccountSessionTestHost::AGENT_TYPE => $this->host,
                default => self::fail('Unexpected destination: ' . $destination->agentType),
            };
            ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static fn () => $agent->onSignalAgent(
                $signal->data,
                SignalSource::describe($signal->signalSource),
                $signal->signalName->getName(),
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
        foreach ($this->framesNamed($frames, LanguageAccountSessionTestHost::HANDSHAKE_RESPONSE) as $signal) {
            self::assertSame(SignalTypeConstants::WS_USER, $signal->signalType->getType());
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertInstanceOf(HandshakeResponseSignalData::class, $signal->data->data);
            $handshakes[] = $signal->data;
        }

        return $handshakes;
    }

    /**
     * @param string $acceptKey Initiating socket
     * @param int $languageId Browser chosen language ID
     * @param ?int $localeId Browser chosen locale ID, or null
     * @param string $requestId Browser correlation key
     * @param array<string, mixed> $extra Untrusted payload fields
     */
    private function submitPick(string $acceptKey, int $languageId, ?int $localeId, string $requestId, array $extra = []): void
    {
        $action = WebSocketActionSignalDTO::fromArray(new WebSocketActionSignalDTO(
            $acceptKey,
            HilosSignalConstants::HILOS_LANGUAGE_CHOICE,
            [
                LanguageChoiceActionDTO::languageId => $languageId,
                LanguageChoiceActionDTO::localeId => $localeId,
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
        self::assertSame($this->users::AGENT_TYPE, $destination->agentType);
        $dto = Hilos::$sr->createAgentActionPayloadDTO($action->action, $action->data, $destination->agentType);
        self::assertInstanceOf(LanguageChoiceActionDTO::class, $dto);
        self::assertSame([LanguageChoiceActionDTO::languageId => $languageId, LanguageChoiceActionDTO::localeId => $localeId], $dto->toArray());
        ExecutionContext::run(new ExecutionFrame(agentId: $this->users->getId(), acceptKey: $acceptKey), function () use ($action, $dto): void {
            $this->users->beginActionDispatch($action->requestId);
            try {
                self::assertNull($this->users->onAgentAction($action->acceptKey, $action->action, $dto));
                self::assertTrue($this->users->actionReplyDeferred(), 'The owner must answer before the browser receives success');
            } finally {
                $this->users->endActionDispatch();
            }
        });
    }

    /** @param ?int $localeId Internal handover choice */
    private function submitWrite(int $languageId, ?int $localeId): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: $this->users->getId()), fn () => $this->users->sendToAgent(
            HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE,
            new UserLanguageWriteSignalData(
                userId: self::PERSON,
                languageId: $languageId,
                localeId: $localeId,
                replySignal: HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE,
                acceptKey: self::TAB_A,
                requestId: null,
                action: self::HANDOVER_ACTION,
                successMessage: null,
            ),
        ));
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param ?int $languageId Personal choice expected in languageChoice
     * @param ?int $localeId Personal choice expected in languageChoice
     * @param int $tabLanguageId Resolved language expected in tabLanguage
     * @param ?int $tabLocaleId Resolved locale expected in tabLanguage
     * @param list<string> $keys Expected recipient sockets
     * @param int $copies Number of restatements
     */
    private function assertHandshakeLanguage(
        array $frames,
        ?int $languageId,
        ?int $localeId,
        int $tabLanguageId,
        ?int $tabLocaleId,
        array $keys = [self::TAB_A, self::TAB_B, self::TAB_C],
        int $copies = 1,
    ): void {
        $handshakes = $this->handshakeFrames($frames);
        self::assertCount(count($keys) * $copies, $handshakes);
        $delivered = [];
        foreach ($handshakes as $frame) {
            $payload = $frame->data->toArray();
            self::assertSame(self::PERSON, $payload['entities']['currentUser']['id']);
            self::assertSame(
                $languageId === null ? null : ['languageId' => $languageId, 'localeId' => $localeId],
                $payload['data']['languageChoice'],
            );
            self::assertArrayNotHasKey('languageId', $payload['data']);
            self::assertArrayNotHasKey('localeId', $payload['data']);
            self::assertNotNull($payload['data']['tabLanguage']);
            self::assertSame($tabLanguageId, $payload['data']['tabLanguage']['languageId']);
            self::assertSame($tabLocaleId, $payload['data']['tabLanguage']['localeId']);
            self::assertNull($payload['entities']['impersonatedBy']);
            $delivered[] = $frame->targetAcceptKey;
        }
        sort($delivered);
        $expected = array_merge(...array_fill(0, $copies, $keys));
        sort($expected);
        self::assertSame($expected, $delivered);
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param ?int $localeId Handover choice that must complete successfully
     */
    private function assertWriteDone(array $frames, int $languageId, ?int $localeId): void
    {
        $answers = $this->framesNamed($frames, HilosSignalConstants::HILOS_USER_LANGUAGE_WRITE_DONE);
        $matching = [];
        foreach ($answers as $signal) {
            self::assertInstanceOf(UserLanguageWriteDoneSignalData::class, $signal->data->data);
            if ($signal->data->data->ask->languageId === $languageId && $signal->data->data->ask->localeId === $localeId) {
                $matching[] = $signal->data->data;
            }
        }
        self::assertCount(1, $matching);
        self::assertNull($matching[0]->error);
        self::assertSame(self::HANDOVER_ACTION, $matching[0]->ask->action);
        self::assertNull($matching[0]->ask->requestId);
        self::assertSame([], $this->framesNamed($frames, SignalConstants::ACTION_ERROR));
    }

    private function assertStoredLanguage(?int $languageId, ?int $localeId): void
    {
        Database::sql('SELECT `language_id`, `locale_id` FROM `hilos_user` WHERE `id` = ?', [self::PERSON]);
        $row = Database::row();
        self::assertNotNull($row);
        self::assertSame($languageId, $row['language_id'] === null ? null : (int)$row['language_id']);
        self::assertSame($localeId, $row['locale_id'] === null ? null : (int)$row['locale_id']);
    }
}

/** Production users-library completion handler. */
final class LanguageAccountSessionTestUsersLibrary extends AbstractUsersLibraryAgent
{
    public const string AGENT_TYPE = 'language_test_users';
}

/** Production sessions-library handshake and restatement handlers. */
final class LanguageAccountSessionTestSessionsLibrary extends AbstractSessionsLibraryAgent
{
    public const string AGENT_TYPE = 'language_test_sessions';
}

/** Minimal project session receiver, using the framework's identity builder and stamped send. */
final class LanguageAccountSessionTestHost extends AbstractAgent
{
    public const string AGENT_TYPE = 'language_test_host';
    public const string HANDSHAKE_RESPONSE = 'handshake_response';
    public const array AGENT_SIGNALS = [HilosSignalConstants::HILOS_SESSION_STATE => SessionStateSignalData::class];
    public const array OWNS_RT = [LanguageAccountSessionTestRuntime::languageConnections => TruthSourceOperation::ALL];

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
                foreach (Hilos::$rt->languageConnections->acceptKeysForSessionFrame($state->acceptKeys, $state->sessionToken) as $acceptKey) {
                    if (!isset(Hilos::$rt->languageConnections[$acceptKey])) {
                        Hilos::$rt->languageConnections->actions->register($acceptKey, $state->userId, $state->sessionToken, $state->sessionId);
                    } else {
                        Hilos::$rt->languageConnections[$acceptKey]->actions->bindUser($state->userId);
                    }
                    $this->sendHandshakeResponse(self::HANDSHAKE_RESPONSE, $acceptKey, $identity, $state);
                }
                return;
            default:
                throw new AgentUnknownSignalException($name);
        }
    }
}

/** Fixture registry retains the inherited production action and indexed agent declarations. */
abstract class LanguageAccountSessionTestHilos extends Hilos
{
    public const array FEATURES = [HilosFeature::I18N];
    public const array PAGES = [
        TranslationDirectoryPage::PAGE => TranslationDirectoryPage::class,
        TranslationProfilePage::PAGE => TranslationProfilePage::class,
    ];
    public const array GROUPS = [TranslationLayoutGroup::GROUP => TranslationLayoutGroup::class];

    public const array AGENTS = [
        HilosAgentType::HILOS_I18N_LIBRARY => [AgentRegistryKey::WORKER => I18nLibraryAgent::class],
        LanguageAccountSessionTestUsersLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => LanguageAccountSessionTestUsersLibrary::class],
        LanguageAccountSessionTestSessionsLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => LanguageAccountSessionTestSessionsLibrary::class],
        IntegrationUserAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => IntegrationUserAgent::class,
            AgentRegistryKey::INDEXED => true,
        ],
        LanguageAccountSessionTestHost::AGENT_TYPE => [AgentRegistryKey::WORKER => LanguageAccountSessionTestHost::class],
    ];

    protected const ?string TRANSLATION_CATALOG = TranslationProfileCatalog::class;
}

/** Uses ordinary topology resolution against the fixture project registry. */
final class LanguageAccountSessionTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture topology owner */
    protected function hilosClass(): string
    {
        return LanguageAccountSessionTestHilos::class;
    }
}

/** @property-read LanguageAccountSessionTestConnections $languageConnections Fixture sockets */
final class LanguageAccountSessionTestRuntime extends RtContext
{
    public const string languageConnections = 'languageConnections';

    /**
     * Mounts a fully represented session-stage collection; every mutation uses actions.
     *
     * @throws HilosException When the fixture collection cannot be represented
     */
    public function configure(): void
    {
        $this->_stateCollections[self::languageConnections] = LanguageAccountSessionTestConnectionStates::init();
        $this->setRepresent(
            self::languageConnections,
            LanguageAccountSessionTestConnections::class,
            LanguageAccountSessionTestConnectionsActions::class,
            LanguageAccountSessionTestConnectionActions::class,
        );
    }
}

/** Session-stage rows, with no extra fields. */
final class LanguageAccountSessionTestConnectionStates extends StateSessionConnections
{
    public const string STATE_CLASS = LanguageAccountSessionTestConnectionState::class;
}

/** Session-stage row with an empty project half. */
final class LanguageAccountSessionTestConnectionState extends StateSessionConnection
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

    /** @return array<string, mixed> Empty project field set */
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

/** @extends HilosSessionConnection<LanguageAccountSessionTestConnectionState> */
final class LanguageAccountSessionTestConnection extends HilosSessionConnection
{
}

/**
 * Fully represented fixture sockets, inheriting the production session lookups.
 *
 * @extends HilosSessionConnections<LanguageAccountSessionTestConnection, LanguageAccountSessionTestConnectionsActions>
 */
final class LanguageAccountSessionTestConnections extends HilosSessionConnections
{
    /**
     * @param RtState $state Session-stage state row
     * @return LanguageAccountSessionTestConnection Read-only fixture connection
     */
    protected function createRtItem(RtState $state): LanguageAccountSessionTestConnection
    {
        return new LanguageAccountSessionTestConnection($state);
    }
}

/**
 * Session registration uses the inherited guarded collection actions.
 *
 * @property-read LanguageAccountSessionTestConnectionStates $stateCollection Backing fixture sockets
 */
final class LanguageAccountSessionTestConnectionsActions extends HilosSessionConnectionsActions
{
}

/** Connection changes and removal use the inherited guarded item actions. */
final class LanguageAccountSessionTestConnectionActions extends HilosConnectionActions
{
}
