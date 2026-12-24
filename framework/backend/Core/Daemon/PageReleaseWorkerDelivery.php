<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Socket\Client\WorkerClient;

/** Write receipt on the original worker selected for a page release. */
final class PageReleaseWorkerDelivery
{
    private ?ConnectionOrderWrite $write = null;

    /**
     * @param WorkerClient $worker Original IPC
     * @param string $message Original serialized release without the delimiter
     */
    public function __construct(
        private readonly WorkerClient $worker,
        private readonly string $message,
    ) {
    }

    /**
     * @param ConnectionsOrder $order Exact opening whose record ends with the write
     * @param ConnectionsApplied $identity Original publisher of the opening
     * @param Closure(): bool $isCurrent Authority of the session accepting the order
     * @return ConnectionOrderResult Result on the originally selected IPC
     */
    public function deliver(ConnectionsOrder $order, ConnectionsApplied $identity, Closure $isCurrent): ConnectionOrderResult
    {
        if (!$isCurrent()) {
            return ConnectionOrderResult::Deferred;
        }
        if ($this->write?->complete) {
            return ConnectionOrderResult::Applied;
        }
        if ($this->worker->getSocket() === null) {
            return ConnectionOrderResult::Absent;
        }
        if ($this->write?->started !== true && !$this->worker->hasPeerPageOpening($order, $identity)) {
            return ConnectionOrderResult::Absent;
        }
        if ($this->write === null || $this->write->refused) {
            $this->write = $this->worker->sendPageReleaseOrder($this->message, $order, $identity, $isCurrent);
        }
        return ConnectionOrderResult::Deferred;
    }
}
