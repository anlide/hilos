<?php

declare(strict_types=1);

namespace Hilos\Socket\WebSocket\Delivery;

use Closure;
use Generator;
use Hilos\Cluster\Placement\PageMirrorProof;
use Hilos\Core\Daemon\PendingPageIndex;
use Hilos\Core\Daemon\PendingPageRecoveryAddress;
use Hilos\Core\Daemon\PolicyPageRecoveryInterest;

/** An opening can owe a new mirror independently of any worker return. */
final class PolicyPageRecoverySource
{
    /** @var ?array<int, PendingPageRecoveryAddress> Original pending addresses once visited */
    public ?array $addresses = null;

    /** @var ?array{int, int} Freeze and pending address revisions admitted before enqueue */
    public ?array $revision = null;

    /** Freeze owning the single pending wake for this source. */
    public ?int $boundary = null;

    /** @var Closure(): void $wake Enqueues one guarded admission pass for this opening */
    public Closure $wake;

    public bool $scheduled = false;

    /**
     * @param Closure(): ?array<string, mixed> $currentParams Full params while this opening still needs its mirror
     * @param Closure(): ?PageMirrorProof $currentProof Usable launch at the original address
     * @param ?Generator<int, ?PendingPageRecoveryAddress> $candidates Pending attempts visible when the start was offered
     * @param PolicyPageRecoveryInterest $interest Original address to wake when proof returns
     */
    public function __construct(
        public readonly Closure $currentParams,
        public readonly Closure $currentProof,
        public ?Generator $candidates,
        private readonly PolicyPageRecoveryInterest $interest,
    ) {
    }

    /** Sleeps until this address produces another usable launch fact. */
    public function awaitProof(): void
    {
        $this->interest->parked[$this] = $this->wake;
    }

    /** Retires the proof wake once guarded admission can proceed. */
    public function forgetProofWait(): void
    {
        unset($this->interest->parked[$this]);
    }

    /**
     * @param PendingPageIndex $pages Original pending address and freeze owner
     * @param string $acceptKey Socket whose recovery was admitted
     * @param string $page Page of the current opening
     * @return bool Whether the latest address and freeze revisions still admit the writer
     */
    public function ready(PendingPageIndex $pages, string $acceptKey, string $page): bool
    {
        if ($this->revision !== $pages->recoveryGuardRevision($acceptKey, $page)) {
            ($this->wake)();
            return false;
        }
        return true;
    }
}
