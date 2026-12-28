<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Agents;

use Demo\EcommerceShop\Agents\Hilos\SessionsLibraryAgent;
use Demo\EcommerceShop\Constants\AgentType;
use Demo\EcommerceShop\Constants\EcommerceShopSignalConstants;
use Demo\EcommerceShop\Core\Router\DTO\AccountCartSendSignalData;
use Demo\EcommerceShop\Core\Router\DTO\GuestCartSendSignalData;
use Demo\EcommerceShop\Core\Router\DTO\GuestCartTransferWakeSignalData;
use Demo\EcommerceShop\Groups\CartGroup;
use Demo\EcommerceShop\Hilos;
use Demo\EcommerceShop\Runtime\View\Context\EcommerceShopRtContext;
use Hilos\Auth\Session\AbstractSessionConnectionsAgent;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Auth\Session\SessionStateRecipients;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Page\PageAccessReassessment;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\HilosException;
use Hilos\Runtime\View\Item\HilosSessionConnection;
use LogicException as NativeLogicException;

/**
 * Monopolistic ecommerce-shop worker that owns the main page subscription and the
 * WebSocket lifecycle signals.
 *
 * Session identity is the framework's, and a library's too: the cookie is resolved by
 * {@see SessionsLibraryAgent}, which says what the session is in one frame, and this agent
 * tracks the socket as a runtime connection of that session. A visitor without an account is
 * an anonymous session and stays nameless - the demo sends no guest identity, and the one thing
 * of its own on a session row is the guest's cart, held by {@see GuestCartsLibraryAgent}; an
 * account is created by signing up or minted by {@see CliCommands::ADMIN_CREATE}.
 * The name the home page shows is the session's own, so this agent holds no person rows.
 *
 * The frame is applied by the framework's connection owner ({@see AbstractSessionConnectionsAgent}):
 * one write of the row, the handshake, the rotation ticket, the page reassessment and the action
 * reply, with a write the runtime refuses carried to a later tick. What this demo adds is the cart:
 * a tab whose identity stays is first compared with the cart group its session holds now, each tab
 * joins that group ({@see CartGroup}) behind its handshake, and the cart's owner is asked to tell
 * the group the cart. The saved guest cart transfer is woken by every frame naming a session row,
 * also when no tab of the session is left. Only an opening whose session has moved on wakes nothing.
 */
final class EcommerceShopAgent extends AbstractSessionConnectionsAgent
{
    /** @var array<string, list<TruthSourceOperation>> Who is on the wire */
    public const array OWNS_RT = [EcommerceShopRtContext::connections => TruthSourceOperation::BY_KIND];

    public const array READS_DB = [HilosDbContext::sessions];

    public const string AGENT_TYPE = AgentType::ECOMMERCE_SHOP;

    // The session frame is declared HERE and not in the library, which is what routes it to
    // this agent: a destination is taken from whoever names a signal, and the library naming
    // its own outgoing frame would send it back to itself. The sweep frame is not declared
    // here: the one thing of this demo's own on a session row is the guest's cart, so the guest
    // carts library declares it, and the carts of swept sessions go there.
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_SESSION_STATE => SessionStateSignalData::class,
    ];

    /**
     * @var array<string, EcommerceShopCartComparison> Latest cart comparison asked for a tab whose identity stays, by address.
     *      One lives from its request to the visit that reads it, inside this instance, and no other process
     *      reads it, so it stays here and not in Hilos::$rt.
     */
    private array $cartComparisons = [];

    /**
     * @var array<string, AccountCartSendSignalData|GuestCartSendSignalData> Carts to ask their owners for on the next tick,
     *      by cart group. One lives from a join receipt to the next tick of this instance, and no other
     *      process reads it, so it stays here and not in Hilos::$rt.
     */
    private array $cartRequests = [];

    /**
     * Routes the session state frame this agent owns, and wakes the saved guest cart transfer behind it.
     *
     * The transfer is woken whatever became of the frame - applied, waiting for a later tick, refused or
     * left without a tab: its record is the transfer's own and tells the cart group the cart itself. Only an
     * opening whose session has moved on wakes nothing: the frame of the session's present state does.
     *
     * @param AgentSignalData $data Agent signal wrapper with the inner payload to dispatch
     * @param string $sender Sender in full - source, then agent type, then index, as {@see SignalSource::describe()} spells it (unused)
     * @param string $name Agent signal name
     * @throws AgentUnknownSignalException When signal name is not supported by this agent
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws InvalidArgumentException When a signal of the answer cannot be named
     * @throws NativeLogicException When the runtime item factory rejects a connection
     * @throws HilosException On database or runtime failure
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_SESSION_STATE:
                $state = $data->data;
                if (!$state instanceof SessionStateSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, SessionStateSignalData::class, $state);
                }

                try {
                    $this->applySessionState($state);
                } finally {
                    $this->wakeCartTransfer($state);
                }
                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /** @return string The shop's handshake response signal name */
    protected function sessionHandshakeSignalName(): string
    {
        return EcommerceShopSignalConstants::HANDSHAKE_RESPONSE;
    }

    /**
     * Asks each cart's owner once for the joins confirmed since the previous tick.
     *
     * The owner sends the cart, not this agent: the owner is the one writer of the cart's rows, and a
     * snapshot sent from here would not be ordered against the ones it sends after each change.
     *
     * @throws InvalidArgumentException When a request signal cannot be named
     */
    protected function beforeSessionStateTick(): void
    {
        foreach ($this->cartRequests as $cartGroup => $cart) {
            unset($this->cartRequests[$cartGroup]);
            $this->askForCart($cart);
        }
    }

    /**
     * @param string $acceptKey Closed WebSocket connection
     * @param ?HilosSessionConnection $connection Last row for the closed browser (unused)
     */
    protected function beforeSessionConnectionUnregister(string $acceptKey, ?HilosSessionConnection $connection): void
    {
        unset($this->cartComparisons[$acceptKey]);
    }

    /**
     * Drops the comparisons and cart requests of the stopped instance. The connection rows outlive it
     * and are reconciled against the master's socket roster when the agent returns.
     */
    protected function onSessionConnectionsStop(): void
    {
        $this->cartComparisons = [];
        $this->cartRequests = [];
    }

    /**
     * Holds the write of a tab whose person and guest session stay until the socket's node has compared
     * its cart group with the one the session holds now.
     *
     * One request per tab and wanted group: an attempt that finds the same group asked on the row's
     * generation waits for that answer, and another wanted group asks again and leaves the earlier
     * answer without a reader. A change of person or of guest session resets the memberships by itself,
     * so nothing is compared for it, nor for a tab that has no row yet.
     *
     * @param ?HilosSessionConnection $connection Live row awaiting the identity write, if present
     * @param SessionStateSignalData $frame Accepted session state the visit is about to write
     * @return bool Whether the write needs no comparison or its comparison has been answered
     * @throws HilosException When the session's cart cannot be read or the comparison cannot be requested
     */
    protected function sessionVisitIsReady(?HilosSessionConnection $connection, SessionStateSignalData $frame): bool
    {
        if ($connection === null || $connection->userId !== $frame->userId
            || ($frame->userId === null && $connection->sessionId !== $frame->sessionId)) {
            return true;
        }

        $acceptKey = $connection->acceptKey;
        $cart = $this->cartOf($frame);
        $cartGroup = $cart === null ? null : self::cartGroupOf($cart);
        $generation = $connection->membershipGeneration;
        $comparison = $this->cartComparisons[$acceptKey] ?? null;
        if ($comparison === null || $comparison->cartGroup !== $cartGroup || $comparison->generation !== $generation) {
            $comparison = new EcommerceShopCartComparison($cartGroup, $generation);
            $this->cartComparisons[$acceptKey] = $comparison;
            GroupMembership::request(
                $acceptKey, $this->getAgentSignalSource(),
                new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, $generation, $cartGroup, family: CartGroup::NAME),
                static function (?ConnectionOrderResult $result) use ($comparison): void {
                    $comparison->outcome = $result;
                    $comparison->answered = true;
                },
                fn (): bool => ($this->cartComparisons[$acceptKey] ?? null) === $comparison,
            );
        }

        return $comparison->answered;
    }

    /**
     * @param HilosSessionConnection $connection Live row about to change
     * @param SessionStateSignalData $frame Accepted session state
     * @return bool Whether the guest session is replaced or the tab holds another cart than the session does now
     */
    protected function resetSessionMemberships(HilosSessionConnection $connection, SessionStateSignalData $frame): bool
    {
        return ($frame->userId === null && $connection->sessionId !== $frame->sessionId)
            || ($this->cartComparisons[$connection->acceptKey] ?? null)?->outcome === ConnectionOrderResult::Different;
    }

    /**
     * Forgets the tab's comparison only now: a refused write is attempted again, and still needs its answer.
     *
     * @param string $acceptKey Address whose row now carries the frame's identity
     * @param SessionStateSignalData $frame Accepted session state the visit wrote (unused)
     */
    protected function beforeSessionHandshake(string $acceptKey, SessionStateSignalData $frame): void
    {
        unset($this->cartComparisons[$acceptKey]);
    }

    /**
     * Puts the tab in the group of the cart its session holds now, and notes that cart for its owner
     * once the socket's node confirms the join. A session that holds no cart joins nothing.
     *
     * @param string $acceptKey Address whose handshake was confirmed
     * @param SessionStateSignalData $frame Accepted session state the visit wrote
     * @throws HilosException When the session's cart cannot be read
     * @throws InvalidArgumentException When the join cannot be named
     */
    protected function afterSessionHandshake(string $acceptKey, SessionStateSignalData $frame): void
    {
        $cart = $this->cartOf($frame);
        if ($cart === null) {
            return;
        }

        $cartGroup = self::cartGroupOf($cart);
        GroupMembership::join(
            $acceptKey, $cartGroup, $this->getAgentSignalSource(), CartGroup::NAME,
            function (?ConnectionOrderResult $result) use ($cartGroup, $cart): void {
                if ($result === ConnectionOrderResult::Applied) {
                    $this->cartRequests[$cartGroup] = $cart;
                }
            },
        );
    }

    /**
     * A change of rights reaches every tab of the person. Otherwise only the tabs whose identity changed
     * are decided again: a new tab reads its verdict on its first subscribe.
     *
     * @param SessionStateSignalData $frame Session state whose handshakes are confirmed
     * @param list<string> $applied Addresses with a confirmed handshake for this frame (unused)
     * @param list<string> $changedComposers Those of them whose existing row changed session or author on this frame
     * @throws InvalidArgumentException When the announcement cannot be named
     */
    protected function reassessSessionPages(SessionStateSignalData $frame, array $applied, array $changedComposers): void
    {
        if ($frame->reassessUserPages && $frame->userId !== null) {
            PageAccessReassessment::forUser($frame->userId);
        } else {
            PageAccessReassessment::forConnections($changedComposers);
        }
    }

    /**
     * @param AccountCartSendSignalData|GuestCartSendSignalData $cart Cart of a person or of a guest session
     * @return string Group its tabs join
     */
    private static function cartGroupOf(AccountCartSendSignalData|GuestCartSendSignalData $cart): string
    {
        return $cart instanceof AccountCartSendSignalData
            ? CartGroup::forUser($cart->userId)
            : CartGroup::forSession($cart->sessionId, $cart->cartEpoch);
    }

    /**
     * Names the cart the frame's session holds now: the person's for a signed-in session, the guest
     * cart of its current epoch for any other. The epoch is read at the call, not carried by the frame.
     *
     * @param SessionStateSignalData $frame Session state naming the person or the session row
     * @return AccountCartSendSignalData|GuestCartSendSignalData|null Request for that cart, or null for a frame
     *     naming neither a person nor a stored guest session
     * @throws HilosException When the session row cannot be read
     */
    private function cartOf(SessionStateSignalData $frame): AccountCartSendSignalData|GuestCartSendSignalData|null
    {
        if ($frame->userId !== null) {
            return new AccountCartSendSignalData($frame->userId);
        }
        if ($frame->sessionId === null) {
            return null;
        }
        $cartEpoch = Hilos::$db->sessions->activeGuestCartEpoch($frame->sessionId, $frame->sessionToken);

        return $cartEpoch === null ? null : new GuestCartSendSignalData($frame->sessionId, $cartEpoch);
    }

    /**
     * @param SessionStateSignalData $frame Session whose guest cart transfer may resume
     * @throws HilosException When the stored session of a tab without a row cannot be read
     * @throws InvalidArgumentException When the wake signal cannot be named
     */
    private function wakeCartTransfer(SessionStateSignalData $frame): void
    {
        // An opening whose session moved on before its tab got a row starts no cart work.
        if ($frame->sessionId === null
            || (array_any($frame->acceptKeys, static fn (string $key): bool => !isset(Hilos::$rt->connections[$key]))
                && !SessionStateRecipients::isCurrent($frame))) {
            return;
        }

        $this->sendToAgent(
            EcommerceShopSignalConstants::GUEST_CART_TRANSFER_WAKE,
            new GuestCartTransferWakeSignalData($frame->sessionId),
        );
    }

    /**
     * Asks the owner of a cart to tell its group the whole cart: the person's agent for an account,
     * the guest carts library for a guest session.
     *
     * @param AccountCartSendSignalData|GuestCartSendSignalData $cart Cart joined by the tabs
     * @throws InvalidArgumentException When the request signal cannot be named
     */
    private function askForCart(AccountCartSendSignalData|GuestCartSendSignalData $cart): void
    {
        $this->sendToAgent(
            $cart instanceof AccountCartSendSignalData
                ? EcommerceShopSignalConstants::ACCOUNT_CART_SEND
                : EcommerceShopSignalConstants::GUEST_CART_SEND,
            $cart,
        );
    }
}
