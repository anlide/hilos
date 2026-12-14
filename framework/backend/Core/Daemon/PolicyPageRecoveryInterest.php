<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Socket\WebSocket\Delivery\PolicyPageRecoverySource;
use Iterator;
use WeakMap;

/** Recovery work private to the socket master's continuous interest in this address. */
final class PolicyPageRecoveryInterest
{
    public ?PolicyPageRecoveryPass $pass = null;

    /** @var ?Iterator<PolicyPageRecoverySource, Closure(): void> Proof waiters eligible on the latest cue */
    public ?Iterator $wake = null;

    /** @var WeakMap<PolicyPageRecoverySource, Closure(): void> Openings parked on missing proof */
    public readonly WeakMap $parked;

    public function __construct()
    {
        $this->parked = new WeakMap();
    }

    /** Makes existing proof waiters eligible without copying them. */
    public function cue(): void
    {
        if ($this->wake?->valid() !== true && count($this->parked) !== 0) {
            $this->wake = $this->parked->getIterator();
        }
    }
}
