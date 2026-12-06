<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Socket\Server\WorkerServer;
use WeakMap;

/** The thaw of one published handover row still to be admitted to the worker streams. */
final class RtReplicaHandoverThaw
{
    /** @var list<array{RtReplicaDeparture, float}> Exact losses whose worker notice follows this thaw */
    public array $losses = [];

    /** @var ?WeakMap<WorkerServer, int> Last original slot of any of these losses on each roster */
    public ?WeakMap $lastWorkerSlots = null;

    /**
     * @param string $collectionKey Published collection
     * @param string $stateId Published row
     */
    public function __construct(public readonly string $collectionKey, public readonly string $stateId)
    {
    }
}
