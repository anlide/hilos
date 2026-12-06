<?php

declare(strict_types=1);

namespace Hilos\Cluster\Exception;

use Hilos\Cluster\Placement\PlacementSelection;
use Hilos\Cluster\Placement\PlacementTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Throwable;

/** Native registration failed for this incarnation of a leader's retry. */
final class PlacementRetryRegistrationException extends EventLoopException
{
    /** Original selection, fit, start or send exception that produced this waiting record. */
    public ?Throwable $attemptFailure = null;

    /**
     * @param PlacementSelection $selection Exact waiting placement and refusal at registration
     * @param PlacementTimer $timer Logical retry whose native registration failed
     * @param EventLoopException $failure Original registration error
     */
    public function __construct(
        public readonly PlacementSelection $selection,
        public readonly PlacementTimer $timer,
        EventLoopException $failure,
    ) {
        parent::__construct($failure->getMessage(), previous: $failure);
    }
}
