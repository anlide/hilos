<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Generator;
use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\Impersonation\ImpersonationSettings;
use Hilos\Auth\Impersonation\ImpersonationSettingsCatalog;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Method\AuthMethodDirectory;
use Hilos\Auth\Method\AuthMethodSettingsCatalog;
use Hilos\Auth\Method\PasskeyAddressPolicy;
use Hilos\Auth\Session\AbstractSessionConnectionsAgent;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\Definition\AuthFeature;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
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
use Hilos\Database\Entity\Item\UserVerification as EntityUserVerification;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Verification\VerificationType;
use Hilos\Database\View\Item\Language;
use Hilos\Database\View\Item\Locale;
use Hilos\Fs\Context\FsContext;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Translation\TabTranslations;
use Hilos\I18n\Weekday;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections as StateSessionConnections;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\State\Item\HilosSessionConnection as StateSessionConnection;
use Hilos\Runtime\State\Item\RegistrationWaiter as StateRegistrationWaiter;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\HilosSessionConnectionsActions;
use Hilos\Runtime\View\Actions\Item\HilosSessionConnectionActions;
use Hilos\Runtime\View\Collection\HilosSessionConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosSessionConnection;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Theme\ThemeSettingsCatalog;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\TimeHelper;
use LogicException;
use ReflectionProperty;

/**
 * The handshake response the framework stamps is the frame of its wire contract sample (HIL-2571).
 *
 * Each case is one tab's handshake through the real sessions library, carried by the ordinary
 * declarative router to a minimal project host that answers it with the framework's stamped send,
 * as every demo does ({@see AbstractAgent::sendHandshakeResponse()}); the queued response leaves
 * through the daemon's real frame encoder. The harness is the form of
 * {@see TabLanguageHandshakeIntegrationTest}, copied so the two cases stand apart.
 *
 * The guest connects first without I18N and then with it. Until the person case seeds Spanish,
 * the default language has no row, including during registration. The person chose German and
 * opened the German address. The impersonated person uses the default language. The administrator
 * connects last, after changes to the admin view mode, theme, passkey and impersonation settings.
 */
final class HandshakeResponseIntegrationTest extends HilosSessionIntegrationTestCase
{
    private const array TABLES = ['hilos_language', 'hilos_country', 'hilos_locale', 'hilos_user_verification'];
    private const string REFERENCE_OWNER = 'test-agent:handshake-response-reference';
    private const string SETTINGS_OWNER = 'test-agent:handshake-response-settings';
    private const int PERSON = 7;
    private const int REPRESENTED = 8;
    private const int ADMINISTRATOR = 9;
    private const string TOKEN_GUEST = '0123456789abcdef0123456789abcdef';
    private const string TOKEN_REGISTERING = '11223344556677889900aabbccddeeff';
    private const string TOKEN_PERSON = 'fedcba9876543210fedcba9876543210';
    private const string TOKEN_IMPERSONATED = '00112233445566778899aabbccddeeff';
    private const string TOKEN_ADMIN = 'ffeeddccbbaa99887766554433221100';
    private const string TAB_GUEST = 'handshake-response-guest';
    private const string TAB_REGISTERING = 'handshake-response-registration-code';
    private const string TAB_PERSON = 'handshake-response-person';
    private const string TAB_IMPERSONATED = 'handshake-response-impersonated';
    private const string TAB_ADMIN = 'handshake-response-admin';
    private const string REGISTERING_EMAIL = 'registering@example.org';
    private const int HOLD_TTL_SECONDS = 600;
    private const int COOLDOWN_SECONDS = 60;
    private const string ORIGIN_DE = 'https://de.example.org';

    /** @var array<string, string> Environment every case is stamped under, by variable */
    private const array ENVIRONMENT = [
        EnvConstants::HILOS_DEFAULT_LANGUAGE->name => 'es',
        EnvConstants::HILOS_LANGUAGE_HOSTS->name => 'de=de.example.org',
        EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name => 'example.org',
        EnvConstants::MAIL_TRANSPORT->name => 'smtp',
        EnvConstants::HILOS_VERIFICATION_RESEND_COOLDOWN_SEC->name => '60',
        EnvConstants::HILOS_VERIFICATION_SEND_WINDOW_SEC->name => '3600',
    ];

    /** @var array<string, bool|string> Settings the administrator's case writes, each off its default, by key */
    private const array ADMIN_SETTINGS = [
        ThemeSettingsCatalog::SWITCHING_ENABLED_KEY => false,
        ThemeSettingsCatalog::DEFAULT_THEME_KEY => ThemeSettingsCatalog::DARK,
        PasskeyAddressPolicy::SETTING_KEY => true,
        ImpersonationSettings::SCOPE_KEY => ImpersonationSettings::SCOPE_VIEW,
        ImpersonationSettings::CARRY_ADMIN_KEY => true,
        ImpersonationSettings::ALLOWED_KEY => false,
        ImpersonationSettings::ACCOUNT_ACCESS_KEY => true,
        ImpersonationSettings::BLOCKED_KEY => false,
        ImpersonationSettings::FROZEN_KEY => false,
        ImpersonationSettings::EQUAL_KEY => false,
    ];

    private HandshakeResponseTestSessionsLibrary $sessions;
    private HandshakeResponseTestHost $host;
    private ?SignalRouter $previousRouter = null;
    private ?RtContext $previousRuntime = null;
    private ?FsContext $previousFs = null;
    private ?SettingsAccessor $previousSetting = null;
    private string $previousAppClass;

    /** @var array<string, string|false> Environment before the case, by variable */
    private array $previousEnvironment = [];

    /**
     * The response of each tab, read as the text the daemon writes to its socket, is the frame of the wire contract
     * sample: the identity of the session and every stamped block.
     */
    public function testSendsTheHandshakeResponseFramesOfItsWireContractSample(): void
    {
        WireContract::read('frame/handshake_response.json')->prove([
            'without-i18n' => function (WireContractCase $case): void {
                $app = new ReflectionProperty(Hilos::class, 'appClass');
                $app->setValue(null, HandshakeResponseWithoutI18nTestHilos::class);
                try {
                    $signal = $this->handshakeResponse(self::TAB_GUEST, self::TOKEN_GUEST);
                    self::assertNull($signal->data->data->translationRevision);
                    $case->assertSent(WireContractServer::frame($signal));
                } finally {
                    $app->setValue(null, HandshakeResponseTestHilos::class);
                }
            },
            'guest' => fn (WireContractCase $case) => $case->assertSent(
                WireContractServer::frame($this->handshakeResponse(self::TAB_GUEST, self::TOKEN_GUEST)),
            ),
            'registration-code' => function (WireContractCase $case): void {
                $issuedAt = TimeHelper::nowMs();
                $expiresAt = $issuedAt + self::HOLD_TTL_SECONDS * TimeConstants::MS_PER_SECOND;
                $this->seedPendingRegistration(self::TOKEN_REGISTERING, self::REGISTERING_EMAIL, $issuedAt, $expiresAt);
                $signal = $this->handshakeResponse(self::TAB_REGISTERING, self::TOKEN_REGISTERING);
                $case->assertSent(WireContractServer::frame($signal));

                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertInstanceOf(HandshakeResponseSignalData::class, $signal->data->data);
                $step = $signal->data->data->pendingAuthStep;
                self::assertNotNull($step);
                self::assertSame($expiresAt, $step[HandshakeResponseSignalData::expiresAt]);
                self::assertSame(
                    $issuedAt + self::COOLDOWN_SECONDS * TimeConstants::MS_PER_SECOND,
                    $step[HandshakeResponseSignalData::resendAt],
                );
            },
            'person' => function (WireContractCase $case): void {
                $this->seedLanguage('es', 'Español');
                $case->assertSent(WireContractServer::frame($this->handshakeResponse(self::TAB_PERSON, self::TOKEN_PERSON, self::ORIGIN_DE)));
            },
            'impersonated' => fn (WireContractCase $case) => $case->assertSent(
                WireContractServer::frame($this->handshakeResponse(self::TAB_IMPERSONATED, self::TOKEN_IMPERSONATED)),
            ),
            'admin' => function (WireContractCase $case): void {
                ExecutionContext::run(new ExecutionFrame(agentId: self::SETTINGS_OWNER), static function (): void {
                    foreach (self::ADMIN_SETTINGS as $key => $value) {
                        Hilos::$db->settings->actions->add($key, $value, Hilos::$setting->catalog());
                    }
                });
                Hilos::$rt->hilosAdminViewModeRuntime->actions->set(true);
                $case->assertSent(WireContractServer::frame($this->handshakeResponse(self::TAB_ADMIN, self::TOKEN_ADMIN)));
            },
        ]);
    }

    /** Moving a guest socket to a person's session queues one identity diff followed by a cutoff for the previous generation. */
    public function testAppliesAnotherSessionIdentityWithOneRuntimeUpdate(): void
    {
        $guestSession = Hilos::$db->sessions->findByToken(self::TOKEN_GUEST);
        $personSession = Hilos::$db->sessions->findByToken(self::TOKEN_PERSON);
        self::assertNotNull($guestSession);
        self::assertNotNull($personSession);
        self::assertNotSame($guestSession->id, $personSession->id);
        self::assertNotSame($guestSession->token, $personSession->token);
        self::assertNull($guestSession->userId);
        self::assertSame(self::PERSON, $personSession->userId);

        $owner = new ExecutionFrame(agentId: $this->host->getId());
        $connection = ExecutionContext::run(
            $owner,
            static fn () => Hilos::$rt->handshakeResponseConnections->actions->register(
                self::TAB_GUEST, $guestSession->userId, $guestSession->token, $guestSession->id,
            ),
        );
        self::assertInstanceOf(HandshakeResponseTestConnection::class, $connection);
        $previousGeneration = $connection->membershipGeneration;
        $this->carryFrames();

        ExecutionContext::run(
            $owner,
            static fn () => $connection->actions->applySessionIdentity($personSession->id, $personSession->userId, $personSession->token),
        );

        $events = $this->carryFrames();
        self::assertCount(2, $events);
        [$update, $leave] = [$events[0]->data, $events[1]->data];
        self::assertInstanceOf(RtSyncUpdatedSignalData::class, $update);
        self::assertSame(HandshakeResponseTestRuntime::handshakeResponseConnections, $update->collectionKey);
        self::assertSame(self::TAB_GUEST, $update->stateId);
        self::assertEquals([
            StateSessionConnection::sessionId => $personSession->id,
            StateSessionConnection::sessionToken => $personSession->token,
            StateSessionConnection::userId => $personSession->userId,
            StateSessionConnection::membershipGeneration => $previousGeneration + 1,
        ], $update->rowValues()->toNative());
        self::assertInstanceOf(GroupLeaveAllSignalData::class, $leave);
        self::assertSame([self::TAB_GUEST], $leave->acceptKeys);
        self::assertSame($previousGeneration, $leave->throughMembershipGeneration);
    }

    public function testTheSameLanguageNeedsAcceptanceAfterIdentityChangesAndCloseEndsTheRow(): void
    {
        $this->seedLanguage('es', 'Español');
        $guest = $this->handshakeResponse(self::TAB_GUEST, self::TOKEN_GUEST, self::ORIGIN_DE);
        self::assertSame(1, $guest->data->data->translationRevision);
        $row = Hilos::$rt->handshakeResponseConnections[self::TAB_GUEST];
        self::assertSame(0, $row->translationGeneration);
        $language = TabTranslations::forConnection(self::TAB_GUEST);
        self::assertNotNull($language);
        $session = Hilos::$db->sessions->findByToken(self::TOKEN_PERSON);
        self::assertNotNull($session);
        $owner = new ExecutionFrame(agentId: $this->host->getId());
        ExecutionContext::run(
            $owner,
            static fn () => $row->actions->applySessionIdentity($session->id, $session->userId, $session->token),
        );
        self::assertSame(1, $row->membershipGeneration);
        self::assertSame(0, $row->translationGeneration);
        self::assertSame(1, $row->translationRevision);
        self::assertSame($language->languageId, $row->languageId);
        self::assertNull(TabTranslations::forConnection(self::TAB_GUEST));

        $person = $this->handshakeResponse(self::TAB_GUEST, self::TOKEN_PERSON, self::ORIGIN_DE);
        self::assertSame($guest->data->data->tabLanguage, $person->data->data->tabLanguage);
        self::assertSame(2, $person->data->data->translationRevision);
        self::assertSame(1, $row->translationGeneration);
        self::assertSame($language->languageId, TabTranslations::forConnection(self::TAB_GUEST)?->languageId);

        ExecutionContext::run($owner, function () use ($session): void {
            $this->host->onSignalConnectionClose(new WebSocketCloseSignalDTO(self::TAB_GUEST), 'test', 'close');
            $frame = new SessionStateSignalData($session->token, $session->id, $session->userId, [self::TAB_GUEST]);
            $this->host->onSignalAgent(new AgentSignalData($frame), 'test', HilosSignalConstants::HILOS_SESSION_STATE);
        });
        self::assertNull(Hilos::$rt->handshakeResponseConnections[self::TAB_GUEST]);
        foreach ($this->carryFrames() as $signal) {
            self::assertNotSame(HandshakeResponseTestHost::HANDSHAKE_RESPONSE, $signal->signalName->getName());
        }
    }

    public function testADeferredGuestResponseKeepsTheDecisionItWasQueuedWith(): void
    {
        $this->seedLanguage('es', 'Español');
        $first = $this->handshakeResponse(self::TAB_GUEST, self::TOKEN_GUEST);
        $session = Hilos::$db->sessions->findByToken(self::TOKEN_GUEST);
        self::assertNotNull($session);
        $frame = new SessionStateSignalData($session->token, $session->id, null, [self::TAB_GUEST]);
        ExecutionContext::run(new ExecutionFrame(agentId: $this->host->getId()), fn () => $this->host->sendHandshakeResponse(
            HandshakeResponseTestHost::HANDSHAKE_RESPONSE, self::TAB_GUEST, new HandshakeResponseSignalData(), $frame,
        ));
        $operation = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $operation);
        $queued = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($queued);
        $receipt = Hilos::$sr->groupReplyReceipt($queued);
        self::assertNotNull($receipt);
        self::assertSame($operation->socketReplies, $receipt);
        self::assertTrue($receipt->isPending());
        $receipt->hold($queued);

        $next = $this->handshakeResponse(self::TAB_GUEST, self::TOKEN_GUEST, self::ORIGIN_DE);
        self::assertSame(2, $next->data->data->translationRevision);
        self::assertNotSame($first->data->data->tabLanguage, $next->data->data->tabLanguage);

        ($operation->complete)(ConnectionOrderResult::Absent, null);
        $released = $receipt->takeReplies();
        self::assertCount(1, $released);
        $restored = SignalDTO::fromArray($released[0]->toArray());
        self::assertInstanceOf(WebSocketSignalData::class, $restored->data);
        self::assertSame(self::TAB_GUEST, $restored->data->targetAcceptKey);
        self::assertInstanceOf(HandshakeResponseSignalData::class, $restored->data->data);
        self::assertSame(1, $restored->data->data->translationRevision);
        self::assertSame($first->data->data->tabLanguage, $restored->data->data->tabLanguage);
    }

    /** @throws HilosException When the schema or fixture setup fails */
    protected function setUp(): void
    {
        parent::setUp();

        self::runStubs(down: true);
        self::runStubs(down: false);
        Schema::reset();
        Schema::initialize();
        foreach (self::ENVIRONMENT as $variable => $value) {
            $this->previousEnvironment[$variable] = getenv($variable);
            putenv($variable . '=' . $value);
        }
        $this->previousAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, HandshakeResponseTestHilos::class);
        $this->previousFs = Hilos::$fs;
        Hilos::$fs = new HandshakeResponseTestFsContext();
        Hilos::$fs->configure();
        $this->previousSetting = Hilos::$setting;
        Hilos::$setting = new SettingsAccessor(HandshakeResponseTestSettingsCatalog::class);

        $this->previousRouter = Hilos::$sr;
        $this->previousRuntime = Hilos::$rt;
        Hilos::$sr = new HandshakeResponseTestRouter();
        Hilos::$rt = new HandshakeResponseTestRuntime();
        Hilos::$rt->mountFeatureRuntime([new AuthFeature()]);
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $this->sessions = new HandshakeResponseTestSessionsLibrary();
        $this->host = new HandshakeResponseTestHost();
        foreach ([$this->sessions, $this->host] as $agent) {
            OwnershipDeclaration::claimAll($agent);
        }
        foreach ([HilosDbContext::languages, HilosDbContext::countries, HilosDbContext::locales] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::REFERENCE_OWNER);
        }
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::SETTINGS_OWNER);
        RtTruthSourceRegistry::registerDaemon(AdminViewModeRuntime::RT_ITEM);
        [$german, $germanLocale] = $this->seedLanguage('de', 'Deutsch');
        Database::sqlRun(
            'INSERT INTO `hilos_user` (`id`, `name`, `theme_pick`, `theme_pick_initialized`, `time_zone`, `language_id`, `locale_id`) '
            . 'VALUES (?, ?, ?, 1, ?, ?, ?)',
            [self::PERSON, 'Handshake person', 'dark', 'Europe/Berlin', $german->id, $germanLocale->id],
        );
        Database::sqlRun('INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, ?)', [self::REPRESENTED, 'Represented person']);
        Database::sqlRun('INSERT INTO `hilos_user` (`id`, `name`, `admin`) VALUES (?, ?, 1)', [self::ADMINISTRATOR, 'Administrator']);
        self::seedSession(self::TOKEN_GUEST, null, self::secondsAgo(60), null);
        self::seedSession(self::TOKEN_REGISTERING, null, self::secondsAgo(60), null);
        self::seedSession(self::TOKEN_PERSON, self::PERSON, self::secondsAgo(60), null);
        self::seedSession(self::TOKEN_IMPERSONATED, self::REPRESENTED, self::secondsAgo(60), null, self::ADMINISTRATOR);
        self::seedSession(self::TOKEN_ADMIN, self::ADMINISTRATOR, self::secondsAgo(60), null);
        $this->carryFrames();
    }

    /** @throws HilosException When the parent schema teardown fails */
    protected function tearDown(): void
    {
        foreach ([$this->sessions, $this->host] as $agent) {
            TruthSourceRegistry::unregisterAgent($agent->getId());
            RtTruthSourceRegistry::unregisterAgent($agent->getId());
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($agent->getId()));
        }
        TruthSourceRegistry::unregisterAgent(self::REFERENCE_OWNER);
        TruthSourceRegistry::unregisterAgent(self::SETTINGS_OWNER);
        RtTruthSourceRegistry::unregisterDaemon(AdminViewModeRuntime::RT_ITEM);
        SourceChangeBus::reset();
        RtOrdinaryAdmission::reset();
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRuntime;
        Hilos::$fs = $this->previousFs;
        Hilos::$setting = $this->previousSetting;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        foreach ($this->previousEnvironment as $variable => $value) {
            putenv($value === false ? $variable : $variable . '=' . $value);
        }
        self::runStubs(down: true);
        Schema::reset();

        parent::tearDown();
    }

    /**
     * Carries one tab's handshake through the library and the host, and takes the one response it is sent.
     *
     * @param string $acceptKey Tab arriving
     * @param string $token Browser cookie token
     * @param ?string $origin What the browser sent in Origin - the address of the page - or null when it sent no header
     * @return SignalDTO The handshake response queued for that tab, as the daemon receives it
     */
    private function handshakeResponse(string $acceptKey, string $token, ?string $origin = null): SignalDTO
    {
        $handshake = WebSocketHandshakeSignalDTO::fromArray(new WebSocketHandshakeSignalDTO(
            headers: $origin === null ? [] : [strtolower(HttpConstants::HEADER_ORIGIN) => $origin],
            acceptKey: $acceptKey,
            cookies: [],
            clientIp: null,
            sessionToken: $token,
        )->toArray());
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->sessions->getId()),
            fn () => $this->sessions->onSignalHandshake($handshake, 'test', 'handshake'),
        );

        $responses = array_values(array_filter(
            $this->carryFrames(),
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HandshakeResponseTestHost::HANDSHAKE_RESPONSE,
        ));
        self::assertCount(1, $responses);
        self::assertEquals($this->host->getAgentSignalSource(), $responses[0]->signalSource);
        self::assertSame([], $responses[0]->meta);
        self::assertSame(SignalTypeConstants::WS_USER, $responses[0]->signalType->getType());
        self::assertInstanceOf(WebSocketSignalData::class, $responses[0]->data);
        self::assertSame($acceptKey, $responses[0]->data->targetAcceptKey);
        self::assertInstanceOf(HandshakeResponseSignalData::class, $responses[0]->data->data);
        self::assertSame(Hilos::$rt->handshakeResponseConnections[$acceptKey]->translationRevision, $responses[0]->data->data->translationRevision);

        return $responses[0];
    }

    /**
     * Seeds a guest's pending registration wait, live hold, and issued confirmation challenge.
     *
     * @param string $token Guest session token
     * @param string $email Normalized email being registered
     * @param int $issuedAt Epoch milliseconds the confirmation code was issued
     * @param int $expiresAt Epoch milliseconds the hold and code expire
     * @throws DatabaseException When a fixture write fails
     */
    private function seedPendingRegistration(string $token, string $email, int $issuedAt, int $expiresAt): void
    {
        Database::sqlRun(
            'UPDATE `hilos_session` SET `pending_registration_identifier` = ?, `pending_registration_since` = ? WHERE `token` = ?',
            [$email, $issuedAt, $token],
        );
        Database::sqlRun(
            'INSERT INTO `hilos_registration_reservation` '
            . '(`type`, `identifier`, `session_token`, `expires_at`, `created_at`) VALUES (?, ?, ?, ?, ?)',
            [IdentityType::PASSWORD, $email, $token, $expiresAt, $issuedAt],
        );
        Database::sqlRun(
            'INSERT INTO `' . EntityUserVerification::_table . '` '
            . '(`' . EntityUserVerification::type . '`, `' . EntityUserVerification::identifier . '`, `'
            . EntityUserVerification::code_hash . '`, `' . EntityUserVerification::attempts . '`, `'
            . EntityUserVerification::expires_at . '`, `' . EntityUserVerification::created_at . '`) '
            . 'VALUES (?, ?, ?, 0, ?, ?)',
            [VerificationType::REGISTER_CONFIRM, $email, password_hash('123456', PASSWORD_BCRYPT), $expiresAt, $issuedAt],
        );
    }

    /**
     * @param string $code Language code
     * @param string $nativeName Native name
     * @return array{Language, Locale} Switched-on language, written left to right, and its switched-on countryless locale
     * @throws HilosException When an action refuses
     */
    private function seedLanguage(string $code, string $nativeName): array
    {
        return ExecutionContext::run(new ExecutionFrame(agentId: self::REFERENCE_OWNER), static function () use ($code, $nativeName): array {
            $language = Hilos::$db->languages->actions->create($code, $nativeName, false);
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

    /** @return list<SignalDTO> All frames observed, including the real intermediate hops */
    private function carryFrames(): array
    {
        $frames = [];
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signal = SignalDTO::fromArray($queued->toArray());
            self::assertEquals($queued->signalSource, $signal->signalSource);
            self::assertSame($queued->signalName->getName(), $signal->signalName->getName());
            self::assertSame($queued->signalType->getType(), $signal->signalType->getType());
            self::assertSame($queued->meta, $signal->meta);
            $frames[] = $signal;
            if ($signal->signalType->getType() !== SignalTypeConstants::AGENT_SIGNAL) {
                continue;
            }
            $destinations = Hilos::$sr->getDestinations($signal);
            self::assertCount(1, $destinations);
            self::assertInstanceOf(AgentDestination::class, $destinations[0]);
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            $agent = match ($destinations[0]->agentType) {
                HandshakeResponseTestSessionsLibrary::AGENT_TYPE => $this->sessions,
                HandshakeResponseTestHost::AGENT_TYPE => $this->host,
                default => self::fail('Unexpected destination: ' . $destinations[0]->agentType),
            };
            ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static fn () => $agent->onSignalAgent(
                $signal->data, SignalSource::describe($signal->signalSource), $signal->signalName->getName(),
            ));
        }

        return $frames;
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
final class HandshakeResponseTestSessionsLibrary extends AbstractSessionsLibraryAgent
{
    public const string AGENT_TYPE = 'handshake_response_test_sessions';
    public const array OWNS_RT = [
        ...parent::OWNS_RT,
        StateRegistrationWaiter::RT_COLLECTION => TruthSourceOperation::ALL,
    ];
}

/** Minimal project session receiver, using the framework's identity builder and stamped send. */
final class HandshakeResponseTestHost extends AbstractSessionConnectionsAgent
{
    public const string AGENT_TYPE = 'handshake_response_test_host';
    public const string HANDSHAKE_RESPONSE = 'handshake_response';
    public const array AGENT_SIGNALS = [HilosSignalConstants::HILOS_SESSION_STATE => SessionStateSignalData::class];
    public const array OWNS_RT = [HandshakeResponseTestRuntime::handshakeResponseConnections => TruthSourceOperation::ALL];

    /** @return string Signal carrying this project's handshake */
    protected function sessionHandshakeSignalName(): string
    {
        return self::HANDSHAKE_RESPONSE;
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
                $this->applySessionState($data->data);
                return;
            default:
                throw new AgentUnknownSignalException($name);
        }
    }
}

/** Fixture project with the I18N feature, holding the two agents of the harness. */
abstract class HandshakeResponseTestHilos extends Hilos
{
    public const array AGENTS = [
        HandshakeResponseTestSessionsLibrary::AGENT_TYPE => [AgentRegistryKey::WORKER => HandshakeResponseTestSessionsLibrary::class],
        HandshakeResponseTestHost::AGENT_TYPE => [AgentRegistryKey::WORKER => HandshakeResponseTestHost::class],
    ];

    protected const array FEATURES = [HilosFeature::I18N];

    protected const string AUTH_METHOD_DIRECTORY = HandshakeResponseTestAuthMethodDirectory::class;
}

/** Same handshake and sign-in configuration with the language feature off. */
abstract class HandshakeResponseWithoutI18nTestHilos extends HandshakeResponseTestHilos
{
    protected const array FEATURES = [];
}

/** The settings a handshake response is stamped with: impersonation, theme and the sign-in method set, at their defaults. */
final class HandshakeResponseTestSettingsCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> The framework's fragments, as a project folds them */
    public static function getCatalog(): array
    {
        return [...ImpersonationSettingsCatalog::getCatalog(), ...ThemeSettingsCatalog::getCatalog(), ...AuthMethodSettingsCatalog::getCatalog()];
    }
}

/** The sign-in method the fixture project has wired: a password. */
final class HandshakeResponseTestAuthMethodDirectory extends AuthMethodDirectory
{
    /** @return list<string> Method keys of the fixture project */
    protected static function methods(): array
    {
        return [...parent::methods(), AuthMethodKey::PASSWORD];
    }
}

/** Uses ordinary topology resolution against the fixture project registry. */
final class HandshakeResponseTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture topology owner */
    protected function hilosClass(): string
    {
        return HandshakeResponseTestHilos::class;
    }
}

/** @property-read HandshakeResponseTestConnections $handshakeResponseConnections Fixture sockets */
final class HandshakeResponseTestRuntime extends RtContext
{
    public const string handshakeResponseConnections = 'handshakeResponseConnections';

    /**
     * Mounts a fully represented session-stage collection; every mutation uses actions.
     *
     * @throws HilosException When the fixture collection cannot be represented
     */
    public function configure(): void
    {
        $this->_stateCollections[self::handshakeResponseConnections] = HandshakeResponseTestConnectionStates::init();
        $this->setRepresent(self::handshakeResponseConnections, HandshakeResponseTestConnections::class,
            HandshakeResponseTestConnectionsActions::class, HandshakeResponseTestConnectionActions::class);
    }
}

/** Session-stage rows, with no extra fields. */
final class HandshakeResponseTestConnectionStates extends StateSessionConnections
{
    public const string STATE_CLASS = HandshakeResponseTestConnectionState::class;
}

/** Session-stage row with an empty project half. */
final class HandshakeResponseTestConnectionState extends StateSessionConnection
{
    /** @return string Collection key carried by fixture RT sync updates */
    public static function getRtCollectionKey(): string
    {
        return HandshakeResponseTestRuntime::handshakeResponseConnections;
    }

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
 * @extends HilosSessionConnections<HandshakeResponseTestConnection, HandshakeResponseTestConnectionsActions>
 */
final class HandshakeResponseTestConnections extends HilosSessionConnections
{
    /**
     * @param RtState $state Session-stage state row
     * @return HandshakeResponseTestConnection Read-only fixture connection
     */
    protected function createRtItem(RtState $state): HandshakeResponseTestConnection
    {
        return new HandshakeResponseTestConnection($state);
    }
}

/**
 * @extends HilosSessionConnection<HandshakeResponseTestConnectionState>
 * @property-read HandshakeResponseTestConnectionActions $actions Fixture connection writes
 */
final class HandshakeResponseTestConnection extends HilosSessionConnection
{
}

/**
 * Session registration and the tab language use the inherited guarded collection actions.
 *
 * @property-read HandshakeResponseTestConnectionStates $stateCollection Backing fixture sockets
 */
final class HandshakeResponseTestConnectionsActions extends HilosSessionConnectionsActions
{
}

/** Connection changes and removal use the inherited guarded item actions. */
final class HandshakeResponseTestConnectionActions extends HilosSessionConnectionActions
{
}

/** A context with no ip_country directory: no tab of these cases names the address it comes from. */
final class HandshakeResponseTestFsContext extends FsContext
{
    /** Registers nothing: the handshakes of these cases look no country up. */
    public function configure(): void
    {
    }
}
