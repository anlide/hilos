<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\Topic\ConnectionsGroupRequest;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Socket\Client\WorkerClient;

/** Live master-side return address for one worker IPC group attempt. */
final class WorkerGroupAttempt
{
    /** Live position on the originating IPC, carried from the browser handoff when present. */
    public int $slot;

    /**
     * @param WorkerClient $origin Exact IPC that submitted the attempt
     * @param string $id Original worker request id
     * @param int $generation Membership generation requested by the worker
     * @param ConnectionsGroupRequest $request Original socket-master order wait
     * @param ?BrowserDeliveryTarget $target Exact local address when the socket lives here
     * @param ?AgentDaemonInterface $agent Original browser admission owner, when the request came from one
     * @param ?PeerGroupRequestSource $source Origin of a browser request handed over by a remote socket master
     */
    public function __construct(
        public readonly WorkerClient $origin,
        public readonly string $id,
        public readonly int $generation,
        public readonly ConnectionsGroupRequest $request,
        public readonly ?BrowserDeliveryTarget $target,
        public readonly ?AgentDaemonInterface $agent,
        public readonly ?PeerGroupRequestSource $source,
    ) {
    }
}
