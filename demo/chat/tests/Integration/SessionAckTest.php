<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Constants\ChatSignalConstants;
use Demo\Chat\Constants\PageConstants;
use Demo\Chat\Core\Daemon\ChatWorkerManager;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Hilos\Auth\Library\DTO\CompletePasswordResetActionDTO;
use Hilos\Auth\Library\DTO\ConfirmPasswordResetActionDTO;
use Hilos\Auth\Library\DTO\CompleteRegistrationActionDTO;
use Hilos\Auth\Library\DTO\ConfirmRegisterActionDTO;
use Hilos\Auth\Library\DTO\RegisterActionDTO;
use Hilos\Auth\Library\DTO\RequestPasswordResetActionDTO;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Auth\Session\AbstractSessionConnectionsAgent;
use Hilos\Auth\Session\DTO\DismissSessionAckActionDTO;
use Hilos\Auth\Session\DTO\LogoutActionDTO;
use Hilos\Auth\Session\DTO\SessionRotateSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\SessionAck;
use Hilos\Auth\Session\SessionStateApplication;
use Hilos\Auth\Session\SessionStateTarget;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Collection\UserVerifications as ObjectUserVerifications;
use Hilos\Database\SqlParam;
use Hilos\Database\SqlParamCollection;
use Hilos\Database\Verification\VerificationType;
use Hilos\HilosException;
use Hilos\Legal\LegalConsentProjector;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\View\Item\HilosSessionRotation;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketHandshakeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Utils\Helpers\RandomHelper;
use Hilos\Runtime\State\Item\RecoveryWaiter as StateRecoveryWaiter;
use Hilos\Runtime\State\Item\HilosCodeSendAttempt as StateHilosCodeSendAttempt;
use Hilos\Runtime\State\Item\RegistrationWaiter as StateRegistrationWaiter;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Integration tests for the success ack an auth flow leaves behind (HIL-422, HIL-875).
 *
 * What is under test is WHOSE the mark is and how it goes away, not what it says: the copy
 * belongs to the views. The owner is the SESSION (HIL-875), one field on its row, and every
 * question below is that answer read out in a different place. Who gets it - every live
 * socket of the session that finished the flow, and nobody else, including a browser that
 * was waiting on the same address and lost it. When it goes away - when the person says so,
 * for the whole session at once, so the second tab does not ask again; and when the session
 * loses its person, because the sentence is about an account it no longer has.
 *
 * It used to be the CONNECTION's, and the three cases that ended badly are all here: the
 * logout that restated a standing mark, the dismiss addressed to a token the login had
 * rotated away, and the socket that came back from a rotation carrying a mark the ticket had
 * rescued (HIL-423, HIL-649). The price of the move is here too, and it is a case rather
 * than a caveat: a reload is now owed what the session owes, where before the mark died with
 * the socket.
 *
 * Confirmation codes are only mailed, so the cases seed a known-code challenge the
 * same way the register and reset suites do.
 *
 * Requires test DB to be reset before run (composer run test:db-reset).
 */
final class SessionAckTest extends IntegrationTestCase
{
    use ChatModerationFixture;

    private const string TEST_AGENT_ID = 'test-agent';
    private const string PASSWORD = 'correct horse battery';
    private const string OLD_PASSWORD = 'old sun garden lamp';
    private const string NEW_PASSWORD = 'new moon garden lamp';
    private const string CODE = '424242';
    private const int TTL_SECONDS = 900;

    /**
     * A confirmed registration marks the session that earned it and no other.
     *
     * The near edge of the whole mechanism. The frame names the socket that logged in and no
     * other, because the session's remaining tabs are exactly the ones the rotation is
     * dropping (HIL-582) - but what is WRITTEN is the session row, so those tabs are answered
     * by it when they come back, and the cases below are that answer read out in each place
     * it has to arrive. The rotation itself carries the token and the keys to drop and
     * nothing about the person (HIL-875).
     *
     * @throws HilosException When setup or registration handling fails
     */
    public function testFinishingARegistrationMarksTheSessionThatEarnedItAndNoOther(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $token = $this->openSession($agent, 'ack-tab-a');
        $this->openSession($agent, 'ack-tab-b', $token);
        $this->openSession($agent, 'ack-stranger');

        try {
            $this->register($agent, 'ack-tab-a', $email);
            $this->seedRegisterCode($email);
            $this->confirm($agent, 'ack-tab-a', $email, self::CODE);

            $this->assertSame(SessionAck::REGISTERED, $this->sessionAckOf('ack-tab-a'));

            $rotation = $this->announcedRotation();
            $this->assertContains(
                'ack-tab-b',
                $rotation->acceptKeysToDrop,
                'The other tab of the same browser is dropped by the rotation, to come back on the new token',
            );

            $this->assertNull($this->sessionAckOf('ack-stranger'), 'Nobody else hears about it');
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * A reloaded tab is owed what the session owes — the price of the move, said out loud.
     *
     * This case used to assert the opposite, and the change is the decision rather than a
     * consequence of it (HIL-875). The mark was ephemeral because it lived on the socket: a
     * reload killed the last row that carried it and the sentence went with it. Now it is a
     * field of the session, so the person who reloads mid-flow is still told what happened -
     * an unread "your account is ready" is better finished than lost - and what ends the
     * mark is the person saying so, the session losing its identity, or the row expiring.
     *
     * @throws HilosException When setup or registration handling fails
     */
    public function testAReloadedTabIsStillOwedWhatTheSessionOwes(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $this->openSession($agent, 'ack-reload-old');

        try {
            $this->register($agent, 'ack-reload-old', $email);
            $this->seedRegisterCode($email);
            $this->confirm($agent, 'ack-reload-old', $email, self::CODE);
            $this->assertSame(SessionAck::REGISTERED, $this->sessionAckOf('ack-reload-old'));

            // The reload: the same durable session comes back on a new socket, and the tab
            // that stood on the panel is gone. Nothing was said to it, so the session still
            // owes the sentence and hands it to whichever socket asks next.
            $liveToken = (string)Hilos::$rt->connections['ack-reload-old']?->sessionToken;
            Hilos::$rt->connections['ack-reload-old']?->actions->unregister();
            $this->drainHandshakeResponses();
            $this->openSession($agent, 'ack-reload-new', $liveToken);

            $this->assertSame(SessionAck::REGISTERED, $this->sessionAckOf('ack-reload-new'));
            $this->assertNotNull(Hilos::$rt->connections['ack-reload-new']?->userId);
            $this->assertSame(
                SessionAck::REGISTERED,
                $this->drainHandshakeResponses()['ack-reload-new']?->pendingAck,
                'And it is stated to the reloaded tab, not merely left written on the row',
            );
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * The socket a login's rotation sends the browser back on is owed what the session owes.
     *
     * Same observable ending as before, reached by one mechanism instead of two (HIL-875).
     * The ticket used to carry the mark, because the login ENDS the connection it was written
     * on and the sentence would otherwise die one frame before it could be read (HIL-423).
     * The rotation renames the session rather than replacing it, so the row that owes the
     * sentence is untouched by the change, and the replacement socket reads it like any
     * other socket of that session.
     *
     * @throws HilosException When setup or registration handling fails
     */
    public function testTheSocketARotationSendsTheBrowserBackOnIsOwedWhatTheSessionOwes(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $this->openSession($agent, 'ack-rotate-old');

        try {
            $this->register($agent, 'ack-rotate-old', $email);
            $this->seedRegisterCode($email);
            $this->confirm($agent, 'ack-rotate-old', $email, self::CODE);

            // The mark waits on the session while the browser is between sockets; the
            // rotation only says which token it will answer to next.
            $rotation = $this->announcedRotation();
            $this->drainHandshakeResponses();

            // What the master hands the worker once the ticket is traded: the rotated token,
            // and nothing else about the person.
            $this->openSession($agent, 'ack-rotate-new', $rotation->sessionToken);

            $this->assertSame(SessionAck::REGISTERED, $this->sessionAckOf('ack-rotate-new'));
            $this->assertNotNull(Hilos::$rt->connections['ack-rotate-new']?->userId);
            // Stated in the response as well as written to the row: the surface draws from
            // the handshake, and a row nobody published is a mark nobody sees.
            $this->assertSame(
                SessionAck::REGISTERED,
                $this->drainHandshakeResponses()['ack-rotate-new']?->pendingAck,
            );
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * A tab the sign-in dropped is owed the sentence when it comes back (HIL-649).
     *
     * The defect this case was written for, in its registration half. Tab A types the code;
     * the rotation that signs the browser in drops tab B, which reconnects on the cookie the
     * initiator's trade installed and holding no ticket of its own - only the initiator ever
     * gets one. Until now the frame that met it carried nothing, so the surface tab B had
     * drawn was wiped by the session coming up: the flow ended in it, and never said it had
     * succeeded. What answers it now is the session, which still owes the sentence as long as
     * any live socket of it does.
     *
     * @throws HilosException When setup or registration handling fails
     */
    public function testATabDroppedByARegistrationIsOwedTheSentenceWhenItComesBack(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $token = $this->openSession($agent, 'ack-back-a');
        $this->openSession($agent, 'ack-back-b', $token);

        try {
            $this->register($agent, 'ack-back-a', $email);
            $this->seedRegisterCode($email);
            $this->confirm($agent, 'ack-back-a', $email, self::CODE);

            // What the master does with the sockets the rotation named, and what the browser
            // does next: tab B is dropped and reopens on the token the session now answers to.
            $liveToken = (string)Hilos::$rt->connections['ack-back-a']?->sessionToken;
            Hilos::$rt->connections['ack-back-b']?->actions->unregister();
            $this->drainHandshakeResponses();
            $this->openSession($agent, 'ack-back-b-again', $liveToken);

            $this->assertSame(SessionAck::REGISTERED, $this->sessionAckOf('ack-back-b-again'));
            $this->assertNotNull(
                Hilos::$rt->connections['ack-back-b-again']?->userId,
                'It comes back into the account too, which is what made the empty screen so blank',
            );
            $this->assertSame(
                SessionAck::REGISTERED,
                $this->drainHandshakeResponses()['ack-back-b-again']?->pendingAck,
                'Stated in the frame the surface draws from, not only written on the row',
            );
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * The same for a saved password: the other tab of that browser is owed it too (HIL-649).
     *
     * The half of the defect it was first seen on. Recovery reaches the neighbouring tab by
     * two roads and they are not the same road: the converge frame moves a tab that is still
     * alive, and the mark answers the one the rotation dropped when it comes back. Only the
     * second survives the sign-in, which is why the case ends the tab rather than leaving it.
     *
     * @throws HilosException When setup or reset handling fails
     */
    public function testATabDroppedByAPasswordResetIsOwedTheSentenceWhenItComesBack(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $this->seedUserWithPassword($email);
        $token = $this->openSession($agent, 'ack-pw-back-a');
        $this->openSession($agent, 'ack-pw-back-b', $token);

        try {
            $this->requestReset($agent, 'ack-pw-back-a', $email);
            $this->seedResetCode($email);
            $this->confirmReset($agent, 'ack-pw-back-a', $email, self::CODE);
            $this->complete($agent, 'ack-pw-back-a', self::NEW_PASSWORD);

            $liveToken = (string)Hilos::$rt->connections['ack-pw-back-a']?->sessionToken;
            Hilos::$rt->connections['ack-pw-back-b']?->actions->unregister();
            $this->drainHandshakeResponses();
            $this->openSession($agent, 'ack-pw-back-b-again', $liveToken);

            $this->assertSame(SessionAck::PASSWORD_CHANGED, $this->sessionAckOf('ack-pw-back-b-again'));
            $this->assertSame(
                SessionAck::PASSWORD_CHANGED,
                $this->drainHandshakeResponses()['ack-pw-back-b-again']?->pendingAck,
            );
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * A browser that lost the address is neither signed in nor marked (HIL-608).
     *
     * The mark says "you are in, and here is how you got there", so a browser that got
     * nowhere must not carry one. It used to: the converge signed every session parked on
     * the address into the new account and marked it REGISTERED, which is the capture
     * itself wearing a friendly sentence.
     *
     * @throws HilosException When setup or registration handling fails
     */
    public function testALosingBrowserIsNeitherSignedInNorMarked(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $this->openSession($agent, 'ack-conv-first');
        $this->register($agent, 'ack-conv-first', $email);
        $this->openSession($agent, 'ack-conv-second');
        $this->register($agent, 'ack-conv-second', $email);

        try {
            $this->seedRegisterCode($email);
            $this->confirm($agent, 'ack-conv-first', $email, self::CODE);

            $this->assertNull(
                Hilos::$rt->connections['ack-conv-second']?->userId,
                'A browser that lost the address is signed into nothing',
            );
            $this->assertNull($this->sessionAckOf('ack-conv-second'), 'And is told nothing about an account it never got');
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * A saved password marks the session that saved it, and not the one still waiting.
     *
     * @throws HilosException When setup or reset handling fails
     */
    public function testSavingANewPasswordMarksOnlyTheSessionThatSavedIt(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $this->seedUserWithPassword($email);
        $this->openSession($agent, 'ack-reset-owner');
        $this->requestReset($agent, 'ack-reset-owner', $email);
        $this->openSession($agent, 'ack-reset-other');
        $this->requestReset($agent, 'ack-reset-other', $email);
        $this->seedResetCode($email);

        try {
            $this->confirmReset($agent, 'ack-reset-owner', $email, self::CODE);
            $this->confirmReset($agent, 'ack-reset-other', $email, self::CODE);

            ExecutionContext::setCurrentAcceptKey('ack-reset-owner');
            $this->complete($agent, 'ack-reset-owner', self::NEW_PASSWORD);

            $this->assertSame(SessionAck::PASSWORD_CHANGED, $this->sessionAckOf('ack-reset-owner'));
            $this->assertNull(
                $this->sessionAckOf('ack-reset-other'),
                'The device that was still waiting gets the inline line, not a panel',
            );
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * Dismissing clears the mark from every live socket of the session, twice over.
     *
     * @throws HilosException When setup or the dismiss action fails
     */
    public function testDismissingClearsTheMarkFromEveryLiveSocketAndRepeatsHarmlessly(): void
    {
        $agent = $this->bootAgent();
        $token = $this->openSession($agent, 'ack-dismiss-a');
        $this->openSession($agent, 'ack-dismiss-b', $token);
        $this->openSession($agent, 'ack-dismiss-stranger');

        try {
            // Put on the session the way a finished flow leaves it. The mark itself is
            // written by the sessions library and is not what this case is about - what is,
            // is that ONE press clears it for every tab.
            $this->sessionOf('ack-dismiss-a')?->actions->holdPendingAck(SessionAck::SIGNED_IN);
            $this->assertSame(SessionAck::SIGNED_IN, $this->sessionAckOf('ack-dismiss-a'));
            $this->assertSame(SessionAck::SIGNED_IN, $this->sessionAckOf('ack-dismiss-b'));

            $this->dismiss($agent, 'ack-dismiss-b');

            $this->assertNull($this->sessionAckOf('ack-dismiss-a'), 'Read once is read in every tab');
            $this->assertNull($this->sessionAckOf('ack-dismiss-b'));

            // The second press, or the second tab pressing at the same moment.
            $this->dismiss($agent, 'ack-dismiss-a');

            $this->assertNull($this->sessionAckOf('ack-dismiss-a'));
            $this->assertNull($this->sessionAckOf('ack-dismiss-stranger'));
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * A tracked dismiss answers only the connection that pressed while clearing the mark in every tab (HIL-1237).
     *
     * @throws HilosException When setup, dispatch, or frame delivery fails
     */
    public function testATrackedDismissAnswersOnlyThePressingSocketWhileClearingEverySocket(): void
    {
        $agent = $this->bootAgent();
        $token = $this->openSession($agent, 'ack-tracked-a');
        $this->openSession($agent, 'ack-tracked-b', $token);

        try {
            $this->sessionOf('ack-tracked-a')?->actions->holdPendingAck(SessionAck::SIGNED_IN);
            $this->assertSame(SessionAck::SIGNED_IN, $this->sessionAckOf('ack-tracked-a'));
            $this->assertSame(SessionAck::SIGNED_IN, $this->sessionAckOf('ack-tracked-b'));

            $library = $this->sessionsLibrary();
            $requestId = 'tracked-dismiss-req';
            $library->beginActionDispatch($requestId);
            try {
                $library->onAgentAction(
                    'ack-tracked-b',
                    HilosSignalConstants::HILOS_DISMISS_SESSION_ACK,
                    new DismissSessionAckActionDTO(),
                );
                $this->assertTrue($library->actionReplyDeferred(), 'The answer rides the state frame');
            } finally {
                $library->endActionDispatch();
            }

            $frames = [];
            $queuedSignals = [];
            while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
                $queuedSignals[] = $signal;
                $payload = $signal->data;
                if ($payload instanceof AgentSignalData && $payload->data instanceof SessionStateSignalData) {
                    $frames[] = $payload->data;
                }
            }
            foreach ($queuedSignals as $signal) {
                Hilos::$sr?->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
            }

            $this->assertCount(2, $frames);
            $answeredFrames = array_values(array_filter($frames, static fn (SessionStateSignalData $f): bool => $f->requestId !== null));
            $siblingFrames = array_values(array_filter($frames, static fn (SessionStateSignalData $f): bool => $f->requestId === null));

            $this->assertCount(1, $answeredFrames);
            $this->assertSame(['ack-tracked-b'], $answeredFrames[0]->acceptKeys);
            $this->assertSame(HilosSignalConstants::HILOS_DISMISS_SESSION_ACK, $answeredFrames[0]->action);
            $this->assertSame($requestId, $answeredFrames[0]->requestId);
            $this->assertNull($answeredFrames[0]->pendingAck);

            $this->assertCount(1, $siblingFrames);
            $this->assertSame(['ack-tracked-a'], $siblingFrames[0]->acceptKeys);
            $this->assertNull($siblingFrames[0]->requestId);
            $this->assertNull($siblingFrames[0]->action);
            $this->assertNull($siblingFrames[0]->pendingAck);

            $this->deliverLibraryFrames($agent);
            $this->confirmGuestSessionHandshakes('ack-tracked-a', 'ack-tracked-b');
            $agent->onTick();

            $successReplies = [];
            while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
                if ($signal->signalName->getName() !== SignalConstants::ACTION_SUCCESS) {
                    continue;
                }
                if (
                    $signal->data instanceof WebSocketSignalData
                    && $signal->data->data instanceof PageActionSuccessSignalData
                ) {
                    $successReplies[] = $signal->data;
                }
            }

            $this->assertCount(1, $successReplies);
            $this->assertSame('ack-tracked-b', $successReplies[0]->targetAcceptKey);
            $this->assertSame($requestId, $successReplies[0]->data->requestId);

            $this->assertNull($this->sessionAckOf('ack-tracked-a'));
            $this->assertNull($this->sessionAckOf('ack-tracked-b'));
        } finally {
            $this->cleanUp();
        }
    }

    /** @return iterable<string, array{bool}> Whether the first initiator closes while its answer is pending */
    public static function pendingDismissInitiator(): iterable
    {
        yield 'both tabs stay open' => [false];
        yield 'the earlier initiator closes' => [true];
    }

    #[DataProvider('pendingDismissInitiator')]
    public function testOverlappingDismissesKeepEachPendingAddressedReplyOnce(bool $closeFirst): void
    {
        $agent = $this->bootAgent();
        $first = 'ack-waiting-a';
        $second = 'ack-waiting-b';
        $token = $this->openSession($agent, $first);
        $this->openSession($agent, $second, $token);
        $backlogUser = (int)Hilos::$db->users->actions->createWithName('Session backlog author')->id;
        $backlogSession = $this->openModerationSession($backlogUser);
        $backlog = [];
        for ($index = 0; $index < 20; $index++) {
            $backlog[] = 'ack-backlog-' . $index;
            Hilos::$rt->connections->actions->register($backlog[$index], null, $backlogSession->token, $backlogSession->id);
        }

        try {
            $this->sessionOf($first)->actions->holdPendingAck(SessionAck::SIGNED_IN);
            $this->drainSignals();
            $this->withSessionWorker(
                $agent,
                [$first, $second, ...$backlog],
                function (ChatWorkerManager $worker, string $agentId) use ($first, $second, $backlog, $backlogSession, $closeFirst): void {
                    $deliver = fn (AgentSignalData $frame) =>
                        $this->sendWorkerSignal($worker, $agentId, HilosSignalConstants::HILOS_SESSION_STATE, $frame);
                    $this->fillSessionWorkerOrdinaryQueue($agentId);
                    $deliver(new AgentSignalData(new SessionStateSignalData(
                        $backlogSession->token, $backlogSession->id, $backlogSession->userId, $backlog,
                    )));

                    $effects = [];
                    [$untracked, $tracked] = $this->requestDismissFrames($first, 'dismiss-first', $effects);
                    $deliver($untracked);
                    $deliver($tracked);
                    $deliver($tracked);

                    [$untracked, $tracked] = $this->requestDismissFrames($second, 'dismiss-second', $effects);
                    $deliver($untracked);
                    $deliver($tracked);

                    if ($closeFirst) {
                        $this->sendWorkerSignal($worker, $agentId, SignalTypeConstants::CONNECTION_CLOSE, new WebSocketCloseSignalDTO($first),
                            SignalTypeConstants::CONNECTION_CLOSE, SignalSource::WEBSOCKET);
                    }
                    $this->collectDismissEffects($effects);
                    self::assertSame([], $effects);

                    RtOrdinaryAdmission::consumeBy(null);
                    RtOrdinaryAdmission::handOnCommitted();
                    $tick = new ReflectionMethod(WorkerManager::class, 'tickAgents');
                    for ($turn = 0; $turn < 4; $turn++) {
                        $tick->invoke($worker);
                        $this->confirmGuestSessionHandshakes($first, $second);
                    }

                    $this->collectDismissEffects($effects);
                    $dismissEffects = [];
                    foreach ($effects as $signal) {
                        $name = $signal->signalName->getName();
                        $data = $signal->data;
                        if ($data instanceof PageAccessReassessConnectionsSignalData) {
                            $dismissEffects[] = [$name, ...$data->acceptKeys];
                        } elseif ($data instanceof PageAccessReassessUserSignalData) {
                            self::assertSame($backlogSession->userId, $data->userId);
                        } elseif ($data->data instanceof PageActionSuccessSignalData || $data->data instanceof PageActionErrorSignalData) {
                            $dismissEffects[] = [$name, $data->targetAcceptKey, $data->data->requestId];
                        } elseif (in_array($data->targetAcceptKey, [$first, $second], true)) {
                            $dismissEffects[] = [$name, $data->targetAcceptKey];
                        }
                    }
                    $secondReply = [
                        [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, $second],
                        [SignalConstants::ACTION_SUCCESS, $second, 'dismiss-second'],
                    ];
                    self::assertSame($closeFirst ? [
                        [ChatSignalConstants::HANDSHAKE_RESPONSE, $second],
                        ...$secondReply,
                    ] : [
                        [ChatSignalConstants::HANDSHAKE_RESPONSE, $second],
                        [ChatSignalConstants::HANDSHAKE_RESPONSE, $first],
                        [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, $first],
                        [SignalConstants::ACTION_SUCCESS, $first, 'dismiss-first'],
                        ...$secondReply,
                    ], $dismissEffects);
                    if ($closeFirst) {
                        self::assertFalse(isset(Hilos::$rt->connections[$first]));
                    }
                },
            );
        } finally {
            $this->cleanUp();
            $this->forgetModerationSessions();
            Hilos::$db->users[$backlogUser]->actions->delete();
        }
    }

    /** A full tab still gets its state and ticket, while a second tab can finish its own action. */
    public function testSessionReplyBudgetIsLocalToEachTab(): void
    {
        $agent = $this->bootAgent();
        $first = 'ack-full-tab';
        $second = 'ack-independent-tab';
        $token = $this->openSession($agent, $first);
        $session = $this->sessionOf($first);
        Hilos::$rt->connections[$first]->actions->unregister();
        Hilos::$rt->connections->actions->register($first, null, $token);
        $userId = (int)Hilos::$db->users->actions->createWithName('Independent tab person')->id;
        $otherSession = $this->openModerationSession($userId);
        Hilos::$rt->connections->actions->register($second, $userId, $otherSession->token, $otherSession->id);
        try {
            $session->actions->holdPendingAck(SessionAck::SIGNED_IN);
            $this->withSessionWorker($agent, [$first, $second], function (ChatWorkerManager $worker, string $agentId) use (
                $first, $second, $token, $session, $otherSession,
            ): void {
                $this->drainSignals();
                $owner = new ReflectionProperty(WorkerManager::class, 'agentManager')->getValue($worker)->getAgent($agentId);
                self::assertInstanceOf(ChatAgent::class, $owner);
                $ids = $this->fillPendingSessionReplies($owner, $first, $token, $session->id);
                $this->fillSessionWorkerOrdinaryQueue($agentId);
                $deliver = fn (AgentSignalData $frame) =>
                    $this->sendWorkerSignal($worker, $agentId, HilosSignalConstants::HILOS_SESSION_STATE, $frame);
                $initiators = new ReflectionProperty(AbstractSessionConnectionsAgent::class, 'sessionStateInitiators');
                $replies = new ReflectionProperty(AbstractSessionConnectionsAgent::class, 'sessionStateReplies');
                $targets = new ReflectionProperty(AbstractSessionConnectionsAgent::class, 'sessionStateTargets');
                $eighth = 'eighth-dismiss';
                $deliver(new AgentSignalData(new SessionStateSignalData($token, $session->id, null, [$first],
                    requestId: $eighth, action: HilosSignalConstants::HILOS_DISMISS_SESSION_ACK)));
                $ids[] = $eighth;
                self::assertSame($ids, array_keys($initiators->getValue($owner)[$first]));
                $orders = [];
                self::assertSame([], $this->takeSessionReplyEffects($orders));
                self::assertSame([], $orders);

                $effects = [];
                $dismiss = $this->requestSessionActionFrames(
                    $first, 'dismiss-at-capacity', HilosSignalConstants::HILOS_DISMISS_SESSION_ACK, new DismissSessionAckActionDTO(), $effects,
                );
                self::assertCount(1, $dismiss);
                $refused = $dismiss[0]->data;
                self::assertInstanceOf(SessionStateSignalData::class, $refused);
                $ticketAtCapacity = 'ticket-at-capacity';
                $refused = new AgentSignalData(new SessionStateSignalData($refused->sessionToken, $refused->sessionId, $refused->userId,
                    $refused->acceptKeys, rotationTicket: $ticketAtCapacity, requestId: $refused->requestId, action: $refused->action));
                $deliver($refused);
                $this->collectDismissEffects($effects);
                self::assertCount(1, $effects);
                self::assertSame(SignalConstants::ACTION_ERROR, $effects[0]->signalName->getName());
                self::assertInstanceOf(WebSocketSignalData::class, $effects[0]->data);
                self::assertSame($first, $effects[0]->data->targetAcceptKey);
                $error = $effects[0]->data->data;
                self::assertInstanceOf(PageActionErrorSignalData::class, $error);
                self::assertSame(HilosSignalConstants::HILOS_DISMISS_SESSION_ACK, $error->action);
                self::assertSame('dismiss-at-capacity', $error->requestId);
                self::assertSame("Too many requests in this tab. We couldn't confirm the result.", $error->reason);
                self::assertNull($error->errorCode);
                self::assertNull($error->retryAfter);
                self::assertNull($session->pendingAck);

                self::assertSame($ids, array_keys($initiators->getValue($owner)[$first]));
                self::assertSame($ids, array_values(array_map(
                    static fn (SessionStateApplication $application): ?string => $application->frame->requestId,
                    $replies->getValue($owner),
                )));
                self::assertNull($targets->getValue($owner)[$first]->application->frame->requestId);
                $deliver(new AgentSignalData(new SessionStateSignalData($token, $session->id, null, [$first])));
                $freshTarget = $targets->getValue($owner)[$first];
                $deliver($refused);
                self::assertSame($freshTarget, $targets->getValue($owner)[$first]);
                self::assertSame([], $this->takeSessionReplyEffects($orders));
                self::assertSame([], $orders);

                RtOrdinaryAdmission::consumeBy(null);
                RtOrdinaryAdmission::handOnCommitted();
                $tick = new ReflectionMethod(WorkerManager::class, 'tickAgents');
                $tick->invoke($worker);
                $orders = [];
                self::assertSame([[ChatSignalConstants::HANDSHAKE_RESPONSE, $first, null]], $this->takeSessionReplyEffects($orders));
                self::assertSame($session->id, Hilos::$rt->connections[$first]->sessionId);
                self::assertSame($token, Hilos::$rt->connections[$first]->sessionToken);

                $effects = [];
                $logout = $this->requestSessionActionFrames(
                    $second, 'independent-logout', HilosSignalConstants::HILOS_LOGOUT, new LogoutActionDTO(), $effects,
                );
                self::assertCount(1, $logout);
                $ticket = $logout[0]->data->rotationTicket;
                self::assertNotNull($ticket);
                $deliver($logout[0]);
                self::assertSame([[ChatSignalConstants::HANDSHAKE_RESPONSE, $second, null]], $this->takeSessionReplyEffects($orders));
                self::assertSame($ids, array_keys($initiators->getValue($owner)[$first]));
                self::assertSame(['independent-logout'], array_keys($initiators->getValue($owner)[$second]));
                self::assertSame($otherSession->id, Hilos::$rt->connections[$second]->sessionId);
                self::assertNull(Hilos::$rt->connections[$second]->userId);
                self::assertSame($logout[0]->data->sessionToken, Hilos::$rt->connections[$second]->sessionToken);

                ($orders[$second]->complete)(ConnectionOrderResult::Absent, null);
                $tick->invoke($worker);
                self::assertSame([
                    [HilosSignalConstants::HILOS_SESSION_ROTATE, $second, $ticket],
                    [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, $second],
                    [SignalConstants::ACTION_SUCCESS, $second, HilosSignalConstants::HILOS_LOGOUT, 'independent-logout'],
                ], $this->takeSessionReplyEffects($orders));

                ($orders[$first]->complete)(ConnectionOrderResult::Absent, null);
                $tick->invoke($worker);
                $expected = [];
                foreach ($ids as $id) {
                    $expected[] = [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, $first];
                    $expected[] = [SignalConstants::ACTION_SUCCESS, $first, HilosSignalConstants::HILOS_DISMISS_SESSION_ACK, $id];
                }
                $expected[] = [HilosSignalConstants::HILOS_SESSION_ROTATE, $first, $ticketAtCapacity];
                $expected[] = [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, $first];
                $expected[] = [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, $first];
                self::assertSame($expected, $this->takeSessionReplyEffects($orders));
                self::assertSame([], $initiators->getValue($owner));
                self::assertSame([], $replies->getValue($owner));

                $effects = [];
                $dismiss = $this->requestSessionActionFrames(
                    $first, 'dismiss-after-confirmation', HilosSignalConstants::HILOS_DISMISS_SESSION_ACK, new DismissSessionAckActionDTO(), $effects,
                );
                self::assertCount(1, $dismiss);
                $orders = [];
                $deliver($dismiss[0]);
                self::assertSame([[ChatSignalConstants::HANDSHAKE_RESPONSE, $first, null]], $this->takeSessionReplyEffects($orders));
                ($orders[$first]->complete)(ConnectionOrderResult::Absent, null);
                $tick->invoke($worker);
                self::assertSame([
                    [SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS, $first],
                    [SignalConstants::ACTION_SUCCESS, $first, HilosSignalConstants::HILOS_DISMISS_SESSION_ACK, 'dismiss-after-confirmation'],
                ], $this->takeSessionReplyEffects($orders));
                self::assertSame([], $initiators->getValue($owner));
                self::assertSame([], $replies->getValue($owner));
            });
        } finally {
            $this->cleanUp();
            $this->forgetModerationSessions();
            Hilos::$db->users[$userId]->actions->delete();
        }
    }

    /**
     * Seeds seven already admitted replies on one ordinary visit without dispatching
     * the fixture's prior actions.
     *
     * @param ChatAgent $owner Worker-local connection owner
     * @param string $acceptKey Tab awaiting the visit
     * @param string $token Current session token
     * @param int $sessionId Current session id
     * @return list<string> Request ids of the admitted replies, in completion order
     */
    private function fillPendingSessionReplies(ChatAgent $owner, string $acceptKey, string $token, int $sessionId): array
    {
        $connection = Hilos::$rt->connections[$acceptKey];
        $projection = new SessionStateApplication(new SessionStateSignalData($token, $sessionId, null, [$acceptKey]), 1);
        $target = new SessionStateTarget($projection, $connection);
        $waiting = [];
        $replies = [];
        for ($index = 1; $index < 8; $index++) {
            $requestId = 'waiting-dismiss-' . $index;
            $application = new SessionStateApplication(new SessionStateSignalData(
                $token, $sessionId, null, [$acceptKey], requestId: $requestId, action: HilosSignalConstants::HILOS_DISMISS_SESSION_ACK,
            ), 0);
            $application->initiator = $target->visit;
            $replies[spl_object_id($application)] = $waiting[$requestId] = $application;
        }
        new ReflectionProperty(AbstractSessionConnectionsAgent::class, 'sessionStateTargets')->setValue($owner, [$acceptKey => $target]);
        new ReflectionProperty(AbstractSessionConnectionsAgent::class, 'sessionStateReplies')->setValue($owner, $replies);
        new ReflectionProperty(AbstractSessionConnectionsAgent::class, 'sessionStateInitiators')->setValue($owner, [$acceptKey => $waiting]);

        return array_keys($waiting);
    }

    /**
     * @param array<string, GroupOperationDispatch> $orders Captured group confirmations by socket
     * @return list<list<string|null>> Ordered effects with their browser coordinates and result
     */
    private function takeSessionReplyEffects(array &$orders): array
    {
        $effects = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $name = $signal->signalName->getName();
            $data = $signal->data;
            if ($signal instanceof GroupOperationDispatch && $signal->socketReplies !== null) {
                self::assertArrayNotHasKey($signal->acceptKey, $orders);
                $orders[$signal->acceptKey] = $signal;
            } elseif ($data instanceof PageAccessReassessConnectionsSignalData) {
                $effects[] = [$name, ...$data->acceptKeys];
            } elseif ($data instanceof WebSocketSignalData) {
                $payload = $data->data;
                $effect = match (true) {
                    $payload instanceof SessionRotateSignalData => [$name, $data->targetAcceptKey, $payload->ticket],
                    $payload instanceof HandshakeResponseSignalData => [$name, $data->targetAcceptKey, $payload->pendingAck],
                    $payload instanceof PageActionSuccessSignalData, $payload instanceof PageActionErrorSignalData =>
                        [$name, $data->targetAcceptKey, $payload->action, $payload->requestId],
                    default => null,
                };
                if ($effect !== null) {
                    $effects[] = $effect;
                }
            }
        }

        return $effects;
    }

    /**
     * @param string $acceptKey Tab dispatching the dismissal
     * @param string $requestId Original request correlation
     * @param list<SignalDTO> $effects Chat output already in the queue when the library ran
     * @return list<AgentSignalData> The library's sibling projection and tracked answer
     */
    private function requestDismissFrames(string $acceptKey, string $requestId, array &$effects): array
    {
        $frames = $this->requestSessionActionFrames(
            $acceptKey, $requestId, HilosSignalConstants::HILOS_DISMISS_SESSION_ACK, new DismissSessionAckActionDTO(), $effects,
        );
        self::assertCount(2, $frames);
        self::assertNull($frames[0]->data->requestId);
        self::assertSame($requestId, $frames[1]->data->requestId);
        self::assertSame([$acceptKey], $frames[1]->data->acceptKeys);

        return $frames;
    }

    /**
     * @param string $acceptKey Tab dispatching the action
     * @param string $requestId Original request correlation
     * @param string $action Session library action
     * @param ActionPayloadDTO $payload Action input
     * @param list<SignalDTO> $effects Chat output already in the queue when the library ran
     * @return list<AgentSignalData> Frames emitted by the session library
     */
    private function requestSessionActionFrames(
        string $acceptKey, string $requestId, string $action, ActionPayloadDTO $payload, array &$effects,
    ): array {
        $library = $this->sessionsLibrary();
        $this->underAgent($library, static function () use ($library, $acceptKey, $requestId, $action, $payload): void {
            $library->beginActionDispatch($requestId);
            try {
                $library->onAgentAction($acceptKey, $action, $payload);
                self::assertTrue($library->actionReplyDeferred());
            } finally {
                $library->endActionDispatch();
            }
        });

        return $this->collectDismissEffects($effects);
    }

    /**
     * @param list<SignalDTO> $effects Ordered handshake, reassessment and action responses
     * @return list<AgentSignalData> SessionState frames still to deliver to Chat
     */
    private function collectDismissEffects(array &$effects): array
    {
        $frames = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $data = $signal->data;
            if ($data instanceof AgentSignalData && $data->data instanceof SessionStateSignalData) {
                $frames[] = $data;
            } elseif ($data instanceof PageAccessReassessConnectionsSignalData || $data instanceof PageAccessReassessUserSignalData
                || ($data instanceof WebSocketSignalData && ($data->data instanceof HandshakeResponseSignalData
                    || $data->data instanceof PageActionSuccessSignalData || $data->data instanceof PageActionErrorSignalData))) {
                $effects[] = $signal;
            }
        }

        return $frames;
    }

    /**
     * A tab left on the token the login rotated away is told nothing, least of all that
     * it is anonymous.
     *
     * The narrow case the seam has to survive: only the connection that logged in is
     * re-pointed onto the new token (HIL-582), so a sibling tab goes on naming a token no
     * session answers to — and it is exactly that tab which is showing the panel and may
     * press Continue. Resolving its token would find no session, and the response built
     * from that would carry `currentUser: null` and sign the tab out of its own shell to
     * tell it an announcement was dismissed. The refusal costs nothing now (HIL-875): the
     * mark is a field of the session, which is holding it under the name it answers to, and
     * this tab is dropped by the rotation moments later.
     *
     * @throws HilosException When setup or the dismiss action fails
     */
    public function testATabLeftOnTheRotatedAwayTokenIsNotSignedOutByItsOwnDismiss(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $oldToken = $this->openSession($agent, 'ack-rot-initiator');
        $this->openSession($agent, 'ack-rot-sibling', $oldToken);

        try {
            $this->register($agent, 'ack-rot-initiator', $email);
            $this->seedRegisterCode($email);
            $this->confirm($agent, 'ack-rot-initiator', $email, self::CODE);

            $this->assertNotSame(
                $oldToken,
                Hilos::$rt->connections['ack-rot-initiator']?->sessionToken,
                'The login rotates the initiator onto a fresh token',
            );
            $this->assertSame($oldToken, Hilos::$rt->connections['ack-rot-sibling']?->sessionToken);
            $this->drainHandshakeResponses();

            $this->dismiss($agent, 'ack-rot-sibling');

            $this->assertSame(
                [],
                $this->drainHandshakeResponses(),
                'A token no session answers to is told nothing at all',
            );
            $this->assertSame(
                SessionAck::REGISTERED,
                $this->sessionAckOf('ack-rot-initiator'),
                'And the refusal leaves nothing behind: the mark is on the session, still standing',
            );
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * Logging out takes down the announcement the session had not finished making.
     *
     * The symptom this leaf was opened for. Two tabs of one browser stand on the final panel;
     * the person signs out in one of them, and the frame that ends the session used to restate
     * the standing mark to both - so the second tab kept a panel about an account it no longer
     * had, over a shell that now said "Browsing as Guest", with nothing left that could answer
     * it. The mark goes down with the identity it is about, inside the same write.
     *
     * @throws HilosException When setup, registration or the logout handling fails
     */
    public function testLoggingOutClearsTheMarkTheSessionStillOwed(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $token = $this->openSession($agent, 'ack-out-a');
        $this->openSession($agent, 'ack-out-b', $token);

        try {
            $this->register($agent, 'ack-out-a', $email);
            $this->seedRegisterCode($email);
            $this->confirm($agent, 'ack-out-a', $email, self::CODE);

            // Both tabs end up on the panel: the login drops the sibling, which comes back on
            // the token the session answers to now and is owed the same sentence.
            $liveToken = (string)Hilos::$rt->connections['ack-out-a']?->sessionToken;
            Hilos::$rt->connections['ack-out-b']?->actions->unregister();
            $this->openSession($agent, 'ack-out-b-again', $liveToken);
            $this->assertSame(SessionAck::REGISTERED, $this->sessionAckOf('ack-out-a'));
            $this->assertSame(SessionAck::REGISTERED, $this->sessionAckOf('ack-out-b-again'));
            $this->drainHandshakeResponses();

            $this->deauthenticateSession($agent, $liveToken);

            $this->assertNull($this->sessionAckOf('ack-out-a'), 'The session owes nothing once it has nobody');
            $responses = $this->drainHandshakeResponses();
            $this->assertArrayHasKey('ack-out-a', $responses);
            $this->assertArrayHasKey('ack-out-b-again', $responses);
            $this->assertNull($responses['ack-out-a']->pendingAck);
            $this->assertNull(
                $responses['ack-out-b-again']->pendingAck,
                'The tab that was not pressed is told the panel is over, which is what lowers it',
            );
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * One Continue on a rotated session reaches every live socket of it.
     *
     * The second of the three ways the mark used to outlive its owner. A login rotation
     * re-points only the connection that initiated it, so the clear was addressed to rows
     * naming several different tokens and reached whichever ones happened to match - the rest
     * kept the mark written on them. One field on one row has no such geometry: the press
     * clears the session, and the frame that follows names every socket the session has.
     *
     * @throws HilosException When setup, registration or the dismiss handling fails
     */
    public function testDismissingOnARotatedSessionReachesEveryLiveSocket(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $token = $this->openSession($agent, 'ack-rot-dismiss-a');
        $this->openSession($agent, 'ack-rot-dismiss-b', $token);

        try {
            $this->register($agent, 'ack-rot-dismiss-a', $email);
            $this->seedRegisterCode($email);
            $this->confirm($agent, 'ack-rot-dismiss-a', $email, self::CODE);

            $liveToken = (string)Hilos::$rt->connections['ack-rot-dismiss-a']?->sessionToken;
            $this->assertNotSame($token, $liveToken, 'The login rotated the session onto a fresh token');
            Hilos::$rt->connections['ack-rot-dismiss-b']?->actions->unregister();
            $this->openSession($agent, 'ack-rot-dismiss-b-again', $liveToken);
            $this->drainHandshakeResponses();

            // The press comes from the tab that came BACK, not from the one that typed the
            // code: whichever socket answers, it is answering for the session.
            $this->dismiss($agent, 'ack-rot-dismiss-b-again');

            $this->assertNull($this->sessionAckOf('ack-rot-dismiss-a'));
            $this->assertNull($this->sessionAckOf('ack-rot-dismiss-b-again'));
            $responses = $this->drainHandshakeResponses();
            $this->assertArrayHasKey('ack-rot-dismiss-a', $responses);
            $this->assertArrayHasKey('ack-rot-dismiss-b-again', $responses);
            $this->assertNull($responses['ack-rot-dismiss-a']->pendingAck);
            $this->assertNull($responses['ack-rot-dismiss-b-again']->pendingAck);
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * A socket that comes back after the press is owed nothing — the mark does not revive.
     *
     * The third way it used to outlive its owner. The rotation ticket carried a copy of the
     * mark taken when the login was announced, so the socket that spent the ticket raised the
     * panel again even though the person had already dismissed it - a panel with no transition
     * behind it, which the surface has nothing to lower it with (HIL-865). The ticket carries
     * no copy now, so what the replacement socket reads is the session, and the session has
     * been answered.
     *
     * @throws HilosException When setup, registration or the dismiss handling fails
     */
    public function testASocketThatComesBackAfterADismissIsOwedNothing(): void
    {
        $agent = $this->bootAgent();
        $email = $this->uniqueEmail();
        $this->openSession($agent, 'ack-revive-old');

        try {
            $this->register($agent, 'ack-revive-old', $email);
            $this->seedRegisterCode($email);
            $this->confirm($agent, 'ack-revive-old', $email, self::CODE);

            $rotation = $this->announcedRotation();
            $this->dismiss($agent, 'ack-revive-old');
            $this->assertNull($this->sessionAckOf('ack-revive-old'));
            $this->drainHandshakeResponses();

            // The browser trades the ticket and comes back on the rotated token - the exact
            // path that used to hand it the dismissed sentence a second time.
            $this->openSession($agent, 'ack-revive-new', $rotation->sessionToken);

            $this->assertNull($this->sessionAckOf('ack-revive-new'));
            $this->assertNull(
                $this->drainHandshakeResponses()['ack-revive-new']?->pendingAck,
                'And the frame it opens on says so too',
            );
        } finally {
            $this->cleanUp();
        }
    }

    /**
     * Empties the signal queue and returns the handshake responses it held, by target.
     *
     * @return array<string, HandshakeResponseSignalData> Handshake payload by target accept key
     */
    private function drainHandshakeResponses(): array
    {
        $responses = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            $envelope = $signal->data instanceof WebSocketSignalData ? $signal->data : null;
            $payload = $envelope?->data;
            if ($payload instanceof HandshakeResponseSignalData) {
                $responses[(string)$envelope?->targetAcceptKey] = $payload;
            }
        }

        return $responses;
    }

    /**
     * Returns the one rotation the login just announced.
     *
     * Insists on there being exactly one, rather than taking whichever comes first. The
     * store is per process and shared by every case in the run, so "the first row" is
     * whatever the last case to leave one behind put there - which is how this read once
     * answered with another flow's ack and failed a case that was testing something else.
     * {@see self::bootAgent()} empties the store so the premise holds; this says so out
     * loud, and a future leak fails here with its own name instead of quietly returning
     * a stranger's row.
     *
     * @return HilosSessionRotation The pending rotation standing in the runtime store
     */
    private function announcedRotation(): HilosSessionRotation
    {
        $announced = [];
        foreach (Hilos::$rt->hilosSessionRotations as $rotation) {
            $announced[] = $rotation;
        }

        $this->assertCount(1, $announced, 'The login announces exactly one rotation');

        return $announced[0];
    }

    /**
     * Registers the runtime truth sources and returns a chat agent on a clean stand.
     *
     * @return ChatAgent Agent under test
     * @throws HilosException When the runtime reset fails
     */
    private function bootAgent(): ChatAgent
    {
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        RtTruthSourceRegistry::register(ChatRtContext::userStates, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        RtTruthSourceRegistry::register(StateRegistrationWaiter::RT_COLLECTION, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        // The send-progress line is the sessions library's too (HIL-826), and this fixture
        // stands in for it: the wait being let go takes the line with it, and a writer with
        // no claim is refused whether or not there is a row to take.
        RtTruthSourceRegistry::register(StateHilosCodeSendAttempt::RT_COLLECTION, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        RtTruthSourceRegistry::register(StateRecoveryWaiter::RT_COLLECTION, TruthSourceKeys::all(), self::TEST_AGENT_ID);
        Hilos::$rt->connections->actions->clear();
        // Rotations too, and for a sharper reason than the connections: the store outlives
        // the case that filled it, nothing here trades a ticket, and the sign-in cases of
        // the other classes leave theirs behind. Cleaning up after ourselves is not enough
        // when we are not the ones who made the mess.
        foreach (Hilos::$rt->hilosSessionRotations as $rotation) {
            Hilos::$rt->hilosSessionRotations->actions->forget($rotation->ticket);
        }

        ExecutionContext::setCurrentAgentId(self::TEST_AGENT_ID);

        Hilos::initSignalRouter(new ChatSignalRouter());
        Hilos::initBrowser();
        Hilos::$sr->subscribeToPage(PageConstants::MAIN, new WebSocketPageSubscribeSignalDTO(
            'listener-ak',
            PageConstants::MAIN,
            [],
        ));

        return new ChatAgent();
    }

    /**
     * Opens a connection for an accept key and marks it current.
     *
     * A token may be passed in to open a SECOND connection of a session that is already
     * open — two tabs of one browser, which is what the mark is spread across.
     *
     * @param ChatAgent $agent Agent under test
     * @param string $acceptKey WebSocket accept key to open the connection under
     * @param ?string $sessionToken Token of a session to join, or null to open a new one
     * @return string The session cookie token registered for the connection
     * @throws HilosException When the handshake fails
     */
    private function openSession(
        ChatAgent $agent,
        string $acceptKey,
        ?string $sessionToken = null,
    ): string {
        $token = $sessionToken ?? RandomHelper::hex(16);
        $this->deliverHandshake($agent, new WebSocketHandshakeSignalDTO(
            headers: [],
            acceptKey: $acceptKey,
            cookies: [],
            clientIp: '127.0.0.1',
            queryParams: RequestQueryParams::empty(),
            sessionToken: $token,
        ));
        ExecutionContext::setCurrentAcceptKey($acceptKey);

        return $token;
    }

    /**
     * The ack the session behind one live connection currently owes.
     *
     * Asked through the socket because that is how a case names a tab, and answered by the
     * session row because that is where the mark lives (HIL-875). A socket whose token no
     * session answers to - a sibling left behind by a login rotation - resolves to nothing,
     * which is the same answer it would get on the wire.
     *
     * @param string $acceptKey Connection accept key
     * @return ?string Ack the session owes, or null when it owes none
     * @throws HilosException When the runtime or database read fails
     */
    private function sessionAckOf(string $acceptKey): ?string
    {
        return $this->sessionOf($acceptKey)?->pendingAck;
    }

    /**
     * Dispatches a register submit through the main page for one connection.
     *
     * @param ChatAgent $agent Agent owning the page
     * @param string $acceptKey Acting connection accept key
     * @param string $email Submitted email
     * @throws HilosException When the register handler rejects the action
     */
    private function register(ChatAgent $agent, string $acceptKey, string $email): void
    {
        ExecutionContext::setCurrentAcceptKey($acceptKey);
        $this->usersLibrary()->onAgentAction(
            $acceptKey,
            HilosSignalConstants::HILOS_REGISTER,
            new RegisterActionDTO($email, LegalConsentProjector::acceptance()),
        );
        $this->deliverLibraryFrames($agent);
    }

    /**
     * Finishes a registration through the main page: the code, then the password.
     *
     * Two actions since HIL-825, because the code only proves the address and the
     * account is created by the password saved after it. What these cases are about
     * is the mark a FINISHED flow leaves, so the helper carries the flow to its end
     * rather than stopping where the account used to appear.
     *
     * @param ChatAgent $agent Agent owning the page
     * @param string $acceptKey Acting connection accept key
     * @param string $email Submitted email
     * @param string $code Submitted confirmation code
     * @throws HilosException When the confirm or complete handler rejects the action
     */
    private function confirm(ChatAgent $agent, string $acceptKey, string $email, string $code): void
    {
        ExecutionContext::setCurrentAcceptKey($acceptKey);
        $this->usersLibrary()->onAgentAction(
            $acceptKey,
            HilosSignalConstants::HILOS_CONFIRM_REGISTER,
            new ConfirmRegisterActionDTO($email, $code),
        );
        $this->deliverLibraryFrames($agent);

        ExecutionContext::setCurrentAcceptKey($acceptKey);
        $this->usersLibrary()->onAgentAction(
            $acceptKey,
            HilosSignalConstants::HILOS_COMPLETE_REGISTRATION,
            new CompleteRegistrationActionDTO(self::PASSWORD),
        );
        $this->deliverLibraryFrames($agent);
    }

    /**
     * Dispatches a reset request through the main page.
     *
     * @param ChatAgent $agent Agent owning the page
     * @param string $acceptKey Acting connection accept key
     * @param string $email Submitted email
     * @throws HilosException When the request handler rejects the action
     */
    private function requestReset(ChatAgent $agent, string $acceptKey, string $email): void
    {
        ExecutionContext::setCurrentAcceptKey($acceptKey);
        $this->usersLibrary()->onAgentAction(
            $acceptKey,
            HilosSignalConstants::HILOS_REQUEST_PASSWORD_RESET,
            new RequestPasswordResetActionDTO($email),
        );
        $this->deliverLibraryFrames($agent);
    }

    /**
     * Dispatches a reset code submission through the main page.
     *
     * @param ChatAgent $agent Agent owning the page
     * @param string $acceptKey Acting connection accept key
     * @param string $email Submitted email
     * @param string $code Submitted verification code
     * @throws HilosException When the confirm handler rejects the action
     */
    private function confirmReset(ChatAgent $agent, string $acceptKey, string $email, string $code): void
    {
        ExecutionContext::setCurrentAcceptKey($acceptKey);
        $this->usersLibrary()->onAgentAction(
            $acceptKey,
            HilosSignalConstants::HILOS_CONFIRM_PASSWORD_RESET,
            new ConfirmPasswordResetActionDTO($email, $code),
        );
        $this->deliverLibraryFrames($agent);
    }

    /**
     * Dispatches a password save through the main page.
     *
     * @param ChatAgent $agent Agent owning the page
     * @param string $acceptKey Acting connection accept key
     * @param string $password Submitted new password
     * @throws HilosException When the complete handler rejects the action
     */
    private function complete(ChatAgent $agent, string $acceptKey, string $password): void
    {
        ExecutionContext::setCurrentAcceptKey($acceptKey);
        $this->usersLibrary()->onAgentAction(
            $acceptKey,
            HilosSignalConstants::HILOS_COMPLETE_PASSWORD_RESET,
            new CompletePasswordResetActionDTO($password),
        );
        // The ack waits for the person's agent to write the new password (HIL-1405).
        $this->deliverPersonAgentFrames();
        $this->deliverLibraryFrames($agent);
    }

    /**
     * Dispatches the Continue button's dismiss action for one connection.
     *
     * @param ChatAgent $agent Agent told what the session became
     * @param string $acceptKey Acting connection accept key
     * @throws HilosException When the dismiss handler or the frame that follows it fails
     */
    private function dismiss(ChatAgent $agent, string $acceptKey): void
    {
        ExecutionContext::setCurrentAcceptKey($acceptKey);
        // The Continue button is the sessions library's action since HIL-710 - what it
        // clears is a session - and the chat agent learns of it on the frame that follows.
        $this->sessionsLibrary()->onAgentAction(
            $acceptKey,
            HilosSignalConstants::HILOS_DISMISS_SESSION_ACK,
            new DismissSessionAckActionDTO(),
        );
        $this->deliverLibraryFrames($agent);
    }

    /**
     * Seeds a registration challenge with a code this test knows.
     *
     * @param string $email Address the registration holds
     * @throws HilosException When the challenge insert fails
     */
    private function seedRegisterCode(string $email): void
    {
        $this->seedCode(VerificationType::REGISTER_CONFIRM, $email);
    }

    /**
     * Seeds a reset challenge with a code this test knows.
     *
     * @param string $email Address being recovered
     * @throws HilosException When the challenge insert fails
     */
    private function seedResetCode(string $email): void
    {
        $this->seedCode(VerificationType::PASSWORD_RESET, $email);
    }

    /**
     * Voids the mailed challenge and seeds a known-code one in its place.
     *
     * @param string $type Verification type the flow issues under
     * @param string $email Address the challenge belongs to
     * @throws HilosException When the challenge insert fails
     */
    private function seedCode(string $type, string $email): void
    {
        // Void the mailed challenge first: leaving it behind would let a burned seeded
        // code fall back on a code this test cannot know.
        $this->verifications()->voidActive($type, $email, $this->maxAttempts());
        $this->verifications()->createChallenge($type, $email, null, self::CODE, self::TTL_SECONDS);
    }

    /**
     * Creates an account whose address has a password to reset.
     *
     * @param string $email Account email (also the identity identifier)
     * @throws HilosException When user creation or the identity insert fails
     */
    private function seedUserWithPassword(string $email): void
    {
        $params = SqlParamCollection::empty();
        $params->add(SqlParam::int((int)Hilos::$db->users->actions->createWithName('User')->id));
        $params->add(SqlParam::string(IdentityType::PASSWORD));
        $params->add(SqlParam::string($email));
        $params->add(SqlParam::string(password_hash(self::OLD_PASSWORD, PASSWORD_DEFAULT)));
        Database::sql(
            'INSERT INTO `' . EntityIdentity::_table . '` '
            . '(`created_at`, `updated_at`, `' . EntityIdentity::user_id . '`, `' . EntityIdentity::type . '`, '
            . '`' . EntityIdentity::identifier . '`, `' . EntityIdentity::secret . '`, '
            . '`' . EntityIdentity::verified . '`) VALUES (1735689600000, 1735689600000, ?, ?, ?, ?, 1)',
            $params,
        );
    }

    /**
     * @return ObjectUserVerifications Verification persistence primitives
     * @throws HilosException When the collection is unavailable
     */
    private function verifications(): ObjectUserVerifications
    {
        /** @var ObjectUserVerifications $collection */
        $collection = Hilos::$db->getObjectCollection(HilosDbContext::verifications);

        return $collection;
    }

    /**
     * @return int Configured maximum verify attempts per code
     */
    private function maxAttempts(): int
    {
        return max(1, Hilos::$env[EnvConstants::HILOS_VERIFICATION_MAX_ATTEMPTS]->int());
    }

    /**
     * Clears the runtime a case filled, so the next one starts on an empty stand.
     *
     * @throws HilosException When the runtime write fails
     */
    private function cleanUp(): void
    {
        $parked = [];
        foreach (Hilos::$rt->hilosRegistrationWaiters as $waiter) {
            $parked[] = $waiter->acceptKey;
        }
        foreach ($parked as $acceptKey) {
            Hilos::$rt->hilosRegistrationWaiters->actions->release($acceptKey);
        }

        $parkedRecovery = [];
        foreach (Hilos::$rt->hilosRecoveryWaiters as $waiter) {
            $parkedRecovery[] = $waiter->acceptKey;
        }
        foreach ($parkedRecovery as $acceptKey) {
            Hilos::$rt->hilosRecoveryWaiters->actions->release($acceptKey);
        }

        // Rotations outlive the connections that announced them (nothing here trades a
        // ticket), so the store is emptied by hand or the next case finds a stranger's row.
        $tickets = [];
        foreach (Hilos::$rt->hilosSessionRotations as $rotation) {
            $tickets[] = $rotation->ticket;
        }
        foreach ($tickets as $ticket) {
            Hilos::$rt->hilosSessionRotations->actions->forget($ticket);
        }

        Hilos::$rt->connections->actions->clear();
    }

    /**
     * Builds a unique lowercase email for one test.
     *
     * @return string Unique email identifier
     */
    private function uniqueEmail(): string
    {
        return RandomHelper::hex(8) . '@example.test';
    }
}
