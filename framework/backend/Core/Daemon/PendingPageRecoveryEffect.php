<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;

/** One deferred effect owned by its original page until the awaited fact releases it. */
final readonly class PendingPageRecoveryEffect
{
    /**
     * @param string $acceptKey Original connection address
     * @param string $page Original open page
     * @param SignalHoldIndex $scope Effects still owned by that connection and page
     * @param SignalHoldIndex $batch Effects waiting for the same fact, or ready after it arrived
     * @param Closure(SignalDispatch): Generator<int, void> $resume Work still owed by the original fact
     * @param ?int $placementSourceId Exact pending address awaiting placement confirmation
     * @param ?string $placementAgentId Agent whose confirmed start wakes this return
     */
    public function __construct(
        public string $acceptKey,
        public string $page,
        public SignalHoldIndex $scope,
        public SignalHoldIndex $batch,
        public Closure $resume,
        public ?int $placementSourceId = null,
        public ?string $placementAgentId = null,
    ) {
    }
}
