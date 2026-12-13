<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\Library\Command\AuthMessages;
use Hilos\Auth\Library\DTO\LinkOAuthStartActionDTO;
use Hilos\Auth\Library\DTO\OAuthCallbackActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterConfirmActionDTO;
use Hilos\Auth\Library\DTO\PasskeyRegisterOptionsActionDTO;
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
use Hilos\Constants\SignalTypeConstants;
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
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Database\DatabaseException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\AbstractHilosProfileSignInPage;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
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

    private const string TRIP_ID = 'trip-1138';
    private const string WIRE_TRIP_ID = '1';
    private const string WIRE_REQUEST_ID = '1';

    private OAuthService $oauth;

    /**
     * @throws DatabaseException When a stub statement or seed fails
     * @throws HilosException When the runtime context or the provider wiring cannot be built
     */
    protected function setUp(): void
    {
        parent::setUp();
        putenv(EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET->name . '=' . self::CHALLENGE_SECRET);
        $this->oauth = new OAuthService(
            new OAuthProviderRegistry([new GenericOAuthProvider(
                OAuthProviderPreset::GITHUB->config('client-1138', 'secret-1138', 'https://app.example/auth/callback'),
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
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        putenv(EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET->name);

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
        $dto = new LinkOAuthStartActionDTO(OAuthProviderPreset::GITHUB->value, self::TRIP_ID);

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
            new LinkOAuthStartActionDTO(OAuthProviderPreset::GITHUB->value, self::TRIP_ID),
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
        $dto = $this->providerReturn(OAuthStateSigner::MODE_LINK);

        $this->assertRefused(StepUpMessages::EXPIRED, HilosSignalConstants::HILOS_OAUTH_CALLBACK, $dto);
        $names = $this->queuedNames();
        self::assertNotContains(HilosSignalConstants::HILOS_OAUTH_PENDING, $names);
        self::assertNotContains(HilosSignalConstants::HILOS_OAUTH_TRIP_OPENED, $names);

        $this->confirmStepUp(StepUpOperationKey::ADD_SIGN_IN_METHOD);
        $this->submit(HilosSignalConstants::HILOS_OAUTH_CALLBACK, $dto);
        self::assertContains(HilosSignalConstants::HILOS_OAUTH_PENDING, $this->queuedNames());
    }

    /**
     * A login-mode return has no account to add to and asks no confirmation.
     *
     * @throws RandomException When the state nonce cannot be drawn
     * @throws HilosException When the command fails
     */
    public function testALoginModeReturnAsksNoConfirmation(): void
    {
        $this->submit(HilosSignalConstants::HILOS_OAUTH_CALLBACK, $this->providerReturn(OAuthStateSigner::MODE_LOGIN));

        self::assertContains(HilosSignalConstants::HILOS_OAUTH_PENDING, $this->queuedNames());
    }

    /** Checks the tracked answer to starting a provider link on the registered profile page. */
    public function testLinkOAuthStartWireContract(): void
    {
        $factory = new HilosPageFactory(new StepUpAddSignInTestAgent($this->oauth), StepUpAddSignInWireProject::class);
        $router = new PageSignalRouter($factory, new ActionRouteConfig(StepUpAddSignInWireProject::getPageActionRoutes()));
        $action = HilosSignalConstants::HILOS_LINK_OAUTH_START;
        $dto = new LinkOAuthStartActionDTO(OAuthProviderPreset::GITHUB->value, self::WIRE_TRIP_ID);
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
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = self::ACCEPT_KEY;
        $client->acceptedActions = [$expected->action];
        $client->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::ACTION, $signal?->signalType->getType());
        self::assertSame($expected->action, $signal->signalName->getName());
        $request = $signal->data;
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
        self::assertSame($expected->acceptKey, $request->acceptKey);
        self::assertSame($expected->action, $request->action);
        self::assertSame($expected->requestId, $request->requestId);
        self::assertSame($expected->data, $request->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $dto = $factory->createActionPayloadDTO($request->action, $request->data);
        self::assertInstanceOf(LinkOAuthStartActionDTO::class, $dto);
        self::assertSame($expected->data, $dto->toArray());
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
        self::assertInstanceOf(WebSocketSignalData::class, $replies[0]->data);
        self::assertSame(self::ACCEPT_KEY, $replies[0]->data->targetAcceptKey);

        return WireContractServer::frame($replies[0]);
    }

    /**
     * A return from the provider on a state this browser's signer issued in the given mode.
     *
     * @param string $mode Login or link mode (see OAuthStateSigner::MODE_*)
     * @return OAuthCallbackActionDTO Callback payload the browser would submit
     * @throws RandomException When the state nonce cannot be drawn
     */
    private function providerReturn(string $mode): OAuthCallbackActionDTO
    {
        return new OAuthCallbackActionDTO(
            OAuthProviderPreset::GITHUB->value,
            'provider-code',
            new OAuthStateSigner(self::OAUTH_SECRET)->issue(self::SESSION_TOKEN, self::STATE_TTL_SECONDS, $mode),
            'trip-key-1138',
        );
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
