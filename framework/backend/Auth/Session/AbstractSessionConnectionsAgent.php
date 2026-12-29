<?php

declare(strict_types=1);

namespace Hilos\Auth\Session;

use Closure;
use Hilos\Auth\Session\DTO\SessionRotateSignalData;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\PageAccessReassessment;
use Hilos\Core\Router\DTO\RelayedActionReplyDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\RtCollectionNotReadableException;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\View\Actions\Item\HilosSessionConnectionActions;
use Hilos\Runtime\View\Item\HilosSessionConnection;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use LogicException as NativeLogicException;
use Throwable;
use WeakReference;

/**
 * Applies session-library frames on the project's represented connection registry.
 *
 * The queues contain unfinished work of this agent instance, and the memory of closed sockets keeps a
 * late frame from registering one of them. The connection and session registries remain the sources of
 * truth for the live row and the committed identity.
 */
abstract class AbstractSessionConnectionsAgent extends AbstractAgent
{
    private const int SESSION_STATE_VISITS_PER_TICK = 16;
    private const int SESSION_STATE_REPLIES_PER_TICK = 16;
    private const int SESSION_STATE_REPLIES_PER_TAB = 8;

    /** @var array<string, SessionStateTarget> One unfinished transition per address, in visit order */
    private array $sessionStateTargets = [];

    /** @var array<int, SessionStateApplication> Frames whose socket visits ended before their final effects */
    private array $sessionStateReplies = [];

    /** @var array<string, array<string, SessionStateApplication>> One entry per pending action reply, keyed by address and request */
    private array $sessionStateInitiators = [];

    /** @var array<string, SessionStateApplication> Latest undelivered rotation ticket per address */
    private array $sessionStateTickets = [];

    /**
     * @var array<string, list<WeakReference<Closure>>> Guards of the replies queued but not yet out of this worker, by address.
     *      A guard lives as long as the router or the worker's RT turn holds its reply. These are unfinished
     *      sends of this instance that no other process reads, so they stay here and not in Hilos::$rt.
     */
    private array $sessionStateLeavingReplies = [];

    /**
     * Closes this instance has seen, null before the first use. No other process reads or writes them, and
     * a restart may lose them, so they stay here and not in Hilos::$rt.
     */
    private ?ClosedSockets $closedSockets = null;

    /**
     * Advances project cleanup before taking the next portions of visits and replies.
     *
     * @throws HilosException When project work or an accepted session state fails
     * @throws NativeLogicException When a project item factory rejects a runtime row
     */
    final public function onTick(): void
    {
        $this->beforeSessionStateTick();
        $this->forgetDepartedReplies();
        $this->continueSessionStates();
    }

    /**
     * Remembers the close, whether the socket had a row or not, and cancels this address's pending work
     * before project cleanup and row removal.
     *
     * @param WebSocketCloseSignalDTO $data Closed WebSocket connection
     * @param string $source Framework signal source identifier (unused)
     * @param string $name Framework signal name (unused)
     * @throws HilosException When owner or project cleanup fails
     */
    final public function onSignalConnectionClose(WebSocketCloseSignalDTO $data, string $source, string $name): void
    {
        $this->closedSockets()->remember($data->acceptKey, microtime(true));
        $this->invalidateSessionStateInitiator($data->acceptKey);
        $this->cancelSessionStateTarget($data->acceptKey);
        unset($this->sessionStateLeavingReplies[$data->acceptKey]);
        $registry = Hilos::$rt?->sessionConnectionsRegistry();
        $connection = $registry === null ? null : $registry[$data->acceptKey];
        try {
            $this->beforeSessionConnectionUnregister($data->acceptKey, $connection);
        } finally {
            $connection?->actions->unregister();
        }
    }

    /**
     * Discards the stopped instance's private work and runs project cleanup.
     *
     * @throws HilosException When project cleanup fails
     */
    final public function onStop(): void
    {
        $this->sessionStateTargets = [];
        $this->sessionStateReplies = [];
        $this->sessionStateInitiators = [];
        $this->sessionStateTickets = [];
        $this->sessionStateLeavingReplies = [];
        $this->closedSockets = null;
        $this->onSessionConnectionsStop();
    }

    /** @return string Project's handshake response signal name */
    abstract protected function sessionHandshakeSignalName(): string;

    /**
     * @throws HilosException When the project cannot advance its cleanup
     */
    protected function beforeSessionStateTick(): void
    {
    }

    /**
     * @param string $acceptKey Closed WebSocket connection
     * @param ?HilosSessionConnection $connection Last row for the closed browser
     * @throws HilosException When the project cannot clean up the connection
     */
    protected function beforeSessionConnectionUnregister(string $acceptKey, ?HilosSessionConnection $connection): void
    {
    }

    /** @throws HilosException When the project cannot release its state on stop */
    protected function onSessionConnectionsStop(): void
    {
    }

    /**
     * Reads project work for the whole frame. After deduplication, the returned preparation
     * runs around a synchronous call that installs the targets, before ordinary writes.
     *
     * @param array<string, HilosSessionConnection> $changingComposers Live rows changing session or author
     * @return ?Closure(Closure): void Preparation that calls the target installer once
     * @throws HilosException When project work cannot be prepared or settled
     */
    protected function prepareSessionState(array $changingComposers): ?Closure
    {
        return null;
    }

    /**
     * @param ?HilosSessionConnection $connection Row read for this session state, if present
     * @return bool Whether the project can use the current fact about this address
     */
    protected function sessionConnectionIsKnown(?HilosSessionConnection $connection): bool
    {
        return $connection?->staleSince() === null;
    }

    /**
     * Asked on every attempt of a visit, so a project that starts work here starts it once and answers
     * false until that work has ended.
     *
     * @param ?HilosSessionConnection $connection Live row awaiting the identity write, if present
     * @param SessionStateSignalData $frame Accepted session state the visit is about to write
     * @return bool Whether project work allows the session write
     * @throws HilosException When the project cannot read or start what the write waits for
     */
    protected function sessionVisitIsReady(?HilosSessionConnection $connection, SessionStateSignalData $frame): bool
    {
        return true;
    }

    /**
     * @param int $userId Person whose identity the handshake will show
     * @throws HilosException When supporting project data cannot be prepared
     * @throws NativeLogicException When a project item factory rejects a runtime row
     */
    protected function prepareSessionHandshake(int $userId): void
    {
    }

    /**
     * @param HilosSessionConnection $connection Live row about to change
     * @param SessionStateSignalData $frame Accepted session state
     * @return bool Whether the project requires an explicit membership reset on this write
     */
    protected function resetSessionMemberships(HilosSessionConnection $connection, SessionStateSignalData $frame): bool
    {
        return false;
    }

    /**
     * Runs once per visit, after its session write succeeded and before the handshake is sent.
     *
     * @param string $acceptKey Address whose row now carries the frame's identity
     * @param SessionStateSignalData $frame Accepted session state the visit wrote
     * @throws HilosException When the project cannot send or settle what precedes the handshake
     */
    protected function beforeSessionHandshake(string $acceptKey, SessionStateSignalData $frame): void
    {
    }

    /**
     * Runs once the handshake of a visit is confirmed, behind that confirmation. A refused handshake does
     * not reach the project, and the frame's remaining effects do not wait for what the project starts here.
     *
     * @param string $acceptKey Address whose handshake was confirmed
     * @param SessionStateSignalData $frame Accepted session state the visit wrote
     * @throws HilosException When the project cannot start what follows the handshake
     */
    protected function afterSessionHandshake(string $acceptKey, SessionStateSignalData $frame): void
    {
    }

    /**
     * Announces the page access reassessment of a finished frame, between its rotation ticket and its
     * action reply. By default a person's frame reaches every tab of that person, and an anonymous frame
     * reaches the tabs it names.
     *
     * @param SessionStateSignalData $frame Session state whose handshakes are confirmed
     * @param list<string> $applied Addresses with a confirmed handshake for this frame
     * @param list<string> $changedComposers Those of them whose existing row changed session or author on this frame
     * @throws InvalidArgumentException When the announcement cannot be named
     */
    protected function reassessSessionPages(SessionStateSignalData $frame, array $applied, array $changedComposers): void
    {
        if ($frame->userId !== null) {
            PageAccessReassessment::forUser($frame->userId);
        } else {
            PageAccessReassessment::forConnections(array_values(array_intersect($frame->acceptKeys, $applied)));
        }
    }

    /**
     * @param HilosSessionConnection $connection Live row checked by the project
     * @return bool Whether a pending visit changes this row's session or author
     */
    final protected function hasPendingSessionComposerChange(HilosSessionConnection $connection): bool
    {
        $target = $this->sessionStateTargets[$connection->acceptKey] ?? null;

        return $target !== null && $target->changesComposer() && $target->stillAddresses($connection);
    }

    /**
     * Accepts a committed frame and prepares all of its addresses before any ordinary write.
     *
     * @param SessionStateSignalData $frame Current identity and the original reply coordinates
     * @throws HilosException When an owner read, cleanup or signal is refused
     * @throws NativeLogicException When a project item factory rejects a runtime row
     */
    final protected function applySessionState(SessionStateSignalData $frame): void
    {
        $registry = Hilos::$rt->sessionConnectionsRegistry();
        if ($registry === null) {
            return;
        }

        $connections = [];
        $initiator = $frame->initiatorAcceptKey();
        // The library's first handshake names one socket and never answers an action.
        $couldBeFirstHandshake = count($frame->acceptKeys) === 1
            && $frame->requestId === null && $frame->action === null && $frame->outcome === null;
        $acceptKeys = SessionStateRecipients::acceptKeys($frame, $registry);
        foreach ($acceptKeys as $acceptKey) {
            $connection = $registry[$acceptKey];
            if (($connection === null && (!$couldBeFirstHandshake || $acceptKey !== $initiator
                    || $this->closedSockets()->has($acceptKey, microtime(true))))
                || !$this->sessionConnectionIsKnown($connection) || $connection?->isUnregisterOwed()
                || ($connection?->sessionId !== null
                    && ($frame->sessionId === null || $frame->sessionId < $connection->sessionId))) {
                continue;
            }
            $connections[$acceptKey] = $connection;
        }
        if ($connections === [] && $frame->sessionId === null && $frame->userId === null) {
            // The library may answer an action after its token stopped naming anybody: with no tab to update, only the answer is owed.
            SessionStateRecipients::answerAction($this, $frame);
            return;
        }
        if ($connections === [] || !SessionStateRecipients::isCurrent($frame)) {
            return;
        }

        $application = new SessionStateApplication($frame, count($connections));
        $targets = [];
        $changingComposers = [];
        $firstVisit = null;
        foreach ($connections as $acceptKey => $connection) {
            $pending = $this->sessionStateTargets[$acceptKey] ?? null;
            $target = $pending?->canReplaceWith($frame, $connection)
                ? new SessionStateTarget($application, $connection, $pending->visit)
                : new SessionStateTarget($application, $connection);
            if ($connection === null) {
                $firstVisit = $target;
                continue;
            }
            $targets[$acceptKey] = $target;
            if ($target->changesComposer()) {
                $changingComposers[$acceptKey] = $connection;
            }
        }
        if ($initiator !== null && isset($targets[$initiator]) && $this->repeatsPendingSessionEffect($initiator, $targets[$initiator])) {
            return;
        }
        if ($firstVisit === null && ($initiator === null || !isset($targets[$initiator]))) {
            $application->keepAddressedEffects(ticket: false, reply: false);
        }

        $prepare = $this->prepareSessionState($changingComposers);
        $installTargets = function () use ($targets, $initiator): void {
            foreach ($targets as $acceptKey => $target) {
                $pending = $this->sessionStateTargets[$acceptKey] ?? null;
                if ($pending !== null && $pending->visit === $target->visit) {
                    unset($this->sessionStateTargets[$acceptKey]);
                    $this->sessionStateTargetEnded($pending->application);
                } elseif ($pending !== null || $target->changesIdentity()) {
                    $this->invalidateSessionStateInitiator((string)$acceptKey);
                    $this->cancelSessionStateTarget((string)$acceptKey);
                }
                if ((string)$acceptKey === $initiator) {
                    $this->rememberSessionStateInitiator($initiator, $target);
                }
                $this->sessionStateTargets[$acceptKey] = $target;
            }
        };
        if ($prepare === null) {
            $installTargets();
        } else {
            $prepare($installTargets);
        }
        $targetBudget = self::SESSION_STATE_VISITS_PER_TICK;
        if ($firstVisit !== null && $initiator !== null) {
            $this->rememberSessionStateInitiator($initiator, $firstVisit);
            $this->trySessionStateVisit($initiator, $firstVisit, retry: false);
            $targetBudget--;
        }
        $this->continueSessionStates($targetBudget);
    }

    /** @return ClosedSockets Closes this instance has seen */
    private function closedSockets(): ClosedSockets
    {
        return $this->closedSockets ??= new ClosedSockets();
    }

    /**
     * @param string $acceptKey Original address of the incoming effect
     * @param SessionStateTarget $target Visit the incoming frame would use
     * @return bool Whether that address already awaits the same effect for an applicable visit
     */
    private function repeatsPendingSessionEffect(string $acceptKey, SessionStateTarget $target): bool
    {
        $frame = $target->application->frame;
        $reply = $frame->requestId === null ? null : ($this->sessionStateInitiators[$acceptKey][$frame->requestId] ?? null);
        if ($reply !== null && $target->servesReplyAt($reply->initiator) && $reply->repeatsReplyFrame($frame)) {
            return true;
        }

        $ticket = $frame->rotationTicket === null ? null : ($this->sessionStateTickets[$acceptKey] ?? null);

        return $ticket !== null && $target->servesReplyAt($ticket->initiator) && $ticket->repeatsTicketFrame($frame);
    }

    /**
     * @param string $acceptKey Closed or superseded address
     * @throws InvalidArgumentException When a projection cannot be represented without its reply
     */
    private function cancelSessionStateTarget(string $acceptKey): void
    {
        $target = $this->sessionStateTargets[$acceptKey] ?? null;
        if ($target !== null) {
            unset($this->sessionStateTargets[$acceptKey]);
            $target->visit->ended = true;
            $this->sessionStateTargetEnded($target->application);
        }
    }

    /**
     * @param SessionStateApplication $application Frame whose socket visit ended
     * @throws InvalidArgumentException When a projection cannot be represented without its reply
     */
    private function sessionStateTargetEnded(SessionStateApplication $application): void
    {
        if (--$application->remaining !== 0) {
            return;
        }
        if ($application->refused || ($application->applied === [] && $application->initiator === null)) {
            $this->forgetSessionStateInitiator($application);
            return;
        }
        $this->sessionStateReplies[spl_object_id($application)] = $application;
    }

    /**
     * Admits the frame's ticket and reply. A tab's limit counts a reply until it has left the worker, not
     * only until this agent has queued it.
     *
     * @param string $acceptKey Named initiator of the frame
     * @param SessionStateTarget $target Exact handshake awaited by this reply
     * @throws InvalidArgumentException When the refusal or the retained projection cannot be formed
     */
    private function rememberSessionStateInitiator(string $acceptKey, SessionStateTarget $target): void
    {
        $application = $target->application;
        $frame = $application->frame;
        if ($frame->rotationTicket === null && $frame->requestId === null && $frame->action === null && $frame->outcome === null) {
            return;
        }

        foreach ($this->sessionStateInitiators[$acceptKey] ?? [] as $waiting) {
            if (!$target->servesReplyAt($waiting->initiator)) {
                unset($waiting->applied[$acceptKey]);
                $this->forgetSessionStateInitiator($waiting);
            }
        }
        $previousTicket = $this->sessionStateTickets[$acceptKey] ?? null;
        if ($previousTicket !== null && !$target->servesReplyAt($previousTicket->initiator)) {
            unset($previousTicket->applied[$acceptKey]);
            $this->forgetSessionStateInitiator($previousTicket);
            $previousTicket = null;
        }

        $requestId = $frame->requestId;
        $keepReply = $requestId !== null && !isset($this->sessionStateInitiators[$acceptKey][$requestId]);
        $pendingReplies = count($this->sessionStateInitiators[$acceptKey] ?? []) + count($this->leavingReplies($acceptKey));
        if ($keepReply && $pendingReplies >= self::SESSION_STATE_REPLIES_PER_TAB) {
            $keepReply = false;
            if ($frame->action !== null) {
                $this->sendActionFail($acceptKey, $frame->action, $requestId, "Too many requests in this tab. We couldn't confirm the result.");
            }
        }
        $application->keepAddressedEffects(ticket: $frame->rotationTicket !== null, reply: $keepReply);
        if ($frame->rotationTicket !== null) {
            if ($previousTicket !== null) {
                $this->forgetSessionStateInitiator($previousTicket, keepReply: true);
            }
            $this->sessionStateTickets[$acceptKey] = $application;
            $application->initiator = $target->visit;
        }
        if ($keepReply) {
            $this->sessionStateInitiators[$acceptKey][$requestId] = $application;
            $application->initiator = $target->visit;
        }
    }

    /**
     * @param string $acceptKey Original address of the replies
     * @return list<WeakReference<Closure>> Guards of its replies that have not left the worker yet
     */
    private function leavingReplies(string $acceptKey): array
    {
        return array_values(array_filter(
            $this->sessionStateLeavingReplies[$acceptKey] ?? [],
            static fn (WeakReference $guard): bool => $guard->get() !== null,
        ));
    }

    /**
     * Drops the spent references of a portion of addresses. The limit reads the guards themselves, so a
     * place is free as soon as its reply is out, before this visit.
     */
    private function forgetDepartedReplies(): void
    {
        $visits = min(count($this->sessionStateLeavingReplies), self::SESSION_STATE_REPLIES_PER_TICK);
        for ($visit = 0; $visit < $visits; $visit++) {
            $acceptKey = array_key_first($this->sessionStateLeavingReplies);
            $leaving = $this->leavingReplies((string)$acceptKey);
            unset($this->sessionStateLeavingReplies[$acceptKey]);
            if ($leaving !== []) {
                $this->sessionStateLeavingReplies[$acceptKey] = $leaving;
            }
        }
    }

    /**
     * @param string $acceptKey Closed socket or socket that accepted a newer identity
     * @throws InvalidArgumentException When a projection cannot be represented without its reply
     */
    private function invalidateSessionStateInitiator(string $acceptKey): void
    {
        foreach ($this->sessionStateInitiators[$acceptKey] ?? [] as $application) {
            unset($application->applied[$acceptKey]);
            $this->forgetSessionStateInitiator($application);
        }
        $ticket = $this->sessionStateTickets[$acceptKey] ?? null;
        if ($ticket !== null) {
            unset($ticket->applied[$acceptKey]);
            $this->forgetSessionStateInitiator($ticket);
        }
    }

    /**
     * The completion queue and any other targets share this application. Drop the
     * ended payload there as well, keeping any applicable sibling visits.
     *
     * @param SessionStateApplication $application Frame losing its addressed effects
     * @param bool $keepReply Whether only the ticket has been superseded
     * @throws InvalidArgumentException When a projection cannot be represented without its reply
     */
    private function forgetSessionStateInitiator(SessionStateApplication $application, bool $keepReply = false): void
    {
        $acceptKey = $application->frame->initiatorAcceptKey();
        $requestId = $application->frame->requestId;
        if ($acceptKey !== null) {
            if (($this->sessionStateTickets[$acceptKey] ?? null) === $application) {
                unset($this->sessionStateTickets[$acceptKey]);
            }
            if (!$keepReply && $requestId !== null && ($this->sessionStateInitiators[$acceptKey][$requestId] ?? null) === $application) {
                unset($this->sessionStateInitiators[$acceptKey][$requestId]);
                if ($this->sessionStateInitiators[$acceptKey] === []) {
                    unset($this->sessionStateInitiators[$acceptKey]);
                }
            }
        }
        $application->keepAddressedEffects(ticket: false, reply: $keepReply && $requestId !== null);
        if ($application->remaining === 0 && $application->applied === [] && $application->initiator === null) {
            unset($this->sessionStateReplies[spl_object_id($application)]);
        }
    }

    /**
     * Visits only a portion of the owner's pending work. A visit that still needs space goes
     * behind the other addresses, so a full FIFO cannot pin the tick on one socket.
     *
     * @param int $targetBudget Socket visits left after any first registration attempt
     * @throws HilosException When a non-retryable owner read, write or reply fails
     * @throws NativeLogicException When a project item factory rejects a runtime row
     */
    private function continueSessionStates(int $targetBudget = self::SESSION_STATE_VISITS_PER_TICK): void
    {
        $visits = min(count($this->sessionStateTargets), $targetBudget);
        for ($visit = 0; $visit < $visits; $visit++) {
            $acceptKey = array_key_first($this->sessionStateTargets);
            $target = $this->sessionStateTargets[$acceptKey];
            unset($this->sessionStateTargets[$acceptKey]);
            $this->trySessionStateVisit((string)$acceptKey, $target, retry: true);
        }

        $replies = min(count($this->sessionStateReplies), self::SESSION_STATE_REPLIES_PER_TICK);
        for ($visit = 0; $visit < $replies; $visit++) {
            $id = array_key_first($this->sessionStateReplies);
            $application = $this->sessionStateReplies[$id];
            unset($this->sessionStateReplies[$id]);
            try {
                $applied = $this->confirmedSessionStateAddresses($application);
                if ($applied === null) {
                    $this->sessionStateReplies[$id] = $application;
                    continue;
                }
                $this->finishSessionState($application, $applied);
            } catch (Throwable $failure) {
                $this->forgetSessionStateInitiator($application);
                throw $failure;
            }
            $this->forgetSessionStateInitiator($application);
        }
    }

    /**
     * @param string $acceptKey Address being visited
     * @param SessionStateTarget $target Original socket and pending frame
     * @param bool $retry Whether this exact socket was already registered when the frame arrived
     * @throws HilosException When a non-retryable read, write or handshake fails
     * @throws NativeLogicException When a project item factory rejects a runtime row
     */
    private function trySessionStateVisit(string $acceptKey, SessionStateTarget $target, bool $retry): void
    {
        try {
            $waiting = $this->visitSessionState($acceptKey, $target);
        } catch (Throwable $failure) {
            if ($failure instanceof RtWriteBackpressureException && $target->visit->connection === null) {
                $waiting = $target;
            } else {
                $target->application->refused = true;
                $target->visit->ended = true;
                $this->forgetSessionStateInitiator($target->application);
                $this->sessionStateTargetEnded($target->application);
                throw $failure;
            }
        }
        // A singleton frame alone cannot prove an unregistered socket still exists after this handler.
        if ($waiting !== null && $retry) {
            $this->sessionStateTargets[$acceptKey] = $waiting;
            return;
        }
        $target->visit->ended = true;
        if ($target->application->initiator === $target->visit && $target->visit->handshakeConfirmation() === false) {
            $this->forgetSessionStateInitiator($target->application);
        }
        $this->sessionStateTargetEnded($target->application);
    }

    /**
     * @param string $acceptKey Address being visited
     * @param SessionStateTarget $target Original socket and pending frame
     * @return ?SessionStateTarget Work still waiting for an eligible visit, if any
     * @throws HilosException When an owner read, write or signal fails
     * @throws NativeLogicException When a project item factory rejects a runtime row
     */
    private function visitSessionState(string $acceptKey, SessionStateTarget $target): ?SessionStateTarget
    {
        $application = $target->application;
        $frame = $application->frame;
        if ($application->refused || !SessionStateRecipients::isCurrent($frame)) {
            $application->refused = true;
            $this->forgetSessionStateInitiator($application);
            return null;
        }
        if ($application->initiator?->ended === true && $application->initiator->handshakeConfirmation() === false) {
            unset($application->applied[$frame->initiatorAcceptKey()]);
            $this->forgetSessionStateInitiator($application);
        }
        $registry = Hilos::$rt->sessionConnectionsRegistry();
        if ($registry === null) {
            return null;
        }
        $connection = $registry[$acceptKey];
        if (!$target->stillAddresses($connection) || $connection?->isUnregisterOwed()) {
            return null;
        }
        if (!$this->sessionConnectionIsKnown($connection) || !$this->sessionVisitIsReady($connection, $frame)) {
            return $target;
        }
        if ($application->identity === null) {
            if ($frame->userId !== null) {
                $this->prepareSessionHandshake($frame->userId);
            }
            $identity = $this->handshakeIdentity($frame);
            if ($identity->selfId !== $frame->userId) {
                // The identity projection still uses a session mirror that can lag the committed row.
                return $target;
            }
            $application->identity = $identity;
        }

        if ($connection === null) {
            $connection = $registry->actions->register($acceptKey, $frame->userId, $frame->sessionToken, $frame->sessionId);
            $target->visit->connection = $connection;
            if ($frame->userId !== null) {
                Hilos::$ac?->identifyBrowserSessionUser($frame->sessionToken, $frame->userId);
            }
        } else {
            /** @var HilosSessionConnectionActions $actions */
            $actions = $connection->actions;
            $actions->applySessionIdentity(
                $frame->sessionId, $frame->userId, $frame->sessionToken, $this->resetSessionMemberships($connection, $frame),
            );
            $target->visit->connection = $connection;
            $target->visit->changedComposer = $target->changesComposer();
        }
        $this->beforeSessionHandshake($acceptKey, $frame);
        // The visit holds its confirmation weakly, so this continuation keeps it for as long as it is owed.
        $confirm = $target->visit->awaitHandshake($connection->membershipGeneration);
        $this->sendHandshakeResponse(
            $this->sessionHandshakeSignalName(), $acceptKey, $application->identity, $frame,
            function (bool $applied) use ($confirm, $acceptKey, $frame): void {
                $confirm($applied);
                if ($applied) {
                    $this->afterSessionHandshake($acceptKey, $frame);
                }
            },
        );
        $application->applied[$acceptKey] = $target->visit;

        return null;
    }

    /**
     * Finds the still applicable visits whose handshakes allow their effects to leave.
     *
     * @param SessionStateApplication $application Frame whose visits are being completed
     * @return ?array<string, SessionStateVisit> Confirmed addresses and their visits, or null while an applicable visit is waiting
     * @throws HilosException When a live connection or retained projection cannot be read
     */
    private function confirmedSessionStateAddresses(SessionStateApplication $application): ?array
    {
        if ($application->refused) {
            return [];
        }

        $frame = $application->frame;
        $visits = $application->applied;
        $initiator = $frame->initiatorAcceptKey();
        if ($initiator !== null && $application->initiator !== null) {
            $visits[$initiator] = $application->initiator;
        }
        $registry = Hilos::$rt->sessionConnectionsRegistry();
        if ($registry === null) {
            return [];
        }
        $confirmed = [];
        $waiting = false;
        foreach ($visits as $acceptKey => $visit) {
            if ($visit->ended === false) {
                $waiting = true;
                continue;
            }
            $connection = $registry[$acceptKey];
            if ($connection === null || !$this->sessionConnectionIsKnown($connection) || !$visit->matchesConnection($connection, $frame)) {
                unset($application->applied[$acceptKey]);
                if ((string)$acceptKey === $initiator) {
                    $this->forgetSessionStateInitiator($application);
                }
                continue;
            }
            $pending = $this->sessionStateTargets[$acceptKey] ?? null;
            if ($pending !== null && $pending->stillAddresses($connection) && $pending->changesIdentity()) {
                continue;
            }
            $confirmation = $visit->handshakeConfirmation();
            if ($confirmation === null) {
                $waiting = true;
            } elseif ($confirmation) {
                $confirmed[$acceptKey] = $visit;
            } else {
                unset($application->applied[$acceptKey]);
                if ((string)$acceptKey === $initiator) {
                    $this->forgetSessionStateInitiator($application);
                }
            }
        }

        return $waiting ? null : $confirmed;
    }

    /**
     * Sends the ordered effects of the frame after its applicable handshakes: the rotation ticket, the
     * access reassessment, the action reply. The reassessment waits for the worker's RT writes, so the
     * reply takes a turn behind them as well and never leaves the worker first.
     *
     * @param SessionStateApplication $application Frame whose visits have finished
     * @param array<string, SessionStateVisit> $applied Current addresses with confirmed handshakes, and their visits
     * @throws HilosException When the persisted identity or a final effect cannot be read or queued
     */
    private function finishSessionState(SessionStateApplication $application, array $applied): void
    {
        $frame = $application->frame;
        if ($applied === [] || !SessionStateRecipients::isCurrent($frame)) {
            return;
        }

        $initiator = $frame->initiatorAcceptKey();
        $visit = $application->initiator;
        $current = null;
        if ($initiator !== null && $visit !== null && isset($applied[$initiator])) {
            // The worker can release these effects after this application's addressed wait is gone.
            $current = static function () use ($initiator, $visit, $frame): bool {
                if ($visit->handshakeConfirmation() !== true || ($registry = Hilos::$rt?->sessionConnectionsRegistry()) === null) {
                    return false;
                }

                try {
                    return $visit->matchesConnection($registry[$initiator], $frame);
                } catch (RtCollectionNotReadableException | RtActionsStateCollectionNullException) {
                    return false;
                }
            };
            $this->handOverRotationTicket($frame, $initiator, $current);
        }
        $this->reassessSessionPages(
            $frame,
            array_map(strval(...), array_keys($applied)),
            array_map(strval(...), array_keys(array_filter($applied, static fn (SessionStateVisit $visit): bool => $visit->changedComposer))),
        );
        if ($current !== null) {
            $this->answerLibraryAction($frame, $initiator, $current);
        }
    }

    /**
     * Hands a browser its rotated-cookie ticket after sign-in, sign-out, remote session
     * termination or replacement of a dead cookie (HIL-582, HIL-1126).
     *
     * The connection owner sends it after the handshake. The browser reconnects as soon
     * as it holds the ticket, so the identity must reach its old socket first.
     * A frame carrying a ticket names exactly one socket, its rightful holder.
     *
     * @param SessionStateSignalData $frame Session state that may carry a rotation
     * @param string $acceptKey Original ticket holder
     * @param Closure(): bool $current Whether the confirmed visit still applies
     * @throws InvalidArgumentException When the rotation signal cannot be named
     */
    private function handOverRotationTicket(SessionStateSignalData $frame, string $acceptKey, Closure $current): void
    {
        $ticket = $frame->rotationTicket;
        if ($ticket === null) {
            return;
        }

        $this->queueSessionStateEffect(
            HilosSignalConstants::HILOS_SESSION_ROTATE,
            $acceptKey,
            new SessionRotateSignalData($ticket),
            $current,
        );
    }

    /**
     * Answers the sign-in action the frame finished, when somebody is waiting on it.
     *
     * The library deferred its own ack so the connection owner could send it after the
     * identity (HIL-622). A frame without a request id has no pending ack. The initial
     * OAuth action, for instance, was acked when the browser was sent to the provider.
     *
     * The reply goes on exactly as the library serialized it ({@see RelayedActionReplyDTO}): a
     * sign-in outcome, or the code-send reply of a profile window (HIL-1186), which is not one.
     *
     * It has a guard of its own over the visit's: the ticket holds the visit's guard too, and the tab's
     * limit needs to know when this reply alone has left the worker.
     *
     * @param SessionStateSignalData $frame Session state that may end a tracked action
     * @param string $acceptKey Original action initiator
     * @param Closure(): bool $current Whether the confirmed visit still applies
     * @throws InvalidArgumentException When the reply signal cannot be named
     */
    private function answerLibraryAction(SessionStateSignalData $frame, string $acceptKey, Closure $current): void
    {
        $action = $frame->action;
        $requestId = $frame->requestId;
        if ($action === null || $requestId === null) {
            return;
        }

        $outcome = $frame->outcome;
        $reply = $outcome === null ? null : new RelayedActionReplyDTO($outcome);
        $guard = static fn (): bool => $current();
        $this->sessionStateLeavingReplies[$acceptKey] = [...$this->leavingReplies($acceptKey), WeakReference::create($guard)];
        $this->queueSessionStateEffect(
            SignalConstants::ACTION_SUCCESS,
            $acceptKey,
            new PageActionSuccessSignalData($action, $requestId, reply: $reply?->toArray()),
            $guard,
            inRtTurn: true,
        );
    }

    /**
     * @param string $name Signal for the socket that initiated the effect
     * @param string $acceptKey Original socket address
     * @param SignalDataInterface $data Ticket or action success payload
     * @param Closure(): bool $current Whether the confirmed visit still applies
     * @param bool $inRtTurn Whether the effect leaves the worker behind the RT writes streamed before it
     * @throws InvalidArgumentException When the signal cannot be named
     */
    private function queueSessionStateEffect(
        string $name, string $acceptKey, SignalDataInterface $data, Closure $current, bool $inRtTurn = false,
    ): void {
        Hilos::$sr->queueGuardedSignal(
            $this->getAgentSignalSource(),
            new SignalType(SignalTypeConstants::WS_USER),
            new SignalName($name),
            new WebSocketSignalData($data, targetAcceptKey: $acceptKey),
            $current,
            inRtTurn: $inRtTurn,
        );
    }
}
