<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;

/** Shared fragments of one numbered publication, after the opening brace. */
final class PeerPreparedPayload
{
    public readonly int $bytes;

    /**
     * @param list<string> $parts Exact JSON fragments after the opening brace
     * @param ?Closure(Generator<int, ?int>): void $retire Owner of their final release
     */
    public function __construct(public readonly array $parts, ?Closure $retire = null)
    {
        $this->bytes = 1 + array_sum(array_map(strlen(...), $parts));
        if ($retire !== null) {
            FreezePayloadRetirement::bind($this, $retire);
        }
    }

    /** Releases the shared fragments only after the publisher and all positions relinquish them. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->parts);
    }
}
