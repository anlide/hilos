<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Socket\DeliveryOutcome;
use WeakMap;

/** Supplies the transport ends of placement requests in isolated coordinator tests. */
trait PlacementRequestFixture
{
    /** @var ?WeakMap<PeerDTO, list<Closure(PeerRequestOutcome): void>> Sender callbacks in submission order for each frame */
    private ?WeakMap $requestHandlers = null;

    public bool $holdPlaceAdmission = false;

    /** @var ?Closure(string, PeerDTO): void Reenters after the frame took a session position */
    public ?Closure $whenPositioned = null;

    /** @var ?Closure(Closure(): void): void Captures a Stop turn before its admission check */
    public ?Closure $deferStopAdmission = null;

    /** @var list<Closure(): void> Place request turns waiting before their admission check */
    private array $heldPlaceAdmissions = [];

    /** @var list<array{string, PeerRequestOutcome}> Remote requests answered by the coordinator */
    public array $outcomes = [];

    /** @var list<array{string, PeerRequestOutcome}> Place orders answered by this host */
    public array $placeOutcomes = [];

    public function request(
        string $nodeId, PeerDTO $frame, Closure $onOutcome, ?Closure $mayAdmit = null, ?Closure $positionAssigned = null,
    ): void {
        if ($this->holdPlaceAdmission && $frame instanceof PeerPlaceAgentDTO) {
            $this->heldPlaceAdmissions[] = fn () => $this->request($nodeId, $frame, $onOutcome, $mayAdmit, $positionAssigned);
            return;
        }
        if ($this->deferStopAdmission !== null && $frame instanceof PeerStopAgentDTO) {
            ($this->deferStopAdmission)(fn () => $this->request($nodeId, $frame, $onOutcome, $mayAdmit, $positionAssigned));
            return;
        }
        if ($mayAdmit !== null && !$mayAdmit()) {
            $onOutcome(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            return;
        }
        $this->requestHandlers ??= new WeakMap();
        $handlers = $this->requestHandlers[$frame] ?? [];
        $handlers[] = $onOutcome;
        $this->requestHandlers[$frame] = $handlers;
        if ($this->sendToNode($nodeId, $frame)) {
            $positionAssigned?->__invoke();
            $this->whenPositioned?->__invoke($nodeId, $frame);
        } elseif ($frame instanceof PeerPlaceAgentDTO) {
            $onOutcome(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        }
    }

    /** Lets the fake transport take the turns it held before admission. */
    public function releasePlaceAdmissions(): void
    {
        $this->holdPlaceAdmission = false;
        $held = $this->heldPlaceAdmissions;
        $this->heldPlaceAdmissions = [];
        foreach ($held as $admit) {
            $admit();
        }
    }

    /** Return a verdict on a particular outgoing request, including a deliberately late one. */
    public function answerRequest(PeerPlacementRequestDTO $request, PeerPlacementVerdictDTO $reply): void
    {
        $this->completeRequest($request, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $reply->withAuthorityTerm($request->authorityTerm)));
    }

    /** Deliver the transport's result to the handler installed for this request. */
    public function completeRequest(PeerDTO $request, PeerRequestOutcome $outcome, int $attempt = 0): void
    {
        ($this->requestHandlers[$request][$attempt])($outcome);
    }

    /** Completes the latest request for this exact Stop on the fixture's current route. */
    public function answerStopRequest(PeerStopAgentDTO $stop): void
    {
        $callbacks = $this->requestHandlers[$stop] ?? [];
        array_last($callbacks)?->__invoke(new PeerRequestOutcome(DeliveryOutcome::Done, reply: $stop->stoppedStatus()));
    }

    /** Records the reply and preserves the fixture's single ordered log of status facts. */
    public function receivePlaceRequest(ClusterPlacement $placement, string $nodeId, PeerPlaceAgentDTO $frame): void
    {
        $reply = new PeerRequestReply(function (PeerRequestOutcome $outcome) use ($nodeId): void {
            $this->placeOutcomes[] = [$nodeId, $outcome];
            if ($outcome->reply !== null) {
                $this->sendToNode($nodeId, $outcome->reply);
            }
        });
        PlaceRequestFixture::receive($placement, $nodeId, $frame, $reply);
    }

    /** Admit a stop with its own reply handle and record its nested status alongside other placement facts. */
    public function receiveStopRequest(
        ClusterPlacement $placement, string $nodeId, PeerStopAgentDTO $frame, bool $recordReplyAsFrame = true,
    ): void {
        $reply = $this->recordRequestReply($nodeId, $recordReplyAsFrame);
        $placement->onStopAgent($nodeId, $frame, $reply);
        $reply->returned();
    }

    /** Give the leader a separate answer handle per incoming request and record the replies in send order. */
    public function receivePlacementRequest(ClusterPlacement $placement, string $nodeId, PeerPlacementRequestDTO $frame): void
    {
        $reply = $this->recordRequestReply($nodeId, true);
        $placement->onPlacementRequest($nodeId, $frame, $reply);
        $reply->returned();
    }

    private function recordRequestReply(string $nodeId, bool $recordReplyAsFrame): PeerRequestReply
    {
        return new PeerRequestReply(function (PeerRequestOutcome $outcome) use ($nodeId, $recordReplyAsFrame): void {
            $this->outcomes[] = [$nodeId, $outcome];
            if ($recordReplyAsFrame && $outcome->reply !== null) {
                $this->sendToNode($nodeId, $outcome->reply);
            }
        });
    }
}
