<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** @internal Packed input from a mandatory serialization pass. Only paths visited after admission become span nodes. */
final class PeerPayloadBlocks
{
    /** @var array<int, list<string>> Sealed or accumulating blocks, removed when a leaf takes ownership */
    private array $blocks = [];
    /** @var array<int, int> Payload offset at the start of each block */
    private array $offsets = [];
    /** @var array<int, int> Final byte offset of each sealed block */
    private array $ends = [];
    /** @var array<int, int> Largest block in the aligned interval ending here (a Fenwick index) */
    private array $maxima = [];
    private int $bytes = 0;
    private int $frames = 0;
    private int $largestPayload = 0;

    /** @param string $payload Frame from the producer's packing pass */
    public function append(string $payload): void
    {
        $block = intdiv($this->frames, PeerPayloadSpan::BLOCK_FRAMES);
        $this->offsets[$block] ??= $this->bytes;
        $this->blocks[$block][] = $payload;
        ++$this->frames;
        $size = strlen($payload);
        $this->bytes += $size;
        $this->largestPayload = max($this->largestPayload, $size);
        if ($this->frames % PeerPayloadSpan::BLOCK_FRAMES === 0) {
            $this->seal($block);
        }
    }

    /** @param int $block Last completed block, with the previous intervals already summarized */
    private function seal(int $block): void
    {
        $end = $block + 1;
        $start = $end - ($end & -$end);
        $maximum = $this->bytes - $this->offsets[$block];
        for ($index = $block; $index > $start; $index -= $index & -$index) {
            $maximum = max($maximum, $this->maxima[$index - 1]);
        }
        $this->maxima[$block] = $maximum;
        $this->ends[$block] = $this->bytes;
    }

    /** @return ?PeerPayloadSpan One frozen root over all blocks; the producer gives up this builder */
    public function freeze(): ?PeerPayloadSpan
    {
        if ($this->frames === 0) {
            return null;
        }
        $count = count($this->blocks);
        if ($this->frames % PeerPayloadSpan::BLOCK_FRAMES !== 0) {
            $this->seal($count - 1);
        }
        return $this->range(0, $count);
    }

    /**
     * @param int $first First block still held by this branch
     * @param int $count Number of contiguous blocks
     * @return PeerPayloadSpan A bounded leaf or the summary needed to split a deferred branch
     */
    public function range(int $first, int $count): PeerPayloadSpan
    {
        $end = $first + $count;
        $bytes = $this->ends[$end - 1] - $this->offsets[$first];
        if ($count === 1) {
            $leaf = PeerPayloadSpan::block($this->blocks[$first], $bytes);
            unset($this->blocks[$first], $this->maxima[$first], $this->offsets[$first], $this->ends[$first]);
            return $leaf;
        }
        $maximum = 0;
        for ($index = $end; $index > $first;) {
            $previous = $index - ($index & -$index);
            if ($previous >= $first) {
                $maximum = max($maximum, $this->maxima[$index - 1]);
                $index = $previous;
            } else {
                $maximum = max($maximum, $this->ends[$index - 1] - $this->offsets[$index - 1]);
                --$index;
            }
        }
        $frames = min($this->frames, $end * PeerPayloadSpan::BLOCK_FRAMES) - $first * PeerPayloadSpan::BLOCK_FRAMES;
        return PeerPayloadSpan::deferred($this, $first, $count, $frames, $bytes, $maximum, min($bytes, $this->largestPayload));
    }
}
