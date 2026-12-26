<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Generator;
use Hilos\Auth\Flow\AuthFlowIntent;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Flow\AuthFlowStep;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\CompleteRegistrationPasskeyActionDTO;
use Hilos\Auth\Library\DTO\PasskeyDiscoverableLoginOptionsActionDTO;
use Hilos\Auth\Library\DTO\PasskeyLoginConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterOptionsActionDTO;
use Hilos\Auth\Library\DTO\RegistrationPasskeyOptionsActionDTO;
use Hilos\Auth\Registration\RegistrationReservationService;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Auth\StepUp\StepUpSettingsCatalog;
use Hilos\Auth\WebAuthn\Base64Url;
use Hilos\Auth\WebAuthn\ClientData;
use Hilos\Auth\WebAuthn\DTO\PasskeyOptionsSignalData;
use Hilos\Auth\WebAuthn\WebAuthnConfig;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\Definition\AuthFeature;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\SqlConnection\CantConnectToMysqlServerException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Collection\RegistrationReservations as ObjectRegistrationReservations;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Legal\LegalCatalogStub;
use Hilos\Legal\LegalConsentProjector;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosOAuthTrip as StateHilosOAuthTrip;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\State\Item\RecoveryWaiter as StateRecoveryWaiter;
use Hilos\Runtime\State\Item\RegistrationWaiter as StateRegistrationWaiter;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Unit\Auth\Method\Fixtures\AuthMethodTestSettings;
use Hilos\Tests\Unit\Auth\WebAuthn\WebAuthnTestVectors;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\DTO\PasskeyIdentityAddData;
use Hilos\Users\DTO\UserIdentityAddSignalData;
use Hilos\Users\DTO\UserPasskeyUseSignalData;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * An account started on a passkey, against the real tables (HIL-1104).
 *
 * The guest's passkey door is two submits, and the second one writes a person into four tables
 * at once - the user, a confirmed address on one road, the key's identity anchor and its crypto
 * half - so what it promises is a statement about rows and only a database can answer it. The
 * users library and the session holder are driven the way a node drives them: a command in, and
 * every frame the library queues for the holder handed across. The key is a real one, minted by
 * the WebAuthn test vectors, so the attestation check the door runs is the one production runs.
 *
 * Pinned: the road with a code lands a confirmed address beside the key and ends through the
 * registration landing; the road without one lands the key and no address at all, and only
 * while the installation allows it; a taken address or number turns the door into sign-in; a
 * road chosen by the first submit is not chosen again by the second; and a failure at the key
 * leaves nothing behind - before the landing, and inside it.
 *
 * The domain the keys are registered under is pinned here too (HIL-2819), because it is a row the
 * same library writes on its start and before a ceremony: a moved or upgraded installation keeps
 * the domain its keys answer to, and a copy opened in another environment takes its own.
 */
final class PasskeyRegistrationIntegrationTest extends HilosSessionIntegrationTestCase
{
    /**
     * Table the fixture library writes the user row into; created and dropped around every case,
     * outside the landing, because DDL commits implicitly in MySQL. Public for the library at the
     * tail of this file.
     */
    public const string FIXTURE_USER_TABLE = 'passkey_registration_fixture_user';

    private const int CREATED_AT = 1790413200000;

    private const string SESSION_TOKEN = 'cc00000000000000000000000000cc04';

    private const string ACCEPT_KEY = 'accept-passkey-registration';

    /** Tab of the same browser opened once the person is signed in. */
    private const string SIGNED_IN_ACCEPT_KEY = 'accept-passkey-profile';

    /** Challenge secret the options are signed with here; the stand's env leaves it empty. */
    private const string CHALLENGE_SECRET = 'passkey-registration-test-secret';

    /** Browser origin listed in HILOS_ORIGINS by framework/tests/phpunit.xml. */
    private const string ORIGIN = 'http://localhost';

    /** Addresses of the installation in the cases about the passkey domain, and the domain the first one gives. */
    private const string OLD_ORIGIN = 'https://old.example.org';
    private const string OLD_DOMAIN = 'old.example.org';
    private const string NEW_ORIGIN = 'https://new.example.net:8443';

    /** Variable that named the domain before HIL-2819; out of the env catalog, so it has no constant. */
    private const string RETIRED_DOMAIN_VARIABLE = 'HILOS_WEBAUTHN_RP_ID';

    /** Seconds a seeded step-up confirmation stands; longer than any case runs. */
    private const int CONFIRMED_FOR_SECONDS = 900;

    /** A browser of the kind the profile names a key after. */
    private const string USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
        . '(KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

    /** Seconds a seeded live hold has left. */
    private const int LIVE_FOR_SECONDS = 900;

    /** Owner of the identities already standing on an identifier, which no case signs into. */
    private const int RIVAL_USER_ID = 9104;

    private const string RIVAL_SECRET = 'the-other-account-secret';

    /** A number in the form the detector normalizes to. */
    private const string PHONE = '+14155552671';

    /** Connection index of the outside observer; the case itself holds the primary one. */
    private const int OBSERVER_INDEX = 1;

    /** Display name of the marker row written after a refused landing to show its transaction is over. */
    private const string PROBE_NAME = 'transaction-probe';

    private string $previousAppClass;

    private ?SignalRouter $previousSignalRouter = null;

    private ?RtContext $previousRt = null;

    private ?SettingsAccessor $previousSetting = null;

    private PasskeyRegistrationTestHolder $holder;

    private PasskeyRegistrationTestLibrary $library;

    /** Address the browser has open; {@see serveAt()} opens another one. */
    private string $origin = self::ORIGIN;

    /**
     * @throws DatabaseException When a stub statement or the schema reset fails
     * @throws HilosException When the runtime context cannot be built
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousAppClass = Hilos::appClass();
        PasskeyRegistrationLegalHilos::initBrowser();
        self::runPasskeyStub(down: true);
        self::runPasskeyStub(down: false);
        self::createFixtureUserTable();
        Database::sqlRun(
            "INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, 'Rival account')",
            [self::RIVAL_USER_ID],
        );

        $this->previousSignalRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        $this->previousSetting = Hilos::$setting;
        Hilos::$sr = new SignalRouter();
        AuthMethodTestSettings::$passkeyAllowsUnproven = null;
        Hilos::$setting = new AuthMethodTestSettings();
        putenv(EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET->name . '=' . self::CHALLENGE_SECRET);

        $rt = new PasskeyRegistrationTestRtContext();
        $rt->mountFeatureRuntime([new AuthFeature()]);
        $rt->configure();
        $rt->bindStateCollectionNames();
        Hilos::$rt = $rt;
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        RtTruthSourceRegistry::registerDaemon(StateHilosOAuthTrip::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionRotation::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(StateRecoveryWaiter::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(StateRegistrationWaiter::RT_COLLECTION);

        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        $this->holder = new PasskeyRegistrationTestHolder();
        $this->library = new PasskeyRegistrationTestLibrary();
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        $this->previousAppClass::initBrowser();
        RtTruthSourceRegistry::unregisterDaemon(StateHilosOAuthTrip::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionRotation::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(StateRecoveryWaiter::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(StateRegistrationWaiter::RT_COLLECTION);
        SourceChangeBus::reset();
        putenv(EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET->name);
        AuthMethodTestSettings::$passkeyAllowsUnproven = null;
        Hilos::$setting = $this->previousSetting;
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousSignalRouter;

        self::dropFixtureUserTable();
        self::runPasskeyStub(down: true);

        parent::tearDown();
    }

    /** Registration and a subsequent use persist application-owned millisecond moments. */
    public function testCredentialCreationAndUseKeepIntegerMilliseconds(): void
    {
        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        $options = $this->askOptions(null);

        $before = TimeHelper::nowMs();
        self::assertNull($this->complete(null, $options, new WebAuthnTestVectors()));
        $after = TimeHelper::nowMs();

        $credentials = Hilos::$db->passkeyCredentials->listByUser($this->theOnlyUser());
        self::assertCount(1, $credentials);
        self::assertIsInt($credentials[0]->createdAt);
        self::assertGreaterThanOrEqual($before, $credentials[0]->createdAt);
        self::assertLessThanOrEqual($after, $credentials[0]->createdAt);
        self::assertNull($credentials[0]->lastUsedAt);
        $createdAt = $credentials[0]->createdAt;
        $stored = Database::sql('SELECT `created_at`, `last_used_at` FROM `hilos_passkey_credential` WHERE `id` = ?',
            [$credentials[0]->id])->row();
        self::assertSame($createdAt, (int)$stored['created_at']);
        self::assertNull($stored['last_used_at']);

        $before = TimeHelper::nowMs();
        $credentials[0]->recordUse(1);
        $after = TimeHelper::nowMs();

        self::assertIsInt($credentials[0]->lastUsedAt);
        self::assertGreaterThanOrEqual($before, $credentials[0]->lastUsedAt);
        self::assertLessThanOrEqual($after, $credentials[0]->lastUsedAt);
        $stored = Database::sql('SELECT `created_at`, `last_used_at`, `sign_count` FROM `hilos_passkey_credential` WHERE `id` = ?',
            [$credentials[0]->id])->row();
        self::assertSame($credentials[0]->lastUsedAt, (int)$stored['last_used_at']);
        self::assertSame($createdAt, (int)$stored['created_at']);
        self::assertSame(1, (int)$stored['sign_count']);
    }

    /**
     * The road with a code lands a confirmed address beside the key, and ends as a landed registration.
     *
     * The account holds the address as a verified mailed-link identity - the only secret-less
     * address identity there is, the way a provider registration lands it - and the key as its
     * passkey identity with the crypto half beside it, under the handle the device prompt was
     * given. The hold has served its purpose, and the holder signs the browser in with the
     * "registered" mark, as it does for a password.
     *
     * @throws HilosException When a command, a frame or a lookup fails
     */
    public function testTheRoadWithACodeLandsAConfirmedAddressAndTheKey(): void
    {
        $email = $this->uniqueEmail();
        $this->seedProvenHold($email);

        $options = $this->askOptions($email);
        $this->assertSame(PasskeyOptionsSignalData::CEREMONY_NEW_ACCOUNT, $options->ceremony);
        $this->assertSame($email, $options->publicKeyOptions['user']['name'] ?? null, 'The key is labeled with the address');

        $reply = $this->complete($email, $options, new WebAuthnTestVectors());
        $this->assertNull($reply, 'A landing is answered by the session holder, not by the submit');

        $userId = $this->theOnlyUser();
        $acceptances = Hilos::$db->legalAcceptances->ofUser($userId);
        self::assertCount(1, $acceptances);
        $acceptance = $acceptances->first();
        self::assertNotNull($acceptance);
        self::assertSame('2026-09-17', $acceptance->revisionId);
        $this->assertSame(strstr($email, '@', true), $this->displayNameOf($userId));
        $address = Hilos::$db->identities->findByIdentity(IdentityType::MAGIC_LINK, $email);
        $this->assertSame($userId, $address?->userId, 'The proven address lands as the account\'s own');
        $this->assertTrue((bool)$address?->verified, 'The code proved the address before the key was made');
        $this->assertNull(Hilos::$db->identities->findByIdentity(IdentityType::PASSWORD, $email), 'No password was chosen');
        $credentials = Hilos::$db->passkeyCredentials->listByUser($userId);
        $this->assertCount(1, $credentials, 'The key is the account\'s way in');
        $handle = $options->publicKeyOptions['user']['id'] ?? null;
        $this->assertIsString($handle, 'The options name the account\'s handle');
        $this->assertSame(
            Base64Url::decode($handle),
            $credentials[0]->userHandle,
            'The key is stored under the handle the device prompt was given',
        );
        $this->assertArrayHasKey($credentials[0]->identityId, Hilos::$db->identities, 'The key has its identity anchor');
        $this->assertNull(
            $this->reservations()->findActiveForSession(self::SESSION_TOKEN),
            'The hold has served its purpose',
        );

        $this->forwardToHolder();
        $frame = $this->lastStateFrame();
        $this->assertSame($userId, $frame?->userId, 'The browser is signed into the account it just made');
        $this->assertSame(SessionAck::REGISTERED, $frame?->pendingAck);
    }

    /**
     * The road without a code lands the key and no address, while the installation allows it.
     *
     * This road asks for no address; the account and the options carry the same generated name.
     * No address identity is written, and this browser's own unproven hold is
     * dropped, because it names a registration the browser is no longer running. The sign-in is
     * a grant carrying the same "registered" mark.
     *
     * @throws HilosException When a command, a frame or a lookup fails
     */
    public function testTheRoadWithoutACodeLandsTheKeyAndNoAddress(): void
    {
        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        $email = $this->uniqueEmail();
        $this->reservations()->createReservation(IdentityType::PASSWORD, self::SESSION_TOKEN, $email, self::LIVE_FOR_SECONDS);

        $options = $this->askOptions(null);
        $reply = $this->complete(null, $options, new WebAuthnTestVectors(), themePick: 'system');
        $this->assertNull($reply, 'A sign-in is answered by the session holder, not by the submit');

        $userId = $this->theOnlyUser();
        Database::sql('SELECT `theme_pick` FROM `hilos_user` WHERE `id` = ?', [$userId]);
        self::assertSame('system', Database::row()['theme_pick']);
        $acceptances = Hilos::$db->legalAcceptances->ofUser($userId);
        self::assertCount(1, $acceptances);
        $acceptance = $acceptances->first();
        self::assertNotNull($acceptance);
        self::assertSame('2026-09-17', $acceptance->revisionId);
        $name = $options->publicKeyOptions['user']['name'];
        $this->assertMatchesRegularExpression('/^User[1-9]\d{5}$/', $name);
        $this->assertSame($name, $options->publicKeyOptions['user']['displayName']);
        $this->assertSame($name, $this->displayNameOf($userId));
        $this->assertCount(1, Hilos::$db->passkeyCredentials->listByUser($userId));
        Database::sql('SELECT `type` FROM `hilos_identity` WHERE `user_id` = ?', [$userId]);
        $this->assertSame([IdentityType::PASSKEY], array_column(Database::rows(), 'type'));
        $this->assertNull(Hilos::$db->identities->findAccountIdByEmail($email), 'The held address belongs to nobody');
        $this->assertNull(Hilos::$db->identities->findByIdentity(IdentityType::MAGIC_LINK, $email));
        $this->assertNull(
            $this->reservations()->findActiveForSession(self::SESSION_TOKEN),
            'This browser\'s own hold names a registration it is no longer running',
        );

        $this->forwardToHolder();
        $frame = $this->lastStateFrame();
        $this->assertSame($userId, $frame?->userId);
        $this->assertSame(SessionAck::REGISTERED, $frame?->pendingAck);
    }

    /**
     * A challenge that already started an account is spent: a second key sent on it starts nothing.
     *
     * The signed token outlives its first use, and the new account's handle is derived from it;
     * a second account on the same challenge would carry the first one's handle, and its key would
     * never open it.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testAChallengeThatStartedAnAccountDoesNotStartASecond(): void
    {
        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        $options = $this->askOptions(null);
        $this->assertNull($this->complete(null, $options, new WebAuthnTestVectors()));
        $this->drainQueue();

        $refused = null;
        try {
            $this->complete(null, $options, new WebAuthnTestVectors());
        } catch (ValidationException $failure) {
            $refused = $failure;
        }

        $this->assertNotNull($refused, 'A spent challenge is refused, not landed');
        $this->assertSame(AuthMessages::INVALID_PASSKEY, $refused->getMessage());
        $this->assertSame(1, PasskeyRegistrationTestLibrary::usersVisible(), 'One challenge, one account');
        Database::sql('SELECT COUNT(*) AS `total` FROM `hilos_passkey_credential`');
        $this->assertSame(1, (int)(Database::row()['total'] ?? -1), 'The second key was not stored');
    }

    /**
     * Both device-entry actions refuse before creating a user or key.
     *
     * @throws HilosException When the fixture, catalog or action cannot be evaluated
     */
    public function testBothAddresslessPasskeyActionsRefuseMissingOrOutdatedConsent(): void
    {
        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        foreach ([null, ['terms' => 'outdated']] as $accepted) {
            $expected = $accepted === null ? AuthFlowOutcome::CODE_CONSENT_REQUIRED : AuthFlowOutcome::CODE_CONSENT_REVISED;
            $reply = $this->library->onAgentAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
                new RegistrationPasskeyOptionsActionDTO(null, $accepted),
            );
            self::assertInstanceOf(AuthFlowOutcome::class, $reply);
            self::assertSame($expected, $reply->code);
            self::assertSame(AuthFlowStep::CONSENT, $reply->step);
            self::assertNull($this->queuedOptions());

            $options = $this->askOptions(null);
            $reply = $this->complete(null, $options, new WebAuthnTestVectors(), acceptedRevisions: $accepted);
            self::assertInstanceOf(AuthFlowOutcome::class, $reply);
            self::assertSame($expected, $reply->code);
            self::assertSame(AuthFlowStep::CONSENT, $reply->step);
            $this->assertNothingWritten();
        }
    }

    /**
     * Where the installation does not allow the road without a code, both submits refuse it and nothing is written.
     *
     * The first refuses before the device prompt opens; the second refuses too, because the setting
     * may be switched off while the prompt is open.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testTheRoadWithoutACodeIsRefusedOnBothSubmitsWhereItIsNotAllowed(): void
    {
        $this->assertRefusal(
            $this->library->onAgentAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
                new RegistrationPasskeyOptionsActionDTO(null),
            ),
            AuthFlowOutcome::CODE_PASSKEY_ADDRESS_UNPROVEN,
            AuthFlowIntent::LOGIN,
            AuthMessages::PASSKEY_ADDRESS_UNPROVEN,
        );
        $this->assertNull($this->queuedOptions(), 'No device prompt opens on a refusal');

        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        $options = $this->askOptions(null);
        AuthMethodTestSettings::$passkeyAllowsUnproven = false;

        $this->assertRefusal(
            $this->complete(null, $options, new WebAuthnTestVectors()),
            AuthFlowOutcome::CODE_PASSKEY_ADDRESS_UNPROVEN,
            AuthFlowIntent::LOGIN,
            AuthMessages::PASSKEY_ADDRESS_UNPROVEN,
        );
        $this->assertNothingWritten();
    }

    /**
     * An address somebody already has turns the door into sign-in, on both submits.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testATakenAddressIsSentToSignIn(): void
    {
        $email = $this->uniqueEmail();
        $this->seedProvenHold($email);
        $options = $this->askOptions($email);
        Hilos::$db->identities->createPasswordIdentity(self::RIVAL_USER_ID, $email, self::RIVAL_SECRET);

        $this->assertRefusal(
            $this->library->onAgentAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
                new RegistrationPasskeyOptionsActionDTO($email),
            ),
            AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
            AuthFlowIntent::LOGIN,
            AuthMessages::IDENTIFIER_TAKEN,
        );
        $this->assertRefusal(
            $this->complete($email, $options, new WebAuthnTestVectors()),
            AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
            AuthFlowIntent::LOGIN,
            AuthMessages::IDENTIFIER_TAKEN,
        );
        $this->assertNothingWritten();
    }

    /**
     * A number somebody already has is sent to sign-in in words about a number.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testATakenNumberIsSentToSignIn(): void
    {
        self::seedIdentity(self::RIVAL_USER_ID, IdentityType::SMS, self::PHONE);

        $this->assertRefusal(
            $this->library->onAgentAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
                new RegistrationPasskeyOptionsActionDTO(self::PHONE),
            ),
            AuthFlowOutcome::CODE_IDENTIFIER_TAKEN,
            AuthFlowIntent::LOGIN,
            AuthMessages::PHONE_TAKEN,
        );
        $this->assertNothingWritten();
    }

    /**
     * An address never switches to the road without a code, even where that road is allowed (HIL-1106).
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testAnAddressWithoutAProvenHoldAnswersExpiredBeforeThePrompt(): void
    {
        AuthMethodTestSettings::$passkeyAllowsUnproven = true;

        $this->assertRefusal(
            $this->library->onAgentAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
                new RegistrationPasskeyOptionsActionDTO($this->uniqueEmail()),
            ),
            AuthFlowOutcome::CODE_RESERVATION_EXPIRED,
            AuthFlowIntent::REGISTER,
            AuthMessages::RESERVATION_EXPIRED,
        );
        $this->assertNull($this->queuedOptions(), 'No device prompt opens without the proven hold');
        $this->assertNothingWritten();
    }

    /**
     * Neither signed road accepts an address presence belonging to the other one (HIL-1106).
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testTheSecondSubmitMustCarryTheRoadOfTheFirst(): void
    {
        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        $email = $this->uniqueEmail();
        $this->seedProvenHold($email);
        $provenOptions = $this->askOptions($email);
        $unprovenOptions = $this->askOptions(null);

        foreach ([[null, $provenOptions], [$email, $unprovenOptions]] as [$identifier, $options]) {
            $refused = null;
            try {
                $this->complete($identifier, $options, new WebAuthnTestVectors());
            } catch (ValidationException $failure) {
                $refused = $failure;
            }

            $this->assertNotNull($refused, 'The second submit cannot change roads');
            $this->assertSame(AuthMessages::INVALID_PASSKEY, $refused->getMessage());
            $this->assertNothingWritten();
        }
    }

    /**
     * The road with a code whose hold ran out while the device prompt was open answers "expired".
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testAHoldThatRanOutBeforeTheKeyAnswersExpired(): void
    {
        $email = $this->uniqueEmail();
        $this->seedProvenHold($email);
        $options = $this->askOptions($email);
        new RegistrationReservationService()->release(self::SESSION_TOKEN);

        $this->assertRefusal(
            $this->complete($email, $options, new WebAuthnTestVectors()),
            AuthFlowOutcome::CODE_RESERVATION_EXPIRED,
            AuthFlowIntent::REGISTER,
            AuthMessages::RESERVATION_EXPIRED,
        );
        $this->assertNothingWritten();
    }

    /**
     * An address the session moved away from says the registration moved, before the prompt (HIL-2560).
     *
     * Another tab of the browser proved a second address, which took the first one's hold; the
     * tab still naming the first learns it here, with the reason, rather than as an expired hold.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testAnAddressTheSessionMovedFromAnswersRegistrationMovedBeforeThePrompt(): void
    {
        $this->seedProvenHold($this->uniqueEmail());

        $this->assertRefusal(
            $this->library->onAgentAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
                new RegistrationPasskeyOptionsActionDTO($this->uniqueEmail(), LegalConsentProjector::acceptance()),
            ),
            AuthFlowOutcome::CODE_REGISTRATION_MOVED,
            AuthFlowIntent::REGISTER,
            AuthMessages::REGISTRATION_MOVED,
        );
        $this->assertNull($this->queuedOptions(), 'No device prompt opens for the address the session left');
        $this->assertNothingWritten();
    }

    /**
     * A challenge minted for the road with a code does not become the road without one.
     *
     * The installation allows the road without a code, and the hold ran out: the second submit
     * could land an account with no address, and must not - the person chose the road where the
     * address is theirs, and quietly handing them the other one would leave them without it.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testAChallengeForTheRoadWithACodeIsNotCarriedToTheRoadWithout(): void
    {
        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        $email = $this->uniqueEmail();
        $this->seedProvenHold($email);
        $options = $this->askOptions($email);
        new RegistrationReservationService()->release(self::SESSION_TOKEN);

        $this->assertRefusal(
            $this->complete($email, $options, new WebAuthnTestVectors()),
            AuthFlowOutcome::CODE_RESERVATION_EXPIRED,
            AuthFlowIntent::REGISTER,
            AuthMessages::RESERVATION_EXPIRED,
        );
        $this->assertNothingWritten();
    }

    /**
     * A key the verifier refuses creates nothing, and the hold stays for another ending.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testAKeyThatFailsItsCheckCreatesNothing(): void
    {
        $email = $this->uniqueEmail();
        $this->seedProvenHold($email);
        $options = $this->askOptions($email);

        $refused = null;
        try {
            $this->complete($email, $options, new WebAuthnTestVectors(), 'a-different-challenge');
        } catch (ValidationException $failure) {
            $refused = $failure;
        }

        $this->assertNotNull($refused, 'A key that fails its check is refused with the reason');
        $this->assertStringStartsWith(AuthMessages::PASSKEY_REGISTRATION_FAILED, $refused->getMessage());
        $this->assertNothingWritten();
        $this->assertNotNull(
            $this->reservations()->findActiveForSession(self::SESSION_TOKEN),
            'The hold is alive: the person can still choose a password',
        );
    }

    /**
     * A key refused inside the landing rolls back the account and the address, and closes the transaction.
     *
     * The key is stored inside the landing, after the user row and the address are written, so a
     * key somebody already registered is refused there - and is answered as that, not as the
     * address being taken, which is what a raw duplicate would read as to the landing.
     *
     * @throws HilosException When a command, a lookup or the probe fails
     */
    public function testAKeyRefusedInsideTheLandingRollsTheAccountBackAndCloses(): void
    {
        $email = $this->uniqueEmail();
        $this->seedProvenHold($email);
        $options = $this->askOptions($email);
        $vectors = new WebAuthnTestVectors();
        $credentialId = random_bytes(20);
        Hilos::$db->identities->createPasskeyIdentity(self::RIVAL_USER_ID, Base64Url::encode($credentialId));

        $refused = null;
        try {
            $this->complete($email, $options, $vectors, credentialId: $credentialId);
        } catch (ValidationException $failure) {
            $refused = $failure;
        }

        $this->assertNotNull($refused, 'A key registered already is refused, not landed');
        $this->assertSame(AuthMessages::PASSKEY_ALREADY_REGISTERED, $refused->getMessage());
        $this->assertSame(1, $this->library->rowsSeenInsideTransaction, 'The user row was written before the key');
        $this->assertNothingWritten();
        $this->assertNotNull(
            $this->reservations()->findActiveForSession(self::SESSION_TOKEN),
            'The landing\'s release of the hold went with it',
        );

        Database::sql('INSERT INTO `' . self::FIXTURE_USER_TABLE . '` (`display_name`) VALUES (?)', [self::PROBE_NAME]);
        $this->assertSame(
            1,
            $this->usersSeenByAnotherConnection(),
            'A marker written after the landing must be visible from outside: a transaction left open would have taken it in',
        );
    }

    /**
     * A fresh installation records the first host on library startup and keeps it across browser origins.
     *
     * The browser registers on the primary address, then signs in and adds a second key on a
     * language address. Only the browser changes address. The installation keeps the full list.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testAFreshInstallationRunsEveryCeremonyUnderTheHostOfItsFirstAddress(): void
    {
        $languageOrigin = 'https://pl.old.example.org:8443';
        $this->serveAt(self::OLD_ORIGIN . ',' . $languageOrigin . ',https://old.example.org:8443', self::OLD_ORIGIN);
        self::assertSame([], self::domainRows());

        $this->library->onStart();

        $this->assertDomainOnRecord(self::OLD_DOMAIN);
        $vectors = new WebAuthnTestVectors(self::OLD_DOMAIN);
        $credentialId = random_bytes(20);
        self::assertSame(self::OLD_DOMAIN, $this->registerKey($vectors, $credentialId)->publicKeyOptions['rp']['id']);
        $userId = $this->theOnlyUser();

        $this->origin = $languageOrigin;
        self::assertSame(self::OLD_DOMAIN, $this->assertSignsIn($vectors, $credentialId, $userId)->publicKeyOptions['rpId']);

        Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)?->actions->bindUser($userId);
        Hilos::$rt->sessionConnectionsSource()?->add(
            PasskeyRegistrationTestConnection::create(self::SIGNED_IN_ACCEPT_KEY, $userId, self::SESSION_TOKEN),
        );
        Hilos::$setting = new SettingsAccessor(StepUpSettingsCatalog::class);
        Hilos::$db->stepUps->actions->confirm(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            $userId,
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            TimeHelper::nowMs() + self::CONFIRMED_FOR_SECONDS * TimeConstants::MS_PER_SECOND,
        );
        self::assertNull($this->library->onAgentAction(
            self::SIGNED_IN_ACCEPT_KEY,
            HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS,
            new PasskeyRegisterOptionsActionDTO(),
        ));
        $options = $this->queuedOptions();
        self::assertSame(self::OLD_DOMAIN, $options?->publicKeyOptions['rp']['id']);
        $secondId = random_bytes(20);
        [$attestationObject, $clientDataJson] = $this->attest($options, new WebAuthnTestVectors(self::OLD_DOMAIN), $secondId);
        self::assertNull($this->library->onAgentAction(
            self::SIGNED_IN_ACCEPT_KEY,
            HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM,
            new PasskeyRegisterConfirmActionDTO($options->signedChallenge, $attestationObject, $clientDataJson, ['internal'], self::USER_AGENT),
        ));
        $added = $this->queuedAsk(HilosSignalConstants::HILOS_USER_IDENTITY_ADD);
        self::assertInstanceOf(UserIdentityAddSignalData::class, $added, 'The second key passed its check');
        self::assertSame($userId, $added->userId);
        self::assertInstanceOf(PasskeyIdentityAddData::class, $added->identity);
        self::assertSame(Base64Url::encode($secondId), $added->identity->credentialId);
    }

    /**
     * An installation that moved to another address keeps the recorded domain, and a key made before the move signs in after it.
     *
     * The first reader after the move is a process that writes nothing: it answers off the row.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testAMovedInstallationKeepsTheDomainItsKeysAnswerTo(): void
    {
        $this->serveAt(self::OLD_ORIGIN, self::OLD_ORIGIN);
        $this->library->onStart();
        $vectors = new WebAuthnTestVectors(self::OLD_DOMAIN);
        $credentialId = random_bytes(20);
        $this->registerKey($vectors, $credentialId);
        $userId = $this->theOnlyUser();
        $before = Hilos::$db->passkeyCredentials->listByUser($userId);
        self::assertCount(1, $before);
        $passkeyId = $before[0]->id;
        $identityId = $before[0]->identityId;

        $this->serveAt(self::NEW_ORIGIN, self::NEW_ORIGIN);
        Hilos::$db->forgetLoadedDataForTest();
        self::assertCeremoniesRunUnder(self::OLD_DOMAIN);
        $this->restartLibrary();

        $this->assertDomainOnRecord(self::OLD_DOMAIN);
        $config = WebAuthnConfig::fromEnv();
        self::assertSame([self::NEW_ORIGIN], $config->origins);
        self::assertFalse($config->isAllowedOrigin(self::OLD_ORIGIN));
        $options = $this->assertSignsIn($vectors, $credentialId, $userId);
        self::assertSame(self::OLD_DOMAIN, $options->publicKeyOptions['rpId']);
        self::assertSame($userId, $this->theOnlyUser());
        $after = Hilos::$db->passkeyCredentials->listByUser($userId);
        self::assertCount(1, $after);
        self::assertSame($passkeyId, $after[0]->id);
        self::assertSame($identityId, $after[0]->identityId);
        $this->assertDomainOnRecord(self::OLD_DOMAIN);
    }

    /**
     * An installation upgraded with keys already registered records the domain it was configured by, and needs the variable no more.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testAnUpgradedInstallationRecordsTheDomainItsKeysWereRegisteredUnder(): void
    {
        $configured = 'example.org';
        $this->serveAt(self::OLD_ORIGIN, self::OLD_ORIGIN);
        putenv(self::RETIRED_DOMAIN_VARIABLE . '=' . $configured);
        $vectors = new WebAuthnTestVectors($configured);
        $credentialId = random_bytes(20);
        $identity = Hilos::$db->identities->createPasskeyIdentity(self::RIVAL_USER_ID, Base64Url::encode($credentialId));
        Hilos::$db->passkeyCredentials->createFromRegistration(
            (int)$identity->id, self::RIVAL_USER_ID, Base64Url::encode($credentialId), $vectors->publicKeyPem, $vectors->algorithm,
            0, 'internal', null, 'handle-before-the-upgrade', null,
        );

        $this->library->onStart();
        $this->assertDomainOnRecord($configured);

        putenv(self::RETIRED_DOMAIN_VARIABLE);
        $this->serveAt(self::NEW_ORIGIN, self::NEW_ORIGIN);
        $this->restartLibrary();

        $this->assertDomainOnRecord($configured);
        self::assertSame($configured, $this->assertSignsIn($vectors, $credentialId, self::RIVAL_USER_ID)->publicKeyOptions['rpId']);
    }

    /**
     * An installation without a single key takes the domain of its address, whatever the retired variable still says.
     *
     * @throws HilosException When the library cannot start or the record cannot be read
     */
    public function testAnInstallationWithoutKeysIgnoresTheRetiredVariable(): void
    {
        $this->serveAt(self::OLD_ORIGIN, self::OLD_ORIGIN);
        putenv(self::RETIRED_DOMAIN_VARIABLE . '=example.org');

        $this->library->onStart();

        $this->assertDomainOnRecord(self::OLD_DOMAIN);
    }

    /**
     * A raw copy of the production database opened in staging takes the staging domain over the one it was copied with.
     *
     * A process that reads before the library started answers with the staging domain already.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testARawCopyOpenedInStagingTakesItsOwnDomain(): void
    {
        $domain = 'staging.example.org';
        Database::sqlRun(
            'INSERT INTO `hilos_webauthn_rp` (`id`, `rp_id`, `environment`) VALUES (1, ?, ?)',
            [self::OLD_DOMAIN, AppEnv::PROD->value],
        );
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::STAGING->value);
        $this->serveAt('https://' . $domain, 'https://' . $domain);
        self::assertCeremoniesRunUnder($domain);

        $this->library->onStart();

        $this->assertDomainOnRecord($domain, AppEnv::STAGING);
        self::assertSame($domain, $this->registerKey(new WebAuthnTestVectors($domain), random_bytes(20))->publicKeyOptions['rp']['id']);
        self::assertSame(1, PasskeyRegistrationTestLibrary::usersVisible(), 'A key of the staging domain starts an account');
    }

    /**
     * A restore that emptied the record under a running library is answered by the next ceremony, without a restart.
     *
     * Every worker re-reads the database once a restore replaced it; the library then finds no
     * record in memory either, and writes one before the options leave.
     *
     * @throws HilosException When a command or a lookup fails
     */
    public function testACeremonyRecordsTheDomainAgainAfterARestoreEmptiedTheTable(): void
    {
        $this->serveAt(self::OLD_ORIGIN, self::OLD_ORIGIN);
        $this->library->onStart();
        $this->assertDomainOnRecord(self::OLD_DOMAIN);
        Database::sqlRun('DELETE FROM `hilos_webauthn_rp`');
        DbSyncApplicator::applyReHydrate();
        self::assertSame([], self::domainRows());

        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        self::assertSame(self::OLD_DOMAIN, $this->askOptions(null)->publicKeyOptions['rp']['id']);

        $this->assertDomainOnRecord(self::OLD_DOMAIN);
    }

    /**
     * The record is written once, left alone while it says the same, and overwritten in another environment.
     *
     * @throws HilosException When the library cannot start or the record cannot be read
     */
    public function testTheDomainIsWrittenOnlyWhenTheRecordSaysSomethingElse(): void
    {
        $writes = new class implements SourceMirrorSubscriberInterface {
            /** @var list<TableMutationType> Writes of the domain record heard so far */
            public array $heard = [];

            public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
            {
                if ($change->kind === SourceChange::KIND_DB && $change->sourceKey === HilosDbContext::webauthnRps) {
                    $this->heard[] = $change->mutationType;
                }
            }
        };
        SourceChangeBus::subscribe($writes);
        $this->serveAt(self::OLD_ORIGIN, self::OLD_ORIGIN);

        $this->library->onStart();
        self::assertSame([TableMutationType::Create], $writes->heard);

        $this->restartLibrary();
        self::assertSame([TableMutationType::Create], $writes->heard, 'A record that says the same is left alone');

        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::STAGING->value);
        $this->library->onStart();
        self::assertSame([TableMutationType::Create, TableMutationType::Update], $writes->heard);
        $this->assertDomainOnRecord(self::OLD_DOMAIN, AppEnv::STAGING);
    }

    /**
     * Asks the options of a key for a new account and returns what arrived on the signal.
     *
     * @param ?string $identifier Address as typed, or null for the road without an address
     * @return PasskeyOptionsSignalData The options the browser was sent
     * @throws HilosException When the command fails
     */
    private function askOptions(?string $identifier): PasskeyOptionsSignalData
    {
        $reply = $this->library->onAgentAction(
            self::ACCEPT_KEY,
            HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
            new RegistrationPasskeyOptionsActionDTO($identifier, LegalConsentProjector::acceptance()),
        );
        $this->assertNull($reply, 'The options travel on the signal, not in the answer');
        $options = $this->queuedOptions();
        $this->assertNotNull($options, 'The options were sent to the browser that asked');

        return $options;
    }

    /**
     * Runs the device half with a real key and submits it.
     *
     * @param ?string $identifier Address as typed, or null for the road without an address
     * @param PasskeyOptionsSignalData $options Options the first submit sent
     * @param WebAuthnTestVectors $vectors The authenticator
     * @param ?string $echoedChallenge Challenge the client data echoes, or null for the one the options named
     * @param ?string $credentialId Raw id of the key made, or null for a fresh one
     * @param ?array<string, string> $acceptedRevisions Consent on the final action, absent in refusal cases
     * @param ?string $themePick Guest browser's theme choice, or null when not chosen
     * @return mixed What the submit answered
     * @throws HilosException When the command fails
     */
    private function complete(
        ?string $identifier,
        PasskeyOptionsSignalData $options,
        WebAuthnTestVectors $vectors,
        ?string $echoedChallenge = null,
        ?string $credentialId = null,
        ?array $acceptedRevisions = ['terms' => '2026-09-17'],
        ?string $themePick = null,
    ): mixed {
        [$attestationObject, $clientDataJson] = $this->attest($options, $vectors, $credentialId ?? random_bytes(20), $echoedChallenge);

        return $this->library->onAgentAction(
            self::ACCEPT_KEY,
            HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSKEY,
            new CompleteRegistrationPasskeyActionDTO(
                $identifier,
                $options->signedChallenge,
                $attestationObject,
                $clientDataJson,
                ['internal'],
                self::USER_AGENT,
                $acceptedRevisions,
                $themePick,
            ),
        );
    }

    /**
     * Makes a key the way the device does and returns what the browser submits for it.
     *
     * @param PasskeyOptionsSignalData $options Options the browser was sent
     * @param WebAuthnTestVectors $vectors The authenticator
     * @param string $credentialId Raw id of the key made
     * @param ?string $echoedChallenge Challenge the client data echoes, or null for the one the options named
     * @return array{string, string} Encoded attestation object and encoded client data
     */
    private function attest(
        PasskeyOptionsSignalData $options,
        WebAuthnTestVectors $vectors,
        string $credentialId,
        ?string $echoedChallenge = null,
    ): array {
        $authData = $vectors->authenticatorData(
            WebAuthnTestVectors::FLAG_USER_PRESENT | WebAuthnTestVectors::FLAG_USER_VERIFIED
                | WebAuthnTestVectors::FLAG_ATTESTED_CREDENTIAL_DATA,
            0,
            $vectors->attestedCredentialData($credentialId, str_repeat("\0", 16)),
        );
        $challenge = $echoedChallenge ?? $options->publicKeyOptions['challenge'] ?? null;
        $this->assertIsString($challenge, 'The options carry the challenge the device signs');

        return [
            Base64Url::encode($vectors->attestationObject($authData)),
            Base64Url::encode($vectors->clientDataJson($challenge, $this->origin)),
        ];
    }

    /**
     * Configures the installation's addresses and chooses the origin the browser reports in clientDataJSON.
     *
     * @param string $origins Value of HILOS_ORIGINS
     * @param string $opened The one of them the browser has open
     */
    private function serveAt(string $origins, string $opened): void
    {
        putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $origins);
        $this->origin = $opened;
    }

    /**
     * Starts the library again as another process would: a new instance over a memory that holds no row yet.
     *
     * @throws HilosException When the memory cannot be dropped or the library cannot start
     */
    private function restartLibrary(): void
    {
        Hilos::$db->forgetLoadedDataForTest();
        $this->library = new PasskeyRegistrationTestLibrary();
        $this->library->onStart();
    }

    /**
     * Starts an account on a key, over the road without a code.
     *
     * @param WebAuthnTestVectors $vectors The authenticator
     * @param string $credentialId Raw id of the key made
     * @return PasskeyOptionsSignalData Options the key was made for
     * @throws HilosException When a command fails
     */
    private function registerKey(WebAuthnTestVectors $vectors, string $credentialId): PasskeyOptionsSignalData
    {
        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        $options = $this->askOptions(null);
        self::assertNull($this->complete(null, $options, $vectors, credentialId: $credentialId));
        $this->drainQueue();

        return $options;
    }

    /**
     * Signs in with a key and asserts the library accepted it: the key owner's agent is asked to record the use.
     *
     * @param WebAuthnTestVectors $vectors The authenticator
     * @param string $credentialId Raw id of the key
     * @param int $userId Account the key belongs to
     * @return PasskeyOptionsSignalData Options the key answered
     * @throws HilosException When a command fails or the key is refused
     */
    private function assertSignsIn(WebAuthnTestVectors $vectors, string $credentialId, int $userId): PasskeyOptionsSignalData
    {
        self::assertNull($this->library->onAgentAction(
            self::ACCEPT_KEY,
            HilosSignalConstants::HILOS_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS,
            new PasskeyDiscoverableLoginOptionsActionDTO(),
        ));
        $options = $this->queuedOptions();
        self::assertNotNull($options, 'The options were sent to the browser that asked');

        $authData = $vectors->authenticatorData(WebAuthnTestVectors::FLAG_USER_PRESENT | WebAuthnTestVectors::FLAG_USER_VERIFIED, 1);
        $clientDataJson = $vectors->clientDataJson($options->publicKeyOptions['challenge'], $this->origin, ClientData::TYPE_GET);
        self::assertNull($this->library->onAgentAction(
            self::ACCEPT_KEY,
            HilosSignalConstants::HILOS_PASSKEY_LOGIN_CONFIRM,
            new PasskeyLoginConfirmActionDTO(
                $options->signedChallenge,
                Base64Url::encode($credentialId),
                Base64Url::encode($authData),
                Base64Url::encode($clientDataJson),
                Base64Url::encode($vectors->sign($authData, $clientDataJson)),
            ),
        ));

        $use = $this->queuedAsk(HilosSignalConstants::HILOS_USER_PASSKEY_USE);
        self::assertInstanceOf(UserPasskeyUseSignalData::class, $use, 'The key opened the account');
        self::assertSame($userId, $use->userId);
        self::assertSame(Hilos::$db->passkeyCredentials->findByCredentialId(Base64Url::encode($credentialId))?->id, $use->passkeyId);

        return $options;
    }

    /**
     * Drains the queue down to the one ask sent to a person's agent under a name.
     *
     * @param string $signalName Name the ask travels under
     * @return ?SignalDataInterface The ask, or null when none was sent
     */
    private function queuedAsk(string $signalName): ?SignalDataInterface
    {
        $ask = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === $signalName && $signal->data instanceof AgentSignalData) {
                self::assertNull($ask, 'The agent is asked once');
                $ask = $signal->data->data;
            }
        }

        return $ask;
    }

    /**
     * Asserts the domain on record, read past every collection, and what the ceremonies compare against it.
     *
     * @param string $domain Domain expected
     * @param AppEnv $environment Environment it is recorded in
     * @throws HilosException When the record or the configuration cannot be read
     */
    private function assertDomainOnRecord(string $domain, AppEnv $environment = AppEnv::TEST): void
    {
        self::assertSame([['rp_id' => $domain, 'environment' => $environment->value]], self::domainRows());
        self::assertCeremoniesRunUnder($domain);
    }

    /**
     * Asserts the domain a ceremony names to the browser and the hash it compares the device's answer with.
     *
     * @param string $domain Domain expected
     * @throws HilosException When the configuration cannot be read
     */
    private static function assertCeremoniesRunUnder(string $domain): void
    {
        $config = WebAuthnConfig::fromEnv();
        self::assertSame($domain, $config->rpId);
        self::assertSame(hash('sha256', $domain, true), $config->rpIdHash());
    }

    /**
     * @return list<array<string, mixed>> Rows of the passkey domain record, straight from the table
     * @throws DatabaseException When the query fails
     */
    private static function domainRows(): array
    {
        return Database::sql('SELECT `rp_id`, `environment` FROM `hilos_webauthn_rp`')->rows();
    }

    /**
     * @param mixed $reply What a submit answered
     * @param string $code Refusal code expected
     * @param string $intent Intent the surface is expected to move under
     * @param string $message Sentence the surface is expected to show
     */
    private function assertRefusal(mixed $reply, string $code, string $intent, string $message): void
    {
        $this->assertInstanceOf(AuthFlowOutcome::class, $reply);
        $this->assertFalse($reply->ok);
        $this->assertSame($code, $reply->code);
        $this->assertSame(AuthFlowStep::IDENTIFIER, $reply->step);
        $this->assertSame($intent, $reply->intent);
        $this->assertSame($message, $reply->message);
    }

    /**
     * No user, no key, and nothing on the address but what the case seeded for somebody else.
     *
     * @throws HilosException When a lookup fails
     */
    private function assertNothingWritten(): void
    {
        $this->assertSame(0, PasskeyRegistrationTestLibrary::usersVisible(), 'No account was created');
        Database::sql('SELECT COUNT(*) AS `total` FROM `hilos_passkey_credential`');
        $this->assertSame(0, (int)(Database::row()['total'] ?? -1), 'No key was stored');
        Database::sql('SELECT COUNT(*) AS `total` FROM `hilos_identity` WHERE `user_id` <> ?', [self::RIVAL_USER_ID]);
        $this->assertSame(0, (int)(Database::row()['total'] ?? -1), 'No identity was written for a new account');
    }

    /**
     * @param string $email Address this browser proves
     * @throws HilosException When the hold cannot be written or marked
     */
    private function seedProvenHold(string $email): void
    {
        $this->reservations()->createReservation(
            IdentityType::PASSWORD, self::SESSION_TOKEN, $email, self::LIVE_FOR_SECONDS, LegalConsentProjector::acceptance(),
        );
        $this->assertTrue(new RegistrationReservationService()->markProven(self::SESSION_TOKEN, $email));
    }

    /**
     * @return int Id of the one account the fixture library created
     * @throws DatabaseException When the query fails
     */
    private function theOnlyUser(): int
    {
        $this->assertSame(1, PasskeyRegistrationTestLibrary::usersVisible(), 'Exactly one account was created');
        Database::sql('SELECT `id` FROM `' . self::FIXTURE_USER_TABLE . '`');

        return (int)(Database::row()['id'] ?? 0);
    }

    /**
     * @param int $userId Account to name
     * @return ?string Name the account was created with
     * @throws DatabaseException When the query fails
     */
    private function displayNameOf(int $userId): ?string
    {
        Database::sql('SELECT `display_name` FROM `' . self::FIXTURE_USER_TABLE . '` WHERE `id` = ?', [$userId]);
        $name = Database::row()['display_name'] ?? null;

        return is_string($name) ? $name : null;
    }

    /**
     * @return ObjectRegistrationReservations Framework-owned reservation primitives
     * @throws HilosException When the collection is unavailable
     */
    private function reservations(): ObjectRegistrationReservations
    {
        /** @var ObjectRegistrationReservations $collection */
        $collection = Hilos::$db?->getObjectCollection(HilosDbContext::registrationReservations);

        return $collection;
    }

    /**
     * @return string Unique lowercase address for one case
     */
    private function uniqueEmail(): string
    {
        return RandomHelper::hex(8) . '@example.test';
    }

    /**
     * Drains the queue down to the passkey options sent to this browser, if any.
     *
     * @return ?PasskeyOptionsSignalData The options, or null when none were sent
     */
    private function queuedOptions(): ?PasskeyOptionsSignalData
    {
        $options = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === HilosSignalConstants::HILOS_PASSKEY_OPTIONS
                && $signal->data instanceof WebSocketSignalData
                && $signal->data->data instanceof PasskeyOptionsSignalData) {
                $options = $signal->data->data;
            }
        }

        return $options;
    }

    /**
     * Drops every queued signal.
     */
    private function drainQueue(): void
    {
        while (Hilos::$sr?->getNextQueuedSignal() !== null) {
            // dropped
        }
    }

    /**
     * Hands every frame the library queued for the holder across, dropping the rest.
     *
     * @throws HilosException When the holder fails on a frame
     */
    private function forwardToHolder(): void
    {
        $frames = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if ($signal->data instanceof AgentSignalData && isset(AbstractSessionsLibraryAgent::AGENT_SIGNALS[$name])) {
                $frames[] = [$name, $signal->data];
            }
        }
        foreach ($frames as [$name, $data]) {
            $this->holder->onSignalAgent($data, 'test', $name);
        }
    }

    /**
     * @return ?SessionStateSignalData The last session state frame queued since the last drain
     */
    private function lastStateFrame(): ?SessionStateSignalData
    {
        $last = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $payload = $signal->data;
            if ($payload instanceof AgentSignalData && $payload->data instanceof SessionStateSignalData) {
                $last = $payload->data;
            }
        }

        return $last;
    }

    /**
     * Counts the fixture users as a second connection sees them: committed ones, and only those.
     *
     * @return int Fixture rows visible from outside the case's own connection
     * @throws DatabaseException When the count fails
     * @throws DatabaseConnectionException When the second connection cannot be opened
     * @throws CantConnectToMysqlServerException When connect retries are exhausted
     * @throws EnvException When env variables are missing or invalid
     */
    private function usersSeenByAnotherConnection(): int
    {
        Database::configure(
            index: self::OBSERVER_INDEX,
            host: Hilos::$env[EnvConstants::DB_HOST]->string(),
            user: Hilos::$env[EnvConstants::DB_USERNAME]->string(),
            password: Hilos::$env[EnvConstants::DB_PASSWORD]->string(),
            database: Hilos::$env[EnvConstants::DB_DATABASE]->string(),
            port: Hilos::$env[EnvConstants::DB_PORT]->int(),
            charset: DatabaseConnectionDefaults::CHARSET,
        );
        Database::connect(self::OBSERVER_INDEX);
        Database::useConnection(self::OBSERVER_INDEX);

        try {
            return PasskeyRegistrationTestLibrary::usersVisible();
        } finally {
            Database::close(self::OBSERVER_INDEX);
            Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        }
    }

    /**
     * Raises or drops the key table and the passkey domain record the session integration base does not otherwise need.
     *
     * @param bool $down Drop the tables when true, create them when false
     * @throws DatabaseException When a stub statement fails
     */
    private static function runPasskeyStub(bool $down): void
    {
        // external-boundary: the up stub has no suffix in its file name
        $suffix = $down ? '_down' : '';
        foreach (['hilos_passkey_credential', 'hilos_webauthn_rp'] as $table) {
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }

    /**
     * Creates the fixture user table, dropping a leftover of an interrupted run first.
     *
     * @throws DatabaseException When a statement fails
     */
    private static function createFixtureUserTable(): void
    {
        self::dropFixtureUserTable();
        Database::sqlRun(
            'CREATE TABLE `' . self::FIXTURE_USER_TABLE . '` ('
            . '`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, '
            . '`display_name` VARCHAR(255) NOT NULL'
            . ') ' . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX,
        );
    }

    /**
     * @throws DatabaseException When the statement fails
     */
    private static function dropFixtureUserTable(): void
    {
        Database::sqlRun('DROP TABLE IF EXISTS `' . self::FIXTURE_USER_TABLE . '`');
    }
}

/**
 * Runtime with the sign-in feature and the one tab of the browser under test.
 */
final class PasskeyRegistrationTestRtContext extends RtContext
{
    public function configure(): void
    {
        $connections = PasskeyRegistrationTestConnections::init();
        $connections->add(PasskeyRegistrationTestConnection::create(
            'accept-passkey-registration',
            null,
            'cc00000000000000000000000000cc04',
        ));
        $this->_stateCollections[PasskeyRegistrationTestConnections::RT_COLLECTION] = $connections;
    }
}

/**
 * Sessions library of the fixture project.
 */
final class PasskeyRegistrationTestHolder extends AbstractSessionsLibraryAgent
{
    public function onStop(): void
    {
    }
}

/**
 * Users library of a fixture project that writes its users into the case's fixture table.
 *
 * {@see createUser()} counts the rows on the SAME connection right after its insert - inside the
 * landing's transaction - so a case can tell a rollback from a failure that never reached it.
 */
final class PasskeyRegistrationTestLibrary extends AbstractUsersLibraryAgent
{
    /** Rows of the fixture table createUser() saw right after its insert, or null while it has not run */
    public ?int $rowsSeenInsideTransaction = null;

    /**
     * @return int Rows of the fixture user table the current connection can see
     * @throws DatabaseException When the count fails or answers no row
     */
    public static function usersVisible(): int
    {
        Database::sql('SELECT COUNT(*) AS `total` FROM `' . PasskeyRegistrationIntegrationTest::FIXTURE_USER_TABLE . '`');
        $row = Database::row();
        if ($row === null) {
            throw new DatabaseException('COUNT(*) answered no row');
        }

        return (int)$row['total'];
    }

    /**
     * @param string $displayName Name the new account is created with
     * @param ?string $themePick Guest theme choice, or null when not chosen
     * @param ?int $languageId Stored language ID; null when not chosen
     * @param ?int $localeId Stored regional dialect ID; null when not chosen
     * @return int Id of the inserted row
     * @throws DatabaseException When the fixture insert or the count after it fails
     */
    public function createUser(
        string $displayName,
        ?string $themePick,
        ?int $languageId = null,
        ?int $localeId = null,
    ): int {
        Database::sql(
            'INSERT INTO `' . PasskeyRegistrationIntegrationTest::FIXTURE_USER_TABLE . '` (`display_name`) VALUES (?)',
            [$displayName],
        );
        $userId = Database::lastInsertId();
        Database::sqlRun(
            'INSERT INTO `hilos_user` (`id`, `name`, `theme_pick`) VALUES (?, ?, ?)',
            [$userId, $displayName, $themePick],
        );
        $this->rowsSeenInsideTransaction = self::usersVisible();

        return $userId;
    }

    /**
     * @param int $userId Account to name
     * @return ?string Always null: nothing here reads a name back
     */
    public function displayNameOf(int $userId): ?string
    {
        return null;
    }
}

/**
 * Session-stage connection collection of the fixture project.
 */
final class PasskeyRegistrationTestConnections extends HilosSessionConnections
{
    /** @var string Runtime collection name this fixture mounts under */
    public const string RT_COLLECTION = 'passkeyRegistrationTestConnections';

    public const string STATE_CLASS = PasskeyRegistrationTestConnection::class;
}

/**
 * Session-stage connection row of the fixture project, adding nothing of its own.
 */
final class PasskeyRegistrationTestConnection extends HilosSessionConnection
{
    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination after both base stages
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Incoming field changes
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/** A project with a sign-in surface; its accepted text is the framework example declaration. */
abstract class PasskeyRegistrationLegalHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::AUTH];

    protected const ?string LEGAL_CATALOG = LegalCatalogStub::class;
}
