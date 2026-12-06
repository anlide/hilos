<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use SplQueue;

/**
 * @internal Point metadata whose native allocation and destruction are bounded by bucket width.
 * @template TValue
 */
final class RtMetadataMap
{
    /** @var int Largest native leaf; splitting touches only this many values */
    private const int LEAF_VALUES = 64;

    /** @var int Radix slot reserved for the end of the exact key */
    private const int END_OF_KEY = 256;

    /** @var RtMetadataBucket<TValue> Root; no map or reader borrows one of its native buckets */
    private readonly RtMetadataBucket $root;

    public function __construct()
    {
        $this->root = new RtMetadataBucket();
    }

    /** Hands the last owner's nodes and values to the process before PHP can walk the tree. */
    public function __destruct()
    {
        if ($this->root->children === null && $this->root->values === []) {
            return;
        }
        $pending = new SplQueue();
        $pending->enqueue($this->root);
        RtNativeRetirement::schedule(static function () use ($pending): bool {
            $bucket = $pending->bottom();
            if ($bucket->children !== null && $bucket->children !== []) {
                $pending->enqueue(array_pop($bucket->children));
            } elseif ($bucket->values !== []) {
                array_pop($bucket->values);
            } else {
                $pending->dequeue();
            }
            return !$pending->isEmpty();
        });
    }

    /**
     * @param string $key Exact metadata identity
     * @return TValue|null Current value or absence
     */
    public function get(string $key): mixed
    {
        $bucket = $this->root;
        $path = null;
        for ($depth = 0; $bucket->children !== null; ++$depth) {
            $path ??= self::path($key);
            $bucket = $bucket->children[self::slot($path, $depth)] ?? null;
            if ($bucket === null) {
                return null;
            }
        }
        return $bucket->values[$key] ?? null;
    }

    /**
     * @param string $key Exact metadata identity
     * @param TValue $value New value at that point
     */
    public function put(string $key, mixed $value): void
    {
        $bucket = $this->root;
        $path = null;
        for ($depth = 0; ; ++$depth) {
            if ($bucket->children === null) {
                if (isset($bucket->values[$key]) || count($bucket->values) < self::LEAF_VALUES) {
                    $bucket->values[$key] = $value;
                    return;
                }
                $bucket->children = [];
                foreach ($bucket->values as $member => $original) {
                    $position = self::slot(self::path((string)$member), $depth);
                    $child = $bucket->children[$position] ??= new RtMetadataBucket();
                    $child->values[$member] = $original;
                }
                $bucket->values = [];
            }
            $path ??= self::path($key);
            $position = self::slot($path, $depth);
            $bucket = $bucket->children[$position] ??= new RtMetadataBucket();
        }
    }

    /** @param string $key Exact point to forget */
    public function forget(string $key): void
    {
        $bucket = $this->root;
        $path = null;
        $parents = [];
        for ($depth = 0; $bucket->children !== null; ++$depth) {
            $path ??= self::path($key);
            $slot = self::slot($path, $depth);
            $parents[] = [$bucket, $slot];
            $bucket = $bucket->children[$slot] ?? null;
            if ($bucket === null) {
                return;
            }
        }
        unset($bucket->values[$key]);
        while ($bucket->values === [] && ($bucket->children ?? []) === [] && $parents !== []) {
            [$bucket, $slot] = array_pop($parents);
            unset($bucket->children[$slot]);
        }
        if ($this->root->children === []) {
            $this->root->children = null;
        }
    }

    /** @return bool Whether every metadata point has left */
    public function isEmpty(): bool
    {
        return $this->root->children === null && $this->root->values === [];
    }

    /** @return Generator<int, TValue> Current native values, in bucket order */
    public function values(): Generator
    {
        yield from self::walk($this->root);
    }

    /**
     * @param RtMetadataBucket<TValue> $bucket Bounded native bucket
     * @return Generator<int, TValue> Current values in that subtree
     */
    private static function walk(RtMetadataBucket $bucket): Generator
    {
        foreach ($bucket->values as $value) {
            yield $value;
        }
        foreach ($bucket->children ?? [] as $child) {
            yield from self::walk($child);
        }
    }

    /**
     * @param string $key Exact point key
     * @return string Radix path distributed by the hash, with the original key resolving collisions
     */
    private static function path(string $key): string
    {
        return hash('sha256', $key, true) . $key;
    }

    /**
     * @param string $path Radix path for a point
     * @param int $depth Current byte in that path
     * @return int Branch slot, including the terminal slot of an exact key
     */
    private static function slot(string $path, int $depth): int
    {
        return isset($path[$depth]) ? ord($path[$depth]) : self::END_OF_KEY;
    }
}
