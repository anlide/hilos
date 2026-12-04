<?php

declare(strict_types=1);

namespace Hilos\Cluster\Exception;

use Hilos\Cluster\Placement\PlacementTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Throwable;

/** Native registration failed for this incarnation of a leader's retry. */
final class PlacementRetryRegistrationException extends EventLoopException
{
    /** Original selection, fit, start or send exception that produced this waiting record. */
    public ?Throwable $attemptFailure = null;

    /**
     * @param string $agentId Address of the waiting placement
     * @param PlacementTimer $timer Logical retry whose native registration failed
     * @param EventLoopException $failure Original registration error
     * @param int $authority Leadership generation that requested registration
     * @param int $binding Native loop generation that refused it
     */
    public function __construct(
        public readonly string $agentId,
        public readonly PlacementTimer $timer,
        EventLoopException $failure,
        public readonly int $authority,
        public readonly int $binding,
    ) {
        parent::__construct($failure->getMessage(), previous: $failure);
    }
}
