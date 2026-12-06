<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Core\Router\PageSubscription;
use Hilos\Core\Router\SignalSource;
use Hilos\Hilos;
use WeakReference;

/** A synthetic subscribe can refuse only the registration that moved to its new owner. */
final class PageRerouteRefusalSource extends SignalSource
{
    /** @var WeakReference<PageSubscription> Original registration, without retaining its route parameters */
    private readonly WeakReference $original;

    /**
     * @param PageSubscription $subscription Registration bound before the peer send
     */
    public function __construct(PageSubscription $subscription)
    {
        parent::__construct(self::DAEMON);
        $this->original = WeakReference::create($subscription);
    }

    /**
     * @param string $acceptKey Connection addressed by the refusal
     * @return ?PageSubscription Original registration while it still owns the address
     */
    public function currentRegistration(string $acceptKey): ?PageSubscription
    {
        $current = Hilos::$sr?->pageSubscription($acceptKey);

        return $current === $this->original->get() ? $current : null;
    }
}
