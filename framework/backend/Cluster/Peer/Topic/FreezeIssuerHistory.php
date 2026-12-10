<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;

/** Ordered released-through ordinals after a wire key outgrows one budget step. */
final class FreezeIssuerHistory
{
    /** @var list<array{string, int}> Issuers added after the original short-key prefix */
    private array $entries = [];

    private readonly FreezeStringIndex $positions;

    /**
     * @param array<string|int, int> $prefix Already prepared short keys, pinned in original order
     * @param Closure(Generator<int, ?int>): void $retire Receives storage on replacement or cancellation
     */
    public function __construct(private array $prefix, Closure $retire)
    {
        $this->positions = new FreezeStringIndex($retire);
        FreezePayloadRetirement::bind($this, $retire);
    }

    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->prefix, $this->entries);
    }

    /**
     * @param string $issuer Validated issuer identity
     * @param int $ordinal Released-through ordinal
     * @return Generator<int, int, mixed, ?int> Paid lookup and the prior ordinal when it existed
     */
    public function include(string $issuer, int $ordinal): Generator
    {
        if (strlen($issuer) <= FreezePayloadRetirement::BYTES_PER_STEP) {
            yield strlen($issuer);
            $previous = $this->prefix[$issuer] ?? null;
            if ($previous !== null) {
                $this->prefix[$issuer] = max($previous, $ordinal);
                return $previous;
            }
        }
        $position = yield from $this->positions->rememberPosition($issuer, count($this->entries));
        if ($position !== null) {
            $previous = $this->entries[$position][1];
            $this->entries[$position][1] = max($previous, $ordinal);
            return $previous;
        }
        $this->entries[] = [$issuer, $ordinal];
        return null;
    }

    /**
     * @param string $issuer Exact issuer to find
     * @return Generator<int, int, mixed, int> Paid lookup followed by its released ordinal, or zero when absent
     */
    public function ordinal(string $issuer): Generator
    {
        if (strlen($issuer) <= FreezePayloadRetirement::BYTES_PER_STEP) {
            yield strlen($issuer);
            if (isset($this->prefix[$issuer])) {
                return $this->prefix[$issuer];
            }
        }
        $position = yield from $this->positions->position($issuer);

        return $position === null ? 0 : $this->entries[$position][1];
    }

    /** @return Generator<string|int, int> Ordinals in publication order */
    public function ordinals(): Generator
    {
        yield from $this->prefix;
        foreach ($this->entries as [$issuer, $ordinal]) {
            yield $issuer => $ordinal;
        }
    }

    /** @return bool Whether any positive release ordinal is present */
    public function hasOrdinals(): bool
    {
        return $this->prefix !== [] || $this->entries !== [];
    }
}
