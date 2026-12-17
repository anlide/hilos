<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Closure;
use Generator;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Throwable;

/**
 * Local port between the peer transport and this node's browser connections.
 *
 * The client-side counterpart of {@see AgentSignalSink}: that seam ends at an agent, this one
 * ends at a socket. It exists for the same two reasons — the transport must not reach into
 * the daemon, and a test supplies a fake so the transport runs without one.
 *
 * The transport tells the daemon when a reachable peer can recover its pending page handoffs.
 */
interface ClientSignalSink
{
    /**
     * Writes one signal forwarded from another node to the browser it is addressed to.
     *
     * What arrives is already resolved — the sending node did the routing — so this end only
     * encodes and writes, exactly as it does for a signal resolved here. Nothing is re-routed
     * and nothing is passed on.
     *
     * @param string $acceptKey Accept key of the connection to deliver to
     * @param SignalDTO $signal Signal to write to that connection
     * @param ?string $pageRecoveryDeliveryId Original socket token for terminal page recovery
     * @param ?string $pageAdmissionId Original socket admission echoed by the serving master
     * @param ?PeerNodeSession $sender Authenticated logical peer session of the page return
     * @param ?string $pageMirrorGeneration Actual serving execution of the completed FULL
     * @throws InvalidFormatException When the delivery window or recovery parameters are malformed
     * @throws InvalidArgumentException When the terminal recovery signal cannot be named
     * @throws EventLoopException When the socket deadline cannot be rearmed after cancellation
     * @throws Throwable When the exact abandoned hold fails to dispose
     */
    public function deliverSignalToClient(
        string $acceptKey,
        SignalDTO $signal,
        ?string $pageRecoveryDeliveryId = null,
        ?string $pageAdmissionId = null,
        ?PeerNodeSession $sender = null,
        ?string $pageMirrorGeneration = null,
    ): void;

    /**
     * Fans one signal forwarded from another node out to the browsers this node holds.
     *
     * The unaddressed counterpart of {@see deliverSignalToClient()}: nothing was resolved on
     * the sending side, because nothing could be — the subscription registry that answers who
     * receives a fan-out is node-local. This end therefore does the resolving, against its own
     * registry and its own connections, and writes to whoever comes out. It never passes the
     * job on: the sending node already told everyone.
     *
     * @param string $originNodeId Id of the node the fan-out started on (trace only)
     * @param SignalDTO $signal Signal to expand against this node's subscriptions
     * @throws Throwable When the peer's existing delivery guard must contain a failed local portion
     */
    public function deliverFanoutToClients(string $originNodeId, SignalDTO $signal): void;

    /**
     * Writes an agent's HTTP reply, forwarded from the node the agent answered on, to the
     * connection this node parked for it.
     *
     * The reply is already addressed - its correlation id names the parked connection - so this
     * end only writes, as {@see deliverSignalToClient()} does. An HTTP connection is a browser's
     * too, which is why its reply ends here and not at an agent.
     *
     * @param SignalDTO $signal HTTP_REPLY signal to write
     */
    public function deliverHttpReply(SignalDTO $signal): void;

    /**
     * Writes a forwarded command reply to the locally held console connection.
     *
     * @param SignalDTO $signal COMMAND_REPLY signal already addressed by correlation id
     * @throws EventLoopException When a live restart caller deadline cannot be armed or canceled
     */
    public function deliverCommandReply(SignalDTO $signal): void;

    /**
     * @param string $acceptKey Connection whose node is being resolved from a legacy key
     * @return bool Whether a live local socket supplies positive evidence of its address
     */
    public function hasLocalConnection(string $acceptKey): bool;

    /**
     * @param ConnectionsOrder $order Local effect, retained across sessions while the publisher still owes it
     * @param ConnectionsApplied $identity Exact identity of the ongoing effect, across session replacements
     * @param Closure(): bool $isCurrent Whether the order still owns the effect about to run
     * @return Generator<int, ?true, mixed, ConnectionOrderResult> Portioned execution and its result, with true marking a budget wait
     * @throws InvalidFormatException When an addressed browser cancellation cannot be encoded for its original IPC
     */
    public function applyConnectionOrder(ConnectionsOrder $order, ConnectionsApplied $identity, Closure $isCurrent): Generator;

    /**
     * Recovers browser page handoffs when the peer transport completes a handshake.
     *
     * @param string $nodeId Node this one can now reach
     */
    public function recoverPeerPageHandoffs(string $nodeId): void;

    /**
     * @param string $nodeId Peer whose current browser connection picture supplied routes
     * @param list<string> $closed Original connection keys explicitly closed by that peer
     */
    public function recoverPeerPageReturns(string $nodeId, array $closed = []): void;

    /**
     * @param string $nodeId Socket master that confirmed the end of the keys
     * @param list<string> $closed Previously witnessed keys removed by that source
     * @throws InvalidFormatException When an original IPC cancellation cannot be encoded
     */
    public function retirePeerGroupConnections(string $nodeId, array $closed): void;

    /** @param ConnectionsOrder $order Open browser join observed at the previous authenticated publisher start */
    public function retirePeerGroupJoin(ConnectionsOrder $order): void;

    /** @param PeerNodeSession $session Ended socket-master generation whose return authority expired */
    public function retirePeerPageReturns(PeerNodeSession $session): void;
}
