<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Generator;

/** Process-local selection cursor owned by a source pass or the accepted restart. */
final readonly class DrainPlacementSearch
{
    /**
     * @param Generator<int, ?DrainPlacementChoice> $steps Steps pausing before each paid operation and at each ready decision
     * @param Closure(): int $revision Current revision of facts that can affect this decision
     * @param Closure(DrainPlacementChoice): bool $fitCurrent Addressed check of a positive decision
     */
    public function __construct(private Generator $steps, private Closure $revision, private Closure $fitCurrent)
    {
    }

    /** @return bool Whether the published decision's basis still holds */
    public function isCurrent(): bool
    {
        return $this->steps->key() === ($this->revision)();
    }

    /** @return Closure(): bool Freshness of the offered decision without retaining the ranking cursor */
    public function decisionBasis(): Closure
    {
        $basis = $this->steps->key();
        $revision = $this->revision;
        return static fn (): bool => $basis === $revision();
    }

    /**
     * @param int $budget Steps left in this placement portion
     * @param Closure(): bool $bound Whether the running portion still owns its binding
     * @return ?DrainPlacementChoice Finished decision when there is a step left to consume it
     */
    public function advance(int &$budget, Closure $bound): ?DrainPlacementChoice
    {
        while ($budget > 0 && $bound()) {
            --$budget;
            $choice = $this->steps->current();
            if ($choice !== null && $this->isCurrent() && ($this->fitCurrent)($choice)) {
                return $choice;
            }
            $this->steps->next();
        }
        return null;
    }
}
