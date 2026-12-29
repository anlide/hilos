<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Constants\ChatSignalConstants;
use Demo\Chat\Core\Daemon\ChatWorkerManager;
use Demo\Chat\Hilos;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Auth\Session\AbstractSessionConnectionsAgent;
use Hilos\Auth\Session\DTO\SessionRotateSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\Session\SessionToken;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\Worker\WorkerGroupWait;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Users\DTO\UserSessionsRestateSignalData;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;

/** Session restatements use the project's socket registry before doing any identity work. */
final class ChatSessionFrameWithoutSocketTest extends IntegrationTestCase
{
    use ChatModerationFixture;

    private const string SESSION_TOKEN = 'aaaabbbbccccddddeeeeffff11112222';
    private const string ACCEPT_KEY = 'session-frame-socket';
    private const string SIBLING_KEY = 'session-frame-sibling';

    private ChatAgent $agent;
    private int $userId;
    private int $sessionId;

    /** Mounts the real chat routes with a person whose session initially has no sockets. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->claimChatChecks();
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), 'test-agent');
        Hilos::$rt->connections->actions->clear();
        Hilos::$rt->userStates->actions->clear();
        $this->userId = (int)Hilos::$db->users->actions->createWithName('Session frame person')->id;
        $session = Hilos::$db->sessions->actions->createAnonymous(self::SESSION_TOKEN);
        $session->actions->bindUser($this->userId);
        $this->sessionId = $session->id;
        $this->agent = new ChatAgent();
        $this->drainSignals();
    }

    /** Removes the case's connection, transient user state and person. */
    protected function tearDown(): void
    {
        Hilos::$rt->connections->actions->clear();
        Hilos::$rt->userStates->actions->clear();
        Hilos::$db->sessions[$this->sessionId]->actions->delete();
        Hilos::$db->users[$this->userId]->actions->delete();
        parent::tearDown();
    }

    public function testASessionWithoutSocketsSendsNoIdentityOrPageReassessment(): void
    {
        $this->deliverChatSignal($this->agent, HilosSignalConstants::HILOS_SESSION_STATE,
            new SessionStateSignalData(self::SESSION_TOKEN, $this->sessionId, $this->userId, []));

        $names = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $names[] = $signal->signalName->getName();
        }
        self::assertNotContains(ChatSignalConstants::HANDSHAKE_RESPONSE, $names);
        self::assertNotContains(SignalConstants::PAGE_ACCESS_REASSESS_USER, $names);
        self::assertCount(0, Hilos::$rt->connections);
        self::assertCount(0, Hilos::$rt->userStates);
    }

    public function testAnUnnamedSocketKnownToTheProjectGetsIdentityAndPageReassessment(): void
    {
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, $this->userId, self::SESSION_TOKEN);
        $this->drainSignals();

        $this->deliverChatSignal($this->agent, HilosSignalConstants::HILOS_SESSION_STATE,
            new SessionStateSignalData(self::SESSION_TOKEN, $this->sessionId, $this->userId, []));

        $responses = [];
        $reassessments = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() === ChatSignalConstants::HANDSHAKE_RESPONSE) {
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
                self::assertInstanceOf(HandshakeResponseSignalData::class, $signal->data->data);
                $responses[] = $signal->data->data;
            }
            if ($signal->signalName->getName() === SignalConstants::PAGE_ACCESS_REASSESS_USER) {
                self::assertInstanceOf(PageAccessReassessUserSignalData::class, $signal->data);
                $reassessments[] = $signal->data->userId;
            }
        }
        self::assertCount(1, $responses);
        self::assertSame($this->userId, $responses[0]->selfId);
        self::assertSame([$this->userId], $reassessments);
    }

    public function testAnAuthenticatedRestatementForARotatedAwayTokenLeavesNoWork(): void
    {
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, $this->userId, self::SESSION_TOKEN, $this->sessionId);
        $library = $this->sessionsLibrary();
        $this->underAgent($library, fn () => Hilos::$db->sessions[$this->sessionId]->actions->rotateTokenAndUnbindUser(SessionToken::mint()));
        self::assertNull(Hilos::$db->sessions->findByToken(self::SESSION_TOKEN));
        $this->drainSignals();

        // The library can still name the old row from its mirror. The row leaves without a close signal, so
        // the frame is turned down for its stale session and not for a remembered close.
        $frame = $this->restateSession();
        self::assertSame($this->userId, $frame->data->userId);
        self::assertNull($frame->data->sessionId);
        Hilos::$rt->connections[self::ACCEPT_KEY]->actions->unregister();
        self::assertCount(0, Hilos::$rt->userStates);
        $this->assertFrameForASocketWithoutRowRegistersNobody($frame, fullOrdinary: false);
        self::assertCount(0, Hilos::$rt->userStates, 'Chat prepares nothing for the person of a stale frame');
    }

    public function testALateSingletonCannotRegisterAfterItsFirstVisitWasRefused(): void
    {
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, $this->userId, self::SESSION_TOKEN, $this->sessionId);
        $this->drainSignals();

        $frame = $this->restateSession();
        self::assertSame($this->sessionId, $frame->data->sessionId);
        self::assertNull($frame->data->requestId);
        // No close signal: the socket has no row, and only the full queue refuses its first registration.
        Hilos::$rt->connections[self::ACCEPT_KEY]->actions->unregister();
        $this->assertFrameForASocketWithoutRowRegistersNobody($frame, fullOrdinary: true);
    }

    /** The master sends the close straight to the chat agent, so it can overtake the library's first frame. */
    public function testTheFirstFrameBehindTheCloseOfItsSocketRegistersNobody(): void
    {
        $library = $this->sessionsLibrary();
        $handshake = new WebSocketHandshakeSignalDTO(
            headers: [],
            acceptKey: self::ACCEPT_KEY,
            cookies: [],
            clientIp: '127.0.0.1',
            queryParams: RequestQueryParams::empty(),
            sessionToken: self::SESSION_TOKEN,
        );
        $this->underAgent($library, static fn () => $library->onSignalHandshake($handshake, '', ''));
        self::assertNull(Hilos::$rt->connections[self::ACCEPT_KEY], 'The tab has no row before its first frame is applied');

        $frame = $this->takeStateFrame();
        self::assertSame($this->sessionId, $frame->data->sessionId);
        self::assertSame($this->userId, $frame->data->userId);
        $this->assertFrameBehindTheCloseRegistersNobody($frame);
    }

    public function testARestatementBehindTheCloseOfARegisteredSocketDoesNotBringItsRowBack(): void
    {
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, $this->userId, self::SESSION_TOKEN, $this->sessionId);
        $this->drainSignals();

        $frame = $this->restateSession();
        self::assertSame($this->sessionId, $frame->data->sessionId);
        $this->assertFrameBehindTheCloseRegistersNobody($frame);
    }

    public function testANullableGuestFrameStillAnswersItsRegisteredInitiator(): void
    {
        $token = SessionToken::mint();
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, null, $token);
        $this->drainSignals();
        $this->deliverChatSignal($this->agent, HilosSignalConstants::HILOS_SESSION_STATE,
            new SessionStateSignalData($token, null, null, [self::ACCEPT_KEY],
                requestId: 'guest-request', action: HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED));
        $this->confirmGuestSessionHandshakes(self::ACCEPT_KEY);
        $this->agent->onTick();

        $effects = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData) {
                self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
                $payload = $signal->data->data;
                if ($payload instanceof HandshakeResponseSignalData) {
                    self::assertNull($payload->selfId);
                    $effects[] = $signal->signalName->getName();
                } elseif ($payload instanceof PageActionSuccessSignalData) {
                    $effects[] = $payload->requestId;
                }
            }
        }
        self::assertSame([ChatSignalConstants::HANDSHAKE_RESPONSE, 'guest-request'], $effects);
    }

    /** @return iterable<string, array{bool}> Whether the tab that asked still has its row, which names the session */
    public static function tabOfALeftToken(): iterable
    {
        yield 'its row names the session' => [true];
        yield 'it has no row' => [false];
    }

    /**
     * An action finished after the session left the token is answered to its tab, and nothing else happens to that tab.
     *
     * @param bool $registered Whether the tab has a row naming the session
     */
    #[DataProvider('tabOfALeftToken')]
    public function testAnActionOnALeftTokenIsAnsweredWithoutTouchingItsTab(bool $registered): void
    {
        if ($registered) {
            Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, $this->userId, self::SESSION_TOKEN, $this->sessionId);
        }
        $generation = Hilos::$rt->connections[self::ACCEPT_KEY]?->membershipGeneration;
        $library = $this->sessionsLibrary();
        $this->underAgent($library, fn () => Hilos::$db->sessions[$this->sessionId]->actions->rotateTokenAndUnbindUser(SessionToken::mint()));
        self::assertNull(Hilos::$db->sessions->findByToken(self::SESSION_TOKEN));
        $this->drainSignals();

        $this->deliverChatSignal($this->agent, HilosSignalConstants::HILOS_SESSION_STATE,
            new SessionStateSignalData(self::SESSION_TOKEN, null, null, [self::ACCEPT_KEY],
                requestId: 'late-request', action: HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED));
        $this->agent->onTick();

        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }
        // The whole queue, so a handshake, a group order or a row write would show here too.
        self::assertSame(
            [SignalConstants::ACTION_SUCCESS],
            array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $signals),
        );
        self::assertInstanceOf(WebSocketSignalData::class, $signals[0]->data);
        self::assertSame(self::ACCEPT_KEY, $signals[0]->data->targetAcceptKey);
        $reply = $signals[0]->data->data;
        self::assertInstanceOf(PageActionSuccessSignalData::class, $reply);
        self::assertSame(HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED, $reply->action);
        self::assertSame('late-request', $reply->requestId);

        $connection = Hilos::$rt->connections[self::ACCEPT_KEY];
        if (!$registered) {
            self::assertNull($connection);
            return;
        }
        self::assertNotNull($connection);
        self::assertSame(
            [$this->sessionId, $this->userId, self::SESSION_TOKEN, $generation],
            [$connection->sessionId, $connection->userId, $connection->sessionToken, $connection->membershipGeneration],
        );
    }

    /** @return iterable<string, array{bool, ?ConnectionOrderResult, bool}> Socket closure, the eventual receipt and ticket replacement */
    public static function mergedGuestVisit(): iterable
    {
        yield 'the socket remains live' => [false, ConnectionOrderResult::Absent, false];
        yield 'the socket closes before the receipt' => [true, ConnectionOrderResult::Absent, false];
        yield 'the worker retires its wait' => [false, null, false];
        yield 'the later ticket replaces the earlier one' => [false, ConnectionOrderResult::Absent, true];
    }

    /**
     * Two requests for the same guest share the visit while its write is waiting for room.
     *
     * @param bool $closeBeforeConfirmation Whether the fixture closes the socket before applying its receipt
     * @param ?ConnectionOrderResult $receipt Family outcome, or null when the worker retires it
     * @param bool $replaceTicket Whether the second frame carries a newer ticket
     */
    #[DataProvider('mergedGuestVisit')]
    public function testMergedGuestRepliesWaitForTheSameGroupConfirmation(
        bool $closeBeforeConfirmation, ?ConnectionOrderResult $receipt, bool $replaceTicket,
    ): void {
        $token = SessionToken::mint();
        $guest = Hilos::$db->sessions->actions->createAnonymous($token);
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, null, $token);
        try {
            $this->withSessionWorker($this->agent, [self::ACCEPT_KEY], function (ChatWorkerManager $worker, string $agentId) use (
                $guest, $token, $closeBeforeConfirmation, $receipt, $replaceTicket,
            ): void {
                $this->drainSignals();
                $this->fillSessionWorkerOrdinaryQueue($agentId);
                $deliver = fn (SessionStateSignalData $frame) =>
                    $this->sendWorkerSignal($worker, $agentId, HilosSignalConstants::HILOS_SESSION_STATE, new AgentSignalData($frame));
                $first = new SessionStateSignalData($token, $guest->id, null, [self::ACCEPT_KEY],
                    rotationTicket: 'first-ticket', requestId: 'first', action: HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED);
                $deliver($first);
                $deliver(new SessionStateSignalData($token, $guest->id, null, [self::ACCEPT_KEY],
                    rotationTicket: $replaceTicket ? 'second-ticket' : null,
                    requestId: 'second', action: HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED));
                if ($replaceTicket) {
                    $deliver($first);
                }
                self::assertNull(Hilos::$rt->connections[self::ACCEPT_KEY]->sessionId);

                RtOrdinaryAdmission::consumeBy(null);
                RtOrdinaryAdmission::handOnCommitted();
                $tick = new ReflectionMethod(WorkerManager::class, 'tickAgents');
                $tick->invoke($worker);
                $tick->invoke($worker);
                self::assertSame($guest->id, Hilos::$rt->connections[self::ACCEPT_KEY]->sessionId);

                $orders = [];
                $effects = $this->takeGuestEffects($orders);
                self::assertCount(1, $orders);
                self::assertSame([ChatSignalConstants::HANDSHAKE_RESPONSE], $effects);

                if ($closeBeforeConfirmation) {
                    $this->sendWorkerSignal($worker, $agentId, SignalTypeConstants::CONNECTION_CLOSE, new WebSocketCloseSignalDTO(self::ACCEPT_KEY),
                        SignalTypeConstants::CONNECTION_CLOSE, SignalSource::WEBSOCKET);
                    $tick->invoke($worker);
                    self::assertFalse(isset(Hilos::$rt->connections[self::ACCEPT_KEY]));
                    $this->assertNoSessionStateWork($worker, $agentId);
                }

                if ($receipt === null) {
                    $orders[0]->socketReplies->retire();
                    $orders = [];
                } else {
                    ($orders[0]->complete)($receipt, null);
                }
                $tick->invoke($worker);
                $expected = $replaceTicket ? [
                    SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, 'first',
                    'second-ticket', SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, 'second',
                ] : [
                    'first-ticket', SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, 'first',
                    SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, 'second',
                ];
                self::assertSame($closeBeforeConfirmation || $receipt === null ? [] : $expected, $this->takeGuestEffects($orders));
                $tick->invoke($worker);
                self::assertSame([], $this->takeGuestEffects($orders));
                self::assertCount($receipt === null ? 0 : 1, $orders);
                $this->assertNoSessionStateWork($worker, $agentId);
            });
        } finally {
            $guest->actions->delete();
        }
    }

    /** A replay of an outstanding ticket leaves the latest session projection in place. */
    public function testThePendingTicketDoesNotReplaceAFreshProjection(): void
    {
        $token = SessionToken::mint();
        $guest = Hilos::$db->sessions->actions->createAnonymous($token);
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, null, $token);
        try {
            $this->withSessionWorker($this->agent, [self::ACCEPT_KEY], function (ChatWorkerManager $worker, string $agentId) use (
                $guest, $token,
            ): void {
                $this->drainSignals();
                $this->fillSessionWorkerOrdinaryQueue($agentId);
                $deliver = fn (SessionStateSignalData $frame) =>
                    $this->sendWorkerSignal($worker, $agentId, HilosSignalConstants::HILOS_SESSION_STATE, new AgentSignalData($frame));
                $original = new SessionStateSignalData($token, $guest->id, null, [self::ACCEPT_KEY], rotationTicket: 'guest-ticket');
                $deliver($original);
                $deliver(new SessionStateSignalData($token, $guest->id, null, [self::ACCEPT_KEY], pendingAck: SessionAck::SIGNED_IN));
                $deliver($original);
                self::assertNull(Hilos::$rt->connections[self::ACCEPT_KEY]->sessionId);

                RtOrdinaryAdmission::consumeBy(null);
                RtOrdinaryAdmission::handOnCommitted();
                $tick = new ReflectionMethod(WorkerManager::class, 'tickAgents');
                $tick->invoke($worker);
                $orders = [];
                $handshakes = [];
                self::assertSame([ChatSignalConstants::HANDSHAKE_RESPONSE], $this->takeGuestEffects($orders, $handshakes));
                self::assertCount(1, $handshakes);
                self::assertSame(SessionAck::SIGNED_IN, $handshakes[0]->pendingAck);

                $deliver($original);
                self::assertSame([], $this->takeGuestEffects($orders));
                self::assertCount(1, $orders);
                ($orders[0]->complete)(ConnectionOrderResult::Absent, null);
                $tick->invoke($worker);
                self::assertSame([
                    'guest-ticket', SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS,
                ], $this->takeGuestEffects($orders));
                self::assertCount(1, $orders);
                $this->assertNoSessionStateWork($worker, $agentId);
            });
        } finally {
            $guest->actions->delete();
        }
    }

    /** @return iterable<string, array{bool, bool, bool}> Socket turn, closure and whether the visit uses a newer frame */
    public static function sessionEffectExit(): iterable
    {
        yield 'live shared visit, direct' => [false, false, true];
        yield 'closed shared visit, direct' => [false, true, true];
        yield 'live shared visit, delayed' => [true, false, true];
        yield 'closed shared visit, delayed' => [true, true, true];
        yield 'live original visit, delayed' => [true, false, false];
        yield 'closed original visit, delayed' => [true, true, false];
    }

    /**
     * @param bool $delay Whether the worker's RT stream holds the turn of the socket
     * @param bool $close Whether the tab closes before the addressed frames leave
     * @param bool $share Whether a newer projection supplies the actual handshake
     */
    #[DataProvider('sessionEffectExit')]
    public function testTheWorkerWritesConfirmedSessionEffectsForTheLiveVisit(bool $delay, bool $close, bool $share): void
    {
        $token = SessionToken::mint();
        $guest = Hilos::$db->sessions->actions->createAnonymous($token);
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, null, $token);
        try {
            $this->withSessionWorker($this->agent, [self::ACCEPT_KEY], function (ChatWorkerManager $worker, string $agentId) use (
                $guest, $token, $delay, $close, $share,
            ): void {
                $this->drainSignals();
                $this->fillSessionWorkerOrdinaryQueue($agentId);
                $deliver = fn (SessionStateSignalData $frame) =>
                    $this->sendWorkerSignal($worker, $agentId, HilosSignalConstants::HILOS_SESSION_STATE, new AgentSignalData($frame));
                $ticket = 'confirmed-ticket';
                $request = 'confirmed-request';
                $action = HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED;
                $outcome = ['cleared' => true];
                $deliver(new SessionStateSignalData($token, $guest->id, null, [self::ACCEPT_KEY],
                    rotationTicket: $ticket, requestId: $request, action: $action, outcome: $outcome));
                if ($share) {
                    $deliver(new SessionStateSignalData($token, $guest->id, null, [self::ACCEPT_KEY], pendingAck: SessionAck::SIGNED_IN));
                }

                RtOrdinaryAdmission::consumeBy(null);
                RtOrdinaryAdmission::handOnCommitted();
                $tick = new ReflectionMethod(WorkerManager::class, 'tickAgents');
                $tick->invoke($worker);
                $this->confirmGuestSessionHandshakes(self::ACCEPT_KEY);
                $tick->invoke($worker);
                $this->assertNoPendingSessionStates($worker, $agentId);

                $client = new SessionEffectIpcRecorder();
                new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($worker, $client);
                $hold = $delay;
                $stream = new RtSyncStreamChannel(
                    static fn () => null,
                    static fn () => null,
                    hasWriteSlot: static function () use (&$hold): bool {
                        return !$hold;
                    },
                );
                new ReflectionProperty(WorkerManager::class, 'rtSyncStream')->setValue($worker, $stream);
                $dispatch = new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon');
                if ($delay) {
                    $dispatch->invoke($worker);
                    self::assertSame([], $client->effects);
                    self::assertContains(3, new ReflectionProperty(WorkerManager::class, 'waitingInTurn')->getValue($worker));
                }
                if ($close) {
                    $this->sendWorkerSignal($worker, $agentId, SignalTypeConstants::CONNECTION_CLOSE, new WebSocketCloseSignalDTO(self::ACCEPT_KEY),
                        SignalTypeConstants::CONNECTION_CLOSE, SignalSource::WEBSOCKET);
                    self::assertNull(Hilos::$rt->connections[self::ACCEPT_KEY]);
                }
                if (!$delay) {
                    $dispatch->invoke($worker);
                    self::assertSame([], new ReflectionProperty(WorkerManager::class, 'waitingInTurn')->getValue($worker));
                }
                $hold = false;
                while ($stream->pump(new RtWorkBudget())) {
                }

                $expected = $close ? [[SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, [self::ACCEPT_KEY]]] : [
                    [ChatSignalConstants::HANDSHAKE_RESPONSE, self::ACCEPT_KEY, $share ? SessionAck::SIGNED_IN : null],
                    [HilosSignalConstants::HILOS_SESSION_ROTATE, self::ACCEPT_KEY, $ticket],
                    [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, [self::ACCEPT_KEY]],
                    [SignalConstants::ACTION_SUCCESS, self::ACCEPT_KEY, $action, $request, $outcome],
                ];
                if ($share) {
                    $expected[] = [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, [self::ACCEPT_KEY]];
                }
                self::assertSame($expected, $client->effects);
                $tick->invoke($worker);
                $this->assertNoLeavingSessionReplies($worker, $agentId);
                $this->drainSignals();
            });
        } finally {
            $guest->actions->delete();
        }
    }

    /** @return iterable<string, array{bool}> Whether the initiating tab closes while its reply waits for the turn */
    public static function replyBehindAccessReassessment(): iterable
    {
        yield 'the initiating tab stays open' => [false];
        yield 'the initiating tab closes before the turn' => [true];
    }

    /**
     * The reply that ends a session frame leaves the worker behind the access reassessment of the same
     * frame, also when the identity of its tab left long ago and the reassessment waits for an RT write.
     *
     * @param bool $close Whether the initiating tab closes while its reply waits for the turn
     */
    #[DataProvider('replyBehindAccessReassessment')]
    public function testTheReplyLeavesTheWorkerBehindTheAccessReassessmentOfItsFrame(bool $close): void
    {
        $token = SessionToken::mint();
        $guest = Hilos::$db->sessions->actions->createAnonymous($token);
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, null, $token);
        Hilos::$rt->connections->actions->register(self::SIBLING_KEY, null, $token);
        try {
            $this->withSessionWorker($this->agent, [self::ACCEPT_KEY, self::SIBLING_KEY], function (
                ChatWorkerManager $worker, string $agentId,
            ) use ($guest, $token, $close): void {
                $this->drainSignals();
                $hold = false;
                [$client, $stream] = $this->recordSessionEffects($worker, $hold);
                $ticket = 'ordered-ticket';
                $request = 'ordered-request';
                $action = HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED;
                $outcome = ['cleared' => true];
                $this->sendWorkerSignal($worker, $agentId, HilosSignalConstants::HILOS_SESSION_STATE, new AgentSignalData(
                    new SessionStateSignalData($token, $guest->id, null, [self::ACCEPT_KEY],
                        rotationTicket: $ticket, requestId: $request, action: $action, outcome: $outcome),
                ));
                $this->letSessionEffectsLeave($worker, $stream);
                $this->deliverFamilyReceipt($worker, $client, self::ACCEPT_KEY);
                $tick = new ReflectionMethod(WorkerManager::class, 'tickAgents');
                $tick->invoke($worker);
                $this->letSessionEffectsLeave($worker, $stream);
                $identity = [ChatSignalConstants::HANDSHAKE_RESPONSE, self::ACCEPT_KEY, null];
                self::assertSame([$identity], $client->effects, 'The identity of the initiating tab is out; its frame waits for the sibling');

                $hold = true;
                $this->occupyRtStream($stream);
                $this->deliverFamilyReceipt($worker, $client, self::SIBLING_KEY);
                $tick->invoke($worker);
                $this->letSessionEffectsLeave($worker, $stream);
                $rotation = [HilosSignalConstants::HILOS_SESSION_ROTATE, self::ACCEPT_KEY, $ticket];
                self::assertSame([$identity, $rotation], $client->effects,
                    'Only the ticket leaves before the RT write: the reply waits behind the access reassessment of its frame');

                if ($close) {
                    $this->sendWorkerSignal($worker, $agentId, SignalTypeConstants::CONNECTION_CLOSE, new WebSocketCloseSignalDTO(self::ACCEPT_KEY),
                        SignalTypeConstants::CONNECTION_CLOSE, SignalSource::WEBSOCKET);
                    self::assertNull(Hilos::$rt->connections[self::ACCEPT_KEY]);
                }
                $hold = false;
                $this->letSessionEffectsLeave($worker, $stream);
                $expected = [
                    $identity,
                    $rotation,
                    [ChatSignalConstants::HANDSHAKE_RESPONSE, self::SIBLING_KEY, null],
                    [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, [self::ACCEPT_KEY]],
                ];
                if (!$close) {
                    $expected[] = [SignalConstants::ACTION_SUCCESS, self::ACCEPT_KEY, $action, $request, $outcome];
                }
                self::assertSame($expected, $client->effects);
                $tick->invoke($worker);
                $this->assertNoSessionStateWork($worker, $agentId);
                $this->drainSignals();
            });
        } finally {
            $guest->actions->delete();
        }
    }

    /**
     * A tab's limit of eight pending replies counts a reply until it has left the worker: while eight
     * wait behind an RT write the ninth request meets the refusal, and once they are out the tab has room.
     */
    public function testTheTabReplyLimitCountsRepliesUntilTheyLeaveTheWorker(): void
    {
        $token = SessionToken::mint();
        $guest = Hilos::$db->sessions->actions->createAnonymous($token);
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, null, $token);
        try {
            $this->withSessionWorker($this->agent, [self::ACCEPT_KEY], function (ChatWorkerManager $worker, string $agentId) use (
                $guest, $token,
            ): void {
                $this->drainSignals();
                $hold = false;
                [$client, $stream] = $this->recordSessionEffects($worker, $hold);
                $this->fillSessionWorkerOrdinaryQueue($agentId);
                $action = HilosSignalConstants::HILOS_DISMISS_ACCOUNT_BLOCKED;
                $ask = fn (string $requestId) => $this->sendWorkerSignal($worker, $agentId, HilosSignalConstants::HILOS_SESSION_STATE,
                    new AgentSignalData(new SessionStateSignalData($token, $guest->id, null, [self::ACCEPT_KEY],
                        requestId: $requestId, action: $action)));
                $waiting = ['first', 'second', 'third', 'fourth', 'fifth', 'sixth', 'seventh', 'eighth'];
                foreach ($waiting as $requestId) {
                    $ask($requestId);
                }
                RtOrdinaryAdmission::consumeBy(null);
                RtOrdinaryAdmission::handOnCommitted();
                $tick = new ReflectionMethod(WorkerManager::class, 'tickAgents');
                $tick->invoke($worker);
                $this->letSessionEffectsLeave($worker, $stream);

                $hold = true;
                $this->occupyRtStream($stream);
                $this->deliverFamilyReceipt($worker, $client, self::ACCEPT_KEY);
                $tick->invoke($worker);
                $this->letSessionEffectsLeave($worker, $stream);
                self::assertSame([], $client->effects, 'The identity and the eight replies behind it wait for the RT write');
                self::assertContains(9, new ReflectionProperty(WorkerManager::class, 'waitingInTurn')->getValue($worker));

                $ask('ninth');
                $this->letSessionEffectsLeave($worker, $stream);
                $hold = false;
                $this->letSessionEffectsLeave($worker, $stream);
                $expected = [[ChatSignalConstants::HANDSHAKE_RESPONSE, self::ACCEPT_KEY, null]];
                foreach ($waiting as $requestId) {
                    $expected[] = [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, [self::ACCEPT_KEY]];
                    $expected[] = [SignalConstants::ACTION_SUCCESS, self::ACCEPT_KEY, $action, $requestId, null];
                }
                $expected[] = [
                    SignalConstants::ACTION_ERROR, self::ACCEPT_KEY, $action, 'ninth',
                    "Too many requests in this tab. We couldn't confirm the result.",
                ];
                self::assertSame($expected, $client->effects,
                    'The eight replies leave in order, and the ninth request met the refusal while they waited');

                // The refused frame still restated the identity; its own handshake ends before the next request.
                $this->deliverFamilyReceipt($worker, $client, self::ACCEPT_KEY);
                $tick->invoke($worker);
                $this->letSessionEffectsLeave($worker, $stream);
                $ask('tenth');
                $this->letSessionEffectsLeave($worker, $stream);
                $this->deliverFamilyReceipt($worker, $client, self::ACCEPT_KEY);
                $tick->invoke($worker);
                $this->letSessionEffectsLeave($worker, $stream);
                self::assertSame([
                    [ChatSignalConstants::HANDSHAKE_RESPONSE, self::ACCEPT_KEY, null],
                    [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, [self::ACCEPT_KEY]],
                    [ChatSignalConstants::HANDSHAKE_RESPONSE, self::ACCEPT_KEY, null],
                    [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, [self::ACCEPT_KEY]],
                    [SignalConstants::ACTION_SUCCESS, self::ACCEPT_KEY, $action, 'tenth', null],
                ], array_slice($client->effects, count($expected)), 'Once the eight replies are out, the tab has room for a request again');
                $tick->invoke($worker);
                $this->assertNoSessionStateWork($worker, $agentId);
                $this->drainSignals();
            });
        } finally {
            $guest->actions->delete();
        }
    }

    /**
     * Puts the recording IPC and an RT stream with a held writer under the worker.
     *
     * @param ChatWorkerManager $worker Worker of the session owner
     * @param bool $hold Whether the stream's writer has no slot; the case lowers it to let the turn pass
     * @return array{SessionEffectIpcRecorder, RtSyncStreamChannel} IPC boundary and the worker's RT stream
     */
    private function recordSessionEffects(ChatWorkerManager $worker, bool &$hold): array
    {
        $client = new SessionEffectIpcRecorder();
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($worker, $client);
        $stream = new RtSyncStreamChannel(
            static fn () => null,
            static fn () => null,
            hasWriteSlot: static function () use (&$hold): bool {
                return !$hold;
            },
        );
        new ReflectionProperty(WorkerManager::class, 'rtSyncStream')->setValue($worker, $stream);

        return [$client, $stream];
    }

    /** Leaves an RT write of this worker on the stream: a frame that goes in the stream's turn waits behind it. */
    private function occupyRtStream(RtSyncStreamChannel $stream): void
    {
        $stream->send(new RtSyncCreatedSignalData(ChatRtContext::connections, 'session-frame-bystander', ['acceptKey' => 'session-frame-bystander']));
    }

    /** Hands the worker's queued frames to its IPC and lets the RT stream write what its writer has a slot for. */
    private function letSessionEffectsLeave(ChatWorkerManager $worker, RtSyncStreamChannel $stream): void
    {
        new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon')->invoke($worker);
        while ($stream->pump(new RtWorkBudget())) {
        }
    }

    /** Delivers the master's receipt for the oldest family order the guest handshake of one socket waits for. */
    private function deliverFamilyReceipt(ChatWorkerManager $worker, SessionEffectIpcRecorder $client, string $acceptKey): void
    {
        self::assertNotEmpty($client->familyAttempts[$acceptKey] ?? []);
        $worker->handleDaemonMessage(new GroupOperationResultDTO(array_shift($client->familyAttempts[$acceptKey]), ConnectionOrderResult::Absent));
    }

    /**
     * @param list<GroupOperationDispatch> $orders Export family changes held by the fixture
     * @param ?list<HandshakeResponseSignalData> $handshakes Response payloads when their projection is under test
     * @return list<string> Handshakes, tickets, reassessments and replies in queue order
     */
    private function takeGuestEffects(array &$orders, ?array &$handshakes = null): array
    {
        $effects = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            if ($signal instanceof GroupOperationDispatch && $signal->acceptKey === self::ACCEPT_KEY) {
                $orders[] = $signal;
            } elseif ($name === SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS) {
                $effects[] = $name;
            } elseif ($signal->data instanceof WebSocketSignalData && $signal->data->targetAcceptKey === self::ACCEPT_KEY) {
                if ($handshakes !== null && $signal->data->data instanceof HandshakeResponseSignalData) {
                    $handshakes[] = $signal->data->data;
                }
                $effects[] = match (true) {
                    $signal->data->data instanceof SessionRotateSignalData => $signal->data->data->ticket,
                    $signal->data->data instanceof PageActionSuccessSignalData => $signal->data->data->requestId,
                    default => $name,
                };
            }
        }

        return $effects;
    }

    public function testAnEligibleSiblingCannotAnswerForTheFilteredInitiator(): void
    {
        $older = Hilos::$db->sessions->findByToken(self::SESSION_TOKEN);
        $newer = $this->openModerationSession($this->userId);
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, $this->userId, $newer->token, $newer->id);
        Hilos::$rt->connections->actions->register('sibling', $this->userId, $older->token, $older->id);
        $this->drainSignals();

        $this->deliverChatSignal($this->agent, HilosSignalConstants::HILOS_SESSION_STATE,
            new SessionStateSignalData(
                $older->token, $older->id, $this->userId, [self::ACCEPT_KEY],
                rotationTicket: 'rotation-ticket', requestId: 'old-request', action: 'sign-out',
            ));

        $browserSignals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof WebSocketSignalData) {
                $browserSignals[] = [$signal->signalName->getName(), $signal->data->targetAcceptKey];
            }
        }
        self::assertSame([[ChatSignalConstants::HANDSHAKE_RESPONSE, 'sibling']], $browserSignals);
        self::assertSame($newer->id, Hilos::$rt->connections[self::ACCEPT_KEY]->sessionId);
        $newer->actions->delete();
    }

    /** @return AgentSignalData The library's real restatement of the only mirrored connection */
    private function restateSession(): AgentSignalData
    {
        $library = $this->sessionsLibrary();
        $this->underAgent($library, fn () => $library->onSignalAgent(
            new AgentSignalData(new UserSessionsRestateSignalData($this->userId)),
            'users',
            HilosSignalConstants::HILOS_USER_SESSIONS_RESTATE,
        ));

        return $this->takeStateFrame();
    }

    /** @return AgentSignalData The only state frame on the drained queue, which names the case's socket alone */
    private function takeStateFrame(): AgentSignalData
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof AgentSignalData && $signal->data->data instanceof SessionStateSignalData) {
                $frames[] = $signal->data;
            }
        }
        self::assertCount(1, $frames);
        self::assertSame([self::ACCEPT_KEY], $frames[0]->data->acceptKeys);

        return $frames[0];
    }

    /**
     * Delivers a frame that names a socket without a row, whose close Chat has not seen.
     *
     * @param AgentSignalData $frame Library frame naming the case's socket
     * @param bool $fullOrdinary Whether the ordinary RT queue has no room when the frame arrives
     */
    private function assertFrameForASocketWithoutRowRegistersNobody(AgentSignalData $frame, bool $fullOrdinary): void
    {
        $this->withSessionWorker(
            $this->agent,
            [self::ACCEPT_KEY],
            function (ChatWorkerManager $worker, string $agentId) use ($frame, $fullOrdinary): void {
                self::assertFalse(isset(Hilos::$rt->connections[self::ACCEPT_KEY]));
                $this->drainSignals();
                if ($fullOrdinary) {
                    $this->fillSessionWorkerOrdinaryQueue($agentId);
                }
                $this->assertFrameLeavesNoRow($worker, $agentId, $frame);
            },
        );
    }

    /**
     * Closes the socket at the chat agent, then delivers the frame that names it, and the same frame once more.
     *
     * @param AgentSignalData $frame Library frame that was still on its way when the socket closed
     */
    private function assertFrameBehindTheCloseRegistersNobody(AgentSignalData $frame): void
    {
        $this->withSessionWorker(
            $this->agent,
            [self::ACCEPT_KEY],
            function (ChatWorkerManager $worker, string $agentId) use ($frame): void {
                $this->sendWorkerSignal($worker, $agentId, SignalTypeConstants::CONNECTION_CLOSE, new WebSocketCloseSignalDTO(self::ACCEPT_KEY),
                    SignalTypeConstants::CONNECTION_CLOSE, SignalSource::WEBSOCKET);
                self::assertFalse(isset(Hilos::$rt->connections[self::ACCEPT_KEY]));
                $this->drainSignals();

                $this->assertFrameLeavesNoRow($worker, $agentId, $frame);
                $this->assertFrameLeavesNoRow($worker, $agentId, $frame);
            },
        );
    }

    /** Delivers the frame and lets the worker tick twice: no row, no handshake response and no unfinished work remain. */
    private function assertFrameLeavesNoRow(ChatWorkerManager $worker, string $agentId, AgentSignalData $frame): void
    {
        $this->sendWorkerSignal($worker, $agentId, HilosSignalConstants::HILOS_SESSION_STATE, $frame);
        self::assertFalse(isset(Hilos::$rt->connections[self::ACCEPT_KEY]));

        RtOrdinaryAdmission::consumeBy(null);
        RtOrdinaryAdmission::handOnCommitted();
        $tick = new ReflectionMethod(WorkerManager::class, 'tickAgents');
        $tick->invoke($worker);
        $tick->invoke($worker);

        self::assertFalse(isset(Hilos::$rt->connections[self::ACCEPT_KEY]));
        self::assertNull($this->lastHandshakeResponseFor(self::ACCEPT_KEY));
        $this->assertNoSessionStateWork($worker, $agentId);
    }

    /** The agent holds nothing of any frame: no unfinished state, and no reply still on its way out of the worker. */
    private function assertNoSessionStateWork(ChatWorkerManager $worker, string $agentId): void
    {
        $this->assertNoPendingSessionStates($worker, $agentId);
        $this->assertNoLeavingSessionReplies($worker, $agentId);
    }

    /** The agent has finished every frame; the effects it queued may still be in the worker. */
    private function assertNoPendingSessionStates(ChatWorkerManager $worker, string $agentId): void
    {
        $this->assertSessionStateQueuesEmpty(
            $worker, $agentId, ['sessionStateTargets', 'sessionStateReplies', 'sessionStateInitiators', 'sessionStateTickets'],
        );
    }

    /** The agent keeps no reference to a reply that has yet to leave the worker; a departed one is dropped on its next tick. */
    private function assertNoLeavingSessionReplies(ChatWorkerManager $worker, string $agentId): void
    {
        $this->assertSessionStateQueuesEmpty($worker, $agentId, ['sessionStateLeavingReplies']);
    }

    /**
     * @param ChatWorkerManager $worker Worker of the session owner
     * @param string $agentId Session owner's agent id
     * @param list<string> $properties Private queues of the shared owner expected to be empty
     */
    private function assertSessionStateQueuesEmpty(ChatWorkerManager $worker, string $agentId, array $properties): void
    {
        $manager = new ReflectionProperty(WorkerManager::class, 'agentManager')->getValue($worker);
        $owner = $manager->getAgent($agentId);
        self::assertInstanceOf(ChatAgent::class, $owner);
        foreach ($properties as $property) {
            self::assertSame([], new ReflectionProperty(AbstractSessionConnectionsAgent::class, $property)->getValue($owner), $property);
        }
    }
}

/** Records session effects from the worker's IPC serialization boundary. */
final class SessionEffectIpcRecorder extends WorkerDaemonClient
{
    /** @var list<list<mixed>> Restored session effects in the order written */
    public array $effects = [];

    /** @var array<string, list<string>> Family orders awaiting the master's receipt, by socket */
    public array $familyAttempts = [];

    public function __construct()
    {
    }

    public function isConnected(): bool
    {
        return true;
    }

    /**
     * @param string $requestId Request id of the family order
     * @param WorkerGroupWait $wait Continuation of the worker that asked
     * @return bool Whether this IPC took the request
     */
    public function awaitGroupAttempt(string $requestId, WorkerGroupWait $wait): bool
    {
        $taken = parent::awaitGroupAttempt($requestId, $wait);
        if ($taken) {
            $this->familyAttempts[$wait->acceptKey][] = $requestId;
        }

        return $taken;
    }

    /** @param WorkerDTO|array<string, mixed> $data Frame written by the worker */
    public function send(WorkerDTO|array $data): void
    {
        if ($data instanceof WorkerPageAccessReassessConnectionsMessageDTO) {
            $frame = WorkerDTO::factoryWorkerDTO(self::encodeLine($data));
            ChatSessionFrameWithoutSocketTest::assertInstanceOf(WorkerPageAccessReassessConnectionsMessageDTO::class, $frame);
            $this->effects[] = [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, $frame->acceptKeys];
        } elseif ($data instanceof WorkerAgentMessageDTO && $data->signal->data instanceof WebSocketSignalData) {
            $frame = WorkerDTO::factoryWorkerDTO(self::encodeLine($data));
            ChatSessionFrameWithoutSocketTest::assertInstanceOf(WorkerAgentMessageDTO::class, $frame);
            $envelope = $frame->signal->data;
            ChatSessionFrameWithoutSocketTest::assertInstanceOf(WebSocketSignalData::class, $envelope);
            $payload = $envelope->data;
            $this->effects[] = [$frame->signal->signalName->getName(), $envelope->targetAcceptKey, ...match (true) {
                $payload instanceof HandshakeResponseSignalData => [$payload->pendingAck],
                $payload instanceof SessionRotateSignalData => [$payload->ticket],
                $payload instanceof PageActionSuccessSignalData => [$payload->action, $payload->requestId, $payload->reply],
                $payload instanceof PageActionErrorSignalData => [$payload->action, $payload->requestId, $payload->reason],
                default => [],
            }];
        }
    }
}
