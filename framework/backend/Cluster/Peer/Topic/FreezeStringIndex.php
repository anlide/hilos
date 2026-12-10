<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;

/** Exact string membership with one bounded key per step for long wire values. */
final class FreezeStringIndex
{
    /** @var array<string, true|int> Short values indexed directly */
    private array $short = [];
    /** @var array<string, array|true|int> Long values and pairs indexed by bounded fragments */
    private array $long = [];

    /** @param ?Closure(Generator<int, ?int>): void $retire Receives unused or retired index storage */
    public function __construct(?Closure $retire)
    {
        if ($retire !== null) {
            FreezePayloadRetirement::bind($this, $retire);
        }
    }

    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->short, $this->long);
    }

    /** @return array<string, true|int>|self Prepared membership in the smallest representation */
    public function takePrepared(): array|self
    {
        if ($this->long !== []) {
            return $this;
        }
        $short = $this->short;
        $this->short = [];

        return $short;
    }

    /**
     * @param string $value Fully decoded original string
     * @return Generator<int, int, mixed, bool> Work before each key, then whether the value already existed
     */
    public function include(string $value): Generator
    {
        $length = strlen($value);
        $size = FreezePayloadRetirement::BYTES_PER_STEP;
        if ($length <= $size) {
            yield $length;
            $present = isset($this->short[$value]);
            $this->short[$value] = true;

            return $present;
        }
        return (yield from self::write($this->long, $value, true)) !== null;
    }

    /**
     * @param string $first First component of the identity
     * @param string $second Second component of the identity
     * @return Generator<int, int, mixed, bool> Work before each key, then whether the pair already existed
     */
    public function includePair(string $first, string $second): Generator
    {
        return (yield from self::write($this->long, $first, true, $second)) !== null;
    }

    /**
     * @param string $first First component of a fixed-size identity
     * @param string $second Second component of a fixed-size identity
     * @return bool Whether both components are present as a single short pair
     */
    public function containsShortPair(string $first, string $second): bool
    {
        return strlen($first) < FreezePayloadRetirement::BYTES_PER_STEP && strlen($second) < FreezePayloadRetirement::BYTES_PER_STEP
            && ($this->long[$first][$second] ?? null) === true;
    }

    /**
     * @param string $value Identity of an issuer
     * @param int $position Position assigned if this is a new issuer
     * @return Generator<int, int, mixed, ?int> Paid lookup and the earlier position if already assigned
     */
    public function rememberPosition(string $value, int $position): Generator
    {
        $length = strlen($value);
        if ($length <= FreezePayloadRetirement::BYTES_PER_STEP) {
            yield $length;
            $existing = $this->short[$value] ?? null;
            $this->short[$value] ??= $position;

            return $existing;
        }

        return yield from self::write($this->long, $value, $position);
    }

    /**
     * @param string $value Identity of an issuer
     * @return Generator<int, int, mixed, ?int> Paid lookup and the earlier position if assigned
     */
    public function position(string $value): Generator
    {
        return yield from $this->lookup($value);
    }

    /**
     * @param string $value Local fixed-size identity whose position has already been prepared
     * @return ?int Previously assigned position
     */
    public function localPosition(string $value): ?int
    {
        $position = strlen($value) <= FreezePayloadRetirement::BYTES_PER_STEP ? ($this->short[$value] ?? null) : null;

        return is_int($position) ? $position : null;
    }

    /**
     * @param string $value Exact candidate, normally a local fixed-size hash or node identity
     * @return bool Whether a corresponding wire value was indexed
     */
    public function contains(string $value): bool
    {
        $lookup = $this->find($value);
        foreach ($lookup as $_) {
        }

        return $lookup->getReturn();
    }

    /**
     * @param string $value Exact candidate from a retained history
     * @return Generator<int, int, mixed, bool> Paid comparisons and whether the string was indexed
     */
    public function find(string $value): Generator
    {
        return (yield from $this->lookup($value)) !== null;
    }

    /**
     * @param string $value Exact candidate from a retained history
     * @return Generator<int, int, mixed, int|true|null> Paid comparisons and the value installed under the exact key
     */
    private function lookup(string $value): Generator
    {
        $length = strlen($value);
        $size = FreezePayloadRetirement::BYTES_PER_STEP;
        if ($length <= $size) {
            yield $length;
            return $this->short[$value] ?? null;
        }
        $branch = $this->long;
        for ($offset = 0; $offset + $size <= $length; $offset += $size) {
            yield $size;
            $key = substr($value, $offset, $size);
            if (!isset($branch[$key])) {
                return null;
            }
            $branch = $branch[$key];
        }

        yield $length - $offset;
        return $branch[substr($value, $offset)] ?? null;
    }

    /**
     * @param array<string, array|true|int> $branch Current root or child
     * @param string $value Next part of the key
     * @param true|int $entry Membership mark or ordered position
     * @param ?string $second Second component of a pair, when preparing a pair index
     * @return Generator<int, int, mixed, true|int|null> Paid hash lookups for the fragments, then the prior leaf value
     */
    private static function write(array &$branch, string $value, true|int $entry, ?string $second = null): Generator
    {
        $length = strlen($value);
        $size = FreezePayloadRetirement::BYTES_PER_STEP;
        for ($offset = 0; $offset + $size <= $length; $offset += $size) {
            yield $size;
            $key = substr($value, $offset, $size);
            $branch[$key] ??= [];
            $branch = &$branch[$key];
        }
        yield $length - $offset;
        $tail = substr($value, $offset);
        if ($second !== null) {
            $branch[$tail] ??= [];
            return yield from self::write($branch[$tail], $second, $entry);
        }
        $previous = $branch[$tail] ?? null;
        $branch[$tail] ??= $entry;

        return $previous;
    }
}
