<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;

/** Ordered participants with key-based membership, assembled before publishing a target. */
final class FreezeBarrierRoster
{
    /** @var list<string> Participant order copied for a native reader */
    public array $nodeIds {
        get => FreezePayloadRetirement::copy($this->nodes);
    }

    /**
     * @param list<string> $nodes Owned participant order
     * @param array<string, true>|FreezeStringIndex $members The same participants by node id
     */
    private function __construct(private readonly array $nodes, private readonly array|FreezeStringIndex $members)
    {
    }

    /** Hands the storage to the retirement owner after the last published or preparing reader lets go. */
    public function __destruct()
    {
        if ($this->members instanceof FreezeStringIndex) {
            FreezePayloadRetirement::release($this, $this->nodes);
        } else {
            FreezePayloadRetirement::owner($this)?->__invoke(self::releaseNodes($this->nodes, $this->members));
        }
    }

    /**
     * @internal An expansion may retain this roster after its decision has been withdrawn.
     * @param Closure(Generator<int, ?int>): void $deferRelease Enqueues storage retirement without visiting members
     */
    public function deferRelease(Closure $deferRelease): void
    {
        FreezePayloadRetirement::bind($this, $deferRelease);
    }

    /** @return int Participant count independent of the wire list */
    public function count(): int
    {
        return count($this->nodes);
    }

    /** @return Generator<int, string> Ordered participants while this reader holds the roster */
    public function participants(): Generator
    {
        yield from $this->nodes;
    }

    /**
     * @param string $nodeId Participant whose membership is needed
     * @return bool Whether the node belongs to this selection
     */
    public function contains(string $nodeId): bool
    {
        return $this->members instanceof FreezeStringIndex ? $this->members->contains($nodeId) : isset($this->members[$nodeId]);
    }

    /**
     * @param string $nodeId Candidate in a diagnostic or barrier walk
     * @return Generator<int, int, mixed, bool> Paid membership lookup
     */
    public function lookup(string $nodeId): Generator
    {
        if ($this->members instanceof FreezeStringIndex) {
            return yield from $this->members->find($nodeId);
        }
        yield from FreezePayloadRetirement::portions(strlen($nodeId));
        return isset($this->members[$nodeId]);
    }

    /**
     * @internal Transfers two arrays built together by the coordinator's selected-participant scan.
     * @param list<string> $nodes Owned participant order
     * @param array<string, true> $members Owned index of the same distinct participants
     * @param Closure(Generator<int, ?int>): void $retire Retirement owner
     * @return self The completed immutable scan result
     */
    public static function fromPreparedNodes(array $nodes, array $members, Closure $retire): self
    {
        $roster = new self($nodes, $members);
        $roster->deferRelease($retire);
        return $roster;
    }

    /**
     * @param FreezeWireStorage $participants Roster validated by the part reader
     * @return self Roster owning the ordered list and membership index
     * @throws PeerTransportException When the wire carried a different collection
     */
    public static function fromWire(FreezeWireStorage $participants): self
    {
        return new self($participants->takeItems(FreezeWireShape::Roster), $participants->takeIndex(FreezeWireShape::Roster));
    }

    /**
     * @param FreezeWireStorage $participants Diagnostic list validated by the report reader
     * @return self Prepared membership in the original wire order
     * @throws PeerTransportException When the wire carried a different collection
     */
    public static function fromReportWire(FreezeWireStorage $participants): self
    {
        return new self($participants->takeItems(FreezeWireShape::ReportNodes), $participants->takeIndex(FreezeWireShape::ReportNodes));
    }

    /**
     * @param list<string> $nodeIds Participants carried by a wire target or selected locally
     * @return self Prepared roster
     * @throws PeerTransportException When the list or a participant is invalid
     */
    public static function fromNodes(array $nodeIds): self
    {
        if (!array_is_list($nodeIds)) {
            throw new PeerTransportException('Freeze barrier requires a list of node IDs');
        }
        $preparation = self::prepare($nodeIds);
        foreach ($preparation as $_) {
        }
        return $preparation->getReturn();
    }

    /**
     * @param iterable<?string> $nodes Candidates, where a skipped candidate still spends a step
     * @param bool $allowSkipped Whether null represents a locally skipped candidate
     * @return Generator<int, int, ?bool, ?self> Paid visits followed by the completed roster.
     *         Sending false retires the partial roster in the same kind of steps.
     * @throws PeerTransportException When a participant is invalid
     */
    public static function prepare(iterable $nodes, bool $allowSkipped = false): Generator
    {
        $nodeIds = [];
        $members = [];
        if ((yield 0) === false) {
            return null;
        }
        foreach ($nodes as $nodeId) {
            foreach (FreezePayloadRetirement::portions(is_string($nodeId) ? strlen($nodeId) : 0) as $bytes) {
                if ((yield $bytes) === false) {
                    while ($nodeIds !== []) {
                        yield from FreezePayloadRetirement::portions(strlen($nodeIds[array_key_last($nodeIds)]));
                        unset($members[array_pop($nodeIds)]);
                    }
                    return null;
                }
            }
            if ($nodeId !== null || !$allowSkipped) {
                if (!is_string($nodeId) || trim($nodeId) === '' || isset($members[$nodeId])) {
                    throw new PeerTransportException('Freeze barrier requires unique nonempty node IDs');
                }
                $members[$nodeId] = true;
                $nodeIds[] = $nodeId;
            }
        }
        return new self($nodeIds, $members);
    }

    /**
     * @param list<string> $nodes Owned participant order
     * @param array<string, true> $members Owned membership index
     * @return Generator<int, int> Pay for each original member before releasing it
     */
    private static function releaseNodes(array $nodes, array $members): Generator
    {
        yield 0;
        while ($nodes !== []) {
            foreach (FreezePayloadRetirement::portions(strlen($nodes[array_key_last($nodes)])) as $portion) {
                yield $portion;
            }
            unset($members[array_pop($nodes)]);
        }
    }
}
