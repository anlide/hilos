<?php

declare(strict_types=1);

namespace Hilos\Auth\Session;

use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Core\Action\ActionHostInterface;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\DTO\RelayedActionReplyDTO;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\View\Collection\HilosSessionConnections;

/**
 * Resolves a library frame at the owner of the connections. A token the session has left can
 * still carry a connecting tab's guest state or the result of an action another tab submitted.
 */
final class SessionStateRecipients
{
    /**
     * A direct project handler owes a tracked cancellation its answer even after rotation.
     * A frame that can register a named address must match storage before it reaches token peers.
     *
     * @param ActionHostInterface $owner Project agent delivering the reply
     * @param SessionStateSignalData $frame State or action result reported by the library
     * @param HilosSessionConnections $connections The owner's current registry
     * @return list<string> Sockets to update, empty for an action result alone, a stale opening or no eligible sockets
     * @throws HilosException When the registry, stored session or reply cannot be processed
     */
    public static function beginProjectDelivery(
        ActionHostInterface $owner,
        SessionStateSignalData $frame,
        HilosSessionConnections $connections,
    ): array {
        if (self::isAddressedOnly($frame) && ($frame->requestId !== null || $frame->action !== null || $frame->outcome !== null)) {
            self::answerAction($owner, $frame);
            return [];
        }

        if ($frame->sessionId !== null
            && array_any($frame->acceptKeys, static fn (string $key): bool => !isset($connections[$key]))
            && !self::isCurrent($frame)) {
            return [];
        }

        return self::acceptKeys($frame, $connections);
    }

    /**
     * @param ActionHostInterface $owner Project agent delivering the reply
     * @param SessionStateSignalData $frame Library result with the original caller's correlation
     * @throws InvalidArgumentException When the reply signal cannot be named
     */
    public static function answerAction(ActionHostInterface $owner, SessionStateSignalData $frame): void
    {
        $acceptKey = $frame->initiatorAcceptKey();
        if ($frame->action === null || $frame->requestId === null || $acceptKey === null) {
            return;
        }

        $owner->sendActionSuccess(
            $acceptKey,
            $frame->action,
            $frame->requestId,
            $frame->outcome === null ? null : new RelayedActionReplyDTO($frame->outcome),
        );
    }

    /**
     * @param SessionStateSignalData $frame Session reported by the library
     * @return bool Whether the stored identity matches, or the frame names neither a session nor a person
     * @throws HilosException When the session row cannot be read
     */
    public static function isCurrent(SessionStateSignalData $frame): bool
    {
        return $frame->sessionId === null ? $frame->userId === null
            : Hilos::$db->sessions->matchesStoredIdentity($frame->sessionId, $frame->userId, $frame->sessionToken);
    }

    /**
     * @param SessionStateSignalData $frame State and addresses reported by the library
     * @param HilosSessionConnections $connections The recipient's current connection registry
     * @return list<string> Named eligible sockets, with token peers appended for ordinary frames
     * @throws HilosException When the connection registry or a connection's session cannot be read
     */
    public static function acceptKeys(SessionStateSignalData $frame, HilosSessionConnections $connections): array
    {
        if (!self::isAddressedOnly($frame)) {
            return $connections->acceptKeysForSessionFrame($frame->acceptKeys, $frame->sessionToken);
        }

        return array_values(array_filter(
            $frame->acceptKeys,
            static fn (string $acceptKey): bool => self::canApply($frame, $connections[$acceptKey]?->sessionId),
        ));
    }

    /**
     * @param SessionStateSignalData $frame State reported by the library
     * @param ?int $sessionId Session id currently recorded for this socket, or null when it has none
     * @return bool Whether the guest answer can still be applied; ordinary frames keep their recipient's own checks
     */
    public static function canApply(SessionStateSignalData $frame, ?int $sessionId): bool
    {
        return $sessionId === null || !self::isAddressedOnly($frame);
    }

    /**
     * @param SessionStateSignalData $frame State reported by the library
     * @return bool Whether the token gives no authority to include neighboring tabs
     */
    private static function isAddressedOnly(SessionStateSignalData $frame): bool
    {
        return $frame->sessionId === null && $frame->userId === null;
    }
}
