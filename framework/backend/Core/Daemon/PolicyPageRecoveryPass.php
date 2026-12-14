<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;

/** Finite registration and pending-address cutoffs for one published start. */
final class PolicyPageRecoveryPass
{
    public ?int $after = null;

    /**
     * @param int $through Last serving registration eligible for this fact
     * @param int $sourceWatermark Last pending address visible when the fact was offered
     * @param Closure(string, string, int): Generator<int, ?PendingPageRecoveryAddress> $addresses Pending address cohort
     */
    public function __construct(
        public readonly int $through,
        public readonly int $sourceWatermark,
        public readonly Closure $addresses,
    ) {
    }
}
