<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

/** An immutable JSON list or object that exposes its entries without copying them. */
final readonly class FreezeJsonContainer
{
    /**
     * @param iterable<array-key, mixed> $entries Entries at the pinned publication
     * @param bool $object Whether the wire preserves keys, including for an empty container
     */
    public function __construct(public iterable $entries, public bool $object)
    {
    }
}
