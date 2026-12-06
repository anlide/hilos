<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;

/** One leader-side stop obligation, retained through acknowledgement and rejoin. */
final class PlacementStop
{
    /** Encoded once when this exact obligation is created. */
    public readonly string $packedOrder;
    public bool $sent = false;
    /** A refusal publication took ownership of this Stop's admission. */
    public bool $dependsOnRefusal = false;

    /** A positioned dependent request still owns the outcome, even after it has been read. */
    public bool $awaitingRefusalOutcome = false;

    /**
     * Matching hosted report received while the positioned attempt still owns the outcome.
     *
     * @var ?Closure(PeerStopAgentDTO, Closure(PeerRequestOutcome, ?Closure=): void, Closure(): void, Closure(): bool): void
     */
    public ?Closure $reportedRefusalRoute = null;

    /** Advances for each submission, including a repeat inside a query prefix. */
    public int $sendAttempt = 0;

    /** @var ?string Query sent in the same outbound turn as this stop */
    public ?string $queryId = null;

    /** Most recent rejoin that selected this Stop, with a receipt shared by its group. */
    public ?PlacementStopReplay $replay = null;

    /**
     * @param string $nodeId Host ordered to stop
     * @param PeerStopAgentDTO $order Exact command issued to the host
     * @param int $ordinal Insertion order of the address in the obligation set
     */
    public function __construct(public readonly string $nodeId, public readonly PeerStopAgentDTO $order, public readonly int $ordinal)
    {
        $this->packedOrder = $order->toJson();
    }

    /**
     * @param ?PlacementRecord $record Registry record still awaiting this stop
     * @return bool Whether the stop belongs to this assignment and host
     */
    public function matches(?PlacementRecord $record): bool
    {
        $id = $this->order->placementId;

        return $record?->nodeId === $this->nodeId
            && ($id === null ? $record->placementId === null : $id->equals($record->placementId));
    }

    /** Read this order's share of a positioned replay before using its attempt or query. */
    public function applyReplay(): void
    {
        $replay = $this->replay;
        if ($replay === null || !$replay->positioned) {
            return;
        }
        $this->replay = null;
        if ($this->sendAttempt < $replay->attempt) {
            $this->sendAttempt = $replay->attempt;
            $this->sent = true;
            $this->queryId = $replay->queryId;
        }
    }

    /** Withdraw this unnumbered copy and preserve any earlier numbered replay. */
    public function withdrawReplay(): void
    {
        $this->applyReplay();
        $this->replay?->withdraw($this->ordinal);
        $this->replay = null;
    }
}
