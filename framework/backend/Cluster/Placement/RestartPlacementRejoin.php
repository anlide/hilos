<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

/** Evidence from the returning host of one unsettled replacement, pending its complete report. */
final class RestartPlacementRejoin
{
    public bool $workerStarted = false;
}
