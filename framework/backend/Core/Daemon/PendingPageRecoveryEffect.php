<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;

/** One deferred effect owned by its original page until its exact freeze releases it. */
final readonly class PendingPageRecoveryEffect
{
    /**
     * @param string $acceptKey Original connection address
     * @param string $page Original open page
     * @param SignalHoldIndex $scope Effects still owned by that connection and page
     * @param SignalHoldIndex $batch Effects held by the same freeze, or ready after its release
     * @param Closure(SignalDispatch): Generator<int, void> $resume Work still owed by the original fact
     */
    public function __construct(
        public string $acceptKey,
        public string $page,
        public SignalHoldIndex $scope,
        public SignalHoldIndex $batch,
        public Closure $resume,
    ) {
    }
}
