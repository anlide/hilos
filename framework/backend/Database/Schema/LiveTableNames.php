<?php

declare(strict_types=1);

namespace Hilos\Database\Schema;

/** @internal */
final readonly class LiveTableNames
{
    /**
     * @param list<string> $names Exact live base table names, sorted by name
     * @param bool $foldCase Whether to fold case for lookups, false when there are no names to match
     */
    public function __construct(
        public array $names,
        public bool $foldCase,
    ) {
    }
}
