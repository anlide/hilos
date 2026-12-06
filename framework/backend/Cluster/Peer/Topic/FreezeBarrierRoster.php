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
     * @param array<string, true> $members The same participants by node id
     */
    private function __construct(private readonly array $nodes, private readonly array $members)
    {
    }

    /** Hands the storage to the retirement owner after the last published or preparing reader lets go. */
    public function __destruct()
    {
        FreezePayloadRetirement::owner($this)?->__invoke(self::releaseNodes($this->nodes, $this->members));
    }

    /**
     * @internal An expansion may retain this roster after its decision has been withdrawn.
     * @param Closure(Generator<int, void>): void $deferRelease Enqueues storage retirement without visiting members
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
        return isset($this->members[$nodeId]);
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
     * @return Generator<int, void, ?bool, ?self> One candidate per step, then the completed roster.
     *         Sending false retires the partial roster in the same kind of steps.
     * @throws PeerTransportException When a participant is invalid
     */
    public static function prepare(iterable $nodes, bool $allowSkipped = false): Generator
    {
        $nodeIds = [];
        $members = [];
        if ((yield) === false) {
            return null;
        }
        foreach ($nodes as $nodeId) {
            if ($nodeId !== null || !$allowSkipped) {
                if (!is_string($nodeId) || trim($nodeId) === '' || isset($members[$nodeId])) {
                    throw new PeerTransportException('Freeze barrier requires unique nonempty node IDs');
                }
                $members[$nodeId] = true;
                $nodeIds[] = $nodeId;
            }
            $keep = yield;
            if ($keep === false) {
                while ($nodeIds !== []) {
                    unset($members[array_pop($nodeIds)]);
                    yield;
                }
                return null;
            }
        }
        return new self($nodeIds, $members);
    }

    /**
     * @param list<string> $nodes Owned participant order
     * @param array<string, true> $members Owned membership index
     * @return Generator<int, void> Release one original member per step
     */
    private static function releaseNodes(array $nodes, array $members): Generator
    {
        yield;
        while ($nodes !== []) {
            unset($members[array_pop($nodes)]);
            yield;
        }
    }
}
