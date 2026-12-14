<?php

declare(strict_types=1);

namespace Hilos\Cluster;

use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Core\Router\DTO\SignalDTO;
use Random\RandomException;
use Throwable;

/**
 * Outbound peer port the daemon announces its own browser connections through.
 *
 * The mirror of {@see ClientSignalSink}: that one carries another node's fact in, this one
 * carries a local fact out. It hides the {@see PeerServer} behind the sends the connection
 * index needs, for the reason every mesh port in this framework exists — the announcing side
 * stays logic a test can drive with a fake instead of a listener and a live link.
 *
 * The two connection sends are about the same set and differ only in who is behind on it: a
 * node that has just linked is behind on everything and is handed the whole set, while the
 * nodes already linked are current and are told only what changed. Same split as
 * {@see RtSyncMesh}.
 *
 * The two signal sends split on a different line — whether the target is known. An addressed
 * one goes to the single node the index places the browser on; a fan-out goes to everyone,
 * because no index can answer who is subscribed.
 */
interface ClientMesh
{
    /**
     * Delivers one signal to a browser attached to another node.
     *
     * The browser index names one node. Its session holds numbered control across a link cut.
     * A false answer reports an immediate send refusal.
     *
     * @param string $nodeId Id of the node holding the connection
     * @param string $acceptKey Accept key of the connection to deliver to
     * @param SignalDTO $signal Signal to deliver on that node
     * @param ?string $pageRecoveryDeliveryId Original socket token for terminal page recovery
     * @return bool True when the peer transport accepted the frame
     * @throws PeerTransportException When the recovery metadata is invalid for the signal
     * @throws RandomException When peer admission or writer cleanup cannot obtain entropy
     */
    public function sendSignalToClientNode(
        string $nodeId, string $acceptKey, SignalDTO $signal, ?string $pageRecoveryDeliveryId = null,
    ): bool;

    /**
     * Asks every other node to fan one signal out to the browsers it holds.
     *
     * Broadcast and unaddressed, because a fan-out has no address to be sent to: which
     * browsers it reaches is answered by the node-local subscription registry, so the sending
     * node can only name the signal and let each receiver expand it against its own. Nothing
     * else describes the job — the fan-out kind, the target group and the excluded accept key
     * travel inside the signal.
     *
     * A node that is out of reach misses the fan-out, just as a browser that was not
     * connected when the signal was sent misses it.
     *
     * @param SignalDTO $signal Signal every node expands against its own subscription registry
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
     */
    public function broadcastClientFanout(SignalDTO $signal): void;

    /**
     * Records close orders for sibling connections of a rotated session.
     *
     * An addressed key names its master. Older keys go to the known remote masters,
     * including offline ones. The issuer retains each order across peer sessions.
     *
     * @param list<string> $acceptKeys Sibling connection keys not held locally
     */
    public function broadcastConnectionDrop(array $acceptKeys): void;

    /**
     * Records access reassessments for every known remote node, including offline nodes and slaves.
     *
     * @param SignalDTO $signal By-user or by-connection announcement
     * @throws Throwable When the local topic cannot publish a reassessment
     */
    public function broadcastPageAccessReassess(SignalDTO $signal): void;

    /**
     * Asks every other node, slaves included, to drop every group membership of connections
     * whose person changed (HIL-1284).
     *
     * Records an order for each remote process start witnessed when the removal is issued.
     * Each order remains open across cuts until the recipient confirms its outcome.
     *
     * @param list<string> $acceptKeys Connections whose memberships changed
     * @param int $throughMembershipGeneration Largest membership generation to remove
     */
    public function broadcastGroupLeaveAll(array $acceptKeys, int $throughMembershipGeneration): void;

    /**
     * Announces which browser connections this node has gained and lost to every other node.
     *
     * Advances the owner's connection topic. Subscribed node sessions retain each change
     * while between writers, and a fresh session starts from the announced index.
     *
     * @param list<string> $opened Accept keys this node has gained since its last announcement
     * @param list<string> $closed Accept keys this node has lost since its last announcement
     * @throws ClusterException When the change cannot be published
     * @throws RandomException When session cleanup encounters an entropy refusal
     */
    public function broadcastConnectionsDelta(array $opened, array $closed): void;
}
