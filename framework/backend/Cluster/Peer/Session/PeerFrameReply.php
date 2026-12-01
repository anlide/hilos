<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;

/** An existing waiter's refusal, captured without the request payload. */
final readonly class PeerFrameReply
{
    /**
     * @param string $frameType Packed DTO type of the position that owns this reply
     * @param Closure(string, ?string): void $refuse Answers for the destination and the leader known at session end
     */
    public function __construct(public string $frameType, public Closure $refuse)
    {
    }
}
