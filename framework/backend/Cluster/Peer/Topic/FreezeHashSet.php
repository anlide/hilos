<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;

/** Builds an ordered hash list one entry at a time and transfers its storage at acceptance. */
final class FreezeHashSet
{
    /** @var list<string> Hashes in acceptance order */
    private array $hashes = [];

    private readonly FreezeStringIndex $members;

    /** @param Closure(Generator<int, void>): void $retirement Retires a displaced list or its temporary index */
    public function __construct(Closure $retirement)
    {
        FreezePayloadRetirement::bind($this, $retirement);
        $this->members = new FreezeStringIndex($retirement);
    }

    /** Hands off any remaining storage to the owner that paid for its construction. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->hashes);
    }

    /**
     * @param string $hash Nonblank hash already validated at its source
     * @return Generator<int, int> Paid exact insertion and membership comparison
     */
    public function include(string $hash): Generator
    {
        if (!(yield from $this->members->include($hash))) {
            $this->hashes[] = $hash;
        }
    }

    /**
     * @param string $hash Pass currently offered as proof of admission
     * @return Generator<int, int, mixed, bool> Paid membership lookup
     */
    public function contains(string $hash): Generator
    {
        return yield from $this->members->find($hash);
    }

    /** @return int Number of distinct accepted hashes */
    public function count(): int
    {
        return count($this->hashes);
    }

    /** @return array<string, true>|FreezeStringIndex Prepared membership, transferred to the accepted window */
    public function takeIndex(): array|FreezeStringIndex
    {
        return $this->members->takePrepared();
    }

    /** @return list<string> The original list, with its storage transferred to the accepted window */
    public function takeHashes(): array
    {
        $hashes = $this->hashes;
        $this->hashes = [];

        return $hashes;
    }
}
