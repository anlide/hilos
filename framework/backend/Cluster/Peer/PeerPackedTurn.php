<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\Request\PeerPendingRequest;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerUploadStream;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Utils\Logger;

/** A validated main frame and the ordered prefix that must precede it. */
final readonly class PeerPackedTurn
{
    /**
     * @param string $json Packed main frame
     * @param PeerWriteLane $lane Writer destination of the main frame
     * @param string|PeerFrameReply|null $slot Numbered type or compact refusal of the main frame, or null for a link-local line
     * @param PeerPlacementPrefix|PeerMixedTurn|null $batch Complete ordered turn including the main frame, when it has a prefix
     * @param ?PeerPendingRequest $request Sender request to stamp at admission
     */
    private function __construct(
        public string $json,
        public PeerWriteLane $lane,
        public string|PeerFrameReply|null $slot,
        public PeerPlacementPrefix|PeerMixedTurn|null $batch,
        public ?PeerPendingRequest $request = null,
    ) {
    }

    /**
     * @param PeerServer $server Owner of the mixed turn's release queue
     * @param PeerDTO $frame Main frame determining RT order and session numbering
     * @param string $json Main frame packed by the sender
     * @param ?PeerPendingRequest $request Request waiting for this turn to be numbered
     * @return ?self Complete turn, or null if any of its frames could not be packed
     */
    public static function pack(PeerServer $server, PeerDTO $frame, string $json, ?PeerPendingRequest $request = null): ?self
    {
        $prefix = $frame instanceof PeerPlacementQueryDTO ? $frame->orderedPrefix : [];
        if ($json === PeerDTO::JSON_ENCODING_FAILURE || ($prefix instanceof PeerPlacementPrefix && !$prefix->valid)) {
            Logger::warning("Peer send refused: JSON encoding failed in the {$frame->getType()} turn");
            return null;
        }
        $slot = $server->frameSlot($frame, $lane);
        if ($prefix instanceof PeerPlacementPrefix) {
            return new self($json, $lane, $slot, $prefix->withQuery($json, $frame->getType()));
        }
        if ($prefix === []) {
            return new self($json, $lane, $slot, null, $request);
        }
        $turn = $server->newMixedTurn();
        foreach ($prefix as $item) {
            if (PeerUploadStream::carries($item)) {
                Logger::warning("Peer send refused: {$item->getType()} needs its own upload position");
                return null;
            }
            $line = $item->toJson();
            if ($line === PeerDTO::JSON_ENCODING_FAILURE) {
                Logger::warning("Peer send refused: JSON encoding failed in the {$frame->getType()} turn");
                return null;
            }
            $itemSlot = $server->frameSlot($item, $itemLane);
            $turn->append($line, $itemSlot, $itemLane);
        }
        $turn->append($json, $slot, $lane);
        return new self($json, $lane, $slot, $turn->hasLines() ? $turn : $turn->numbered);
    }

    /**
     * Keep the original turn alive through numbering and its position callback.
     * It owns the snapshot used to prepare a deferred prefix.
     *
     * @return ?self Packed turn authorized to take positions now, or null for a withdrawn turn
     */
    public function forAdmission(): ?self
    {
        if (!$this->batch instanceof PeerPlacementPrefix) {
            return $this;
        }
        $batch = $this->batch->forAdmission();
        return match ($batch) {
            null => null,
            $this->batch => $this,
            default => new self($this->json, $this->lane, $this->slot, $batch, $this->request),
        };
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
        if ($this->batch instanceof PeerMixedTurn) {
            return $this->batch->numbered->sendTo($session);
        }
        if ($this->request !== null) {
            $this->request->sequence = $session->counters()->sent + 1;
        }
        return $this->batch?->sendTo($session) ?? $session->send($this->json, $this->slot);
    }
}
