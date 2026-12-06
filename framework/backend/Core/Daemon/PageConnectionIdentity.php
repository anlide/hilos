<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Core\Browser\Context\ConnectionIdentity;

/** A physical socket's uninterrupted observation of the two sources that identify its page. */
final readonly class PageConnectionIdentity
{
    /**
     * @param ?PageHandoffIdentity $handoff Confirmed runtime row, when available
     * @param ?ConnectionIdentity $browser Person confirmed by the browser context
     */
    public function __construct(public ?PageHandoffIdentity $handoff, public ?ConnectionIdentity $browser)
    {
    }
}
