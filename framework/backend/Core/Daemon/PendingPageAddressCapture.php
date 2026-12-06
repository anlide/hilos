<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;

/** Keeps one finite address observation alive until its last membership or socket cursor leaves. */
final readonly class PendingPageAddressCapture
{
    /**
     * @param int $revision Ledger revision that bounds which retired addresses the fact can see
     * @param Closure(int): void $release Releases the observation without walking its addresses
     */
    public function __construct(public int $revision, private Closure $release)
    {
    }

    public function __destruct()
    {
        ($this->release)($this->revision);
    }
}
