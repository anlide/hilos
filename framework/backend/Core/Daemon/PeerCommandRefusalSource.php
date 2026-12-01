<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Core\Router\SignalSource;

/** Return address held by this queued refusal through a membership change. */
final class PeerCommandRefusalSource extends SignalSource
{
    /** @param ?string $remoteOrigin Node holding the console, or null for a local caller */
    public function __construct(public readonly ?string $remoteOrigin)
    {
        parent::__construct(self::DAEMON);
    }
}
