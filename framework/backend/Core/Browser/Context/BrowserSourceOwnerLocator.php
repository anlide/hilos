<?php

declare(strict_types=1);

namespace Hilos\Core\Browser\Context;

use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Router\PageSubscription;

/**
 * Finds the agent that serves a subscription, when that agent answers for rows of its own (HIL-2699).
 *
 * On a live delivery the browser context holds the subscription and not the agent behind it. The
 * process where the agents live implements this ({@see WorkerManager}) and hands itself to the
 * context at its start.
 */
interface BrowserSourceOwnerLocator
{
    /**
     * @param PageSubscription $subscription Subscription whose rows are being built
     * @return ?BrowserSourceOwner Agent of this process serving it; null when there is none or it owns no source rows
     */
    public function sourceOwnerServing(PageSubscription $subscription): ?BrowserSourceOwner;
}
