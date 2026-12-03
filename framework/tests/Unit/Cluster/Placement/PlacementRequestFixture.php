<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Socket\DeliveryOutcome;
use WeakMap;

/** Supplies the transport ends of placement requests in isolated coordinator tests. */
trait PlacementRequestFixture
{
    /** @var ?WeakMap<PeerDTO, Closure(PeerRequestOutcome): void> Sender callbacks by original request */
    private ?WeakMap $requestHandlers = null;

    /** @var list<array{string, PeerRequestOutcome}> Remote requests answered by the coordinator */
    public array $outcomes = [];

    public function request(string $nodeId, PeerDTO $frame, Closure $onOutcome): void
    {
        $this->requestHandlers ??= new WeakMap();
        $this->requestHandlers[$frame] = $onOutcome;
        $this->sendToNode($nodeId, $frame);
    }

    /** Return a verdict on a particular outgoing request, including a deliberately late one. */
    public function answerRequest(PeerPlacementRequestDTO $request, PeerPlacementVerdictDTO $reply): void
    {
        $this->completeRequest($request, new PeerRequestOutcome(DeliveryOutcome::Done, reply: $reply->withAuthorityTerm($request->authorityTerm)));
    }

    /** Deliver the transport's result to the handler installed for this request. */
    public function completeRequest(PeerPlacementRequestDTO $request, PeerRequestOutcome $outcome): void
    {
        ($this->requestHandlers[$request])($outcome);
    }

    /** Give the leader a separate answer handle per incoming request and record the replies in send order. */
    public function receivePlacementRequest(ClusterPlacement $placement, string $nodeId, PeerPlacementRequestDTO $frame): void
    {
        $reply = new PeerRequestReply(function (PeerRequestOutcome $outcome) use ($nodeId): void {
            $this->outcomes[] = [$nodeId, $outcome];
            if ($outcome->reply !== null) {
                $this->sendToNode($nodeId, $outcome->reply);
            }
        });
        $placement->onPlacementRequest($nodeId, $frame, $reply);
        $reply->returned();
    }
}
