<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Core\Router\PageSubscription;
use WeakReference;

/** A viewer whose Integrations page was answered by this worker. */
final class ClusterServiceKeyViewer
{
    /** @var ?WeakReference<PageSubscription> Exact serving mirror, bound after the first response */
    public ?WeakReference $mirror = null;

    /** Whether the socket still needs fresh confirmation to count in the lease. */
    public bool $suspended = false;

    /** Latest complete snapshot that confirmed this socket. */
    public ?float $lastConfirmedAt = null;

    /** A refusal released the lease and a whole answer is needed to serve the mirror again. */
    public bool $refused = false;

    /** A complete projection is owed after the socket's route returned. */
    public bool $presenceOwed = false;

    /**
     * @param string $page Page that opened the lease
     * @param float $admittedAt Local time used to distinguish subsequent membership changes
     */
    public function __construct(public readonly string $page, public readonly float $admittedAt)
    {
    }

    /** @param PageSubscription $subscription The exact worker mirror of this answer */
    public function bindMirror(PageSubscription $subscription): void
    {
        $this->mirror = WeakReference::create($subscription);
    }
}
