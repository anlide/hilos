<?php

declare(strict_types=1);

namespace Hilos\Runtime;

use Closure;
use Generator;
use Hilos\Core\Daemon\RtMetadataMap;
use Hilos\Core\Daemon\RtReplicaLossEpoch;
use Hilos\Core\Daemon\RtRowFreshness;
use Hilos\Core\Daemon\RtStalenessBacking;
use Hilos\Core\Daemon\RtStalenessCheckpoint;
use Hilos\Core\Daemon\RtStalenessCheckpoints;
use Hilos\Core\Daemon\RtStalenessRead;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\View\Collection\HilosSessionRotations;
use Hilos\TruthSource\RtReplicaOriginMap;
use WeakReference;

/**
 * Which RT rows this process holds a frozen copy of, and since when.
 *
 * A replica whose owner became unreachable is still served — refusing everything on a broken
 * link would replace a stale answer with an empty one, which is no more true (HIL-711). What
 * changes is that the row now carries an answer to "is its source still reachable": frozen since
 * moment T, or fresh. What a reader does with that answer is the reader's own decision, and only
 * one of them in the framework refuses outright ({@see HilosSessionRotations::claimable()}).
 *
 * The mark lives BESIDE the rows rather than in them. A row is the owner's copy, byte for byte
 * as it was handed over, and a housekeeping field added to it would travel into the projection
 * the browser sees and into every snapshot diff — this node would then be replicating its own
 * bookkeeping as though the owner had written it.
 *
 * Marking is uniform across every RT collection and enumerates none of them: a per-collection
 * list of exceptions is the shape HIL-589 named as the cue to move to tombstones, and there is
 * nothing here that needs one.
 *
 * What is marked is a row whose SOURCE has gone quiet, which is a wider set than the replicas
 * this store began with (HIL-876). The row of a departed node in the node-local cluster router
 * is marked too, and this node wrote that row itself: its source is the node it describes, not
 * the master that recorded the observation. So the question a mark answers is about the subject
 * of the row, never about who put the row here.
 *
 * The store lives in BOTH processes and is read the same way in both. In the master it is filled
 * when a link drops - from the origin map ({@see RtReplicaOriginMap}), and from the id of the
 * node that went away; in a worker it is filled by the frame the master sends. Static for the
 * reason {@see RtSnapshot} is: there is one runtime per process, and this is a fact about that
 * process's copy of it.
 *
 * Time is measured by the receiver's clock. Node clocks are not synchronised, and the reader's
 * question is "how long have I been unable to hear about this", not "when did the owner last
 * write it".
 */
final class RtStaleness
{
    /** @var array<string, RtStalenessBacking<float>> Current process-local marks by collection */
    private static array $frozen = [];

    /** @var array<string, int> Point changes of the effective marks, for a copy prepared beside them */
    private static array $revisions = [];

    /** @var array<string, int> Installed freshness generations, independent of physical mutations */
    private static array $publications = [];

    /** @var array<string, RtMetadataMap<WeakReference<RtRowFreshness>>> Local identity rows with a live admission */
    private static array $freshness = [];

    /** @var ?WeakReference<RtReplicaOriginMap> Master-local owner of logical freshness episodes */
    private static ?WeakReference $origins = null;

    private static ?RtStalenessCheckpoints $checkpoints = null;
    private static int $revision = 0;
    private static int $lossRevision = 0;
    private static int $resetRevision = 0;

    /**
     * @param string $collection Confirmed connection collection
     * @param string $id Exact connection row
     * @param RtReplicaOriginMap $owner Owner of the current logical replica episode
     * @return RtRowFreshness Witness of the currently confirmed row
     */
    public static function retainFreshness(string $collection, string $id, RtReplicaOriginMap $owner): RtRowFreshness
    {
        $rows = self::$freshness[$collection] ??= new RtMetadataMap();
        $current = $rows->get($id)?->get();
        if ($current?->isCurrent()) {
            return $current;
        }
        $witness = new RtRowFreshness($collection, $id, self::publicationRevision($collection), $owner, $owner->epoch($collection, $id));
        $rows->put($id, WeakReference::create($witness));
        return $witness;
    }

    /**
     * @param string $collection Connection collection
     * @param string $id Exact row with a retired proof
     * @param RtRowFreshness $witness Original watched episode
     */
    public static function releaseFreshness(string $collection, string $id, RtRowFreshness $witness): void
    {
        $rows = self::$freshness[$collection] ?? null;
        $current = $rows?->get($id)?->get();
        if ($current === null || $current === $witness) {
            $rows?->forget($id);
        }
    }

    /**
     * @param RtReplicaOriginMap $owner Local owner making a point change of replica origin
     * @param string $collection Replica collection
     * @param string $id Exact replica row
     * @param ?RtReplicaLossEpoch $epoch New confirming episode or removal
     */
    public static function changeFreshnessOrigin(RtReplicaOriginMap $owner, string $collection, string $id, ?RtReplicaLossEpoch $epoch): void
    {
        (self::$freshness[$collection] ?? null)?->get($id)?->get()?->changeOrigin($owner, $epoch);
    }

    /**
     * @param string $collection Collection that provided the original proof
     * @return int Generation of the whole installed copy
     */
    public static function publicationRevision(string $collection): int
    {
        return max(self::$publications[$collection] ?? 0, self::$resetRevision);
    }

    /**
     * @internal Publishes the exact loss before its worker preparation or any departure observer.
     * @param RtReplicaOriginMap $origins Owner of replica membership and freshness episodes
     * @param string $nodeId Exact departed session's node
     * @param float $at Local loss moment
     * @param Closure(string): bool $covers Original collection membership
     * @param bool $routerSubjectOnly Whether the router row is frozen by its subject
     * @return RtStalenessCheckpoint Original effective moments through this loss
     */
    public static function beginReplicaLoss(
        RtReplicaOriginMap $origins, string $nodeId, float $at, Closure $covers, bool $routerSubjectOnly = false,
    ): RtStalenessCheckpoint {
        self::$origins = WeakReference::create($origins);
        self::$lossRevision = ++self::$revision;
        $origins->sealLossEpoch($nodeId, $at, self::$lossRevision, $routerSubjectOnly);

        return (self::$checkpoints ??= new RtStalenessCheckpoints())->open(self::$lossRevision, $covers);
    }

    /**
     * @internal Retains an effective collection revision after its logical checkpoint is released.
     * @param string $collection Original affected RT collection
     * @param int $revision Exact loss revision
     */
    public static function coverReplicaLoss(string $collection, int $revision): void
    {
        self::$revisions[$collection] = max(self::$revisions[$collection] ?? 0, $revision);
    }

    /**
     * @internal Preserve an original moment before a row changes origin.
     * @param RtReplicaOriginMap $origins Owner changing an origin admission
     * @param string $collection Replica collection
     * @param string $id Exact replica row
     */
    public static function keepReplicaMoment(RtReplicaOriginMap $origins, string $collection, string $id): void
    {
        if (self::$origins?->get() === $origins) {
            self::preserveCheckpoint($collection);
            $since = $origins->epoch($collection, $id)?->since(self::$lossRevision);
            if ($since !== null) {
                self::materializeReplicaLoss($collection, $id, $since);
            }
        }
    }

    /**
     * @internal Preserve versions before deleting an origin admission after its marks have been swept.
     * @param RtReplicaOriginMap $origins Owner changing the origin admission
     * @param string $collection Replica collection
     */
    public static function forgetReplicaMoment(RtReplicaOriginMap $origins, string $collection): void
    {
        if (self::$origins?->get() === $origins) {
            self::preserveCheckpoint($collection);
        }
    }

    /**
     * @internal Transfers a still-current logical moment to the physical store.
     * @param string $collection Original replica collection
     * @param string $id Original replica row
     * @param float $since Effective moment that already answers readers
     */
    public static function materializeReplicaLoss(string $collection, string $id, float $since): void
    {
        $backing = self::$frozen[$collection] ??= new RtStalenessBacking();
        $held = $backing->current($id);
        if ($held === null || $since < $held) {
            self::preserveCheckpoint($collection);
            $backing->write($id, $since);
        }
    }

    /**
     * Marks the named rows of a collection as frozen since a moment.
     *
     * The earliest mark on a row wins: a row already frozen stays frozen from when it first
     * was, because that is when the reader stopped hearing about it. A second link dropping
     * cannot make a row younger.
     *
     * @param string $collectionKey RT collection the rows belong to
     * @param list<string> $stateIds Rows whose source became unreachable
     * @param float $since Microtime of the receiver's clock when it did
     */
    public static function mark(string $collectionKey, array $stateIds, float $since): void
    {
        if ($stateIds === []) {
            return;
        }
        $backing = self::$frozen[$collectionKey] ??= new RtStalenessBacking();
        foreach ($stateIds as $stateId) {
            $held = $backing->current($stateId);
            if ($held === null || $since < $held) {
                self::preserveCheckpoint($collectionKey);
                if (($logical = self::$origins?->get()?->epoch($collectionKey, $stateId)?->at) === null || $since < $logical) {
                    self::$revisions[$collectionKey] = ++self::$revision;
                }
                (self::$freshness[$collectionKey] ?? null)?->get($stateId)?->get()?->withdraw();
                $backing->write($stateId, $since);
            }
        }
    }

    /**
     * Drops the mark from the named rows, because their source is reachable again.
     *
     * @param string $collectionKey RT collection the rows belong to
     * @param list<string> $stateIds Rows that are current again
     */
    public static function clear(string $collectionKey, array $stateIds): void
    {
        $backing = self::$frozen[$collectionKey] ?? null;
        $origins = self::$origins?->get();
        foreach ($stateIds as $stateId) {
            $physical = $backing?->current($stateId);
            $logical = $origins?->epoch($collectionKey, $stateId)?->at;
            if ($physical !== null || $logical !== null) {
                self::preserveCheckpoint($collectionKey);
                if ($physical !== null) {
                    $backing->write($stateId, null);
                }
                $origins?->renewEpoch($collectionKey, $stateId);
                self::$revisions[$collectionKey] = ++self::$revision;
            }
        }
        if ($backing !== null && $backing->isEmpty() && count($backing->reads) === 0) {
            unset(self::$frozen[$collectionKey]);
        }
    }

    /**
     * Switches the marks prepared beside a snapshot's rows. Native input builds its backing first.
     *
     * @param string $collectionKey RT collection the marks belong to
     * @param array<string, float>|RtStalenessBacking<float> $rows Frozen rows or an already prepared storage generation
     * @param bool $preservesFreshness Whether a scoped publication only carries existing marks forward or drops swept marks
     */
    public static function install(string $collectionKey, array|RtStalenessBacking $rows, bool $preservesFreshness = false): void
    {
        self::preserveCheckpoint($collectionKey);
        if (is_array($rows)) {
            $backing = new RtStalenessBacking();
            foreach ($rows as $id => $since) {
                $backing->write((string)$id, $since);
            }
        } else {
            $backing = $rows;
        }
        if ($backing->isEmpty()) {
            unset(self::$frozen[$collectionKey]);
        } else {
            self::$frozen[$collectionKey] = $backing;
        }
        self::$revisions[$collectionKey] = ++self::$revision;
        if (!$preservesFreshness) {
            self::$publications[$collectionKey] = self::$revision;
        }
    }

    /**
     * @param string $collectionKey RT collection to ask about
     * @return int Revision of its marks: whatever changes one of them changes it, so a copy taken at
     *     one revision is current while it stands
     */
    public static function revision(string $collectionKey): int
    {
        $revision = self::materializedRevision($collectionKey);
        return self::$checkpoints?->revision($collectionKey, $revision) ?? $revision;
    }

    /**
     * @internal Combined with a loss position to recheck a prepared mark generation in portions.
     * @param string $collectionKey Collection whose prepared marks are being verified
     * @return int Latest point change, reset, or loss already materialized for this collection
     */
    public static function materializedRevision(string $collectionKey): int
    {
        return max(self::$revisions[$collectionKey] ?? 0, self::$resetRevision);
    }

    /** @internal @return int Latest replica loss in this process, before physical preparation */
    public static function lossRevision(): int
    {
        return self::$lossRevision;
    }

    /**
     * @internal
     * @param string $collectionKey Collection whose prepared marks are being verified
     * @param int $after Last loss already known to the cut
     * @param int $through Last loss visible at the start of this verification
     * @return Generator<int, RtWork, int, bool> Whether any of those losses affects these marks
     */
    public static function hasUnmaterializedLossSince(string $collectionKey, int $after, int $through): Generator
    {
        return self::$checkpoints !== null && (yield from self::$checkpoints->hasLossSince($collectionKey, $after, $through));
    }

    /**
     * @internal
     * @param string $collectionKey Collection of the admitted notice
     * @return Closure(string): ?float Original mark by id, or null if it was fresh
     */
    public static function capture(string $collectionKey): Closure
    {
        return self::cut($collectionKey)->since(...);
    }

    /**
     * @internal Captures values and membership in constant work.
     * @param string $collectionKey Collection of the original marks
     * @return RtStalenessRead Original revision, retained separately from the live store
     */
    public static function cut(string $collectionKey): RtStalenessRead
    {
        return new RtStalenessRead(
            (self::$frozen[$collectionKey] ??= new RtStalenessBacking())->capture(),
            (self::$checkpoints?->isOpen() ?? false) ? self::$origins?->get()?->captureEpochs($collectionKey) : null,
            self::$lossRevision,
        );
    }

    /**
     * @internal Live point values interpreted at an original process cut with no subsequent point changes.
     * @param string $collection Replica collection
     * @param string $id Exact row
     * @param int $throughLoss Last visible replica loss
     * @return ?float Effective mark at the cut
     */
    public static function momentAt(string $collection, string $id, int $throughLoss): ?float
    {
        $physical = (self::$frozen[$collection] ?? null)?->current($id);
        $logical = self::$origins?->get()?->epoch($collection, $id)?->since($throughLoss);
        return $physical === null ? $logical : min($physical, $logical ?? $physical);
    }

    /** @param string $collection Collection about to change its values or backing */
    private static function preserveCheckpoint(string $collection): void
    {
        if (self::$checkpoints?->isOpen() && ($collection === HilosClusterNode::RT_COLLECTION
            || self::$origins?->get()?->hasReplicaRows($collection)) && self::$checkpoints->needs($collection)) {
            self::$checkpoints->save($collection, self::cut($collection));
        }
    }

    /**
     * Since when a row, or anything in a collection, has been frozen.
     *
     * Asked without a row the question is about the collection, and the answer is the EARLIEST
     * moment among its frozen rows: what a reader of the collection wants to know is how old the
     * oldest thing it is being shown may be.
     *
     * @param string $collectionKey RT collection to ask about
     * @param ?string $stateId Row to narrow the question to, or null to ask about the collection
     * @return ?float Microtime the copy froze at, or null when it is fresh
     */
    public static function staleSince(string $collectionKey, ?string $stateId = null): ?float
    {
        if ($stateId !== null) {
            return self::momentAt($collectionKey, $stateId, self::$lossRevision);
        }

        if (!(self::$checkpoints?->isOpen() ?? false)) {
            return (self::$frozen[$collectionKey] ?? null)?->earliest();
        }

        $rows = self::staleRows($collectionKey);
        return $rows === [] ? null : min($rows);
    }

    /**
     * Every frozen row of one collection, and when each froze.
     *
     * @param string $collectionKey RT collection to ask about
     * @return array<string, float> Frozen rows by state id; empty when none of it is frozen
     */
    public static function staleRows(string $collectionKey): array
    {
        if (!(self::$checkpoints?->isOpen() ?? false)) {
            return (self::$frozen[$collectionKey] ?? null)?->rows() ?? [];
        }
        $rows = [];
        foreach (self::cut($collectionKey)->visit(static function (string $id, float $since) use (&$rows): void {
            $rows[$id] = $since;
        }) as $_) {
        }

        return $rows;
    }

    /**
     * Every collection holding something frozen, and when the oldest of it froze.
     *
     * @return array<string, float> Earliest frozen moment by RT collection
     */
    public static function staleCollections(): array
    {
        $collections = [];
        $keys = array_keys(self::$frozen);
        if (self::$checkpoints?->isOpen()) {
            $keys = array_unique([...$keys, ...self::$origins?->get()?->replicaCollections() ?? []]);
        }
        foreach ($keys as $collectionKey) {
            $since = self::staleSince((string)$collectionKey);
            if ($since !== null) {
                $collections[$collectionKey] = $since;
            }
        }

        return $collections;
    }

    /**
     * Forgets every mark this process holds.
     *
     * For a process starting over, and for the tests around it: process-wide state outlives a
     * case, so without this one case's marks would be read by the next. Every revision moves on,
     * so no copy prepared before is taken for current.
     */
    public static function reset(): void
    {
        self::$frozen = [];
        self::$freshness = [];
        self::$origins = null;
        self::$checkpoints = null;
        self::$resetRevision = ++self::$revision;
    }
}
