<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;

/** Authenticated slave admissions still owed a place in this owner's open full roster. */
final class ProtectedModeRosterAdmissions
{
    /** @var list<string> Admissions in order of readiness */
    public private(set) array $nodeIds = [];

    /** @var array<string, true> Exact members already admitted */
    private array $members = [];

    /** @param string $generation Open full generation these admissions belong to */
    public function __construct(public readonly string $generation)
    {
    }

    /** @param string $nodeId Slave whose exact session became ready in the open round */
    public function admit(string $nodeId): void
    {
        if (!isset($this->members[$nodeId])) {
            $this->members[$nodeId] = true;
            $this->nodeIds[] = $nodeId;
        }
    }

    /** @return Generator<int, void> Release one detached admission per step */
    public function retire(): Generator
    {
        yield;
        while ($this->nodeIds !== []) {
            unset($this->members[array_pop($this->nodeIds)]);
            yield;
        }
    }
}
