<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\HilosException;

/**
 * Supplies a family of service key rows.
 */
interface ServiceKeyOwnerInterface
{
    /**
     * @return list<ServiceKeyRow> Current rows in the family's declaration order
     * @throws HilosException When the family cannot read the current key state
     */
    public function rows(): array;
}
