<?php

declare(strict_types=1);

namespace Hilos\Auth\Impersonation;

use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsActionContext;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\View\Item\Session;
use Hilos\Hilos;

/**
 * Who works inside someone else's account on a connection, read where it is written (HIL-1170).
 *
 * The marker lives on the session row ({@see Session::$impersonatorUserId})
 * and nowhere in the runtime: a field on the connection row would have to be written by every
 * project's own connection writer. The sessions are read process-wide already, so the row is at
 * hand for action attribution on receipt and for access checks during dispatch.
 */
final class Takeover
{
    /**
     * The administrator working inside someone else's account on this connection.
     *
     * @param string $acceptKey Connection asked about
     * @return ?int Administrator behind the takeover, or null when the connection is inside none
     * @throws DatabaseException When the session row cannot be read
     * @throws LogicException When the session collection is not configured
     * @throws InvalidArgumentException When a loaded session object does not match its collection
     */
    public static function administratorBehind(string $acceptKey): ?int
    {
        $connection = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);
        if ($connection?->userId === null || $connection->sessionId === null) {
            return null;
        }

        if (!isset(Hilos::$db->sessions[$connection->sessionId])) {
            return null;
        }

        return Hilos::$db->sessions[$connection->sessionId]->impersonatorUserId;
    }

    /**
     * Resolves evidence from the identity confirmed by the accepting master.
     *
     * @param string $actionKey Key of the accepted attempt
     * @param AnalyticsActionContext $context Identity and timestamp at acceptance
     * @return ?AnalyticsActionActor Evidence, or null when the session no longer confirms that identity
     * @throws DatabaseException When the session row cannot be read
     * @throws LogicException When the session collection is not configured
     * @throws InvalidArgumentException When a loaded session object does not match its collection
     * @throws ItemNotFoundException When a session found by the optional read cannot be fetched
     */
    public static function resolveActionActor(string $actionKey, AnalyticsActionContext $context): ?AnalyticsActionActor
    {
        if ($context->userId === null) {
            return new AnalyticsActionActor($actionKey, AnalyticsActionActorKind::Guest, null, null, $context->ts);
        }

        if ($context->sessionId !== null) {
            $session = Hilos::$db->sessions[$context->sessionId] ?? null;
            if ($session === null || $session->userId !== $context->userId) {
                return null;
            }

            $administratorId = $session->impersonatorUserId;
            if ($administratorId !== null && $administratorId !== $context->userId) {
                return new AnalyticsActionActor($actionKey, AnalyticsActionActorKind::Takeover, $administratorId, $context->userId, $context->ts);
            }
        }

        return new AnalyticsActionActor($actionKey, AnalyticsActionActorKind::Account, $context->userId, null, $context->ts);
    }
}
