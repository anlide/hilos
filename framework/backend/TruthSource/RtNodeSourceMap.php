<?php

declare(strict_types=1);

namespace Hilos\TruthSource;

use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\RtSyncSink;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;

/**
 * Which RT collections this node owns, as far as the daemon master knows.
 *
 * {@see RtTruthSourceRegistry} answers the same question inside one process, and that is
 * exactly why this exists: the registry lives in the worker beside the agent that registered
 * in it ({@see AbstractAgent}), while what goes on the wire between nodes is decided in the
 * master. So the workers report what their agents took ({@see WorkerRtSourceRegisteredDTO})
 * and the master keeps the answers here. Nothing reaches into another process.
 *
 * What the map is for is the one thing this node cannot otherwise notice: a replica arriving
 * for a collection this node owns FULLY means the same collection has a truth source on two
 * nodes, which the model does not allow. The frame is dropped and the split is named
 * ({@see RtSyncSink}) — a wrong answer, but the only honest one, since accepting it would let
 * two owners overwrite each other silently for as long as both keep running.
 *
 * Fully is the load-bearing word, and it is answered on TWO axes. Which OPERATIONS a claim
 * covers is one (HIL-688): a library adds and removes rows it never edits, and another node
 * holding the rest is not a split but the arrangement working. Which ROWS it covers is the
 * other (HIL-589): a claim naming keys is ownership of those entities, so an agent owning three
 * rows of a collection leaves every other row of it to whoever writes those. A node owns a
 * collection fully when it holds all the operations over all the rows, and only two such claims
 * can be the defect.
 *
 * A claim over a set arrives here with an empty list of keys
 * ({@see RtTruthSourceRegistry::keysByCollectionOf()}), and judging frames the node speaks for
 * no row of it: {@see self::owns()} of a row and {@see self::ownsFully()} answer no, because set
 * keys are not compared at runtime (owner's decision, HIL-1114). The set key lies beside it, and
 * by it the node HANDS OVER the rows of its set ({@see self::setScopedCollections()}) and answers
 * a query with them ({@see self::claimedSetKeys()}), both in {@see DaemonManager}.
 */
final class RtNodeSourceMap
{
    /** @var array<string, list<string>> Collections owned on this node, keyed by owning agent */
    private array $byAgent = [];

    /** @var array<string, list<string>> Of those, the ones owned only partly, keyed by the same agent */
    private array $partialByAgent = [];

    /** @var array<string, array<string, list<string>>> Of those, the ones claimed by key, keyed by the same agent */
    private array $keysByAgent = [];

    /** @var array<string, array<string, string>> Of those, the ones claimed by a set, and the set key, keyed by the same agent */
    private array $setKeyByAgent = [];

    /** @var array<string, int> Live claim references by collection, including partial and set claims */
    private array $collectionClaims = [];

    /** @var array<string, int> Claim references without a named-row restriction */
    private array $wholeClaims = [];

    /** @var array<string, int> Unrestricted claim references covering every operation */
    private array $fullWholeClaims = [];

    /** @var array<string, array<string, int>> Named-row claim references, including partial operations */
    private array $rowClaims = [];

    /** @var array<string, array<string, int>> Named-row claim references covering every operation */
    private array $fullRowClaims = [];

    /** Advances for every applied claim report or actual agent release, including identical re-reports. */
    private int $revision = 0;
    /** @var array<string, int> Last change to a report's claim of each collection */
    private array $collectionRevisions = [];

    /** @var array<string, int> Agent insertion positions, advanced on full release/rejoin */
    private array $reportPositions = [];

    private int $reportSequence = 0;

    /** Immutable report paths; finite readers never clone the mutable raw ledgers. */
    private ?RtSourceReports $reportSnapshot = null;

    /**
     * Records what one agent of this node owns, replacing whatever it owned before.
     *
     * @param string $agentId Agent that registered as a truth source
     * @param list<string> $collectionKeys RT collections it owns
     * @param list<string> $partialCollectionKeys Those of them it owns with only part of the operations
     * @param array<string, list<string>> $keysByCollection Those of them it claimed by key, and the keys
     * @param array<string, string> $setKeyByCollection Those of them it claimed by a set, and the set key of each
     */
    public function note(
        string $agentId,
        array $collectionKeys,
        array $partialCollectionKeys = [],
        array $keysByCollection = [],
        array $setKeyByCollection = [],
    ): void {
        if ($collectionKeys === []) {
            $this->release($agentId);

            return;
        }

        $previous = array_fill_keys($this->byAgent[$agentId] ?? [], true);
        $next = array_fill_keys($collectionKeys, true);
        $previousPartial = array_fill_keys($this->partialByAgent[$agentId] ?? [], true);
        $nextPartial = array_fill_keys($partialCollectionKeys, true);
        foreach ($previous + $next as $collectionKey => $_) {
            if (isset($previous[$collectionKey]) !== isset($next[$collectionKey])
                || isset($previousPartial[$collectionKey]) !== isset($nextPartial[$collectionKey])
                || ($this->keysByAgent[$agentId][$collectionKey] ?? null) !== ($keysByCollection[$collectionKey] ?? null)
                || ($this->setKeyByAgent[$agentId][$collectionKey] ?? null) !== ($setKeyByCollection[$collectionKey] ?? null)) {
                $this->collectionRevisions[$collectionKey] = $this->revision + 1;
            }
        }
        $this->adjustAgentClaimCounts($agentId, false);
        $this->byAgent[$agentId] = $collectionKeys;
        $this->partialByAgent[$agentId] = $partialCollectionKeys;
        $this->keysByAgent[$agentId] = $keysByCollection;
        $this->setKeyByAgent[$agentId] = $setKeyByCollection;
        $this->adjustAgentClaimCounts($agentId, true);
        $position = $this->reportPositions[$agentId] ??= ++$this->reportSequence;
        $this->reportSnapshot = $this->sourceReports()->withReport($position,
            new RtSourceReport($agentId, $collectionKeys, $partialCollectionKeys, $keysByCollection, $setKeyByCollection));
        $this->revision++;
    }

    /**
     * Drops everything one agent owned, because it is no longer running here.
     *
     * @param string $agentId Agent that stopped
     */
    public function release(string $agentId): void
    {
        if (!isset($this->byAgent[$agentId])) {
            return;
        }
        foreach ($this->byAgent[$agentId] as $collectionKey) {
            $this->collectionRevisions[$collectionKey] = $this->revision + 1;
        }
        $this->adjustAgentClaimCounts($agentId, false);
        $this->reportSnapshot = $this->sourceReports()->withoutReport($this->reportPositions[$agentId]);
        unset(
            $this->byAgent[$agentId],
            $this->partialByAgent[$agentId],
            $this->keysByAgent[$agentId],
            $this->setKeyByAgent[$agentId],
            $this->reportPositions[$agentId],
        );
        $this->revision++;
    }

    /** @return int Revision of the original local report ledger, without walking or serializing its claims */
    public function revision(): int
    {
        return $this->revision;
    }

    /**
     * @param string $collectionKey Collection whose local claim basis is retained by an import
     * @return int Revision that changes even if the collection returns to the same claims later
     */
    public function collectionRevision(string $collectionKey): int
    {
        return $this->collectionRevisions[$collectionKey] ?? 0;
    }

    /**
     * Freezes report values in O(1). The existing mutable scalar index answers live ownership;
     * immutable paths supply the missing finite value snapshot without a whole-map COW write.
     * Both belong to this process, never a shared domain collection or a database query.
     *
     * @return RtSourceReports Exact original reports, with original agent and inner declaration order
     */
    public function sourceReports(): RtSourceReports
    {
        return $this->reportSnapshot ??= new RtSourceReports();
    }

    /**
     * Whether an agent of this node is the truth source for a collection, or for one row of it.
     *
     * Asked without a row id the question is about the collection: does anything here write it
     * at all. Asked with one it narrows to that row, and only then does a claim by keys answer
     * for what it actually holds — the rows it named, and no others.
     *
     * @param string $collectionKey RT collection to ask about
     * @param ?string $stateId Row to narrow the question to, or null to ask about the collection
     * @return bool True when an agent of this node is the truth source for it
     */
    public function owns(string $collectionKey, ?string $stateId = null): bool
    {
        if ($stateId === null) {
            return isset($this->collectionClaims[$collectionKey]);
        }
        return isset($this->wholeClaims[$collectionKey]) || isset($this->rowClaims[$collectionKey][$stateId]);
    }

    /**
     * Whether an agent of this node holds the WHOLE right over a collection, or over one row.
     *
     * The question a frame from another node is judged by: a node holding only part of the
     * right has no ground to refuse the holder of the rest, while two claims of the whole right
     * are the split the map exists to name. Whole means both axes at once — every operation, and
     * every row — so an agent that named its keys never answers yes about the collection around
     * them, however complete its right over each of them is.
     *
     * With a row id the question narrows to that row, and that is how a delta is judged: the
     * owner of three entities refuses a frame about one of those three and lets every other row
     * of the collection through.
     *
     * @param string $collectionKey RT collection to ask about
     * @param ?string $stateId Row to narrow the question to, or null to ask about the collection
     * @return bool True when at least one agent of this node owns it with every operation
     */
    public function ownsFully(string $collectionKey, ?string $stateId = null): bool
    {
        return isset($this->fullWholeClaims[$collectionKey])
            || ($stateId !== null && isset($this->fullRowClaims[$collectionKey][$stateId]));
    }

    /**
     * Qualifies collection resets without walking the named scopes. Set and partial-operation
     * claims have no full named-row references, and a whole owner suppresses the narrower offer.
     *
     * @param string $collectionKey Collection whose presence basis changed
     * @return bool Whether a reset can change this node's held named-key basis
     */
    public function hasFullNamedRows(string $collectionKey): bool
    {
        return isset($this->fullRowClaims[$collectionKey]) && !isset($this->fullWholeClaims[$collectionKey]);
    }

    /**
     * What each agent of this node owns, in the form the leader is told it (HIL-696).
     *
     * The map answers about the NODE everywhere else, because that is what a frame is judged
     * by; the leader needs it per agent, since the verdict it may reach names the one agent
     * whose claim loses. Both axes travel with each entry, unaggregated: a co-owner short of
     * an operation and a claim over three named rows are what tell a legitimate arrangement
     * from a split, and folding them into a node-level answer here would lose exactly that.
     *
     * The type and index come from the agent id, which is the only identity a worker report
     * carries; they travel beside it so the leader can address a placement frame at the agent
     * without parsing anything back.
     *
     * @return list<PeerRtClaimEntry> One entry per agent of this node that owns anything
     */
    public function claims(): array
    {
        $claims = [];
        foreach ($this->byAgent as $agentId => $collectionKeys) {
            $agent = AgentId::fromId((string)$agentId);
            $claims[] = new PeerRtClaimEntry(
                agentId: (string)$agentId,
                agentType: $agent->type,
                agentIndex: $agent->index,
                collectionKeys: $collectionKeys,
                partialCollectionKeys: $this->partialByAgent[$agentId] ?? [],
                keysByCollection: $this->keysByAgent[$agentId] ?? [],
            );
        }

        return $claims;
    }

    /**
     * @return list<string> Every RT collection this node owns, each named once
     */
    public function collections(): array
    {
        $collections = [];
        $seen = [];
        foreach ($this->byAgent as $collectionKeys) {
            foreach ($collectionKeys as $collectionKey) {
                if (!isset($seen[$collectionKey])) {
                    $seen[$collectionKey] = true;
                    $collections[] = $collectionKey;
                }
            }
        }

        return $collections;
    }

    /**
     * Collections this node may hand over as a whole.
     *
     * Narrower than {@see collections()} on purpose: a snapshot claims to be the collection,
     * and a partial owner's copy is not - the rows only the other owner writes may be missing
     * from it. That holds on either axis, so a collection claimed by keys is left out here too;
     * it is handed over as its own rows instead ({@see keyScopedCollections()}). Announcing a
     * delta stays the wider question, because both co-owners announce what each of them wrote.
     *
     * @return list<string> RT collections this node owns with every operation, each named once
     */
    public function fullyOwnedCollections(): array
    {
        $collections = [];
        foreach ($this->collections() as $collectionKey) {
            if ($this->ownsFully($collectionKey)) {
                $collections[] = $collectionKey;
            }
        }

        return $collections;
    }

    /**
     * Collections this node owns by named rows, and which rows those are.
     *
     * The other half of what may be handed over, and the scope it is handed over under: what
     * this node knows to be the whole truth is not the collection but those rows, so a snapshot
     * of them speaks for them alone and leaves the rest of the collection as the receiver found
     * it. Disjoint from {@see fullyOwnedCollections()} by construction — a collection some agent
     * here owns whole is handed over whole, and naming it twice would offer the same rows under
     * two different scopes.
     *
     * A claim short of an operation is left out on both lists alike: the rows it names are
     * written by another node too, so even about those this node's copy is not the whole truth.
     *
     * A claim over a set is not here either: it has a list of its own
     * ({@see self::setScopedCollections()}), and one collection on two lists would be handed over
     * under two scopes.
     *
     * @return array<string, list<string>> RT collections owned by key, with every key claimed here
     */
    public function keyScopedCollections(): array
    {
        $keysByCollection = [];
        $seen = [];
        foreach ($this->keysByAgent as $agentId => $claims) {
            if ($claims === []) {
                continue;
            }
            $owned = array_fill_keys($this->byAgent[$agentId] ?? [], true);
            $partial = array_fill_keys($this->partialByAgent[$agentId] ?? [], true);
            foreach ($claims as $collectionKey => $claimedKeys) {
                if (
                    !is_string($collectionKey)
                    || !isset($owned[$collectionKey])
                    || isset($partial[$collectionKey])
                    || isset($this->setKeyByAgent[$agentId][$collectionKey])
                    || $this->ownsFully($collectionKey)
                ) {
                    continue;
                }
                $keysByCollection[$collectionKey] ??= [];
                foreach ($claimedKeys as $stateId) {
                    if (!isset($seen[$collectionKey][$stateId])) {
                        $seen[$collectionKey][$stateId] = true;
                        $keysByCollection[$collectionKey][] = $stateId;
                    }
                }
            }
        }

        return $keysByCollection;
    }

    /**
     * Every set of a collection an agent of this node claimed, each named once.
     *
     * Claims short of an operation count too: this is asked where "its own" means what
     * {@see self::owns()} of a row means, with no axis of operations - answering a query for the
     * missing rows with the rows of its own set, and skipping them in an offer of copies
     * ({@see DaemonManager}), since this node is where they come from.
     *
     * @param string $collectionKey RT collection to ask about
     * @return list<string> Set keys claimed here over that collection
     */
    public function claimedSetKeys(string $collectionKey): array
    {
        $setKeys = [];
        $seen = [];
        foreach ($this->setKeyByAgent as $agentId => $setKeyByCollection) {
            $setKey = $setKeyByCollection[$collectionKey] ?? null;
            if (
                $setKey !== null
                && in_array($collectionKey, $this->byAgent[$agentId] ?? [], true)
                && !isset($seen[$setKey])
            ) {
                $seen[$setKey] = true;
                $setKeys[] = $setKey;
            }
        }

        return $setKeys;
    }

    /**
     * Collections this node may hand over set by set, and which sets those are.
     *
     * The twin of {@see self::keyScopedCollections()}, left out by the same three tests. A claim
     * over a set holding every operation is the whole truth about the rows of that set; one short
     * of an operation is not, because another node writes those rows too. And a collection some
     * agent here owns whole is handed over whole - offering its sets besides would offer the same
     * rows under a second scope.
     *
     * @return array<string, list<string>> RT collections owned by a set, with every set key claimed here
     */
    public function setScopedCollections(): array
    {
        $setKeysByCollection = [];
        $seen = [];
        foreach ($this->setKeyByAgent as $agentId => $setKeyByCollection) {
            if ($setKeyByCollection === []) {
                continue;
            }
            $owned = array_fill_keys($this->byAgent[$agentId] ?? [], true);
            $partial = array_fill_keys($this->partialByAgent[$agentId] ?? [], true);
            foreach ($setKeyByCollection as $collectionKey => $setKey) {
                if (
                    !is_string($collectionKey)
                    || !isset($owned[$collectionKey])
                    || isset($partial[$collectionKey])
                    || $this->ownsFully($collectionKey)
                ) {
                    continue;
                }
                if (!isset($seen[$collectionKey][$setKey])) {
                    $seen[$collectionKey][$setKey] = true;
                    $setKeysByCollection[$collectionKey][] = $setKey;
                }
            }
        }

        return $setKeysByCollection;
    }

    /**
     * Changes only the replaced agent's reference counts. Queries never scan the raw report
     * ledgers; aggregations retain their original declaration order.
     *
     * @param string $agentId Original claim ledger to register or release
     * @param bool $add Whether these claim references are being registered
     */
    private function adjustAgentClaimCounts(string $agentId, bool $add): void
    {
        $partial = array_fill_keys($this->partialByAgent[$agentId] ?? [], true);
        foreach ($this->byAgent[$agentId] ?? [] as $collectionKey) {
            self::adjustClaimCount($this->collectionClaims, $collectionKey, $add);
            $full = !isset($partial[$collectionKey]);
            $keys = $this->keysByAgent[$agentId][$collectionKey] ?? null;
            if ($keys === null) {
                self::adjustClaimCount($this->wholeClaims, $collectionKey, $add);
                if ($full) {
                    self::adjustClaimCount($this->fullWholeClaims, $collectionKey, $add);
                }
                continue;
            }
            foreach ($keys as $stateId) {
                $this->rowClaims[$collectionKey] ??= [];
                self::adjustClaimCount($this->rowClaims[$collectionKey], $stateId, $add);
                if ($full) {
                    $this->fullRowClaims[$collectionKey] ??= [];
                    self::adjustClaimCount($this->fullRowClaims[$collectionKey], $stateId, $add);
                }
            }
            if (($this->rowClaims[$collectionKey] ?? null) === []) {
                unset($this->rowClaims[$collectionKey]);
            }
            if (($this->fullRowClaims[$collectionKey] ?? null) === []) {
                unset($this->fullRowClaims[$collectionKey]);
            }
        }
    }

    /**
     * @param array<string, int> $counts Private reference-count index, never returned as a snapshot
     * @param string $key Collection or row identifier
     * @param bool $add Whether this reference is being registered
     */
    private static function adjustClaimCount(array &$counts, string $key, bool $add): void
    {
        if ($add) {
            $counts[$key] ??= 0;
            $counts[$key]++;
        } elseif (--$counts[$key] === 0) {
            unset($counts[$key]);
        }
    }
}
