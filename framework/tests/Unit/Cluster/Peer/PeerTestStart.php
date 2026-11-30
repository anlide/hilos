<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

/**
 * Hand-built handshakes share this start so a second link from the same peer stays a duplicate.
 */
final class PeerTestStart
{
    public const string SAME = '0000000000000001';
}
