<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Generator;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\Exception\ClusterDisabledException;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\LeadershipTerm;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Logger;
use InvalidArgumentException;
use LogicException;
use Random\RandomException;
use Throwable;
use WeakReference;

/**
 * Leader entry for one explicit drain, a read of an existing key, or the lifting of a block, which ends the drain
 * under it. The source owns the record.
 * Execution slots and their exact move evidence live for one leader's pass.
 */
final class NodeDrainControl
{
    private int $generation = 0;
    private ?int $authority = null;
    private ?ClusterCoordinator $coordinator = null;
    private ?int $epoch = null;

    /** @var array<string, int> Masters that had not yet learned of this term at the first read */
    private array $afterHeartbeat = [];

    /** @var ?Generator<int, string> Membership captured on gaining authority */
    private ?Generator $scan = null;

    /** @var array<string, true> Direct routes or placement statements to check once */
    private array $sources = [];

    /** @var array<string, list<Closure(NodeDrainReport): void>> Callers sharing the current admission by source */
    private array $waiting = [];

    /** @var array<string, true> Nodes whose block is being lifted, from before the read of the record until the answer */
    private array $opening = [];

    /** @var array<string, NodeDrainPass> Execution slot per source */
    private array $passes = [];

    /** @var array<string, NodeDrainPass> Runnable slots in scheduling order */
    private array $ready = [];

    /** @var array<string, string> Source waiting for an address to settle */
    private array $watching = [];

    private int $destinationRevision = 0;

    /** @var array<string, NodeCapacities> Last parsed advertisement observed in this authority */
    private array $destinationCapacities = [];

    /** @var array<string, array<string, int>> Destination revision at the obstacle, by source and address */
    private array $capacity = [];

    /** @var array<string, array{int, int}> Latest notification and latest change, after the current walk */
    private array $destinations = [];

    /** @var ?Generator<int, ?EventLoopException> Target load, then its waiting addresses */
    private ?Generator $checking = null;

    /** Whether this leader wrote the line for the present loss of the last open browser entrance. */
    private bool $entrancesLost = false;

    /**
     * @param string $localNodeId Node running this control
     * @param NodePlacementModeControl $modes Shared mode control
     * @param NodeDrainMesh $mesh Direct access to the source
     * @param NodeDrainState $local Local process record and application duty lists
     * @param ?ClusterPlacement $placement Placement owner, absent in admission-only fixtures
     */
    public function __construct(
        private readonly string $localNodeId,
        private readonly NodePlacementModeControl $modes,
        private readonly NodeDrainMesh $mesh,
        private readonly NodeDrainState $local,
        private readonly ?ClusterPlacement $placement = null,
    ) {
    }

    /**
     * @param string $start Local process start
     * @param NodePlacementModeState $mode Local confirmed placement mode
     */
    public function confirmLocalContext(string $start, NodePlacementModeState $mode): void
    {
        $this->local->confirmLocalContext($start, $mode);
        $this->sourceChanged($this->localNodeId);
    }

    /**
     * @param string $nodeId Node to drain
     * @param Closure(NodeDrainReport): void $reply Admission or current progress, possibly inline
     * @throws InvalidArgumentException When a refusal has no recognized reason
     * @throws RandomException When the transport cannot obtain entropy
     */
    public function request(string $nodeId, Closure $reply): void
    {
        if (isset($this->waiting[$nodeId])) {
            if ($this->leadingTerm() === null) {
                $reply($this->refused($nodeId, NodeDrainReport::NOT_LEADER));
            } elseif (!$this->hasQuorum()) {
                $reply($this->refused($nodeId, NodeDrainReport::NO_QUORUM));
            } else {
                $this->waiting[$nodeId][] = $reply;
            }
            return;
        }

        $generation = $this->generation;
        $callbacks = [$reply];
        $this->waiting[$nodeId] = &$callbacks;
        $answered = false;
        $done = function (NodeDrainReport $report) use ($nodeId, $generation, &$callbacks, &$answered): void {
            if ($answered) {
                return;
            }
            $answered = true;
            if ($generation === $this->generation) {
                unset($this->waiting[$nodeId]);
            } elseif ($report->status !== NodeDrainReport::REFUSED) {
                $report = $this->unknown($nodeId);
            }
            $failure = null;
            foreach ($callbacks as $callback) {
                try {
                    $callback($report);
                } catch (Throwable $raised) {
                    $failure ??= $raised;
                }
            }
            if ($failure !== null) {
                throw $failure;
            }
        };

        $node = $this->node($nodeId);
        $term = $this->leadingTerm();
        // A blocked node may already hold a drain. Its record answers a repeat, and a begin still owed is checked there.
        $reason = $this->preflight($term, $node)
            ?? (isset($this->opening[$nodeId]) ? NodeDrainReport::BUSY : null)
            ?? ($node->placementMode === NodePlacementMode::Blocked ? null : $this->entranceRefusal($node));
        if ($reason !== null) {
            $done($this->refused($nodeId, $reason));
            return;
        }
        $denied = null;
        try {
            $this->modes->change(
                $nodeId,
                NodePlacementMode::Blocked,
                function (NodePlacementModeOutcome $mode) use ($node, $term, $generation, $done, &$denied): void {
                    $this->afterBlock($node, $term, $mode, $generation, $denied, $done);
                },
                function () use ($nodeId, $term, $node, $generation, &$denied): bool {
                    $target = $this->node($nodeId);
                    if ($generation === $this->generation && $target !== null
                        && $this->current($nodeId, $term, $node->start, $node->placementRevision, $node->placementMode)) {
                        $denied = $this->entranceRefusal($target);
                        return $denied === null;
                    }
                    $denied = $this->admissionRefusal($nodeId, $term, $node->start, $node->placementRevision, $node->placementMode);
                    return false;
                },
            );
        } catch (ClusterException|EnvException $failure) {
            if ($answered) {
                throw $failure;
            }
            $done($this->unknown($nodeId));
        }
    }

    /**
     * Returns an already confirmed open mode without an order, even during drain admission.
     * Drain admission returns busy while uncordon is in progress. At the competing-operation check, uncordon
     * returns busy during drain admission or another uncordon. An unfinished or unread drain requires consent to open.
     *
     * @param string $nodeId Node to open for placement
     * @param bool $cancelDrain Consent to end a drain that is unfinished or whose record cannot be read
     * @param Closure(NodeUncordonOutcome): void $reply Told once how the command ended, possibly inline
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the transport cannot obtain entropy, after the caller was told
     */
    public function open(string $nodeId, bool $cancelDrain, Closure $reply): void
    {
        $registry = Hilos::$cluster->registry();
        $node = $registry->node($nodeId);
        $term = $this->leadingTerm();
        if ($term === null || !$this->hasQuorum() || $node?->placementStatedRevision === null
            || ($node->placementConfirmed() && $node->placementMode === NodePlacementMode::Open)) {
            // The mode control answers each of these by itself, with no order.
            $this->modes->change(
                $nodeId,
                NodePlacementMode::Open,
                static function (NodePlacementModeOutcome $placement) use ($registry, $nodeId, $reply): void {
                    $applied = $placement->result === NodePlacementModeResult::Applied;
                    $reply(self::uncordoned($registry, $nodeId, $placement, $applied ? NodeDrainReport::NONE : null));
                },
            );
            return;
        }
        if (isset($this->waiting[$nodeId]) || isset($this->opening[$nodeId])) {
            $reply(self::uncordoned($registry, $nodeId, $this->openingRefused($nodeId, NodePlacementModeRefusal::Busy), null));
            return;
        }

        $generation = $this->generation;
        $this->opening[$nodeId] = true;
        $answered = false;
        $done = function (NodePlacementModeOutcome $placement, ?string $drain) use ($registry, $nodeId, $generation, $reply, &$answered): void {
            if ($answered) {
                return;
            }
            $answered = true;
            if ($generation === $this->generation) {
                unset($this->opening[$nodeId]);
            }
            $reply(self::uncordoned($registry, $nodeId, $placement, $drain));
        };
        $request = $this->openingRead($node, $term);
        if ($request === null) {
            $this->orderOpening($node, $term, $generation, $cancelDrain, null, $done);
            return;
        }
        try {
            $this->mesh->requestDrain($nodeId, $request,
                function (PeerRequestOutcome $outcome) use ($node, $term, $generation, $cancelDrain, $request, $done, &$answered): void {
                    // An entropy refusal ends the command at once, and the transport can still tell how the read ended.
                    if ($answered) {
                        return;
                    }
                    $page = $outcome->reply;
                    $read = $outcome->outcome === DeliveryOutcome::Done && $page instanceof PeerNodeDrainStatusDTO && $page->matchesRequest($request);
                    $this->orderOpening($node, $term, $generation, $cancelDrain, $read ? $page->status : null, $done);
                },
                fn (): bool => $this->openingRefusal($node, $term, $generation) === null,
            );
        } catch (Throwable $failure) {
            $done($this->modeOutcome($nodeId, NodePlacementModeResult::Unknown), null);
            throw $failure;
        }
    }

    /**
     * @param string $nodeId Source node
     * @param Closure(NodeDrainReport): void $reply Current progress, possibly inline
     * @param ?string $start Previously observed start, paired with revision
     * @param ?int $revision Previously observed revision
     * @throws RandomException When request admission cannot obtain entropy
     * @throws PeerTransportException When the read coordinates are invalid
     */
    public function status(string $nodeId, Closure $reply, ?string $start = null, ?int $revision = null): void
    {
        $node = $this->node($nodeId);
        $term = $this->leadingTerm();
        if ($term === null || $node?->start === null || (($start === null) !== ($revision === null))
            || !$this->current($nodeId, $term, $start ?? $node->start, $revision ?? $node->placementRevision, $node->placementMode)
            || ($node->placementMode === NodePlacementMode::Blocked && $node->placementRevision <= 0)) {
            $reply($this->unknown($nodeId));
            return;
        }
        if ($node->placementMode === NodePlacementMode::Open) {
            $reply($this->report($nodeId, $node->start, $node->placementStatement(), 0, NodeDrainReport::NONE, new NodeDrainSnapshot()));
            return;
        }
        $this->read($nodeId, $term, $node->start, $node->placementRevision, $reply);
    }

    /**
     * Returns this node's own drain record, for inspection (HIL-2785).
     *
     * Read from the process that owns it, without a leader or a connection.
     *
     * @return NodeDrainReport Record under the current start and block, unknown until this node has confirmed them
     */
    public function localReport(): NodeDrainReport
    {
        $node = $this->node($this->localNodeId);
        if ($node?->start === null) {
            return $this->unknown($this->localNodeId);
        }
        $entrance = $node->browserEntrance;

        return $this->local->read($this->localNodeId, $node->start, $node->placementRevision, $this->leadingTerm() !== null,
            $entrance, $entrance === null ? null : $this->browsers($this->localNodeId));
    }

    /**
     * Returns the drain passes this leader holds now, for inspection (HIL-2785).
     *
     * Reads the slots as they stand: it asks no source, starts or advances no walk and wakes no pass.
     * A missing pass does not prove a completed drain: a source out of the leader's reach can lose its pass too.
     *
     * @return ?NodeDrainPassesSnapshot Null while this node leads no drains, for want of leadership or quorum
     */
    public function passes(): ?NodeDrainPassesSnapshot
    {
        $term = $this->authority;
        if ($term === null || !$this->holdsAuthority($term)) {
            return null;
        }

        $snapshots = [];
        foreach ($this->passes as $pass) {
            $entry = $pass->recovering ?? $pass->starting ?? $pass->move?->source ?? $pass->request?->entry;
            $noDestination = [];
            foreach ($pass->entries as $id => $address) {
                if ($address->reason === NodeDrainEntry::NO_DESTINATION) {
                    $noDestination[$id] = $this->placement->drainDestinationRefusals($address, $pass->excluded[$id] ?? []);
                }
            }
            $snapshots[$pass->nodeId] = new NodeDrainPassSnapshot($pass->nodeId, $pass->start, $pass->revision, $pass->version,
                $this->stage($pass), $entry?->agentId() ?? $pass->checkingAddress, array_map(strval(...), array_keys($pass->held)),
                $noDestination);
        }
        ksort($snapshots, SORT_STRING);

        return new NodeDrainPassesSnapshot($term, $this->scan !== null || $this->sources !== [], array_values($snapshots));
    }

    /** Forget the old leader's execution slots. The source record survives. */
    public function retire(): void
    {
        ++$this->generation;
        $this->authority = null;
        $this->coordinator = null;
        $this->epoch = null;
        $this->scan = null;
        $this->afterHeartbeat = [];
        $this->sources = $this->passes = $this->ready = $this->watching = $this->waiting = $this->opening = [];
        $this->capacity = $this->destinations = [];
        $this->destinationCapacities = [];
        $this->checking = null;
        $this->placement?->cancelDrainWait();
    }

    /** @param ?int $term Term held by local placement, absent on a follower */
    public function reconcile(?int $term): void
    {
        try {
            $leader = $term === null ? null : Hilos::$cluster?->leadership();
            if (!$leader instanceof LeadershipTerm || !$leader->amLeader() || $leader->leaderId() !== $this->localNodeId
                || $term !== $leader->term() || !$leader->hasQuorum()) {
                if ($this->authority !== null) {
                    $this->retire();
                }
                return;
            }
            $coordinator = $leader instanceof ClusterCoordinator ? $leader : null;
            if ($this->authority === $term && $this->coordinator === $coordinator && $this->epoch === $coordinator?->epochRevision()) {
                if ($this->heartbeatReady()) {
                    $this->placement->wakeDrain();
                }
                return;
            }
            if ($this->authority !== null) {
                $this->retire();
            }
            $ids = Hilos::$cluster->registry()->knownNodeIds();
            $this->authority = $term;
            $this->coordinator = $coordinator;
            $this->epoch = $coordinator?->epochRevision();
            $this->scan = (static function () use ($ids): Generator {
                yield from $ids;
            })();
            $this->placement->wakeDrain();
        } catch (ClusterException|EnvException) {
            $this->retire();
        }
    }

    /** @param string $nodeId Node whose direct route or placement statement changed */
    public function sourceChanged(string $nodeId): void
    {
        if ($this->authority !== null) {
            $pass = $this->passes[$nodeId] ?? null;
            if ($pass !== null && !$this->owns($pass)) {
                // Placement owns any numbered Stop until its normal reply, replay or failover.
                if ($pass->move !== null && $pass->end === null && $pass->recovering === null) {
                    return;
                }
                $this->drop($pass);
            }
            $this->sources[$nodeId] = true;
            $this->placement->wakeDrain();
        }
    }

    /** @param string $nodeId Source whose full picture is now available */
    public function pictureReceived(string $nodeId): void
    {
        $pass = $this->passes[$nodeId] ?? null;
        if ($pass?->awaitingPicture) {
            $pass->awaitingPicture = false;
            $this->schedule($pass);
        }
    }

    /**
     * A source that names its entrance closed releases the finish that waited for its browsers. A node without a
     * pass is checked like any changed source: a finish the source refused while its browsers were leaving
     * dropped the pass, and only this word brings it back.
     *
     * @param string $nodeId Node whose browser entrance changed state, or whose word about it was lost
     */
    public function browserEntranceChanged(string $nodeId): void
    {
        $pass = $this->passes[$nodeId] ?? null;
        if ($pass === null) {
            $this->sourceChanged($nodeId);
        } elseif ($pass->awaitingBrowsers) {
            $pass->awaitingBrowsers = false;
            // The source may have refused this very finish for the browsers that have left now.
            $pass->awaitChange = false;
            $this->schedule($pass);
        }
        $this->noteLostEntrances();
    }

    /**
     * @param string $nodeId Source of an exact Stop with uncertain admission
     * @param NodeDrainStopCondition $condition Coordinates of the original Stop
     * @return bool Whether a confirmed later mode revision precludes first admission on this same process
     */
    public function blockWasReplaced(string $nodeId, NodeDrainStopCondition $condition): bool
    {
        $node = $this->node($nodeId);
        return $node?->start === $condition->start && $node->placementConfirmed() && $node->placementRevision > $condition->revision;
    }

    /**
     * @param string $nodeId Host whose availability was announced
     * @param ?list<string> $tags Current capabilities and capacity
     * @param bool $becameAvailable Confirmed opening or return from a departure
     */
    public function destinationOnline(string $nodeId, ?array $tags, bool $becameAvailable): void
    {
        if ($this->authority === null) {
            return;
        }
        $current = NodeCapacities::fromTags($tags ?? []);
        $previous = $this->destinationCapacities[$nodeId] ?? $current;
        $changed = $becameAvailable || !$current->sameAdvertisementAs($previous);
        $this->destinationCapacities[$nodeId] = $current;
        $this->destinationChanged($nodeId, $changed);
    }

    /**
     * @param string $nodeId Node offering placement room
     * @param bool $changed Independent release or genuine change to the host's availability
     */
    public function destinationChanged(string $nodeId, bool $changed = true): void
    {
        if ($this->capacity !== []) {
            $revision = ++$this->destinationRevision;
            $this->destinations[$nodeId] = [$revision, $changed ? $revision : ($this->destinations[$nodeId][1] ?? 0)];
            $this->placement->wakeDrain();
        }
    }

    /** @param string $nodeId Source whose temporary obstacles reached their own deadline */
    public function retry(string $nodeId): void
    {
        $pass = $this->passes[$nodeId] ?? null;
        if ($pass !== null && $pass->timed !== []) {
            $pass->retry = $pass->timed;
            $pass->timed = [];
            $this->schedule($pass);
        }
    }

    /**
     * @param string $agentId Reservation change or applied hosting evidence
     * @param ?PlacementId $worker Fresh worker confirmation from the holder
     */
    public function changed(string $agentId, ?PlacementId $worker = null): void
    {
        if ($this->passes === []) {
            return;
        }
        $record = $this->placement->registry()->get($agentId);
        $source = $record?->nodeId === null ? null : ($this->passes[$record->nodeId] ?? null);
        if ($source !== null && $record->state->hostsAgent() && $this->local->includes($record->agentType)
            && !isset($source->entries[$agentId])) {
            try {
                $source->discover(new NodeDrainEntry($record->agentType, $record->agentIndex, $record->placementId,
                    NodeDrainEntry::PENDING, $source->nodeId));
            } catch (InvalidArgumentException $failure) {
                $this->drop($source);
                Logger::warning("Cannot collect a drain reservation: {$failure->getMessage()}");
            }
        }
        $nodeId = $this->watching[$agentId] ?? null;
        $pass = $nodeId === null ? null : ($this->passes[$nodeId] ?? null);
        $entry = $pass?->entries[$agentId] ?? null;
        if ($pass?->recovering?->agentId() === $agentId) {
            if (!$pass->awaitingPicture && $pass->request === null) {
                $this->schedule($pass);
            }
            return;
        }
        if ($entry?->state === NodeDrainEntry::REMAINING && (isset($pass->held[$agentId]) || isset($pass->waiting[$agentId])
            || $record?->state === PlacementState::Stopped || $record?->state === PlacementState::Refused
            || ($entry->reason === NodeDrainEntry::BUSY && $worker?->equals($entry->placementId))
            || (!$pass->partial && ($record === null || !$record->state->hostsAgent() || $record->nodeId !== $nodeId
                || !$entry->placementId?->equals($record->placementId) || !$record->workerStarted)))) {
            $pass->todo[$agentId] = true;
        } elseif ($source !== null && isset($source->missing[$agentId])) {
            $pass = $source;
        } else {
            return;
        }
        $this->schedule($pass);
    }

    /**
     * @internal
     * @param PlacementRecord $record Current source reservation
     * @return ?NodeDrainEntry Exact drain entry whose addressed cleanup can spend the drain's portion
     */
    public function cleanupEntry(PlacementRecord $record): ?NodeDrainEntry
    {
        $pass = $record->nodeId === null ? null : ($this->passes[$record->nodeId] ?? null);
        $entry = $pass?->entries[$record->agentId()] ?? null;
        return $entry?->placementId?->equals($record->placementId) && $this->owns($pass) ? $entry : null;
    }

    /**
     * @param string $agentId Address whose former holder reported a removal
     * @param string $nodeId Holder reporting that its failed execution ended
     * @param ?PlacementId $order Exact order withdrawn behind its write barrier
     */
    public function cleanupStopped(string $agentId, string $nodeId, ?PlacementId $order): void
    {
        $source = $this->watching[$agentId] ?? null;
        $pass = $source === null ? null : ($this->passes[$source] ?? null);
        $cleanup = $pass?->move?->cleanup;
        if ($cleanup?->nodeId === $nodeId && $cleanup->placementId->equals($order) && $this->owns($pass)) {
            $pass->move->cleanup = null;
            $this->schedule($pass);
        }
    }

    /** @return bool Whether a retained portion has work it can do without a new reply or timer */
    public function hasReadyWork(): bool
    {
        return $this->ready !== [] || $this->scan !== null || $this->sources !== [] || $this->heartbeatReady()
            || $this->checking !== null || $this->destinations !== [];
    }

    /**
     * Advance each ready source at most once. Replies only queue a later turn.
     *
     * @param int $term Current placement authority
     * @param int $budget Addresses or effects left in this portion
     * @param Closure(): bool $bound Whether the guarded placement pass still owns its binding
     * @throws RandomException When the peer transport cannot admit a request
     * @throws EventLoopException When the placement loop cannot schedule a move
     */
    public function advance(int $term, int $budget, Closure $bound): void
    {
        if ($this->authority !== $term || !$bound()) {
            return;
        }
        $this->discover($term, $budget);
        $this->checkDestinations($budget, $bound);
        foreach (array_slice($this->ready, 0, $budget, true) as $nodeId => $pass) {
            if ($budget <= 0 || !$bound()) {
                break;
            }
            if (($this->ready[$nodeId] ?? null) !== $pass) {
                continue;
            }
            unset($this->ready[$nodeId]);
            --$budget;
            if ($pass->term !== $term || !$this->owns($pass)) {
                $this->drop($pass);
                continue;
            }
            try {
                if ($pass->reading === null && $pass->cursor !== null) {
                    $this->load($pass);
                } elseif ($pass->reading !== null || $pass->inventory?->valid()) {
                    $this->collect($pass, $budget);
                } elseif ($pass->recovering !== null) {
                    $this->recover($pass, $pass->recovering, $budget, $bound);
                } elseif ($pass->starting !== null) {
                    $this->move($pass, $pass->starting, $budget, $bound);
                } elseif ($pass->end !== null) {
                    $this->settle($pass, $budget, $bound);
                } elseif ($pass->missing !== []) {
                    $this->write($pass, $pass->missing[array_key_first($pass->missing)]);
                } elseif ($pass->todo !== [] || $pass->retry !== []) {
                    $id = $pass->checkingAddress ?? (string)(array_key_first($pass->todo) ?? array_key_first($pass->retry));
                    $this->visit($pass, $id, $budget, $bound);
                } elseif ($pass->partial) {
                    if ($pass->timed !== []) {
                        $this->placement->waitForDrain($pass->nodeId);
                    }
                } elseif ($pass->held === []) {
                    if (!$this->placement->hasDrainPicture($pass->nodeId)) {
                        $pass->awaitingPicture = true;
                    } elseif ($this->node($pass->nodeId)?->browserEntrance === BrowserEntranceState::Leaving) {
                        // The drain is not over while browsers are connected to the source: its next word wakes the pass.
                        $pass->awaitingBrowsers = true;
                    } else {
                        $this->write($pass);
                    }
                }
            } catch (EventLoopException $failure) {
                throw $failure;
            } catch (LogicException|HilosException $failure) {
                $this->drop($pass);
                Logger::warning("Drain of '{$pass->nodeId}' could not advance: {$failure->getMessage()}");
            }
        }
    }

    /**
     * @param int $budget Remaining placement steps
     * @param Closure(): bool $bound Current placement binding
     * @throws EventLoopException When the profile lookup loses the event loop
     */
    private function checkDestinations(int &$budget, Closure $bound): void
    {
        $limit = intdiv($budget, 2);
        while ($limit-- > 0 && $bound()) {
            if ($this->checking === null) {
                $node = array_key_first($this->destinations);
                if ($node === null) {
                    break;
                }
                [$revision, $changed] = $this->destinations[$node];
                $this->checking = $this->capacityChecks((string)$node, $revision, $changed);
                unset($this->destinations[$node]);
            }
            --$budget;
            $walk = $this->checking;
            try {
                $walk->next();
            } catch (EventLoopException $failure) {
                if ($this->checking === $walk) {
                    $this->checking = null;
                }
                throw $failure;
            }
            $failure = $walk->current();
            if ($failure !== null) {
                throw $failure;
            }
            if ($this->checking === $walk && !$walk->valid()) {
                $this->checking = null;
            }
        }
    }

    /**
     * @param string $source Source whose address is waiting for room
     * @param string $id Waiting agent id
     * @param int $revision Offer preceding this walk
     * @param int $changed Most recent genuine change queued for this offer
     * @param PlacementCandidate $candidate Capacity found for the node offering room
     * @param DrainPlacementFit $fit Facts supporting the offer at this address
     * @throws EventLoopException When the profile lookup loses the event loop
     */
    private function considerDestination(
        string $source, string $id, int $revision, int $changed, PlacementCandidate $candidate, DrainPlacementFit $fit,
    ): void {
        $target = $candidate->nodeId;
        $pass = $this->passes[$source] ?? null;
        $since = $this->capacity[$source][$id] ?? null;
        if ($source === $target || $pass === null || $since === null || $since >= $revision || !$this->owns($pass)
            || isset($pass->excluded[$id][$target])
            || ($pass->checkingAddress !== $id && (isset($pass->todo[$id]) || isset($pass->nextPass[$id]) || isset($pass->retry[$id])))) {
            return;
        }
        $entry = $this->capacityEntry($pass, $id);
        if ($entry === null || ($entry->reason === NodeDrainEntry::RETURNED && $since >= $changed)) {
            return;
        }
        try {
            if (!$this->placement->acceptsDrainOffer($entry, $candidate, $fit)
                || !$this->owns($pass) || $this->capacityEntry($pass, $id) !== $entry) {
                return;
            }
        } catch (EventLoopException $failure) {
            throw $failure;
        } catch (LogicException|HilosException $failure) {
            Logger::warning("Cannot check drain destination '{$target}' for '{$id}': {$failure->getMessage()}");
            return;
        }
        if ($pass->checkingAddress === $id) {
            // This offer can be newer than the reservation snapshot the precheck is walking.
            $pass->checkAgain = true;
        } elseif ($pass->partial) {
            $pass->todo[$id] = true;
            $this->schedule($pass);
        } else {
            $pass->nextPass[$id] = true;
        }
    }

    private function capacityEntry(NodeDrainPass $pass, string $id): ?NodeDrainEntry
    {
        $recording = $pass->request?->entry;
        // An offer can be queued for this return while its receipt is pending. The write owns
        // the pass until the exact reply arrives, and a failed receipt discards that queue.
        if ($recording?->reason === NodeDrainEntry::RETURNED && $recording->agentId() === $id) {
            return $recording;
        }
        return $pass->entries[$id] ?? null;
    }

    /**
     * @param string $target Node offering room
     * @param int $revision Offer preceding this walk
     * @param int $changed Most recent genuine change queued for this offer
     * @return Generator<int, ?EventLoopException> Steps with any address failure returned to the scheduler
     * @throws EventLoopException When the target load lookup loses the event loop
     */
    private function capacityChecks(string $target, int $revision, int $changed): Generator
    {
        try {
            $offer = yield from $this->placement->drainDestinationOffer($target);
            if ($offer === null) {
                return;
            }
            foreach ($this->capacity as $source => $addresses) {
                foreach ($addresses as $id => $since) {
                    yield;
                    if (!$this->placement->drainFitIsCurrent($offer[1])) {
                        $offer = yield from $this->placement->drainDestinationOffer($target);
                        if ($offer === null) {
                            return;
                        }
                    }
                    try {
                        $this->considerDestination((string)$source, (string)$id, $revision, $changed, ...$offer);
                    } catch (EventLoopException $failure) {
                        // The next turn can check the remaining addresses under a valid binding.
                        yield $failure;
                    }
                }
            }
        } catch (EventLoopException $failure) {
            throw $failure;
        } catch (LogicException|HilosException $failure) {
            Logger::warning("Cannot read drain capacity for '{$target}': {$failure->getMessage()}");
        }
    }

    private function stage(NodeDrainPass $pass): NodeDrainStage
    {
        return match (true) {
            isset($this->afterHeartbeat[$pass->nodeId]), $pass->awaitingPicture, $pass->awaitingBrowsers => NodeDrainStage::Waiting,
            $pass->request?->action === PeerNodeDrainDTO::READ => NodeDrainStage::Reading,
            $pass->request !== null => NodeDrainStage::Recording,
            $pass->cursor !== null, $pass->reading !== null, !$pass->collected => NodeDrainStage::Reading,
            $pass->recovering !== null => NodeDrainStage::Recovering,
            $pass->starting !== null => NodeDrainStage::Choosing,
            $pass->move !== null && $pass->end === null => NodeDrainStage::Moving,
            $pass->end !== null, $pass->missing !== [], $pass->todo !== [], $pass->retry !== [] => NodeDrainStage::Checking,
            default => NodeDrainStage::Waiting,
        };
    }

    private function heartbeatReady(): bool
    {
        $id = array_key_first($this->afterHeartbeat);
        return $id !== null && $this->coordinator->heartbeatsSent() > $this->afterHeartbeat[$id];
    }

    private function discover(int $term, int &$budget): void
    {
        // Leave room for an existing source even during a large election walk.
        $limit = max(1, intdiv($budget, 2));
        while ($limit-- > 0 && ($this->sources !== [] || $this->scan?->valid() || $this->heartbeatReady())) {
            --$budget;
            if ($this->heartbeatReady()) {
                $id = (string)array_key_first($this->afterHeartbeat);
                unset($this->afterHeartbeat[$id]);
                if (isset($this->passes[$id])) {
                    $this->schedule($this->passes[$id]);
                }
                continue;
            }
            if ($this->sources !== []) {
                $id = (string)array_key_first($this->sources);
                unset($this->sources[$id]);
            } else {
                $id = $this->scan->current();
                $this->scan->next();
                $this->destinationCapacities[$id] ??= NodeCapacities::fromTags($this->placement->drainDestinationTags($id) ?? []);
            }
            $node = $this->node($id);
            $previous = $this->passes[$id] ?? null;
            if ($previous !== null) {
                if ($this->owns($previous)) {
                    continue;
                }
                $this->drop($previous);
            }
            if (!isset($this->waiting[$id]) && $node?->start !== null && $node->placementRevision > 0
                && $this->current($id, $term, $node->start, $node->placementRevision)) {
                $this->openPass($id, $term, $node->start, $node->placementRevision);
            }
        }
        if (!$this->scan?->valid()) {
            $this->scan = null;
        }
    }

    private function start(NodeDrainReport $report, int $term): void
    {
        if ($this->placement === null || !in_array($report->status, [NodeDrainReport::IN_PROGRESS, NodeDrainReport::PARTIAL], true)
            || !$this->current($report->nodeId, $term, $report->start, $report->revision)) {
            return;
        }
        $nodeId = $report->nodeId;
        $previous = $this->passes[$nodeId] ?? null;
        if ($previous === null || !$this->owns($previous)) {
            $this->openPass($nodeId, $term, $report->start, $report->revision);
        }
    }

    private function openPass(string $nodeId, int $term, string $start, int $revision): NodeDrainPass
    {
        $this->placement->cancelDrainWait($nodeId);
        unset($this->capacity[$nodeId]);
        $pass = new NodeDrainPass($nodeId, $term, $start, $revision, $this->placement->drainRecords($nodeId));
        $this->passes[$nodeId] = $pass;
        $this->schedule($pass);
        return $pass;
    }

    private function rereadBeforeStop(NodeDrainPass $pass): void
    {
        $fresh = $this->openPass($pass->nodeId, $pass->term, $pass->start, $pass->revision);
        $fresh->beforeStop = $pass;
    }

    private function owns(NodeDrainPass $pass): bool
    {
        return ($this->passes[$pass->nodeId] ?? null) === $pass
            && $this->current($pass->nodeId, $pass->term, $pass->start, $pass->revision);
    }

    private function drop(NodeDrainPass $pass): void
    {
        if (($this->passes[$pass->nodeId] ?? null) === $pass) {
            $address = ($pass->recovering ?? $pass->starting ?? $pass->move?->source)?->agentId();
            if ($address !== null && ($this->watching[$address] ?? null) === $pass->nodeId) {
                unset($this->watching[$address]);
            }
            unset($this->passes[$pass->nodeId], $this->ready[$pass->nodeId], $this->afterHeartbeat[$pass->nodeId], $this->capacity[$pass->nodeId]);
            $this->placement->cancelDrainWait($pass->nodeId);
            if ($this->passes === []) {
                $this->watching = [];
            }
        }
    }

    private function schedule(NodeDrainPass $pass): void
    {
        if (($this->passes[$pass->nodeId] ?? null) === $pass && !isset($this->afterHeartbeat[$pass->nodeId])
            && !$pass->awaitingPicture && !$pass->awaitingBrowsers && $pass->request === null
            && ($pass->move === null || $pass->end !== null || $pass->recovering !== null)) {
            $this->ready[$pass->nodeId] = $pass;
            $this->placement->wakeDrain();
        }
    }

    /**
     * One page per scheduled turn, including on the local source. No effects until the last page.
     *
     * @param NodeDrainPass $pass Exact slot for this version
     * @throws PeerTransportException When the page coordinates are invalid
     * @throws RandomException When request admission cannot obtain entropy
     */
    private function load(NodeDrainPass $pass): void
    {
        $request = new PeerNodeDrainDTO($pass->term, $pass->start, $pass->revision, PeerNodeDrainDTO::READ, $pass->version, $pass->cursor);
        $pass->request = $request;
        $current = fn (): bool => $this->owns($pass) && $pass->request === $request;
        $this->mesh->requestDrain($pass->nodeId, $request, function (PeerRequestOutcome $outcome) use ($pass, $request, $current): void {
            if ($pass->request !== $request) {
                return;
            }
            if (!$current()) {
                $this->drop($pass);
                return;
            }
            $pass->request = null;
            $page = $outcome->reply;
            if ($outcome->outcome !== DeliveryOutcome::Done || !$page instanceof PeerNodeDrainStatusDTO || !$page->matchesRequest($request)) {
                if ($pass->retryRead) {
                    $fresh = $this->openPass($pass->nodeId, $pass->term, $pass->start, $pass->revision);
                    $fresh->retryRead = false;
                    $fresh->unconfirmed = $pass->unconfirmed;
                    $fresh->awaitChange = $pass->awaitChange;
                    $fresh->beforeStop = $pass->beforeStop;
                    if ($outcome->reason === DeliveryRefusalReason::NotLeader && $this->coordinator !== null) {
                        // A follower master takes orders only after hearing this leader's heartbeat.
                        unset($this->ready[$pass->nodeId]);
                        $this->afterHeartbeat[$pass->nodeId] = $this->coordinator->heartbeatsSent();
                    }
                } else {
                    $this->drop($pass);
                }
                return;
            }
            $partial = $page->status === NodeDrainReport::PARTIAL;
            if ((!$partial && $page->status !== NodeDrainReport::IN_PROGRESS) || ($pass->version !== 0 && $pass->partial !== $partial)
                || $page->version < ($pass->unconfirmed?->version ?? $pass->version)) {
                $this->drop($pass);
                return;
            }
            if ($pass->version === 0) {
                Logger::info("Drain of '{$pass->nodeId}' read block {$pass->revision} at version {$page->version} in term {$pass->term}");
                $pass->partial = $partial;
                if ($partial) {
                    // This version already closed collection. Learning about it is not permission to move again.
                    $pass->inventory = null;
                    $pass->collected = true;
                    $pass->missing = $pass->todo = [];
                }
            }
            $pass->version = $page->version;
            $pass->cursor = $page->nextCursor;
            $pass->reading = (static function () use ($page): Generator {
                yield from $page->entries;
            })();
            $this->schedule($pass);
        }, $current);
    }

    private function collect(NodeDrainPass $pass, int &$budget): void
    {
        while ($budget > 0 && $pass->reading?->valid()) {
            $entry = $pass->reading->current();
            $id = $entry->agentId();
            if (isset($pass->entries[$id]) || ($entry->state === NodeDrainEntry::MOVING
                && ($entry->nodeId !== $pass->nodeId || $pass->recovering !== null))) {
                $this->drop($pass);
                return;
            }
            $pass->includeEntry($entry);
            $beforeStop = $pass->beforeStop;
            $unconfirmed = $pass->unconfirmed?->entry;
            if ($beforeStop !== null && ($unconfirmed === null || $unconfirmed->agentId() === $id)
                && (($beforeStop->entries[$id] ?? null) == $entry || $unconfirmed == $entry)) {
                if (isset($beforeStop->excluded[$id])) {
                    $pass->excluded[$id] = $beforeStop->excluded[$id];
                }
                if (isset($beforeStop->nextPass[$id])) {
                    $pass->nextPass[$id] = true;
                }
                if ($entry->state === NodeDrainEntry::MOVING && ($beforeStop->starting ?? $beforeStop->move?->source) == $entry) {
                    $pass->selecting = $beforeStop->selecting;
                    $pass->cleanupAddress = $beforeStop->cleanupAddress;
                    $pass->cleanupProof = $beforeStop->cleanupProof;
                }
            }
            if ($entry->state === NodeDrainEntry::REMAINING) {
                $this->watchObstacle($pass, $entry);
                if ($pass->partial) {
                    $this->changed($id);
                }
            }
            $pass->reading->next();
            --$budget;
        }
        if (!$pass->reading?->valid()) {
            $pass->reading = null;
        }
        if ($pass->reading !== null || $pass->cursor !== null) {
            $this->schedule($pass);
            return;
        }
        $pass->beforeStop = null;
        while ($budget > 0 && $pass->inventory?->valid()) {
            $record = $pass->inventory->current();
            if ($record !== null && $this->local->includes($record->agentType)) {
                $pass->discover(new NodeDrainEntry($record->agentType, $record->agentIndex, $record->placementId,
                    NodeDrainEntry::PENDING, $pass->nodeId));
            }
            $pass->inventory->next();
            --$budget;
        }
        $pass->collected = !$pass->inventory?->valid();
        $this->schedule($pass);
    }

    private function watchObstacle(NodeDrainPass $pass, NodeDrainEntry $entry): void
    {
        $id = $entry->agentId();
        $this->watching[$id] = $pass->nodeId;
        if ($entry->reason === NodeDrainEntry::BUSY || $entry->reason === NodeDrainEntry::NO_DESTINATION) {
            $pass->timed[$id] = true;
        }
        if ($entry->reason === NodeDrainEntry::NO_DESTINATION || $entry->reason === NodeDrainEntry::RETURNED) {
            $this->capacity[$pass->nodeId][$id] ??= $this->destinationRevision;
        }
    }

    /**
     * Hold the whole source until placement proves a single outcome for this exact predecessor.
     * A still-running predecessor needs another conditional moving acknowledgement before a Stop.
     *
     * @param NodeDrainPass $pass Current leader's pass
     * @param NodeDrainEntry $entry Outstanding move read from the source
     * @param int $budget Steps left in this drain portion
     * @param Closure(): bool $bound Whether this pass still owns the binding
     * @throws InvalidArgumentException When placement returns inconsistent evidence
     * @throws PeerTransportException When the update coordinates are invalid
     * @throws RandomException When request admission cannot obtain entropy
     */
    private function recover(NodeDrainPass $pass, NodeDrainEntry $entry, int &$budget, Closure $bound): void
    {
        $id = $entry->agentId();
        $this->watching[$id] = $pass->nodeId;
        if (!$this->placement->hasDrainPicture($pass->nodeId)) {
            $pass->awaitingPicture = true;
            return;
        }
        if ($this->checkCleanup($pass, $id, $budget, $bound)) {
            $this->schedule($pass);
            return;
        }
        $next = $this->resolution($pass, $entry);
        if ($next !== null) {
            if ($next->state !== NodeDrainEntry::MOVING) {
                $pass->selecting = null;
                unset($pass->excluded[$id], $pass->nextPass[$id]);
            }
            $this->write($pass, $next);
        }
    }

    /**
     * @param NodeDrainPass $pass Slot that may still know a refusal whose receipt was lost
     * @param NodeDrainEntry $entry Outstanding source order
     * @return ?NodeDrainEntry Conditional result, absent until placement settles
     * @throws InvalidArgumentException When placement returns inconsistent evidence
     */
    private function resolution(NodeDrainPass $pass, NodeDrainEntry $entry): ?NodeDrainEntry
    {
        $id = $entry->agentId();
        $cleanup = $this->placement->drainAwaitsCleanup($id, $pass->cleanupAddress === $id ? $pass->cleanupProof : null);
        $next = $this->placement->drainResolution($entry, $cleanup);
        $unconfirmed = $pass->unconfirmed?->entry;
        if ($pass->move?->cleanup !== null && $next?->state !== NodeDrainEntry::MOVED && $next?->reason !== NodeDrainEntry::RETURNED) {
            // An empty picture from before the failed order may still be current when the cleanup outcome expires.
            return null;
        }
        if ($next === $entry && $unconfirmed?->state === NodeDrainEntry::REMAINING
            && $unconfirmed->agentId() === $entry->agentId() && $entry->placementId->equals($unconfirmed->placementId)
            && $unconfirmed->nodeId === $pass->nodeId) {
            // The worker never left. Retain the proven refusal instead of asking the busy worker to stop twice.
            return $unconfirmed;
        }
        return $next;
    }

    /**
     * @param NodeDrainPass $pass Source slot
     * @param string $id Next address
     * @param int $budget Steps left for the reservation walk
     * @param Closure(): bool $bound Current placement binding
     * @throws HilosException When an agent's placement profile cannot be built
     * @throws LogicException When a declared cost is invalid
     * @throws InvalidArgumentException When the address or move evidence is inconsistent
     * @throws PeerTransportException When the update coordinates are invalid
     * @throws RandomException When request admission cannot obtain entropy
     */
    private function visit(NodeDrainPass $pass, string $id, int &$budget, Closure $bound): void
    {
        if ($this->checkCleanup($pass, $id, $budget, $bound)) {
            $pass->checkingAddress = $id;
            $this->schedule($pass);
            return;
        }
        $check = $pass->destinationCheck;
        $checkAgain = $pass->checkAgain;
        $pass->destinationCheck = $pass->checkingAddress = null;
        $pass->checkAgain = false;
        unset($pass->todo[$id], $pass->held[$id], $pass->retry[$id], $pass->timed[$id], $pass->nextPass[$id], $this->watching[$id]);
        $entry = $pass->entries[$id];
        $record = $this->placement->registry()->get($id);
        $order = $this->placement->confirmedWorkerOrder($id, $pass->nodeId);
        $cleanup = $this->placement->drainAwaitsCleanup($id, $pass->cleanupProof);
        $pending = $this->placement->drainOrderPending($pass->nodeId, $id, $cleanup);
        $verdict = $this->placement->drainMoveVerdict($entry->agentType, $entry->agentIndex, $cleanup);
        if ($record?->state === PlacementState::Stopped || $record?->state === PlacementState::Refused) {
            unset($pass->waiting[$id], $pass->excluded[$id]);
        }
        if (!$pending && $record?->state === PlacementState::Stopped && $record->nodeId === null) {
            $this->write($pass, new NodeDrainEntry($entry->agentType, $entry->agentIndex, $record->placementId,
                NodeDrainEntry::WITHDRAWN, null, NodeDrainEntry::CANCELED));
            return;
        }
        if (isset($pass->waiting[$id]) && !$pending && $record?->nodeId !== null && $record->nodeId !== $pass->nodeId
            && $verdict->isAllowed() && $this->placement->hasConfirmedWorkerReplacement($id, $pass->nodeId, $entry->placementId)) {
            unset($pass->waiting[$id]);
            $this->write($pass, new NodeDrainEntry($entry->agentType, $entry->agentIndex, $record->placementId,
                NodeDrainEntry::MOVED, $record->nodeId));
            return;
        }
        if ($pass->partial && $record?->state !== PlacementState::Refused
            && ($pending || $record === null || isset($pass->waiting[$id]) || !$order?->equals($entry->placementId) || !$verdict->isAllowed())) {
            // A missing reservation, incomplete picture or another worker cannot replace the last confirmed obstacle.
            $this->watching[$id] = $pass->nodeId;
            if (!isset($pass->waiting[$id]) || $pending || $record?->state->hostsAgent()) {
                $pass->held[$id] = true;
            }
            $this->schedule($pass);
            return;
        }
        $reason = match (true) {
            $record?->state === PlacementState::Refused => NodeDrainEntry::REFUSED,
            $record?->state === PlacementState::Stopped, $entry->reason === NodeDrainEntry::INTERRUPTED => NodeDrainEntry::INTERRUPTED,
            isset($pass->waiting[$id]), $record?->state === PlacementState::Failed,
            $record?->state === PlacementState::Unplaced => NodeDrainEntry::WAITING,
            $verdict->obstacle === MoveObstacle::Pinned => NodeDrainEntry::PINNED,
            $pending, $order === null, !$verdict->isAllowed() => NodeDrainEntry::STATE_UNKNOWN,
            !$order->equals($entry->placementId) && $entry->placementId !== null => NodeDrainEntry::INTERRUPTED,
            default => null,
        };
        if ($reason !== null) {
            if ($pending || $record === null || $reason === NodeDrainEntry::STATE_UNKNOWN
                || ($record->state === PlacementState::Stopped && $record->nodeId !== null)
                || ($record->state->hostsAgent() && (!$record->workerStarted || $reason === NodeDrainEntry::WAITING))) {
                $pass->held[$id] = true;
            }
            $this->watching[$id] = $pass->nodeId;
            $next = new NodeDrainEntry($entry->agentType, $entry->agentIndex, $order ?? $entry->placementId,
                NodeDrainEntry::REMAINING, $order === null ? null : $pass->nodeId, $reason);
            if ($next == $entry) {
                $this->schedule($pass);
            } else {
                $this->write($pass, $next);
            }
            return;
        }
        if ($entry->placementId === null || $entry->nodeId !== $pass->nodeId) {
            $pass->todo[$id] = true;
            $this->write($pass, new NodeDrainEntry($entry->agentType, $entry->agentIndex, $order, NodeDrainEntry::PENDING, $pass->nodeId));
            return;
        }
        if ($entry->reason === NodeDrainEntry::NO_DESTINATION || $entry->reason === NodeDrainEntry::RETURNED) {
            $finished = false;
            try {
                while ($budget > 0 && $bound()) {
                    --$budget;
                    $check ??= $this->placement->checkDrainDestinations(
                        $entry, $pass->excluded[$id] ?? [], Hilos::$cluster->registry()->knownNodeIds(),
                    );
                    $check->next();
                    if (!$check->valid()) {
                        $finished = true;
                        break;
                    }
                }
            } catch (EventLoopException $failure) {
                $pass->todo[$id] = true;
                $this->watching[$id] = $pass->nodeId;
                $this->schedule($pass);
                throw $failure;
            }
            if (!$finished || !$bound()) {
                $pass->checkingAddress = $id;
                $pass->destinationCheck = $check;
                $pass->checkAgain = $checkAgain;
                $pass->todo[$id] = true;
                $this->watching[$id] = $pass->nodeId;
                $this->schedule($pass);
                return;
            }
            if (!$this->owns($pass)) {
                $this->drop($pass);
                return;
            }
            if (!$check->getReturn()) {
                $this->watchObstacle($pass, $entry);
                if ($checkAgain) {
                    $pass->todo[$id] = true;
                }
                $this->schedule($pass);
                return;
            }
            if ($pass->entries[$id] !== $entry || !$order->equals($this->placement->confirmedWorkerOrder($id, $pass->nodeId))) {
                $pass->todo[$id] = true;
                $this->schedule($pass);
                return;
            }
        }
        $this->write($pass, new NodeDrainEntry($entry->agentType, $entry->agentIndex, $order, NodeDrainEntry::MOVING, $pass->nodeId));
    }

    /**
     * @param NodeDrainPass $pass Owner of the only outstanding update
     * @param ?NodeDrainEntry $entry Address to update, or null to finish the pass
     * @throws InvalidArgumentException When a recheck finds inconsistent move evidence
     * @throws PeerTransportException When the update coordinates are invalid
     * @throws RandomException When request admission cannot obtain entropy
     */
    private function write(NodeDrainPass $pass, ?NodeDrainEntry $entry = null): void
    {
        $request = new PeerNodeDrainDTO($pass->term, $pass->start, $pass->revision,
            $entry === null ? PeerNodeDrainDTO::FINISH : PeerNodeDrainDTO::PUT, $pass->version, entry: $entry);
        if ($pass->awaitChange && $request == $pass->unconfirmed) {
            // The same version still lacks the source's proof. A different live fact can resolve the outstanding order.
            if ($pass->recovering === null) {
                $this->drop($pass);
            }
            return;
        }
        $pass->request = $request;
        if ($entry !== null) {
            $id = $entry->agentId();
            $this->placement->cancelDrainWait($pass->nodeId);
            unset($this->capacity[$pass->nodeId][$id]);
            if (($this->capacity[$pass->nodeId] ?? []) === []) {
                unset($this->capacity[$pass->nodeId]);
            }
            if ($entry->reason === NodeDrainEntry::RETURNED && $pass->move !== null && $pass->move->excluded !== []
                && !$pass->move->source->placementId->equals($entry->placementId)) {
                unset($pass->excluded[$id]);
            }
            if ($entry->state === NodeDrainEntry::REMAINING) {
                $this->watchObstacle($pass, $entry);
            }
        }
        $current = fn (): bool => $this->owns($pass) && $pass->request === $request && $pass->version === $request->version
            && ($entry !== null || ($pass->todo === [] && $pass->missing === [] && $this->placement->hasDrainPicture($pass->nodeId)))
            && ($pass->recovering === null || $this->resolution($pass, $pass->recovering) == $entry);
        $this->mesh->requestDrain($pass->nodeId, $request, function (PeerRequestOutcome $outcome) use ($pass, $entry, $request, $current): void {
            if ($pass->request !== $request) {
                return;
            }
            if (!$this->owns($pass)) {
                $this->drop($pass);
                return;
            }
            $answer = $outcome->reply;
            if (!$current() || $outcome->outcome !== DeliveryOutcome::Done || !$answer instanceof PeerNodeDrainStatusDTO
                || !$answer->matchesRequest($request)) {
                // A failed receipt can hide an applied write. The replacement cursor must recover it from the source.
                $fresh = $this->openPass($pass->nodeId, $pass->term, $pass->start, $pass->revision);
                $fresh->unconfirmed = $request;
                $fresh->awaitChange = $request == $pass->unconfirmed || $outcome->reason === DeliveryRefusalReason::HandlerFailed;
                if ($entry?->state === NodeDrainEntry::MOVING && $pass->move === null && isset($pass->excluded[$entry->agentId()])) {
                    // This intent has no Stop in flight. Only the matching address can carry it across the read.
                    $fresh->beforeStop = $pass;
                }
                return;
            }
            $pass->request = $pass->unconfirmed = null;
            $pass->retryRead = true;
            $pass->version = $answer->version;
            if ($entry === null) {
                Logger::info("Drain of '{$pass->nodeId}' confirmed {$answer->status} at version {$answer->version}");
                if ($answer->status !== NodeDrainReport::PARTIAL) {
                    $this->drop($pass);
                    return;
                }
                $pass->partial = true;
                $pass->todo = $pass->nextPass;
                $pass->nextPass = [];
            } else {
                $pass->partial = false;
                $id = $entry->agentId();
                unset($pass->missing[$id]);
                $pass->entries[$id] = $entry;
                if ($pass->recovering !== null) {
                    $pass->recovering = null;
                    if ($entry->reason === NodeDrainEntry::WAITING) {
                        $pass->waiting[$id] = $pass->todo[$id] = true;
                    }
                }
                if ($entry->state === NodeDrainEntry::MOVED || $entry->state === NodeDrainEntry::WITHDRAWN) {
                    unset($this->watching[$id]);
                } elseif ($entry->state === NodeDrainEntry::MOVING) {
                    $pass->starting = $entry;
                }
                if ($entry->state !== NodeDrainEntry::PENDING) {
                    $outcome = $entry->reason ?? $entry->state;
                    Logger::info("Drain of '{$pass->nodeId}' confirmed '{$id}' as {$outcome} at version {$answer->version}");
                }
                $pass->move = $pass->end = null;
            }
            $this->schedule($pass);
        }, $current);
    }

    /**
     * @param NodeDrainPass $pass Execution slot held before entering the placement ports
     * @param NodeDrainEntry $entry Confirmed moving address
     * @param int $budget Steps left in this placement portion
     * @param Closure(): bool $bound Whether this portion still owns its binding
     * @throws HilosException When the move cannot select, stop or start the agent
     * @throws LogicException When a placement profile is invalid
     */
    private function move(NodeDrainPass $pass, NodeDrainEntry $entry, int &$budget, Closure $bound): void
    {
        if ($this->localVersionChanged($pass)) {
            $this->rereadBeforeStop($pass);
            return;
        }
        $id = $entry->agentId();
        $version = $pass->version;
        $generation = $this->generation;
        $source = WeakReference::create($pass);
        $sourceCurrent = function (bool $checkWorker = true) use ($source, $id, $entry, $version): bool {
            $pass = $source->get();
            return $pass !== null && $this->owns($pass) && $pass->version === $version && !$this->localVersionChanged($pass)
                && ($pass->entries[$id] ?? null) === $entry
                && (!$checkWorker || $entry->placementId->equals($this->placement->confirmedWorkerOrder($id, $pass->nodeId)));
        };
        $term = $pass->term;
        $mayContinue = fn (): bool => $this->generation === $generation && $this->holdsAuthority($term);
        $excluded = $pass->excluded[$id] ?? [];
        $choice = null;
        if ($sourceCurrent()) {
            try {
                $pass->selecting ??= $this->placement->selectDrainDestination($entry, $excluded);
                $choice = $pass->selecting?->advance($budget, $bound);
            } catch (EventLoopException $failure) {
                $pass->selecting = null;
                $this->schedule($pass);
                throw $failure;
            }
            if ($this->localVersionChanged($pass) && $this->owns($pass)) {
                $this->rereadBeforeStop($pass);
                return;
            }
            if ($sourceCurrent() && ($pass->selecting !== null && ($choice === null || !$pass->selecting->isCurrent()) || !$bound())) {
                $this->schedule($pass);
                return;
            }
        }
        if ($sourceCurrent() && $this->checkCleanup($pass, $id, $budget, $bound)) {
            $this->schedule($pass);
            return;
        }
        $cleanupProof = $pass->cleanupProof;
        $cleanup = $this->placement->drainAwaitsCleanup($id, $cleanupProof) === null ? null
            : fn (): bool => !$this->placement->drainAwaitsCleanup($id, $cleanupProof);
        $basisCurrent = $pass->selecting?->decisionBasis();
        $pass->starting = null;
        $decisionCurrent = fn (): bool => ($basisCurrent === null || $basisCurrent())
            && ($choice?->fit === null || $this->placement->drainFitIsCurrent($choice->fit));
        $move = new NodeDrainMove($entry, new NodeDrainStopCondition($pass->start, $pass->revision, $version),
            $sourceCurrent, $mayContinue, $excluded, $choice?->fit, $decisionCurrent, $cleanup);
        $this->watching[$id] = $pass->nodeId;
        $pass->move = $move;
        $end = function (MoveEnd|MoveVerdict $end) use ($source, $move): void {
            $pass = $source->get();
            if ($pass === null) {
                return;
            }
            if (!$this->owns($pass)) {
                $this->drop($pass);
                return;
            }
            if ($pass->move === $move && $pass->end === null) {
                if ($end instanceof MoveEnd && $end->outcome === MoveOutcome::Waiting) {
                    $record = $this->placement->registry()->get($move->source->agentId());
                    $move->waiting = $move->cleanup === null && in_array($record?->state, [PlacementState::Failed, PlacementState::Unplaced], true);
                }
                $pass->end = $end;
                $this->schedule($pass);
            }
        };
        if (!$sourceCurrent()) {
            $end(new MoveEnd(MoveOutcome::Interrupted));
            return;
        }
        $current = fn (): bool => $bound() && $decisionCurrent();
        $verdict = $this->placement->movePlanned($entry->agentType, $entry->agentIndex, $end, $move, $choice, $current);
        if (!$verdict->isAllowed()) {
            if ($this->localVersionChanged($pass) && $this->owns($pass)) {
                $this->rereadBeforeStop($pass);
                return;
            }
            if ($verdict->obstacle === MoveObstacle::StateUnknown && $sourceCurrent()
                && (!$current() || ($cleanupProof?->blocked === null && $cleanup !== null && !$cleanup()))) {
                $pass->move = null;
                $pass->starting = $entry;
                $this->schedule($pass);
                return;
            }
            $end($verdict);
        }
    }

    /**
     * @param NodeDrainPass $pass Active source pass
     * @param string $id Address whose former cleanup duties must be resolved
     * @param int $budget Steps left in the drain portion
     * @param Closure(): bool $bound Whether this pass still owns its binding
     * @return bool Whether the check needs another portion before the caller can decide
     */
    private function checkCleanup(NodeDrainPass $pass, string $id, int &$budget, Closure $bound): bool
    {
        $pass->cleanupProof = $this->placement->advanceDrainCleanup($id,
            $pass->cleanupAddress === $id ? $pass->cleanupProof : null, $budget, $bound);
        $pass->cleanupAddress = $id;
        return !$bound() || ($pass->cleanupProof !== null && $pass->cleanupProof->blocked === null && !$pass->cleanupProof->isClear());
    }

    private function localVersionChanged(NodeDrainPass $pass): bool
    {
        return $pass->nodeId === $this->localNodeId && $pass->version !== $this->local->version;
    }

    /**
     * @param NodeDrainPass $pass Source whose move ended on an earlier turn
     * @param int $budget Steps left in this drain portion
     * @param Closure(): bool $bound Whether this pass still owns the binding
     * @throws InvalidArgumentException When the outcome is inconsistent with its evidence
     * @throws PeerTransportException When the outcome cannot be addressed
     * @throws RandomException When request admission cannot obtain entropy
     */
    private function settle(NodeDrainPass $pass, int &$budget, Closure $bound): void
    {
        $move = $pass->move;
        $entry = $move->source;
        $id = $entry->agentId();
        $end = $pass->end;
        if ($end instanceof MoveEnd && $end->outcome === MoveOutcome::Interrupted
            && in_array($end->reason, [DeliveryRefusalReason::DrainMismatch->value, NodeDrainMove::DESTINATION_CHANGED], true)) {
            $this->rereadBeforeStop($pass);
            return;
        }
        $pass->selecting = null;
        $order = $entry->placementId;
        $host = $pass->nodeId;
        $state = NodeDrainEntry::REMAINING;
        $reason = NodeDrainEntry::INTERRUPTED;
        $record = $this->placement->registry()->get($id);
        if ($record?->state === PlacementState::Refused
            || ($end instanceof MoveEnd && $end->outcome === MoveOutcome::Waiting && !$move->waiting)) {
            $pass->end = null;
            $pass->recovering = $entry;
            $this->recover($pass, $entry, $budget, $bound);
            return;
        }
        if ($record?->state === PlacementState::Stopped) {
            $host = null;
            $pass->todo[$id] = true;
        } elseif ($end instanceof MoveVerdict) {
            if ($end->obstacle === MoveObstacle::StateUnknown) {
                $pass->held[$id] = true;
            }
            $reason = $end->obstacle === MoveObstacle::NoDestination && $move->excluded !== []
                ? NodeDrainEntry::RETURNED : $end->obstacle->value;
        } elseif ($end->outcome === MoveOutcome::CalledOff) {
            $reason = NodeDrainEntry::BUSY;
        } elseif ($end->outcome === MoveOutcome::Moved || $end->outcome === MoveOutcome::Returned) {
            $order = $move->confirmed;
            $host = $end->nodeId;
            if ($order === null || $host === null || !$order->equals($this->placement->confirmedWorkerOrder($id, $host))
                || !$entry->placementId->precedes($order) || ($end->outcome === MoveOutcome::Moved) === ($host === $pass->nodeId)) {
                $this->openPass($pass->nodeId, $pass->term, $pass->start, $pass->revision);
                return;
            }
            if ($end->outcome === MoveOutcome::Moved) {
                $state = NodeDrainEntry::MOVED;
                $reason = null;
            } else {
                $reason = NodeDrainEntry::RETURNED;
                $targets = $move->declinedTargets();
                if ($targets !== []) {
                    $pass->nextPass[$id] = true;
                    $pass->excluded[$id] = $targets;
                }
            }
        } elseif ($end->outcome === MoveOutcome::Waiting) {
            $reason = NodeDrainEntry::WAITING;
            $host = null;
            $pass->waiting[$id] = true;
            $pass->todo[$id] = true;
        } else {
            $host = null;
            $pass->todo[$id] = true;
        }
        $this->write($pass, new NodeDrainEntry($entry->agentType, $entry->agentIndex, $order, $state, $host, $reason,
            $reason === NodeDrainEntry::BUSY ? $end->busyUntilMs : null));
    }

    private function preflight(?int $term, ?ClusterNode $node): ?string
    {
        return match (true) {
            $term === null => NodeDrainReport::NOT_LEADER,
            !$this->hasQuorum() => NodeDrainReport::NO_QUORUM,
            $node === null => NodeDrainReport::UNKNOWN_NODE,
            !$node->placementConfirmed() || $node->start === null || $node->start !== $this->mesh->drainStart($node->nodeId),
            $node->placementMode === NodePlacementMode::Blocked && $node->placementRevision <= 0 => NodeDrainReport::MODE_UNCONFIRMED,
            default => null,
        };
    }

    /**
     * The last browser entrance is not drained away. The rule holds while the target names its entrance starting
     * or open: a worker node has none, and a drain has already closed one named leaving or closed. Another master
     * replaces the target when it is online, itself says that it takes browsers and, unless it is this leader
     * itself, has a working link with this leader on the start the registry holds. While the link is cut the
     * registry keeps its last word, and a later one about a block or a closed entrance cannot arrive, so its mode
     * does not matter here. A master whose drain this leader is admitting or running is no replacement, so two
     * drains at once cannot take the last entrance. Neither is a blocked one queued for a check, nor any blocked
     * one until the walk that follows an election has ended: an earlier leader may have begun its drain, with the
     * word about its closed entrance still on its way.
     *
     * @param ClusterNode $target Node asked to drain, as the registry holds it now
     * @return ?string The refusal reason when the target holds the last entrance
     */
    private function entranceRefusal(ClusterNode $target): ?string
    {
        if ($target->browserEntrance !== BrowserEntranceState::Starting && $target->browserEntrance !== BrowserEntranceState::Open) {
            return null;
        }
        try {
            foreach (Hilos::$cluster->registry()->visitNodes() as $node) {
                $id = $node->nodeId;
                if ($id !== $target->nodeId && self::takesBrowsers($node) && !isset($this->waiting[$id]) && !isset($this->passes[$id])
                    && $this->mesh->drainStart($id) === $node->start
                    && !($node->placementMode === NodePlacementMode::Blocked && ($this->scan !== null || isset($this->sources[$id])))) {
                    return null;
                }
            }
        } catch (ClusterException|EnvException) {
            // A registry that cannot be read names no replacement.
        }
        return NodeDrainReport::NO_BROWSER_ENTRANCE;
    }

    /**
     * @param ClusterNode $node Any known node
     * @return bool Whether it is a master on the line that itself says it takes browsers
     */
    private static function takesBrowsers(ClusterNode $node): bool
    {
        return $node->role === NodeRole::Master && $node->online && $node->browserEntrance === BrowserEntranceState::Open;
    }

    /**
     * Writes one error line when no online master names its browser entrance open and some node names one leaving
     * or closed. The line names those nodes and not the cause: a drain may keep the port closed, or a lifted one
     * may have found it busy. The leader changes no entrance by itself. The next line follows only after an
     * entrance was open again or none was left closed.
     * A node that does not lead writes none, and a leader elected into the loss writes its line at the next
     * change of an entrance.
     */
    private function noteLostEntrances(): void
    {
        $closed = [];
        try {
            foreach (Hilos::$cluster->registry()->visitNodes() as $node) {
                if (self::takesBrowsers($node)) {
                    $this->entrancesLost = false;
                    return;
                }
                if ($node->browserEntrance === BrowserEntranceState::Leaving || $node->browserEntrance === BrowserEntranceState::Closed) {
                    $closed[] = "'{$node->nodeId}'";
                }
            }
        } catch (ClusterException|EnvException) {
            return;
        }
        if ($closed === []) {
            $this->entrancesLost = false;
        } elseif (!$this->entrancesLost && $this->leadingTerm() !== null) {
            $this->entrancesLost = true;
            Logger::error('No master takes browsers: the browser entrance is closed on ' . implode(', ', $closed)
                . ' and open on no other node');
        }
    }

    /**
     * @param ClusterNode $target Source observed before the block
     * @param int $term Original leadership term
     * @param NodePlacementModeOutcome $mode Order result and latest mode statement
     * @param int $generation Generation that requested the block
     * @param ?string $denied Refusal captured at the admission check
     * @param Closure(NodeDrainReport): void $done Shared admission result
     * @throws InvalidArgumentException When a refusal has no recognized reason
     * @throws PeerTransportException When the record coordinates are invalid
     * @throws RandomException When request admission cannot obtain entropy
     */
    private function afterBlock(
        ClusterNode $target, int $term, NodePlacementModeOutcome $mode, int $generation, ?string $denied, Closure $done,
    ): void
    {
        $nodeId = $target->nodeId;
        if ($mode->result === NodePlacementModeResult::Refused) {
            $done($this->refused($nodeId, $mode->refusal->value));
            return;
        }
        if ($mode->orderNotHandled) {
            $done($this->refused($nodeId, $denied
                ?? $this->admissionRefusal($nodeId, $term, $target->start, $target->placementRevision, $target->placementMode)));
            return;
        }
        $start = $target->start;
        $blocked = $target->placementMode === NodePlacementMode::Blocked;
        $revision = $blocked ? $target->placementRevision : $target->placementRevision + 1;
        if ($generation !== $this->generation || !$mode->confirmed || $mode->mode !== NodePlacementMode::Blocked || $mode->revision !== $revision
            || !$this->current($nodeId, $term, $start, $revision)) {
            $done($this->unknown($nodeId));
            return;
        }
        if ($mode->result !== NodePlacementModeResult::Applied) {
            $this->read($nodeId, $term, $start, $revision, $done);
            return;
        }
        if (!$blocked) {
            $this->begin($nodeId, $term, $start, $revision, $done);
            return;
        }

        // A cordon can predate this request. Read before deciding whether a begin is still owed.
        $this->read($nodeId, $term, $start, $revision,
            function (NodeDrainReport $report) use ($nodeId, $term, $start, $revision, $done): void {
                if ($report->status === NodeDrainReport::NONE) {
                    $this->begin($nodeId, $term, $start, $revision, $done);
                } else {
                    $this->start($report, $term);
                    $done($report);
                }
            },
        );
    }

    /**
     * @param string $nodeId Source node
     * @param int $term Original leadership term
     * @param string $start Direct source start
     * @param int $revision Confirmed block revision
     * @param Closure(NodeDrainReport): void $reply Admission outcome
     * @throws InvalidArgumentException When a refusal has no recognized reason
     * @throws PeerTransportException When the begin coordinates are invalid
     * @throws RandomException When request admission cannot obtain entropy
     */
    private function begin(string $nodeId, int $term, string $start, int $revision, Closure $reply): void
    {
        $target = $this->node($nodeId);
        $refusal = $target === null ? null : $this->entranceRefusal($target);
        if ($refusal !== null) {
            // The entrance was lost after the block. The block stays, and the refusal reports it as confirmed.
            $reply($this->refused($nodeId, $refusal));
            return;
        }
        $admitted = function (NodeDrainReport $report) use ($reply, $term): void {
            $this->start($report, $term);
            if ($report->status === NodeDrainReport::UNKNOWN) {
                $this->sourceChanged($report->nodeId);
            }
            $reply($report);
        };
        $request = new PeerNodeDrainDTO($term, $start, $revision, PeerNodeDrainDTO::BEGIN);
        $generation = $this->generation;
        $current = fn (): bool => $generation === $this->generation && $this->current($nodeId, $term, $start, $revision);
        $denied = null;
        $this->mesh->requestDrain($nodeId, $request,
            function (PeerRequestOutcome $outcome) use ($nodeId, $term, $start, $revision, $request, $reply, $current, $admitted, &$denied): void {
                if (in_array($outcome->outcome, [DeliveryOutcome::NotDelivered, DeliveryOutcome::Expired], true)) {
                    $reply($this->refused($nodeId, $denied ?? $this->admissionRefusal($nodeId, $term, $start, $revision)));
                    return;
                }
                if ($outcome->outcome === DeliveryOutcome::Refused && $outcome->reason !== DeliveryRefusalReason::HandlerFailed) {
                    $reply($this->refused($nodeId, NodeDrainReport::NODE_REFUSED));
                    return;
                }
                if (!$current()) {
                    $reply($this->unknown($nodeId));
                    return;
                }
                $answer = $outcome->reply;
                if ($outcome->outcome === DeliveryOutcome::Done && $answer instanceof PeerNodeDrainStatusDTO
                    && $answer->matchesRequest($request) && $answer->version === 1 && $answer->status === NodeDrainReport::IN_PROGRESS) {
                    $admitted($this->report($nodeId, $start, new NodePlacementModeState(NodePlacementMode::Blocked, $revision),
                        $answer->version, $answer->status, new NodeDrainSnapshot()));
                    return;
                }
                // A missing answer never authorizes a second begin. Ask this exact source for its record.
                $this->read($nodeId, $term, $start, $revision, $admitted);
            },
            function () use ($nodeId, $term, $start, $revision, $current, &$denied): bool {
                $target = $this->node($nodeId);
                if ($target !== null && $current()) {
                    $denied = $this->entranceRefusal($target);
                    return $denied === null;
                }
                $denied = $this->admissionRefusal($nodeId, $term, $start, $revision);
                return false;
            },
        );
    }

    /**
     * @param ClusterNode $node Node whose block is to be lifted
     * @param int $term Term of the command
     * @return ?PeerNodeDrainDTO Read of the first page of its record, null when the node confirms no block that can hold
     *                           one or no live route leads to its process
     */
    private function openingRead(ClusterNode $node, int $term): ?PeerNodeDrainDTO
    {
        if (!$node->placementConfirmed() || $node->start === null || $this->mesh->drainStart($node->nodeId) !== $node->start) {
            return null;
        }
        try {
            return new PeerNodeDrainDTO($term, $node->start, $node->placementRevision, PeerNodeDrainDTO::READ);
        } catch (PeerTransportException) {
            // A block at revision 0 is the key of no record.
            return null;
        }
    }

    /**
     * Orders the node open unless that would end a drain without consent.
     *
     * @param ClusterNode $node Node as it was when the command was accepted
     * @param int $term Term of the command
     * @param int $generation Generation of the command
     * @param bool $cancelDrain Consent to end a drain that is unfinished or whose record was not read
     * @param ?string $drain Status of the record, null when it was not read
     * @param Closure(NodePlacementModeOutcome, ?string): void $done Ends the command, only the first call counts
     * @throws ClusterDisabledException When cluster mode is disabled
     * @throws ClusterConfigurationException When the node config is missing or invalid
     * @throws EnvException When a cluster env value cannot be read
     * @throws RandomException When the transport cannot obtain entropy
     */
    private function orderOpening(
        ClusterNode $node, int $term, int $generation, bool $cancelDrain, ?string $drain, Closure $done,
    ): void {
        $nodeId = $node->nodeId;
        $refusal = $this->openingRefusal($node, $term, $generation);
        if ($refusal !== null) {
            // The status was read for facts that no longer hold.
            $done($this->openingRefused($nodeId, $refusal), null);
            return;
        }
        if (!$cancelDrain && $drain !== NodeDrainReport::NONE && $drain !== NodeDrainReport::COMPLETE) {
            $refusal = $drain === null ? NodePlacementModeRefusal::DrainUnconfirmed : NodePlacementModeRefusal::DrainActive;
            $done($this->openingRefused($nodeId, $refusal), $drain);
            return;
        }

        $denied = null;
        try {
            $this->modes->change(
                $nodeId,
                NodePlacementMode::Open,
                function (NodePlacementModeOutcome $placement) use ($node, $term, $generation, $drain, $done, &$denied): void {
                    if ($placement->orderNotHandled) {
                        $refusal = $denied ?? $this->openingRefusal($node, $term, $generation);
                        $placement = $refusal === null ? $placement : $this->openingRefused($node->nodeId, $refusal);
                    } elseif ($placement->result === NodePlacementModeResult::Applied
                        && ($generation !== $this->generation || !$this->holdsAuthority($term))) {
                        // A later leader may have changed the node since, and this one no longer hears of it first.
                        $placement = $this->modeOutcome($node->nodeId, NodePlacementModeResult::Unknown);
                    }
                    $done($placement, $drain);
                },
                function () use ($node, $term, $generation, &$denied): bool {
                    $denied = $this->openingRefusal($node, $term, $generation);
                    return $denied === null;
                },
            );
        } catch (Throwable $failure) {
            $done($this->modeOutcome($nodeId, NodePlacementModeResult::Unknown), $drain);
            throw $failure;
        }
    }

    /**
     * Compares the leader and the node with what they were when the lifting of the block was accepted. The mode may be
     * unconfirmed: consent covers that. A cut link is no change either, the transport tells how the order ended.
     *
     * @param ClusterNode $seen Node as it was then
     * @param int $term Term of the command
     * @param int $generation Generation of the command
     * @return ?NodePlacementModeRefusal Why an order may not leave any more, null while it may
     */
    private function openingRefusal(ClusterNode $seen, int $term, int $generation): ?NodePlacementModeRefusal
    {
        $node = $this->node($seen->nodeId);
        return match (true) {
            $this->leadingTerm() === $term && !$this->hasQuorum() => NodePlacementModeRefusal::NoQuorum,
            $generation !== $this->generation || !$this->holdsAuthority($term) => NodePlacementModeRefusal::NotLeader,
            $node?->start !== $seen->start, $node?->placementRevision !== $seen->placementRevision,
            !in_array($this->mesh->drainStart($seen->nodeId), [null, $seen->start], true) => NodePlacementModeRefusal::ModeUnconfirmed,
            default => null,
        };
    }

    private function openingRefused(string $nodeId, NodePlacementModeRefusal $refusal): NodePlacementModeOutcome
    {
        Logger::warning("Placement mode: the change of node '{$nodeId}' to open is refused: {$refusal->value}");
        return $this->modeOutcome($nodeId, NodePlacementModeResult::Refused, $refusal);
    }

    private function modeOutcome(
        string $nodeId, NodePlacementModeResult $result, ?NodePlacementModeRefusal $refusal = null,
    ): NodePlacementModeOutcome {
        $node = $this->node($nodeId);
        return new NodePlacementModeOutcome(
            $result, $refusal, $node?->placementMode, $node?->placementRevision, $node?->placementConfirmed() === true,
        );
    }

    private static function uncordoned(
        ClusterRegistry $registry, string $nodeId, NodePlacementModeOutcome $placement, ?string $drain,
    ): NodeUncordonOutcome {
        $applied = $placement->result === NodePlacementModeResult::Applied;
        return new NodeUncordonOutcome(
            $placement,
            $drain,
            $applied ? NodeWorkReadiness::of($registry, $nodeId) : null,
            $applied ? $registry->node($nodeId)?->browserEntrance : null,
        );
    }

    /**
     * One restart from the beginning discards all prior pages on conflict or uncertain delivery.
     *
     * @param string $nodeId Source node
     * @param int $term Original leadership term
     * @param string $start Direct source start
     * @param int $revision Confirmed block revision
     * @param Closure(NodeDrainReport): void $reply Completed read
     * @param ?NodeDrainSnapshot $snapshot Accumulator private to this read
     * @param ?PeerNodeDrainStatusDTO $previous Page naming the next position and version
     * @param bool $retry Whether this read can still restart
     * @throws PeerTransportException When the page coordinates are invalid
     * @throws RandomException When request admission cannot obtain entropy
     */
    private function read(
        string $nodeId, int $term, string $start, int $revision, Closure $reply,
        ?NodeDrainSnapshot $snapshot = null, ?PeerNodeDrainStatusDTO $previous = null, bool $retry = true,
    ): void {
        $generation = $this->generation;
        $current = fn (): bool => $generation === $this->generation && $this->current($nodeId, $term, $start, $revision);
        if (!$current()) {
            $reply($this->unknown($nodeId));
            return;
        }
        $request = new PeerNodeDrainDTO($term, $start, $revision, PeerNodeDrainDTO::READ, $previous?->version ?? 0, $previous?->nextCursor ?? 0);
        $this->mesh->requestDrain($nodeId, $request,
            function (PeerRequestOutcome $outcome) use (
                $nodeId, $term, $start, $revision, $reply, $current, $request, $snapshot, $previous, $retry,
            ): void {
                $page = $outcome->reply;
                if (!$current()) {
                    $reply($this->unknown($nodeId));
                    return;
                }
                if ($outcome->outcome !== DeliveryOutcome::Done || !$page instanceof PeerNodeDrainStatusDTO || !$page->matchesRequest($request)
                    || ($previous !== null && $previous->status !== $page->status)) {
                    if ($retry) {
                        $this->read($nodeId, $term, $start, $revision, $reply, retry: false);
                    } else {
                        $reply($this->unknown($nodeId));
                    }
                    return;
                }

                $snapshot ??= new NodeDrainSnapshot();
                $snapshot->append($page->entries);
                if ($page->nextCursor !== null) {
                    $this->read($nodeId, $term, $start, $revision, $reply, $snapshot, $page, $retry);
                    return;
                }
                $reply($this->report($nodeId, $start, new NodePlacementModeState(NodePlacementMode::Blocked, $revision),
                    $page->version, $page->status, $snapshot));
            },
            $current,
        );
    }

    private function report(
        string $nodeId, string $start, NodePlacementModeState $mode, int $version, string $status, NodeDrainSnapshot $snapshot,
    ): NodeDrainReport {
        $entrance = $this->node($nodeId)?->browserEntrance;
        return $snapshot->report($nodeId, $start, $mode, $version, $status,
            $this->local->nodeDuties, $nodeId === $this->localNodeId ? $this->local->leaderDuties : [],
            $entrance, $entrance === null ? null : $this->browsers($nodeId));
    }

    /**
     * @param string $nodeId Master with a browser entrance
     * @return int Browser connections it holds as the mesh was told, 0 for a node the connection index does not list
     */
    private function browsers(string $nodeId): int
    {
        $connections = Hilos::$cluster?->clientConnections();
        if ($connections === null) {
            return 0;
        }
        // The index lists the other nodes. This node's own connections are the ones it announced to them.
        return $nodeId === $this->localNodeId ? $connections->announcedLocalCount() : ($connections->countsByNode()[$nodeId] ?? 0);
    }

    private function current(
        string $nodeId, int $term, string $start, int $revision, NodePlacementMode $mode = NodePlacementMode::Blocked,
    ): bool {
        $node = $this->node($nodeId);
        return $this->holdsAuthority($term) && $node?->start === $start
            && $node->placementConfirmed() && $node->placementMode === $mode && $node->placementRevision === $revision
            && $this->mesh->drainStart($nodeId) === $start;
    }

    private function holdsAuthority(int $term): bool
    {
        return ($this->placement === null || $this->authority === $term) && $this->epoch === $this->coordinator?->epochRevision()
            && $this->leadingTerm() === $term && $this->hasQuorum();
    }

    /**
     * Explains a proven lack of admission using the facts at the veto, or at settlement if there was no local veto.
     *
     * @param string $nodeId Source node
     * @param int $term Term that asked for admission
     * @param string $start Expected source start
     * @param int $revision Expected mode revision
     * @param NodePlacementMode $mode Expected mode at admission
     * @return string Refusal from the drain vocabulary
     */
    private function admissionRefusal(
        string $nodeId, int $term, string $start, int $revision, NodePlacementMode $mode = NodePlacementMode::Blocked,
    ): string {
        if ($this->leadingTerm() !== $term) {
            return NodeDrainReport::NOT_LEADER;
        }
        $node = $this->node($nodeId);
        return $this->preflight($term, $node) ?? match (true) {
            $node->start !== $start, $node->placementRevision !== $revision, $node->placementMode !== $mode => NodeDrainReport::MODE_UNCONFIRMED,
            default => NodeDrainReport::NODE_REFUSED,
        };
    }

    private function leadingTerm(): ?int
    {
        try {
            $leader = Hilos::$cluster?->leadership();
            return $leader instanceof LeadershipTerm && $leader->amLeader() && $leader->leaderId() === $this->localNodeId
                ? $leader->term() : null;
        } catch (EnvException) {
            return null;
        }
    }

    private function hasQuorum(): bool
    {
        try {
            return Hilos::$cluster?->leadership()->hasQuorum() === true;
        } catch (EnvException) {
            return false;
        }
    }

    private function node(string $nodeId): ?ClusterNode
    {
        try {
            return Hilos::$cluster?->registry()->node($nodeId);
        } catch (ClusterException|EnvException) {
            return null;
        }
    }

    private function unknown(string $nodeId): NodeDrainReport
    {
        $node = $this->node($nodeId);
        return NodeDrainReport::unknown($nodeId, $node?->start, $node?->placementConfirmed() ? $node->placementStatement() : null);
    }

    /**
     * @param string $nodeId Source node
     * @param string $reason Admission refusal
     * @return NodeDrainReport Refusal with confirmed source facts
     * @throws InvalidArgumentException When the reason is outside the admission vocabulary
     */
    private function refused(string $nodeId, string $reason): NodeDrainReport
    {
        $node = $this->node($nodeId);
        return NodeDrainReport::refused($nodeId, $reason, $node?->start, $node?->placementConfirmed() ? $node->placementStatement() : null);
    }
}
