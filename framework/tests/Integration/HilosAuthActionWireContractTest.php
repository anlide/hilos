<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Demo\OnlineTesting\Agents\Hilos\SessionsLibraryAgent;
use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Demo\OnlineTesting\Auth\OnlineTestingAuthMethodDirectory;
use Demo\OnlineTesting\Constants\OnlineTestingSignalConstants;
use Demo\OnlineTesting\Runtime\View\Context\OnlineTestingRtContext;
use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\Code\AuthCodeAgent;
use Hilos\Auth\Code\DTO\CodeSendProgressSignalData;
use Hilos\Auth\CodeChannel\CodeChannelRegistry;
use Hilos\Auth\CodeChannel\SmsCodeChannel;
use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\CancelRegistrationActionDTO;
use Hilos\Auth\Library\DTO\CompletePasswordResetActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationPasskeyActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationPasswordlessActionDTO;
use Hilos\Auth\Library\DTO\ConfirmMagicLinkActionDTO;
use Hilos\Auth\Library\DTO\ConfirmMagicLinkCodeActionDTO;
use Hilos\Auth\Library\DTO\ConfirmPasswordResetActionDTO;
use Hilos\Auth\Library\DTO\ConfirmPhoneCodeActionDTO;
use Hilos\Auth\Library\DTO\ConfirmRegisterActionDTO;
use Hilos\Auth\Library\DTO\DetectIdentifierActionDTO;
use Hilos\Auth\Library\DTO\LinkOAuthAfterReauthActionDTO;
use Hilos\Auth\Library\DTO\LoginActionDTO;
use Hilos\Auth\Library\DTO\OAuthCallbackActionDTO;
use Hilos\Auth\Library\DTO\OAuthCreateAccountActionDTO;
use Hilos\Auth\Library\DTO\OAuthReturnTargetActionDTO;
use Hilos\Auth\Library\DTO\OAuthReturnTargetReplyDTO;
use Hilos\Auth\Library\DTO\OAuthStartActionDTO;
use Hilos\Auth\Library\DTO\PasskeyDiscoverableLoginOptionsActionDTO;
use Hilos\Auth\Library\DTO\PasskeyLoginConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterOptionsActionDTO;
use Hilos\Auth\Library\DTO\RegisterActionDTO;
use Hilos\Auth\Library\DTO\RegistrationPasskeyOptionsActionDTO;
use Hilos\Auth\Library\DTO\RequestMagicLinkActionDTO;
use Hilos\Auth\Library\DTO\RequestPasswordResetActionDTO;
use Hilos\Auth\Library\DTO\RequestPhoneCodeActionDTO;
use Hilos\Auth\Library\DTO\RequestRegisterConfirmActionDTO;
use Hilos\Auth\Method\AuthMethodDirectory;
use Hilos\Auth\OAuth\DTO\OAuthAuthorizeSignalData;
use Hilos\Auth\OAuth\DTO\OAuthPendingLoginSignalData;
use Hilos\Auth\OAuth\HttpOAuthProvider;
use Hilos\Auth\OAuth\OAuthAccountTokenSigner;
use Hilos\Auth\OAuth\OAuthLinkTokenSigner;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderInterface;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Auth\OAuth\OAuthProviderRegistry;
use Hilos\Auth\OAuth\OAuthService;
use Hilos\Auth\OAuth\OAuthStateSigner;
use Hilos\Auth\Registration\RegistrationReservationService;
use Hilos\Auth\Verification\VerificationService;
use Hilos\Auth\WebAuthn\Base64Url;
use Hilos\Auth\WebAuthn\ClientData;
use Hilos\Auth\WebAuthn\DTO\PasskeyOptionsSignalData;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\Definition\AuthFeature;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\UserVerification as EntityUserVerification;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Collection\UserVerifications;
use Hilos\Database\Object\Item\Identity;
use Hilos\Database\Object\Item\PasskeyCredential;
use Hilos\Database\Object\Item\UserVerification;
use Hilos\Database\SqlParam;
use Hilos\Database\SqlParamCollection;
use Hilos\Database\Verification\VerificationType;
use Hilos\Hilos;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSignificance;
use Hilos\Mail\DTO\MailSendSignalData;
use Hilos\Mail\HilosMailer;
use Hilos\Mail\Template\MailTemplateCatalogConstants;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt;
use Hilos\Runtime\State\Item\HilosSessionRotation;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\State\Item\RecoveryWaiter;
use Hilos\Runtime\State\Item\RegistrationWaiter;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Sms\DTO\SmsSendSignalData;
use Hilos\Sms\HilosSmsSender;
use Hilos\Sms\Template\SmsTemplateCatalogConstants;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Auth\Method\Fixtures\AuthMethodTestDirectory;
use Hilos\Tests\Unit\Auth\Method\Fixtures\AuthMethodTestSettings;
use Hilos\Tests\Unit\Auth\WebAuthn\WebAuthnTestVectors;
use Hilos\Theme\ThemeSettingsCatalog;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\DataProvider;

/** Browser action proofs through the users library and the session holder's normal handoff. */
final class HilosAuthActionWireContractTest extends HilosSessionIntegrationTestCase
{
    use PersonAgentFrames;
    use SessionActionWireProof;

    private const string ACCEPT_KEY = 'auth-tab';
    private const string SESSION_TOKEN = 'cc00000000000000000000000000cc04';
    private const string REQUEST_ID = '1';
    private const int CREATED_AT = 1788254100000;
    private const int USER_ID = 42;
    private const string EMAIL = 'ada@example.test';
    private const string TYPED_IDENTIFIER = '  Ada@Example.TEST  ';
    private const string PASSWORD = ' fixture password ';
    private const string WRONG_PASSWORD = 'fixture password';
    private const string CODE = '123456';
    private const int CODE_TTL = 600;
    private const string OTHER_TAB = 'other-auth-tab';
    private const string FOREIGN_TAB = 'foreign-auth-tab';
    private const string OTHER_TOKEN = 'cc00000000000000000000000000cc05';
    private const string FOREIGN_TOKEN = 'cc00000000000000000000000000cc06';
    private const string NEW_PASSWORD = 'new fixture password';
    private const string WRONG_CODE = '123457';
    private const string PHONE = '+14155552671';
    private const string LINK_TOKEN = 'fixture-link-token';
    private const array ACCEPTED_REVISIONS = ['terms' => 'current-terms'];
    private const string PRIMARY_ORIGIN = 'https://online-testing.example.test';
    private const string OAUTH_PROVIDER = OAuthProviderPreset::GITHUB->value;
    private const string OAUTH_OTHER_PROVIDER = OAuthProviderPreset::GOOGLE->value;
    private const string OAUTH_SUBJECT = 'fixture-provider-person';
    private const string OAUTH_OPENER_ORIGIN = 'http://localhost:3000';
    private const string OAUTH_AUTHORIZE_URL = 'https://provider.test/authorize?client_id=fixture-client&response_type=code&state=state-1'
        . '&redirect_uri=https%3A%2F%2Fonline-testing.example.test%2Fauth%2Fcallback';
    private const string OAUTH_TRIP_KEY = 'fedcba9876543210fedcba9876543210';
    private const string OAUTH_FIXTURE_SECRET = 'fixture-oauth-signing-secret';
    private const string OAUTH_CREATE_REQUEST_ID = '2';
    private const string PASSKEY_CONFIRM_REQUEST_ID = '2';
    private const string PASSKEY_ORIGIN = 'http://localhost';
    private const string PASSKEY_RAW_ID = 'fixture-passkey';
    private const array PASSKEY_ATTESTATION = [
        'signedChallenge' => 'fixture-signed-challenge',
        'attestationObject' => 'AQID',
        'clientDataJson' => 'BAUG',
        'transports' => ['internal'],
        'userAgent' => 'Fixture browser',
    ];

    private static ?string $preparedPasswordHash = null;

    /** @var array<string, string> Distinct open secret to the one hash stored for it */
    private static array $preparedSecretHashes = [];

    private ClassLoader $demoLoader;
    /** @var class-string<Hilos> Facade active before installing the carrier */
    private string $previousAppClass;
    private ?BrowserContext $previousBrowser;
    private ?SignalRouter $previousRouter;
    private ?RtContext $previousRt;
    private AuthActionWireUsers $users;
    private SessionsLibraryAgent $sessions;
    private OnlineTestingAgent $recipient;
    private AuthCodeAgent $codes;

    /** Reads the real detection replies as one address becomes held, proven and active. */
    public function testDetectIdentifierWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_DETECT_IDENTIFIER;
        $address = ['identifier' => self::TYPED_IDENTIFIER];
        $free = $this->reply($action, $address);
        $reservations = new RegistrationReservationService();
        $reservations->hold(IdentityType::PASSWORD, self::SESSION_TOKEN, self::EMAIL);
        $pending = $this->reply($action, $address);
        self::assertTrue($reservations->markProven(self::SESSION_TOKEN, self::EMAIL));
        $proven = $this->reply($action, $address);
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        Hilos::$db->identities->createPasswordIdentityWithHash(self::USER_ID, self::EMAIL, self::preparedPasswordHash(), verified: true);
        $active = $this->reply($action, $address);
        $invalid = $this->reply($action, ['identifier' => 'ada@']);

        WireContract::read('action/hilos_detect_identifier.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                $case,
                $this->users,
                $this->request($action, $address),
                DetectIdentifierActionDTO::class,
            ),
            'free-without-channel' => static fn (WireContractCase $case) => $case->assertSent($free),
            'pending' => static fn (WireContractCase $case) => $case->assertSent($pending),
            'proven' => static fn (WireContractCase $case) => $case->assertSent($proven),
            'active' => static fn (WireContractCase $case) => $case->assertSent($active),
            'invalid-identifier' => static fn (WireContractCase $case) => $case->assertSent($invalid),
        ]);
    }

    /** Reads the dispatcher's refusals and the session recipient's outcomes for a password submit. */
    public function testLoginWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_LOGIN;
        $credentials = ['email' => self::EMAIL, 'password' => self::PASSWORD];
        $unknown = $this->reply($action, $credentials);
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $noPassword = $this->reply($action, $credentials);
        Hilos::$db->identities->createPasswordIdentityWithHash(self::USER_ID, self::EMAIL, self::preparedPasswordHash(), verified: true);
        $wrong = $this->reply($action, ['email' => self::EMAIL, 'password' => self::WRONG_PASSWORD]);

        Hilos::$db->users[self::USER_ID]->actions->setBlock(true);
        $blocked = $this->reply($action, $credentials);
        Hilos::$db->users[self::USER_ID]->actions->setBlock(false);

        $this->enrollSecondFactor(self::USER_ID);
        $secondFactor = $this->reply($action, $credentials);
        Hilos::$db->secondFactors->actions->deleteForUser(self::USER_ID);

        $this->carryFrames();
        $accepted = $this->sessionReplyFrame(
            $this->users,
            $this->request($action, $credentials),
            null,
            $this->carrySignedInFrames(...),
        );
        self::assertSame(self::USER_ID, Hilos::$rt->sessionConnectionsSource()?->get(self::ACCEPT_KEY)?->userId);

        WireContract::read('action/hilos_login.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                $case,
                $this->users,
                $this->request($action, $credentials),
                LoginActionDTO::class,
            ),
            'unknown-email' => static fn (WireContractCase $case) => $case->assertSent($unknown),
            'no-password' => static fn (WireContractCase $case) => $case->assertSent($noPassword),
            'wrong-password' => static fn (WireContractCase $case) => $case->assertSent($wrong),
            'account-blocked' => static fn (WireContractCase $case) => $case->assertSent($blocked),
            'second-factor' => static fn (WireContractCase $case) => $case->assertSent($secondFactor),
            'signed-in' => static fn (WireContractCase $case) => $case->assertSent($accepted),
        ]);
    }

    /** Sends the first code and distinguishes the validation and consent refusals. */
    public function testRegisterWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_REGISTER;
        $data = ['email' => self::EMAIL, 'acceptedRevisions' => self::ACCEPTED_REVISIONS];
        $invalid = $this->reply($action, ['email' => 'ada@', 'acceptedRevisions' => self::ACCEPTED_REVISIONS]);
        $unpublished = $this->reply($action, $data);
        $empty = $this->reply($action, [...$data, 'email' => ' ']);
        AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
        $noConsent = $this->reply($action, ['email' => self::EMAIL]);
        $revised = $this->reply($action, ['email' => self::EMAIL, 'acceptedRevisions' => ['terms' => 'earlier-terms']]);

        $sent = $this->reply($action, $data, expectedLetters: 1);
        self::assertSame(self::EMAIL, Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)?->pendingRegistrationIdentifier);

        $this->seedSendCap();
        $cap = $this->reply($action, $data, expectedLetters: 0);
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $taken = $this->reply($action, $data);

        $this->proveAction(WireContract::read('action/hilos_register.json'), $action, $data, RegisterActionDTO::class, [
            'invalid-email' => $invalid,
            'terms-unpublished' => $unpublished,
            'consent-required' => $noConsent,
            'consent-revised' => $revised,
            'code-sent' => $sent,
            'send-cap-reached' => $cap,
            'identifier-taken' => $taken,
        ]);
    }

    /** Re-sends on a live hold, or answers why another code cannot be issued. */
    public function testRequestRegisterConfirmWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_REQUEST_REGISTER_CONFIRM;
        $data = ['email' => self::EMAIL];
        $expired = $this->reply($action, $data);
        $reservations = new RegistrationReservationService();
        $reservations->hold(IdentityType::PASSWORD, self::SESSION_TOKEN, 'other@example.test');
        $moved = $this->reply($action, $data);

        $this->holdRegistration();
        $sent = $this->reply($action, $data, expectedLetters: 1);
        $cooldown = $this->reply($action, $data, expectedLetters: 0);

        $this->seedSendCap();
        $cap = $this->reply($action, $data, expectedLetters: 0);
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $taken = $this->reply($action, $data);

        $this->proveAction(
            WireContract::read('action/hilos_request_register_confirm.json'),
            $action,
            $data,
            RequestRegisterConfirmActionDTO::class,
            [
                'reservation-expired' => $expired,
                'registration-moved' => $moved,
                'code-sent' => $sent,
                'cooldown' => $cooldown,
                'send-cap-reached' => $cap,
                'identifier-taken' => $taken,
            ],
        );
    }

    /** Reads the code check's dispatch error and the session holder's movement to the password step. */
    public function testConfirmRegisterWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_CONFIRM_REGISTER;
        $data = ['email' => self::EMAIL, 'code' => self::CODE];
        $expired = $this->reply($action, $data);
        $reservations = new RegistrationReservationService();
        $reservations->hold(IdentityType::PASSWORD, self::SESSION_TOKEN, 'other@example.test');
        $moved = $this->reply($action, $data);
        $this->holdRegistration();
        $this->seedRegistrationChallenge();

        $wrongCode = $this->reply($action, ['email' => self::EMAIL, 'code' => '123457']);
        $accepted = $this->reply($action, $data);
        self::assertSame(self::EMAIL, $reservations->findProvenForSession(self::SESSION_TOKEN)?->identifier);
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $taken = $this->reply($action, $data);

        $this->proveAction(WireContract::read('action/hilos_confirm_register.json'), $action, $data, ConfirmRegisterActionDTO::class, [
            'reservation-expired' => $expired,
            'registration-moved' => $moved,
            'wrong-code' => $wrongCode,
            'code-proven' => $accepted,
            'identifier-taken' => $taken,
        ]);
    }

    /** Creates the password identity on the proved address and receives the landed session's reply. */
    public function testCompleteRegistrationWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_COMPLETE_REGISTRATION;
        $data = ['password' => self::PASSWORD, 'themePick' => ThemeSettingsCatalog::DARK];
        $expired = $this->reply($action, $data);
        $this->holdRegistration(proven: true);
        $consentRequired = $this->reply($action, $data);
        $short = $this->reply($action, ['password' => 'short', 'themePick' => ThemeSettingsCatalog::DARK]);
        $common = $this->reply($action, ['password' => 'password123', 'themePick' => ThemeSettingsCatalog::DARK]);
        $this->holdTakenRegistration();
        $taken = $this->reply($action, $data);
        $this->holdRegistration(proven: true, accepted: self::ACCEPTED_REVISIONS);
        $landed = $this->reply($action, $data);
        $this->assertRegisteredSession(IdentityType::PASSWORD);

        $this->proveAction(
            WireContract::read('action/hilos_complete_registration.json'),
            $action,
            $data,
            CompleteRegistrationActionDTO::class,
            [
                'reservation-expired' => $expired,
                'consent-required' => $consentRequired,
                'password-too-short' => $short,
                'password-too-common' => $common,
                'identifier-taken' => $taken,
                'registered' => $landed,
            ],
        );
    }

    /** Lands a proved address as a magic-link identity from the passwordless submit. */
    public function testCompleteRegistrationPasswordlessWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSWORDLESS;
        $data = ['themePick' => ThemeSettingsCatalog::DARK];
        $expired = $this->reply($action, $data);
        $this->holdRegistration(proven: true);
        $consentRequired = $this->reply($action, $data);
        $this->holdTakenRegistration();
        $taken = $this->reply($action, $data);
        $this->holdRegistration(proven: true, accepted: self::ACCEPTED_REVISIONS);
        $landed = $this->reply($action, $data);
        $this->assertRegisteredSession(IdentityType::MAGIC_LINK);

        $this->proveAction(
            WireContract::read('action/hilos_complete_registration_passwordless.json'),
            $action,
            $data,
            CompleteRegistrationPasswordlessActionDTO::class,
            [
                'reservation-expired' => $expired,
                'consent-required' => $consentRequired,
                'identifier-taken' => $taken,
                'registered' => $landed,
            ],
        );
    }

    /** Frees the hold and answers the cancel after the session holder drops its wait. */
    public function testCancelRegistrationWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_CANCEL_REGISTRATION;
        AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
        $this->reply(
            HilosSignalConstants::HILOS_REGISTER,
            ['email' => self::EMAIL, 'acceptedRevisions' => self::ACCEPTED_REVISIONS],
            expectedLetters: 1,
        );
        self::assertSame(self::EMAIL, Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)?->pendingRegistrationIdentifier);
        $canceled = $this->reply($action, []);
        self::assertNull(new RegistrationReservationService()->findActiveForSession(self::SESSION_TOKEN));
        self::assertNull(Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)?->pendingRegistrationIdentifier);

        $this->proveAction(
            WireContract::read('action/hilos_cancel_registration.json'),
            $action,
            [],
            CancelRegistrationActionDTO::class,
            ['canceled' => $canceled],
        );
    }

    /** @return iterable<string, array{?string}> Tracked and untracked cancel requests */
    public static function canceledRegistrationAnswers(): iterable
    {
        yield 'with-request-id' => [self::REQUEST_ID];
        yield 'without-request-id' => [null];
    }

    /**
     * Publishes the cleared code step once to each live tab of the session, and answers only a tracked cancel.
     *
     * @param ?string $requestId Request the cancel carries, or null when nobody is waiting
     */
    #[DataProvider('canceledRegistrationAnswers')]
    public function testCancelRegistrationPublishesClearedStep(?string $requestId): void
    {
        $this->registerConnection(self::OTHER_TAB, self::SESSION_TOKEN);
        self::seedSession(self::OTHER_TOKEN, null, self::CREATED_AT, null);
        $this->registerConnection(self::FOREIGN_TAB, self::OTHER_TOKEN);
        AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
        $this->reply(
            HilosSignalConstants::HILOS_REGISTER,
            ['email' => self::EMAIL, 'acceptedRevisions' => self::ACCEPTED_REVISIONS],
            expectedLetters: 1,
        );
        self::assertSame(self::EMAIL, Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)?->pendingRegistrationIdentifier);
        $reservation = new RegistrationReservationService()->findActiveForSession(self::SESSION_TOKEN);
        self::assertNotNull($reservation);
        self::assertFalse($reservation->isProven());
        $this->carryFrames();

        $this->assertClearedStepDelivery($this->dispatchRegistrationCancel($requestId), $requestId);
    }

    /** Orders the recovery mail, reuses the active code during cooldown, and reads both refusal shapes. */
    public function testRequestPasswordResetWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_REQUEST_PASSWORD_RESET;
        $data = ['email' => self::EMAIL];
        $unknown = $this->reply($action, $data);
        $this->seedPasswordAccount();
        $sent = $this->reply($action, $data, 1, MailTemplateCatalogConstants::AUTH_PASSWORD_RESET);
        $cooldown = $this->reply($action, $data, 0, MailTemplateCatalogConstants::AUTH_PASSWORD_RESET);
        $this->seedSendCap(VerificationType::PASSWORD_RESET);
        $capped = $this->reply($action, $data, 0, MailTemplateCatalogConstants::AUTH_PASSWORD_RESET);

        $this->proveAction(WireContract::read('action/hilos_request_password_reset.json'), $action, $data, RequestPasswordResetActionDTO::class, [
            'no-password' => $unknown,
            'code-sent' => $sent,
            'cooldown' => $cooldown,
            'send-cap-reached' => $capped,
        ]);
    }

    /** Reads the expired and mistyped code outcomes and the session holder's password-step grant. */
    public function testConfirmPasswordResetWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_CONFIRM_PASSWORD_RESET;
        $data = ['email' => self::EMAIL, 'code' => self::CODE];
        $this->seedPasswordAccount();
        $expired = $this->reply($action, $data);
        $this->seedChallenge(VerificationType::PASSWORD_RESET);
        $wrong = $this->reply($action, ['email' => self::EMAIL, 'code' => self::WRONG_CODE]);
        $granted = $this->reply($action, $data);

        $this->proveAction(WireContract::read('action/hilos_confirm_password_reset.json'), $action, $data, ConfirmPasswordResetActionDTO::class, [
            'code-expired' => $expired,
            'wrong-code' => $wrong,
            'code-proven' => $granted,
        ]);
    }

    /** A granted recovery goes through the person's writer before the session holder replies. */
    public function testCompletePasswordResetWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_COMPLETE_PASSWORD_RESET;
        $data = ['password' => self::NEW_PASSWORD];
        $this->seedPasswordAccount();
        $expired = $this->reply($action, $data);
        $this->seedChallenge(VerificationType::PASSWORD_RESET);
        $this->grantRecovery();
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, 'another@example.test');
        $this->registerConnection(self::OTHER_TAB, self::SESSION_TOKEN);
        $this->reply(
            HilosSignalConstants::HILOS_REQUEST_PASSWORD_RESET,
            ['email' => 'another@example.test'],
            1,
            MailTemplateCatalogConstants::AUTH_PASSWORD_RESET,
            acceptKey: self::OTHER_TAB,
        );
        $moved = $this->reply($action, $data);

        $this->grantRecovery();
        $unchanged = $this->reply($action, ['password' => self::PASSWORD]);
        $common = $this->reply($action, ['password' => 'password123']);
        $short = $this->reply($action, ['password' => 'short']);

        self::assertTrue(new VerificationService()->consumeActive(VerificationType::PASSWORD_RESET, self::EMAIL));
        $alreadyChanged = $this->reply($action, $data);

        $this->seedChallenge(VerificationType::PASSWORD_RESET);
        $this->grantRecovery();
        Hilos::$db->users[self::USER_ID]->actions->setBlock(true);
        $blocked = $this->reply($action, ['password' => 'alternate recovery password']);
        Hilos::$db->users[self::USER_ID]->actions->setBlock(false);

        $this->seedChallenge(VerificationType::PASSWORD_RESET);
        $this->grantRecovery();
        $this->enrollSecondFactor(self::USER_ID);
        $secondFactor = $this->reply($action, ['password' => 'password chosen after unblock']);
        Hilos::$db->secondFactors->actions->deleteForUser(self::USER_ID);

        $this->seedChallenge(VerificationType::PASSWORD_RESET);
        $this->grantRecovery();
        $changed = $this->reply($action, $data);
        self::assertSame(self::USER_ID, Hilos::$rt->sessionConnectionsSource()?->get(self::ACCEPT_KEY)?->userId);
        self::assertTrue(Hilos::$db->identities->findByIdentity(IdentityType::PASSWORD, self::EMAIL)?->verifyPassword(self::NEW_PASSWORD));

        $this->proveAction(WireContract::read('action/hilos_complete_password_reset.json'), $action, $data, CompletePasswordResetActionDTO::class, [
            'grant-expired' => $expired,
            'recovery-moved' => $moved,
            'password-unchanged' => $unchanged,
            'common-password' => $common,
            'short-password' => $short,
            'password-changed' => $changed,
            'already-changed' => $alreadyChanged,
            'account-blocked' => $blocked,
            'second-factor' => $secondFactor,
        ]);
    }

    /** The dispatch reply names the send that the code agent settles on the session's progress line. */
    public function testRequestPhoneCodeWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_REQUEST_PHONE_CODE;
        AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
        $data = ['phone' => self::PHONE, 'channel' => SmsCodeChannel::NAME, 'acceptedRevisions' => self::ACCEPTED_REVISIONS];
        $invalid = $this->reply($action, [...$data, 'phone' => '123']);
        $unavailable = $this->reply($action, [...$data, 'channel' => 'unavailable']);
        $previousSms = Hilos::$sms;
        Hilos::$sms = new HilosSmsSender();
        try {
            $sent = $this->phoneOrder($data, HilosCodeSendAttempt::REASON_CODE_SENT, expectedSms: 1);
            $cooldown = $this->phoneOrder($data, HilosCodeSendAttempt::REASON_RATE_LIMITED, expectedSms: 0);
            $this->seedSendCap(VerificationType::SMS_LOGIN, self::PHONE);
            $capped = $this->phoneOrder($data, HilosCodeSendAttempt::REASON_CAP_REACHED, expectedSms: 0);
        } finally {
            Hilos::$sms = $previousSms;
        }

        $this->proveAction(WireContract::read('action/hilos_request_phone_code.json'), $action, $data, RequestPhoneCodeActionDTO::class, [
            'invalid-phone' => $invalid,
            'unavailable-channel' => $unavailable,
            'ordered' => $sent,
            'cooldown' => $cooldown,
            'send-cap-reached' => $capped,
        ]);
    }

    /** Reads an ordinary typo, a stale signup, and the two successful endings of a phone proof. */
    public function testConfirmPhoneCodeWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_CONFIRM_PHONE_CODE;
        AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
        $data = ['phone' => self::PHONE, 'code' => self::CODE, 'themePick' => ThemeSettingsCatalog::DARK];
        $this->seedChallenge(VerificationType::SMS_LOGIN, self::PHONE);
        $wrong = $this->reply($action, [...$data, 'code' => self::WRONG_CODE]);
        $expired = $this->reply($action, $data);
        $this->holdRegistration(accepted: self::ACCEPTED_REVISIONS);
        $this->seedChallenge(VerificationType::SMS_LOGIN, self::PHONE);
        $moved = $this->reply($action, $data);

        new RegistrationReservationService()->hold(IdentityType::SMS, self::SESSION_TOKEN, self::PHONE, self::ACCEPTED_REVISIONS);
        $this->seedChallenge(VerificationType::SMS_LOGIN, self::PHONE);
        $registered = $this->reply($action, $data);
        $user = Hilos::$db->identities->findByIdentity(IdentityType::SMS, self::PHONE)?->userId;
        self::assertNotNull($user);
        self::assertSame($user, Hilos::$rt->sessionConnectionsSource()?->get(self::ACCEPT_KEY)?->userId);

        $signIn = $this->signInWithCode($user, $action, $data, VerificationType::SMS_LOGIN, self::PHONE, self::CODE);

        $this->proveAction(WireContract::read('action/hilos_confirm_phone_code.json'), $action, $data, ConfirmPhoneCodeActionDTO::class, [
            'wrong-code' => $wrong,
            'reservation-expired' => $expired,
            'registration-moved' => $moved,
            'registered' => $registered,
            ...$signIn,
        ]);
    }

    /** Orders the letter from the users library and reads consent and send gate outcomes. */
    public function testRequestMagicLinkWireContract(): void
    {
        $this->withInstallationOrigins(function (): void {
            $action = HilosSignalConstants::HILOS_REQUEST_MAGIC_LINK;
            $data = ['email' => self::EMAIL, 'acceptedRevisions' => self::ACCEPTED_REVISIONS];
            $unpublished = $this->reply($action, $data);
            $empty = $this->reply($action, [...$data, 'email' => ' ']);
            AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
            $required = $this->reply($action, ['email' => self::EMAIL]);
            $revised = $this->reply($action, ['email' => self::EMAIL, 'acceptedRevisions' => ['terms' => 'earlier-terms']]);
            $sent = $this->reply($action, $data, 1, MailTemplateCatalogConstants::AUTH_MAGIC_LINK);
            $cooldown = $this->reply($action, $data, 0, MailTemplateCatalogConstants::AUTH_MAGIC_LINK);
            $this->seedSendCap(VerificationType::MAGIC_LINK);
            $capped = $this->reply($action, $data, 0, MailTemplateCatalogConstants::AUTH_MAGIC_LINK);

            $this->proveAction(WireContract::read('action/hilos_request_magic_link.json'), $action, $data, RequestMagicLinkActionDTO::class, [
                'terms-unpublished' => $unpublished,
                'empty-email' => $empty,
                'consent-required' => $required,
                'consent-revised' => $revised,
                'link-sent' => $sent,
                'cooldown' => $cooldown,
                'send-cap-reached' => $capped,
            ]);
        });
    }

    /** Opening a link goes back to the address on expiry and can land or sign in an account. */
    public function testConfirmMagicLinkWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK;
        $data = ['email' => self::EMAIL, 'token' => self::LINK_TOKEN, 'themePick' => ThemeSettingsCatalog::DARK];
        $this->proveMagicLinkEnding(
            WireContract::read('action/hilos_confirm_magic_link.json'),
            $action,
            $data,
            ConfirmMagicLinkActionDTO::class,
            VerificationType::MAGIC_LINK,
            self::LINK_TOKEN,
        );
    }

    /** The typed half of the letter refuses in place and has the same two successful endings. */
    public function testConfirmMagicLinkCodeWireContract(): void
    {
        $action = HilosSignalConstants::HILOS_CONFIRM_MAGIC_LINK_CODE;
        $data = ['email' => self::EMAIL, 'code' => self::CODE, 'themePick' => ThemeSettingsCatalog::DARK];
        $this->proveMagicLinkEnding(
            WireContract::read('action/hilos_confirm_magic_link_code.json'),
            $action,
            $data,
            ConfirmMagicLinkCodeActionDTO::class,
            VerificationType::MAGIC_LINK_CODE,
            self::CODE,
        );
    }

    /** Adds a passkey on a signed-in tab and receives the person's confirmation of the stored key. */
    public function testPasskeyEnrollmentWireContract(): void
    {
        $this->withPasskeySecret(function (): void {
            $vectors = new WebAuthnTestVectors();
            [$accepted, $stored] = $this->enrollPasskey($vectors);
            $this->proveAction(
                WireContract::read('action/hilos_passkey_register_options.json'),
                HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS,
                [],
                PasskeyRegisterOptionsActionDTO::class,
                ['accepted' => $accepted],
            );
            $this->proveAction(
                WireContract::read('action/hilos_passkey_register_confirm.json'),
                HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM,
                self::PASSKEY_ATTESTATION,
                PasskeyRegisterConfirmActionDTO::class,
                ['stored' => $stored],
                self::PASSKEY_CONFIRM_REQUEST_ID,
            );
        });
    }

    /** Signs in the guest after the person's agent records the assertion from an enrolled key. */
    public function testPasskeyLoginWireContract(): void
    {
        $this->withPasskeySecret(function (): void {
            $vectors = new WebAuthnTestVectors();
            $this->enrollPasskey($vectors);
            $credential = Hilos::$db->passkeyCredentials->findByCredentialId(Base64Url::encode(self::PASSKEY_RAW_ID));
            self::assertNotNull($credential);

            $optionsAction = HilosSignalConstants::HILOS_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS;
            [$accepted, $signal] = $this->requestPasskeyOptions($optionsAction);
            $options = $signal->data->data;
            $request = [
                'signedChallenge' => 'fixture-signed-challenge',
                'credentialId' => 'BwgJ',
                'authenticatorData' => 'CgsM',
                'clientDataJson' => 'BAUG',
                'signature' => 'DQ4P',
                'userHandle' => 'EBES',
            ];
            $action = HilosSignalConstants::HILOS_PASSKEY_LOGIN_CONFIRM;
            $unknownCredential = $this->reply(
                $action,
                [...$request, 'signedChallenge' => $options->signedChallenge],
                requestId: self::PASSKEY_CONFIRM_REQUEST_ID,
            );

            $signedIn = $this->sessionReplyFrame(
                $this->users,
                $this->request(
                    $action,
                    $this->passkeyAssertion($vectors, $options, $credential, 1),
                    requestId: self::PASSKEY_CONFIRM_REQUEST_ID,
                ),
                null,
                $this->carrySignedInFrames(...),
            );
            self::assertSame(self::USER_ID, Hilos::$rt->sessionConnectionsSource()?->get(self::ACCEPT_KEY)?->userId);
            self::assertSame(1, Hilos::$db->passkeyCredentials->findByCredentialId($credential->credentialId)?->signCount);

            self::seedSession(self::FOREIGN_TOKEN, null, self::CREATED_AT, null);
            $this->registerConnection(self::FOREIGN_TAB, self::FOREIGN_TOKEN);
            $this->enrollSecondFactor(self::USER_ID);
            [, $secondOptions] = $this->requestPasskeyOptions($optionsAction, acceptKey: self::FOREIGN_TAB);
            $secondFactor = $this->reply(
                $action,
                $this->passkeyAssertion($vectors, $secondOptions->data->data, $credential, 2),
                acceptKey: self::FOREIGN_TAB,
                requestId: self::PASSKEY_CONFIRM_REQUEST_ID,
            );
            Hilos::$db->secondFactors->actions->deleteForUser(self::USER_ID);
            $this->carryFrames();

            $this->proveAction(
                WireContract::read('action/hilos_passkey_discoverable_login_options.json'),
                $optionsAction,
                [],
                PasskeyDiscoverableLoginOptionsActionDTO::class,
                ['accepted' => $accepted],
            );
            $this->proveAction(
                WireContract::read('action/hilos_passkey_login_confirm.json'),
                $action,
                $request,
                PasskeyLoginConfirmActionDTO::class,
                ['signed-in' => $signedIn, 'second-factor' => $secondFactor, 'unknown-credential' => $unknownCredential],
                self::PASSKEY_CONFIRM_REQUEST_ID,
            );
        });
    }

    /** Opens registration on either road and reads the replies for a live or released hold. */
    public function testPasskeyNewAccountWireContract(): void
    {
        $this->withPasskeySecret(function (): void {
            $action = HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS;
            $address = ['identifier' => self::EMAIL];
            $expired = $this->reply($action, $address);
            AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
            $this->holdRegistration(proven: true, accepted: self::ACCEPTED_REVISIONS);
            [$accepted, $signal] = $this->requestPasskeyOptions($action, $address);

            $completion = HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSKEY;
            $theme = ['themePick' => ThemeSettingsCatalog::DARK];
            new RegistrationReservationService()->release(self::SESSION_TOKEN);
            $expiredAfterOptions = $this->reply(
                $completion,
                [...$address, ...$this->attestPasskey(new WebAuthnTestVectors(), $signal->data->data), ...$theme],
                requestId: self::PASSKEY_CONFIRM_REQUEST_ID,
            );

            $this->holdRegistration(proven: true, accepted: self::ACCEPTED_REVISIONS);
            [, $liveSignal] = $this->requestPasskeyOptions($action, $address);
            $registered = $this->reply(
                $completion,
                [...$address, ...$this->attestPasskey(new WebAuthnTestVectors(), $liveSignal->data->data), ...$theme],
                requestId: self::PASSKEY_CONFIRM_REQUEST_ID,
            );
            $this->assertRegisteredSession(IdentityType::MAGIC_LINK);
            $credential = Hilos::$db->passkeyCredentials->findByCredentialId(Base64Url::encode(self::PASSKEY_RAW_ID));
            self::assertNotNull($credential);
            self::assertSame($credential->userId, Hilos::$rt->sessionConnectionsSource()?->get(self::ACCEPT_KEY)?->userId);

            $consent = ['acceptedRevisions' => self::ACCEPTED_REVISIONS];
            [$addresslessAccepted, $addresslessRegistered] = $this->registerPasskeyWithoutAddress($consent, $theme);

            WireContract::read('action/hilos_registration_passkey_options.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                    $case,
                    $this->users,
                    $this->request($action, $address),
                    RegistrationPasskeyOptionsActionDTO::class,
                    [...$address, 'acceptedRevisions' => null],
                ),
                'request-without-address' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                    $case,
                    $this->users,
                    $this->request($action, $consent, self::OTHER_TAB),
                    RegistrationPasskeyOptionsActionDTO::class,
                    ['identifier' => null, ...$consent],
                ),
                'accepted' => static function (WireContractCase $case) use ($accepted, $addresslessAccepted): void {
                    $case->assertSent($accepted);
                    $case->assertSent($addresslessAccepted);
                },
                'reservation-expired' => static fn (WireContractCase $case) => $case->assertSent($expired),
            ]);
            WireContract::read('action/hilos_complete_registration_passkey.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                    $case,
                    $this->users,
                    $this->request(
                        $completion,
                        [...$address, ...self::PASSKEY_ATTESTATION, ...$theme],
                        requestId: self::PASSKEY_CONFIRM_REQUEST_ID,
                    ),
                    CompleteRegistrationPasskeyActionDTO::class,
                    [...$address, ...self::PASSKEY_ATTESTATION, 'acceptedRevisions' => null, ...$theme],
                ),
                'request-without-address' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                    $case,
                    $this->users,
                    $this->request(
                        $completion,
                        [...$consent, ...self::PASSKEY_ATTESTATION, ...$theme],
                        self::OTHER_TAB,
                        self::PASSKEY_CONFIRM_REQUEST_ID,
                    ),
                    CompleteRegistrationPasskeyActionDTO::class,
                    ['identifier' => null, ...self::PASSKEY_ATTESTATION, ...$consent, ...$theme],
                ),
                'registered' => static function (WireContractCase $case) use ($registered, $addresslessRegistered): void {
                    $case->assertSent($registered);
                    $case->assertSent($addresslessRegistered);
                },
                'reservation-expired' => static fn (WireContractCase $case) => $case->assertSent($expiredAfterOptions),
            ]);
        });
    }

    /** Compares the three browser option shapes at the server's WebSocket encoder. */
    public function testPasskeyOptionsWireContract(): void
    {
        $this->withPasskeySecret(function (): void {
            [, $login] = $this->requestPasskeyOptions(HilosSignalConstants::HILOS_PASSKEY_DISCOVERABLE_LOGIN_OPTIONS);
            $this->holdRegistration(proven: true, accepted: self::ACCEPTED_REVISIONS);
            [, $newAccount] = $this->requestPasskeyOptions(
                HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
                ['identifier' => self::EMAIL],
            );
            $this->openPasskeyProfile();
            [, $register] = $this->requestPasskeyOptions(HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS, acceptKey: self::OTHER_TAB);
            WireContract::read('frame/hilos_passkey_options.json')->prove([
                'login' => static fn (WireContractCase $case) => $case->assertSent(WireContractServer::frame($login)),
                'register' => static fn (WireContractCase $case) => $case->assertSent(WireContractServer::frame($register)),
                'new-account' => static fn (WireContractCase $case) => $case->assertSent(WireContractServer::frame($newAccount)),
            ]);
        });
    }

    public function testOAuthStartWireContract(): void
    {
        $this->withInstallationOrigins(function (): void {
            $action = HilosSignalConstants::HILOS_OAUTH_START;
            $data = ['provider' => self::OAUTH_PROVIDER, 'tripId' => '1', 'openerOrigin' => self::OAUTH_OPENER_ORIGIN];
            $unavailable = $this->reply($action, $data);
            $this->installOAuthProvider();
            $authorize = null;
            $accepted = $this->sessionReplyFrame(
                $this->users,
                $this->request($action, $data),
                null,
                function () use (&$authorize): array {
                    $frames = $this->carryFrames();
                    $authorize = $this->oauthAuthorizeFrame($frames);

                    return $frames;
                },
            );

            $this->proveAction(WireContract::read('action/hilos_oauth_start.json'), $action, $data, OAuthStartActionDTO::class, [
                'accepted' => $accepted,
                'provider-unavailable' => $unavailable,
            ]);
            WireContract::read('frame/hilos_oauth_authorize.json')->prove([
                'authorize-provider' => static fn (WireContractCase $case) => $case->assertSent($authorize),
            ]);
        }, self::PRIMARY_ORIGIN . ',' . self::OAUTH_OPENER_ORIGIN);
    }

    public function testOAuthCallbackWireContract(): void
    {
        $this->installOAuthProvider();
        $action = HilosSignalConstants::HILOS_OAUTH_CALLBACK;
        $data = [
            'provider' => self::OAUTH_PROVIDER,
            'code' => 'code-1',
            'state' => 'state-1',
            'tripKey' => self::OAUTH_TRIP_KEY,
        ];
        $unverified = $this->reply($action, $data);
        $this->withInstallationOrigins(function () use ($action, $data, $unverified): void {
            $accepted = $this->sessionReplyFrame(
                $this->users,
                $this->request($action, [...$data, 'state' => self::oauthLoginState()]),
                null,
                function () use ($data): array {
                    $frames = $this->carryFrames();
                    $pending = array_values(array_filter(
                        $frames,
                        static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_OAUTH_PENDING,
                    ));
                    self::assertCount(1, $pending);
                    self::assertInstanceOf(AgentSignalData::class, $pending[0]->data);
                    self::assertInstanceOf(OAuthPendingLoginSignalData::class, $pending[0]->data->data);
                    self::assertSame($data['code'], $pending[0]->data->data->code);

                    return $frames;
                },
            );
            $this->proveAction(WireContract::read('action/hilos_oauth_callback.json'), $action, $data, OAuthCallbackActionDTO::class, [
                'accepted' => $accepted,
                'unverified-return' => $unverified,
            ]);
        }, self::PRIMARY_ORIGIN . ',' . self::OAUTH_OPENER_ORIGIN);
    }

    public function testOAuthCallbackRefusesAChangedSessionOrProviderBeforeOpeningATrip(): void
    {
        $this->installOAuthProvider();
        self::seedSession(self::OTHER_TOKEN, null, self::CREATED_AT, null);
        $this->registerConnection(self::OTHER_TAB, self::OTHER_TOKEN);
        $this->withInstallationOrigins(function (): void {
            $data = [
                'provider' => self::OAUTH_PROVIDER,
                'code' => 'code-1',
                'state' => self::oauthLoginState(),
                'tripKey' => self::OAUTH_TRIP_KEY,
            ];
            $this->assertOAuthCallbackRefused($data, self::OTHER_TAB);
            $this->assertOAuthCallbackRefused([...$data, 'provider' => self::OAUTH_OTHER_PROVIDER], self::ACCEPT_KEY);
        }, self::PRIMARY_ORIGIN . ',' . self::OAUTH_OPENER_ORIGIN);
    }

    public function testOAuthReturnTargetWireContract(): void
    {
        $provider = $this->createMock(HttpOAuthProvider::class);
        $provider->method('getKey')->willReturn(self::OAUTH_PROVIDER);
        $provider->method('buildAuthorizeUrl')->willReturnCallback(
            static fn (string $state): string => str_replace('state=state-1', 'state=' . rawurlencode($state), self::OAUTH_AUTHORIZE_URL),
        );
        $provider->expects(self::never())->method('buildTokenRequest');
        $provider->expects(self::never())->method('buildUserInfoRequest');
        $service = $this->installOAuthProvider($provider);

        self::seedSession(self::OTHER_TOKEN, self::USER_ID, self::CREATED_AT, null);
        $this->registerConnection(self::OTHER_TAB, self::OTHER_TOKEN);
        $this->withInstallationOrigins(function () use ($service): void {
            $loginUrl = $service->beginAuthorization(self::OAUTH_PROVIDER, self::SESSION_TOKEN, openerOrigin: self::OAUTH_OPENER_ORIGIN);
            $linkUrl = $service->beginAuthorization(
                self::OAUTH_PROVIDER,
                self::OTHER_TOKEN,
                OAuthStateSigner::MODE_LINK,
                self::OAUTH_OPENER_ORIGIN,
                self::USER_ID,
            );
            parse_str(parse_url($loginUrl, PHP_URL_QUERY), $login);
            parse_str(parse_url($linkUrl, PHP_URL_QUERY), $link);
            $expired = new OAuthStateSigner(self::OAUTH_FIXTURE_SECRET)->issue(
                self::SESSION_TOKEN,
                -self::CODE_TTL,
                OAuthStateSigner::MODE_LOGIN,
                self::OAUTH_PROVIDER,
                self::OAUTH_OPENER_ORIGIN,
            );
            $expiredLink = new OAuthStateSigner(self::OAUTH_FIXTURE_SECRET)->issue(
                self::OTHER_TOKEN,
                -self::CODE_TTL,
                OAuthStateSigner::MODE_LINK,
                self::OAUTH_PROVIDER,
                self::OAUTH_OPENER_ORIGIN,
                self::USER_ID,
            );

            $this->proveAction(
                WireContract::read('action/hilos_oauth_return_target.json'),
                HilosSignalConstants::HILOS_OAUTH_RETURN_TARGET,
                ['state' => 'state-1', 'callbackOrigin' => self::PRIMARY_ORIGIN],
                OAuthReturnTargetActionDTO::class,
                [
                    'same-session' => $this->oauthReturnTargetReply($login['state'], self::ACCEPT_KEY),
                    'other-session' => $this->oauthReturnTargetReply($login['state'], self::OTHER_TAB),
                    'link' => $this->oauthReturnTargetReply($link['state'], self::OTHER_TAB),
                    'refused' => $this->oauthReturnTargetReply($expired, self::ACCEPT_KEY),
                    'expired-link' => $this->oauthReturnTargetReply($expiredLink, self::ACCEPT_KEY),
                ],
            );
            $this->assertOAuthCallbackRefused([
                'provider' => self::OAUTH_PROVIDER,
                'code' => self::CODE,
                'state' => $expiredLink,
                'tripKey' => self::OAUTH_TRIP_KEY,
            ], self::OTHER_TAB);

            $reply = $this->oauthReturnTargetReply($link['state'], self::ACCEPT_KEY);
            $frame = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(SignalConstants::ACTION_SUCCESS, $frame['type']);
            self::assertSame(self::REQUEST_ID, $frame['data']['requestId']);
            self::assertSame(OAuthStateSigner::MODE_LINK, $frame['data']['reply']['mode']);
            self::assertSame(self::OAUTH_OPENER_ORIGIN, $frame['data']['reply']['openerOrigin']);
            self::assertFalse($frame['data']['reply']['sameSession']);
            self::assertNull(Hilos::$rt->sessionConnectionsSource()->get(self::ACCEPT_KEY)->userId);

            $this->assertOAuthReturnTargetRefused($login['state'], AuthMessages::OAUTH_VERIFICATION_FAILED, self::PRIMARY_ORIGIN . ':443');
            $this->assertOAuthReturnTargetRefused($expiredLink, AuthMessages::OAUTH_VERIFICATION_FAILED, self::PRIMARY_ORIGIN . ':443');
            $this->withInstallationOrigins(function () use ($expiredLink): void {
                $this->assertOAuthReturnTargetRefused($expiredLink, AuthMessages::OAUTH_VERIFICATION_FAILED);
            });

            $previousSettings = Hilos::$setting;
            $previousDisabled = AuthMethodTestSettings::$disabled;
            AuthActionWireOAuthTargetProject::initBrowser(Hilos::$browser);
            AuthMethodTestSettings::$disabled = self::OAUTH_PROVIDER;
            Hilos::$setting = new AuthMethodTestSettings();
            try {
                $this->assertOAuthReturnTargetRefused($login['state'], AuthMessages::METHOD_TURNED_OFF);
                $this->assertOAuthReturnTargetRefused($expiredLink, AuthMessages::METHOD_TURNED_OFF);
            } finally {
                Hilos::$setting = $previousSettings;
                AuthMethodTestSettings::$disabled = $previousDisabled;
                AuthActionWireProject::initBrowser(Hilos::$browser);
            }

            $this->installOAuthRegistry(new OAuthProviderRegistry());
            try {
                $this->assertOAuthReturnTargetRefused($expiredLink, AuthMessages::OAUTH_VERIFICATION_FAILED);
            } finally {
                $this->users->providerService = $service;
            }
        }, self::PRIMARY_ORIGIN . ',' . self::OAUTH_OPENER_ORIGIN);
    }

    public function testOAuthReturnTargetReadsFromAFrozenCallbackSession(): void
    {
        $this->installOAuthProvider();
        self::seedSession(self::OTHER_TOKEN, self::USER_ID, self::CREATED_AT, null);
        $this->registerConnection(self::OTHER_TAB, self::OTHER_TOKEN);
        AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
        AccountStandingResolver::forgetAll();
        try {
            Hilos::$db->legalAcceptances->actions->accept(self::USER_ID, LegalDocument::TERMS, AuthActionWireLegalCatalog::EARLIER_TERMS);
            self::assertTrue(AccountStandingResolver::isFrozen(self::USER_ID));
            $this->carryFrames();

            $this->withInstallationOrigins(function (): void {
                $reply = $this->oauthReturnTargetReply(self::oauthLoginState(), self::OTHER_TAB);
                $frame = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(SignalConstants::ACTION_SUCCESS, $frame['type'], $reply);
                self::assertSame(self::REQUEST_ID, $frame['data']['requestId']);
                self::assertSame(self::OAUTH_OPENER_ORIGIN, $frame['data']['reply']['openerOrigin']);
                self::assertFalse($frame['data']['reply']['sameSession']);
            }, self::PRIMARY_ORIGIN . ',' . self::OAUTH_OPENER_ORIGIN);
        } finally {
            AccountStandingResolver::forgetAll();
            AuthActionWireProject::initBrowser(Hilos::$browser);
        }
    }

    public function testOAuthLinkAfterReauthWireContract(): void
    {
        $service = $this->installOAuthProvider();
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        self::seedSession(self::OTHER_TOKEN, self::USER_ID, self::CREATED_AT, null);
        $this->registerConnection(self::OTHER_TAB, self::OTHER_TOKEN);
        $action = HilosSignalConstants::HILOS_LINK_OAUTH_AFTER_REAUTH;
        $data = ['token' => self::LINK_TOKEN];
        $expired = $this->reply($action, $data, acceptKey: self::OTHER_TAB);
        $token = $service->issueLinkToken(self::OAUTH_PROVIDER, self::OAUTH_SUBJECT, self::EMAIL);
        $linked = $this->reply($action, ['token' => $token], acceptKey: self::OTHER_TAB);
        $identity = Hilos::$db->identities->findByIdentity(IdentityType::OAUTH, self::OAUTH_PROVIDER . ':' . self::OAUTH_SUBJECT);
        self::assertSame(self::USER_ID, $identity?->userId);

        $contract = WireContract::read('action/hilos_link_oauth_after_reauth.json');
        $contract->prove([
            'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                $case,
                $this->users,
                $this->request($action, $data, self::OTHER_TAB),
                LinkOAuthAfterReauthActionDTO::class,
            ),
            'linked' => static fn (WireContractCase $case) => $case->assertSent($linked),
            'invalid-link' => static fn (WireContractCase $case) => $case->assertSent($expired),
        ]);
    }

    public function testOAuthCreateAccountWireContract(): void
    {
        AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
        $service = $this->installOAuthProvider();
        $action = HilosSignalConstants::HILOS_OAUTH_CREATE_ACCOUNT;
        $data = [
            'accountToken' => 'fixture-account-token',
            'acceptedRevisions' => self::ACCEPTED_REVISIONS,
            'themePick' => ThemeSettingsCatalog::DARK,
            'provider' => self::OAUTH_PROVIDER,
        ];
        $signer = new OAuthAccountTokenSigner(self::OAUTH_FIXTURE_SECRET);
        $expiredReply = function (string $provider) use ($signer, $action, $data): string {
            $expiredToken = $signer->issue(
                $provider,
                self::OAUTH_SUBJECT,
                null,
                'Fixture person',
                self::SESSION_TOKEN,
                ttlSeconds: -1,
            );

            return $this->reply(
                $action,
                [...$data, 'accountToken' => $expiredToken, 'provider' => $provider],
                requestId: self::OAUTH_CREATE_REQUEST_ID,
            );
        };
        $expired = $expiredReply('oauth:retired');
        $expiredWithGitHub = $expiredReply(self::OAUTH_PROVIDER);
        $token = $service->issueAccountToken(self::OAUTH_PROVIDER, self::OAUTH_SUBJECT, null, 'Fixture person', self::SESSION_TOKEN);
        $consent = $this->reply(
            $action,
            [...$data, 'accountToken' => $token, 'acceptedRevisions' => null, 'themePick' => null],
            requestId: self::OAUTH_CREATE_REQUEST_ID,
        );
        $created = $this->reply($action, [...$data, 'accountToken' => $token], requestId: self::OAUTH_CREATE_REQUEST_ID);
        $identity = Hilos::$db->identities->findByIdentity(IdentityType::OAUTH, self::OAUTH_PROVIDER . ':' . self::OAUTH_SUBJECT);
        self::assertNotNull($identity);
        self::assertSame($identity->userId, Hilos::$rt->sessionConnectionsSource()?->get(self::ACCEPT_KEY)?->userId);

        WireContract::read('action/hilos_oauth_create_account.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                $case,
                $this->users,
                $this->request($action, $data, requestId: self::OAUTH_CREATE_REQUEST_ID),
                OAuthCreateAccountActionDTO::class,
            ),
            'request-without-consent' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                $case,
                $this->users,
                $this->request(
                    $action,
                    [...$data, 'acceptedRevisions' => null, 'themePick' => null],
                    requestId: self::OAUTH_CREATE_REQUEST_ID,
                ),
                OAuthCreateAccountActionDTO::class,
            ),
            'sign-in-expired' => static fn (WireContractCase $case) => $case->assertSent($expired),
            'sign-in-expired-github' => static fn (WireContractCase $case) => $case->assertSent($expiredWithGitHub),
            'consent-required' => static fn (WireContractCase $case) => $case->assertSent($consent),
            'created' => static fn (WireContractCase $case) => $case->assertSent($created),
        ]);
    }

    /** Installs the registered owners and one anonymous connection over a real session row. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->demoLoader = new ClassLoader();
        $this->demoLoader->addPsr4('Demo\\OnlineTesting\\', dirname(__DIR__, 3) . '/demo/online-testing/backend');
        $this->demoLoader->register();
        $this->previousAppClass = Hilos::appClass();
        $this->previousBrowser = Hilos::$browser;
        $this->previousRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        AuthActionWireProject::initBrowser();
        Hilos::$sr = new AuthActionWireRouter();

        $runtime = new OnlineTestingRtContext();
        $runtime->mountFeatureRuntime([new AuthFeature()]);
        $runtime->configure();
        $runtime->bindStateCollectionNames();
        Hilos::$rt = $runtime;
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());

        $this->users = new AuthActionWireUsers();
        $this->sessions = new SessionsLibraryAgent();
        $this->recipient = new OnlineTestingAgent();
        $this->codes = new AuthCodeAgent();
        OwnershipDeclaration::claimRt($this->recipient::class, $this->recipient->getId());
        RtTruthSourceRegistry::registerDaemon(HilosSessionRotation::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(RecoveryWaiter::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(RegistrationWaiter::RT_COLLECTION);
        RtTruthSourceRegistry::registerDaemon(HilosCodeSendAttempt::RT_COLLECTION);

        self::runAuthStubs(down: true);
        self::runAuthStubs(down: false);
        self::seedSession(self::SESSION_TOKEN, null, self::CREATED_AT, null);
        $this->registerConnection(self::ACCEPT_KEY, self::SESSION_TOKEN);
    }

    /** Releases the runtime claims and restores the facades before the fixture drops its tables. */
    protected function tearDown(): void
    {
        $this->releasePersonAgents();
        SourceChangeBus::reset();
        self::runAuthStubs(down: true);
        RtTruthSourceRegistry::unregisterDaemon(HilosCodeSendAttempt::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(RecoveryWaiter::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(RegistrationWaiter::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(HilosSessionRotation::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterAgent($this->recipient->getId());
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousRouter;
        $this->previousAppClass::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        $this->demoLoader->unregister();

        parent::tearDown();
    }

    /** @param bool $down Whether to drop the extra tables the auth fixture needs */
    private static function runAuthStubs(bool $down): void
    {
        $stubs = $down
            ? ['create_hilos_webauthn_rp_down.sql', 'create_hilos_passkey_credential_down.sql', 'create_hilos_user_verification_down.sql']
            : ['create_hilos_user_verification.sql', 'create_hilos_passkey_credential.sql', 'create_hilos_webauthn_rp.sql'];
        foreach ($stubs as $name) {
            $stub = __DIR__ . "/../../backend/Database/Migration/Stub/{$name}";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }

    /** Hashes the fixture password once, with the parameters ordinary creation uses. */
    private static function preparedPasswordHash(): string
    {
        return self::$preparedPasswordHash ??= Identity::hashPassword(self::PASSWORD);
    }

    /**
     * Hashes one open verification secret once, the way a challenge stores it.
     *
     * @param string $secret Code or link token the fixture already holds
     */
    private static function preparedSecretHash(string $secret): string
    {
        return self::$preparedSecretHashes[$secret] ??= password_hash($secret, PASSWORD_DEFAULT);
    }

    /** @param callable(): void $prove Ceremony using an independent test installation secret */
    private function withPasskeySecret(callable $prove): void
    {
        $name = EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET->name;
        $previous = getenv($name);
        putenv($name . '=fixture-passkey-signing-secret');
        try {
            $prove();
        } finally {
            putenv($previous === false ? $name : $name . '=' . $previous);
        }
    }

    /**
     * @param callable(): void $prove Request using the test installation addresses
     * @param string $origins Canonical origins for the test
     */
    private function withInstallationOrigins(callable $prove, string $origins = self::PRIMARY_ORIGIN): void
    {
        $name = EnvConstants::HILOS_ORIGINS->name;
        $previous = getenv($name);
        putenv($name . '=' . $origins);
        try {
            $prove();
        } finally {
            putenv($previous === false ? $name : $name . '=' . $previous);
        }
    }

    /** Opens the profile in a signed-in tab, independently of the guest's session. */
    private function openPasskeyProfile(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, 'profile@example.test');
        self::seedSession(self::OTHER_TOKEN, self::USER_ID, self::CREATED_AT, null);
        $this->registerConnection(self::OTHER_TAB, self::OTHER_TOKEN);
    }

    /**
     * @param WebAuthnTestVectors $vectors Authenticator used for attestation and later assertion
     * @return array{string, string} Replies for the options and confirmation requests
     */
    private function enrollPasskey(WebAuthnTestVectors $vectors): array
    {
        $this->openPasskeyProfile();
        [$accepted, $signal] = $this->requestPasskeyOptions(HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS, acceptKey: self::OTHER_TAB);
        $stored = $this->reply(
            HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM,
            $this->attestPasskey($vectors, $signal->data->data),
            acceptKey: self::OTHER_TAB,
            requestId: self::PASSKEY_CONFIRM_REQUEST_ID,
        );
        $credential = Hilos::$db->passkeyCredentials->findByCredentialId(Base64Url::encode(self::PASSKEY_RAW_ID));
        self::assertNotNull($credential);
        self::assertSame(self::USER_ID, $credential->userId);

        return [$accepted, $stored];
    }

    /**
     * @param string $action Options action that starts the ceremony
     * @param array<string, mixed> $data Request fields fixed by the test scenario
     * @param string $acceptKey Connection requesting the options
     * @return array{string, SignalDTO} Correlated reply and separately published options frame
     */
    private function requestPasskeyOptions(string $action, array $data = [], string $acceptKey = self::ACCEPT_KEY): array
    {
        $options = null;
        $reply = $this->sessionReplyFrame(
            $this->users,
            $this->request($action, $data, $acceptKey),
            null,
            function () use ($acceptKey, &$options): array {
                $frames = $this->carryFrames();
                $signals = array_values(array_filter(
                    $frames,
                    static fn (SignalDTO $frame): bool => $frame->signalName->getName() === HilosSignalConstants::HILOS_PASSKEY_OPTIONS,
                ));
                self::assertCount(1, $signals);
                $options = $signals[0];
                self::assertInstanceOf(WebSocketSignalData::class, $options->data);
                self::assertSame($acceptKey, $options->data->targetAcceptKey);
                self::assertInstanceOf(PasskeyOptionsSignalData::class, $options->data->data);

                return $frames;
            },
        );
        self::assertInstanceOf(SignalDTO::class, $options);

        return [$reply, $options];
    }

    /**
     * @param WebAuthnTestVectors $vectors Test authenticator generating a real attestation
     * @param PasskeyOptionsSignalData $options Options published by the server before confirmation
     * @param string $rawId Credential ID of the authenticator used for this account
     * @return array<string, mixed> Confirmation request from this ceremony
     */
    private function attestPasskey(
        WebAuthnTestVectors $vectors,
        PasskeyOptionsSignalData $options,
        string $rawId = self::PASSKEY_RAW_ID,
    ): array {
        $authData = $vectors->authenticatorData(
            WebAuthnTestVectors::FLAG_USER_PRESENT | WebAuthnTestVectors::FLAG_USER_VERIFIED
                | WebAuthnTestVectors::FLAG_ATTESTED_CREDENTIAL_DATA,
            0,
            $vectors->attestedCredentialData($rawId, str_repeat("\0", 16)),
        );

        return [
            ...self::PASSKEY_ATTESTATION,
            'signedChallenge' => $options->signedChallenge,
            'attestationObject' => Base64Url::encode($vectors->attestationObject($authData)),
            'clientDataJson' => Base64Url::encode($vectors->clientDataJson($options->publicKeyOptions['challenge'], self::PASSKEY_ORIGIN)),
        ];
    }

    /**
     * @param WebAuthnTestVectors $vectors Authenticator holding the enrolled key
     * @param PasskeyOptionsSignalData $options Options published for this browser
     * @param PasskeyCredential $credential Stored key that answers the challenge
     * @param int $signCount Use count reported by the authenticator
     * @return array<string, string> Confirmation request from the authenticator
     */
    private function passkeyAssertion(
        WebAuthnTestVectors $vectors,
        PasskeyOptionsSignalData $options,
        PasskeyCredential $credential,
        int $signCount,
    ): array {
        $authData = $vectors->authenticatorData(
            WebAuthnTestVectors::FLAG_USER_PRESENT | WebAuthnTestVectors::FLAG_USER_VERIFIED,
            $signCount,
        );
        $clientData = $vectors->clientDataJson($options->publicKeyOptions['challenge'], self::PASSKEY_ORIGIN, ClientData::TYPE_GET);

        return [
            'signedChallenge' => $options->signedChallenge,
            'credentialId' => $credential->credentialId,
            'authenticatorData' => Base64Url::encode($authData),
            'clientDataJson' => Base64Url::encode($clientData),
            'signature' => Base64Url::encode($vectors->sign($authData, $clientData)),
            'userHandle' => Base64Url::encode($credential->userHandle),
        ];
    }

    /**
     * @param array{acceptedRevisions: array<string, string>} $consent Revisions accepted in the browser
     * @param array{themePick: string} $theme Theme picked in the browser
     * @return array{string, string} Correlated options and confirmation replies
     */
    private function registerPasskeyWithoutAddress(array $consent, array $theme): array
    {
        self::seedSession(self::OTHER_TOKEN, null, self::CREATED_AT, null);
        $this->registerConnection(self::OTHER_TAB, self::OTHER_TOKEN);

        $previousSettings = Hilos::$setting;
        $previousPolicy = AuthMethodTestSettings::$passkeyAllowsUnproven;
        AuthMethodTestSettings::$passkeyAllowsUnproven = true;
        Hilos::$setting = new AuthMethodTestSettings();
        try {
            [$accepted, $signal] = $this->requestPasskeyOptions(
                HilosSignalConstants::HILOS_REGISTRATION_PASSKEY_OPTIONS,
                $consent,
                self::OTHER_TAB,
            );
            $registered = $this->reply(
                HilosSignalConstants::HILOS_COMPLETE_REGISTRATION_PASSKEY,
                [
                    ...$consent,
                    ...$this->attestPasskey(new WebAuthnTestVectors(), $signal->data->data, 'addressless-passkey'),
                    ...$theme,
                ],
                acceptKey: self::OTHER_TAB,
                requestId: self::PASSKEY_CONFIRM_REQUEST_ID,
            );

            return [$accepted, $registered];
        } finally {
            Hilos::$setting = $previousSettings;
            AuthMethodTestSettings::$passkeyAllowsUnproven = $previousPolicy;
        }
    }

    /**
     * @param WireContract $contract Shared browser and server cases
     * @param string $action Action declared by the users library
     * @param array<string, mixed> $data Request fields fixed by the test scenario
     * @param class-string<ActionPayloadDTO> $payloadClass Registered action DTO
     * @param array<string, string> $replies Frames written by the dispatcher or session holder
     * @param string $requestId Correlation ID used by the browser for the action
     * @param ?array<string, mixed> $normalizedData Expected DTO fields if it normalizes the wire data
     */
    private function proveAction(
        WireContract $contract,
        string $action,
        array $data,
        string $payloadClass,
        array $replies,
        string $requestId = self::REQUEST_ID,
        ?array $normalizedData = null,
    ): void {
        $proofs = [
            'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest(
                $case,
                $this->users,
                $this->request($action, $data, requestId: $requestId),
                $payloadClass,
                $normalizedData,
            ),
        ];
        foreach ($replies as $name => $reply) {
            $proofs[$name] = static fn (WireContractCase $case) => $case->assertSent($reply);
        }
        $contract->prove($proofs);
    }

    /** Prepares an active password identity independently of the recovery request. */
    private function seedPasswordAccount(): void
    {
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        Hilos::$db->identities->createPasswordIdentityWithHash(self::USER_ID, self::EMAIL, self::preparedPasswordHash(), verified: true);
    }

    /** @param string $acceptKey Connection that proves the independently seeded code */
    private function grantRecovery(string $acceptKey = self::ACCEPT_KEY): void
    {
        $this->reply(HilosSignalConstants::HILOS_CONFIRM_PASSWORD_RESET, ['email' => self::EMAIL, 'code' => self::CODE], acceptKey: $acceptKey);
    }

    /**
     * @param string $acceptKey Connection receiving the session state and action replies
     * @param string $token Token of an independently seeded guest session
     */
    private function registerConnection(string $acceptKey, string $token): void
    {
        $session = Hilos::$db->sessions->findByToken($token);
        self::assertNotNull($session);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->recipient->getId()),
            static fn () => Hilos::$rt->connections->actions->register($acceptKey, $session->userId, $token, (int)$session->id),
        );
        $this->carryFrames();
    }

    /**
     * @param ?OAuthProviderInterface $provider Provider for this scenario, or null for the start sample's provider
     * @return OAuthService Configured providers and real signers
     */
    private function installOAuthProvider(?OAuthProviderInterface $provider = null): OAuthService
    {
        if ($provider === null) {
            $provider = $this->createStub(OAuthProviderInterface::class);
            $provider->method('getKey')->willReturn(self::OAUTH_PROVIDER);
            $provider->method('buildAuthorizeUrl')->willReturnCallback(static function (string $state): string {
                $attempt = new OAuthStateSigner(self::OAUTH_FIXTURE_SECRET)->read($state);
                self::assertSame(OAuthStateSigner::MODE_LOGIN, $attempt->mode);
                self::assertSame(self::OAUTH_PROVIDER, $attempt->provider);
                self::assertSame(self::OAUTH_OPENER_ORIGIN, $attempt->openerOrigin);
                self::assertTrue($attempt->matchesSession(self::SESSION_TOKEN));

                return self::OAUTH_AUTHORIZE_URL;
            });
        }
        $otherProvider = $this->createStub(OAuthProviderInterface::class);
        $otherProvider->method('getKey')->willReturn(self::OAUTH_OTHER_PROVIDER);

        return $this->installOAuthRegistry(new OAuthProviderRegistry([$provider, $otherProvider]));
    }

    private function installOAuthRegistry(OAuthProviderRegistry $providers): OAuthService
    {
        $service = new OAuthService(
            $providers,
            new OAuthStateSigner(self::OAUTH_FIXTURE_SECRET),
            self::CODE_TTL,
            new OAuthLinkTokenSigner(self::OAUTH_FIXTURE_SECRET),
            self::CODE_TTL,
            new OAuthAccountTokenSigner(self::OAUTH_FIXTURE_SECRET),
            self::CODE_TTL,
        );
        $this->users->providerService = $service;

        return $service;
    }

    /**
     * @param string $state Signed attempt returned by the provider
     * @param string $acceptKey Connection on which the callback page reads the target
     * @param string $callbackOrigin Origin reported by the callback page
     * @return string The only frame emitted by the read
     */
    private function oauthReturnTargetReply(string $state, string $acceptKey, string $callbackOrigin = self::PRIMARY_ORIGIN): string
    {
        $payload = new OAuthReturnTargetActionDTO($state, $callbackOrigin);
        $restored = OAuthReturnTargetActionDTO::fromJson($payload->toJson());
        self::assertEquals($payload, $restored);

        $action = HilosSignalConstants::HILOS_OAUTH_RETURN_TARGET;
        $request = WireContractServer::receiveAction(json_encode([
            'type' => 'action',
            'action' => $action,
            'data' => $restored->toArray(),
            'requestId' => self::REQUEST_ID,
        ], JSON_THROW_ON_ERROR), $acceptKey, [$action]);
        $before = TimeHelper::nowMs();
        $reply = $this->sessionReplyFrame(
            $this->users,
            WebSocketActionSignalDTO::fromJson($request->toJson()),
            null,
            function (): array {
                $frames = $this->carryFrames();
                self::assertCount(1, $frames, 'Reading the target sends only a reply');

                return [SignalDTO::fromJson($frames[0]->toJson())];
            },
        );
        $after = TimeHelper::nowMs();
        $frame = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
        if ($frame['type'] === SignalConstants::ACTION_SUCCESS) {
            $data = $frame['data']['reply'];
            $target = OAuthReturnTargetReplyDTO::fromArray($data);
            self::assertSame($data, OAuthReturnTargetReplyDTO::fromJson($target->toJson())->toArray());
            $signed = new OAuthStateSigner(self::OAUTH_FIXTURE_SECRET)->read($state);
            $expiryMs = ($signed->expires + 1) * TimeConstants::MS_PER_SECOND;
            self::assertGreaterThanOrEqual($expiryMs - $after, $target->validForMs);
            self::assertLessThanOrEqual($expiryMs - $before, $target->validForMs);
        }

        return $reply;
    }

    private function assertOAuthReturnTargetRefused(string $state, string $reason, string $callbackOrigin = self::PRIMARY_ORIGIN): void
    {
        $reply = $this->oauthReturnTargetReply($state, self::ACCEPT_KEY, $callbackOrigin);
        $frame = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(SignalConstants::ACTION_ERROR, $frame['type']);
        self::assertSame($reason, $frame['data']['reason']);
        self::assertArrayNotHasKey('errorCode', $frame['data']);
    }

    /**
     * @param list<SignalDTO> $frames Published frames of the OAuth start action
     * @return string Serialized signal as the daemon would write it
     */
    private function oauthAuthorizeFrame(array $frames): string
    {
        $matches = array_values(array_filter(
            $frames,
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_OAUTH_AUTHORIZE,
        ));
        self::assertCount(1, $matches);
        $restored = SignalDTO::fromArray($matches[0]->toArray());
        self::assertInstanceOf(WebSocketSignalData::class, $restored->data);
        self::assertInstanceOf(OAuthAuthorizeSignalData::class, $restored->data->data);

        return WireContractServer::addressed($restored, self::ACCEPT_KEY);
    }

    private static function oauthLoginState(): string
    {
        return new OAuthStateSigner(self::OAUTH_FIXTURE_SECRET)->issue(
            self::SESSION_TOKEN,
            self::CODE_TTL,
            OAuthStateSigner::MODE_LOGIN,
            self::OAUTH_PROVIDER,
            self::OAUTH_OPENER_ORIGIN,
        );
    }

    /** @param array<string, string> $data Provider return submitted by the browser */
    private function assertOAuthCallbackRefused(array $data, string $acceptKey): void
    {
        $reply = $this->sessionReplyFrame(
            $this->users,
            $this->request(HilosSignalConstants::HILOS_OAUTH_CALLBACK, $data, $acceptKey),
            null,
            function (): array {
                $frames = $this->carryFrames();
                $names = array_map(static fn (SignalDTO $frame): string => $frame->signalName->getName(), $frames);
                self::assertNotContains(HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED, $names);
                self::assertNotContains(HilosSignalConstants::HILOS_OAUTH_PENDING, $names);

                return $frames;
            },
        );
        $frame = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(SignalConstants::ACTION_ERROR, $frame['type']);
        self::assertSame(AuthMessages::OAUTH_VERIFICATION_FAILED, $frame['data']['reason']);
        self::assertArrayNotHasKey('errorCode', $frame['data']);
    }

    /**
     * @param array<string, mixed> $data Phone order supplied independently of the sample
     * @param string $reason Closing reason written by the code agent and published by the holder
     * @param int $expectedSms Number of SMS jobs the order should queue
     * @return string The actual action reply as serialized for the browser
     */
    private function phoneOrder(array $data, string $reason, int $expectedSms): string
    {
        $closingSignal = null;
        $reply = $this->sessionReplyFrame(
            $this->users,
            $this->request(HilosSignalConstants::HILOS_REQUEST_PHONE_CODE, $data),
            null,
            function () use ($reason, $expectedSms, &$closingSignal): array {
                $frames = $this->carryFrames();
                $smsJobs = array_filter(
                    $frames,
                    static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_SMS_SEND,
                );
                self::assertCount($expectedSms, $smsJobs);
                foreach ($smsJobs as $job) {
                    self::assertInstanceOf(AgentSignalData::class, $job->data);
                    $sms = $job->data->data;
                    self::assertInstanceOf(SmsSendSignalData::class, $sms);
                    self::assertSame(self::PHONE, $sms->to);
                    self::assertSame(SmsTemplateCatalogConstants::AUTH_SMS_LOGIN, $sms->templateKey);
                    // The auth code agent closes guest orders itself. The SMS pool does not report their progress.
                    self::assertNull($sms->progressTicket);
                }

                foreach ($frames as $signal) {
                    if ($signal->signalName->getName() !== HilosSignalConstants::HILOS_CODE_SEND_PROGRESS) {
                        continue;
                    }
                    self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                    self::assertSame(ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN), $signal->data->targetSessionTokenHash);
                    $progress = $signal->data->data;
                    self::assertInstanceOf(CodeSendProgressSignalData::class, $progress);
                    if ($progress->reason === $reason) {
                        self::assertNull($closingSignal);
                        $closingSignal = $signal;
                    }
                }

                return $frames;
            },
        );
        self::assertNotNull($closingSignal);
        $closing = json_decode(WireContractServer::frame($closingSignal), true, flags: JSON_THROW_ON_ERROR)[SignalPayloadConstants::FIELD_DATA];
        self::assertSame($reason, $closing['reason']);
        self::assertSame(SmsCodeChannel::NAME, $closing['channel']);
        self::assertSame(json_decode($reply, true, flags: JSON_THROW_ON_ERROR)['data']['reply']['ticket'], $closing['ticket']);
        if ($reason === HilosCodeSendAttempt::REASON_CAP_REACHED) {
            self::assertSame(HilosCodeSendAttempt::STATE_FAILED, $closing['state']);
            self::assertSame('Too many codes have been sent to this number. Please try again later.', $closing['message']);
            self::assertNull($closing['resendAt']);
            self::assertNull($closing['expiresAt']);
        } else {
            self::assertSame(HilosCodeSendAttempt::STATE_SENT, $closing['state']);
            self::assertNull($closing['message']);
            self::assertIsInt($closing['resendAt']);
            self::assertIsInt($closing['expiresAt']);
        }

        return $reply;
    }

    /**
     * @param WireContract $contract Shared cases for one half of the letter
     * @param string $action Action declared by the users library
     * @param array<string, mixed> $data Input supplied by the independent sender
     * @param class-string<ActionPayloadDTO> $payloadClass Registered action DTO
     * @param string $type Verification type for the half being proved
     * @param string $secret Code or token the test account's letter carries
     */
    private function proveMagicLinkEnding(
        WireContract $contract,
        string $action,
        array $data,
        string $payloadClass,
        string $type,
        string $secret,
    ): void {
        AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
        $invalid = $this->reply($action, $data);
        $this->seedChallenge($type, secret: $secret);
        $consent = $this->reply($action, $data);
        new RegistrationReservationService()->hold(IdentityType::MAGIC_LINK, self::SESSION_TOKEN, self::EMAIL, self::ACCEPTED_REVISIONS);
        $this->seedChallenge($type, secret: $secret);
        $registered = $this->reply($action, $data);
        $user = Hilos::$db->identities->findByIdentity(IdentityType::MAGIC_LINK, self::EMAIL)?->userId;
        self::assertNotNull($user);
        self::assertSame($user, Hilos::$rt->sessionConnectionsSource()?->get(self::ACCEPT_KEY)?->userId);

        $signIn = $this->signInWithCode($user, $action, $data, $type, self::EMAIL, $secret);

        $this->proveAction($contract, $action, $data, $payloadClass, [
            'invalid' => $invalid,
            'consent-required' => $consent,
            'registered' => $registered,
            ...$signIn,
        ]);
    }

    /**
     * @param int $userId Existing account behind the identifier
     * @param string $action Action that submits the proof
     * @param array<string, mixed> $data Request the browser sends
     * @param string $type Verification type consumed by the submit
     * @param string $identifier Address or number assigned to the challenge
     * @param string $secret Code or link token assigned to the challenge
     * @return array<string, string> Replies for the same proof at the sign-in gate
     */
    private function signInWithCode(int $userId, string $action, array $data, string $type, string $identifier, string $secret): array
    {
        self::seedSession(self::OTHER_TOKEN, null, self::CREATED_AT, null);
        $this->registerConnection(self::OTHER_TAB, self::OTHER_TOKEN);

        $this->seedChallenge($type, $identifier, $secret);
        Hilos::$db->users[$userId]->actions->setBlock(true);
        $blocked = $this->reply($action, $data, acceptKey: self::OTHER_TAB);
        Hilos::$db->users[$userId]->actions->setBlock(false);

        $this->seedChallenge($type, $identifier, $secret);
        $this->enrollSecondFactor($userId);
        $secondFactor = $this->reply($action, $data, acceptKey: self::OTHER_TAB);
        Hilos::$db->secondFactors->actions->deleteForUser($userId);

        $this->seedChallenge($type, $identifier, $secret);
        $signedIn = $this->reply($action, $data, acceptKey: self::OTHER_TAB);
        self::assertSame($userId, Hilos::$rt->sessionConnectionsSource()?->get(self::OTHER_TAB)?->userId);

        return ['account-blocked' => $blocked, 'second-factor' => $secondFactor, 'signed-in' => $signedIn];
    }

    /** @param int $userId Account whose next sign-in must wait for its enrolled factor */
    private function enrollSecondFactor(int $userId): void
    {
        $factor = Hilos::$db->secondFactors->actions->startEnrolment($userId, 'Fixture app', 'JBSWY3DPEHPK3PXP');
        $factor->actions->confirm('Fixture app');
    }

    /** @param ?array<string, string> $accepted Revisions already accepted for this hold */
    private function holdRegistration(bool $proven = false, ?array $accepted = null): void
    {
        $reservations = new RegistrationReservationService();
        $reservations->release(self::SESSION_TOKEN);
        $reservations->hold(IdentityType::PASSWORD, self::SESSION_TOKEN, self::EMAIL, $accepted);
        if ($proven) {
            self::assertTrue($reservations->markProven(self::SESSION_TOKEN, self::EMAIL));
        }
    }

    /** Proves the submit's address became taken while its original hold was valid. */
    private function holdTakenRegistration(): void
    {
        AuthActionWirePublishedProject::initBrowser(Hilos::$browser);
        $reservations = new RegistrationReservationService();
        $reservations->release(self::SESSION_TOKEN);
        $reservations->hold(IdentityType::PASSWORD, self::SESSION_TOKEN, 'taken@example.test', self::ACCEPTED_REVISIONS);
        self::assertTrue($reservations->markProven(self::SESSION_TOKEN, 'taken@example.test'));
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, 'taken@example.test');
    }

    /** Gives the registration submit a known code independently of the browser frame. */
    private function seedRegistrationChallenge(): void
    {
        $this->seedChallenge(VerificationType::REGISTER_CONFIRM);
    }

    /**
     * Writes one already-issued challenge, reusing one hash per distinct secret.
     *
     * Open columns go through the object, which is how a challenge is inserted. The
     * hash column stays outside that mapping, so one parameterized update stores the
     * prepared hash after the row has its id. Each call keeps its own issue moment.
     *
     * @param string $type Verification type consumed by the action
     * @param string $identifier Address or number assigned to the challenge
     * @param string $secret Code or link token assigned to the challenge
     * @param ?string $channel Send channel for challenges whose cooldown is channel-specific
     */
    private function seedChallenge(string $type, string $identifier = self::EMAIL, string $secret = self::CODE, ?string $channel = null): void
    {
        $collection = Hilos::$db->getObjectCollection(HilosDbContext::verifications);
        self::assertInstanceOf(UserVerifications::class, $collection);

        $issuedAt = TimeHelper::nowMs();
        $verification = UserVerification::create();
        $verification->userId = null;
        $verification->type = $type;
        $verification->identifier = $identifier;
        $verification->channel = $channel;
        $verification->createdAt = $issuedAt;
        $verification->expiresAt = $issuedAt + self::CODE_TTL * TimeConstants::MS_PER_SECOND;
        $verification->sync();

        $id = $verification->id;
        self::assertIsInt($id);
        $params = SqlParamCollection::empty();
        $params->add(SqlParam::string(self::preparedSecretHash($secret)));
        $params->add(SqlParam::int($id));
        Database::sql(
            'UPDATE `' . EntityUserVerification::_table . '` SET `' . EntityUserVerification::code_hash
                . '` = ? WHERE `' . EntityUserVerification::id . '` = ?',
            $params,
        );
        $collection[$id] = $verification;
    }

    /**
     * Seeds issues inside the send window, with the newest one past its resend cooldown.
     *
     * @param string $type Verification type used by the sender
     * @param string $identifier Address or number whose window is full
     */
    private function seedSendCap(string $type = VerificationType::REGISTER_CONFIRM, string $identifier = self::EMAIL): void
    {
        $cooldown = Hilos::$env[EnvConstants::HILOS_VERIFICATION_RESEND_COOLDOWN_SEC]->int();
        $capKey = $type === VerificationType::SMS_LOGIN
            ? EnvConstants::HILOS_VERIFICATION_SEND_CAP_SMS
            : EnvConstants::HILOS_VERIFICATION_SEND_CAP;
        $cap = Hilos::$env[$capKey]->int();
        for ($count = 1; $count < $cap; $count++) {
            $this->seedChallenge($type, $identifier, channel: $type === VerificationType::SMS_LOGIN ? SmsCodeChannel::NAME : null);
        }
        $collection = Hilos::$db->getObjectCollection(HilosDbContext::verifications);
        self::assertInstanceOf(UserVerifications::class, $collection);
        $expectedIssues = $type === VerificationType::MAGIC_LINK ? $cap + 1 : $cap;
        self::assertSame($expectedIssues, $collection->backdateIdentifier($identifier, self::secondsAgo($cooldown + 1)));
    }

    /**
     * @param list<SignalDTO> $frames Frames written by the owners while the action ran
     * @param int $expectedLetters Number of verification letters the operation queued
     * @param string $template Template used for the verification letter
     * @param string $recipient Address given in the request
     */
    private function assertVerificationMail(array $frames, int $expectedLetters, string $template, string $recipient): void
    {
        $mail = array_values(array_filter(
            $frames,
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_MAIL_SEND,
        ));
        self::assertCount($expectedLetters, $mail);
        foreach ($mail as $queued) {
            self::assertInstanceOf(AgentSignalData::class, $queued->data);
            self::assertInstanceOf(MailSendSignalData::class, $queued->data->data);
            self::assertSame($recipient, $queued->data->data->to);
            self::assertSame($template, $queued->data->data->templateKey);
        }
    }

    /** @param string $identityType Kind of identity created by the landing */
    private function assertRegisteredSession(string $identityType): void
    {
        $identity = Hilos::$db->identities->findByIdentity($identityType, self::EMAIL);
        self::assertNotNull($identity);
        self::assertSame($identity->userId, Hilos::$rt->sessionConnectionsSource()?->get(self::ACCEPT_KEY)?->userId);
    }

    /**
     * @param string $action Action being exercised
     * @param array<string, mixed> $data Request independently prepared for the server sender
     * @param ?int $expectedLetters Verification mail jobs expected at the transport queue
     * @param string $template Template used for the verification letter
     * @param string $acceptKey Connection submitting the request
     * @param string $requestId Correlation ID used by the browser for the action
     * @return string The correlated reply written by the dispatcher or session-state recipient
     */
    private function reply(
        string $action,
        array $data,
        ?int $expectedLetters = null,
        string $template = MailTemplateCatalogConstants::AUTH_REGISTER_CONFIRM,
        string $acceptKey = self::ACCEPT_KEY,
        string $requestId = self::REQUEST_ID,
    ): string {
        $this->carryFrames();
        $previousMail = Hilos::$mail;
        if ($expectedLetters !== null) {
            Hilos::$mail = new HilosMailer();
        }
        try {
            return $this->sessionReplyFrame(
                $this->users,
                $this->request($action, $data, $acceptKey, $requestId),
                null,
                function () use ($data, $expectedLetters, $template): array {
                    $frames = $this->carryFrames();
                    if ($expectedLetters !== null) {
                        $this->assertVerificationMail($frames, $expectedLetters, $template, $data['email']);
                    }

                    return $frames;
                },
            );
        } finally {
            Hilos::$mail = $previousMail;
        }
    }

    /**
     * Dispatches a real cancel and returns every frame the owners wrote, repeats included.
     *
     * The shared reply helper demands one personal answer, so a cancel nobody is waiting on
     * uses only the dispatch itself.
     *
     * @param ?string $requestId Request the cancel carries, or null when nobody is waiting
     * @return list<SignalDTO> Frames written after the cancel, in delivery order
     */
    private function dispatchRegistrationCancel(?string $requestId): array
    {
        $previousBrowser = Hilos::$browser;
        Hilos::$browser = new class extends BrowserContext {
            protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
            {
                return ConnectionIdentity::resolved(Hilos::$rt->sessionConnectionsSource()?->get($acceptKey)?->userId);
            }
        };
        try {
            $router = new PageSignalRouter(new HilosPageFactory($this->users, Hilos::appClass()), new ActionRouteConfig());
            $request = new WebSocketActionSignalDTO(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_CANCEL_REGISTRATION,
                [],
                $requestId,
            );
            ExecutionContext::run(
                new ExecutionFrame(agentId: null, acceptKey: $request->acceptKey),
                static fn () => $router->dispatchAction($request, SignalSource::WEBSOCKET),
            );

            return $this->carryFrames();
        } finally {
            Hilos::$browser = $previousBrowser;
        }
    }

    /**
     * Counts handshake frames by tab, repeats included, and reads the cleared step only on a frame that arrived.
     *
     * @param list<SignalDTO> $frames Frames written by the cancel
     * @param ?string $requestId Request the cancel carried, or null when no personal reply is owed
     */
    private function assertClearedStepDelivery(array $frames, ?string $requestId): void
    {
        $handshakes = [];
        $personalReplies = [];
        foreach ($frames as $signal) {
            $name = $signal->signalName->getName();
            if ($name === OnlineTestingSignalConstants::HANDSHAKE_RESPONSE) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                $acceptKey = $signal->data->targetAcceptKey;
                self::assertNotNull($acceptKey);
                $handshakes[$acceptKey][] = $signal;
            } elseif ($name === SignalConstants::ACTION_SUCCESS || $name === SignalConstants::ACTION_ERROR) {
                $personalReplies[] = $signal;
            }
        }

        $counts = [];
        foreach ($handshakes as $acceptKey => $delivered) {
            $counts[$acceptKey] = count($delivered);
        }
        ksort($counts);
        self::assertSame([self::ACCEPT_KEY => 1, self::OTHER_TAB => 1], $counts);
        foreach ($handshakes as $delivered) {
            foreach ($delivered as $signal) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertInstanceOf(HandshakeResponseSignalData::class, $signal->data->data);
                $wire = $signal->data->data->toArray();
                self::assertArrayHasKey(HandshakeResponseSignalData::data, $wire);
                $section = $wire[HandshakeResponseSignalData::data];
                self::assertIsArray($section);
                self::assertArrayHasKey(HandshakeResponseSignalData::pendingAuthStep, $section);
                self::assertNull($section[HandshakeResponseSignalData::pendingAuthStep]);
            }
        }

        if ($requestId === null) {
            self::assertCount(0, $personalReplies);

            return;
        }

        self::assertCount(1, $personalReplies);
        $reply = $personalReplies[0];
        self::assertSame(SignalConstants::ACTION_SUCCESS, $reply->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $reply->data);
        self::assertSame(self::ACCEPT_KEY, $reply->data->targetAcceptKey);
        self::assertInstanceOf(PageActionSuccessSignalData::class, $reply->data->data);
        self::assertSame($requestId, $reply->data->data->requestId);
    }

    /**
     * Checks the recipient's login acknowledgment against the identity it sent to that tab.
     *
     * @return list<SignalDTO> Actual login signals in delivery order
     */
    private function carrySignedInFrames(): array
    {
        $frames = $this->carryFrames();
        $identityPosition = null;
        $replyPosition = null;
        foreach ($frames as $position => $signal) {
            $name = $signal->signalName->getName();
            if ($name === OnlineTestingSignalConstants::HANDSHAKE_RESPONSE) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                if ($signal->data->targetAcceptKey === self::ACCEPT_KEY) {
                    self::assertInstanceOf(HandshakeResponseSignalData::class, $signal->data->data);
                    self::assertSame(self::USER_ID, $signal->data->data->selfId);
                    $identityPosition = $position;
                }
            } elseif ($name === SignalConstants::ACTION_SUCCESS) {
                self::assertEquals($this->recipient->getAgentSignalSource(), $signal->signalSource);
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
                $replyPosition = $position;
            }
        }
        self::assertNotNull($identityPosition);
        self::assertNotNull($replyPosition);
        self::assertLessThan($replyPosition, $identityPosition, 'The signed-in identity must precede the action acknowledgment.');

        return $frames;
    }

    /**
     * @param string $action Action declared by the users library
     * @param array<string, mixed> $data Request fields fixed by the test scenario
     * @param string $acceptKey Connection submitting the request
     * @param string $requestId Correlation ID used by the browser for the action
     * @return WebSocketActionSignalDTO Request as delivered to the owner
     */
    private function request(
        string $action,
        array $data,
        string $acceptKey = self::ACCEPT_KEY,
        string $requestId = self::REQUEST_ID,
    ): WebSocketActionSignalDTO {
        return new WebSocketActionSignalDTO($acceptKey, $action, $data, $requestId);
    }

    /** @return list<SignalDTO> Actual signals in delivery order, including the browser answer */
    private function carryFrames(): array
    {
        $frames = [];
        while (($queued = self::nextSessionSignal($this->recipient)) !== null) {
            $frames[] = $queued;
            $name = $queued->signalName->getName();
            if (in_array($name, [
                HilosSignalConstants::HILOS_AUTH_SESSION_GRANT,
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_WAIT_MOVED,
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_PROVEN,
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_LANDED,
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_CANCELED,
                HilosSignalConstants::HILOS_CODE_SEND_STEP,
                HilosSignalConstants::HILOS_AUTH_RECOVERY_WAIT_MOVED,
                HilosSignalConstants::HILOS_AUTH_RECOVERY_GRANTED,
                HilosSignalConstants::HILOS_AUTH_PASSWORD_CHANGED,
                HilosSignalConstants::HILOS_AUTH_REGISTRATION_WAIT_HELD,
            ], true)) {
                $this->deliver($queued, $this->sessions, null);
            } elseif (in_array($name, [HilosSignalConstants::HILOS_AUTH_CODE_SEND, HilosSignalConstants::HILOS_AUTH_CODE_MINTED], true)) {
                $this->deliver($queued, $this->codes, null);
                $this->codes->onTick();
            } elseif (in_array($name, [
                HilosSignalConstants::HILOS_AUTH_CODE_MINT,
                HilosSignalConstants::HILOS_USER_PASSWORD_RESET_DONE,
                HilosSignalConstants::HILOS_USER_IDENTITY_ADD_DONE,
                HilosSignalConstants::HILOS_USER_PASSKEY_USE_DONE,
            ], true)) {
                $this->deliver($queued, $this->users, null);
            } elseif (in_array($name, [
                HilosSignalConstants::HILOS_USER_PASSWORD_RESET,
                HilosSignalConstants::HILOS_USER_IDENTITY_ADD,
                HilosSignalConstants::HILOS_USER_PASSKEY_USE,
            ], true)) {
                $person = $this->personAgent(self::USER_ID);
                $this->deliver($queued, $person, $person->getId());
            } elseif ($name === HilosSignalConstants::HILOS_SESSION_STATE) {
                $this->deliver($queued, $this->recipient, $this->recipient->getId());
            }
        }

        return $frames;
    }

    /**
     * @param SignalDTO $queued Agent signal written by the preceding owner
     * @param AbstractAgent $recipient Owner reached by the computed topology
     * @param ?string $agentId Runtime writer, or null under the fixture's DB claims
     */
    private function deliver(SignalDTO $queued, AbstractAgent $recipient, ?string $agentId): void
    {
        $signal = SignalDTO::fromArray($queued->toArray());
        $destinations = Hilos::$sr->getDestinations($signal);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame($recipient->getType(), $destinations[0]->agentType);
        self::assertSame($recipient->getIndex(), $destinations[0]->agentIndex);
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        ExecutionContext::run(
            new ExecutionFrame(agentId: $agentId),
            static fn () => $recipient->onSignalAgent(
                $signal->data,
                SignalSource::describe($signal->signalSource),
                $signal->signalName->getName(),
            ),
        );
    }
}

/** Routes the action and each handoff through its owner's production declarations. */
final class AuthActionWireRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture project with password sign-in */
    protected function hilosClass(): string
    {
        return AuthActionWireProject::class;
    }
}

abstract class AuthActionWireProject extends Hilos
{
    public const array AGENTS = [
        AuthCodeAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => AuthCodeAgent::class],
        AuthActionWireUsers::AGENT_TYPE => [AgentRegistryKey::WORKER => AuthActionWireUsers::class],
        SessionsLibraryAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => SessionsLibraryAgent::class],
        OnlineTestingAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => OnlineTestingAgent::class],
        IntegrationUserAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => IntegrationUserAgent::class, AgentRegistryKey::INDEXED => true],
    ];

    protected const string AUTH_METHOD_DIRECTORY = OnlineTestingAuthMethodDirectory::class;
    protected const string CODE_CHANNEL_REGISTRY = AuthActionWireCodeChannels::class;
    protected const array FEATURES = [HilosFeature::AUTH, HilosFeature::HILOS_USERS];
}

/** Keeps the real users library and supplies the fixture's external OAuth provider. */
final class AuthActionWireUsers extends AbstractUsersLibraryAgent
{
    public ?OAuthService $providerService = null;

    protected function buildOAuthService(): ?OAuthService
    {
        return $this->providerService;
    }
}

/** Exposes the OAuth methods to the installation's sign-in switches. */
abstract class AuthActionWireOAuthTargetProject extends AuthActionWireProject
{
    protected const string AUTH_METHOD_DIRECTORY = AuthMethodTestDirectory::class;
}

/** Registers through the same users library with published terms of service. */
abstract class AuthActionWirePublishedProject extends AuthActionWireProject
{
    protected const string AUTH_METHOD_DIRECTORY = AuthActionWireRegistrationMethods::class;
    protected const ?string LEGAL_CATALOG = AuthActionWireLegalCatalog::class;
    protected const string OAUTH_PROVIDER_DIRECTORY = AuthActionWireOAuthProviders::class;
}

/** Names the provider whose pending sign-in the test browser can resume. */
final class AuthActionWireOAuthProviders extends OAuthProviderDirectory
{
    /** @return array<string, OAuthProviderDescriptor> Provider declared by the test project */
    protected static function providers(): array
    {
        return array_replace(parent::providers(), [
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GITHUB, 'GitHub'),
        ]);
    }
}

/** Installs the standard SMS channel for the phone-code order. */
final class AuthActionWireCodeChannels extends CodeChannelRegistry
{
    /** @return array<string, SmsCodeChannel> The installed code channel */
    protected static function channels(): array
    {
        return [SmsCodeChannel::NAME => new SmsCodeChannel()];
    }
}

/** Offers a sign-in method for each way of finishing registration. */
final class AuthActionWireRegistrationMethods extends AuthMethodDirectory
{
    /** @return list<string> Methods available to a registered person */
    protected static function methods(): array
    {
        return [AuthMethodKey::PASSWORD, AuthMethodKey::MAGIC_LINK];
    }
}

/** Terms shown to the guest before they send the first code. */
final class AuthActionWireLegalCatalog implements LegalCatalogProviderInterface
{
    public const string EARLIER_TERMS = 'earlier-terms';

    /** @return array<string, list<LegalRevision>> The terms the fixture project publishes */
    public static function revisions(): array
    {
        return [
            LegalDocument::TERMS->value => [
                new LegalRevision(LegalDocument::TERMS, self::EARLIER_TERMS, '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
                new LegalRevision(LegalDocument::TERMS, 'current-terms', '2026-02-01', 1, LegalSignificance::SUBSTANTIAL, '2026-02-01', []),
            ],
        ];
    }
}
