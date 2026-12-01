<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Peer\Session\PeerPayloadSpan;

/** Ordinary wire lines interleaved with numbered runs. One directory entry covers a bounded block of lines. */
final class PeerMixedLines
{
    /** @var array<int, list<int|string>> A string is one line. An integer is run bytes, preceded by a negative count for a multi-frame run. */
    private array $blocks = [];
    /** @var array<int, array{int, int, int}> Numbered count, payload bytes and ordinary wire bytes before a block */
    private array $starts = [];
    private int $numbered = 0;
    private int $bytes = 0;
    private int $rawBytes = 0;
    public private(set) int $count = 0;
    private int $next = 0;
    private int $slot = 0;
    private int $before = 0;
    private int $payloadBytes = 0;

    /**
     * @param string $line Packed ordinary frame
     * @param int $numbered Numbered frames packed before the line
     * @param int $bytes Numbered payload bytes packed before the line
     */
    public function append(string $line, int $numbered, int $bytes): void
    {
        $block = intdiv($this->count, PeerPayloadSpan::BLOCK_FRAMES);
        $this->starts[$block] ??= [$this->numbered, $this->bytes, $this->rawBytes];
        $run = $numbered - $this->numbered;
        if ($run > 1) {
            $this->blocks[$block][] = -$run;
        }
        if ($run > 0) {
            $this->blocks[$block][] = $bytes - $this->bytes;
        }
        $this->blocks[$block][] = $line;
        $this->numbered = $numbered;
        $this->bytes = $bytes;
        $this->rawBytes += strlen($line) + 1;
        ++$this->count;
    }

    /**
     * @param ?int $refused First refused numbered offset
     * @return array{int, int, int, int} Allowed lines, preceding numbered frames and bytes, and their ordinary wire bytes
     */
    public function boundary(?int $refused): array
    {
        if ($refused === null || $this->numbered <= $refused) {
            return [$this->count, $this->numbered, $this->bytes, $this->rawBytes];
        }
        $low = 0;
        $high = count($this->starts);
        while ($low + 1 < $high) {
            $middle = $low + intdiv($high - $low, 2);
            if ($this->starts[$middle][0] <= $refused) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }
        [$before, $bytes, $raw] = $this->starts[$low];
        $lines = $low * PeerPayloadSpan::BLOCK_FRAMES;
        $block = $this->blocks[$low];
        $slots = count($block);
        for ($slot = 0; $slot < $slots; ++$slot) {
            $entry = $block[$slot];
            if (is_string($entry)) {
                ++$lines;
                $raw += strlen($entry) + 1;
                continue;
            }
            $frames = $entry < 0 ? -$entry : 1;
            if ($before + $frames > $refused) {
                break;
            }
            $before += $frames;
            $bytes += $entry < 0 ? $block[++$slot] : $entry;
        }
        return [$lines, $before, $bytes, $raw];
    }

    /** @return array{int, int, string} Positions and payload bytes before the next ordinary line, and that line */
    public function peek(): array
    {
        $block = intdiv($this->next, PeerPayloadSpan::BLOCK_FRAMES);
        $value = $this->blocks[$block][$this->slot];
        if (is_int($value)) {
            $this->before += $value < 0 ? -$value : 1;
            if ($value < 0) {
                $value = $this->blocks[$block][++$this->slot];
            }
            $this->payloadBytes += $value;
            ++$this->slot;
        }
        return [$this->before, $this->payloadBytes, $this->blocks[$block][$this->slot]];
    }

    /** One ordinary line moved to its physical FIFO entry. */
    public function consume(): void
    {
        $block = intdiv($this->next, PeerPayloadSpan::BLOCK_FRAMES);
        unset($this->blocks[$block][$this->slot++]);
        ++$this->next;
        if ($this->next === $this->count || $this->next % PeerPayloadSpan::BLOCK_FRAMES === 0) {
            unset($this->blocks[$block], $this->starts[$block]);
            $this->slot = 0;
        }
    }

    /** @return bool Whether any input block still has to be released */
    public function hasBlocks(): bool
    {
        return $this->blocks !== [];
    }

    /** @return bool Whether any block still retains data after one bounded discard */
    public function discardBlock(): bool
    {
        $block = array_key_last($this->blocks);
        if ($block !== null) {
            unset($this->blocks[$block], $this->starts[$block]);
        }
        return $this->blocks !== [];
    }
}
