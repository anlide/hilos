<?php

declare(strict_types=1);

namespace Hilos\Cluster\Connections;

use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\ClientLocation;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Core\Router\SignalNameInterface;

/**
 * The cluster's index of which node each browser connection is attached to.
 *
 * One of these lives on every clustered master. It holds two things: what the peers have
 * announced about their own sockets ({@see applySnapshot()}, {@see applyDelta()}), and what
 * this node last announced about its own ({@see diffLocal()}). Minted keys name their node
 * directly; {@see nodeFor()} consults the remote index only for other key forms. The index
 * also supplies roster reconciliation and inspection, while the local half keeps peers
 * informed about this node's connections.
 *
 * The local half is a DIFF rather than a pair of hooks, and that is the load-bearing decision.
 * A connection closes in the master from three different places — the orderly close, the
 * discard on a read error, and the detach at shutdown — so a hook would have to be hung on
 * each, and the one that got missed would leave a ghost in the index of every other node:
 * signals addressed to a socket that is gone, forever. A diff cannot miss a path, because it
 * never looks at the paths — only at what the socket set is now versus what it was when this
 * node last spoke. It batches for free too, which is what a restart's reconnect storm needs.
 *
 * Nothing here is durable. A minted key always names its node, even before an announcement;
 * the index for other key forms is only as fresh as the last frame received. A stale address
 * reaches a node that will simply not find the socket, just as the local path drops a signal
 * for a client that left.
 */
final class ClusterClientLocation implements ClientLocation
{
    /** @var array<string, string> Accept key => id of the node that announced it */
    private array $nodeByAcceptKey = [];

    /** @var array<string, array<string, true>> Node id => set of accept keys it announced */
    private array $acceptKeysByNode = [];

    /** @var array<string, true> Accept keys this node announced to the mesh last time it spoke */
    private array $announcedLocal = [];

    /** @var array<string, array<string, true>> Last accepted keys while the next picture is still outstanding */
    private array $withdrawnKeysByNode = [];

    /** @var array<string, true> Accept keys attached through the test door */
    private array $attachedLocal = [];

    /** Revision of local test attachments only; remote indexes and delivery counters do not participate. */
    private int $localAttachmentRevision = 0;

    /** @var int Cross-node deliveries this node has accepted for its browsers since start */
    private int $deliveries = 0;

    /** @var int Existing client-test signals accepted by this node's peer sink since start */
    private int $testDeliveries = 0;

    /** @var ?string Browser the last addressed cross-node delivery was for, or null when there has been none */
    private ?string $lastAcceptKey = null;

    /**
     * @param string $localNodeId This index's node identity for local delivery
     */
    public function __construct(private readonly string $localNodeId)
    {
    }

    /**
     * Resolves minted keys directly and other key forms through peer announcements.
     *
     * @param string $acceptKey Browser connection to look up
     * @return ?string Holding node id when remote, or null for local / unknown
     */
    public function nodeFor(string $acceptKey): ?string
    {
        $minted = ClusterAcceptKey::nodeOf($acceptKey);
        if ($minted !== null) {
            return $minted === $this->localNodeId ? null : $minted;
        }

        return $this->nodeByAcceptKey[$acceptKey] ?? null;
    }

    /**
     * @param string $acceptKey Key from a peer's connection picture
     * @return ?string Node currently reporting the socket in its picture
     */
    public function announcingNode(string $acceptKey): ?string
    {
        return $this->nodeByAcceptKey[$acceptKey] ?? null;
    }

    /**
     * @param string $nodeId Original source of a closure fact
     * @param string $acceptKey Connection named by the source
     * @return bool Whether a previously accepted picture attributed this connection to the source
     */
    public function witnessedConnection(string $nodeId, string $acceptKey): bool
    {
        $current = $this->nodeByAcceptKey[$acceptKey] ?? null;
        return $current === $nodeId || ($current === null && isset($this->withdrawnKeysByNode[$nodeId][$acceptKey]));
    }

    /**
     * Names the accept keys the index attributes to other nodes. An agent starting
     * on this node must keep their connection rows during roster reconciliation.
     *
     * @return list<string> Remote accept keys currently known to the cluster index
     */
    public function remoteAcceptKeys(): array
    {
        return array_keys($this->nodeByAcceptKey);
    }

    /**
     * Replaces everything this index holds for one node with the set that node just announced.
     *
     * Replacement rather than merge, exactly as an RT snapshot is: the announcing node is the
     * whole truth about its own sockets, so a key its snapshot does not carry is a connection
     * that no longer exists.
     *
     * @param string $nodeId Node the connections belong to
     * @param list<string> $acceptKeys Every accept key that node holds right now
     * @return list<string> Previously witnessed sockets absent from the newly accepted complete picture
     */
    public function applySnapshot(string $nodeId, array $acceptKeys): array
    {
        $this->forgetNode($nodeId);
        $previous = $this->withdrawnKeysByNode[$nodeId] ?? [];
        unset($this->withdrawnKeysByNode[$nodeId]);

        foreach ($acceptKeys as $acceptKey) {
            $this->bind($nodeId, $acceptKey);
            unset($previous[$acceptKey]);
        }
        return self::asKeyList($previous);
    }

    /**
     * Applies one node's report of the connections it has gained and lost.
     *
     * Closings are applied after openings so that a key appearing in both lists ends up closed.
     * The wire does not produce such a frame — a diff puts a key in one list or neither — but
     * the order decides what a malformed one does, and forgetting a connection is the harmless
     * way to be wrong: the index then says "unknown", and an unknown key is served by the local
     * path, whereas a phantom key sends signals to a node that has nowhere to put them.
     *
     * @param string $nodeId Node the connections belong to
     * @param list<string> $opened Accept keys that node has gained
     * @param list<string> $closed Accept keys that node has lost
     */
    public function applyDelta(string $nodeId, array $opened, array $closed): void
    {
        foreach ($opened as $acceptKey) {
            $this->bind($nodeId, $acceptKey);
        }

        foreach ($closed as $acceptKey) {
            $this->unbind($nodeId, $acceptKey);
        }
    }

    /**
     * Drops everything this index holds for a node whose connection picture became stale.
     *
     * A topic version gap or session departure withdraws the node's routes. A cut link
     * can resume the same session and keeps its routes while it reconnects.
     *
     * @param string $nodeId Node that left
     */
    public function forgetNode(string $nodeId): void
    {
        if (isset($this->acceptKeysByNode[$nodeId])) {
            $this->withdrawnKeysByNode[$nodeId] = $this->acceptKeysByNode[$nodeId];
            foreach ($this->acceptKeysByNode[$nodeId] as $acceptKey => $_) {
                unset($this->nodeByAcceptKey[$acceptKey]);
            }
            unset($this->acceptKeysByNode[$nodeId]);
        }
    }

    /**
     * Counts the connections this index holds per node.
     *
     * For the cluster inspection command: a test harness asserts on the shape of the index
     * without being handed the keys themselves, which are meaningless outside their node.
     *
     * A node with nothing attached to it is absent rather than zero: the map holds the nodes
     * that hold connections, and one that announced an empty set is in no way different from
     * one that has never spoken.
     *
     * @return array<string, int> Node id => number of accept keys held for it
     */
    public function countsByNode(): array
    {
        return array_map(count(...), $this->acceptKeysByNode);
    }

    /**
     * Records that a signal addressed to one browser here arrived from another node.
     *
     * The harness's window onto the receiving end, and the only one a scenario has: it opens
     * no browser, so the write itself lands nowhere and a scenario asserting on delivery has
     * nothing else to read. Counted the moment the frame is accepted, before the socket is
     * looked for, which is exactly what "this node was asked" means — whether a socket was
     * there to write to is the local path's business.
     *
     * @param string $acceptKey Browser the signal was addressed to
     */
    public function noteAddressedDelivery(string $acceptKey): void
    {
        $this->deliveries++;
        $this->lastAcceptKey = $acceptKey;
    }

    /**
     * Records that a fan-out from another node arrived for the browsers here.
     *
     * The same tally, and no accept key: a fan-out names no browser, and the ones it reaches
     * are decided here rather than announced. It leaves {@see lastAcceptKey()} alone rather
     * than blanking it, so the two facts stay independent — the count says a frame arrived, the
     * key says who the last addressed one was for.
     */
    public function noteFanoutDelivery(): void
    {
        $this->deliveries++;
    }

    /**
     * Counts the cross-node deliveries this node has accepted for its browsers.
     *
     * @return int Addressed signals and fan-outs taken in since start
     */
    public function deliveries(): int
    {
        return $this->deliveries;
    }

    /**
     * Counts only the existing CLI probe at the same receiving boundary as the total.
     * Background broadcasts still count in deliveries(), without becoming probe evidence.
     * This is private master-lifetime inspection state, not shared application RT state.
     *
     * @param SignalNameInterface $name Name of the signal accepted from a peer
     */
    public function noteTestDelivery(SignalNameInterface $name): void
    {
        if ($name->getName() === ClusterCommandConstants::SIGNAL_CLIENT_TEST) {
            $this->testDeliveries++;
        }
    }

    /** @return int Client-test signals accepted from peers, excluding unrelated application traffic */
    public function testDeliveries(): int
    {
        return $this->testDeliveries;
    }

    /**
     * Names the browser the last addressed cross-node signal was for.
     *
     * @return ?string Accept key of the last addressed delivery, or null when there has been none
     */
    public function lastAcceptKey(): ?string
    {
        return $this->lastAcceptKey;
    }

    /**
     * Adds a browser connection to this node's own set without a socket behind it.
     *
     * The test door is how a scenario gives the mesh a browser without opening one. It has no
     * socket to diff, yet the whole point of the index is what happens between nodes. An
     * attached key is announced, resolved and delivered to through the same path a real one is
     * — everything downstream of the socket itself is the production path, which is what makes
     * the scenario worth running.
     *
     * @param string $acceptKey Browser connection to pretend this node holds
     */
    public function attachLocal(string $acceptKey): void
    {
        if (isset($this->attachedLocal[$acceptKey])) {
            return;
        }
        $this->attachedLocal[$acceptKey] = true;
        ++$this->localAttachmentRevision;
    }

    /**
     * Takes a browser connection attached through the test door back off this node's set.
     *
     * @param string $acceptKey Browser connection to stop pretending about
     */
    public function detachLocal(string $acceptKey): void
    {
        if (!isset($this->attachedLocal[$acceptKey])) {
            return;
        }
        unset($this->attachedLocal[$acceptKey]);
        ++$this->localAttachmentRevision;
    }

    /** @return int Nonconsuming local attachment membership revision, without diffing or reading announced keys */
    public function localAttachmentRevision(): int
    {
        return $this->localAttachmentRevision;
    }

    /**
     * Returns the accept keys this node has announced to the mesh.
     *
     * A fresh topic session starts with the set settled by diffLocal(). Pending changes to
     * the live sockets join the next announcement.
     *
     * @return list<string> Accept keys this node holds, as the mesh has been told
     */
    public function announcedLocalKeys(): array
    {
        return self::asKeyList($this->announcedLocal);
    }

    /** @return int Number of accept keys this node has announced to the mesh, without walking them */
    public function announcedLocalCount(): int
    {
        return count($this->announcedLocal);
    }

    /**
     * Diffs this node's current browser connections against what it last announced.
     *
     * The observed keys are the live sockets; the test door's attachments are added to them,
     * so a pretend connection is announced and forgotten on exactly the terms a real one is.
     * The result is what the mesh has not been told yet, and the announced set moves to the
     * current one — so a caller that drops the returned delta drops the announcement with it.
     * That is why this is the daemon's line and not something a hook may call: telling the
     * mesh is not optional once the diff has been taken.
     *
     * @param list<string> $observed Accept keys this node's WebSocket server holds right now
     * @return array{opened: list<string>, closed: list<string>} What changed since the last announcement
     */
    public function diffLocal(array $observed): array
    {
        $current = $this->attachedLocal;
        foreach ($observed as $acceptKey) {
            $current[$acceptKey] = true;
        }

        $opened = self::asKeyList(array_diff_key($current, $this->announcedLocal));
        $closed = self::asKeyList(array_diff_key($this->announcedLocal, $current));

        $this->announcedLocal = $current;

        return ['opened' => $opened, 'closed' => $closed];
    }

    /**
     * Reads a set of accept keys back out as the strings they were put in as.
     *
     * PHP has no string array key that reads as a decimal integer: an accept key of "12345"
     * becomes int 12345 the moment it is used as one, and {@see array_keys()} hands it back an
     * int. Every key here leaves for the wire — the snapshot and the delta are lists of accept
     * keys — where {@see PeerDTO::readAcceptKeys()} refuses anything that is not a string, and
     * rightly so: a frame it cannot read is a connection nothing could ever address. So the
     * restoring happens here, where the set is owned, rather than by loosening the reader.
     *
     * Real sockets never hit this, since an accept key is base64url of random bytes; the test
     * door ({@see attachLocal()}) takes whatever a harness names, and that is the whole reason
     * a set of accept keys cannot be handed out as its raw keys.
     *
     * @param array<string|int, true> $keySet Set of accept keys, as this index holds it
     * @return list<string> The same keys, every one of them a string
     */
    private static function asKeyList(array $keySet): array
    {
        return array_map(strval(...), array_keys($keySet));
    }

    /**
     * Records that a node holds a browser connection, taking it off whoever held it before.
     *
     * The reassignment is what keeps the two maps one fact rather than two: an accept key is
     * minted by the node that accepted the socket and is held by that node alone, so a second
     * claim on it can only mean this index is behind on the first one.
     *
     * @param string $nodeId Node announcing the connection
     * @param string $acceptKey Browser connection being announced
     */
    private function bind(string $nodeId, string $acceptKey): void
    {
        $previousNodeId = $this->nodeByAcceptKey[$acceptKey] ?? null;
        if ($previousNodeId !== null && $previousNodeId !== $nodeId) {
            $this->drop($previousNodeId, $acceptKey);
        }

        $this->nodeByAcceptKey[$acceptKey] = $nodeId;
        $this->acceptKeysByNode[$nodeId][$acceptKey] = true;
    }

    /**
     * Forgets a browser connection a node reports it no longer holds.
     *
     * A close is honoured only from the node the index credits with the connection: a late
     * frame from its previous holder would otherwise erase the entry the new one just made.
     *
     * @param string $nodeId Node announcing the close
     * @param string $acceptKey Browser connection being closed
     */
    private function unbind(string $nodeId, string $acceptKey): void
    {
        if (($this->nodeByAcceptKey[$acceptKey] ?? null) !== $nodeId) {
            return;
        }

        unset($this->nodeByAcceptKey[$acceptKey]);
        $this->drop($nodeId, $acceptKey);
    }

    /**
     * Takes one accept key out of a node's set, and the node out of the map once its set is
     * empty.
     *
     * The emptying is what keeps {@see countsByNode()} a list of nodes that hold connections
     * rather than a list of every node that has ever announced one.
     *
     * @param string $nodeId Node losing the connection
     * @param string $acceptKey Connection being taken off it
     */
    private function drop(string $nodeId, string $acceptKey): void
    {
        unset($this->acceptKeysByNode[$nodeId][$acceptKey]);
        if (($this->acceptKeysByNode[$nodeId] ?? null) === []) {
            unset($this->acceptKeysByNode[$nodeId]);
        }
    }
}
