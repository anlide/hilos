<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Fixtures;

use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Entity;

/** Mounts an explicit Entity map for lightweight trigger fixtures without loading the full Chat schema. */
final class MinimalJournalDbContext extends HilosDbContext
{
    /**
     * @param array<string, class-string<Entity>> $entities Mounted Entity classes keyed by collection key
     */
    public function __construct(
        private readonly array $entities,
    ) {
        parent::__construct();
    }

    /** @return array<string, class-string<Entity>> Mounted Entity classes for schema and journal discovery */
    public function getMountedEntities(): array
    {
        return $this->entities;
    }
}
