<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

/**
 * Hand-built handshakes share this start so a second link from the same peer stays a duplicate.
 */
final class PeerTestStart
{
    public const string SAME = '0000000000000001';
    /** A later start of the same peer: its hello ends the session of the earlier one */
    public const string RESTARTED = '0000000000000002';
}
