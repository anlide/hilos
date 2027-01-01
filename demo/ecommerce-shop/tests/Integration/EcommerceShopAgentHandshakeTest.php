<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Agents\EcommerceShopAgent;
use Demo\EcommerceShop\Agents\Hilos\DemoHilosDaemonAgent;
use Demo\EcommerceShop\Constants\EcommerceShopSignalConstants;
use Demo\EcommerceShop\Core\Router\DTO\AccountCartSendSignalData;
use Demo\EcommerceShop\Core\Router\DTO\GuestCartSendSignalData;
use Demo\EcommerceShop\Database\Database;
use Demo\EcommerceShop\Groups\CartGroup;
use Demo\EcommerceShop\Hilos;
use Demo\EcommerceShop\Pages\Hilos\Daemon\DaemonPlacementPage;
use Demo\EcommerceShop\Runtime\View\Context\EcommerceShopRtContext;
use Hilos\Auth\Flow\AuthFlowIntent;
use Hilos\Auth\Flow\AuthFlowOutcome;
use Hilos\Auth\Flow\AuthFlowStep;
use Hilos\Auth\Library\DTO\CancelRegistrationActionDTO;
use Hilos\Auth\Library\DTO\CancelSecondFactorActionDTO;
use Hilos\Auth\SecondFactor\SecondFactorPendingMode;
use Hilos\Auth\Session\DTO\LogoutActionDTO;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Auth\Session\DTO\SessionRotateSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\Session\SessionStateRecipients;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Feature\Definition\AuthFeature;
use Hilos\Core\Feature\Definition\AuthThrottleFeature;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessReassessment;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Entity\Item\User as UserEntity;
use Hilos\HilosException;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\State\Item\HilosSessionConnection as StateHilosSessionConnection;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AdminCommandConstants;
use Hilos\Users\DTO\UserAdminCommandDoneSignalData;
use Hilos\Users\DTO\UserAdminCommandSignalData;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Proves what the handshake leaves behind in a demo whose visitors stay nameless.
 *
 * The session is the framework's and the socket is this demo's: the cases drive the handshake
 * the way the daemon does - with a token it has already resolved - and read back the
 * connection row and the handshake response. A visitor gets no account and no name; a
 * session that carries an account binds its socket to that account and says who it is.
 * Every socket is put in the group of the cart it holds now, and the cart's owner is asked
 * to tell it on the agent's next tick. Membership is read at the socket master and the request
 * at the worker queue.
 *
 * Requires the test DB reset (composer run test:db-reset).
 */
final class EcommerceShopAgentHandshakeTest extends IntegrationTestCase
{
    private const string TEST_AGENT_ID = 'test-agent';

    private ?SignalRouter $previousRouter = null;
    private ?BrowserContext $previousBrowser = null;

    private GroupSocketFixture $socket;
    private EcommerceShopAgent $agent;

    /** @var list<SignalDTO> Worker queue after the socket's receipts were consumed */
    private array $signals = [];

    protected function setUp(): void
    {
        parent::setUp();
        RtTruthSourceRegistry::register(
            EcommerceShopRtContext::connections,
            TruthSourceKeys::all(),
            self::TEST_AGENT_ID,
        );
        Hilos::$rt->connections->actions->clear();
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        Hilos::$sr = new SignalRouter();
        $this->agent = new EcommerceShopAgent();
        $this->socket = new GroupSocketFixture();
    }

    protected function tearDown(): void
    {
        $this->socket->close();
        Hilos::$sr = $this->previousRouter;
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        } else {
            Hilos::initBrowser($this->previousBrowser);
        }
        Hilos::$rt->connections->actions->clear();
        parent::tearDown();
    }

    /**
     * A new cookie gets an anonymous connection, no account, and a response without one.
     *
     * @throws HilosException On database or runtime failure
     */
    public function testAnonymousHandshakeMintsNoUserAndAnswersWithoutAnAccount(): void
    {
        $token = RandomHelper::hex(16);
        $usersBefore = count(Hilos::$db->users->listAll());

        $this->handshake($token, 'ecommerce-shop-anon-ak');

        self::assertCount($usersBefore, Hilos::$db->users->listAll(), 'A visitor mints no user');

        $connection = Hilos::$rt->connections['ecommerce-shop-anon-ak'];
        self::assertNotNull($connection);
        self::assertNull($connection->userId);
        self::assertSame($token, $connection->sessionToken);

        $response = $this->lastHandshakeResponseFor('ecommerce-shop-anon-ak');
        self::assertNotNull($response, 'The handshake is answered even for a visitor');
        self::assertNull($response->selfId);
        self::assertNull($response->selfName);
    }

    /**
     * A session that gained an account binds its next socket to it and names it.
     *
     * The account is bound the way `admin:create` binds it - onto the session row - and the next
     * handshake on the same cookie is what carries it onto the socket and into the response.
     *
     * @throws HilosException On database or runtime failure
     */
    public function testHandshakeOfAnAccountBindsTheConnectionAndNamesThePerson(): void
    {
        $token = RandomHelper::hex(16);

        $this->handshake($token, 'ecommerce-shop-bind-ak-1');
        $this->drainSignals();

        $admin = Hilos::$db->users->actions->registerAdmin();
        Hilos::$db->sessions->findByToken($token)?->actions->bindUser((int)$admin->id);

        $this->handshake($token, 'ecommerce-shop-bind-ak-2');

        $connection = Hilos::$rt->connections['ecommerce-shop-bind-ak-2'];
        self::assertNotNull($connection);
        self::assertSame((int)$admin->id, $connection->userId);

        $response = $this->lastHandshakeResponseFor('ecommerce-shop-bind-ak-2');
        self::assertNotNull($response);
        self::assertSame((int)$admin->id, $response->selfId);
        self::assertSame($admin->name, $response->selfName);
    }

    public function testSigningInAnswersTheConnectingGuestWithoutChangingTheRegisteredNeighbor(): void
    {
        $initiator = 'sign-in-tab';
        $neighbor = 'registered-guest-tab';
        $connecting = 'connecting-guest-tab';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $initiator);
        $this->handshake($token, $neighbor);

        $neighborRow = Hilos::$rt->connections[$neighbor];
        self::assertNotNull($neighborRow);
        $guestSessionId = $neighborRow->sessionId;
        self::assertNotNull($guestSessionId);
        $guestGeneration = $neighborRow->membershipGeneration;
        $cart = CartGroup::forSession($guestSessionId, 0);
        $group = 'registered-guest-membership';
        GroupMembership::join($neighbor, $group, $this->agent->getAgentSignalSource());
        $this->drainSignals();
        self::assertSame($group, $this->socket->router->groupSubscriptionName($neighbor, $group));
        self::assertSame($cart, $this->socket->router->groupSubscriptionName($neighbor, CartGroup::NAME));

        $person = Hilos::$db->users->actions->registerAdmin();
        $library = $this->sessionsLibrary();
        $origin = 'https://de.example.org';
        $language = 'uk-UA,uk;q=0.9';
        $country = 'UA';
        $this->underAgent($library, static fn () => $library->onSignalCommand(
            new CommandRequestDTO('connecting-tab-country', CliCommands::I18N_TEST_CONNECTION_COUNTRY, [
                I18nTestCommandConstants::FIELD_COUNTRY => $country,
            ]),
            '',
            '',
        ));
        $this->drainSignals();
        $this->socket->open($connecting);
        $handshake = new WebSocketHandshakeSignalDTO(
            headers: [HttpConstants::HEADER_ACCEPT_LANGUAGE => $language, HttpConstants::HEADER_ORIGIN => $origin],
            acceptKey: $connecting,
            cookies: [],
            clientIp: '127.0.0.1',
            sessionToken: $token,
        );
        $this->underAgent($library, static fn () => $library->onSignalHandshake($handshake, '', ''));
        $opening = $this->takeSessionFrames();
        self::assertCount(1, $opening);
        self::assertNull(Hilos::$rt->connections[$connecting]);

        $rebind = new SessionRebindSignalData(sessionToken: $token, userId: (int)$person->id, initiatorAcceptKey: $initiator);
        $this->underAgent($library, static fn () => $library->onSignalAgent(
            new AgentSignalData($rebind), '', HilosSignalConstants::HILOS_SESSION_REBIND,
        ));
        $signIn = $this->takeSessionFrames();
        self::assertCount(2, $signIn);
        $bound = $signIn[0]->data->data;
        $guest = $signIn[1]->data->data;
        self::assertSame([$initiator], $bound->acceptKeys);
        self::assertSame((int)$person->id, $bound->userId);
        self::assertNotSame($token, $bound->sessionToken);
        self::assertNotNull($bound->rotationTicket);
        $rotation = Hilos::$rt->hilosSessionRotations[$bound->rotationTicket];
        self::assertNotNull($rotation);
        self::assertSame($bound->sessionToken, $rotation->sessionToken);
        self::assertSame([$neighbor, $connecting], $rotation->acceptKeysToDrop);
        self::assertSame(
            [[$connecting], $token, null, null, $language, $country, $origin],
            [$guest->acceptKeys, $guest->sessionToken, $guest->sessionId, $guest->userId,
                $guest->acceptLanguage, $guest->connectionCountry, $guest->pageOrigin],
        );

        $hosts = EnvConstants::HILOS_LANGUAGE_HOSTS->name;
        $mainHost = EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name;
        $previousHosts = getenv($hosts);
        $previousMainHost = getenv($mainHost);
        putenv($hosts . '=de=de.example.org');
        putenv($mainHost . '=example.org');
        try {
            foreach ([...$opening, ...$signIn] as $signal) {
                Hilos::$sr->queueSignalEnvelope($signal);
            }
            $this->deliverLibraryFrames($this->agent);
            $signals = $this->takeSignals();
        } finally {
            putenv($previousHosts === false ? $hosts : $hosts . '=' . $previousHosts);
            putenv($previousMainHost === false ? $mainHost : $mainHost . '=' . $previousMainHost);
            Hilos::$rt->hilosSessionRotations->actions->forget($bound->rotationTicket);
        }

        self::assertSame(
            [$guestSessionId, $guestGeneration],
            [$neighborRow->sessionId, $neighborRow->membershipGeneration],
            'Signing in another tab preserves the registered guest session and memberships until the drop',
        );
        self::assertNull($neighborRow->userId);
        self::assertSame($token, $neighborRow->sessionToken);
        self::assertSame($group, $this->socket->router->groupSubscriptionName($neighbor, $group));
        self::assertSame($cart, $this->socket->router->groupSubscriptionName($neighbor, CartGroup::NAME));

        $connectingRow = Hilos::$rt->connections[$connecting];
        self::assertNotNull($connectingRow);
        self::assertSame($token, $connectingRow->sessionToken);
        self::assertNull($connectingRow->sessionId);
        self::assertNull($connectingRow->userId);
        self::assertSame('uk-UA,uk', $connectingRow->browserLanguages);
        self::assertSame($country, $connectingRow->connectionCountry);
        self::assertSame('de', $connectingRow->addressLanguage);
        self::assertNull($this->socket->router->groupSubscriptionName($connecting, CartGroup::NAME));
        self::assertSame($bound->sessionToken, Hilos::$rt->connections[$initiator]->sessionToken);
        self::assertSame($bound->sessionId, Hilos::$rt->connections[$initiator]->sessionId);
        self::assertSame((int)$person->id, Hilos::$rt->connections[$initiator]->userId);

        $responses = [];
        $tickets = [];
        foreach ($signals as $signal) {
            if ($signal->data instanceof PageAccessReassessConnectionsSignalData) {
                self::assertNotContains($neighbor, $signal->data->acceptKeys);
            }
            if ($signal->data instanceof WebSocketSignalData) {
                $answer = $signal->data->data;
                if ($answer instanceof HandshakeResponseSignalData) {
                    $responses[] = [$signal->data->targetAcceptKey, $answer->selfId];
                } elseif ($answer instanceof SessionRotateSignalData) {
                    $tickets[] = [$signal->data->targetAcceptKey, $answer->ticket];
                }
            }
        }
        self::assertSame([[$initiator, (int)$person->id], [$connecting, null]], $responses);
        self::assertSame([[$initiator, $bound->rotationTicket]], $tickets);
    }

    /** A first handshake delayed past token rotation must leave both the new tab and its neighbor alone. */
    public function testTheFirstAccountFrameNeedsTheStoredTokenBeforeJoiningTheCart(): void
    {
        $tab = 'connecting-account';
        $neighbor = 'registered-account';
        $token = RandomHelper::hex(16);
        $userId = (int)Hilos::$db->users->actions->registerAdmin()->id;
        $session = Hilos::$db->sessions->actions->createAnonymous($token);
        $session->actions->bindUser($userId);
        $this->handshake($token, $neighbor);
        $this->drainSignals();
        $cart = CartGroup::forUser($userId);

        $library = $this->sessionsLibrary();
        $this->socket->open($tab);
        $this->underAgent($library, static fn () => $library->onSignalHandshake(
            new WebSocketHandshakeSignalDTO(headers: [], acceptKey: $tab, cookies: [], clientIp: '127.0.0.1', sessionToken: $token),
            '', '',
        ));
        $opening = $this->takeSessionFrames();
        self::assertCount(1, $opening);
        $frame = $opening[0]->data->data;
        self::assertSame([$tab], $frame->acceptKeys);
        self::assertSame($session->id, $frame->sessionId);
        self::assertSame($userId, $frame->userId);
        self::assertSame($token, $frame->sessionToken);
        $newToken = RandomHelper::hex(16);
        $session->actions->rotateTokenAndBindUser($newToken, $userId);
        $this->drainSignals();
        self::assertTrue(Hilos::$db->sessions->matchesStoredIdentity($session->id, $userId, $newToken));
        self::assertNull(Hilos::$rt->connections[$tab]?->toArray());
        $neighborRow = Hilos::$rt->connections[$neighbor]->toArray();
        self::assertSame($token, Hilos::$rt->connections[$neighbor]->sessionToken);
        self::assertSame($session->id, Hilos::$rt->connections[$neighbor]->sessionId);
        self::assertSame($cart, $this->socket->router->groupSubscriptionName($neighbor, CartGroup::NAME));

        Hilos::$sr->queueSignalEnvelope($opening[0]);
        $this->deliverLibraryFrames($this->agent);
        self::assertSame([], array_map(
            static fn (SignalDTO $signal): string => $signal->signalName->getName(),
            $this->takeSignals(),
        ), 'The delayed opening sends neither tab a greeting and produces no cart, page or runtime work.');
        self::assertNull(Hilos::$rt->connections[$tab]?->toArray());
        self::assertNull($this->socket->router->groupSubscriptionName($tab, CartGroup::NAME));
        self::assertSame($neighborRow, Hilos::$rt->connections[$neighbor]->toArray());
        self::assertSame($cart, $this->socket->router->groupSubscriptionName($neighbor, CartGroup::NAME));

        $this->handshake($newToken, $tab);
        self::assertSame($userId, $this->lastHandshakeResponseFor($tab)?->selfId);
        self::assertSame($newToken, Hilos::$rt->connections[$tab]->sessionToken);
        self::assertSame($cart, $this->socket->router->groupSubscriptionName($tab, CartGroup::NAME));
    }

    /**
     * The cancellation leaves the users library before another tab signs in and reaches the sessions library afterwards.
     *
     * @param bool $registration Whether the browser is leaving registration or the second factor
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testCancellationAfterRotationAnswersOnlyTheWaitingTab(bool $registration): void
    {
        $signingIn = 'signing-in';
        $waiting = 'cancel-wait';
        $neighbor = 'other-guest';
        $requestId = 'cancel-request';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $signingIn);
        $this->handshake($token, $waiting);
        $this->handshake($token, $neighbor);
        $session = Hilos::$db->sessions->findByToken($token);
        self::assertNotNull($session);
        $sessionId = $session->id;
        self::assertNotNull($sessionId);
        $userId = (int)Hilos::$db->users->actions->registerAdmin()->id;
        if ($registration) {
            $session->actions->holdPendingRegistration('guest@example.org');
            $cancel = new CancelRegistrationActionDTO();
            $signalName = HilosSignalConstants::HILOS_AUTH_REGISTRATION_CANCELED;
            $outcome = AuthFlowOutcome::moveTo(AuthFlowStep::IDENTIFIER, AuthFlowIntent::REGISTER)->toArray();
        } else {
            $session->actions->holdPendingSecondFactor($userId, SecondFactorPendingMode::VERIFY, TimeHelper::nowMs() + 60000, null);
            $cancel = new CancelSecondFactorActionDTO();
            $signalName = HilosSignalConstants::HILOS_AUTH_SECOND_FACTOR_CANCEL;
            $outcome = null;
        }
        $users = $this->usersLibrary();
        $this->drainSignals();
        $this->underAgent($users, static function () use ($users, $waiting, $requestId, $cancel): void {
            $users->beginActionDispatch($requestId);
            try {
                $users->onAgentAction($waiting, $cancel->getAction(), $cancel);
                self::assertTrue($users->actionReplyDeferred());
            } finally {
                $users->endActionDispatch();
            }
        });
        $pending = array_values(array_filter(
            $this->takeSignals(),
            static fn (SignalDTO $signal): bool => $signal->signalName->getName() === $signalName,
        ));
        self::assertCount(1, $pending);
        $library = $this->sessionsLibrary();
        $this->underAgent($library, static fn () => $library->onSignalAgent(
            new AgentSignalData(new SessionRebindSignalData($token, $userId, initiatorAcceptKey: $signingIn)),
            '', HilosSignalConstants::HILOS_SESSION_REBIND,
        ));
        $this->deliverLibraryFrames($this->agent);
        $tickets = array_values(array_filter(
            $this->takeSignals(),
            static fn (SignalDTO $signal): bool => $signal->data instanceof WebSocketSignalData
                && $signal->data->data instanceof SessionRotateSignalData,
        ));
        self::assertCount(1, $tickets);
        $ticket = $tickets[0]->data->data->ticket;
        try {
            self::assertSame([$waiting, $neighbor], Hilos::$rt->hilosSessionRotations[$ticket]->acceptKeysToDrop);
            self::assertNull(Hilos::$db->sessions->findByToken($token));
            $cart = CartGroup::forSession($sessionId, 0);
            $before = [];
            foreach ([$waiting, $neighbor] as $tab) {
                self::assertSame($sessionId, Hilos::$rt->connections[$tab]->sessionId);
                self::assertSame($token, Hilos::$rt->connections[$tab]->sessionToken);
                self::assertSame($cart, $this->socket->router->groupSubscriptionName($tab, CartGroup::NAME));
                $before[$tab] = Hilos::$rt->connections[$tab]->toArray();
            }

            $this->underAgent($library, static fn () => $library->onSignalAgent($pending[0]->data, '', $signalName));
            $frames = $this->takeSessionFrames();
            self::assertCount(1, $frames);
            $frame = $frames[0]->data->data;
            self::assertSame([[$waiting], null, null, $token], [$frame->acceptKeys, $frame->sessionId, $frame->userId, $frame->sessionToken]);
            self::assertSame([$cancel->getAction(), $requestId, $outcome], [$frame->action, $frame->requestId, $frame->outcome]);
            Hilos::$sr->queueSignalEnvelope($frames[0]);
            $this->deliverLibraryFrames($this->agent);
            $signals = $this->takeSignals();
            self::assertCount(1, $signals);
            self::assertSame(SignalConstants::ACTION_SUCCESS, $signals[0]->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $signals[0]->data);
            self::assertSame($waiting, $signals[0]->data->targetAcceptKey);
            self::assertEquals(new PageActionSuccessSignalData($cancel->getAction(), $requestId, reply: $outcome), $signals[0]->data->data);
            foreach ($before as $tab => $row) {
                self::assertSame($row, Hilos::$rt->connections[$tab]->toArray());
                self::assertSame($cart, $this->socket->router->groupSubscriptionName($tab, CartGroup::NAME));
            }
        } finally {
            Hilos::$rt->hilosSessionRotations->actions->forget($ticket);
        }
    }

    public function testAnAdminGrantReassessesTheReplacementSocketMissingFromTheLibraryCopy(): void
    {
        $closed = 'grant-closed-socket';
        $replacement = 'grant-replacement-socket';
        $token = RandomHelper::hex(16);
        $person = Hilos::$db->users->actions->registerAdmin();
        $person->actions->setAdmin(false);
        $userId = (int)$person->id;
        $session = Hilos::$db->sessions->actions->createAnonymous($token);
        $session->actions->bindUser($userId);
        $this->handshake($token, $replacement);
        $this->drainSignals();

        $pages = $this->placementRouter();
        $this->subscribeToPlacement($pages, $replacement);
        $refusal = $this->takePlacementError($replacement);
        self::assertSame(HttpConstants::HTTP_FORBIDDEN, $refusal->httpCode);

        // The library sees the old socket while Shop and the page worker already see its replacement.
        $ownerRuntime = Hilos::$rt;
        $libraryRuntime = new EcommerceShopRtContext();
        $libraryRuntime->configure();
        $libraryRuntime->connections->actions->register($closed, $userId, $token, $session->id);
        $this->drainSignals();
        $person->actions->setAdmin(true);
        $library = $this->sessionsLibrary();
        $request = new UserAdminCommandSignalData(
            userId: $userId,
            admin: true,
            replySignal: HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE,
            correlationId: 'grant-replacement',
            command: CliCommands::ADMIN_GRANT,
            sessionToken: null,
            expired: false,
        );
        $done = UserAdminCommandDoneSignalData::to($request, null);
        Hilos::$rt = $libraryRuntime;
        try {
            $this->underAgent($library, static fn () => $library->onSignalAgent(
                new AgentSignalData($done), '', HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE,
            ));
        } finally {
            Hilos::$rt = $ownerRuntime;
        }
        $frame = null;
        foreach ($this->takeSignals() as $signal) {
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                self::assertNull($frame);
                $frame = SessionStateSignalData::fromArray($signal->data->data->toArray());
            }
        }
        self::assertInstanceOf(SessionStateSignalData::class, $frame);
        self::assertSame([$closed], $frame->acceptKeys);
        self::assertNull(Hilos::$rt->connections[$closed] ?? null);
        self::assertSame([$closed, $replacement], Hilos::$rt->connections->acceptKeysForSessionFrame($frame->acceptKeys, $token));

        $this->agent->onSignalAgent(new AgentSignalData($frame), '', HilosSignalConstants::HILOS_SESSION_STATE);
        $signals = $this->takeSignals();

        self::assertSame($userId, Hilos::$rt->connections[$replacement]->userId);
        self::assertSame($session->id, Hilos::$rt->connections[$replacement]->sessionId);
        self::assertCount(1, array_filter(
            $signals, static fn (SignalDTO $signal): bool => $signal->signalName->getName() === EcommerceShopSignalConstants::ACCOUNT_CART_SEND,
        ));
        self::assertSame([$replacement], $this->reassessedPlacementReplies($pages, $signals));
        $announcements = [];
        foreach ($signals as $signal) {
            if ($signal->data instanceof PageAccessReassessUserSignalData) {
                $announcements[] = $signal->data->userId;
            }
        }
        self::assertSame([$userId], $announcements);
    }

    /**
     * Drives admin:create through the person who writes the flag and the worker serving Placement.
     *
     * @param string $namedSession What the session named on the command line is doing
     */
    #[TestWith(['visible'], 'named session with a live socket')]
    #[TestWith(['replacement'], 'named session with a stale socket key in the library')]
    #[TestWith(['uncopied'], 'named session with no socket keys in the library')]
    #[TestWith(['dormant'], 'named session without live sockets')]
    #[TestWith(['rotated'], 'named session signs out before the owner result is delivered')]
    public function testAdminCreateReassessesPlacementForAnExistingPerson(string $namedSession): void
    {
        $person = Hilos::$db->users->actions->registerAdmin();
        $person->actions->setAdmin(false);
        $userId = (int)$person->id;
        $namedToken = RandomHelper::hex(16);
        $named = Hilos::$db->sessions->actions->createAnonymous($namedToken);
        $named->actions->bindUser($userId);
        $named->actions->holdPendingAck(SessionAck::SIGNED_IN);
        $watchedToken = $namedToken;
        $watched = $named;
        if ($namedSession === 'dormant' || $namedSession === 'rotated') {
            $watchedToken = RandomHelper::hex(16);
            $watched = Hilos::$db->sessions->actions->createAnonymous($watchedToken);
            $watched->actions->bindUser($userId);
        }

        $watchingSocket = 'admin-create-watching';
        $signingOutSocket = 'admin-create-signout';
        $this->handshake($watchedToken, $watchingSocket);
        if ($namedSession === 'rotated') {
            $this->handshake($namedToken, $signingOutSocket);
        }
        $this->drainSignals();
        $pages = $this->placementRouter();
        $this->subscribeToPlacement($pages, $watchingSocket);
        self::assertSame(HttpConstants::HTTP_FORBIDDEN, $this->takePlacementError($watchingSocket)->httpCode);

        $ownerRuntime = Hilos::$rt;
        $libraryRuntime = new EcommerceShopRtContext();
        $libraryRuntime->mountFeatureRuntime([new AuthFeature(), new AuthThrottleFeature()]);
        $libraryRuntime->configure();
        $namedKey = match ($namedSession) {
            'visible' => $watchingSocket,
            'replacement' => 'admin-create-closed',
            'rotated' => $signingOutSocket,
            default => null,
        };
        $namedKeys = $namedKey === null ? [] : [$namedKey];
        foreach ($namedKeys as $acceptKey) {
            $libraryRuntime->connections->actions->register($acceptKey, $userId, $namedToken, $named->id);
        }
        if ($watchedToken !== $namedToken) {
            $libraryRuntime->connections->actions->register($watchingSocket, $userId, $watchedToken, $watched->id);
        }
        $library = $this->sessionsLibrary();
        $owner = $this->personAgent($userId);
        $this->drainSignals();

        $command = new CommandRequestDTO(
            correlationId: 'admin-create-placement',
            command: CliCommands::ADMIN_CREATE,
            payload: [AdminCommandConstants::FIELD_SESSION_TOKEN => $namedToken],
            commandAttemptId: 'admin-create-attempt',
        );
        $this->underAgent($library, static fn () => $library->onSignalCommand($command, '', ''));
        $write = $this->takeAdminCreateAgentSignal(HilosSignalConstants::HILOS_USER_ADMIN_COMMAND);
        $this->underAgent($owner, static fn () => $owner->onSignalAgent($write, '', HilosSignalConstants::HILOS_USER_ADMIN_COMMAND));
        $done = $this->takeAdminCreateAgentSignal(HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE);
        self::assertTrue(Hilos::$db->users[$userId]->admin);

        $rotatedToken = null;
        if ($namedSession === 'rotated') {
            $this->underAgent($library, static fn () => $library->onAgentAction(
                $signingOutSocket, HilosSignalConstants::HILOS_LOGOUT, new LogoutActionDTO(),
            ));
            $this->deliverLibraryFrames($this->agent);
            $this->drainSignals();
            $rotatedToken = Hilos::$rt->connections[$signingOutSocket]->sessionToken;
            self::assertNotNull($rotatedToken);
            self::assertNotSame($namedToken, $rotatedToken);
            self::assertNull(Hilos::$db->sessions->findByToken($namedToken));
            self::assertSame($named->id, Hilos::$db->sessions->findByToken($rotatedToken)?->id);
        }

        Hilos::$rt = $libraryRuntime;
        try {
            $this->underAgent($library, static fn () => $library->onSignalAgent($done, '', HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE));
        } finally {
            Hilos::$rt = $ownerRuntime;
        }

        $frames = [];
        $reply = null;
        foreach ($this->takeSignals() as $signal) {
            if ($signal->data instanceof CommandReplyDTO) {
                self::assertNull($reply);
                $reply = $signal->data;
            } elseif ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                self::assertNull($reply, 'The library publishes before answering the CLI');
                $frames[] = SessionStateSignalData::fromArray($signal->data->data->toArray());
            }
        }
        self::assertInstanceOf(CommandReplyDTO::class, $reply);
        self::assertTrue($reply->isOk(), var_export($reply->payload, true));
        self::assertSame($command->correlationId, $reply->correlationId);
        self::assertSame($command->commandAttemptId, $reply->commandAttemptId);
        self::assertSame([
            AdminCommandConstants::FIELD_USER_ID => $userId,
            AdminCommandConstants::FIELD_ADMIN => true,
            AdminCommandConstants::FIELD_CREATED => false,
            AdminCommandConstants::FIELD_EXPIRED => false,
        ], $reply->payload);

        $frameStates = [];
        $delivery = [];
        $responses = [];
        foreach ($frames as $frame) {
            $frameStates[] = [
                $frame->sessionToken, $frame->sessionId, $frame->userId, $frame->acceptKeys, $frame->pendingAck, $frame->reassessUserPages,
            ];
            $this->agent->onSignalAgent(new AgentSignalData($frame), '', HilosSignalConstants::HILOS_SESSION_STATE);
            $signals = $this->takeSignals();
            foreach ($signals as $signal) {
                if ($signal instanceof GroupOperationDispatch && $signal->operation->kind === ConnectionsOrderKind::JoinGroup
                    && $signal->operation->family === CartGroup::NAME) {
                    $delivery[] = ['join', $signal->acceptKey];
                } elseif ($signal->data instanceof PageAccessReassessUserSignalData) {
                    $delivery[] = ['reassess', $signal->data->userId];
                } elseif ($signal->signalName->getName() === EcommerceShopSignalConstants::ACCOUNT_CART_SEND) {
                    $delivery[] = ['cart', $frame->sessionToken];
                }
            }
            array_push($responses, ...$this->reassessedPlacementReplies($pages, $signals));
        }

        if ($rotatedToken !== null) {
            self::assertNull(Hilos::$db->sessions->findByToken($namedToken));
            $rotated = Hilos::$db->sessions->findByToken($rotatedToken);
            self::assertNotNull($rotated);
            self::assertSame($named->id, $rotated->id);
            self::assertNull($rotated->userId);
            self::assertSame($rotatedToken, Hilos::$rt->connections[$signingOutSocket]->sessionToken);
            self::assertNull(Hilos::$rt->connections[$signingOutSocket]->userId);
        }
        self::assertSame($userId, Hilos::$rt->connections[$watchingSocket]->userId);
        self::assertSame($watched->id, Hilos::$rt->connections[$watchingSocket]->sessionId);

        $expectedFrames = [];
        if ($namedSession !== 'rotated') {
            $expectedFrames[] = [$namedToken, $named->id, $userId, $namedKeys, SessionAck::SIGNED_IN, true];
        }
        if ($watchedToken !== $namedToken) {
            $expectedFrames[] = [$watchedToken, $watched->id, $userId, [$watchingSocket], null, true];
        }
        $expectedDelivery = $namedSession === 'replacement' ? [['join', $namedKey]] : [];
        array_push($expectedDelivery, ['join', $watchingSocket], ['reassess', $userId], ['cart', $watchedToken]);
        self::assertSame(
            [$expectedFrames, $expectedDelivery, [$watchingSocket]],
            [$frameStates, $delivery, $responses],
        );
    }

    public function testTheNewSocketKeepsItsFirstPlacementReplyWhenTheExistingOnesIdentityChanges(): void
    {
        $existing = 'placement-existing-socket';
        $new = 'placement-new-socket';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $existing);
        $this->drainSignals();
        $pages = $this->placementRouter();
        $this->subscribeToPlacement($pages, $existing);
        self::assertSame(HttpConstants::HTTP_UNAUTHORIZED, $this->takePlacementError($existing)->httpCode);

        $admin = Hilos::$db->users->actions->registerAdmin();
        Hilos::$db->sessions->findByToken($token)->actions->bindUser((int)$admin->id);
        $this->handshake($token, $new, consumeReceipts: false);
        $heldJoin = null;
        $hello = null;
        $reassessments = [];
        while (($signal = Hilos::$sr->takeNextQueuedSignal()) !== null) {
            if ($signal instanceof GroupOperationDispatch) {
                if ($signal->acceptKey === $existing && $signal->operation->family === CartGroup::NAME) {
                    self::assertNull($heldJoin);
                    $heldJoin = $signal;
                    continue;
                }
                $receipt = $this->socket->apply($signal);
                ($signal->complete)($receipt->groupResult, $receipt->groupOperationId);
            } elseif ($signal->data instanceof GroupLeaveAllSignalData) {
                $this->socket->cutoff($signal->data);
            } elseif ($signal->data instanceof WebSocketSignalData && $signal->data->targetAcceptKey === $new
                && $signal->data->data instanceof HandshakeResponseSignalData) {
                $hello = $signal->data->data;
            } elseif ($signal->data instanceof PageAccessReassessConnectionsSignalData
                || $signal->data instanceof PageAccessReassessUserSignalData) {
                $reassessments[] = $signal;
            } else {
                self::assertNotSame(EcommerceShopSignalConstants::ACCOUNT_CART_SEND, $signal->signalName->getName());
            }
        }
        self::assertCount(1, $reassessments, 'The changed socket is decided again without waiting for its cart join');
        self::assertInstanceOf(HandshakeResponseSignalData::class, $hello);
        self::assertSame((int)$admin->id, $hello->selfId);
        self::assertInstanceOf(GroupOperationDispatch::class, $heldJoin);
        self::assertSame(ConnectionsOrderKind::JoinGroup, $heldJoin->operation->kind);
        self::assertNull($this->socket->router->groupSubscriptionName($existing, CartGroup::NAME));
        self::assertSame(CartGroup::forUser((int)$admin->id), $this->socket->router->groupSubscriptionName($new, CartGroup::NAME));

        $this->subscribeToPlacement($pages, $new);
        $whileHeld = $this->takeSignals();
        $firstReplies = $this->fullPageReplyTargets($whileHeld);
        self::assertSame([$new], $firstReplies);
        self::assertSame(DaemonPlacementPage::PAGE, Hilos::$sr->pageSubscription($new)?->page);
        self::assertCount(1, array_filter(
            $whileHeld, static fn (SignalDTO $signal): bool => $signal->signalName->getName() === EcommerceShopSignalConstants::ACCOUNT_CART_SEND,
        ), 'The cart of the new tab is asked for while the existing one still waits to join');

        $receipt = $this->socket->apply($heldJoin);
        self::assertSame(ConnectionOrderResult::Applied, $receipt->groupResult);
        ($heldJoin->complete)($receipt->groupResult, $receipt->groupOperationId);
        $signals = $this->takeSignals();
        self::assertCount(1, array_filter(
            $signals, static fn (SignalDTO $signal): bool => $signal->signalName->getName() === EcommerceShopSignalConstants::ACCOUNT_CART_SEND,
        ));

        self::assertSame(
            [$new, $existing],
            [...$firstReplies, ...$this->reassessedPlacementReplies($pages, [...$reassessments, ...$signals])],
        );
    }

    /**
     * A guest's socket joins the cart group of its session, and the guest carts library is asked once.
     *
     * @throws HilosException On database or runtime failure
     */
    public function testAGuestHandshakeJoinsTheSessionsCartAndAsksTheGuestCartsLibrary(): void
    {
        $acceptKey = 'ecommerce-shop-cart-guest-ak';
        $this->handshake(RandomHelper::hex(16), $acceptKey, consumeReceipts: false);
        $sessionId = Hilos::$rt->connections[$acceptKey]?->sessionId;
        self::assertNotNull($sessionId, 'A guest handshake opens a session row');

        while (($export = Hilos::$sr->takeNextQueuedSignal()) !== null && !$export instanceof GroupOperationDispatch) {
            self::assertNotSame(EcommerceShopSignalConstants::HANDSHAKE_RESPONSE, $export->signalName->getName());
        }
        self::assertInstanceOf(GroupOperationDispatch::class, $export);
        self::assertSame(ConnectionsOrderKind::LeaveGroupFamily, $export->operation->kind);
        $language = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $language);
        self::assertSame(SignalConstants::RT_SYNC_UPDATED, $language->signalName->getName());
        self::assertInstanceOf(RtSyncUpdatedSignalData::class, $language->data);
        self::assertSame(EcommerceShopRtContext::connections, $language->data->collectionKey);
        self::assertSame($acceptKey, $language->data->stateId);
        $row = Hilos::$rt->sessionConnectionsRegistry()[$acceptKey];
        self::assertSame(1, $row->translationRevision);
        self::assertSame(1, $language->data->row[StateHilosSessionConnection::translationRevision]);
        self::assertSame($row->membershipGeneration, $language->data->row[StateHilosSessionConnection::translationGeneration]);
        self::assertArrayHasKey(StateHilosSessionConnection::translationRevision, $language->data->previous);
        self::assertNull($language->data->previous[StateHilosSessionConnection::translationRevision]);
        $handshake = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $handshake);
        self::assertSame(EcommerceShopSignalConstants::HANDSHAKE_RESPONSE, $handshake->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $handshake->data);
        self::assertSame($acceptKey, $handshake->data->targetAcceptKey);
        self::assertInstanceOf(HandshakeResponseSignalData::class, $handshake->data->data);
        self::assertSame(1, $handshake->data->data->translationRevision);
        self::assertSame(
            EcommerceShopSignalConstants::GUEST_CART_TRANSFER_WAKE,
            Hilos::$sr->takeNextQueuedSignal()?->signalName->getName(),
        );
        self::assertNull(Hilos::$sr->takeNextQueuedSignal(), 'The cart join waits for the handshake family receipt.');
        $receipt = $this->socket->apply($export);
        self::assertNotNull($export->complete);
        ($export->complete)($receipt->groupResult, $receipt->groupOperationId);

        $beforeReceipt = [$handshake->signalName->getName()];
        $join = null;
        while (($signal = Hilos::$sr->takeNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if ($signal instanceof GroupOperationDispatch && $signal->operation->family === CartGroup::NAME) {
                $join = $signal;
                $beforeReceipt[] = $name;
            } elseif ($name === EcommerceShopSignalConstants::HANDSHAKE_RESPONSE || $name === EcommerceShopSignalConstants::GUEST_CART_SEND) {
                $beforeReceipt[] = $name;
            }
        }
        self::assertSame([EcommerceShopSignalConstants::HANDSHAKE_RESPONSE, SignalTypeConstants::GROUP_OPERATION], $beforeReceipt);
        self::assertInstanceOf(GroupOperationDispatch::class, $join);
        self::assertSame(ConnectionsOrderKind::JoinGroup, $join->operation->kind);
        self::assertNull($this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME));

        $receipt = $this->socket->apply($join);
        self::assertSame(ConnectionOrderResult::Applied, $receipt->groupResult);
        self::assertSame([], $this->cartAsks(), 'The cart owner is asked only after the join receipt is consumed');
        self::assertNotNull($join->complete);
        ($join->complete)($receipt->groupResult, $receipt->groupOperationId);

        self::assertSame(
            CartGroup::forSession($sessionId, 0),
            $this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME),
        );
        self::assertEquals(
            [[EcommerceShopSignalConstants::GUEST_CART_SEND, new GuestCartSendSignalData($sessionId, 0)]],
            $this->cartAsks(),
        );
    }

    public function testTheInitiatorAnswersWhileAnotherTabWaitsForItsCartReceipt(): void
    {
        $initiator = 'ecommerce-shop-cart-initiator';
        $other = 'ecommerce-shop-cart-other-tab';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $initiator);
        $this->handshake($token, $other);
        $this->drainSignals();
        $session = Hilos::$db->sessions->findByToken($token);
        self::assertNotNull($session);
        self::assertNotNull($session->id);
        $userId = (int)Hilos::$db->users->actions->registerAdmin()->id;
        $session->actions->bindUser($userId);

        $this->sessionState(new SessionStateSignalData(
            $token, $session->id, $userId, [$initiator],
            rotationTicket: 'sign-in-ticket', requestId: 'sign-in-request', action: HilosSignalConstants::HILOS_LOGIN,
        ), consumeReceipts: false);

        $otherJoin = null;
        $sent = [];
        $wakes = 0;
        while (($signal = Hilos::$sr->takeNextQueuedSignal()) !== null) {
            if ($signal instanceof GroupOperationDispatch && $signal->acceptKey === $other) {
                self::assertNull($otherJoin);
                $otherJoin = $signal;
            } elseif ($signal instanceof GroupOperationDispatch) {
                self::assertSame($initiator, $signal->acceptKey);
                $receipt = $this->socket->apply($signal);
                self::assertSame(ConnectionOrderResult::Applied, $receipt->groupResult);
                ($signal->complete)($receipt->groupResult, $receipt->groupOperationId);
            } elseif ($signal->data instanceof GroupLeaveAllSignalData) {
                $this->socket->cutoff($signal->data);
            } elseif ($signal->data instanceof WebSocketSignalData && $signal->data->targetAcceptKey === $initiator) {
                $sent[] = $signal->signalName->getName();
            } elseif ($signal->data instanceof PageAccessReassessConnectionsSignalData) {
                self::assertSame([$initiator, $other], $signal->data->acceptKeys);
                $sent[] = $signal->signalName->getName();
            } elseif ($signal->signalName->getName() === EcommerceShopSignalConstants::GUEST_CART_TRANSFER_WAKE) {
                $wakes++;
            } else {
                self::assertNotSame(EcommerceShopSignalConstants::ACCOUNT_CART_SEND, $signal->signalName->getName());
            }
        }

        $group = CartGroup::forUser($userId);
        self::assertSame($group, $this->socket->router->groupSubscriptionName($initiator, CartGroup::NAME));
        self::assertNull($this->socket->router->groupSubscriptionName($other, CartGroup::NAME));
        self::assertSame([
            EcommerceShopSignalConstants::HANDSHAKE_RESPONSE, HilosSignalConstants::HILOS_SESSION_ROTATE,
            SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, SignalConstants::ACTION_SUCCESS,
        ], $sent);
        self::assertSame(1, $wakes);

        self::assertInstanceOf(GroupOperationDispatch::class, $otherJoin);
        $receipt = $this->socket->apply($otherJoin);
        self::assertSame(ConnectionOrderResult::Applied, $receipt->groupResult);
        ($otherJoin->complete)($receipt->groupResult, $receipt->groupOperationId);
        ($otherJoin->complete)($receipt->groupResult, $receipt->groupOperationId);
        self::assertSame($group, $this->socket->router->groupSubscriptionName($other, CartGroup::NAME));
        self::assertSame(
            [EcommerceShopSignalConstants::ACCOUNT_CART_SEND],
            array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $this->takeSignals()),
        );
    }

    /**
     * A signed-in session's sockets join the person's cart group, and the person's agent is asked once.
     *
     * @throws HilosException On database or runtime failure
     */
    public function testAHandshakeOfAnAccountJoinsThePersonsCartAndAsksThePersonsAgent(): void
    {
        $token = RandomHelper::hex(16);
        $this->handshake($token, 'ecommerce-shop-cart-bind-ak-1');
        $this->drainSignals();
        $admin = Hilos::$db->users->actions->registerAdmin();
        Hilos::$db->sessions->findByToken($token)?->actions->bindUser((int)$admin->id);

        $this->handshake($token, 'ecommerce-shop-cart-bind-ak-2');

        foreach (['ecommerce-shop-cart-bind-ak-1', 'ecommerce-shop-cart-bind-ak-2'] as $acceptKey) {
            self::assertSame(CartGroup::forUser((int)$admin->id), $this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME));
        }
        self::assertEquals(
            [[EcommerceShopSignalConstants::ACCOUNT_CART_SEND, new AccountCartSendSignalData((int)$admin->id)]],
            $this->cartAsks(),
        );
    }

    /**
     * A live guest's socket signing in leaves the session's cart for the person's, and signing out goes back.
     *
     * @throws HilosException On database or runtime failure
     */
    public function testSigningInAndOutMovesTheSocketBetweenTheSessionsCartAndThePersons(): void
    {
        $token = RandomHelper::hex(16);
        $this->handshake($token, 'ecommerce-shop-cart-live-ak');
        $sessionId = Hilos::$rt->connections['ecommerce-shop-cart-live-ak']?->sessionId;
        self::assertNotNull($sessionId);
        $userId = (int)Hilos::$db->users->actions->registerAdmin()->id;
        $this->drainSignals();

        $session = Hilos::$db->sessions[$sessionId];
        $session->actions->bindUser($userId);
        $this->sessionState(new SessionStateSignalData($token, $sessionId, $userId, ['ecommerce-shop-cart-live-ak']));

        self::assertNull($this->socket->router->groupSubscriptionName('ecommerce-shop-cart-live-ak', CartGroup::forSession($sessionId, 0)));
        self::assertSame(
            CartGroup::forUser($userId),
            $this->socket->router->groupSubscriptionName('ecommerce-shop-cart-live-ak', CartGroup::forUser($userId)),
        );
        self::assertEquals(
            [[EcommerceShopSignalConstants::ACCOUNT_CART_SEND, new AccountCartSendSignalData($userId)]],
            $this->cartAsks(),
        );

        $session->actions->unbindUser();
        $this->sessionState(new SessionStateSignalData($token, $sessionId, null, ['ecommerce-shop-cart-live-ak']));

        self::assertNull($this->socket->router->groupSubscriptionName('ecommerce-shop-cart-live-ak', CartGroup::forUser($userId)));
        self::assertSame(
            CartGroup::forSession($sessionId, 1),
            $this->socket->router->groupSubscriptionName('ecommerce-shop-cart-live-ak', CartGroup::forSession($sessionId, 1)),
        );
        self::assertEquals(
            [[EcommerceShopSignalConstants::GUEST_CART_SEND, new GuestCartSendSignalData($sessionId, 1)]],
            $this->cartAsks(),
        );
    }

    /** @param bool $hasPreviousCart Whether the replacement also invalidates a current cart membership */
    #[TestWith([false], 'guest session alone')]
    #[TestWith([true], 'guest session and cart')]
    public function testReplacingAnAnonymousSessionMovesTheSocketToTheNewCart(bool $hasPreviousCart): void
    {
        $acceptKey = 'ecommerce-shop-cart-replace-ak';
        $this->handshake(RandomHelper::hex(16), $acceptKey);
        $connection = Hilos::$rt->connections[$acceptKey];
        self::assertNotNull($connection);
        self::assertNull($connection->userId);
        self::assertNotNull($connection->sessionId);
        $oldGroup = CartGroup::forSession($connection->sessionId, 0);
        self::assertSame($oldGroup, $this->socket->router->groupSubscriptionName($acceptKey, $oldGroup));
        self::assertSame(0, $connection->membershipGeneration);
        if (!$hasPreviousCart) {
            GroupMembership::leaveFamily($acceptKey, CartGroup::NAME, $this->agent->getAgentSignalSource());
        }
        $otherGroup = 'guest-session-fixture';
        GroupMembership::join($acceptKey, $otherGroup, $this->agent->getAgentSignalSource());
        $replacement = Hilos::$db->sessions->actions->createAnonymous(RandomHelper::hex(16));
        $this->drainSignals();

        $this->sessionState(new SessionStateSignalData(
            $replacement->token,
            $replacement->id,
            null,
            [$acceptKey],
            rotationTicket: 'replacement-ticket',
        ));

        self::assertNull($connection->userId);
        self::assertSame($replacement->id, $connection->sessionId);
        self::assertSame($replacement->token, $connection->sessionToken);
        self::assertSame(1, $connection->membershipGeneration);
        self::assertNull($this->socket->router->groupSubscriptionName($acceptKey, $otherGroup));
        self::assertNull($this->socket->router->groupSubscriptionName($acceptKey, $oldGroup));
        $newGroup = CartGroup::forSession($replacement->id, 0);
        self::assertSame($newGroup, $this->socket->router->groupSubscriptionName($acceptKey, $newGroup));

        $expected = [
            SignalTypeConstants::GROUP_LEAVE_ALL,
            EcommerceShopSignalConstants::HANDSHAKE_RESPONSE,
            SignalTypeConstants::GROUP_OPERATION,
            HilosSignalConstants::HILOS_SESSION_ROTATE,
            EcommerceShopSignalConstants::GUEST_CART_SEND,
        ];
        $sent = [];
        foreach ($this->takeSignals() as $signal) {
            $name = $signal->signalName->getName();
            if ($signal instanceof GroupOperationDispatch && $signal->operation->family !== CartGroup::NAME) {
                continue;
            }
            if (in_array($name, $expected, true)) {
                $sent[] = $name;
            }
            if ($signal->data instanceof GroupLeaveAllSignalData) {
                self::assertSame([$acceptKey], $signal->data->acceptKeys);
                self::assertSame(0, $signal->data->throughMembershipGeneration);
                self::assertSame($newGroup, $this->socket->router->groupSubscriptionName($acceptKey, $newGroup));
            } elseif ($signal instanceof GroupOperationDispatch) {
                self::assertSame(ConnectionsOrderKind::JoinGroup, $signal->operation->kind);
                self::assertSame(1, $signal->operation->membershipGeneration);
                self::assertSame($newGroup, $signal->operation->group);
            } elseif ($name === EcommerceShopSignalConstants::GUEST_CART_SEND) {
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                self::assertEquals(new GuestCartSendSignalData($replacement->id, 0), $signal->data->data);
            }
        }
        self::assertSame($expected, $sent);
    }

    public function testARefusedGenerationWriteLeavesTheGuestSessionReadyToRetry(): void
    {
        $acceptKey = 'ecommerce-shop-cart-retry-ak';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $acceptKey);
        $connection = Hilos::$rt->connections[$acceptKey];
        $sessionId = $connection->sessionId;
        self::assertNotNull($sessionId);
        GroupMembership::leaveFamily($acceptKey, CartGroup::NAME, $this->agent->getAgentSignalSource());

        $otherGroup = 'guest-session-fixture';
        GroupMembership::join($acceptKey, $otherGroup, $this->agent->getAgentSignalSource());
        $replacement = Hilos::$db->sessions->actions->createAnonymous(RandomHelper::hex(16));
        $frame = new SessionStateSignalData($replacement->token, $replacement->id, null, [$acceptKey], rotationTicket: 'replacement-ticket');
        $this->drainSignals();

        $queue = new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1);
        RtOrdinaryAdmission::bindSourceQueue($queue);
        $held = $queue->reserve(1);
        try {
            // The worker has no room for the identity write: the frame waits at the owner of the rows.
            $this->sessionState($frame, consumeReceipts: false);
            self::assertSame($sessionId, $connection->sessionId);
            self::assertSame($token, $connection->sessionToken);
            self::assertSame(0, $connection->membershipGeneration);
            self::assertSame($otherGroup, $this->socket->router->groupSubscriptionName($acceptKey, $otherGroup));
            self::assertSame(
                EcommerceShopSignalConstants::GUEST_CART_TRANSFER_WAKE,
                Hilos::$sr->getNextQueuedSignal()?->signalName->getName(),
            );
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $queue->cancel($held);
            RtOrdinaryAdmission::reset();
        }

        $finished = [];
        foreach ($this->takeSignals() as $signal) {
            $name = $signal->signalName->getName();
            if ($signal instanceof GroupOperationDispatch ? $signal->operation->family === CartGroup::NAME : in_array($name, [
                EcommerceShopSignalConstants::HANDSHAKE_RESPONSE, HilosSignalConstants::HILOS_SESSION_ROTATE,
                EcommerceShopSignalConstants::GUEST_CART_SEND,
            ], true)) {
                $finished[] = $name;
            }
        }
        self::assertSame([
            EcommerceShopSignalConstants::HANDSHAKE_RESPONSE, SignalTypeConstants::GROUP_OPERATION,
            HilosSignalConstants::HILOS_SESSION_ROTATE, EcommerceShopSignalConstants::GUEST_CART_SEND,
        ], $finished);
        self::assertSame($replacement->id, $connection->sessionId);
        self::assertSame(1, $connection->membershipGeneration);
        self::assertNull($this->socket->router->groupSubscriptionName($acceptKey, $otherGroup));
        self::assertSame(CartGroup::forSession($replacement->id, 0), $this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME));
    }

    /** Repeated identity and an in-place token rotation preserve memberships. */
    public function testRestatingAnAnonymousSessionOrRotatingItsTokenKeepsGroups(): void
    {
        $acceptKey = 'ecommerce-shop-cart-rotate-ak';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $acceptKey);
        $connection = Hilos::$rt->connections[$acceptKey];
        self::assertNotNull($connection);
        $sessionId = $connection->sessionId;
        self::assertNotNull($sessionId);
        $cartGroup = CartGroup::forSession($sessionId, 0);
        $otherGroup = 'guest-fixture';
        GroupMembership::join($acceptKey, $otherGroup, $this->agent->getAgentSignalSource());
        GroupMembership::leaveFamily($acceptKey, CartGroup::NAME, $this->agent->getAgentSignalSource());
        $this->drainSignals();
        self::assertNull($this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME));

        foreach ([$token, RandomHelper::hex(16)] as $sessionToken) {
            Database::sqlRun('UPDATE hilos_session SET token = ? WHERE id = ?', [$sessionToken, $sessionId]);
            $this->sessionState(new SessionStateSignalData($sessionToken, $sessionId, null, [$acceptKey]));

            self::assertNull($connection->userId);
            self::assertSame($sessionId, $connection->sessionId);
            self::assertSame($sessionToken, $connection->sessionToken);
            self::assertSame(0, $connection->membershipGeneration);
            self::assertSame($cartGroup, $this->socket->router->groupSubscriptionName($acceptKey, $cartGroup));
            self::assertSame($otherGroup, $this->socket->router->groupSubscriptionName($acceptKey, $otherGroup));
            self::assertEquals(
                [[EcommerceShopSignalConstants::GUEST_CART_SEND, new GuestCartSendSignalData($sessionId, 0)]],
                $this->cartAsks(),
            );
        }
    }

    /** A guest frame moves an existing socket even if the account frame never reached the connections agent. */
    public function testReturningToGuestMovesTheSocketAfterAMissedBindFrame(): void
    {
        $acceptKey = 'ecommerce-shop-cart-epoch-ak';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $acceptKey);
        $sessionId = Hilos::$rt->connections[$acceptKey]?->sessionId;
        self::assertNotNull($sessionId);
        $oldGroup = CartGroup::forSession($sessionId, 0);
        self::assertSame($oldGroup, $this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME));
        $otherGroup = 'guest-cart-epoch-fixture';
        GroupMembership::join($acceptKey, $otherGroup, $this->agent->getAgentSignalSource());
        $this->drainSignals();

        Database::sqlRun('UPDATE hilos_session SET cart_epoch = 1 WHERE id = ?', [$sessionId]);
        $this->sessionState(new SessionStateSignalData($token, $sessionId, null, [$acceptKey]));

        $connection = Hilos::$rt->connections[$acceptKey];
        self::assertNull($connection->userId);
        self::assertSame($sessionId, $connection->sessionId);
        self::assertSame(1, $connection->membershipGeneration);
        self::assertNull($this->socket->router->groupSubscriptionName($acceptKey, $oldGroup));
        self::assertSame(CartGroup::forSession($sessionId, 1), $this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME));
        self::assertNull($this->socket->router->groupSubscriptionName($acceptKey, $otherGroup));
        self::assertCount(1, array_filter($this->signals, static fn (SignalDTO $signal): bool => $signal->data instanceof GroupLeaveAllSignalData));
        self::assertEquals(
            [[EcommerceShopSignalConstants::GUEST_CART_SEND, new GuestCartSendSignalData($sessionId, 1)]],
            $this->cartAsks(),
        );
    }

    public function testTheOldComparisonCannotReapplyAfterTheNextGuestFrame(): void
    {
        $acceptKey = 'ecommerce-shop-delayed-comparison-ak';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $acceptKey);
        $this->drainSignals();
        $connection = Hilos::$rt->connections[$acceptKey];
        $sessionId = $connection->sessionId;
        self::assertNotNull($sessionId);

        Database::sqlRun('UPDATE hilos_session SET cart_epoch = 1 WHERE id = ?', [$sessionId]);
        $frame = new SessionStateSignalData($token, $sessionId, null, [$acceptKey]);
        $this->sessionState($frame, consumeReceipts: false);
        $compare = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $compare);
        self::assertSame(ConnectionsOrderKind::CompareGroupFamily, $compare->operation->kind);
        $oldReceipt = $this->socket->apply($compare);
        self::assertSame(ConnectionOrderResult::Different, $oldReceipt->groupResult);

        Database::sqlRun('UPDATE hilos_session SET cart_epoch = 2 WHERE id = ?', [$sessionId]);
        $this->sessionState($frame, consumeReceipts: false);
        $latest = null;
        while (($signal = Hilos::$sr->takeNextQueuedSignal()) !== null) {
            if ($signal instanceof GroupOperationDispatch) {
                self::assertNull($latest, 'The cart the session holds now is compared once');
                $latest = $signal;
            } else {
                self::assertSame(EcommerceShopSignalConstants::GUEST_CART_TRANSFER_WAKE, $signal->signalName->getName());
            }
        }
        self::assertInstanceOf(GroupOperationDispatch::class, $latest);
        self::assertSame(ConnectionsOrderKind::CompareGroupFamily, $latest->operation->kind);
        self::assertSame(CartGroup::forSession($sessionId, 2), $latest->operation->group);
        self::assertSame([false, true], [($compare->current)(), ($latest->current)()]);
        self::assertSame(0, $connection->membershipGeneration);

        ($compare->complete)($oldReceipt->groupResult, $oldReceipt->groupOperationId);
        $this->agent->onTick();
        self::assertNull(Hilos::$sr->takeNextQueuedSignal(), 'The answer about the earlier cart reaches no visit');
        self::assertSame(0, $connection->membershipGeneration);

        $receipt = $this->socket->apply($latest);
        self::assertSame(ConnectionOrderResult::Different, $receipt->groupResult);
        ($latest->complete)($receipt->groupResult, $receipt->groupOperationId);
        self::assertEquals(
            [[EcommerceShopSignalConstants::GUEST_CART_SEND, new GuestCartSendSignalData($sessionId, 2)]],
            $this->cartAsks(),
        );
        self::assertSame(1, $connection->membershipGeneration);
        self::assertFalse(($latest->current)(), 'The visit took its comparison with it');

        ($compare->complete)($oldReceipt->groupResult, $oldReceipt->groupOperationId);
        ($latest->complete)($receipt->groupResult, $receipt->groupOperationId);
        self::assertSame([], $this->takeSignals(), 'A late result cannot queue another greeting, join or cart read');
        self::assertSame(1, $connection->membershipGeneration);
        self::assertSame(CartGroup::forSession($sessionId, 2), $this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME));
    }

    public function testAComparisonAnsweredForAnEarlierGenerationIsAskedAgain(): void
    {
        $acceptKey = 'ecommerce-shop-earlier-generation-ak';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $acceptKey);
        $this->drainSignals();
        $connection = Hilos::$rt->connections[$acceptKey];
        $sessionId = $connection->sessionId;
        self::assertNotNull($sessionId);

        Database::sqlRun('UPDATE hilos_session SET cart_epoch = 1 WHERE id = ?', [$sessionId]);
        $this->sessionState(new SessionStateSignalData($token, $sessionId, null, [$acceptKey]), consumeReceipts: false);
        $earlier = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $earlier);
        $receipt = $this->socket->apply($earlier);
        self::assertSame(ConnectionOrderResult::Different, $receipt->groupResult);

        // Another write ends the tab's memberships before the answer is read.
        $connection->actions->applySessionIdentity($sessionId, null, $token, resetMemberships: true);
        ($earlier->complete)($receipt->groupResult, $receipt->groupOperationId);
        $this->drainSignals();

        self::assertSame(1, $connection->membershipGeneration, 'The answer about the ended memberships resets nothing');
        self::assertSame(CartGroup::forSession($sessionId, 1), $this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME));
    }

    /** Without an answer the tab keeps its memberships, is greeted and joins its cart; nobody compares again. */
    public function testAComparisonTheSocketsNodeDoesNotAnswerKeepsMembershipsAndIsNotAskedAgain(): void
    {
        $acceptKey = 'ecommerce-shop-unanswered-comparison-ak';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $acceptKey);
        $otherGroup = 'unanswered-comparison-fixture';
        GroupMembership::join($acceptKey, $otherGroup, $this->agent->getAgentSignalSource());
        $this->drainSignals();
        $connection = Hilos::$rt->connections[$acceptKey];
        $sessionId = $connection->sessionId;
        self::assertNotNull($sessionId);

        $this->sessionState(new SessionStateSignalData($token, $sessionId, null, [$acceptKey]), consumeReceipts: false);
        $comparison = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $comparison);
        self::assertSame(ConnectionsOrderKind::CompareGroupFamily, $comparison->operation->kind);
        self::assertNotNull($comparison->complete);
        ($comparison->complete)(null, null);

        $greetings = 0;
        $cartOperations = [];
        foreach ($this->takeSignals() as $signal) {
            self::assertNotInstanceOf(GroupLeaveAllSignalData::class, $signal->data);
            if ($signal->signalName->getName() === EcommerceShopSignalConstants::HANDSHAKE_RESPONSE) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertSame($acceptKey, $signal->data->targetAcceptKey);
                $greetings++;
            } elseif ($signal instanceof GroupOperationDispatch && $signal->operation->family === CartGroup::NAME) {
                $cartOperations[] = [$signal->operation->kind, $signal->operation->group];
            }
        }
        self::assertSame(1, $greetings);
        self::assertSame([[ConnectionsOrderKind::JoinGroup, CartGroup::forSession($sessionId, 0)]], $cartOperations);
        self::assertSame(0, $connection->membershipGeneration);
        self::assertSame($otherGroup, $this->socket->router->groupSubscriptionName($acceptKey, $otherGroup));
    }

    public function testAJoinTheSocketsNodeDoesNotApplyAsksNobody(): void
    {
        $acceptKey = 'ecommerce-shop-cart-gone-ak';
        $token = RandomHelper::hex(16);
        $session = Hilos::$db->sessions->actions->createAnonymous($token);
        $userId = (int)Hilos::$db->users->actions->registerAdmin()->id;
        $session->actions->bindUser($userId);

        // The socket's node holds no such socket: the row is registered and its join finds nothing to join.
        $this->agent->onSignalAgent(
            new AgentSignalData(new SessionStateSignalData($token, $session->id, $userId, [$acceptKey])),
            '',
            HilosSignalConstants::HILOS_SESSION_STATE,
        );
        $results = [];
        while (($signal = Hilos::$sr->takeNextQueuedSignal()) !== null) {
            if ($signal instanceof GroupOperationDispatch && $signal->operation->family === CartGroup::NAME) {
                $receipt = $this->socket->apply($signal);
                ($signal->complete)($receipt->groupResult, $receipt->groupOperationId);
                $results[] = [$signal->operation->kind, $signal->operation->group, $receipt->groupResult];
            }
        }

        self::assertSame([[ConnectionsOrderKind::JoinGroup, CartGroup::forUser($userId), ConnectionOrderResult::Absent]], $results);
        self::assertSame([], $this->cartAsks());
    }

    public function testAHandshakeTheSocketsNodeDoesNotAnswerJoinsNoCart(): void
    {
        $acceptKey = 'ecommerce-shop-cart-unanswered-ak';
        $this->handshake(RandomHelper::hex(16), $acceptKey, consumeReceipts: false);
        self::assertNotNull(Hilos::$rt->connections[$acceptKey]?->sessionId);

        while (($export = Hilos::$sr->takeNextQueuedSignal()) !== null && !$export instanceof GroupOperationDispatch) {
            self::assertNotSame(EcommerceShopSignalConstants::HANDSHAKE_RESPONSE, $export->signalName->getName());
        }
        self::assertInstanceOf(GroupOperationDispatch::class, $export);
        self::assertSame(ConnectionsOrderKind::LeaveGroupFamily, $export->operation->kind);
        self::assertNotNull($export->complete);
        ($export->complete)(null, null);

        foreach ($this->takeSignals() as $signal) {
            self::assertNotInstanceOf(GroupOperationDispatch::class, $signal);
            self::assertNotSame(EcommerceShopSignalConstants::GUEST_CART_SEND, $signal->signalName->getName());
        }
        self::assertNull($this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME));
    }

    public function testStoppingTheAgentDropsItsComparisonsAndCartRequests(): void
    {
        $waiting = 'ecommerce-shop-stop-waiting-ak';
        $joined = 'ecommerce-shop-stop-joined-ak';
        $token = RandomHelper::hex(16);
        $this->handshake($token, $waiting);
        $this->drainSignals();
        $sessionId = Hilos::$rt->connections[$waiting]?->sessionId;
        self::assertNotNull($sessionId);

        // One tab's join is confirmed and its cart not yet asked for; the other waits for its comparison.
        $this->handshake(RandomHelper::hex(16), $joined, consumeReceipts: false);
        $this->socket->drain();
        self::assertNotNull($this->socket->router->groupSubscriptionName($joined, CartGroup::NAME));
        $this->sessionState(new SessionStateSignalData($token, $sessionId, null, [$waiting]), consumeReceipts: false);
        $comparison = Hilos::$sr->takeNextQueuedSignal();
        self::assertInstanceOf(GroupOperationDispatch::class, $comparison);
        self::assertSame(ConnectionsOrderKind::CompareGroupFamily, $comparison->operation->kind);
        self::assertTrue(($comparison->current)());

        $this->agent->onStop();

        self::assertFalse(($comparison->current)());
        self::assertSame([], $this->cartAsks());
    }

    /**
     * A frame naming neither a session row nor a person puts the socket in no cart group and asks nobody.
     *
     * @throws HilosException On database or runtime failure
     */
    public function testAFrameWithoutASessionRowOrAPersonJoinsNoCartAndAsksNobody(): void
    {
        $this->sessionState(new SessionStateSignalData(RandomHelper::hex(16), null, null, ['ecommerce-shop-cart-none-ak']));

        self::assertNotNull(Hilos::$rt->connections['ecommerce-shop-cart-none-ak'] ?? null, 'The frame reached the socket');
        self::assertNull($this->socket->router->groupSubscriptionName('ecommerce-shop-cart-none-ak', CartGroup::NAME));
        self::assertSame([], $this->cartAsks());
    }

    public function testADelayedGuestAnswerLeavesTheSessionInstalledByThePreviousFrameInPlace(): void
    {
        $acceptKey = 'queued-guest-tab';
        $guest = new SessionStateSignalData(RandomHelper::hex(16), null, null, [$acceptKey]);
        $this->sessionState($guest);
        $connection = Hilos::$rt->connections[$acceptKey];
        self::assertNotNull($connection);
        self::assertNull($connection->sessionId);

        $confirmed = Hilos::$db->sessions->actions->createAnonymous(RandomHelper::hex(16));
        $this->sessionState(
            new SessionStateSignalData($confirmed->token, $confirmed->id, null, [$acceptKey]),
            consumeReceipts: false,
        );
        self::assertSame($confirmed->id, $connection->sessionId);
        $this->sessionState($guest, consumeReceipts: false);
        self::assertSame($confirmed->id, $connection->sessionId, 'The delayed guest answer finds the session installed');

        $handshakes = array_filter(
            $this->takeSignals(),
            static fn (SignalDTO $signal): bool => $signal->data instanceof WebSocketSignalData
                && $signal->data->targetAcceptKey === $acceptKey
                && $signal->data->data instanceof HandshakeResponseSignalData,
        );
        self::assertSame($confirmed->id, $connection->sessionId);
        self::assertSame($confirmed->token, $connection->sessionToken);
        self::assertSame(1, $connection->membershipGeneration);
        self::assertSame(
            CartGroup::forSession($confirmed->id, 0),
            $this->socket->router->groupSubscriptionName($acceptKey, CartGroup::NAME),
        );
        self::assertCount(2, $handshakes);
        self::assertSame([], SessionStateRecipients::acceptKeys($guest, Hilos::$rt->connections));
    }

    /** @return list<SignalDTO> Session state envelopes the library sent, in queue order */
    private function takeSessionFrames(): array
    {
        return array_values(array_filter(
            $this->takeSignals(),
            static fn (SignalDTO $signal): bool => $signal->data instanceof AgentSignalData
                && $signal->data->data instanceof SessionStateSignalData,
        ));
    }

    /**
     * Takes the CLI's agent hop, observing the published admin flag before the owner result.
     *
     * @param string $name Expected signal name for this hop
     * @return AgentSignalData The queued envelope with the worker's command attempt restored
     */
    private function takeAdminCreateAgentSignal(string $name): AgentSignalData
    {
        $hop = null;
        $flagSync = false;
        foreach ($this->takeSignals() as $signal) {
            self::assertNotInstanceOf(CommandReplyDTO::class, $signal->data);
            if ($signal->data instanceof DbSyncUpdatedSignalData && array_key_exists(UserEntity::admin, $signal->data->row)) {
                self::assertNull($hop, 'The admin flag is synchronized before the owner result');
                $flagSync = true;
            }
            if ($signal->signalName->getName() === $name) {
                self::assertNull($hop);
                self::assertInstanceOf(AgentSignalData::class, $signal->data);
                $hop = $signal->data->forAttempt($signal->meta[SignalDTO::COMMAND_ATTEMPT_ID] ?? null);
            }
        }
        self::assertSame($name === HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE, $flagSync);
        self::assertInstanceOf(AgentSignalData::class, $hop);

        return $hop;
    }

    private function placementRouter(): PageSignalRouter
    {
        Hilos::initBrowser();
        $agent = new DemoHilosDaemonAgent();

        return new PageSignalRouter(new HilosPageFactory($agent, Hilos::class), new ActionRouteConfig());
    }

    private function subscribeToPlacement(PageSignalRouter $router, string $acceptKey): void
    {
        $page = DaemonPlacementPage::PAGE;
        $subscribe = new WebSocketPageSubscribeSignalDTO($acceptKey, $page);
        Hilos::$sr->subscribeToPage($page, $subscribe);
        $router->dispatchPageSubscribe($subscribe, SignalSource::WEBSOCKET, $page);
    }

    private function takePlacementError(string $acceptKey): PageSubscriptionErrorSignalData
    {
        $errors = [];
        foreach ($this->takeSignals() as $signal) {
            if ($signal->data instanceof WebSocketSignalData && $signal->data->data instanceof PageSubscriptionErrorSignalData) {
                self::assertSame($acceptKey, $signal->data->targetAcceptKey);
                self::assertSame(DaemonPlacementPage::PAGE, $signal->data->data->page);
                $errors[] = $signal->data->data;
            }
        }
        self::assertCount(1, $errors);

        return $errors[0];
    }

    /**
     * Runs the worker sweep and dispatches each page signal, as the worker receiving the Shop announcement does.
     *
     * @param list<SignalDTO> $signals Signals queued after the cart receipts
     * @return list<string> Targets of the resulting full page responses
     */
    private function reassessedPlacementReplies(PageSignalRouter $router, array $signals): array
    {
        foreach ($signals as $signal) {
            if ($signal->data instanceof PageAccessReassessUserSignalData) {
                PageAccessReassessment::sweepThisWorker($signal->data->userId);
            } elseif ($signal->data instanceof PageAccessReassessConnectionsSignalData) {
                PageAccessReassessment::sweepThisWorkerConnections($signal->data->acceptKeys);
            }
        }
        foreach ($this->takeSignals() as $signal) {
            self::assertSame(SignalTypeConstants::PAGE_ACCESS_REASSESS, $signal->signalType->getType());
            self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $signal->data);
            $router->dispatchPageAccessReassess($signal->data, SignalSource::WORKER, $signal->signalName->getName());
        }

        return $this->fullPageReplyTargets($this->takeSignals());
    }

    /**
     * @param list<SignalDTO> $signals Page worker queue
     * @return list<string> Targets in the order the full responses were queued
     */
    private function fullPageReplyTargets(array $signals): array
    {
        $targets = [];
        foreach ($signals as $signal) {
            if (Hilos::$sr->isFullPageResponse($signal)) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
                self::assertSame(DaemonPlacementPage::PAGE, $signal->data->data->pageKey);
                $targets[] = $signal->data->targetAcceptKey;
            }
        }

        return $targets;
    }

    /**
     * Hands the connections agent one session-state frame, as the sessions library sends it.
     *
     * @param SessionStateSignalData $frame What the session is now
     * @param bool $consumeReceipts Whether to run queued group operations to completion now
     * @throws HilosException On database or runtime failure
     */
    private function sessionState(SessionStateSignalData $frame, bool $consumeReceipts = true): void
    {
        foreach ($frame->acceptKeys as $acceptKey) {
            $this->socket->open($acceptKey);
        }
        $this->agent->onSignalAgent(new AgentSignalData($frame), '', HilosSignalConstants::HILOS_SESSION_STATE);
        if ($consumeReceipts) {
            $this->settle();
        }
    }

    /**
     * Runs the worker queue to its end in passes, the way a worker does: the agent ticks, everything the
     * pass queued leaves together, and the socket master's receipts for it come back before the next tick.
     */
    private function settle(): void
    {
        while (true) {
            $this->agent->onTick();
            $pass = [];
            while (($signal = Hilos::$sr->takeNextQueuedSignal()) !== null) {
                $pass[] = $signal;
            }
            if ($pass === []) {
                return;
            }
            foreach ($pass as $signal) {
                $this->signals[] = $signal;
                if ($signal instanceof GroupOperationDispatch) {
                    $receipt = $this->socket->apply($signal);
                    $signal->complete?->__invoke($receipt->groupResult, $receipt->groupOperationId);
                } elseif ($signal->data instanceof GroupLeaveAllSignalData) {
                    $this->socket->cutoff($signal->data);
                }
            }
        }
    }

    /** @return list<SignalDTO> Application signals and the group operations that ordered them */
    private function takeSignals(): array
    {
        $this->settle();
        $signals = $this->signals;
        $this->signals = [];
        return $signals;
    }

    protected function drainSignals(): void
    {
        $this->takeSignals();
    }

    protected function lastHandshakeResponseFor(string $acceptKey): ?HandshakeResponseSignalData
    {
        $response = null;
        foreach ($this->takeSignals() as $signal) {
            if ($signal->signalName->getName() === EcommerceShopSignalConstants::HANDSHAKE_RESPONSE
                && $signal->data instanceof WebSocketSignalData && $signal->data->targetAcceptKey === $acceptKey
                && $signal->data->data instanceof HandshakeResponseSignalData) {
                $response = $signal->data->data;
            }
        }
        return $response;
    }

    /**
     * Runs the queue to its end and returns the asks the connections agent sent to the carts' owners, in order.
     *
     * @return list<array{string, SignalDataInterface}> Each ask's signal name and payload
     */
    private function cartAsks(): array
    {
        $asks = [];
        foreach ($this->takeSignals() as $signal) {
            $name = $signal->signalName->getName();
            $data = $signal->data;
            if ($data instanceof AgentSignalData
                && in_array($name, [EcommerceShopSignalConstants::GUEST_CART_SEND, EcommerceShopSignalConstants::ACCOUNT_CART_SEND], true)) {
                $asks[] = [$name, $data->data];
            }
        }

        return $asks;
    }

    /**
     * Drives one handshake, the way the daemon does once it has resolved the token.
     *
     * @param string $sessionToken Session token the handshake carries
     * @param string $acceptKey Accept key of the socket shaking hands
     * @param bool $consumeReceipts Whether to release continuations before returning
     * @throws HilosException On database or runtime failure
     */
    private function handshake(string $sessionToken, string $acceptKey, bool $consumeReceipts = true): void
    {
        $this->socket->open($acceptKey);
        $this->deliverHandshake($this->agent, new WebSocketHandshakeSignalDTO(
            headers: [],
            acceptKey: $acceptKey,
            cookies: [],
            clientIp: '127.0.0.1',
            queryParams: RequestQueryParams::empty(),
            sessionToken: $sessionToken,
        ));
        if ($consumeReceipts) {
            $this->settle();
        }
    }
}
