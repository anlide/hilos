<?php

declare(strict_types=1);

namespace Hilos\Runtime\State\Collection;

use Hilos\Runtime\State\Item\HilosUsedStringGroup;
use OutOfBoundsException;

/** @extends RtStates<HilosUsedStringGroup> */
final class HilosUsedStringGroups extends RtStates
{
    public const string STATE_CLASS = HilosUsedStringGroup::class;

    /**
     * @param ?string $groupKey Catalog group key or null for a missing key
     * @return ?HilosUsedStringGroup First-use record if present
     */
    public function get(?string $groupKey): ?HilosUsedStringGroup
    {
        return parent::get($groupKey);
    }

    /**
     * @param mixed $offset Required catalog group key
     * @return HilosUsedStringGroup First-use record
     * @throws OutOfBoundsException When the group has no record
     */
    public function offsetGet(mixed $offset): HilosUsedStringGroup
    {
        return parent::offsetGet($offset)
            ?? throw new OutOfBoundsException("Used string group not found: {$offset}");
    }
}
