<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Generator;

/**
 * Indexed, immutable sequence of packed payloads. Each branch summarizes its two children in frames and bytes.
 * Joining and cutting copy only the paths to the boundary. Tree height is bounded by the width of a session position.
 */
final class PeerPayloadSpan
{
    /** Maximum original payload references released by dropping one leaf. */
    public const int BLOCK_FRAMES = 64;

    /** Largest leaf, used to release large retired payloads as capacity is reused. */
    public readonly int $largestBlockBytes;
    private ?PeerPayloadBlocks $blocks = null;
    private int $firstBlock = 0;
    private int $blockCount = 0;
    public private(set) ?self $left {
        get {
            $this->expand();
            return $this->left;
        }
    }
    public private(set) ?self $right {
        get {
            $this->expand();
            return $this->right;
        }
    }
    private int $largestPayloadBytes;
    public readonly PeerFrameIndex $frameIndex;

    /**
     * @param int $frames Total positions
     * @param int $bytes Total payload bytes
     * @param int $height AVL height, zero for a leaf
     * @param list<string|PeerMarkedPayload> $payloads Consecutive payloads in a leaf
     * @param ?self $left Earlier span of a branch
     * @param ?self $right Later span of a branch
     * @param ?int $blockMaximum Precomputed largest block of a deferred branch
     * @param ?PeerFrameIndex $frameIndex Independent position metadata of a leaf or deferred branch
     */
    private function __construct(
        public readonly int $frames,
        public readonly int $bytes,
        private int $height,
        private array $payloads,
        ?self $left = null,
        ?self $right = null,
        ?int $blockMaximum = null,
        ?PeerFrameIndex $frameIndex = null,
    ) {
        $this->frameIndex = $frameIndex ?? ($left === null
            ? PeerFrameIndex::uniform($frames, null)
            : PeerFrameIndex::join($left->frameIndex, $right->frameIndex));
        $this->left = $left;
        $this->right = $right;
        $this->largestBlockBytes = $blockMaximum ?? ($left === null ? $bytes : max($left->largestBlockBytes, $right->largestBlockBytes));
        $largest = 0;
        foreach ($payloads as $payload) {
            $largest = max($largest, PeerMarkedPayload::length($payload));
        }
        $this->largestPayloadBytes = $left === null ? $largest : max($left->largestPayloadBytes, $right->largestPayloadBytes);
    }

    /**
     * @param PeerPayloadBlocks $blocks Indexed source still owning these blocks
     * @param int $first Block offset
     * @param int $count Number of blocks in this branch
     * @param int $frames Numbered positions
     * @param int $bytes Total payload bytes
     * @param int $blockMaximum Exact largest leaf for prioritized reclamation
     * @param int $payloadBound Upper bound for pruning oversized frame searches
     * @param PeerFrameIndex $frameIndex Frozen types covering this block interval
     * @return self Balanced branch whose children are needed only once a cursor reaches them
     */
    public static function deferred(
        PeerPayloadBlocks $blocks, int $first, int $count, int $frames, int $bytes, int $blockMaximum, int $payloadBound,
        PeerFrameIndex $frameIndex,
    ): self {
        $span = new self($frames, $bytes, strlen(decbin($count - 1)), [], blockMaximum: $blockMaximum, frameIndex: $frameIndex);
        $span->blocks = $blocks;
        $span->firstBlock = $first;
        $span->blockCount = $count;
        $span->largestPayloadBytes = $payloadBound;
        return $span;
    }

    /** Transfer the block interval to two children exactly once, also when readers share the branch. */
    private function expand(): void
    {
        if ($this->blocks !== null) {
            $left = intdiv($this->blockCount, 2);
            [$firstTypes, $lastTypes] = $this->frameIndex->split($left * self::BLOCK_FRAMES);
            $this->left = $this->blocks->range($this->firstBlock, $left, $firstTypes);
            $this->right = $this->blocks->range($this->firstBlock + $left, $this->blockCount - $left, $lastTypes);
            $this->blocks = null;
        }
    }

    /**
     * @param string|PeerMarkedPayload $payload One original packed frame
     * @param string|PeerFrameReply|null $slot Packed type or compact reply of a numbered peer DTO
     * @param bool $freezeTransport Local freeze work belonging to this position
     * @return self Single-position leaf
     */
    public static function single(string|PeerMarkedPayload $payload, string|PeerFrameReply|null $slot = null, bool $freezeTransport = false): self
    {
        return new self(1, PeerMarkedPayload::length($payload), 0, [$payload], frameIndex: PeerFrameIndex::uniform(1, $slot, $freezeTransport));
    }

    /**
     * @param list<string> $payloads One leaf of at most BLOCK_FRAMES positions
     * @param int $bytes Sum of their original sizes
     * @param ?PeerFrameIndex $frameIndex Corresponding types from the producer
     * @return self Leaf sealed by the producer
     */
    public static function block(array $payloads, int $bytes, ?PeerFrameIndex $frameIndex = null): self
    {
        return new self(count($payloads), $bytes, 0, $payloads, frameIndex: $frameIndex);
    }

    /**
     * @param ?self $left Earlier positions
     * @param ?self $right Later positions
     * @return ?self Joined, height-balanced sequence
     */
    public static function join(?self $left, ?self $right): ?self
    {
        if ($left === null || $right === null) {
            return $left ?? $right;
        }
        if ($left->height > $right->height + 1) {
            return self::balance($left->left, self::join($left->right, $right));
        }
        if ($right->height > $left->height + 1) {
            return self::balance(self::join($left, $right->left), $right->right);
        }
        // A freeze position stays a single release unit, including in a mixed replay suffix.
        if ($left->height === 0 && $right->height === 0 && $left->frames + $right->frames <= self::BLOCK_FRAMES
            && !$left->frameIndex->hasFreezeWork && !$right->frameIndex->hasFreezeWork) {
            return new self(
                $left->frames + $right->frames, $left->bytes + $right->bytes, 0, [...$left->payloads, ...$right->payloads],
                frameIndex: PeerFrameIndex::join($left->frameIndex, $right->frameIndex),
            );
        }
        return self::branch($left, $right);
    }

    /**
     * @param self $left Earlier child
     * @param self $right Later child
     * @return self Branch whose children's heights differ by at most one
     */
    private static function balance(self $left, self $right): self
    {
        if ($left->height > $right->height + 1) {
            if ($left->right->height > $left->left->height) {
                return self::branch(self::branch($left->left, $left->right->left), self::branch($left->right->right, $right));
            }
            return self::branch($left->left, self::branch($left->right, $right));
        }
        if ($right->height > $left->height + 1) {
            if ($right->left->height > $right->right->height) {
                return self::branch(self::branch($left, $right->left->left), self::branch($right->left->right, $right->right));
            }
            return self::branch(self::branch($left, $right->left), $right->right);
        }
        return self::branch($left, $right);
    }

    /**
     * @param self $left Earlier child
     * @param self $right Later child
     * @return self Parent of the given spans
     */
    private static function branch(self $left, self $right): self
    {
        return new self($left->frames + $right->frames, $left->bytes + $right->bytes, max($left->height, $right->height) + 1, [], $left, $right);
    }

    /**
     * @param int $index Zero-based position
     * @return string Original payload for consumers of the serialized form
     */
    public function payload(int $index): string
    {
        $payload = $this->retainedPayload($index);
        return $payload instanceof PeerMarkedPayload ? $payload->line() : $payload;
    }

    /**
     * @param int $index Zero-based position
     * @param ?PeerFrameReply $reply Receives the application outcome of this position when present
     * @return string|PeerMarkedPayload Original storage at this position
     */
    public function retainedPayload(int $index, ?PeerFrameReply &$reply = null): string|PeerMarkedPayload
    {
        if ($this->left === null) {
            $slot = $this->frameIndex->slot($index);
            $reply = $slot instanceof PeerFrameReply ? $slot : null;
            return $this->payloads[$index];
        }
        return $index < $this->left->frames
            ? $this->left->retainedPayload($index, $reply) : $this->right->retainedPayload($index - $this->left->frames, $reply);
    }

    /**
     * @param int $index Position within the span
     * @return ?int Length of a freeze payload, without materializing its wire envelope
     */
    public function freezePayloadBytes(int $index): ?int
    {
        if (!$this->frameIndex->hasFreezeWork) {
            return null;
        }
        if ($this->left === null) {
            return $this->frameIndex->isFreezePosition($index) ? PeerMarkedPayload::length($this->payloads[$index]) : null;
        }
        return $index < $this->left->frames
            ? $this->left->freezePayloadBytes($index) : $this->right->freezePayloadBytes($index - $this->left->frames);
    }

    /**
     * @param int $threshold Smallest candidate payload size
     * @param int $count Admitted prefix length
     * @param int $offset First index of this subtree
     * @return Generator<int, int> Index and byte size of each candidate in the prefix
     */
    public function largePayloads(int $threshold, int $count, int $offset = 0): Generator
    {
        if ($count <= 0 || $this->largestPayloadBytes < $threshold) {
            return;
        }
        if ($this->left !== null) {
            yield from $this->left->largePayloads($threshold, $count, $offset);
            yield from $this->right->largePayloads($threshold, $count - $this->left->frames, $offset + $this->left->frames);
            return;
        }
        for ($index = 0; $index < min($count, $this->frames); ++$index) {
            $size = PeerMarkedPayload::length($this->payloads[$index]);
            if ($size >= $threshold) {
                yield $offset + $index => $size;
            }
        }
    }

    /**
     * @param int $capacity Available payload bytes
     * @return int Number of consecutive positions that fit, including zero-length frames
     */
    public function fitting(int $capacity): int
    {
        if ($this->bytes <= $capacity) {
            return $this->frames;
        }
        if ($this->left !== null) {
            return $this->left->bytes > $capacity
                ? $this->left->fitting($capacity)
                : $this->left->frames + $this->right->fitting($capacity - $this->left->bytes);
        }
        foreach ($this->payloads as $index => $payload) {
            $capacity -= PeerMarkedPayload::length($payload);
            if ($capacity < 0) {
                return $index;
            }
        }
        return $this->frames;
    }

    /**
     * @param int $frames Number of leading positions
     * @return int Their total payload bytes
     */
    public function prefixBytes(int $frames): int
    {
        if ($frames === $this->frames) {
            return $this->bytes;
        }
        if ($this->left !== null) {
            return $frames <= $this->left->frames
                ? $this->left->prefixBytes($frames)
                : $this->left->bytes + $this->right->prefixBytes($frames - $this->left->frames);
        }
        $bytes = 0;
        for ($i = 0; $i < $frames; ++$i) {
            $bytes += PeerMarkedPayload::length($this->payloads[$i]);
        }
        return $bytes;
    }

    /**
     * @param int $frames Number of positions to remove from the front
     * @return array{?self, ?self} Prefix and suffix sharing the unchanged subtrees
     */
    public function split(int $frames): array
    {
        if ($frames === 0 || $frames === $this->frames) {
            return $frames === 0 ? [null, $this] : [$this, null];
        }
        if ($this->left === null) {
            $bytes = $this->prefixBytes($frames);
            [$firstTypes, $lastTypes] = $this->frameIndex->split($frames);
            return [
                new self($frames, $bytes, 0, array_slice($this->payloads, 0, $frames), frameIndex: $firstTypes),
                new self($this->frames - $frames, $this->bytes - $bytes, 0, array_slice($this->payloads, $frames), frameIndex: $lastTypes),
            ];
        }
        if ($frames <= $this->left->frames) {
            [$prefix, $rest] = $this->left->split($frames);
            return [$prefix, self::join($rest, $this->right)];
        }
        [$prefix, $rest] = $this->right->split($frames - $this->left->frames);
        return [self::join($this->left, $prefix), $rest];
    }
}
