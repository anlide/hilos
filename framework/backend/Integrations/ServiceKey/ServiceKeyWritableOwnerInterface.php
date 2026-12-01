<?php

declare(strict_types=1);

namespace Hilos\Integrations\ServiceKey;

use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\HilosException;
use SensitiveParameter;

/**
 * Supplies service keys and stores overrides for the rows it declares settable.
 */
interface ServiceKeyWritableOwnerInterface extends ServiceKeyOwnerInterface
{
    /**
     * @param string $code Stable code of a settable row owned by this source
     * @param string $value New value, trimmed by the catalog
     * @param SignalSourceInterface $source Owning agent's signal source
     * @throws TableActionException When the owner refuses this key or value
     * @throws HilosException When the owner cannot store the value
     */
    public function set(string $code, #[SensitiveParameter] string $value, SignalSourceInterface $source): void;
}
