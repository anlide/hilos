<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\LinkOAuthStartActionDTO;
use Hilos\Auth\Library\DTO\OAuthCallbackActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterOptionsActionDTO;
use Hilos\Auth\OAuth\DTO\OAuthAuthorizeSignalData;
use Hilos\Auth\OAuth\DTO\OAuthPendingLoginSignalData;
use Hilos\Auth\OAuth\GenericOAuthProvider;
use Hilos\Auth\OAuth\OAuthAccountTokenSigner;
use Hilos\Auth\OAuth\OAuthLinkTokenSigner;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Auth\OAuth\OAuthProviderRegistry;
use Hilos\Auth\OAuth\OAuthService;
use Hilos\Auth\OAuth\OAuthStateSigner;
use Hilos\Auth\StepUp\StepUpMessages;
use Hilos\Auth\StepUp\StepUpOperationKey;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Database\DatabaseException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\AbstractHilosProfileSignInPage;
use Hilos\Runtime\State\Item\HilosConnection;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\TestWith;
use Random\RandomException;

/**
 * The add-a-way-in confirmation on the device key and the provider link, against the real tables (HIL-1138).
 *
 * The password and phone adds are pinned beside their own cases. These are the two ways in whose
 * steps leave the process - a device prompt, a trip to the provider - and what is pinned is that
 * the refusal comes BEFORE the frame that would open them, that the second step asks again, and
 * that a return in login mode, which has no account to add to, asks nothing.
 */
final class StepUpAddSignInIntegrationTest extends ProfileIntegrationTestCase
{
    /** The confirmed address that is the proof the gate asks for; without one the adds pass. */
    private const string EMAIL = 'add-sign-in@example.test';

    /** Challenge secret the device-key options are signed with here; the stand's env leaves it empty. */
    private const string CHALLENGE_SECRET = 'add-sign-in-test-challenge-secret';

    /** Secret the provider state is signed with, on the start and on the return alike. */
    private const string OAUTH_SECRET = 'add-sign-in-test-oauth-secret';

    /** Lifetime of a provider state or link token; longer than any case. */
    private const int STATE_TTL_SECONDS = 600;

    private const string PRIMARY_ORIGIN = 'https://app.example';
    private const string OPENER_ORIGIN = 'http://localhost:3000';
    private const string TRIP_ID = 'trip-1138';
    private const string WIRE_TRIP_ID = '1';
    private const string WIRE_REQUEST_ID = '1';
    private const string TRIP_KEY = '2a5c4e6d9f3b1a7c8e0d2f4b6a8c9d1e';
    private const string ROTATED_TOKEN = 'aa000000000000000000000000001138';

    private OAuthService $oauth;
    private string|false $previousOrigins;

    /**
     * @throws DatabaseException When a stub statement or seed fails
     * @throws HilosException When the runtime context or the provider wiring cannot be built
     */
    protected function setUp(): void
    {
        parent::setUp();
        putenv(EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET->name . '=' . self::CHALLENGE_SECRET);
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=' . self::PRIMARY_ORIGIN . ',' . self::OPENER_ORIGIN);
        $this->oauth = new OAuthService(
            new OAuthProviderRegistry([new GenericOAuthProvider(
                OAuthProviderPreset::GITHUB->config('client-1138', 'secret-1138', self::PRIMARY_ORIGIN . '/auth/callback'),
            )]),
            new OAuthStateSigner(self::OAUTH_SECRET),
            self::STATE_TTL_SECONDS,
            new OAuthLinkTokenSigner(self::OAUTH_SECRET),
            self::STATE_TTL_SECONDS,
            new OAuthAccountTokenSigner(self::OAUTH_SECRET),
            1800,
        );
        $this->library->oauthService = $this->oauth;
        self::seedIdentity(self::USER_ID, IdentityType::MAGIC_LINK, self::EMAIL);
        $session = Hilos::$db->sessions->findByToken(self::SESSION_TOKEN);
        self::assertNotNull($session);
        Hilos::$rt->sessionConnectionsSource()->get(self::ACCEPT_KEY)->applyDiff([
            HilosSessionConnection::sessionId => (int)$session->id,
        ]);
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        putenv(EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET->name);
        $name = EnvConstants::HILOS_ORIGINS->name;
        putenv($this->previousOrigins === false ? $name : $name . '=' . $this->previousOrigins);

        parent::tearDown();
    }

    /**
     * The device-key options are refused before the frame that opens the device prompt; confirmed, they go out.
     *
     * @throws HilosException When a command fails for another reason
     */
    public function testDeviceKeyOptionsWaitForTheConfirmation(): void
    {
        $this->assertRefused(
            StepUpMessages::EXPIRED,
            HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS,
            new PasskeyRegisterOptionsActionDTO(),
        );
        self::assertNotContains(HilosSignalConstants::HILOS_PASSKEY_OPTIONS, $this->queuedNames());

        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        $this->submit(HilosSignalConstants::HILOS_PASSKEY_REGISTER_OPTIONS, new PasskeyRegisterOptionsActionDTO());
        self::assertContains(HilosSignalConstants::HILOS_PASSKEY_OPTIONS, $this->queuedNames());
    }

    /**
     * The device-key confirm asks the confirmation again, before the ceremony is read.
     *
     * @throws HilosException When a command fails for another reason
     */
    public function testDeviceKeyConfirmAsksTheConfirmationBeforeTheCeremony(): void
    {
        $dto = new PasskeyRegisterConfirmActionDTO('not-a-challenge', '', '', [], null);

        $this->assertRefused(StepUpMessages::EXPIRED, HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM, $dto);

        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        $this->assertRefused(AuthMessages::INVALID_PASSKEY, HilosSignalConstants::HILOS_PASSKEY_REGISTER_CONFIRM, $dto);
        self::assertSame([[IdentityType::MAGIC_LINK, self::EMAIL, true]], self::rowsOf(self::USER_ID));
    }

    /**
     * Starting a link is refused before the authorize URL is minted; confirmed, the URL goes out to the tab.
     *
     * @throws HilosException When the page fails for another reason
     */
    public function testStartingALinkWaitsForTheConfirmation(): void
    {
        $page = new StepUpAddSignInTestPage(new StepUpAddSignInTestAgent($this->oauth));
        $dto = new LinkOAuthStartActionDTO(OAuthProviderPreset::GITHUB->value, self::TRIP_ID, self::OPENER_ORIGIN);

        try {
            $page->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LINK_OAUTH_START, $dto);
            self::fail('A link start must be refused without a confirmation');
        } catch (ValidationException $exception) {
            self::assertSame(StepUpMessages::EXPIRED, $exception->getMessage());
        }
        self::assertNotContains(HilosSignalConstants::HILOS_OAUTH_AUTHORIZE, $this->queuedNames());

        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        self::assertNull($page->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LINK_OAUTH_START, $dto));
        self::assertContains(HilosSignalConstants::HILOS_OAUTH_AUTHORIZE, $this->queuedNames());
    }

    /** A profile opened on an address since removed from the installation needs a fresh start. */
    public function testStartingALinkRequiresACurrentInstallationOrigin(): void
    {
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=' . self::PRIMARY_ORIGIN);
        $page = new StepUpAddSignInTestPage(new StepUpAddSignInTestAgent($this->oauth));
        $dto = new LinkOAuthStartActionDTO(OAuthProviderPreset::GITHUB->value, self::TRIP_ID, self::OPENER_ORIGIN);
        try {
            $page->onAction(self::ACCEPT_KEY, HilosSignalConstants::HILOS_LINK_OAUTH_START, $dto);
            self::fail('A removed origin cannot start a link');
        } catch (ValidationException $exception) {
            self::assertSame(AuthMessages::OAUTH_VERIFICATION_FAILED, $exception->getMessage());
        }
        self::assertNotContains(HilosSignalConstants::HILOS_OAUTH_AUTHORIZE, $this->queuedNames());
    }

    /**
     * A tab whose session lost its person cannot start a link: the page refuses as the library does.
     *
     * @throws HilosException When the page fails for another reason
     */
    public function testASignedOutTabCannotStartALink(): void
    {
        $this->expectException(ItemNotFoundForUpdateException::class);
        $this->expectExceptionMessage('User session not found');

        new StepUpAddSignInTestPage(new StepUpAddSignInTestAgent($this->oauth))->onAction(
            self::ANONYMOUS_ACCEPT_KEY,
            HilosSignalConstants::HILOS_LINK_OAUTH_START,
            new LinkOAuthStartActionDTO(OAuthProviderPreset::GITHUB->value, self::TRIP_ID, self::OPENER_ORIGIN),
        );
    }

    /**
     * A link-mode return asks the confirmation again, and hands nothing to the exchange without it.
     *
     * @throws RandomException When the state nonce cannot be drawn
     * @throws HilosException When a command fails for another reason
     */
    public function testALinkModeReturnAsksTheConfirmationAgain(): void
    {
        $dto = $this->confirmedLinkReturn();
        Hilos::$db->stepUps->actions->confirm(
            ProtectedModeRuntime::hashSessionToken(self::SESSION_TOKEN),
            self::USER_ID,
            StepUpOperationKey::ADD_SIGN_IN_METHOD,
            TimeHelper::nowMs(),
        );
        $this->assertLinkRefused($dto, StepUpMessages::EXPIRED);

        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        $this->submit(HilosSignalConstants::HILOS_OAUTH_CALLBACK, $dto);
        $exchange = array_values(array_filter(
            $this->drainSignals(),
            static fn (SignalDTO $signal): bool => in_array($signal->signalName->getName(), [
                HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED,
                HilosSignalConstants::HILOS_OAUTH_PENDING,
            ], true),
        ));
        self::assertCount(2, $exchange);
        self::assertSame(HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED, $exchange[0]->signalName->getName());
        self::assertSame(HilosSignalConstants::HILOS_OAUTH_PENDING, $exchange[1]->signalName->getName());
        $pending = $exchange[1]->data->data;
        self::assertInstanceOf(OAuthPendingLoginSignalData::class, $pending);
        self::assertSame(OAuthStateSigner::MODE_LINK, $pending->mode);
        self::assertSame(self::USER_ID, $pending->linkUserId);
    }

    /** A fresh confirmation for the next person cannot continue the previous person's link. */
    public function testLinkReturnAfterTheSessionChangesHands(): void
    {
        $dto = $this->confirmedLinkReturn();
        Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)->actions->bindUser(self::OTHER_USER_ID);
        $connection = Hilos::$rt->sessionConnectionsSource()->get(self::ACCEPT_KEY);
        $connection->applyDiff([HilosConnection::userId => self::OTHER_USER_ID]);
        self::assertSame(self::SESSION_TOKEN, $connection->sessionToken);
        self::assertSame(self::OTHER_USER_ID, $connection->userId);
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD, self::SESSION_TOKEN, self::OTHER_USER_ID);

        $this->assertLinkRefused($dto, AuthMessages::OAUTH_VERIFICATION_FAILED);
        self::assertSame([], self::rowsOf(self::OTHER_USER_ID));
    }

    /** The person's second browser has its own confirmation and its own session. */
    public function testLinkReturnRequiresTheStartingSession(): void
    {
        $dto = $this->confirmedLinkReturn();
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD, self::OTHER_SESSION_TOKEN);

        $this->assertLinkRefused($dto, AuthMessages::OAUTH_VERIFICATION_FAILED, self::OTHER_ACCEPT_KEY);
    }

    /** A return after sign-out cannot start an exchange. */
    public function testLinkReturnRequiresASignedInPerson(): void
    {
        $dto = $this->confirmedLinkReturn();
        Hilos::$db->sessions->findByToken(self::SESSION_TOKEN)->actions->unbindUser();
        Hilos::$rt->sessionConnectionsSource()->get(self::ACCEPT_KEY)->applyDiff([HilosConnection::userId => null]);

        $this->assertLinkRefused($dto, AuthMessages::OAUTH_VERIFICATION_FAILED);
    }

    /** A provider return is refused even while the worker still sees the previous connection state. */
    #[TestWith(['signed out'])]
    #[TestWith(['rebound'])]
    #[TestWith(['rotated'])]
    #[TestWith(['expired'])]
    #[TestWith(['removed'])]
    public function testLinkReturnUsesTheCurrentStoredSession(string $change): void
    {
        $dto = $this->confirmedLinkReturn();
        $session = Hilos::$db->sessions->findByToken(self::SESSION_TOKEN);
        self::assertNotNull($session);
        match ($change) {
            'signed out' => $session->actions->rotateTokenAndUnbindUser(self::ROTATED_TOKEN),
            'rebound' => $session->actions->bindUser(self::OTHER_USER_ID),
            'rotated' => $session->actions->rotateTokenAndBindUser(self::ROTATED_TOKEN, self::USER_ID),
            'expired' => $session->actions->expire(),
            'removed' => $session->actions->delete(),
        };
        $connection = Hilos::$rt->sessionConnectionsSource()->get(self::ACCEPT_KEY);
        self::assertSame(self::SESSION_TOKEN, $connection->sessionToken);
        self::assertSame(self::USER_ID, $connection->userId);

        $this->assertLinkRefused($dto, AuthMessages::OAUTH_VERIFICATION_FAILED);
    }

    /**
     * A login-mode return has no account to add to and asks no confirmation.
     *
     * @throws RandomException When the state nonce cannot be drawn
     * @throws HilosException When the command fails
     */
    public function testALoginModeReturnAsksNoConfirmation(): void
    {
        $provider = OAuthProviderPreset::GITHUB->value;
        $state = new OAuthStateSigner(self::OAUTH_SECRET)->issue(
            self::SESSION_TOKEN,
            self::STATE_TTL_SECONDS,
            OAuthStateSigner::MODE_LOGIN,
            $provider,
            self::PRIMARY_ORIGIN,
        );
        $this->submit(HilosSignalConstants::HILOS_OAUTH_CALLBACK, new OAuthCallbackActionDTO($provider, 'provider-code', $state, self::TRIP_KEY));

        self::assertContains(HilosSignalConstants::HILOS_OAUTH_PENDING, $this->queuedNames());
    }

    /** Checks the tracked answer to starting a provider link on the registered profile page. */
    public function testLinkOAuthStartWireContract(): void
    {
        $factory = new HilosPageFactory(new StepUpAddSignInTestAgent($this->oauth), StepUpAddSignInWireProject::class);
        $router = new PageSignalRouter($factory, new ActionRouteConfig(StepUpAddSignInWireProject::getPageActionRoutes()));
        $action = HilosSignalConstants::HILOS_LINK_OAUTH_START;
        $dto = new LinkOAuthStartActionDTO(OAuthProviderPreset::GITHUB->value, self::WIRE_TRIP_ID, self::OPENER_ORIGIN);
        $request = new WebSocketActionSignalDTO(self::ACCEPT_KEY, $action, $dto->toArray(), self::WIRE_REQUEST_ID);
        $previousBrowser = Hilos::$browser;
        Hilos::$browser = new class extends BrowserContext {
            /**
             * @param string $acceptKey Tab the profile page is answering
             * @return ConnectionIdentity Identity from the fixture's live connection register
             */
            protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
            {
                return ConnectionIdentity::resolved(Hilos::$rt->sessionConnectionsSource()?->get($acceptKey)?->userId);
            }
        };
        try {
            $refused = $this->linkStartReply($router, $request);
            $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
            $accepted = $this->linkStartReply($router, $request);

            WireContract::read('action/hilos_link_oauth_start.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertLinkStartRequest($case, $factory, $request),
                'accepted' => static fn (WireContractCase $case) => $case->assertSent($accepted),
                'confirmation-expired' => static fn (WireContractCase $case) => $case->assertSent($refused),
            ]);
        } finally {
            Hilos::$browser = $previousBrowser;
        }
    }

    /**
     * @param WireContractCase $case Browser sample to decode
     * @param HilosPageFactory $factory Factory using the sign-in page's action registrations
     * @param WebSocketActionSignalDTO $expected Independently prepared request
     */
    private function assertLinkStartRequest(WireContractCase $case, HilosPageFactory $factory, WebSocketActionSignalDTO $expected): void
    {
        $signal = WireContractServer::receiveActionSignal($case->json(), self::ACCEPT_KEY, [$expected->action]);
        self::assertSame($expected->action, $signal->signalName->getName());
        $request = $signal->data;
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
        self::assertSame($expected->acceptKey, $request->acceptKey);
        self::assertSame($expected->action, $request->action);
        self::assertSame($expected->requestId, $request->requestId);
        self::assertSame($expected->data, $request->data);

        $dto = $factory->createActionPayloadDTO($request->action, $request->data);
        self::assertInstanceOf(LinkOAuthStartActionDTO::class, $dto);
        self::assertSame($expected->data, $dto->toArray());
        self::assertSame(self::OPENER_ORIGIN, LinkOAuthStartActionDTO::fromArray($dto->toArray())->openerOrigin);
    }

    /**
     * @param PageSignalRouter $router Dispatcher on the profile sign-in page
     * @param WebSocketActionSignalDTO $request Independently prepared request
     * @return string The serialized correlated answer
     */
    private function linkStartReply(PageSignalRouter $router, WebSocketActionSignalDTO $request): string
    {
        $router->dispatchAction($request, SignalSource::WEBSOCKET);
        $replies = array_values(array_filter(
            $this->drainSignals(),
            static fn (SignalDTO $signal): bool => in_array(
                $signal->signalName->getName(),
                [SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR],
                true,
            ),
        ));
        self::assertCount(1, $replies);

        return WireContractServer::addressed($replies[0], self::ACCEPT_KEY);
    }

    /** @return OAuthCallbackActionDTO Return carrying the state issued by the confirmed profile action */
    private function confirmedLinkReturn(): OAuthCallbackActionDTO
    {
        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        $page = new StepUpAddSignInTestPage(new StepUpAddSignInTestAgent($this->oauth));
        $page->onAction(
            self::ACCEPT_KEY,
            HilosSignalConstants::HILOS_LINK_OAUTH_START,
            new LinkOAuthStartActionDTO(OAuthProviderPreset::GITHUB->value, self::TRIP_ID, self::OPENER_ORIGIN),
        );
        $authorizations = array_values(array_filter(
            $this->drainSignals(),
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === HilosSignalConstants::HILOS_OAUTH_AUTHORIZE,
        ));
        self::assertCount(1, $authorizations);
        $authorize = $authorizations[0]->data->data;
        self::assertInstanceOf(OAuthAuthorizeSignalData::class, $authorize);
        parse_str(parse_url($authorize->authorizeUrl, PHP_URL_QUERY), $params);
        self::assertSame(self::OPENER_ORIGIN, $this->oauth->readState($params['state'])->openerOrigin);

        return OAuthCallbackActionDTO::fromArray([
            'provider' => $authorize->provider,
            'code' => 'provider-code',
            'state' => $params['state'],
            'tripKey' => self::TRIP_KEY,
        ]);
    }

    /**
     * @param OAuthCallbackActionDTO $dto Return from the provider
     * @param string $reason Expected refusal before opening the trip
     * @param string $acceptKey Tab submitting the return
     */
    private function assertLinkRefused(OAuthCallbackActionDTO $dto, string $reason, string $acceptKey = self::ACCEPT_KEY): void
    {
        $this->assertRefused($reason, HilosSignalConstants::HILOS_OAUTH_CALLBACK, $dto, $acceptKey);
        $names = $this->queuedNames();
        self::assertNotContains(HilosSignalConstants::HILOS_OAUTH_PENDING, $names);
        self::assertNotContains(HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED, $names);
        self::assertNotContains(HilosSignalConstants::HILOS_USER_IDENTITY_ADD, $names);
        self::assertSame([[IdentityType::MAGIC_LINK, self::EMAIL, true]], self::rowsOf(self::USER_ID));
    }

    /**
     * @return list<string> Names of every signal queued since the last call, which drains them
     */
    private function queuedNames(): array
    {
        $names = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $names[] = $signal->signalName->getName();
        }

        return $names;
    }
}

/**
 * Concrete profile sign-in page over the case's provider wiring: the abstract one carries the whole behavior.
 */
final class StepUpAddSignInTestPage extends AbstractHilosProfileSignInPage
{
    /** @return ?OAuthService The case's service */
    protected function oauthService(): ?OAuthService
    {
        return $this->agent instanceof StepUpAddSignInTestAgent ? $this->agent->oauth : null;
    }
}

/**
 * Page agent carrying only what a page may reach for: its id and its signal source.
 */
final class StepUpAddSignInTestAgent implements PageAgentInterface
{
    /** @param OAuthService $oauth Provider wiring, shared with the library */
    public function __construct(public readonly OAuthService $oauth)
    {
    }

    public function getId(): string
    {
        return 'hilos_profile';
    }

    public function getAgentSignalSource(): SignalSourceInterface
    {
        return new SignalSource(SignalSource::AGENT, $this->getId());
    }
}

/** Topology used by the normal page factory and dispatcher for the link-start contract. */
abstract class StepUpAddSignInWireProject extends Hilos
{
    public const array PAGES = [
        StepUpAddSignInTestPage::PAGE => StepUpAddSignInTestPage::class,
    ];
}
