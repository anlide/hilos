<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/**
 * @internal One bounded native bucket of a local RT metadata map.
 * @template TValue
 */
final class RtMetadataBucket
{
    /** @var array<string, TValue> Leaf values */
    public array $values = [];

    /** @var ?array<int, self<TValue>> Children by radix slot, absent on a leaf */
    public ?array $children = null;
}
