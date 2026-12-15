<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Request\PeerPendingRequest;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerMarkedPayload;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerPreparedPayload;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Core\Daemon\ActionRequestSource;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;

/** A validated control or data frame at transport admission. */
final readonly class PeerPackedFrame
{
    /**
     * @param string|PeerMarkedPayload $json Packed main frame
     * @param PeerWriteLane $lane Writer destination of the main frame
     * @param string|PeerFrameReply|null $slot Numbered type or compact refusal of the main frame, or null for a link-local line
     * @param ?PeerPendingRequest $request Sender request to stamp at admission
     * @param array<string, true> $groups Local order keys of the packed control
     * @param bool $freezeTransport Whether writer and retirement work shares the freeze budget
     */
    private function __construct(
        public string|PeerMarkedPayload $json,
        public PeerWriteLane $lane,
        public string|PeerFrameReply|null $slot,
        public ?PeerPendingRequest $request,
        public array $groups,
        private bool $freezeTransport,
    ) {
    }

    /**
     * An ordinary failure preparing a tracked browser action's refusal leaves delivery with its sender.
     *
     * @param PeerServer $server Owner of local refusal callbacks
     * @param ?PeerNodeSession $destination Exact outbound generation, when authenticated
     * @param PeerDTO $frame Original frame determining delivery
     * @param string|PeerPreparedPayload $json Serialized payload or shared fragments of a numbered publication
     * @param ?PeerPendingRequest $request Request waiting for its session position
     * @param bool $freezeTransport Whether writer and retirement work shares the freeze budget
     * @param list<string> $additionalAgentKeys Recipient-local agent addresses covered by the frame
     * @return ?self Frame with its original RT mark, or null after a packing refusal
     * @throws RandomException When preparing the numbered frame cannot obtain entropy
     */
    public static function pack(
        PeerServer $server, ?PeerNodeSession $destination, PeerDTO $frame, string|PeerPreparedPayload $json, ?PeerPendingRequest $request,
        bool $freezeTransport = false,
        array $additionalAgentKeys = [],
    ): ?self {
        if ($json === PeerDTO::JSON_ENCODING_FAILURE) {
            Logger::warning("Peer send refused: JSON encoding failed for {$frame->getType()}");
            return null;
        }
        $delivery = $frame->frameDelivery();
        if ($json instanceof PeerPreparedPayload) {
            $after = $delivery->carriesAfter() ? PeerSessionWire::afterPrefix($destination?->outgoingRtRevision() ?? 0) : '';
            $json = new PeerMarkedPayload($json, $after);
        } elseif ($delivery->carriesAfter()) {
            try {
                $json = PeerSessionWire::packAfter($json, $delivery, $destination?->outgoingRtRevision() ?? 0);
            } catch (PeerTransportException $failure) {
                Logger::warning($failure->getMessage());
                return null;
            }
        }
        $lane = $delivery->writeLane();
        try {
            $slot = $server->frameSlot($frame, $lane);
        } catch (Throwable $failure) {
            if ($failure instanceof RandomException || $request !== null || !$frame instanceof PeerSignalDTO
                || ActionRequestSource::trackedAction($frame->signal) === null) {
                throw $failure;
            }
            Logger::warning("Peer action send refused during frame preparation: {$failure->getMessage()}");
            return null;
        }
        return new self(
            $json, $lane, $slot, $request, PeerLink::outgoingAgentGroups($frame, $additionalAgentKeys), $freezeTransport,
        );
    }

    /**
     * @param PeerSession $session Exact generation taking the numbered subsequence in wire order
     * @param ?Closure(int, PeerSendAdmission): void $committed Records the disposition before the writer is notified
     * @param ?Closure(Throwable, bool): void $offerFailed Handles an admission notification failure
     * @return PeerSendAdmission Disposition of the main frame
     * @throws InvalidArgumentException When a retained position cannot form its envelope
     * @throws LogicException When the session has ended
     */
    public function sendTo(PeerSession $session, ?Closure $committed = null, ?Closure $offerFailed = null): PeerSendAdmission
    {
        if ($this->slot === null) {
            return PeerSendAdmission::Refused;
        }
        $request = $this->request;
        $record = $request === null ? $committed : static function (int $first, PeerSendAdmission $admission) use ($request, $committed): void {
            if ($admission !== PeerSendAdmission::Refused) {
                $request->sequence = $first;
            }
            $committed?->__invoke($first, $admission);
        };
        return $session->send($this->json, $this->slot, $this->groups, $record, $offerFailed, $this->freezeTransport);
    }
}
