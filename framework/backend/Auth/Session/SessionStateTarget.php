<?php

declare(strict_types=1);

namespace Hilos\Auth\Session;

use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Runtime\View\Item\HilosSessionConnection;

/** A socket and its identity at the moment the connection owner accepted a SessionState. */
final readonly class SessionStateTarget
{
    private ?int $sessionId;
    private ?int $userId;
    private ?string $token;

    /**
     * @param SessionStateApplication $application The accepted frame's remaining effects
     * @param ?HilosSessionConnection $connection The original socket row, if already registered
     * @param SessionStateVisit $visit Result awaited by replies to this socket
     */
    public function __construct(
        public SessionStateApplication $application,
        private ?HilosSessionConnection $connection,
        public SessionStateVisit $visit = new SessionStateVisit(),
    ) {
        $this->sessionId = $connection?->sessionId;
        $this->userId = $connection?->userId;
        $this->token = $connection?->sessionToken;
    }

    /** @return bool Whether applying the frame ends the original composer's authority */
    public function changesComposer(): bool
    {
        return $this->sessionId !== $this->application->frame->sessionId || $this->userId !== $this->application->frame->userId;
    }

    /** @return bool Whether the frame supersedes the previous session identity */
    public function changesIdentity(): bool
    {
        return $this->changesComposer() || $this->token !== $this->application->frame->sessionToken;
    }

    /**
     * @param SessionStateSignalData $frame New projection for the address
     * @param ?HilosSessionConnection $current Current socket row
     * @return bool Whether the new projection can complete the same handshake obligation
     */
    public function canReplaceWith(SessionStateSignalData $frame, ?HilosSessionConnection $current): bool
    {
        $previous = $this->application->frame;
        return $this->stillAddresses($current) && $previous->sessionId === $frame->sessionId
            && $previous->userId === $frame->userId && $previous->sessionToken === $frame->sessionToken;
    }

    /**
     * @param ?SessionStateVisit $visit Handshake awaited by a pending reply at this address
     * @return bool Whether the same visit or a still applicable earlier handshake can serve the reply
     */
    public function servesReplyAt(?SessionStateVisit $visit): bool
    {
        return $visit === $this->visit || ($visit?->handshakeConfirmation() !== false
            && $visit?->matchesConnection($this->connection, $this->application->frame));
    }

    /**
     * @param ?HilosSessionConnection $current Connection read by the owner for this visit
     * @return bool Whether the accepted target still addresses the same row and identity
     */
    public function stillAddresses(?HilosSessionConnection $current): bool
    {
        if ($current === null) {
            return $this->connection === null;
        }

        return $this->connection !== null && $this->connection->sameIncarnation($current)
            && $this->sessionId === $current->sessionId && $this->userId === $current->userId
            && $this->token === $current->sessionToken;
    }
}
