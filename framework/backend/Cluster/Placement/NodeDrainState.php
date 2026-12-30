<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Constants\AgentConstants;
use Hilos\Core\Agent\AgentRegistry;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Hilos;
use InvalidArgumentException;

/**
 * The drain record of one source process. Its owner publishes local facts before handling
 * requests and checks the caller's authority separately. The start and mode revision, together
 * with the node id, identify the record independently of the connection and the current leader.
 */
final class NodeDrainState
{
    public const int ABSENT_VERSION = 0;

    private const int SINGLETON_INDEX_KEY = 0;

    public private(set) int $version = self::ABSENT_VERSION;
    public private(set) string $status = NodeDrainReport::NONE;

    /** @var list<string> Per-node agent types */
    public private(set) array $nodeDuties = [];

    /** @var list<string> Leader-hosted agent types */
    public private(set) array $leaderDuties = [];

    private ?string $start = null;
    private ?NodePlacementModeState $mode = null;
    private int $outstanding = 0;
    private int $pending = 0;
    private bool $collectionComplete = false;
    private bool $ordersInFlight = true;

    /** @var array<int, true> Addresses retained even though a single entry cannot be reported */
    private array $oversized = [];

    /** @var list<NodeDrainEntry> Entries in first-seen order */
    private array $entries = [];

    /** @var array<string, array<int|string, int>> Ordinal by exact type and index */
    private array $positions = [];

    private ?int $movingPosition = null;

    /** @var array<string, true> Agent types placed by policy */
    private array $policyTypes = [];

    /**
     * @param string $nodeId Local source node id
     * @param array<string, mixed> $agents Application's AGENTS declarations
     */
    public function __construct(private readonly string $nodeId, array $agents)
    {
        foreach ($agents as $agentType => $declaration) {
            if (AgentRegistry::scope($declaration) === AgentScope::NODE) {
                $this->nodeDuties[] = $agentType;
            } elseif (AgentRegistry::placement($declaration) === AgentPlacement::LEADER) {
                $this->leaderDuties[] = $agentType;
            } else {
                $this->policyTypes[$agentType] = true;
            }
        }
    }

    /**
     * Publishes the live local facts, retiring the record on a change of start, revision or mode.
     * Call this from the source's lifecycle, using its own facts even while all peers are absent.
     *
     * Retiring a begun record calls the entrance's restore step after removing the record. The entrance
     * can stay closed while the port is busy or return to starting while it waits for readiness.
     *
     * @param string $start Current local process start
     * @param NodePlacementModeState $mode Current confirmed local placement mode
     */
    public function confirmLocalContext(string $start, NodePlacementModeState $mode): void
    {
        if ($this->start === $start && $this->mode?->revision === $mode->revision && $this->mode->mode === $mode->mode) {
            return;
        }

        $begun = $this->version !== self::ABSENT_VERSION;
        $this->start = $start;
        $this->mode = $mode;
        $this->version = self::ABSENT_VERSION;
        $this->status = NodeDrainReport::NONE;
        $this->outstanding = 0;
        $this->pending = 0;
        $this->collectionComplete = false;
        $this->ordersInFlight = true;
        $this->oversized = [];
        $this->entries = [];
        $this->positions = [];
        $this->movingPosition = null;
        if ($begun) {
            Hilos::$cluster?->browserEntrance()?->restore();
        }
    }

    /**
     * Reads the current record for the requested key. A different key has unknown progress;
     * facts about this source's current mode and start can still be reported.
     *
     * @param string $nodeId Requested source node
     * @param string $start Requested source process start
     * @param int $revision Requested placement mode revision
     * @param bool $sourceIsLeader Whether the source currently hosts the leader duties
     * @param ?BrowserEntranceState $browserEntrance State this node names for its browser entrance, null for none
     * @param ?int $browsers Browser connections this node still holds, null without an entrance state
     * @return NodeDrainReport Point-in-time report
     */
    public function read(
        string $nodeId, string $start, int $revision, bool $sourceIsLeader,
        ?BrowserEntranceState $browserEntrance = null, ?int $browsers = null,
    ): NodeDrainReport {
        if ($nodeId !== $this->nodeId) {
            return NodeDrainReport::unknown($nodeId);
        }
        if (!$this->matches($nodeId, $start, $revision)) {
            return NodeDrainReport::unknown($nodeId, $this->start, $this->mode);
        }

        $snapshot = new NodeDrainSnapshot();
        $snapshot->append($this->entries);
        // The record keeps no word about the browser entrance: the caller adds it from the membership.
        return $snapshot->report($nodeId, $start, $this->mode, $this->version, $this->status,
            $this->nodeDuties, $sourceIsLeader ? $this->leaderDuties : [], $browserEntrance, $browsers);
    }

    /**
     * @param string $nodeId Local node
     * @param string $start Requested start
     * @param int $revision Requested block
     * @return bool Whether a request addresses this process's confirmed block
     */
    public function matchesBlock(string $nodeId, string $start, int $revision): bool
    {
        return $this->matches($nodeId, $start, $revision) && $this->mode->mode === NodePlacementMode::Blocked;
    }

    /**
     * Reads a bounded portion of the same entries used by the report. An exact version keeps
     * a sequence of portions on the same record contents.
     *
     * @param string $nodeId Requested source node
     * @param string $start Requested source process start
     * @param int $revision Requested placement mode revision
     * @param int $expectedVersion Version of an existing record
     * @param int $offset Zero-based entry ordinal
     * @param int $limit Maximum number of entries to return
     * @return list<NodeDrainEntry> Entries starting at the given ordinal
     * @throws ClusterException When the key or version no longer names the record
     * @throws InvalidArgumentException When the offset is negative or the limit is nonpositive
     */
    public function entries(string $nodeId, string $start, int $revision, int $expectedVersion, int $offset, int $limit): array
    {
        $this->requireRecord($nodeId, $start, $revision, $expectedVersion);
        if ($offset < 0 || $limit <= 0) {
            throw new InvalidArgumentException('Invalid drain entry portion');
        }

        return array_slice($this->entries, $offset, $limit);
    }

    /**
     * Begins collection on the confirmed blocked source. A repeat on the active key returns
     * the record at its current version and status.
     *
     * @param string $nodeId Requested source node
     * @param string $start Requested source process start
     * @param int $revision Requested placement mode revision
     * @param int $expectedVersion Expected absence when beginning a new record
     * @param bool $sourceIsLeader Whether the source currently hosts the leader duties
     * @return NodeDrainReport Current record, refusal or unknown outcome
     * @throws ClusterException When a new record was requested with a nonzero expected version
     * @throws InvalidArgumentException When the admission report rejects its refusal reason
     */
    public function begin(string $nodeId, string $start, int $revision, int $expectedVersion, bool $sourceIsLeader): NodeDrainReport
    {
        if (!$this->matches($nodeId, $start, $revision)) {
            return $this->read($nodeId, $start, $revision, $sourceIsLeader);
        }
        if ($this->mode->mode !== NodePlacementMode::Blocked) {
            return NodeDrainReport::refused($nodeId, NodeDrainReport::NODE_REFUSED, $start, $this->mode);
        }
        if ($this->version === self::ABSENT_VERSION) {
            if ($expectedVersion !== self::ABSENT_VERSION) {
                throw new ClusterException('A new drain requires the version for known absence');
            }
            $this->version++;
            $this->status = NodeDrainReport::IN_PROGRESS;
        }

        return $this->read($nodeId, $start, $revision, $sourceIsLeader);
    }

    /**
     * @param string $agentType Declared type
     * @return bool Whether a drain counts addresses of this type
     */
    public function includes(string $agentType): bool
    {
        return isset($this->policyTypes[$agentType]);
    }

    /**
     * @param string $agentType Local agent type
     * @param ?string $agentIndex Local index
     * @return ?NodeDrainEntry Evidence already recorded for this exact address
     */
    public function entry(string $agentType, ?string $agentIndex): ?NodeDrainEntry
    {
        $key = $agentIndex === null ? self::SINGLETON_INDEX_KEY : AgentConstants::ID_SEPARATOR . $agentIndex;
        $position = $this->positions[$agentType][$key] ?? null;
        return $position === null ? null : $this->entries[$position];
    }

    /**
     * Records one POLICY address, starting a new pass upon the first write after a partial pass.
     * A move starts against the previous entry's confirmed source order.
     *
     * @param string $nodeId Requested source node
     * @param string $start Requested source process start
     * @param int $revision Requested placement mode revision
     * @param int $expectedVersion Version the update observed
     * @param NodeDrainEntry $entry Replacement evidence for one address
     * @param bool $reportable Whether a page can carry the entry by itself
     * @return int Version after the update
     * @throws ClusterException When the record is stale or complete, the agent is outside POLICY, or the move conflicts
     */
    public function put(
        string $nodeId, string $start, int $revision, int $expectedVersion, NodeDrainEntry $entry, bool $reportable = true,
    ): int {
        $this->requireRecord($nodeId, $start, $revision, $expectedVersion);
        if ($this->status === NodeDrainReport::COMPLETE || !isset($this->policyTypes[$entry->agentType])) {
            throw new ClusterException('A drain write requires an unfinished record and a POLICY address');
        }

        $indexKey = $entry->agentIndex === null ? self::SINGLETON_INDEX_KEY : AgentConstants::ID_SEPARATOR . $entry->agentIndex;
        $position = $this->positions[$entry->agentType][$indexKey] ?? count($this->entries);
        $previous = $this->entries[$position] ?? null;
        if ($entry->state === NodeDrainEntry::MOVING) {
            if ($this->movingPosition !== null && $this->movingPosition !== $position) {
                throw new ClusterException('This source already has a move in flight');
            }
            if ($entry->nodeId !== $this->nodeId || $previous?->nodeId !== $this->nodeId
                || !$entry->placementId->equals($previous->placementId)) {
                throw new ClusterException('A drain move requires the recorded source order');
            }
            $this->movingPosition = $position;
        } elseif ($this->movingPosition === $position) {
            $this->movingPosition = null;
        }

        $this->collectionComplete = false;
        $this->ordersInFlight = true;
        if ($reportable) {
            unset($this->oversized[$position]);
        } else {
            $this->oversized[$position] = true;
        }
        $this->outstanding += self::outstanding($entry) - self::outstanding($previous);
        $this->pending += (int)($entry->state === NodeDrainEntry::PENDING) - (int)($previous?->state === NodeDrainEntry::PENDING);
        $this->entries[$position] = $entry;
        $this->positions[$entry->agentType][$indexKey] = $position;
        $this->status = NodeDrainReport::IN_PROGRESS;

        return ++$this->version;
    }

    /**
     * Records the local owner's evidence for a finish request. Any put or key change invalidates it.
     *
     * @param string $start Source process start
     * @param int $revision Confirmed block revision
     * @param int $version Version examined by the owner
     * @param bool $collectionComplete Whether all addresses have been identified
     * @param bool $ordersInFlight Whether an order remains unsettled
     * @throws ClusterException When the owner's observation is stale
     */
    public function confirmPass(string $start, int $revision, int $version, bool $collectionComplete, bool $ordersInFlight): void
    {
        $this->requireRecord($this->nodeId, $start, $revision, $version);
        $this->collectionComplete = $collectionComplete;
        $this->ordersInFlight = $ordersInFlight;
    }

    /**
     * @param string $start Requested source start
     * @param int $revision Requested block revision
     * @param int $version Version the leader asks to settle
     * @throws ClusterException When the owner cannot confirm settlement for this exact version
     */
    public function finishConfirmed(string $start, int $revision, int $version): void
    {
        $this->finish($this->nodeId, $start, $revision, $version, $this->collectionComplete, $this->ordersInFlight);
    }

    /**
     * Settles a pass after the owner has confirmed the end of collection and accounted for orders.
     * A settled pass with reasons for all outstanding addresses remains partial.
     *
     * @param string $nodeId Requested source node
     * @param string $start Requested source process start
     * @param int $revision Requested placement mode revision
     * @param int $expectedVersion Version the pass verified
     * @param bool $collectionComplete Whether the owner confirmed the end of collection
     * @param bool $ordersInFlight Whether the owner still knows of orders in flight
     * @return int Version after settlement
     * @throws ClusterException When the record is stale, the pass inactive, or evidence of settlement incomplete
     */
    public function finish(
        string $nodeId,
        string $start,
        int $revision,
        int $expectedVersion,
        bool $collectionComplete,
        bool $ordersInFlight,
    ): int {
        $this->requireRecord($nodeId, $start, $revision, $expectedVersion);
        if ($this->status !== NodeDrainReport::IN_PROGRESS || !$collectionComplete || $ordersInFlight
            || $this->pending !== 0 || $this->movingPosition !== null || $this->oversized !== []) {
            throw new ClusterException('A drain pass requires completed collection and settled entries and orders');
        }

        $this->status = $this->outstanding === 0 ? NodeDrainReport::COMPLETE : NodeDrainReport::PARTIAL;
        return ++$this->version;
    }

    private static function outstanding(?NodeDrainEntry $entry): int
    {
        return $entry === null || $entry->state === NodeDrainEntry::MOVED || $entry->state === NodeDrainEntry::WITHDRAWN ? 0 : 1;
    }

    private function matches(string $nodeId, string $start, int $revision): bool
    {
        return $nodeId === $this->nodeId && $start === $this->start && $revision === $this->mode?->revision;
    }

    /**
     * @param string $nodeId Requested source node
     * @param string $start Requested source process start
     * @param int $revision Requested placement mode revision
     * @param int $expectedVersion Expected record version
     * @throws ClusterException When the record is absent or the key or version differs
     */
    private function requireRecord(string $nodeId, string $start, int $revision, int $expectedVersion): void
    {
        if (!$this->matches($nodeId, $start, $revision) || $this->version === self::ABSENT_VERSION || $expectedVersion !== $this->version) {
            throw new ClusterException('Drain record key or version is no longer current');
        }
    }
}
