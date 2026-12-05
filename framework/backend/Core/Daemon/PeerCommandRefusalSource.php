<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Core\Router\SignalSource;

/** Original return address carried by a queued peer command outcome. */
final class PeerCommandRefusalSource extends SignalSource
{
    /**
     * @param ?string $remoteOrigin Node holding the console, or null for a local caller
     * @param ?Closure(): bool $returnRoute Whether the original peer session still carries the return route
     */
    public function __construct(public readonly ?string $remoteOrigin, public readonly ?Closure $returnRoute = null)
    {
        parent::__construct(self::DAEMON);
    }
}
