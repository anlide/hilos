<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\Request\PeerPendingRequest;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Utils\Logger;

/** A validated serialized frame waiting for its transport turn. */
final readonly class PeerPackedTurn
{
    /**
     * @param string $json Packed main frame
     * @param PeerWriteLane $lane Writer destination of the main frame
     * @param string|PeerFrameReply|null $slot Numbered type or compact refusal of the main frame, or null for a link-local line
     * @param ?PeerPendingRequest $request Sender request to stamp at admission
     */
    private function __construct(
        public string $json,
        public PeerWriteLane $lane,
        public string|PeerFrameReply|null $slot,
        public ?PeerPendingRequest $request = null,
    ) {
    }

    /**
     * @param PeerServer $server Owner of the frame's transport route
     * @param PeerDTO $frame Main frame determining RT order and session numbering
     * @param string $json Main frame packed by the sender
     * @param ?PeerPendingRequest $request Request waiting for this turn to be numbered
     * @return ?self Packed frame, or null if encoding failed
     */
    public static function pack(PeerServer $server, PeerDTO $frame, string $json, ?PeerPendingRequest $request = null): ?self
    {
        if ($json === PeerDTO::JSON_ENCODING_FAILURE) {
            Logger::warning("Peer send refused: JSON encoding failed in the {$frame->getType()} turn");
            return null;
        }
        $slot = $server->frameSlot($frame, $lane);
        return new self($json, $lane, $slot, $request);
    }

    /**
     * @param PeerSession $session Exact generation taking the numbered subsequence in wire order
     * @return PeerSendAdmission Disposition of the main frame
     * @throws InvalidArgumentException When a retained position cannot form its envelope
     * @throws LogicException When the session has ended
     */
    public function sendTo(PeerSession $session): PeerSendAdmission
    {
        if ($this->slot === null) {
            return PeerSendAdmission::Refused;
        }
        if ($this->request !== null) {
            $this->request->sequence = $session->counters()->sent + 1;
        }
        return $session->send($this->json, $this->slot);
    }
}
