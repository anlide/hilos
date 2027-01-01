<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal The answer for one participant group or for all of them. */
final readonly class AnalyticsVisitCubeCount
{
    /** Whether some evidence behind the answer is incomplete. Always true without an exact number. */
    public bool $incomplete;

    /**
     * @param ?int $visits Exact number of visits, null when the evidence does not give one
     * @param bool $incomplete Whether an exact number rests on incomplete evidence
     */
    public function __construct(public ?int $visits, bool $incomplete)
    {
        $this->incomplete = $incomplete || $visits === null;
    }
}
