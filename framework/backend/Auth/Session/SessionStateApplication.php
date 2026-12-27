<?php

declare(strict_types=1);

namespace Hilos\Auth\Session;

use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;

/** Unfinished effects of one SessionState already delivered to the connection owner. */
final class SessionStateApplication
{
    public ?HandshakeResponseSignalData $identity = null;
    public bool $refused = false;

    /** @var array<string, SessionStateVisit> Visits that queued a handshake for this frame */
    public array $applied = [];

    public ?SessionStateVisit $initiator = null;

    private ?string $replyFrameFingerprint = null;

    /**
     * @param SessionStateSignalData $frame Delivered identity and any reply it carries
     * @param int $remaining Number of accepted addresses still awaiting a decision
     */
    public function __construct(
        public SessionStateSignalData $frame,
        public int $remaining,
    ) {
    }

    /**
     * @param SessionStateSignalData $frame Incoming frame for the pending request
     * @return bool Whether it exactly repeats the accepted frame
     */
    public function repeatsReplyFrame(SessionStateSignalData $frame): bool
    {
        return $this->replyFrameFingerprint === null
            ? $this->frame->toArray() === $frame->toArray()
            : $this->replyFrameFingerprint === hash('sha256', serialize($frame->toArray()));
    }

    /**
     * @param SessionStateSignalData $frame Incoming frame at the ticket's original address
     * @return bool Whether it repeats the projection and ticket still held without an action reply
     */
    public function repeatsTicketFrame(SessionStateSignalData $frame): bool
    {
        return $this->frame->requestId === null && $this->frame->rotationTicket === $frame->rotationTicket
            && $this->frame->toArray() === array_replace($frame->toArray(), ['requestId' => null, 'action' => null, 'outcome' => null]);
    }

    /**
     * Keeps the original frame for admitted effects until one of them is dropped.
     * Other visits can still need the projection after its addressed effects end.
     *
     * @param bool $ticket Whether this frame still owes its rotation ticket
     * @param bool $reply Whether this frame still owes its action reply
     * @throws InvalidArgumentException When the projection cannot be represented as a session state
     */
    public function keepAddressedEffects(bool $ticket, bool $reply): void
    {
        if (!$ticket && !$reply) {
            $this->initiator = null;
        }
        $frame = $this->frame;
        if (!$reply) {
            $this->replyFrameFingerprint = null;
        } elseif (!$ticket && $frame->rotationTicket !== null) {
            // A replay of this pending request must not bring back its retired ticket.
            $this->replyFrameFingerprint = hash('sha256', serialize($frame->toArray()));
        }
        if (($ticket || $frame->rotationTicket === null)
            && ($reply || ($frame->requestId === null && $frame->action === null && $frame->outcome === null))) {
            return;
        }

        $this->frame = new SessionStateSignalData(
            sessionToken: $frame->sessionToken,
            sessionId: $frame->sessionId,
            userId: $frame->userId,
            acceptKeys: $frame->acceptKeys,
            pendingAck: $frame->pendingAck,
            pendingAuthStep: $frame->pendingAuthStep,
            rotationTicket: $ticket ? $frame->rotationTicket : null,
            requestId: $reply ? $frame->requestId : null,
            action: $reply ? $frame->action : null,
            outcome: $reply ? $frame->outcome : null,
            accountBlocked: $frame->accountBlocked,
            accountStanding: $frame->accountStanding,
            accessLossReason: $frame->accessLossReason,
            acceptLanguage: $frame->acceptLanguage,
            connectionCountry: $frame->connectionCountry,
            pageOrigin: $frame->pageOrigin,
            reassessUserPages: $frame->reassessUserPages,
        );
    }
}
