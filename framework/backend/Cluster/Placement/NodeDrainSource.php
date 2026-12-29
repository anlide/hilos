<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Generator;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Constants\TimeConstants;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Logger;
use InvalidArgumentException;

/** Applies an authorized local or remote request to this process's record. */
final class NodeDrainSource
{
    public const int PAGE_ENTRIES = 64;
    public const int PAGE_BYTES = 65_536;

    private const int PAGE_BUDGET_NS = 2 * TimeConstants::NS_PER_MILLISECOND;

    private int $byteLimit;

    /** @var Closure(): int Monotonic time in nanoseconds */
    private Closure $nowNs;

    private ?PeerNodeDrainDTO $begin = null;
    private ?Generator $collection = null;
    private ?NodeDrainEntry $stopped = null;
    private ?NodeDrainEntry $plannedStop = null;

    /** @var array<int, Closure(): void> Reads waiting for the initial local walk */
    private array $reads = [];

    /** @var array<string, true> Local work still missing a settled, matching entry */
    private array $unsettled = [];

    /**
     * @param string $nodeId Local node
     * @param NodeDrainState $state Process record
     * @param int $windowBytes Maximum frame budget allowed by the transport
     * @param ?Closure(): int $nowNs Monotonic clock for the page budget
     * @param ?ClusterPlacement $placement Local executor and published facts, absent for standalone record operations
     */
    public function __construct(
        private readonly string $nodeId, private readonly NodeDrainState $state, int $windowBytes, ?Closure $nowNs = null,
        private readonly ?ClusterPlacement $placement = null,
    ) {
        $this->byteLimit = min(self::PAGE_BYTES, $windowBytes);
        $this->nowNs = $nowNs ?? static fn (): int => hrtime(true);
    }

    /** @return bool Whether a first page still owes local admissions */
    public function collecting(): bool
    {
        return $this->collection !== null;
    }

    /**
     * @param Closure(): void $read Rechecks the original authority and key on release
     * @return Closure(): void Withdrawal of this wait when its session ends
     */
    public function afterCollection(Closure $read): Closure
    {
        $key = spl_object_id($read);
        $this->reads[$key] = $read;
        return function () use ($key): void {
            unset($this->reads[$key]);
        };
    }

    /**
     * @param int $budget Local records or deferred replies to visit in this turn
     * @return int Steps still available to the leader in this turn
     */
    public function advance(int $budget): int
    {
        if ($this->collection !== null && !$this->active()) {
            $this->collection = null;
        }
        while ($budget > 0 && $this->collection?->valid()) {
            $record = $this->collection->current();
            if ($record !== null) {
                $this->observe($record);
            }
            $this->collection->next();
            --$budget;
        }
        if (!$this->collection?->valid()) {
            $this->collection = null;
            if ($budget > 0 && ($key = array_key_first($this->reads)) !== null) {
                $read = $this->reads[$key];
                unset($this->reads[$key]);
                --$budget;
                $read();
            }
        }
        if ($this->collection !== null || $this->reads !== []) {
            $this->placement->wakeDrain();
        }
        return $budget;
    }

    /**
     * Include an earlier admission even when only the executor knows it. The leader owns
     * transitions of an existing address, including its exact order during a return.
     *
     * @param PlacementRecord $record Local admission or retained hosting fact
     */
    public function observe(PlacementRecord $record): void
    {
        if (!$this->active() || !$this->state->includes($record->agentType)) {
            return;
        }
        $entry = $this->state->entry($record->agentType, $record->agentIndex);
        if ($entry === null) {
            try {
                $entry = new NodeDrainEntry($record->agentType, $record->agentIndex, $record->placementId, NodeDrainEntry::PENDING, $this->nodeId);
                $start = $this->begin->start;
                $revision = $this->begin->revision;
                $this->state->put($this->nodeId, $start, $revision, $this->state->version, $entry,
                    $this->entryBytes($entry) <= $this->pageSpace($start, $revision));
            } catch (ClusterException|InvalidArgumentException $failure) {
                $this->unsettled[$record->agentId()] = true;
                Logger::warning("Could not record a local drain address: {$failure->getMessage()}");
                return;
            }
        }
        $this->check($entry);
    }

    /** @param string $agentId Address whose executor slot was released, possibly before the stop barrier */
    public function released(string $agentId): void
    {
        unset($this->unsettled[$agentId]);
    }

    /**
     * Capture the source entry before an exact stop. The executor releases this continuation
     * behind the worker's final writes and the peers' answers, even if the leader changed.
     *
     * @param PlacementRecord $worker Exact local executor slot
     * @param ?Closure(): void $next Placement's normal stop continuation
     * @param bool $planned Whether the stop can also prove the source half of a move
     * @return ?Closure(): void Continuation retaining the proof for this moving entry
     */
    public function afterStop(PlacementRecord $worker, ?Closure $next, bool $planned): ?Closure
    {
        $entry = $this->state->entry($worker->agentType, $worker->agentIndex);
        if ($entry?->state !== NodeDrainEntry::MOVING || !$entry->placementId->equals($worker->placementId)) {
            return $next;
        }
        return function () use ($entry, $next, $planned): void {
            if ($this->state->entry($entry->agentType, $entry->agentIndex) === $entry) {
                $this->stopped = $entry;
                if ($planned) {
                    $this->plannedStop = $entry;
                }
            }
            $next?->__invoke();
        };
    }

    /**
     * @param PeerNodeDrainStatusDTO $reply Status awaiting transport admission
     * @return bool Whether the owner still confirms that block and version
     */
    public function stillCurrent(PeerNodeDrainStatusDTO $reply): bool
    {
        return $this->state->matchesBlock($this->nodeId, $reply->start, $reply->revision) && $this->state->version === $reply->version;
    }

    /**
     * @param PeerStopAgentDTO $stop New Stop claiming admission under a confirmed moving record
     * @return bool Whether that record and the exact local worker still agree
     */
    public function admitsStop(PeerStopAgentDTO $stop): bool
    {
        $drain = $stop->drain;
        if ($drain === null || !$this->active() || !$this->state->matchesBlock($this->nodeId, $drain->start, $drain->revision)
            || $this->state->version !== $drain->version) {
            return false;
        }
        $entry = $this->state->entry($stop->agentType, $stop->agentIndex);
        return $entry?->state === NodeDrainEntry::MOVING && $stop->placementId->equals($entry->placementId)
            && $this->placement->confirmsDrainOrder($entry);
    }

    /**
     * The caller checks the live session and authority immediately before entry.
     * A begin acknowledges intent and the current version. Only a read carries entries.
     *
     * The begin that gives birth to a record closes the browser entrance of this node, and a repeated begin
     * leaves it alone. The entrance stays closed for as long as the record lives ({@see NodeDrainState}). A pass
     * is not finished while browsers are still connected to the closed entrance.
     *
     * @param PeerNodeDrainDTO $request Operation for this source
     * @return PeerRequestOutcome Status or refusal, including stale reads and incomplete passes
     */
    public function apply(PeerNodeDrainDTO $request): PeerRequestOutcome
    {
        $start = $request->start;
        $revision = $request->revision;
        $version = $request->version;
        if (!$this->state->matchesBlock($this->nodeId, $start, $revision)) {
            return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
        }

        try {
            switch ($request->action) {
                case PeerNodeDrainDTO::BEGIN:
                    if ($this->state->version === NodeDrainState::ABSENT_VERSION) {
                        $this->state->begin($this->nodeId, $start, $revision, $version, false);
                        if ($this->placement !== null) {
                            $this->begin = $request;
                            $this->unsettled = [];
                            $records = $this->placement->localDrainRecords();
                            $this->collection = $records->valid() ? $records : null;
                            if ($this->collection !== null) {
                                $this->placement->wakeDrain();
                            }
                        }
                        if ($this->state->version !== NodeDrainState::ABSENT_VERSION) {
                            Hilos::$cluster?->browserEntrance()?->withdraw();
                        }
                    }
                    break;
                case PeerNodeDrainDTO::PUT:
                    if ($this->placement !== null && !$this->confirmsUpdate($request->entry)) {
                        return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
                    }
                    $fits = $this->entryBytes($request->entry) <= $this->pageSpace($start, $revision);
                    $this->state->put($this->nodeId, $start, $revision, $version, $request->entry, $fits);
                    if ($this->placement !== null) {
                        $this->check($request->entry);
                    }
                    if (!$fits) {
                        return new PeerRequestOutcome(DeliveryOutcome::Unknown);
                    }
                    break;
                case PeerNodeDrainDTO::FINISH:
                    if (Hilos::$cluster?->localBrowserEntrance() === BrowserEntranceState::Leaving) {
                        return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
                    }
                    if ($this->placement !== null) {
                        $this->state->confirmPass($start, $revision, $version, $this->active() && !$this->collecting(),
                            $this->unsettled !== [] || $this->placement->localDrainInFlight());
                    }
                    $this->state->finishConfirmed($start, $revision, $version);
                    break;
                case PeerNodeDrainDTO::READ:
                    return $this->page($request);
            }
            $reply = new PeerNodeDrainStatusDTO($start, $revision, $this->state->version, $this->state->status);
            return new PeerRequestOutcome(DeliveryOutcome::Done, reply: $reply);
        } catch (ClusterException|InvalidArgumentException) {
            return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
        }
    }

    private function confirmsUpdate(NodeDrainEntry $entry): bool
    {
        $previous = $this->state->entry($entry->agentType, $entry->agentIndex);
        if ($entry->state === NodeDrainEntry::MOVING) {
            return $this->placement->confirmsDrainOrder($entry);
        }
        if ($previous?->state !== NodeDrainEntry::MOVING) {
            return true;
        }
        if ($entry->reason === NodeDrainEntry::RETURNED && $previous->placementId->equals($entry->placementId)) {
            // The additional pass found no untried target. The returned worker never stopped again.
            return $this->placement->confirmsDrainOrder($entry);
        }
        if ($entry->reason === NodeDrainEntry::REFUSED) {
            return $previous === $this->stopped && $previous->placementId->equals($entry->placementId)
                && !$this->placement->hasHostedSnapshotWork($entry->agentId());
        }
        if ($entry->state === NodeDrainEntry::MOVED || $entry->reason === NodeDrainEntry::RETURNED || $entry->reason === NodeDrainEntry::WAITING) {
            if ($previous !== $this->plannedStop) {
                return false;
            }
            return $entry->reason === NodeDrainEntry::RETURNED
                ? $this->placement->confirmsDrainOrder($entry)
                : !$this->placement->hasHostedSnapshotWork($entry->agentId());
        }
        return true;
    }

    private function active(): bool
    {
        return $this->begin !== null && $this->state->matchesBlock($this->nodeId, $this->begin->start, $this->begin->revision)
            && $this->state->status === NodeDrainReport::IN_PROGRESS;
    }

    private function check(NodeDrainEntry $entry): void
    {
        $id = $entry->agentId();
        if ($this->placement->accountsForLocalDrain($entry)) {
            unset($this->unsettled[$id]);
        } else {
            $this->unsettled[$id] = true;
        }
    }

    /**
     * @param PeerNodeDrainDTO $request Initial read or continuation
     * @return PeerRequestOutcome Bounded page or a refusal without a cursor advance
     * @throws ClusterException When the record changed between reads
     * @throws InvalidArgumentException When a page position is invalid
     */
    private function page(PeerNodeDrainDTO $request): PeerRequestOutcome
    {
        $version = $this->state->version;
        $status = $this->state->status;
        $cursor = $request->cursor;
        $start = $request->start;
        $revision = $request->revision;
        $deadline = ($this->nowNs)() + self::PAGE_BUDGET_NS;
        $space = $this->pageSpace($start, $revision);
        if ($space < 0) {
            return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::TooLarge);
        }
        $entries = [];
        $next = null;
        if ($version !== NodeDrainState::ABSENT_VERSION || $cursor !== 0) {
            $portion = $this->state->entries($this->nodeId, $start, $revision,
                $cursor === 0 ? $version : $request->version, $cursor, self::PAGE_ENTRIES + 1);
            if ($cursor > 0 && $portion === []) {
                throw new ClusterException('Drain page starts past the last entry');
            }

            $bytes = 0;
            foreach ($portion as $index => $entry) {
                if ($index === self::PAGE_ENTRIES || ($index > 0 && ($this->nowNs)() >= $deadline)) {
                    break;
                }
                $after = $index + 1 === count($portion) ? null : $cursor + $index + 1;
                $bytes += $this->entryBytes($entry) + ($index === 0 ? 0 : 1);
                if ($bytes > $space) {
                    if ($entries === []) {
                        return new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::TooLarge);
                    }
                    break;
                }
                $entries[] = $entry;
                $next = $after;
            }
        }

        $reply = new PeerNodeDrainStatusDTO($start, $revision, $version, $status, $entries, $next);
        return new PeerRequestOutcome(DeliveryOutcome::Done, reply: $reply);
    }

    /**
     * Reserve the longest status, version, cursor, request number and session prefix.
     * The delimiter replaces the opening brace consumed by the prefix. This stable allowance
     * keeps an accepted entry readable when a later version takes more digits.
     *
     * @param string $start Source start
     * @param int $revision Block revision
     * @return int Bytes available inside the entry list, including its commas
     * @throws PeerTransportException When the status cannot be nested
     */
    private function pageSpace(string $start, int $revision): int
    {
        $empty = new PeerNodeDrainStatusDTO($start, $revision, PHP_INT_MAX, NodeDrainReport::IN_PROGRESS);
        $frame = new PeerRequestOutcomeDTO(PHP_INT_MAX, DeliveryOutcome::Done, reply: $empty);
        $cursorGrowth = strlen((string)PHP_INT_MAX) - strlen(json_encode(null));
        return $this->byteLimit - strlen($frame->toJson()) - strlen(PeerSessionWire::prefix(PHP_INT_MAX, PHP_INT_MAX)) - $cursorGrowth;
    }

    private function entryBytes(NodeDrainEntry $entry): int
    {
        if (strlen($entry->agentType) + strlen((string)$entry->agentIndex) + strlen((string)$entry->nodeId)
            + strlen((string)$entry->placementId?->leaderNodeId) > $this->byteLimit) {
            return $this->byteLimit + 1;
        }
        return strlen(json_encode($entry->toArray(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
