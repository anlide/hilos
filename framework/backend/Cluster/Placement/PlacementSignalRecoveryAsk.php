<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** The local FIFO's scope while it observes its outgoing placement request. */
final class PlacementSignalRecoveryAsk
{
    public bool $superseded = false;

    public bool $waitsForStart = true;

    /**
     * @param PlacementAsk $request Exact outgoing request
     * @param PlacementId $order Last confirmed local worker
     * @param int $generation Placement authority at admission
     */
    public function __construct(public readonly PlacementAsk $request, public readonly PlacementId $order, public readonly int $generation)
    {
    }
}
