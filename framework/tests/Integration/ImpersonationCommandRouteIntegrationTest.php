<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Auth\Session\DTO\ImpersonateStartActionDTO;
use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Generator;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Library\DTO\AuthSessionGrantSignalData;
use Hilos\Auth\Session\DTO\ImpersonateRequestSignalData;
use Hilos\Auth\Session\DTO\ImpersonateStopActionDTO;
use Hilos\Auth\Session\DTO\LogoutActionDTO;
use Hilos\Auth\Session\DTO\SessionRebindSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Rt\StateCollectionNotFoundException;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\HilosSessionToastStack as StateHilosSessionToastStack;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Unit\Auth\Session\ImpersonationTwoStepTest;
use Hilos\Tests\Unit\Fixtures\MaintenanceActionWireProof;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AdminCommandConstants;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * The agent side of the impersonate:start / impersonate:stop command route (HIL-166, HIL-729).
 *
 * An integration case rather than a unit one for the reason
 * {@see AdminCreateCommandRouteIntegrationTest} gives: every branch below the wire name starts
 * at `Hilos::$db->sessions->findByToken()` and the two that succeed end in a real rebind, so a
 * case that faked the session would pin its own fake instead of the path an operator walks.
 *
 * What is pinned is the route: the guards that need no person - a token nobody holds, a
 * session carrying nobody, a session already inside a takeover, a session naming its own
 * user - and the write itself, marker and bind, live here since HIL-729; before that they were
 * copied into whichever project wanted the feature. Whether the asker may take the target over
 * is the framework's check over `hilos_user` since HIL-1197
 * ({@see AbstractSessionsLibraryAgent::assertImpersonationAllowed()}), and it is replaced here so
 * the route is pinned apart from the table: what is pinned about it is where it stands rather
 * than any answer - it is reached with both ids, and it is NOT reached once a cheaper guard has
 * refused. Its answers are pinned by {@see SessionsLibraryPersonIntegrationTest}.
 *
 * The browser half is the same core through another door, so it is driven here too - one case
 * each way, enough to pin that the door leads to the same place and answers with no reply of
 * its own.
 *
 * The two browser doors stopped being symmetrical in HIL-824. The STOP is still an action of
 * this library, so its case dispatches one. The START is not: its name moved to a Hilos admin
 * page - the person's card since HIL-1170 - because only an administrator may take a person
 * over and an ADMIN level is a thing only a page carries, so what arrives here is the page's write frame
 * ({@see HilosSignalConstants::HILOS_IMPERSONATE_REQUEST}) and what leaves is the answer the
 * page acks from ({@see HilosSignalConstants::HILOS_IMPERSONATE_DONE}). The core between them
 * is the same one the command socket reaches, which is the whole point of driving both here.
 * Before the core the browser door re-checks that the asker is an active administrator and
 * asks the confirmation of the operation when it is switched on (HIL-1170), which reads the
 * people table; so a browser case seeds the asker there, an administrator row, while the
 * replaced check still answers who may take whom over.
 */
final class ImpersonationCommandRouteIntegrationTest extends FrameworkIntegrationTestCase
{
    use SessionActionWireProof;

    /** Token of the acting session; the shape SessionToken accepts. */
    private const string TOKEN = '4f9c1b8e2d7a6053c4e1f8b90a2d3c56';

    /** Token no session row carries. */
    private const string UNKNOWN_TOKEN = '00112233445566778899aabbccddeeff';

    /** User the acting session carries - an administrator, as far as the replaced check is concerned. */
    private const int ADMIN_USER_ID = 7;

    /** User the acting session asks to act as. */
    private const int TARGET_USER_ID = 9;

    /** User who signs in on the same browser after a takeover was signed out of. */
    private const int NEXT_USER_ID = 11;

    /** Accept key standing in for the browser that submitted an action. */
    private const string ACCEPT_KEY = 'accept-1';

    /** Request id a tracked browser action carries. */
    private const string REQUEST_ID = 'request-1';

    /**
     * @var list<string> Framework tables this case needs. `hilos_setting` is the one framework
     *     collection loaded eagerly, so mounting the context reaches for it; `hilos_second_factor`
     *     is asked by every sign-in the holder grants (HIL-494), and has to be there to be empty.
     *     The people and their deletion requests join for the same reason (HIL-945): every state
     *     frame the holder sends carries the standing of the person the session acts as, composed
     *     from the person's block and their scheduled deletion. Their merges join because the
     *     browser door asks who the administrators are (HIL-1170), which leaves out a merged
     *     account; its keys hold hilos_user, so it comes after it and is dropped before it. The
     *     access log joins because an administrator's return to themselves is a sign-in it
     *     writes a row for (HIL-1174).
     */
    private const array TABLES = [
        'hilos_user',
        'hilos_session',
        'hilos_setting',
        'hilos_second_factor',
        'hilos_account_deletion',
        'hilos_user_merge',
        'hilos_access_log',
        'hilos_account_operation',
    ];

    /** @var ?DbContext Database context to restore after the test */
    private ?DbContext $previousDb = null;

    /** @var ?SignalRouter Signal router to restore after the test */
    private ?SignalRouter $previousSignalRouter = null;

    /** @var ?RtContext Runtime to restore after the test; only the browser cases mount one */
    private ?RtContext $previousRt = null;

    /**
     * @throws DatabaseException When a stub statement fails
     */
    protected function setUp(): void
    {
        parent::setUp();

        self::runStubs(down: true);
        self::runStubs(down: false);
        Database::sqlRun(
            "INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, 'Administrator'), (?, 'Target'), (?, 'Next')",
            [self::ADMIN_USER_ID, self::TARGET_USER_ID, self::NEXT_USER_ID],
        );

        $this->previousDb = Hilos::$db;
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;

        $db = new ImpersonationRouteTestDbContext();
        $db->configure();
        Hilos::$db = $db;
        Hilos::$sr = new SignalRouter();
    }

    /**
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionRotation::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionToastStack::RT_COLLECTION);
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$db = $this->previousDb;

        self::runStubs(down: true);

        parent::tearDown();
    }

    public function testBothWireNamesDeclareTheRouteOnTheLibrary(): void
    {
        self::assertContains(CliCommands::IMPERSONATE_START, AbstractSessionsLibraryAgent::AGENT_COMMANDS);
        self::assertContains(CliCommands::IMPERSONATE_STOP, AbstractSessionsLibraryAgent::AGENT_COMMANDS);
    }

    /**
     * The two browser doors are declared differently since HIL-824, and each declaration is
     * what routes it: the stop is an action of this library, the start's write is a frame
     * addressed to it. Which class the start's NAME sits on is pinned next door, in
     * {@see ImpersonationTwoStepTest}; what matters here is that both doors still arrive.
     */
    public function testBothBrowserDoorsAreDeclaredOnTheLibrary(): void
    {
        self::assertSame(
            ImpersonateRequestSignalData::class,
            AbstractSessionsLibraryAgent::AGENT_SIGNALS[HilosSignalConstants::HILOS_IMPERSONATE_REQUEST] ?? null,
        );
        self::assertSame(
            ImpersonateStopActionDTO::class,
            AbstractSessionsLibraryAgent::AGENT_ACTIONS[HilosSignalConstants::HILOS_IMPERSONATE_STOP] ?? null,
        );
    }

    /**
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testAStartReachesTheCheckAndWritesTheMarkerWithTheBind(): void
    {
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID);
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStart($agent, self::TOKEN, self::TARGET_USER_ID);

        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk());
        self::assertSame([self::ADMIN_USER_ID, self::TARGET_USER_ID], $agent->asked);
        self::assertSame(self::TARGET_USER_ID, self::boundUserId(self::TOKEN));
        self::assertSame(self::ADMIN_USER_ID, self::impersonatorUserId(self::TOKEN));
    }

    /**
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testAStopRestoresTheAdministratorAndClearsTheMarker(): void
    {
        self::seedSession(self::TOKEN, self::TARGET_USER_ID, self::ADMIN_USER_ID);
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStop($agent, self::TOKEN);

        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk());
        self::assertSame(self::ADMIN_USER_ID, self::boundUserId(self::TOKEN));
        self::assertNull(self::impersonatorUserId(self::TOKEN));
        self::assertNull($agent->asked, 'Ending a takeover asks the check nothing');
    }

    /**
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testATokenNamingNoSessionAnswersAsAnErrorReply(): void
    {
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID);
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStart($agent, self::UNKNOWN_TOKEN, self::TARGET_USER_ID);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertStringContainsString('No such session', (string)$reply->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertNull($agent->asked, 'A token nobody holds never reaches the check');
        self::assertSame(self::ADMIN_USER_ID, self::boundUserId(self::TOKEN));
    }

    /**
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testAnAnonymousSessionIsRefusedBeforeTheCheckIsAsked(): void
    {
        self::seedSession(self::TOKEN, null);
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStart($agent, self::TOKEN, self::TARGET_USER_ID);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertStringContainsString('admin session', (string)$reply->payload[CommandConstants::FIELD_MESSAGE]);
        // A session carrying nobody has no id to ask the check about, so the route answers this
        // one itself rather than hand the check a null it cannot judge.
        self::assertNull($agent->asked);
        self::assertNull(self::boundUserId(self::TOKEN));
    }

    /**
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testACheckRefusalBecomesOneErrorReplyAndWritesNothing(): void
    {
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID);
        $agent = new ImpersonationRouteTestAgent();
        $agent->refuseWith = new ValidationException('Session is not an admin session');

        $this->sendStart($agent, self::TOKEN, self::TARGET_USER_ID);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertStringContainsString('admin session', (string)$reply->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertSame(self::ADMIN_USER_ID, self::boundUserId(self::TOKEN));
        self::assertNull(self::impersonatorUserId(self::TOKEN));
    }

    /**
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testASecondStartIsRefusedWhileAlreadyInsideATakeover(): void
    {
        // The marker is what makes this reachable at all: a session already impersonating a
        // NON-admin fails the check first, because the user it carries is the target.
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID, self::ADMIN_USER_ID);
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStart($agent, self::TOKEN, self::TARGET_USER_ID);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        $message = (string)$reply->payload[CommandConstants::FIELD_MESSAGE];
        self::assertStringContainsString('Already impersonating', $message);
        self::assertSame(self::ADMIN_USER_ID, self::boundUserId(self::TOKEN));
    }

    /**
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testASessionNamingItsOwnUserIsRefused(): void
    {
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID);
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStart($agent, self::TOKEN, self::ADMIN_USER_ID);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertStringContainsString('yourself', (string)$reply->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertNull(self::impersonatorUserId(self::TOKEN));
    }

    /**
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testAStopOnASessionInsideNoTakeoverAnswersAsAnErrorReply(): void
    {
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID);
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStop($agent, self::TOKEN);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        $message = (string)$reply->payload[CommandConstants::FIELD_MESSAGE];
        self::assertStringContainsString('not impersonating', $message);
        self::assertSame(self::ADMIN_USER_ID, self::boundUserId(self::TOKEN));
    }

    /**
     * The page's write frame reaches the same core, and the operator's socket hears nothing.
     *
     * The frame carries the accept key rather than a token, exactly as the action did: who is
     * asking is read off the connection that submitted, and the payload only ever names whom
     * to become. What the tab gets back is the identity the state frame carries; the answer
     * frame this run also queues is for the PAGE, and is asserted in the case below.
     *
     * @throws DatabaseException When the seed or the read-back fails
     * @throws HilosException When the frame fails
     */
    public function testTheBrowserStartFrameWritesTheSameTakeoverAndRepliesToNobody(): void
    {
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID);
        self::seedAdministrator();
        $this->mountLiveConnection();
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStartFrame($agent);

        self::assertSame([self::ADMIN_USER_ID, self::TARGET_USER_ID], $agent->asked);
        self::assertSame([self::TARGET_USER_ID, self::ADMIN_USER_ID], self::soleSessionIds());
        self::assertSame([], $this->drainReplies(), 'A browser is answered by its identity, not by a command reply');
    }

    /**
     * A refused takeover comes back to the page as text, not as a throw.
     *
     * The guards run outside a page now, where the dispatcher's exception hook does not reach,
     * so a throw would leave the admin's deferred submit waiting for its own timeout. The
     * refusal chosen is the check's, because it is the one this file already owns a fixture
     * for - and it proves the sentence survives the whole way back.
     *
     * @throws DatabaseException When the seed or the read-back fails
     * @throws HilosException When the frame fails
     */
    public function testARefusedTakeoverAnswersThePageWithItsReason(): void
    {
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID);
        self::seedAdministrator();
        $this->mountLiveConnection();
        $agent = new ImpersonationRouteTestAgent();
        $agent->refuseWith = new ValidationException('The check says no');

        $this->sendStartFrame($agent);

        self::assertSame([self::ADMIN_USER_ID, null], self::soleSessionIds());
        $done = $this->lastDoneFrame();
        self::assertNotNull($done);
        self::assertSame(self::ACCEPT_KEY, $done->acceptKey);
        self::assertSame('The check says no', $done->error);
    }

    /**
     * An accepted takeover answers the same frame with no reason on it.
     *
     * The page reads the null as its cue to send the success ack, so the absence is as much a
     * contract as the sentence next to it.
     *
     * @throws DatabaseException When the seed or the read-back fails
     * @throws HilosException When the frame fails
     */
    public function testAnAcceptedTakeoverAnswersThePageWithNoReason(): void
    {
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID);
        self::seedAdministrator();
        $this->mountLiveConnection();
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStartFrame($agent);

        $done = $this->lastDoneFrame();
        self::assertNotNull($done);
        self::assertSame(self::ACCEPT_KEY, $done->acceptKey);
        self::assertNull($done->error);
    }

    /**
     * @throws DatabaseException When the seed or the read-back fails
     * @throws HilosException When the action fails
     */
    public function testTheBrowserStopActionEndsTheSameTakeover(): void
    {
        self::seedSession(self::TOKEN, self::TARGET_USER_ID, self::ADMIN_USER_ID);
        $this->mountLiveConnection();
        $agent = new ImpersonationRouteTestAgent();

        $agent->onAgentAction(
            self::ACCEPT_KEY,
            HilosSignalConstants::HILOS_IMPERSONATE_STOP,
            new ImpersonateStopActionDTO(),
        );

        self::assertSame([self::ADMIN_USER_ID, null], self::soleSessionIds());
        self::assertFalse($agent->actionReplyDeferred(), 'An untracked stop has no answer to hand over');
        self::assertSame([], $this->drainReplies());
    }

    /**
     * A tracked Stop is answered off the state frame, behind the identity it announces (HIL-1064).
     *
     * The shell's Stop waits for its answer, and an ack sent by the dispatcher would overtake the
     * identity: the button would come back while the strip still stood. So the library hands the
     * answer over, and the frame it queues names the request and the action.
     *
     * @throws DatabaseException When the seed or the read-back fails
     * @throws HilosException When the action fails
     */
    public function testATrackedBrowserStopIsAnsweredOffTheStateFrame(): void
    {
        self::seedSession(self::TOKEN, self::TARGET_USER_ID, self::ADMIN_USER_ID);
        $this->mountLiveConnection();
        $agent = new ImpersonationRouteTestAgent();

        $agent->beginActionDispatch(self::REQUEST_ID);
        try {
            $agent->onAgentAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_IMPERSONATE_STOP,
                new ImpersonateStopActionDTO(),
            );
            self::assertTrue($agent->actionReplyDeferred(), 'The project answers after the identity, not the dispatcher');
        } finally {
            $agent->endActionDispatch();
        }

        $state = $this->nextSessionState();
        self::assertNotNull($state, 'The stop publishes the restored identity');
        self::assertSame(self::REQUEST_ID, $state->requestId);
        self::assertSame(HilosSignalConstants::HILOS_IMPERSONATE_STOP, $state->action);
        self::assertSame(self::ADMIN_USER_ID, $state->userId);
        self::assertSame([self::ADMIN_USER_ID, null], self::soleSessionIds());
    }

    public function testImpersonationStartWireContract(): void
    {
        self::seedSession(self::TOKEN, self::ADMIN_USER_ID);
        self::seedAdministrator();
        $this->mountLiveConnection();
        $agent = new class extends AbstractSessionsLibraryAgent {};
        $wire = new UsersActionWire($agent);
        $router = $wire->router();
        $action = HilosSignalConstants::HILOS_IMPERSONATE_START;
        $payload = [ImpersonateStartActionDTO::targetUserId => self::TARGET_USER_ID];
        $previousBrowser = Hilos::$browser;
        Hilos::$browser = new IdentityTestBrowser(self::ADMIN_USER_ID, true);

        $dispatch = function (WireContractCase $case, int $target) use ($router, $agent, $action): void {
            $router->dispatchAction(new WebSocketActionSignalDTO(
                self::ACCEPT_KEY, $action, [ImpersonateStartActionDTO::targetUserId => $target], '1',
            ), 'websocket');
            $ask = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($ask);
            self::assertSame(HilosSignalConstants::HILOS_IMPERSONATE_REQUEST, $ask->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $ask->data);
            $agent->onSignalAgent(AgentSignalData::fromJson($ask->data->toJson()), 'page', $ask->signalName->getName());
            $done = $this->lastDoneFrame();
            self::assertNotNull($done);
            $router->dispatchAgentSignal(new AgentSignalData($done), 'library', HilosSignalConstants::HILOS_IMPERSONATE_DONE);
            $ack = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($ack);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            $case->assertSent(WireContractServer::addressed($ack, self::ACCEPT_KEY));
        };

        try {
            WireContract::read('action/hilos_impersonate_start.json')->prove([
                'request' => fn (WireContractCase $case) => MaintenanceActionWireProof::request(
                    $case, $wire->factory(), self::ACCEPT_KEY, $action, ImpersonateStartActionDTO::class, $payload,
                ),
                'refused' => fn (WireContractCase $case) => $dispatch($case, 99),
                'started' => function (WireContractCase $case) use ($dispatch): void {
                    $dispatch($case, self::TARGET_USER_ID);
                    self::assertSame([self::TARGET_USER_ID, self::ADMIN_USER_ID], self::soleSessionIds());
                },
            ]);
        } finally {
            Hilos::$browser = $previousBrowser;
        }
    }

    public function testImpersonationStopWireContract(): void
    {
        self::seedSession(self::TOKEN, self::TARGET_USER_ID, self::ADMIN_USER_ID);
        $this->mountLiveConnection();
        $agent = new ImpersonationRouteTestAgent();
        $request = new WebSocketActionSignalDTO(self::ACCEPT_KEY, HilosSignalConstants::HILOS_IMPERSONATE_STOP, [], '1');
        $this->withSessionWireTopology(function (?OnlineTestingAgent $recipient) use ($agent, $request): void {
            WireContract::read('action/hilos_impersonate_stop.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest($case, $agent, $request, ImpersonateStopActionDTO::class),
                'stopped' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $request, $recipient)),
                'no-takeover' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $request, $recipient)),
            ]);
        }, [self::ACCEPT_KEY => self::TOKEN]);
    }

    /**
     * A sign-out inside a takeover takes the marker with the person (HIL-1061).
     *
     * @throws DatabaseException When the seed or the read-back fails
     * @throws HilosException When the action fails
     */
    public function testASignOutInsideATakeoverTakesTheMarkerAway(): void
    {
        self::seedSession(self::TOKEN, self::TARGET_USER_ID, self::ADMIN_USER_ID);
        $this->mountLiveConnection();
        $agent = new ImpersonationRouteTestAgent();

        $agent->onAgentAction(
            self::ACCEPT_KEY,
            HilosSignalConstants::HILOS_LOGOUT,
            LogoutActionDTO::fromArray([]),
        );

        self::assertSame([null, null], self::soleSessionIds());
    }

    /**
     * The next real sign-in on that browser carries no marker (HIL-1061).
     *
     * Driven by the grant frame, not a rebind: a rebind names its own marker and would
     * hide the defect. The grant rotates the token, so the row is read by being the
     * only one, not by the token that went in.
     *
     * @throws DatabaseException When the seed or the read-back fails
     * @throws HilosException When the sign-out or the grant fails
     */
    public function testTheNextSignInOnThatBrowserCarriesNoMarker(): void
    {
        self::seedSession(self::TOKEN, self::TARGET_USER_ID, self::ADMIN_USER_ID);
        $this->mountLiveConnection();
        $agent = new ImpersonationRouteTestAgent();

        $agent->onAgentAction(
            self::ACCEPT_KEY,
            HilosSignalConstants::HILOS_LOGOUT,
            LogoutActionDTO::fromArray([]),
        );
        $signedOut = $this->nextSessionState();
        self::assertNotNull($signedOut);
        self::assertNotSame(self::TOKEN, $signedOut->sessionToken);
        $agent->onSignalAgent(
            new AgentSignalData(data: new AuthSessionGrantSignalData(
                sessionToken: $signedOut->sessionToken,
                userId: self::NEXT_USER_ID,
                acceptKey: self::ACCEPT_KEY,
            )),
            '',
            HilosSignalConstants::HILOS_AUTH_SESSION_GRANT,
        );

        self::assertSame([self::NEXT_USER_ID, null], self::soleSessionIds());
    }

    /**
     * Stop from a session with nobody in it is refused and writes nothing (HIL-1061).
     *
     * The row is the leftover the old code left: a marker on an anonymous session.
     *
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testABrowserStopFromASessionWithNobodyInItIsRefused(): void
    {
        self::seedSession(self::TOKEN, null, self::ADMIN_USER_ID);
        $this->mountLiveConnection();
        $agent = new ImpersonationRouteTestAgent();

        try {
            $agent->onAgentAction(
                self::ACCEPT_KEY,
                HilosSignalConstants::HILOS_IMPERSONATE_STOP,
                new ImpersonateStopActionDTO(),
            );
            self::fail('a stop from a session with nobody in it should have been refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('not impersonating', $e->getMessage());
        }

        self::assertSame([null, self::ADMIN_USER_ID], self::soleSessionIds());
    }

    /**
     * A command stop on a session with nobody in it answers as an error reply (HIL-1061).
     *
     * @throws DatabaseException When the seed or the read-back fails
     */
    public function testACommandStopOnASessionWithNobodyInItIsRefused(): void
    {
        self::seedSession(self::TOKEN, null, self::ADMIN_USER_ID);
        $agent = new ImpersonationRouteTestAgent();

        $this->sendStop($agent, self::TOKEN);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertStringContainsString(
            'not impersonating',
            (string)$reply->payload[CommandConstants::FIELD_MESSAGE],
        );
        self::assertSame([null, self::ADMIN_USER_ID], self::soleSessionIds());
    }

    /**
     * A sign-out frame that still names an administrator lowers the marker (HIL-1061).
     *
     * The shape killUserSessions() sent before this leaf: signed out, not un-impersonated.
     *
     * @throws DatabaseException When the seed or the read-back fails
     * @throws HilosException When the frame fails
     */
    public function testASignOutFrameNamingAnAdministratorLowersTheMarker(): void
    {
        self::seedSession(self::TOKEN, self::TARGET_USER_ID, self::ADMIN_USER_ID);
        $agent = new ImpersonationRouteTestAgent();

        $agent->onSignalAgent(
            new AgentSignalData(data: new SessionRebindSignalData(
                sessionToken: self::TOKEN,
                userId: null,
                impersonatorUserId: self::ADMIN_USER_ID,
            )),
            '',
            HilosSignalConstants::HILOS_SESSION_REBIND,
        );

        self::assertSame([null, null], self::soleSessionIds());
    }

    /**
     * A sign-out frame never plants a marker on a guest (HIL-1061).
     *
     * Signing out an already anonymous session is a no-op; writing the marker the frame
     * names would leave a guest holding the administrator's way back.
     *
     * @throws DatabaseException When the seed or the read-back fails
     * @throws HilosException When the frame fails
     */
    public function testASignOutFrameNeverPlantsAMarkerOnAGuest(): void
    {
        self::seedSession(self::TOKEN, null);
        $agent = new ImpersonationRouteTestAgent();

        $agent->onSignalAgent(
            new AgentSignalData(data: new SessionRebindSignalData(
                sessionToken: self::TOKEN,
                userId: null,
                impersonatorUserId: self::ADMIN_USER_ID,
            )),
            '',
            HilosSignalConstants::HILOS_SESSION_REBIND,
        );

        self::assertSame([null, null], self::soleSessionIds());
    }

    /**
     * Mounts a runtime holding the one live connection the browser cases act from.
     *
     * A browser action reads its session off the acting CONNECTION, so without this the two
     * cases below would take the no-op branch and pin nothing. The command cases mount no
     * runtime on purpose: an operator names the token, and that is the difference.
     */
    private function mountLiveConnection(): void
    {
        $rt = new ImpersonationRouteTestRtContext();
        $rt->configure();
        Hilos::$rt = $rt;

        // A takeover asked for by a browser rotates the token, and a rotation is a runtime
        // write - so somebody has to own that collection or the guard refuses it. Registered
        // agent-less because this case drives the library as a plain object, outside the
        // agent execution context a worker would have entered.
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionRotation::RT_COLLECTION);
        // A sign-out takes the session's toast stack down with the person (HIL-916), which is
        // a runtime write too, and the library claims that collection at start the same way.
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionToastStack::RT_COLLECTION);
    }

    /**
     * Drives one impersonate:start command through the agent under test.
     *
     * @param AbstractAgent $agent Agent under test
     * @param string $sessionToken Session cookie token to send
     * @param int $targetUserId User id to impersonate
     */
    private function sendStart(AbstractAgent $agent, string $sessionToken, int $targetUserId): void
    {
        $agent->onSignalCommand(
            new CommandRequestDTO(
                correlationId: 'corr-1',
                command: CliCommands::IMPERSONATE_START,
                payload: [
                    AdminCommandConstants::FIELD_SESSION_TOKEN => $sessionToken,
                    AdminCommandConstants::FIELD_TARGET_USER_ID => $targetUserId,
                ],
            ),
            '',
            '',
        );
    }

    /**
     * Drives one takeover write frame the way the Hilos users page sends it (HIL-824).
     *
     * The page is not built here: what this file owns is the library side, and the frame is
     * the whole of what crosses between them. The request id is null because the case answers
     * the question the page asks with a tracked submit and an untracked one alike - the
     * library copies whatever it was given straight back.
     *
     * @param AbstractAgent $agent Agent under test
     * @throws HilosException When the frame handler fails
     */
    private function sendStartFrame(AbstractAgent $agent): void
    {
        $agent->onSignalAgent(
            new AgentSignalData(
                data: new ImpersonateRequestSignalData(
                    targetUserId: self::TARGET_USER_ID,
                    replySignal: HilosSignalConstants::HILOS_IMPERSONATE_DONE,
                    acceptKey: self::ACCEPT_KEY,
                    requestId: null,
                    action: HilosSignalConstants::HILOS_IMPERSONATE_START,
                    successMessage: null,
                ),
            ),
            '',
            HilosSignalConstants::HILOS_IMPERSONATE_REQUEST,
        );
    }

    /**
     * Drains the queue and returns the last takeover answer the library addressed to a page.
     *
     * @return ?HandoverAnswerSignalData Last answer frame, or null when none was sent
     */
    private function lastDoneFrame(): ?HandoverAnswerSignalData
    {
        $found = null;
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $data = $signal->data;
            if ($signal->signalName->getName() === HilosSignalConstants::HILOS_IMPERSONATE_DONE
                && $data instanceof AgentSignalData
                && $data->data instanceof HandoverAnswerSignalData) {
                $found = $data->data;
            }
        }

        return $found;
    }

    /**
     * Drains the queue up to the next session-state frame the library addressed to the project.
     *
     * @return ?SessionStateSignalData Next state frame, or null when none was sent
     */
    private function nextSessionState(): ?SessionStateSignalData
    {
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === HilosSignalConstants::HILOS_SESSION_STATE
                && $signal->data instanceof AgentSignalData
                && $signal->data->data instanceof SessionStateSignalData) {
                return $signal->data->data;
            }
        }

        return null;
    }

    /**
     * Drives one impersonate:stop command through the agent under test.
     *
     * @param AbstractAgent $agent Agent under test
     * @param string $sessionToken Session cookie token to send
     */
    private function sendStop(AbstractAgent $agent, string $sessionToken): void
    {
        $agent->onSignalCommand(
            new CommandRequestDTO(
                correlationId: 'corr-1',
                command: CliCommands::IMPERSONATE_STOP,
                payload: [AdminCommandConstants::FIELD_SESSION_TOKEN => $sessionToken],
            ),
            '',
            '',
        );
    }

    /**
     * Takes the one reply the agent queued and fails the test when it queued none or two.
     *
     * @return CommandReplyDTO The queued reply
     */
    private function consumeReply(): CommandReplyDTO
    {
        $replies = $this->drainReplies();
        self::assertCount(1, $replies, 'Every command branch answers exactly once');

        return $replies[0];
    }

    /**
     * Empties the signal queue and returns the command replies that were in it.
     *
     * The whole queue is drained rather than read once because a bind writes a row, and a row
     * this worker owns is announced to the others as a DB-sync signal - so a reply is not
     * alone in there on the paths that succeed.
     *
     * @return list<CommandReplyDTO> Replies the run queued, in order
     */
    private function drainReplies(): array
    {
        $replies = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof CommandReplyDTO) {
                $replies[] = $signal->data;
            }
        }

        return $replies;
    }

    /**
     * Inserts a session row the way the handshake would have.
     *
     * @param string $token Session cookie token
     * @param ?int $userId Bound user id, or null for an anonymous session
     * @param ?int $impersonatorUserId Administrator behind a takeover, or null when there is none
     * @throws DatabaseException When the insert fails
     */
    private static function seedSession(string $token, ?int $userId, ?int $impersonatorUserId = null): void
    {
        $now = TimeHelper::nowMs();
        Database::sqlRun(
            'INSERT INTO `hilos_session` (`token`, `user_id`, `impersonator_user_id`, `created_at`, `last_seen_at`) VALUES (?, ?, ?, ?, ?)',
            [$token, $userId, $impersonatorUserId, $now, $now],
        );
    }

    /**
     * Inserts the asker as an active administrator, the one the browser door re-checks before the core.
     *
     * @throws DatabaseException When the insert fails
     */
    private static function seedAdministrator(): void
    {
        Database::sqlRun('UPDATE `hilos_user` SET `admin` = 1 WHERE `id` = ?', [self::ADMIN_USER_ID]);
    }

    /**
     * Reads a session's bound user straight from the database, past every in-memory collection.
     *
     * @param string $token Session cookie token
     * @return ?int Bound user id, or null when the session is anonymous or unknown
     * @throws DatabaseException When the query fails
     */
    private static function boundUserId(string $token): ?int
    {
        return self::sessionColumn($token, 'user_id');
    }

    /**
     * Reads the administrator behind a session's takeover straight from the database.
     *
     * @param string $token Session cookie token
     * @return ?int Impersonator user id, or null when the session is inside no takeover
     * @throws DatabaseException When the query fails
     */
    private static function impersonatorUserId(string $token): ?int
    {
        return self::sessionColumn($token, 'impersonator_user_id');
    }

    /**
     * Reads the bound user and the impersonator off the one session row this case seeded.
     *
     * Named by no token on purpose: a takeover asked for by a BROWSER rotates the token, so
     * the row a browser case has to read back is precisely the one whose name changed. One
     * row is seeded per case, which is what makes reading it without a name honest.
     *
     * @return array{?int, ?int} Bound user id and impersonator user id
     * @throws DatabaseException When the query fails
     */
    private static function soleSessionIds(): array
    {
        Database::sql('SELECT `user_id`, `impersonator_user_id` FROM `hilos_session`', []);
        $row = Database::row();
        self::assertNotNull($row, 'The case seeds exactly one session');

        return [
            $row['user_id'] === null ? null : (int)$row['user_id'],
            $row['impersonator_user_id'] === null ? null : (int)$row['impersonator_user_id'],
        ];
    }

    /**
     * Reads one integer column off a session row.
     *
     * @param string $token Session cookie token
     * @param string $column Column name, named by this class and never by a caller outside it
     * @return ?int Column value, or null when it is null or the session is unknown
     * @throws DatabaseException When the query fails
     */
    private static function sessionColumn(string $token, string $column): ?int
    {
        Database::sql("SELECT `{$column}` FROM `hilos_session` WHERE `token` = ?", [$token]);
        $row = Database::row();

        return $row === null || $row[$column] === null ? null : (int)$row[$column];
    }

    /**
     * Runs one direction of the stub file of every table this case uses.
     *
     * @param bool $down Run the down (drop) stubs when true, the create stubs when false
     * @throws DatabaseException When a stub statement fails
     */
    private static function runStubs(bool $down): void
    {
        // external-boundary: the neutral element of the name being built - the up file carries no suffix
        $suffix = $down ? '_down' : '';
        foreach ($down ? array_reverse(self::TABLES) : self::TABLES as $table) {
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }
}

/**
 * A framework database context with nothing but the framework's own collections.
 */
final class ImpersonationRouteTestDbContext extends HilosDbContext
{
}

/**
 * The sessions library with the framework's takeover check replaced, so the route is pinned
 * apart from the person table: it records what the check was asked instead of reading the
 * asker's admin flag. The check itself is pinned by {@see SessionsLibraryPersonIntegrationTest}.
 */
final class ImpersonationRouteTestAgent extends AbstractSessionsLibraryAgent
{
    /** @var ?array{int, int} Ids the check was asked about, or null when it was not asked */
    public ?array $asked = null;

    /** @var ?ValidationException Refusal the check raises instead of allowing the takeover */
    public ?ValidationException $refuseWith = null;

    /**
     * Records the question, or refuses the way the framework refuses a non-administrator.
     *
     * @param int $adminUserId User the acting session currently carries
     * @param int $targetUserId User that session asks to act as
     * @throws ValidationException When the test asked this check to refuse
     */
    protected function assertImpersonationAllowed(int $adminUserId, int $targetUserId): void
    {
        if ($this->refuseWith !== null) {
            throw $this->refuseWith;
        }

        $this->asked = [$adminUserId, $targetUserId];
    }
}

/**
 * Runtime holding one live session-stage connection, so a browser action has a session to act
 * from - the shape the admin-grant route case mounts for the same reason.
 */
final class ImpersonationRouteTestRtContext extends RtContext
{
    /**
     * @throws StateCollectionNotFoundException When the framework's own runtime cannot be mounted
     */
    public function configure(): void
    {
        $connections = ImpersonationRouteTestConnections::init();
        $connections->add(ImpersonationRouteTestConnection::create(
            'accept-1',
            7,
            '4f9c1b8e2d7a6053c4e1f8b90a2d3c56',
        ));
        $this->_stateCollections[ImpersonationRouteTestConnections::RT_COLLECTION] = $connections;

        // What every project's runtime carries whether it asked for it or not, the pending
        // token rotations among it: a takeover asked for by a browser rotates, and a fixture
        // without this collection would fail on the framework's own write rather than on
        // anything the case is about.
        $this->mountFeatureRuntime([]);
    }
}

/**
 * Session-stage connection collection of the fixture project.
 */
final class ImpersonationRouteTestConnections extends HilosSessionConnections
{
    /** @var string Runtime collection name this fixture mounts under */
    public const string RT_COLLECTION = 'impersonationRouteTestConnections';

    public const string STATE_CLASS = ImpersonationRouteTestConnection::class;
}

/**
 * Session-stage connection row of the fixture project, adding nothing of its own.
 */
final class ImpersonationRouteTestConnection extends HilosSessionConnection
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
