<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Demo\OnlineTesting\Agents\OnlineTestingAgent;
use Generator;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Session\DTO\DismissSessionToastActionDTO;
use Hilos\Auth\Session\DTO\LogoutActionDTO;
use Hilos\Auth\Session\DTO\RaiseSessionToastSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\DTO\SessionToastExpiredActionDTO;
use Hilos\Auth\Session\DTO\SessionToastReadingActionDTO;
use Hilos\Auth\Session\SessionToastSeverity;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\HilosSessionToastStack as StateHilosSessionToastStack;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\AccountStandingResolver;
use stdClass;

/**
 * The road a session's toast travels, from the sender's raise to the tabs and back (HIL-768).
 *
 * The rule itself is pinned next door on the actions; what is pinned here is the LIBRARY around
 * it - that a raise becomes a frame addressed to the session rather than to a socket, that the
 * frame carries the whole stack, and that the three answers a tab can give arrive, are attributed
 * to the tab that gave them, and produce a new frame exactly when what is on screen changed.
 *
 * The connections are a fixture project's session-stage rows, which is what the library reads to
 * learn who is alive: two tabs of one browser and one of another, so "addressed to the session"
 * and "one tab answering for its neighbour" are both real here rather than assumed.
 */
final class SessionToastDeliveryIntegrationTest extends FrameworkIntegrationTestCase
{
    use SessionActionWireProof;

    /**
     * @var list<string> Framework tables the handshake case needs. `hilos_setting` is the one
     *     framework collection loaded eagerly, so mounting the context reaches for it. The tick
     *     tells each signed-in person's standing, which reads their row, their deletion request
     *     and whether they were merged (`hilos_user_merge`) - without those tables the case
     *     leaned on a verdict an earlier case left in memory.
     */
    private const array TABLES = [
        'hilos_user',
        'hilos_session',
        'hilos_setting',
        'hilos_account_deletion',
        'hilos_user_merge',
    ];

    private const string SESSION_TOKEN = '0123456789abcdef0123456789abcdef';

    private const string OTHER_SESSION_TOKEN = 'fedcba9876543210fedcba9876543210';

    private const string TAB_A = 'accept-tab-a';

    private const string TAB_B = 'accept-tab-b';

    private const string MESSAGE = 'Backup "2026-09-03_11-00-00" is ready.';

    /** Signed-in person whose session row is backed by hilos_user. */
    private const int PERSON = 7;

    /** The administrator behind an impersonation: the human being at the keyboard. */
    private const int ADMINISTRATOR = 9;

    private ?DbContext $previousDb = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::runStubs(down: true);
        self::runStubs(down: false);
        Database::sqlRun(
            "INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, 'Person'), (?, 'Administrator')",
            [self::PERSON, self::ADMINISTRATOR],
        );
        $this->previousDb = Hilos::$db;
        $db = new SessionToastDeliveryTestDbContext();
        $db->configure();
        Hilos::$db = $db;
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = new SessionToastDeliveryTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionToastStack::RT_COLLECTION);
        // The tick sweeps the rotations too, and a sweep of a collection nobody claimed is
        // refused: the library claims both at start, so the fixture does the same.
        RtTruthSourceRegistry::registerDaemon(StateHilosSessionRotation::RT_COLLECTION);
        AccountStandingResolver::forgetAll();
    }

    protected function tearDown(): void
    {
        AccountStandingResolver::forgetAll();
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionToastStack::RT_COLLECTION);
        RtTruthSourceRegistry::unregisterDaemon(StateHilosSessionRotation::RT_COLLECTION);
        SourceChangeBus::reset();
        Hilos::$sr = null;
        Hilos::$rt = null;
        Hilos::$db = $this->previousDb;
        self::runStubs(down: true);

        parent::tearDown();
    }

    /**
     * Creates or drops the framework tables this case reads.
     *
     * @param bool $down Whether to run the teardown half of each stub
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

    public function testARaiseBecomesOneFrameAddressedToTheWholeSession(): void
    {
        $agent = new SessionToastDeliveryTestAgent();

        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise()),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );

        $frame = $this->lastToastFrame();
        $this->assertNotNull($frame);
        // Addressed by the hash of the cookie token, which is what reaches every tab of the
        // browser: the socket that asked for the backup may not be the one still open.
        $this->assertSame($this->sessionHash(), $frame->targetSessionTokenHash);
        $toasts = $frame->data->toArray()['toasts'] ?? [];
        $this->assertCount(1, $toasts);
        $this->assertSame(self::MESSAGE, $toasts[0][StateHilosSessionToastStack::TOAST_MESSAGE]);
        $this->assertSame('success', $toasts[0][StateHilosSessionToastStack::TOAST_SEVERITY]);
        $this->assertSame('/hilos/backup', $toasts[0][StateHilosSessionToastStack::TOAST_DESTINATION]);
        // What the browser answers with, and the only thing on the wire that is not drawn.
        $this->assertNotSame('', $toasts[0][StateHilosSessionToastStack::TOAST_KEY]);
    }

    public function testSessionToastStackWireContract(): void
    {
        $agent = new SessionToastDeliveryTestAgent();
        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise()),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );
        $shown = $this->toastWireFrame();
        $agent->onAgentAction(
            self::TAB_A,
            HilosSignalConstants::HILOS_TOAST_DISMISS,
            new DismissSessionToastActionDTO($this->raisedKey()),
        );
        $empty = $this->toastWireFrame();

        WireContract::read('frame/hilos_session_toasts.json')->prove([
            'shown' => static fn (WireContractCase $case) => $case->assertSent($shown),
            'empty' => static fn (WireContractCase $case) => $case->assertSent($empty),
        ]);
    }

    public function testASessionWithNoLiveSocketIsRaisedNothing(): void
    {
        $agent = new SessionToastDeliveryTestAgent();

        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise(self::OTHER_SESSION_TOKEN)),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );

        // A toast lives only while somebody may be looking at it, so a browser that is gone gets
        // neither a row nor a frame - exactly as an unwatched failure says nothing today.
        $this->assertNull($this->lastToastFrame());
        $this->assertNull(Hilos::$rt?->hilosSessionToastStacks[$this->sessionHash(self::OTHER_SESSION_TOKEN)]);
    }

    public function testARaiseReachesThePersonStillAtTheKeyboard(): void
    {
        $this->signIn();
        $agent = new SessionToastDeliveryTestAgent();

        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise(addresseeUserId: self::PERSON)),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );

        // The person who pressed is still the person sitting there, so nothing about the card
        // changes: the addressee gate is invisible in the case it exists to leave alone.
        $frame = $this->lastToastFrame();
        $this->assertNotNull($frame);
        $this->assertCount(1, $frame->data->toArray()['toasts'] ?? []);
    }

    /**
     * The sibling learns it is a guest before the requesting tab receives its ticket and reply.
     *
     * @throws HilosException When sign-in setup or the sign-out fails
     */
    public function testATrackedSignOutAnswersOnlyItsInitiatorAfterTellingTheSibling(): void
    {
        $this->signIn();
        $agent = new SessionToastDeliveryTestAgent();
        $this->drainSignals();
        $agent->beginActionDispatch('logout-request');
        try {
            $agent->onAgentAction(self::TAB_B, HilosSignalConstants::HILOS_LOGOUT, LogoutActionDTO::fromArray([]));
            $this->assertTrue($agent->actionReplyDeferred());
        } finally {
            $agent->endActionDispatch();
        }

        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                $frames[] = $signal->data->data;
            }
        }
        $this->assertCount(2, $frames);
        $this->assertSame([self::TAB_A], $frames[0]->acceptKeys);
        $this->assertNull($frames[0]->userId);
        $this->assertNull($frames[0]->rotationTicket);
        $this->assertNull($frames[0]->requestId);
        $this->assertNull($frames[0]->action);
        $this->assertSame([self::TAB_B], $frames[1]->acceptKeys);
        $this->assertNull($frames[1]->userId);
        $this->assertSame('logout-request', $frames[1]->requestId);
        $this->assertSame(HilosSignalConstants::HILOS_LOGOUT, $frames[1]->action);
        $this->assertNotSame(self::SESSION_TOKEN, $frames[1]->sessionToken);
        $this->assertSame($frames[0]->sessionToken, $frames[1]->sessionToken);
        $this->assertNotNull($frames[1]->rotationTicket);
        $rotation = Hilos::$rt->hilosSessionRotations[$frames[1]->rotationTicket];
        $this->assertNotNull($rotation);
        $this->assertSame($frames[1]->sessionToken, $rotation->sessionToken);
        $this->assertSame([self::TAB_A], $rotation->acceptKeysToDrop);
    }

    public function testLogoutWireContract(): void
    {
        $this->signIn();
        $agent = new SessionToastDeliveryTestAgent();
        $action = HilosSignalConstants::HILOS_LOGOUT;
        $request = new WebSocketActionSignalDTO(self::TAB_B, $action, [], '1');
        $missing = new WebSocketActionSignalDTO('accept-unbound', $action, $request->data, $request->requestId);
        $this->withSessionWireTopology(function (?OnlineTestingAgent $recipient) use ($agent, $request, $missing): void {
            WireContract::read('action/hilos_logout.json')->prove([
                'request' => fn (WireContractCase $case) => $this->assertSessionWireRequest($case, $agent, $request, LogoutActionDTO::class),
                'signed-out' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $request, $recipient)),
                'no-session' => fn (WireContractCase $case) => $case->assertSent($this->dispatchSessionWireAction($agent, $missing)),
            ]);
        }, [self::TAB_A => self::SESSION_TOKEN, self::TAB_B => self::SESSION_TOKEN]);
    }

    /**
     * When a token mint is exhausted, an in-place sign-out answers only its initiator after telling the sibling (HIL-1237).
     *
     * @throws HilosException When sign-in setup or the sign-out fails
     */
    public function testAnExhaustedMintSignOutAnswersOnlyItsInitiatorAfterTellingTheSibling(): void
    {
        $this->signIn();
        $agent = new SessionToastDeliveryExhaustedMintAgent();
        $this->drainSignals();
        $agent->beginActionDispatch('logout-request');
        try {
            $agent->onAgentAction(self::TAB_B, HilosSignalConstants::HILOS_LOGOUT, LogoutActionDTO::fromArray([]));
            $this->assertTrue($agent->actionReplyDeferred());
        } finally {
            $agent->endActionDispatch();
        }

        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                $frames[] = $signal->data->data;
            }
        }
        $this->assertCount(2, $frames);
        $this->assertSame([self::TAB_A], $frames[0]->acceptKeys);
        $this->assertNull($frames[0]->userId);
        $this->assertNull($frames[0]->rotationTicket);
        $this->assertNull($frames[0]->requestId);
        $this->assertNull($frames[0]->action);
        $this->assertSame(self::SESSION_TOKEN, $frames[0]->sessionToken);
        $this->assertSame([self::TAB_B], $frames[1]->acceptKeys);
        $this->assertNull($frames[1]->userId);
        $this->assertSame('logout-request', $frames[1]->requestId);
        $this->assertSame(HilosSignalConstants::HILOS_LOGOUT, $frames[1]->action);
        $this->assertSame(self::SESSION_TOKEN, $frames[1]->sessionToken);
        $this->assertNull($frames[1]->rotationTicket);

        $session = Hilos::$db->sessions->findByToken(self::SESSION_TOKEN);
        $this->assertNotNull($session);
        $this->assertNull($session->userId);
        $this->assertCount(0, Hilos::$rt->hilosSessionRotations);
    }

    public function testARaiseForAPersonWhoHasSignedOutIsDroppedInSilence(): void
    {
        $this->signIn();
        $agent = new SessionToastDeliveryTestAgent();
        $agent->onAgentAction(self::TAB_A, HilosSignalConstants::HILOS_LOGOUT, LogoutActionDTO::fromArray([]));
        $this->drainSignals();

        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise(addresseeUserId: self::PERSON)),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );

        // The tabs are still open and the token is still the same one - only the person is
        // gone. Nothing is written and nothing is sent: the guest at that browser is not who
        // the backup was started by, and there is nobody left to show the card to.
        $this->assertNull($this->lastToastFrame());
        $this->assertNull(Hilos::$rt?->hilosSessionToastStacks[$this->sessionHash()]);
    }

    public function testAGuestsOwnRaiseStillReachesThatGuest(): void
    {
        Hilos::$db->sessions->actions->createAnonymous(self::SESSION_TOKEN);
        $agent = new SessionToastDeliveryTestAgent();

        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise()),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );

        // Nobody equals nobody: a run started by a session with no person in it is answered to
        // that same session. Two guests one after another at one browser are one guest here.
        $frame = $this->lastToastFrame();
        $this->assertNotNull($frame);
        $this->assertCount(1, $frame->data->toArray()['toasts'] ?? []);
    }

    public function testARaiseForTheAdministratorReachesASessionThatIsNowImpersonating(): void
    {
        $session = Hilos::$db->sessions->actions->createAnonymous(self::SESSION_TOKEN);
        $session->actions->bindUser(self::PERSON);
        $session->actions->setImpersonator(self::ADMINISTRATOR);
        $agent = new SessionToastDeliveryTestAgent();

        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise(addresseeUserId: self::ADMINISTRATOR)),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );

        // Who is at the keyboard is the administrator behind the takeover, not the account
        // being looked at, so a run they started before it reaches them inside it.
        $frame = $this->lastToastFrame();
        $this->assertNotNull($frame);
        $this->assertCount(1, $frame->data->toArray()['toasts'] ?? []);
    }

    public function testToastDismissWireContract(): void
    {
        $agent = new SessionToastDeliveryTestAgent();
        $this->withSessionWireTopology(fn () => WireContract::read('action/hilos_toast_dismiss.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertToastWireRequest(
                $case,
                $agent,
                HilosSignalConstants::HILOS_TOAST_DISMISS,
                DismissSessionToastActionDTO::class,
                ['key' => 'k1'],
            ),
        ]));
    }

    public function testToastExpiredWireContract(): void
    {
        $agent = new SessionToastDeliveryTestAgent();
        $this->withSessionWireTopology(fn () => WireContract::read('action/hilos_toast_expired.json')->prove([
            'request' => fn (WireContractCase $case) => $this->assertToastWireRequest(
                $case,
                $agent,
                HilosSignalConstants::HILOS_TOAST_EXPIRED,
                SessionToastExpiredActionDTO::class,
                ['key' => 'k1'],
            ),
        ]));
    }

    public function testToastReadingWireContract(): void
    {
        $agent = new SessionToastDeliveryTestAgent();
        $this->withSessionWireTopology(fn () => WireContract::read('action/hilos_toast_reading.json')->prove([
            'started' => fn (WireContractCase $case) => $this->assertToastWireRequest(
                $case,
                $agent,
                HilosSignalConstants::HILOS_TOAST_READING,
                SessionToastReadingActionDTO::class,
                ['reading' => true],
            ),
            'stopped' => fn (WireContractCase $case) => $this->assertToastWireRequest(
                $case,
                $agent,
                HilosSignalConstants::HILOS_TOAST_READING,
                SessionToastReadingActionDTO::class,
                ['reading' => false],
            ),
        ]));
    }

    public function testACountdownReportedInOneTabWaitsWhileTheOtherIsRead(): void
    {
        $agent = new SessionToastDeliveryTestAgent();
        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise()),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );
        $key = $this->raisedKey();
        $this->drainSignals();

        $agent->onAgentAction(self::TAB_B, HilosSignalConstants::HILOS_TOAST_READING, new SessionToastReadingActionDTO(true));
        $agent->onAgentAction(self::TAB_A, HilosSignalConstants::HILOS_TOAST_EXPIRED, new SessionToastExpiredActionDTO($key));

        // Nothing on screen changed, so nothing is said: a frame here would be the same list
        // twice, and the card is still under a cursor in the other window.
        $this->assertNull($this->lastToastFrame());
        $this->assertCount(1, Hilos::$rt?->hilosSessionToastStacks[$this->sessionHash()]?->toasts ?? []);
    }

    public function testLettingGoOfTheStackReleasesTheWaitingCountdownAndTellsBothTabs(): void
    {
        $agent = new SessionToastDeliveryTestAgent();
        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise()),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );
        $key = $this->raisedKey();
        $agent->onAgentAction(self::TAB_B, HilosSignalConstants::HILOS_TOAST_READING, new SessionToastReadingActionDTO(true));
        $agent->onAgentAction(self::TAB_A, HilosSignalConstants::HILOS_TOAST_EXPIRED, new SessionToastExpiredActionDTO($key));
        $this->drainSignals();

        $agent->onAgentAction(self::TAB_B, HilosSignalConstants::HILOS_TOAST_READING, new SessionToastReadingActionDTO(false));

        $frame = $this->lastToastFrame();
        $this->assertNotNull($frame);
        $this->assertSame($this->sessionHash(), $frame->targetSessionTokenHash);
        // The empty list is the legal frame that takes the last card away, and it goes to both
        // tabs - the one whose countdown finished and the one that was reading.
        $this->assertSame([], $frame->data->toArray()['toasts'] ?? null);
    }

    public function testClosingTheCardInOneTabEmptiesTheStackForBoth(): void
    {
        $agent = new SessionToastDeliveryTestAgent();
        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise()),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );
        $key = $this->raisedKey();
        $this->drainSignals();

        $agent->onAgentAction(self::TAB_A, HilosSignalConstants::HILOS_TOAST_DISMISS, new DismissSessionToastActionDTO($key));

        $frame = $this->lastToastFrame();
        $this->assertNotNull($frame);
        $this->assertSame([], $frame->data->toArray()['toasts'] ?? null);
        $this->assertNull(Hilos::$rt?->hilosSessionToastStacks[$this->sessionHash()]);
    }

    public function testASignOutTakesTheSessionsStackAwayAndTellsBothTabs(): void
    {
        $this->signIn();
        $agent = new SessionToastDeliveryTestAgent();
        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise(addresseeUserId: self::PERSON)),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );
        $this->drainSignals();

        $agent->onAgentAction(self::TAB_A, HilosSignalConstants::HILOS_LOGOUT, LogoutActionDTO::fromArray([]));

        // The old hash loses its sockets after rotation (HIL-1126); clear the stack
        // and tell them while they can still receive its empty list (HIL-916).
        $frame = $this->lastToastFrame();
        $this->assertNotNull($frame);
        $this->assertSame($this->sessionHash(), $frame->targetSessionTokenHash);
        $this->assertSame([], $frame->data->toArray()['toasts'] ?? null);
        $this->assertNull(Hilos::$rt?->hilosSessionToastStacks[$this->sessionHash()]);
    }

    public function testASignOutOfASessionShownNothingSendsNoToastFrame(): void
    {
        $this->signIn();
        $agent = new SessionToastDeliveryTestAgent();
        $this->drainSignals();

        $agent->onAgentAction(self::TAB_A, HilosSignalConstants::HILOS_LOGOUT, LogoutActionDTO::fromArray([]));

        $this->assertNull($this->lastToastFrame());
    }

    public function testAHandshakeIsAnsweredEvenWhenTheSessionIsOwedNothing(): void
    {
        $agent = new SessionToastDeliveryTestAgent();
        $this->drainSignals();

        $agent->onSignalHandshake(
            new WebSocketHandshakeSignalDTO(
                headers: [],
                acceptKey: self::TAB_A,
                cookies: [],
                clientIp: null,
                sessionToken: self::SESSION_TOKEN,
            ),
            'test',
            'handshake',
        );

        // Silence would be the same sentence as "you are owed nothing" seen from here and the
        // opposite one seen from the browser: a tab that comes back after its row was swept
        // still holds the card it had, with its countdown already reported, so nothing would
        // ever take it off. The empty frame is what takes it off.
        $frame = $this->lastToastFrame();
        $this->assertNotNull($frame);
        $this->assertSame($this->sessionHash(), $frame->targetSessionTokenHash);
        $this->assertSame([], $frame->data->toArray()['toasts'] ?? null);
    }

    public function testTheTickTakesTheRowOfASessionWhoseTabsAllClosed(): void
    {
        $agent = new SessionToastDeliveryTestAgent();
        $agent->onSignalAgent(
            new AgentSignalData(data: $this->raise()),
            'test',
            HilosSignalConstants::HILOS_SESSION_TOAST_RAISE,
        );
        $this->drainSignals();

        SessionToastDeliveryTestConnections::forget(self::TAB_A);
        SessionToastDeliveryTestConnections::forget(self::TAB_B);
        $agent->onTick();

        $this->assertNull(Hilos::$rt?->hilosSessionToastStacks[$this->sessionHash()]);
        // Nobody is left on the session, so the removal is not announced to anybody either.
        $this->assertNull($this->lastToastFrame());
    }

    /**
     * Stores the fixture session as signed in, so a sign-out has a person to take away.
     *
     * @throws HilosException On database failure
     */
    private function signIn(): void
    {
        Hilos::$db->sessions->actions->createAnonymous(self::SESSION_TOKEN)->actions->bindUser(self::PERSON);
    }

    /**
     * @param string $sessionToken Session the raise is addressed to
     * @param ?int $addresseeUserId Person the card is for, or null when nobody was at the keyboard
     * @return RaiseSessionToastSignalData Frame a sender queues when its run has finished
     */
    private function raise(
        string $sessionToken = self::SESSION_TOKEN,
        ?int $addresseeUserId = null,
    ): RaiseSessionToastSignalData {
        return new RaiseSessionToastSignalData(
            sessionTokenHash: $this->sessionHash($sessionToken),
            addresseeUserId: $addresseeUserId,
            message: self::MESSAGE,
            severity: SessionToastSeverity::SUCCESS,
            source: 'Backup',
            destination: '/hilos/backup',
        );
    }

    /**
     * @param string $sessionToken Session cookie token
     * @return string Hash the stacks are keyed and addressed by
     */
    private function sessionHash(string $sessionToken = self::SESSION_TOKEN): string
    {
        return StateProtectedModeRuntime::hashSessionToken($sessionToken);
    }

    /**
     * @return string Key of the one card on the fixture session's stack
     */
    private function raisedKey(): string
    {
        $toasts = Hilos::$rt?->hilosSessionToastStacks[$this->sessionHash()]?->toasts ?? [];
        $this->assertCount(1, $toasts);

        return $toasts[0][StateHilosSessionToastStack::TOAST_KEY];
    }

    /**
     * @param WireContractCase $case Browser action frame with no correlated reply
     * @param SessionToastDeliveryTestAgent $agent Sessions library that owns the action
     * @param string $action Action expected from the socket
     * @param class-string<ActionPayloadDTO> $payloadClass DTO declared for the action
     * @param array<string, string|bool> $expectedData Data the owner must read from the frame
     */
    private function assertToastWireRequest(
        WireContractCase $case,
        SessionToastDeliveryTestAgent $agent,
        string $action,
        string $payloadClass,
        array $expectedData,
    ): void {
        self::assertInstanceOf(stdClass::class, json_decode($case->json(), flags: JSON_THROW_ON_ERROR)->data);
        $this->assertWireRequest($case, $agent, self::TAB_A, $action, $payloadClass, null, $expectedData);
    }

    /** @return string Serialized toast stack addressed to the fixture session */
    private function toastWireFrame(): string
    {
        $signal = $this->lastToastSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame($this->sessionHash(), $signal->data->targetSessionTokenHash);

        return WireContractServer::frame($signal);
    }

    /** @return ?WebSocketSignalData Last toast frame's session address and payload */
    private function lastToastFrame(): ?WebSocketSignalData
    {
        $signal = $this->lastToastSignal();
        if ($signal === null) {
            return null;
        }
        $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);

        return $signal->data;
    }

    /**
     * Drains the queue and returns the last toast frame in it, ignoring the RT-sync traffic a
     * write leaves behind.
     *
     * @return ?SignalDTO Last toast signal addressed to a session, or null when none was queued
     */
    private function lastToastSignal(): ?SignalDTO
    {
        $frame = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalType->getType() !== SignalTypeConstants::WS_SESSION
                || $signal->signalName->getName() !== HilosSignalConstants::HILOS_SESSION_TOASTS
            ) {
                continue;
            }
            $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
            $frame = $signal;
        }

        return $frame;
    }

    /**
     * Empties the queue so the next assertion reads what the step under test put there.
     */
    private function drainSignals(): void
    {
        while (Hilos::$sr?->getNextQueuedSignal() !== null) {
        }
    }
}

/**
 * A framework database context with nothing but the framework's own collections.
 */
final class SessionToastDeliveryTestDbContext extends HilosDbContext
{
}

/**
 * Sessions library of a fixture project, which needs nothing beyond being instantiable.
 */
final class SessionToastDeliveryTestAgent extends AbstractSessionsLibraryAgent
{
    public function onStop(): void
    {
    }
}

/**
 * Sessions library with zero token mint attempts to trigger the fallback in-place sign-out (HIL-1237).
 */
final class SessionToastDeliveryExhaustedMintAgent extends AbstractSessionsLibraryAgent
{
    protected const int TOKEN_MINT_ATTEMPTS = 0;

    public function onStop(): void
    {
    }
}

/**
 * Runtime with the framework's own collections mounted and a fixture project's connections
 * beside them: two tabs of one browser, one of another.
 */
final class SessionToastDeliveryTestRtContext extends RtContext
{
    public function configure(): void
    {
        $connections = SessionToastDeliveryTestConnections::init();
        $connections->add(SessionToastDeliveryTestConnection::create(
            'accept-tab-a',
            7,
            '0123456789abcdef0123456789abcdef',
        ));
        $connections->add(SessionToastDeliveryTestConnection::create(
            'accept-tab-b',
            7,
            '0123456789abcdef0123456789abcdef',
        ));
        $connections->add(SessionToastDeliveryTestConnection::create('accept-stranger', 9, 'aaaabbbbccccddddaaaabbbbccccdddd'));
        $this->_stateCollections[SessionToastDeliveryTestConnections::RT_COLLECTION] = $connections;
        SessionToastDeliveryTestConnections::$mounted = $connections;
    }
}

/**
 * Session-stage connection collection of the fixture project.
 */
final class SessionToastDeliveryTestConnections extends HilosSessionConnections
{
    /** @var string Runtime collection name this fixture mounts under */
    public const string RT_COLLECTION = 'sessionToastDeliveryTestConnections';

    public const string STATE_CLASS = SessionToastDeliveryTestConnection::class;

    /** @var ?self The mounted instance, so a test can close a tab the way a disconnect would */
    public static ?self $mounted = null;

    /**
     * @param string $acceptKey Accept key of the connection that went away
     */
    public static function forget(string $acceptKey): void
    {
        self::$mounted?->remove($acceptKey);
    }
}

/**
 * Session-stage connection row of the fixture project, adding nothing of its own.
 */
final class SessionToastDeliveryTestConnection extends HilosSessionConnection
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
