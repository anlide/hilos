<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Generator;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Session\DTO\GuestLanguageChoiceActionDTO;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\DTO\TabSessionsRestateSignalData;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\Definition\I18nFeature;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Group\GroupSubscriptionDispatcher;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Schema\Schema;
use Hilos\Groups\AbstractHilosLanguagesGroup;
use Hilos\Groups\AbstractHilosStringsGroup;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\AvailableLanguagesAudience;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\DTO\TabLadderInputs;
use Hilos\I18n\DTO\TabLanguage;
use Hilos\I18n\DTO\TranslatedGroupRefreshSignalData;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Translation\TranslationKey;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\TabLanguageReassessment;
use Hilos\I18n\Weekday;
use Hilos\Pages\I18n\Details\AbstractHilosI18nLanguagePage;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageSwitchOffActionDTO;
use Hilos\Pages\I18n\Details\DTO\HilosI18nLanguageSwitchOnActionDTO;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\RtStaleness;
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
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\Tests\Unit\PageTranslationSocket;
use Hilos\TruthSource\RtTruthSourceRegistry;
use LogicException;
use ReflectionProperty;

require_once __DIR__ . '/TranslationDeliveryFixture.php';

/**
 * A switch in the language reference reaches the open tabs at once, with no click and no reload (HIL-2315).
 *
 * The real i18n library writes the reference and runs its tick; the harness carries queued frames through the
 * ordinary declarative router to the real sessions library and to a minimal project host, which answers each
 * restated session with the framework's stamped handshake, as every demo does.
 *
 * The reference: English is the default language, with a locale without a country; Russian has ru, ru-UA and
 * ru-RU; German has de; Ukraine and Russia are switched on. Five tabs are open: two of one account that chose
 * Russian without a variant, from a browser asking for ru-UA; a guest that chose Russian in Russia; a guest
 * without a choice whose browser asks for "ru-UA,ru,de;q=0.5"; and a guest on English, whose browser asks for en-US.
 */
final class TabLanguageSwitchIntegrationTest extends HilosSessionIntegrationTestCase
{
    private const array TABLES = ['hilos_language', 'hilos_country', 'hilos_locale', 'hilos_country_name'];
    private const int PERSON = 7;
    private const string TOKEN_ACCOUNT = 'fedcba9876543210fedcba9876543210';
    private const string TOKEN_CHOSEN = '0123456789abcdef0123456789abcdef';
    private const string TOKEN_BROWSER = '00112233445566778899aabbccddeeff';
    private const string TOKEN_ENGLISH = 'ffeeddccbbaa99887766554433221100';
    private const string TOKEN_LATE = 'abcdefabcdefabcdefabcdefabcdef01';
    private const string TOKEN_COUNTRY = 'abcdefabcdefabcdefabcdefabcdef02';
    private const string TOKEN_ADDRESS = 'abcdefabcdefabcdefabcdefabcdef03';
    private const string TAB_ACCOUNT = 'tab-switch-account';
    private const string TAB_ACCOUNT_SECOND = 'tab-switch-account-second';
    private const string TAB_CHOSEN = 'tab-switch-chosen';
    private const string TAB_BROWSER = 'tab-switch-browser';
    private const string TAB_ENGLISH = 'tab-switch-english';
    private const string TAB_LATE = 'tab-switch-late';
    private const string TAB_COUNTRY = 'tab-switch-country';
    private const string TAB_ADDRESS = 'tab-switch-address';
    private const string STRINGS_GROUP = 'hilos_strings:Menu:more';
    private const string LANGUAGES_GROUP = 'hilos_languages';

    private TabLanguageSwitchTestSessionsLibrary $sessions;
    private TabLanguageSwitchTestHost $host;
    private I18nLibraryAgent $i18n;
    private ?SignalRouter $previousRouter = null;
    private ?RtContext $previousRuntime = null;
    private string $previousAppClass;
    private string|false $previousDefaultLanguage;

    /** @var array<string, int> Language and locale ids by code */
    private array $ids = [];

    /** A reference change can affect texts, formats alone, or neither. Independent page updates still run. */
    public function testBothTranslationSetsFollowAvailabilityAndVariantButIgnoreFormatsAndRepeats(): void
    {
        $browser = $this->getMockBuilder(BrowserContext::class)->onlyMethods(['pageAccessDependsOnIdentity'])->getMock();
        $browser->method('pageAccessDependsOnIdentity')->willReturn(true);
        $delivery = new TranslationDeliveryFixture($this->i18n, $browser);
        $key = self::TAB_CHOSEN;
        $page = TranslationProfilePage::PAGE;
        try {
            $delivery->send(...$delivery->open($key, $page));
            $joined = $delivery->startJoin($key, self::STRINGS_GROUP)();
            $delivery->send($joined);
            $operation = $joined->meta[SignalDTO::GROUP_OPERATION_ID];
            $entry = $delivery->membership($key, self::STRINGS_GROUP, $operation);
            $opening = Hilos::$sr->pageSubscription($key);
            $this->assertTranslationPair($delivery->read($key), 1, 'ru-RU', 'Моя учётная запись', 'Привет из Москвы');

            foreach ([
                [2, 'en', 'My account', 'Hello', static fn () => Hilos::$db->languages['ru']->actions->switchOff()],
                [3, 'ru-RU', 'Моя учётная запись', 'Привет из Москвы', static fn () => Hilos::$db->languages['ru']->actions->switchOn()],
                [4, 'ru', 'Мой аккаунт', 'Привет', static fn () => Hilos::$db->locales['ru-RU']->actions->switchOff()],
                [5, 'ru-RU', 'Моя учётная запись', 'Привет из Москвы', static fn () => Hilos::$db->locales['ru-RU']->actions->switchOn()],
            ] as [$revision, $tag, $heading, $greeting, $switch]) {
                $this->asLibrary($switch);
                $events = $this->tick();
                $this->assertStoredChoices();
                $answers = $delivery->responses($events);
                self::assertCount(2, $answers);
                $delivery->send(...$answers);
                $frames = $delivery->read($key);
                self::assertSame($revision, $frames[TabLanguageSwitchTestHost::HANDSHAKE_RESPONSE]['data']['translationRevision']);
                self::assertSame($revision, TabTranslationDecision::capture($key)->revision);
                self::assertSame($opening, Hilos::$sr->pageSubscription($key));
                self::assertSame($entry, $delivery->membership($key, self::STRINGS_GROUP, $operation));
                self::assertSame($revision, $entry->translations->deliveredRevision);
                unset($frames[TabLanguageSwitchTestHost::HANDSHAKE_RESPONSE]);
                $this->assertTranslationPair($frames, $revision, $tag, $heading, $greeting);
            }

            $this->asLibrary(static function (): void {
                Hilos::$db->locales['ru-RU']->actions->switchOff();
                Hilos::$db->locales['ru-RU']->actions->update(self::formats('DD/MM/YYYY'));
                Hilos::$db->locales['ru-RU']->actions->switchOn();
            });
            self::assertSame([], $delivery->responses($this->tick()));
            self::assertSame([], $delivery->read($key));
            for ($repeat = 0; $repeat < 2; ++$repeat) {
                self::assertSame([], $delivery->responses($this->guestChoice($key, 'ru', 'ru-RU')));
                $frames = $delivery->read($key);
                self::assertSame([TabLanguageSwitchTestHost::HANDSHAKE_RESPONSE], array_keys($frames));
                $state = $frames[TabLanguageSwitchTestHost::HANDSHAKE_RESPONSE]['data'];
                self::assertSame('DD/MM/YYYY', $state['tabLanguage']['formats']['date']);
                self::assertSame(5, $state['translationRevision']);
                self::assertSame(5, $entry->translations->requestedRevision);
            }

            $reassess = new SignalDTO(
                new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS), new SignalName($page),
                new WebSocketPageSubscribeSignalDTO($key, $page),
            );
            $delivery->handleDaemonMessage(new DaemonAgentMessageDTO($this->i18n->getId(), SignalDTO::fromArray($reassess->toArray())));
            $delivery->send(PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::PAGE_RESPONSE));
            $rechecked = $delivery->read($key);
            self::assertSame(['page_response'], array_keys($rechecked));
            self::assertSame(5, $rechecked['page_response']['translationRevision']);
            self::assertSame('Моя учётная запись', $rechecked['page_response']['payload']['data']['pageTranslations']['strings'][0]['text']);
            $browser->publishPageData($page, $key, static fn () => new PagePayload(data: ['nickname' => 'Ada']), []);
            $delivery->send(PageTranslationSocket::take(SignalTypeConstants::WS_USER, SignalTypeConstants::PAGE_RESPONSE));
            self::assertSame(['page_response' => ['page' => $page, 'payload' => ['data' => ['nickname' => 'Ada']]]], $delivery->read($key));
            self::assertSame([], $delivery->refreshes());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $delivery->close();
        }
    }

    /**
     * The accepted membership gets one whole list per decision. Its country names follow the language and the variant, never the formats.
     * A change of the catalog reaches it without a request, read for the decision the tab stands on.
     */
    public function testTheLanguageListFollowsTheLanguageAndVariantOfItsTabWithoutANewJoin(): void
    {
        $this->asLibrary(static function (): void {
            foreach ([
                ['ru', 'en', null, 'Russia'], ['ua', 'en', null, 'Ukraine'],
                ['ru', 'ru', null, 'Россия'], ['ua', 'ru', null, 'Украина'],
                ['ru', 'ru', 'ru-RU', 'Российская Федерация'],
            ] as [$country, $language, $variant, $name]) {
                Hilos::$db->countryNames->actions->createManual(
                    Hilos::$db->countries[$country], Hilos::$db->languages[$language],
                    $variant === null ? null : Hilos::$db->locales[$variant], $name,
                );
            }
        });
        $this->carryFrames();
        $delivery = new TranslationDeliveryFixture($this->i18n);
        $key = self::TAB_ENGLISH;
        try {
            $joined = $delivery->startJoin($key, self::LANGUAGES_GROUP)();
            $delivery->send($joined);
            $operation = $joined->meta[SignalDTO::GROUP_OPERATION_ID];
            $entry = $delivery->membership($key, self::LANGUAGES_GROUP, $operation);
            self::assertSame(['group_response' => $this->languageList(1, 'Russia', 'Ukraine')], $delivery->read($key));

            foreach ([
                [2, 'ru', null, 'Россия', 'Украина'],
                [3, 'en', null, 'Russia', 'Ukraine'],
                [4, 'ru', 'ru-RU', 'Российская Федерация', 'Украина'],
                [5, 'ru', 'ru-UA', 'Россия', 'Украина'],
                [6, 'ru', 'ru-RU', 'Российская Федерация', 'Украина'],
            ] as [$revision, $language, $variant, $russia, $ukraine]) {
                $answers = $delivery->responses($this->guestChoice($key, $language, $variant));
                self::assertCount(1, $answers);
                $delivery->send(...$answers);
                $frames = $delivery->read($key);
                self::assertSame(['handshake_response', 'group_response'], array_keys($frames));
                self::assertSame($revision, $frames['handshake_response']['data']['translationRevision']);
                self::assertSame($this->languageList($revision, $russia, $ukraine), $frames['group_response']);
                self::assertSame($entry, $delivery->membership($key, self::LANGUAGES_GROUP, $operation));
                self::assertSame($revision, $entry->translations->deliveredRevision);
            }

            $this->asLibrary(static function (): void {
                Hilos::$db->locales['ru-RU']->actions->switchOff();
                Hilos::$db->locales['ru-RU']->actions->update(self::formats('DD/MM/YYYY'));
                Hilos::$db->locales['ru-RU']->actions->switchOn();
            });
            self::assertSame([], $delivery->responses($this->tick()));
            self::assertSame([], $delivery->responses($this->guestChoice($key, 'ru', 'ru-RU')));
            $frames = $delivery->read($key);
            self::assertSame(['handshake_response'], array_keys($frames));
            self::assertSame('DD/MM/YYYY', $frames['handshake_response']['data']['tabLanguage']['formats']['date']);
            self::assertSame(6, $frames['handshake_response']['data']['translationRevision']);
            self::assertSame(6, $entry->translations->requestedRevision);

            $neighbor = self::TAB_BROWSER;
            $delivery->send($delivery->startJoin($neighbor, self::LANGUAGES_GROUP)());
            self::assertSame([], $delivery->responses($this->guestChoice($neighbor, 'ru', 'ru-UA')));
            self::assertSame($this->languageList(1, 'Россия', 'Украина'), $delivery->read($neighbor)['group_response']);
            SourceChangeBus::subscribe(new AvailableLanguagesAudience());
            $this->asLibrary(static fn () => Hilos::$db->countryNames->findOverride(
                Hilos::$db->countries['ru']->id, Hilos::$db->languages['ru']->id, Hilos::$db->locales['ru-RU']->id,
            )->actions->edit('РФ'));
            self::assertSame([], $delivery->responses($this->tick()), 'The update itself carries every list');
            self::assertSame(['hilos_languages_state' => $this->languageList(6, 'РФ', 'Украина')['payload']], $delivery->read($key));
            self::assertSame(['hilos_languages_state' => $this->languageList(1, 'Россия', 'Украина')['payload']], $delivery->read($neighbor));

            $this->asLibrary(function (): void {
                Hilos::$db->locales['ru-RU']->actions->switchOff();
                AvailableLanguagesAudience::onAgentTick($this->i18n);
            });
            self::assertSame([], $delivery->responses($this->carryFrames()));
            $withoutVariant = $this->languageList(6, null, 'Украина')['payload'];
            self::assertSame(['hilos_languages_state' => $withoutVariant], $delivery->read($key));
            self::assertSame(6, TabTranslationDecision::capture($key)->revision);
            self::assertSame(['hilos_languages_state' => $withoutVariant], $delivery->read($neighbor));
            $answers = $delivery->responses($this->tick());
            self::assertCount(1, $answers);
            $delivery->send(...$answers);
            $frames = $delivery->read($key);
            self::assertSame(['handshake_response', 'group_response'], array_keys($frames));
            self::assertSame(7, $frames['handshake_response']['data']['translationRevision']);
            self::assertSame($this->languageList(7, null, 'Украина'), $frames['group_response']);
            self::assertSame([], $delivery->read($neighbor));
            self::assertSame($entry, $delivery->membership($key, self::LANGUAGES_GROUP, $operation));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $delivery->close();
        }
    }

    /** The old English and intervening Russian outputs cannot settle either half of the new English decision. */
    public function testReturningToEnglishReordersAnswersAndCoalescesAcceptedChangesBehindTheCopy(): void
    {
        $delivery = new TranslationDeliveryFixture($this->i18n);
        $key = self::TAB_ENGLISH;
        try {
            $delivery->sockets->open($key);
            self::assertSame([], $delivery->responses($this->guestChoice($key, 'en')));
            self::assertSame(1, $delivery->read($key)['handshake_response']['data']['translationRevision']);
            [$first, $completion] = $delivery->open($key, TranslationProfilePage::PAGE);
            $joined = $delivery->startJoin($key, self::STRINGS_GROUP)();
            $entry = $delivery->membership($key, self::STRINGS_GROUP, $joined->meta[SignalDTO::GROUP_OPERATION_ID]);
            self::assertSame(1, $first->data->data->translationRevision);
            self::assertSame(1, $joined->data->data->translationRevision);
            $delivery->send($first, $completion, $joined);
            self::assertSame(1, $entry->translations->queuedRevision);
            self::assertNull($entry->translations->deliveredRevision);
            $away = $delivery->responses($this->guestChoice($key, 'ru', 'ru-RU'));
            $intermediate = $delivery->read($key);
            self::assertSame(['handshake_response'], array_keys($intermediate));
            self::assertSame(2, $intermediate['handshake_response']['data']['translationRevision']);
            self::assertCount(2, $away);
            self::assertSame('Моя учётная запись', $away[0]->data->data->payload->data['pageTranslations']['strings'][0]['text']);
            self::assertSame('Привет из Москвы', $away[1]->data->data->payload->toArray()['strings'][0]['text']);
            $back = $delivery->responses($this->guestChoice($key, 'en'));
            self::assertCount(2, $back);
            self::assertSame(3, $entry->translations->requestedRevision);
            $delivery->send($away[1], $first, $away[0], $joined);
            $stale = $delivery->read($key);
            self::assertSame(['handshake_response'], array_keys($stale));
            self::assertSame(3, $stale['handshake_response']['data']['translationRevision']);
            self::assertNull($entry->translations->deliveredRevision);
            $delivery->send($back[1], $back[0]);
            $this->assertTranslationPair($delivery->read($key), 3, 'en', 'My account', 'Hello');
            self::assertSame(3, $entry->translations->deliveredRevision);

            $away = $this->guestChoice($key, 'ru', 'ru-RU');
            self::assertSame(4, TabTranslationDecision::capture($key)->revision);
            $back = $this->guestChoice($key, 'en');
            self::assertSame(5, TabTranslationDecision::capture($key)->revision);
            $delivery->awaitCopy(true);
            $facts = array_filter([...$away, ...$back], static fn (SignalDTO $signal): bool => $signal->data instanceof RtSyncUpdatedSignalData);
            self::assertSame([4, 5], array_values(array_map(
                static fn (SignalDTO $signal): int => $signal->data->row[StateSessionConnection::translationRevision], $facts,
            )));
            $pages = $delivery->responses(array_values($facts));
            self::assertCount(1, $pages);
            self::assertSame(5, $pages[0]->data->data->translationRevision);
            $delivery->send($pages[0]);
            self::assertSame([], $delivery->read($key, waiting: true));
            self::assertSame([], $delivery->responses($back));
            self::assertSame(3, $entry->translations->requestedRevision);
            $delivery->awaitCopy(false);
            $fresh = $delivery->refreshes();
            self::assertCount(1, $fresh);
            $delivery->send(...$fresh);
            $frames = $delivery->read($key);
            self::assertSame(5, $frames['handshake_response']['data']['translationRevision']);
            unset($frames['handshake_response']);
            $this->assertTranslationPair($frames, 5, 'en', 'My account', 'Hello');
            self::assertSame(5, $entry->translations->deliveredRevision);
            self::assertSame([], $delivery->responses(array_values($facts)));
            self::assertSame([], $delivery->read($key));
        } finally {
            $delivery->close();
        }
    }

    /** The pending first page holds both parts of the language change until another opening replaces it. */
    public function testReplacingAHeldPageKeepsTheQueuedLanguageDecisionAndItsGroupInOrder(): void
    {
        $delivery = new TranslationDeliveryFixture($this->i18n);
        $key = self::TAB_ENGLISH;
        try {
            $join = $delivery->startJoin($key, self::STRINGS_GROUP)();
            $delivery->send($join);
            self::assertSame(1, $delivery->read($key)['group_response']['translationRevision']);
            [$original, $completion] = $delivery->open($key, TranslationProfilePage::PAGE);
            $delivery->send($original);
            $events = $this->guestChoice($key, 'ru', 'ru-RU');
            $decision = $this->handshakeFrames($events)[0]->data->toArray();
            self::assertSame(2, $decision['data']['translationRevision']);
            self::assertSame('ru', $decision['data']['tabLanguage']['languageCode']);
            $answers = $delivery->responses($events);
            self::assertCount(2, $answers);
            $delivery->send(...$answers);
            self::assertSame([], $delivery->read($key, waiting: true));

            [$next, $ready] = $delivery->open($key, TranslationProfilePage::PAGE);
            $delivery->send($completion);
            self::assertSame([], $delivery->read($key, waiting: true));
            $delivery->send($next, $ready);
            $frames = $delivery->read($key);
            self::assertSame(['handshake_response', 'group_response', 'page_response'], array_keys($frames));
            self::assertSame($decision, $frames['handshake_response']);
            unset($frames['handshake_response']);
            $this->assertTranslationPair($frames, 2, 'ru-RU', 'Моя учётная запись', 'Привет из Москвы', opening: 2);
            self::assertSame([], $delivery->read($key));
        } finally {
            $delivery->close();
        }
    }

    /** Change after socket admission, before either producer replies. A later leave invalidates even a same-name result. */
    public function testFirstPageAndJoinCatchUpOnceAndRejoiningRetiresTheOldAnswer(): void
    {
        $delivery = new TranslationDeliveryFixture($this->i18n);
        $key = self::TAB_ENGLISH;
        try {
            $receipt = $delivery->startJoin($key, self::STRINGS_GROUP);
            self::assertNull(Hilos::$rt->hilosUsedStringGroups['Menu:more']);
            $page = $delivery->open($key, TranslationProfilePage::PAGE, function () use ($key, &$events): void {
                $events = $this->guestChoice($key, 'ru', 'ru-RU');
            });
            $join = $receipt();
            $operation = $join->meta[SignalDTO::GROUP_OPERATION_ID];
            $entry = $delivery->membership($key, self::STRINGS_GROUP, $operation);
            $mark = Hilos::$rt->hilosUsedStringGroups['Menu:more'];
            self::assertNotNull($mark);
            $delivery->send($join, ...$page);
            $this->assertTranslationPair($delivery->read($key), 2, 'ru-RU', 'Моя учётная запись', 'Привет из Москвы');
            self::assertSame([], $delivery->responses($events));
            self::assertSame(['handshake_response'], array_keys($delivery->read($key)));
            self::assertNull($entry->translations->requestedRevision);
            self::assertSame(2, $entry->translations->deliveredRevision);

            $answers = $delivery->responses($this->guestChoice($key, 'en'));
            self::assertCount(2, $answers);
            $delivery->send($answers[1]);
            self::assertSame(3, $entry->translations->queuedRevision);
            $delivery->leave($key, self::STRINGS_GROUP);
            self::assertNull($delivery->membership($key, self::STRINGS_GROUP, $operation));
            $next = $delivery->startJoin($key, self::STRINGS_GROUP)();
            $newOperation = $next->meta[SignalDTO::GROUP_OPERATION_ID];
            self::assertNotSame($operation, $newOperation);
            $delivery->send($answers[0], $next);
            $frames = $delivery->read($key);
            self::assertSame(3, $frames['handshake_response']['data']['translationRevision']);
            unset($frames['handshake_response']);
            $this->assertTranslationPair($frames, 3, 'en', 'My account', 'Hello');
            self::assertSame(2, $entry->translations->deliveredRevision);
            self::assertSame(3, $delivery->membership($key, self::STRINGS_GROUP, $newOperation)->translations->deliveredRevision);
            self::assertSame($mark, Hilos::$rt->hilosUsedStringGroups['Menu:more']);
            self::assertSame([], $delivery->refreshes());
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $delivery->close();
        }
    }

    public function testAnEarlyStringsRefusalHasNoDecisionEvenWhenTheTabHasOne(): void
    {
        $decision = TabTranslationDecision::capture(self::TAB_ENGLISH);
        self::assertSame(1, $decision->revision);
        foreach (['hilos_strings' => 400, 'hilos_strings:Menu' => 404] as $requested => $status) {
            new GroupSubscriptionDispatcher($this->i18n)->dispatchSubscribe(
                new WebSocketGroupSubscribeSignalDTO(self::TAB_ENGLISH, $requested),
                $requested, $decision->generation, static fn (): bool => true, static function (): void {}, 'pending',
            );
            $queued = Hilos::$sr->takeNextQueuedSignal();
            self::assertInstanceOf(SignalDTO::class, $queued);
            $answer = SignalDTO::fromArray($queued->toArray());
            self::assertSame(SignalConstants::SUBSCRIPTION_GROUP_ERROR, $answer->signalName->getName());
            self::assertSame('pending', $answer->meta[SignalDTO::GROUP_JOIN_ATTEMPT_ID]);
            self::assertArrayNotHasKey(SignalDTO::RESOLVED_GROUP, $answer->meta);
            self::assertArrayNotHasKey(SignalDTO::GROUP_OPERATION_ID, $answer->meta);
            self::assertSame(self::TAB_ENGLISH, $answer->data->targetAcceptKey);
            $error = $answer->data->data;
            self::assertInstanceOf(GroupSubscriptionErrorSignalData::class, $error);
            self::assertSame($status, $error->httpCode);
            self::assertSame($requested, $error->group);
            self::assertArrayNotHasKey('translationRevision', $error->toArray());
            self::assertNull(Hilos::$sr->takeNextQueuedSignal());
        }
    }

    public function testAnAppliedJoinReadsTheDecisionAtReceiptAndKeepsItsNumberOnFailureOrClear(): void
    {
        $socket = new GroupSocketFixture();
        $socket->open(self::TAB_ENGLISH);
        try {
            $this->asLibrary(function () use ($socket): void {
                $first = $this->answerJoin($socket, fn () => $this->decide($this->ids['ru'], $this->ids['ru-UA-locale'], 2));
                self::assertInstanceOf(GroupResponseSignalData::class, $first);
                self::assertSame(2, $first->translationRevision);
                self::assertSame('ru-UA', $first->payload->toArray()['strings'][0]['tag']);
                self::assertNotNull(Hilos::$rt->hilosUsedStringGroups['Menu:more']);

                try {
                    $failure = $this->answerJoin($socket, static function (): void {
                        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=');
                    });
                    self::assertEquals(new GroupSubscriptionErrorSignalData(
                        self::STRINGS_GROUP, 500, 'internal_error', 'Internal error during group subscription', 2,
                    ), $failure);
                } finally {
                    putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
                }
                $empty = $this->answerJoin($socket, fn () => $this->decide(null, null, 3));
                self::assertInstanceOf(GroupResponseSignalData::class, $empty);
                self::assertSame(3, $empty->translationRevision);
                self::assertSame(['strings' => []], $empty->payload->toArray());
            });
        } finally {
            $socket->close();
        }
    }

    public function testRefreshUsesTheRequestedVariantAndOnlyAConfirmedNewerDecisionRetiresIt(): void
    {
        $decision = TabTranslationDecision::capture(self::TAB_ENGLISH);
        self::assertSame(1, $decision->revision);
        $request = new TranslatedGroupRefreshSignalData(
            self::TAB_ENGLISH, self::STRINGS_GROUP, $decision->generation, 'join', 2, $this->ids['ru'], $this->ids['ru-UA-locale'],
        );
        $answer = $this->refresh($request);
        self::assertSame(2, $answer->translationRevision);
        self::assertSame([
            'key' => 'greeting', 'tag' => 'ru-UA', 'params' => [], 'number' => null, 'text' => 'Привет из Киева',
        ], $answer->payload->toArray()['strings'][0]);
        self::assertTrue($decision->isCurrent(self::TAB_ENGLISH));

        $this->decide($this->ids['ru'], $this->ids['ru-UA-locale'], 2);
        $this->decide($this->ids['ru'], $this->ids['ru-RU-locale'], 3);
        self::assertNull($this->refresh($request));
        RtStaleness::mark(TabLanguageSwitchTestRuntime::tabLanguageSwitchConnections, [self::TAB_ENGLISH], 1.0);
        try {
            self::assertEquals($answer, $this->refresh($request));
        } finally {
            RtStaleness::clear(TabLanguageSwitchTestRuntime::tabLanguageSwitchConnections, [self::TAB_ENGLISH]);
        }
        $empty = $this->refresh(
            new TranslatedGroupRefreshSignalData(self::TAB_ENGLISH, self::STRINGS_GROUP, $decision->generation, 'join', 4, null, null),
        );
        self::assertSame(4, $empty->translationRevision);
        self::assertSame(['strings' => []], $empty->payload->toArray());
        self::assertNull(Hilos::$rt->hilosUsedStringGroups['Menu:more']);
    }

    /** @throws HilosException When the reference, a handshake or a delivery hop fails */
    public function testSwitchingALanguageOffFromItsCardMovesItsTabsAndSwitchingItOnBringsThemBack(): void
    {
        $page = new TabLanguageSwitchTestLanguagePage($this->i18n);
        $this->asLibrary(fn () => $page->onAction(
            'switch-off-ak',
            HilosSignalConstants::HILOS_I18N_LANGUAGE_SWITCH_OFF,
            new HilosI18nLanguageSwitchOffActionDTO($this->ids['ru']),
        ));
        $frames = $this->tick();

        $this->assertOneRestateOf($frames, [self::TAB_ACCOUNT, self::TAB_ACCOUNT_SECOND, self::TAB_CHOSEN, self::TAB_BROWSER]);
        $this->assertTold($frames, [
            self::TAB_ACCOUNT => ['en', 'en'],
            self::TAB_ACCOUNT_SECOND => ['en', 'en'],
            self::TAB_CHOSEN => ['en', 'en'],
            self::TAB_BROWSER => ['de', 'de'],
        ]);
        $this->assertChoicesHandedOver($frames, [
            self::TAB_ACCOUNT => ['ru', null],
            self::TAB_ACCOUNT_SECOND => ['ru', null],
            self::TAB_CHOSEN => ['ru', 'ru-RU'],
            self::TAB_BROWSER => null,
        ]);
        $this->assertRows([
            self::TAB_ACCOUNT => ['en', 'en'],
            self::TAB_ACCOUNT_SECOND => ['en', 'en'],
            self::TAB_CHOSEN => ['en', 'en'],
            self::TAB_BROWSER => ['de', 'de'],
            self::TAB_ENGLISH => ['en', 'en'],
        ]);
        $this->assertStoredChoices();

        $this->asLibrary(fn () => $page->onAction(
            'switch-on-ak',
            HilosSignalConstants::HILOS_I18N_LANGUAGE_SWITCH_ON,
            new HilosI18nLanguageSwitchOnActionDTO($this->ids['ru']),
        ));
        $frames = $this->tick();

        $this->assertOneRestateOf($frames, [self::TAB_ACCOUNT, self::TAB_ACCOUNT_SECOND, self::TAB_CHOSEN, self::TAB_BROWSER]);
        $this->assertTold($frames, [
            self::TAB_ACCOUNT => ['ru', 'ru-UA'],
            self::TAB_ACCOUNT_SECOND => ['ru', 'ru-UA'],
            self::TAB_CHOSEN => ['ru', 'ru-RU'],
            self::TAB_BROWSER => ['ru', 'ru-UA'],
        ]);
        $this->assertRows($this->openingRows());
        $this->assertStoredChoices();
    }

    /** Both automatic picks are decided again using the inputs saved by the opening handshakes. */
    public function testSwitchingOffTheLanguagePickedByCountryAndAddressRunsBothLaddersAgain(): void
    {
        $this->asLibrary(function (): void {
            $country = Hilos::$db->countries['ua'];
            $country->actions->switchOff();
            $country->actions->update($country->currencySymbol, $country->currencyCode, $this->ids['ru-UA-locale']);
            $country->actions->switchOn();
        });
        foreach ([self::TOKEN_COUNTRY, self::TOKEN_ADDRESS] as $token) {
            Hilos::$db->sessions->actions->createAnonymous($token);
        }

        $this->overrideConnectionCountry('UA');
        $this->handshake(self::TAB_COUNTRY, self::TOKEN_COUNTRY);
        $this->assertTold($this->carryFrames(), [self::TAB_COUNTRY => ['ru', 'ru-UA']]);
        $this->overrideConnectionCountry(null);

        $previousHosts = getenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name);
        $previousMainHost = getenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name);
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=ru=ru.example.org');
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=example.org');
        try {
            $this->handshake(self::TAB_ADDRESS, self::TOKEN_ADDRESS, 'de', origin: 'https://ru.example.org');
            $this->assertTold($this->carryFrames(), [self::TAB_ADDRESS => ['ru', 'ru']]);

            $this->asLibrary(static fn () => Hilos::$db->languages['ru']->actions->switchOff());
            $frames = $this->tick();

            $tabs = [
                self::TAB_ACCOUNT => ['en', 'en'],
                self::TAB_ACCOUNT_SECOND => ['en', 'en'],
                self::TAB_CHOSEN => ['en', 'en'],
                self::TAB_BROWSER => ['de', 'de'],
                self::TAB_COUNTRY => ['en', 'en'],
                self::TAB_ADDRESS => ['de', 'de'],
            ];
            $this->assertOneRestateOf($frames, array_keys($tabs));
            $this->assertTold($frames, $tabs);
            $this->assertRows($tabs);

            $this->asLibrary(static fn () => Hilos::$db->languages['ru']->actions->switchOn());
            $frames = $this->tick();
            $tabs = [
                self::TAB_ACCOUNT => ['ru', 'ru-UA'],
                self::TAB_ACCOUNT_SECOND => ['ru', 'ru-UA'],
                self::TAB_CHOSEN => ['ru', 'ru-RU'],
                self::TAB_BROWSER => ['ru', 'ru-UA'],
                self::TAB_COUNTRY => ['ru', 'ru-UA'],
                self::TAB_ADDRESS => ['ru', 'ru'],
            ];
            $this->assertOneRestateOf($frames, array_keys($tabs));
            $this->assertTold($frames, $tabs);
            $this->assertRows($tabs);
        } finally {
            putenv($previousHosts === false
                ? EnvConstants::HILOS_LANGUAGE_HOSTS->name
                : EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . $previousHosts);
            putenv($previousMainHost === false
                ? EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name
                : EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=' . $previousMainHost);
        }
    }

    /** @throws HilosException When the reference, a handshake or a delivery hop fails */
    public function testSwitchingAChosenVariantOffMovesItsTabDownTheRegionLadderAndOnBringsItBack(): void
    {
        $this->asLibrary(static fn () => Hilos::$db->locales['ru-RU']->actions->switchOff());
        $frames = $this->tick();

        $this->assertOneRestateOf($frames, [self::TAB_CHOSEN]);
        $this->assertTold($frames, [self::TAB_CHOSEN => ['ru', 'ru']]);
        $this->assertRows([...$this->openingRows(), self::TAB_CHOSEN => ['ru', 'ru']]);

        $this->asLibrary(static fn () => Hilos::$db->locales['ru-RU']->actions->switchOn());
        $frames = $this->tick();

        $this->assertOneRestateOf($frames, [self::TAB_CHOSEN]);
        $this->assertTold($frames, [self::TAB_CHOSEN => ['ru', 'ru-RU']]);
        $this->assertRows($this->openingRows());
        $this->assertStoredChoices();
    }

    /** @throws HilosException When the reference, a handshake or a delivery hop fails */
    public function testSwitchingACountryOffMovesTheTabsOnItsVariantsAndOnBringsThemBack(): void
    {
        $this->asLibrary(static fn () => Hilos::$db->countries['ua']->actions->switchOff());
        $frames = $this->tick();

        $this->assertOneRestateOf($frames, [self::TAB_ACCOUNT, self::TAB_ACCOUNT_SECOND, self::TAB_BROWSER]);
        $this->assertTold($frames, [
            self::TAB_ACCOUNT => ['ru', 'ru'],
            self::TAB_ACCOUNT_SECOND => ['ru', 'ru'],
            self::TAB_BROWSER => ['ru', 'ru'],
        ]);
        $this->assertRows([
            ...$this->openingRows(),
            self::TAB_ACCOUNT => ['ru', 'ru'],
            self::TAB_ACCOUNT_SECOND => ['ru', 'ru'],
            self::TAB_BROWSER => ['ru', 'ru'],
        ]);

        $this->asLibrary(static fn () => Hilos::$db->countries['ua']->actions->switchOn());
        $frames = $this->tick();

        $this->assertOneRestateOf($frames, [self::TAB_ACCOUNT, self::TAB_ACCOUNT_SECOND, self::TAB_BROWSER]);
        $this->assertTold($frames, [
            self::TAB_ACCOUNT => ['ru', 'ru-UA'],
            self::TAB_ACCOUNT_SECOND => ['ru', 'ru-UA'],
            self::TAB_BROWSER => ['ru', 'ru-UA'],
        ]);
        $this->assertRows($this->openingRows());
    }

    /**
     * Switching off a language nobody is on, and editing a switched-off locale, move no tab: the pass runs and
     * sends nothing. A switch that does move a tab, on the next tick, shows the pass is still live.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testAWriteThatMovesNoTabSendsNothing(): void
    {
        $this->asLibrary(function (): void {
            Hilos::$db->languages['de']->actions->switchOff();
            Hilos::$db->locales->actions->create(Hilos::$db->languages['de'], Hilos::$db->countries['ua'], self::formats('DD.MM.YYYY'));
        });
        $this->asLibrary(static fn () => Hilos::$db->locales['de-UA']->actions->update(self::formats('DD/MM/YYYY')));
        $frames = $this->tick();

        self::assertSame([], $this->restates($frames));
        self::assertSame([], $this->handshakeFrames($frames));
        $this->assertRows($this->openingRows());

        $this->asLibrary(static fn () => Hilos::$db->locales['ru-RU']->actions->switchOff());
        $this->assertOneRestateOf($this->tick(), [self::TAB_CHOSEN]);
    }

    /** @throws HilosException When the reference, a handshake or a delivery hop fails */
    public function testThreeSwitchesBeforeOneTickSendOneRestate(): void
    {
        $this->asLibrary(static function (): void {
            Hilos::$db->locales['ru-RU']->actions->switchOff();
            Hilos::$db->countries['ua']->actions->switchOff();
            Hilos::$db->languages['de']->actions->switchOff();
        });
        $frames = $this->tick();

        $this->assertOneRestateOf($frames, [self::TAB_ACCOUNT, self::TAB_ACCOUNT_SECOND, self::TAB_CHOSEN, self::TAB_BROWSER]);
        $this->assertTold($frames, [
            self::TAB_ACCOUNT => ['ru', 'ru'],
            self::TAB_ACCOUNT_SECOND => ['ru', 'ru'],
            self::TAB_CHOSEN => ['ru', 'ru'],
            self::TAB_BROWSER => ['ru', 'ru'],
        ]);
        self::assertSame([], $this->tick(), 'The pass ran once for the three writes');
    }

    /** @throws HilosException When the reference, a command reply, a handshake or a delivery hop fails */
    public function testTheTestCommandSwitchingALanguageOffMovesItsTabsLikeTheButton(): void
    {
        $this->asLibrary(fn () => $this->i18n->onSignalCommand(
            new CommandRequestDTO('language-off-cid', CliCommands::I18N_TEST_LANGUAGE_OFF, [I18nTestCommandConstants::FIELD_CODE => 'ru']),
            '',
            '',
        ));
        $replies = array_values(array_filter(
            $this->carryFrames(),
            static fn (SignalDTO $frame): bool => $frame->data instanceof CommandReplyDTO,
        ));
        self::assertCount(1, $replies);
        self::assertInstanceOf(CommandReplyDTO::class, $replies[0]->data);
        self::assertTrue($replies[0]->data->isOk());
        $frames = $this->tick();

        $this->assertOneRestateOf($frames, [self::TAB_ACCOUNT, self::TAB_ACCOUNT_SECOND, self::TAB_CHOSEN, self::TAB_BROWSER]);
        $this->assertTold($frames, [
            self::TAB_ACCOUNT => ['en', 'en'],
            self::TAB_ACCOUNT_SECOND => ['en', 'en'],
            self::TAB_CHOSEN => ['en', 'en'],
            self::TAB_BROWSER => ['de', 'de'],
        ]);
        $this->assertStoredChoices();
    }

    /** @throws HilosException When the reference, a handshake or a delivery hop fails */
    public function testATabClosedBetweenThePassAndTheRestateIsSkippedAndTheOthersAreTold(): void
    {
        $this->asLibrary(static fn () => Hilos::$db->languages['ru']->actions->switchOff());
        $this->asLibrary(fn () => $this->i18n->onTick());
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => Hilos::$rt->tabLanguageSwitchConnections[self::TAB_CHOSEN]->actions->unregister(),
        );
        $frames = $this->carryFrames();

        $this->assertOneRestateOf($frames, [self::TAB_ACCOUNT, self::TAB_ACCOUNT_SECOND, self::TAB_CHOSEN, self::TAB_BROWSER]);
        $this->assertTold($frames, [
            self::TAB_ACCOUNT => ['en', 'en'],
            self::TAB_ACCOUNT_SECOND => ['en', 'en'],
            self::TAB_BROWSER => ['de', 'de'],
        ]);
        self::assertFalse(isset(Hilos::$rt->tabLanguageSwitchConnections[self::TAB_CHOSEN]));
    }

    /**
     * A tab that connected while the default language had no row keeps no language; the write that brings the
     * default language gives it one, and only it.
     *
     * @throws HilosException When the reference, a handshake or a delivery hop fails
     */
    public function testATabWithoutALanguageGetsOneWhenTheDefaultLanguageAppears(): void
    {
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=es');
        Hilos::$db->sessions->actions->createAnonymous(self::TOKEN_LATE);
        $this->handshake(self::TAB_LATE, self::TOKEN_LATE);
        $late = $this->handshakeFrames($this->carryFrames());
        self::assertCount(1, $late);
        self::assertNull(self::tabLanguageOf($late[0]));
        self::assertNull(Hilos::$rt->tabLanguageSwitchConnections[self::TAB_LATE]->languageId);

        $this->asLibrary(function (): void {
            $spanish = Hilos::$db->languages->actions->create('es', 'Español', false);
            $spanish->actions->switchOn();
            $locale = Hilos::$db->locales->actions->create($spanish, null, self::formats());
            $locale->actions->switchOn();
            $this->ids['es'] = $spanish->id;
            $this->ids['es-locale'] = $locale->id;
        });
        $frames = $this->tick();

        $this->assertOneRestateOf($frames, [self::TAB_LATE]);
        $told = $this->handshakeFrames($frames);
        self::assertCount(1, $told);
        self::assertSame(self::TAB_LATE, $told[0]->targetAcceptKey);
        self::assertSame($this->ids['es'], self::tabLanguageOf($told[0])[TabLanguage::languageId]);
        self::assertSame($this->ids['es-locale'], self::tabLanguageOf($told[0])[TabLanguage::localeId]);
        self::assertSame($this->ids['es'], Hilos::$rt->tabLanguageSwitchConnections[self::TAB_LATE]->languageId);
        $this->assertRows($this->openingRows());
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
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        $this->previousAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, TabLanguageSwitchTestHilos::class);

        $this->previousRouter = Hilos::$sr;
        $this->previousRuntime = Hilos::$rt;
        Hilos::$sr = new TabLanguageSwitchTestRouter();
        Hilos::$rt = new TabLanguageSwitchTestRuntime();
        Hilos::$rt->mountFeatureRuntime([new I18nFeature()]);
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        Hilos::$rt->declareProcessWideReads();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new TabLanguageReassessment());
        $this->sessions = new TabLanguageSwitchTestSessionsLibrary();
        $this->host = new TabLanguageSwitchTestHost();
        $this->i18n = new I18nLibraryAgent();
        foreach ([$this->sessions, $this->host, $this->i18n] as $agent) {
            OwnershipDeclaration::claimAll($agent);
        }

        $this->seedReference();
        Database::sqlRun('INSERT INTO `hilos_user` (`id`, `name`, `language_id`, `locale_id`) VALUES (?, ?, ?, NULL)', [
            self::PERSON, 'Tab language switch person', $this->ids['ru'],
        ]);
        Hilos::$db->sessions->actions->createAnonymous(self::TOKEN_ACCOUNT)->actions->bindUser(self::PERSON);
        foreach ([self::TOKEN_CHOSEN, self::TOKEN_BROWSER, self::TOKEN_ENGLISH] as $token) {
            Hilos::$db->sessions->actions->createAnonymous($token);
        }
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->sessions->getId()),
            fn () => Hilos::$db->sessions->findByToken(self::TOKEN_CHOSEN)?->actions->setLanguage($this->ids['ru'], $this->ids['ru-RU-locale']),
        );

        $this->handshake(self::TAB_ACCOUNT, self::TOKEN_ACCOUNT, 'ru-UA');
        $this->carryFrames();
        $this->handshake(self::TAB_ACCOUNT_SECOND, self::TOKEN_ACCOUNT, 'ru-UA');
        $this->carryFrames();
        $this->handshake(self::TAB_CHOSEN, self::TOKEN_CHOSEN);
        $this->handshake(self::TAB_BROWSER, self::TOKEN_BROWSER, 'ru-UA,ru,de;q=0.5');
        $this->handshake(self::TAB_ENGLISH, self::TOKEN_ENGLISH, 'en-US');
        $this->carryFrames();
        $this->assertRows($this->openingRows());
        TabLanguageReassessment::reset();
    }

    /** @throws HilosException When the parent schema teardown fails */
    protected function tearDown(): void
    {
        AvailableLanguagesAudience::reset();
        TabLanguageReassessment::reset();
        foreach ([$this->sessions, $this->host, $this->i18n] as $agent) {
            TruthSourceRegistry::unregisterAgent($agent->getId());
            RtTruthSourceRegistry::unregisterAgent($agent->getId());
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($agent->getId()));
        }
        SourceChangeBus::reset();
        RtOrdinaryAdmission::reset();
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRuntime;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        if ($this->previousDefaultLanguage === false) {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        } else {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $this->previousDefaultLanguage);
        }
        self::runStubs(down: true);
        Schema::reset();

        parent::tearDown();
    }

    /**
     * @param string $key Guest connection
     * @param string $language Available language code
     * @param ?string $locale Explicit region, if selected
     * @return list<SignalDTO> Session state, actual RT changes and stamped handshake
     */
    private function guestChoice(string $key, string $language, ?string $locale = null): array
    {
        $action = HilosSignalConstants::HILOS_GUEST_LANGUAGE_CHOICE;
        $dto = Hilos::$sr->createAgentActionPayloadDTO($action, [
            GuestLanguageChoiceActionDTO::languageId => $this->ids[$language],
            GuestLanguageChoiceActionDTO::localeId => $locale === null ? null : $this->ids[$locale . '-locale'],
        ], $this->sessions::AGENT_TYPE);
        self::assertInstanceOf(GuestLanguageChoiceActionDTO::class, $dto);
        ExecutionContext::run(new ExecutionFrame(agentId: $this->sessions->getId(), acceptKey: $key),
            fn () => $this->sessions->onAgentAction($key, $action, $dto));
        $frames = $this->carryFrames();
        $this->assertTold($frames, [$key => [$language, $locale ?? $language]]);
        return $frames;
    }

    /**
     * @param array<string, array<string, mixed>> $frames Physical deliveries indexed by unique type
     * @param int $revision Decision shared by both parts
     * @param string $tag Text variant
     * @param string $heading Own page text
     * @param string $greeting Group text
     * @param int $opening Browser subscription ordinal on this socket
     */
    private function assertTranslationPair(array $frames, int $revision, string $tag, string $heading, string $greeting, int $opening = 1): void
    {
        self::assertCount(2, $frames);
        $page = $frames['page_response'];
        self::assertSame(TranslationProfilePage::PAGE, $page['page']);
        self::assertSame($opening, $page['translationOpening']);
        self::assertSame($revision, $page['translationRevision']);
        self::assertSame($tag === 'en' ? 'Profile' : 'Профиль', $page['payload']['data']['pageLabel']);
        self::assertSame([
            'strings' => [['key' => 'profile_heading', 'tag' => $tag, 'params' => [], 'number' => null, 'text' => $heading]],
            'nouns' => [],
        ], $page['payload']['data']['pageTranslations']);
        self::assertSame([
            'group' => self::STRINGS_GROUP, 'translationRevision' => $revision,
            'payload' => ['strings' => [['key' => 'greeting', 'tag' => $tag, 'params' => [], 'number' => null, 'text' => $greeting]]],
        ], $frames['group_response']);
    }

    /**
     * @param int $revision Decision the list was read for
     * @param ?string $russia Name of Russia for the reader, or null while its locale is switched off
     * @param string $ukraine Name of Ukraine for the reader
     * @return array<string, mixed> Whole answer of the language group
     */
    private function languageList(int $revision, ?string $russia, string $ukraine): array
    {
        $locale = fn (string $code, ?string $countryCode = null, ?string $countryName = null): array => [
            'id' => $this->ids[$code . '-locale'], 'code' => $code, 'countryCode' => $countryCode, 'countryName' => $countryName,
        ];

        return ['group' => self::LANGUAGES_GROUP, 'translationRevision' => $revision, 'payload' => ['languages' => [
            ['id' => $this->ids['de'], 'code' => 'de', 'nativeName' => 'Deutsch', 'locales' => [$locale('de')]],
            ['id' => $this->ids['en'], 'code' => 'en', 'nativeName' => 'English', 'locales' => [$locale('en')]],
            ['id' => $this->ids['ru'], 'code' => 'ru', 'nativeName' => 'Русский', 'locales' => [
                $locale('ru'), ...($russia === null ? [] : [$locale('ru-RU', 'ru', $russia)]), $locale('ru-UA', 'ua', $ukraine),
            ]],
        ]]];
    }

    /**
     * @param GroupSocketFixture $socket Live master applying the actual join order
     * @param Closure(): void $beforeReceipt Change between application and assembly
     * @return GroupResponseSignalData|GroupSubscriptionErrorSignalData Restored response to the accepted operation
     */
    private function answerJoin(GroupSocketFixture $socket, Closure $beforeReceipt): GroupResponseSignalData|GroupSubscriptionErrorSignalData
    {
        $generation = TabTranslationDecision::capture(self::TAB_ENGLISH)->generation;
        new GroupSubscriptionDispatcher($this->i18n)->dispatchSubscribe(
            new WebSocketGroupSubscribeSignalDTO(self::TAB_ENGLISH, self::STRINGS_GROUP),
            self::STRINGS_GROUP, $generation, static fn (): bool => true, static function (): void {},
        );
        $order = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $order);
        self::assertNull(Hilos::$sr->takeNextQueuedSignal());
        $receipt = $socket->apply($order);
        self::assertSame(ConnectionOrderResult::Applied, $receipt->groupResult);
        self::assertNotNull($receipt->groupOperationId);
        $beforeReceipt();
        ($order->complete)($receipt->groupResult, $receipt->groupOperationId);
        $answers = array_values(array_filter(
            $this->carryFrames(), static fn (SignalDTO $signal): bool => $signal->data instanceof WebSocketSignalData,
        ));
        self::assertCount(1, $answers);
        self::assertSame(self::TAB_ENGLISH, $answers[0]->data->targetAcceptKey);
        self::assertSame([
            SignalDTO::GROUP_MEMBERSHIP_GENERATION => $generation, SignalDTO::GROUP_OPERATION_ID => $receipt->groupOperationId,
            SignalDTO::RESOLVED_GROUP => self::STRINGS_GROUP,
        ], SignalDTO::groupMeta($answers[0]->meta));

        return $answers[0]->data->data;
    }

    /**
     * @param TranslatedGroupRefreshSignalData $request Socket decision independent of the worker copy
     * @return ?GroupResponseSignalData Addressed answer, absent for a superseded request
     */
    private function refresh(TranslatedGroupRefreshSignalData $request): ?GroupResponseSignalData
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH), new AgentSignalData($request),
        );
        $frames = $this->carryFrames();
        self::assertEquals($request, $frames[0]->data->data);
        if (count($frames) === 1) {
            return null;
        }
        self::assertCount(2, $frames);
        self::assertSame(SignalTypeConstants::GROUP_RESPONSE, $frames[1]->signalName->getName());
        self::assertSame(self::TAB_ENGLISH, $frames[1]->data->targetAcceptKey);
        self::assertSame('join', $frames[1]->meta[SignalDTO::GROUP_OPERATION_ID]);

        return $frames[1]->data->data;
    }

    /**
     * @param ?int $languageId Accepted language
     * @param ?int $localeId Accepted formatting locale
     * @param int $revision Expected revision on the current connection
     */
    private function decide(?int $languageId, ?int $localeId, int $revision): void
    {
        $tabs = Hilos::$rt->tabLanguageSwitchConnections;
        self::assertSame($revision, ExecutionContext::run(
            new ExecutionFrame(agentId: $this->host->getId()),
            static fn () => $tabs->actions->setTabLanguage(
                self::TAB_ENGLISH, TabLadderInputs::fromRow($tabs[self::TAB_ENGLISH]), $languageId, $localeId,
            ),
        ));
        $this->carryFrames();
    }

    /**
     * @param string $date Date format of the locale
     * @return LocaleFormats Formats of a fixture locale
     */
    private static function formats(string $date = 'YYYY-MM-DD'): LocaleFormats
    {
        return new LocaleFormats(
            $date, 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
            'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
        );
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

    /** @return array<string, array{string, string}> Language and locale codes each tab's row keeps after the opening handshakes */
    private function openingRows(): array
    {
        return [
            self::TAB_ACCOUNT => ['ru', 'ru-UA'],
            self::TAB_ACCOUNT_SECOND => ['ru', 'ru-UA'],
            self::TAB_CHOSEN => ['ru', 'ru-RU'],
            self::TAB_BROWSER => ['ru', 'ru-UA'],
            self::TAB_ENGLISH => ['en', 'en'],
        ];
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param list<string> $acceptKeys Tabs the one restate must name, in any order
     */
    private function assertOneRestateOf(array $frames, array $acceptKeys): void
    {
        $restates = $this->restates($frames);
        self::assertCount(1, $restates);
        $named = $restates[0]->acceptKeys;
        sort($named);
        sort($acceptKeys);
        self::assertSame($acceptKeys, $named);
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param array<string, array{string, string}> $tabs Language and locale codes each tab is told; no other tab is told anything
     */
    private function assertTold(array $frames, array $tabs): void
    {
        $told = [];
        foreach ($this->handshakeFrames($frames) as $frame) {
            $acceptKey = (string)$frame->targetAcceptKey;
            self::assertArrayNotHasKey($acceptKey, $told, "Tab {$acceptKey} is told once");
            $tabLanguage = self::tabLanguageOf($frame);
            self::assertNotNull($tabLanguage);
            $told[$acceptKey] = [$tabLanguage[TabLanguage::languageId], $tabLanguage[TabLanguage::localeId]];
        }
        $expected = array_map(fn (array $codes): array => [$this->ids[$codes[0]], $this->ids[$codes[1] . '-locale']], $tabs);
        ksort($told);
        ksort($expected);
        self::assertSame($expected, $told);
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @param array<string, ?array{string, ?string}> $tabs Language and locale codes of the choice each tab is handed, or null
     */
    private function assertChoicesHandedOver(array $frames, array $tabs): void
    {
        foreach ($this->handshakeFrames($frames) as $frame) {
            $codes = $tabs[(string)$frame->targetAcceptKey];
            $choice = $frame->data->toArray()[HandshakeResponseSignalData::data][HandshakeResponseSignalData::languageChoice];
            $expected = $codes === null ? null : [
                'languageId' => $this->ids[$codes[0]],
                'localeId' => $codes[1] === null ? null : $this->ids[$codes[1] . '-locale'],
            ];
            self::assertSame($expected, $choice, (string)$frame->targetAcceptKey);
        }
    }

    /** @param array<string, array{string, string}> $tabs Language and locale codes each tab's row keeps */
    private function assertRows(array $tabs): void
    {
        foreach ($tabs as $acceptKey => [$language, $locale]) {
            self::assertSame($this->ids[$language], Hilos::$rt->tabLanguageSwitchConnections[$acceptKey]->languageId, $acceptKey);
            self::assertSame($this->ids[$locale . '-locale'], Hilos::$rt->tabLanguageSwitchConnections[$acceptKey]->localeId, $acceptKey);
        }
    }

    /** The account keeps Russian without a variant, the guest Russian in Russia: no switch writes either. */
    private function assertStoredChoices(): void
    {
        self::assertSame(
            [$this->ids['ru'], null],
            self::storedChoice('SELECT `language_id`, `locale_id` FROM `hilos_user` WHERE `id` = ?', self::PERSON),
        );
        self::assertSame(
            [$this->ids['ru'], $this->ids['ru-RU-locale']],
            self::storedChoice('SELECT `language_id`, `locale_id` FROM `hilos_session` WHERE `token` = ?', self::TOKEN_CHOSEN),
        );
    }

    /**
     * @param string $query Read of one row's language and locale
     * @param int|string $key Key of the row
     * @return array{?int, ?int} Stored language and locale ids
     * @throws DatabaseException When the read fails
     */
    private static function storedChoice(string $query, int|string $key): array
    {
        Database::sql($query, [$key]);
        $row = Database::row();
        self::assertNotNull($row);

        return [
            $row['language_id'] === null ? null : (int)$row['language_id'],
            $row['locale_id'] === null ? null : (int)$row['locale_id'],
        ];
    }

    /**
     * @param Closure(): mixed $work Writes of the reference
     * @throws HilosException When an action refuses
     */
    private function asLibrary(Closure $work): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: $this->i18n->getId()), $work);
    }

    /**
     * @return list<SignalDTO> All frames observed during the library's tick and the hops after it
     * @throws HilosException When a delivery hop fails
     */
    private function tick(): array
    {
        $this->asLibrary(fn () => $this->i18n->onTick());

        return $this->carryFrames();
    }

    /** @throws HilosException When an action refuses */
    private function seedReference(): void
    {
        $this->asLibrary(function (): void {
            foreach (['en' => 'English', 'ru' => 'Русский', 'de' => 'Deutsch'] as $code => $nativeName) {
                $language = Hilos::$db->languages->actions->create($code, $nativeName, false);
                $language->actions->switchOn();
                $locale = Hilos::$db->locales->actions->create($language, null, self::formats());
                $locale->actions->switchOn();
                $this->ids[$code] = $language->id;
                $this->ids[$code . '-locale'] = $locale->id;
            }
            foreach (['ua' => ['₴', 'UAH', 'ru-UA'], 'ru' => ['₽', 'RUB', 'ru-RU']] as $code => [$symbol, $currency, $localeCode]) {
                $country = Hilos::$db->countries->actions->create($code, $symbol, $currency);
                $country->actions->switchOn();
                $locale = Hilos::$db->locales->actions->create(Hilos::$db->languages['ru'], $country, self::formats());
                $locale->actions->switchOn();
                $this->ids[$localeCode . '-locale'] = $locale->id;
            }
        });
    }

    /** @param ?string $country The country new connections arrive from, or null to clear it */
    private function overrideConnectionCountry(?string $country): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->sessions->getId()),
            fn () => $this->sessions->onSignalCommand(
                new CommandRequestDTO('connection-country-cid', CliCommands::I18N_TEST_CONNECTION_COUNTRY, [
                    I18nTestCommandConstants::FIELD_COUNTRY => $country,
                ]),
                '',
                '',
            ),
        );
        $replies = array_values(array_filter(
            $this->carryFrames(),
            static fn (SignalDTO $frame): bool => $frame->data instanceof CommandReplyDTO,
        ));
        self::assertCount(1, $replies);
        self::assertInstanceOf(CommandReplyDTO::class, $replies[0]->data);
        self::assertTrue($replies[0]->data->isOk());
    }

    /**
     * @param string $acceptKey Tab arriving
     * @param string $token Browser cookie token
     * @param ?string $acceptLanguage What the browser sent in Accept-Language, or null when it sent no header
     * @param ?string $origin Origin sent by the browser, or null when it sent no header
     */
    private function handshake(string $acceptKey, string $token, ?string $acceptLanguage = null, ?string $origin = null): void
    {
        $handshake = WebSocketHandshakeSignalDTO::fromArray(new WebSocketHandshakeSignalDTO(
            headers: array_filter([
                strtolower(HttpConstants::HEADER_ACCEPT_LANGUAGE) => $acceptLanguage,
                strtolower(HttpConstants::HEADER_ORIGIN) => $origin,
            ], static fn (?string $value): bool => $value !== null),
            acceptKey: $acceptKey,
            cookies: [],
            clientIp: null,
            sessionToken: $token,
        )->toArray());
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->sessions->getId()),
            fn () => $this->sessions->onSignalHandshake($handshake, 'test', 'handshake'),
        );
    }

    /** @return list<SignalDTO> All frames observed, including the real intermediate hops */
    private function carryFrames(): array
    {
        $frames = [];
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signal = SignalDTO::fromArray($queued->toArray());
            $frames[] = $signal;
            $this->announceRow($queued);
            if ($signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL) {
                continue;
            }
            $destinations = Hilos::$sr->getDestinations($signal);
            self::assertCount(1, $destinations);
            self::assertInstanceOf(AgentDestination::class, $destinations[0]);
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            $agent = match ($destinations[0]->agentType) {
                TabLanguageSwitchTestSessionsLibrary::AGENT_TYPE => $this->sessions,
                TabLanguageSwitchTestHost::AGENT_TYPE => $this->host,
                HilosAgentType::HILOS_I18N_LIBRARY => $this->i18n,
                default => self::fail('Unexpected destination: ' . $destinations[0]->agentType),
            };
            ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static fn () => $agent->onSignalAgent(
                $signal->data, SignalSource::describe($signal->signalSource), $signal->signalName->getName(),
            ));
        }

        return $frames;
    }

    /**
     * Tells the sessions library a runtime row changed, as its worker does once its copy holds the change:
     * the library remembers a tab from its handshake until the tab's row arrives (HIL-3030).
     *
     * @param SignalDTO $signal Carried signal; one that announces no row is ignored
     */
    private function announceRow(SignalDTO $signal): void
    {
        $change = $signal->data;
        ExecutionContext::run(new ExecutionFrame(agentId: $this->sessions->getId()), fn () => match (true) {
            $change instanceof RtSyncCreatedSignalData
                => $this->sessions->onSignalRtSyncCreated($change, SignalSource::RT, SignalConstants::RT_SYNC_CREATED),
            $change instanceof RtSyncUpdatedSignalData
                => $this->sessions->onSignalRtSyncUpdated($change, SignalSource::RT, SignalConstants::RT_SYNC_UPDATED),
            $change instanceof RtSyncDeletedSignalData
                => $this->sessions->onSignalRtSyncDeleted($change, SignalSource::RT, SignalConstants::RT_SYNC_DELETED),
            default => null,
        });
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @return list<TabSessionsRestateSignalData> Asks of the i18n library to restate the sessions of tabs
     */
    private function restates(array $frames): array
    {
        $restates = [];
        foreach ($frames as $signal) {
            if ($signal->signalName->getName() !== HilosSignalConstants::HILOS_TAB_SESSIONS_RESTATE) {
                continue;
            }
            self::assertSame(SignalTypeConstants::AGENT_SIGNAL, $signal->signalType->getType());
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            self::assertInstanceOf(TabSessionsRestateSignalData::class, $signal->data->data);
            $restates[] = $signal->data->data;
        }

        return $restates;
    }

    /**
     * @param list<SignalDTO> $frames Observed queue
     * @return list<WebSocketSignalData> Actual stamped handshake replies
     */
    private function handshakeFrames(array $frames): array
    {
        $handshakes = [];
        foreach ($frames as $signal) {
            if ($signal->signalName->getName() !== TabLanguageSwitchTestHost::HANDSHAKE_RESPONSE) {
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

/** The sessions library's production behavior, without overrides. */
final class TabLanguageSwitchTestSessionsLibrary extends AbstractSessionsLibraryAgent
{
    public const string AGENT_TYPE = 'tab_language_switch_test_sessions';
}

/** Minimal project session receiver, using the framework's identity builder and stamped send. */
final class TabLanguageSwitchTestHost extends AbstractAgent
{
    public const string AGENT_TYPE = 'tab_language_switch_test_host';
    public const string HANDSHAKE_RESPONSE = 'handshake_response';
    public const array AGENT_SIGNALS = [HilosSignalConstants::HILOS_SESSION_STATE => SessionStateSignalData::class];
    public const array OWNS_RT = [TabLanguageSwitchTestRuntime::tabLanguageSwitchConnections => TruthSourceOperation::ALL];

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
                $connections = Hilos::$rt->tabLanguageSwitchConnections;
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

/** Language card of the fixture project, served by the i18n library. */
final class TabLanguageSwitchTestLanguagePage extends AbstractHilosI18nLanguagePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

/** Fixture project with the I18N feature, holding the three agents of the harness. */
abstract class TabLanguageSwitchTestHilos extends Hilos
{
    public const array AGENTS = [
        TabLanguageSwitchTestSessionsLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => TabLanguageSwitchTestSessionsLibrary::class],
        TabLanguageSwitchTestHost::AGENT_TYPE => [AgentRegistryKey::WORKER => TabLanguageSwitchTestHost::class],
        HilosAgentType::HILOS_I18N_LIBRARY => [AgentRegistryKey::WORKER => I18nLibraryAgent::class],
    ];

    public const array PAGES = [TranslationProfilePage::PAGE => TranslationProfilePage::class];
    public const array GROUPS = [
        TabLanguageSwitchTestStrings::GROUP => TabLanguageSwitchTestStrings::class,
        TabLanguageSwitchTestLanguages::GROUP => TabLanguageSwitchTestLanguages::class,
    ];

    protected const array FEATURES = [HilosFeature::I18N];
    protected const ?string TRANSLATION_CATALOG = TabLanguageSwitchTestCatalog::class;
}

final class TabLanguageSwitchTestLanguages extends AbstractHilosLanguagesGroup
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

final class TabLanguageSwitchTestStrings extends AbstractHilosStringsGroup
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

final class TabLanguageSwitchTestCatalog implements CatalogProviderInterface
{
    /** @return array<string, mixed> A key containing a separator and two distinct text variants */
    public static function getCatalog(): array
    {
        return [
            ...TranslationProfileCatalog::getCatalog(),
            TranslationKey::GROUPS => [
                'Menu:more' => [
                    TranslationKey::PURPOSE => 'Regional menu',
                    TranslationKey::STRINGS => [
                        'greeting' => [
                            TranslationKey::TEXT => [
                                'ru-UA' => 'Привет из Киева', 'ru-RU' => 'Привет из Москвы', 'ru' => 'Привет', 'en' => 'Hello',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}

/** Uses ordinary topology resolution against the fixture project registry. */
final class TabLanguageSwitchTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture topology owner */
    protected function hilosClass(): string
    {
        return TabLanguageSwitchTestHilos::class;
    }
}

/** @property-read TabLanguageSwitchTestConnections $tabLanguageSwitchConnections Fixture sockets */
final class TabLanguageSwitchTestRuntime extends RtContext
{
    public const string tabLanguageSwitchConnections = 'tabLanguageSwitchConnections';

    /**
     * Mounts a fully represented session-stage collection; every mutation uses actions.
     *
     * @throws HilosException When the fixture collection cannot be represented
     */
    public function configure(): void
    {
        $this->_stateCollections[self::tabLanguageSwitchConnections] = TabLanguageSwitchTestConnectionStates::init();
        $this->setRepresent(self::tabLanguageSwitchConnections, TabLanguageSwitchTestConnections::class,
            TabLanguageSwitchTestConnectionsActions::class, TabLanguageSwitchTestConnectionActions::class);
    }
}

/** Session-stage rows, with no extra fields. */
final class TabLanguageSwitchTestConnectionStates extends StateSessionConnections
{
    public const string STATE_CLASS = TabLanguageSwitchTestConnectionState::class;
}

/** Session-stage row with an empty project half. */
final class TabLanguageSwitchTestConnectionState extends StateSessionConnection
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
 * @extends HilosSessionConnections<TabLanguageSwitchTestConnection, TabLanguageSwitchTestConnectionsActions>
 */
final class TabLanguageSwitchTestConnections extends HilosSessionConnections
{
    /**
     * @param RtState $state Session-stage state row
     * @return TabLanguageSwitchTestConnection Read-only fixture connection
     */
    protected function createRtItem(RtState $state): TabLanguageSwitchTestConnection
    {
        return new TabLanguageSwitchTestConnection($state);
    }
}

/** @extends HilosSessionConnection<TabLanguageSwitchTestConnectionState> */
final class TabLanguageSwitchTestConnection extends HilosSessionConnection
{
}

/**
 * Session registration and the tab language use the inherited guarded collection actions.
 *
 * @property-read TabLanguageSwitchTestConnectionStates $stateCollection Backing fixture sockets
 */
final class TabLanguageSwitchTestConnectionsActions extends HilosSessionConnectionsActions
{
}

/** Connection changes and removal use the inherited guarded item actions. */
final class TabLanguageSwitchTestConnectionActions extends HilosConnectionActions
{
}
