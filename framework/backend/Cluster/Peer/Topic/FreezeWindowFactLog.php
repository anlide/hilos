<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;

/**
 * Append-only local facts shared by the versions of one generation.
 *
 * A publication pins the length it accepted. Adding another fact changes neither that
 * prefix nor its position, even while a peer is still encoding the original version.
 *
 * @template Fact of string|FreezeWindowAdmission
 */
final class FreezeWindowFactLog
{
    /** @var list<Fact> Original accepted order */
    private array $facts = [];

    /** @var array<string, array<string, int>> Position by browser session and code, using the empty session for issuances */
    private array $positions = [];

    /** @param Closure(Generator<int, ?int>): void $retire Schedules release on the freeze budget */
    public function __construct(Closure $retire)
    {
        FreezePayloadRetirement::bind($this, $retire);
    }

    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->facts, $this->positions);
    }

    /** @return int Length of the prefix to publish now */
    public function count(): int
    {
        return count($this->facts);
    }

    /**
     * @param int $position Position in the accepted prefix
     * @return ?Fact Fact if present
     */
    public function at(int $position): string|FreezeWindowAdmission|null
    {
        return $this->facts[$position] ?? null;
    }

    /**
     * @param int $count Length pinned by the reader
     * @return Generator<int, Fact> Exactly the facts visible to that reader
     */
    public function prefix(int $count): Generator
    {
        for ($position = 0; $position < $count; ++$position) {
            yield $this->facts[$position];
        }
    }

    /**
     * @param string $pass Code identifying the fact
     * @param string $session Session to distinguish pairs, empty for an issuance
     * @return ?int Previously accepted position
     */
    public function position(string $pass, string $session = ''): ?int
    {
        return $this->positions[$session][$pass] ?? null;
    }

    /**
     * @param string $session Browser session whose first contribution is needed
     * @return ?int First position of that session in the local log
     */
    public function firstSessionPosition(string $session): ?int
    {
        $positions = $this->positions[$session] ?? [];
        $first = array_key_first($positions);

        return $first === null ? null : $positions[$first];
    }

    /**
     * @param Fact $fact New fact, with identity checked by the caller
     * @param string $pass Code identifying the fact
     * @param string $session Session to distinguish pairs, empty for an issuance
     */
    public function append(string|FreezeWindowAdmission $fact, string $pass, string $session = ''): void
    {
        $this->positions[$session][$pass] = $this->count();
        $this->facts[] = $fact;
    }
}
