<?php

declare(strict_types=1);

namespace Hilos\Cluster;

/**
 * Port to the browser entrance of the local master.
 *
 * It lets the cluster side close the entrance and open it again without knowing the server behind it. How
 * far either has come is told apart, by {@see ClusterContext::noteBrowserEntrance()}.
 *
 * Neither method throws anything. A refusal the master cannot live with - of a native timer the entrance needs,
 * or of entropy while the new state is named to the peers - is for the master behind the port to handle by
 * stopping its node, not for the caller: the drain record is born or retired by the time of the call, and an
 * exception out of it would answer the leader that nothing has changed.
 */
interface BrowserEntrance
{
    /**
     * Stops taking new browsers and sends the connected ones to another master.
     *
     * The handler that begins a drain of this node calls it once the drain record is born. It returns without
     * waiting for the browsers to leave and throws nothing: the drain has begun whatever becomes of the entrance.
     */
    public function withdraw(): void;

    /**
     * Takes browsers again after a withdrawal.
     *
     * The drain record of this node calls it when it is retired: the node was opened or blocked at another
     * revision. It returns without waiting for the port and throws nothing: the mode has changed whatever becomes
     * of the entrance.
     */
    public function restore(): void;
}
