<?php

declare(strict_types=1);

namespace Hilos\Runtime\Snapshot;

use Hilos\Core\Exception\InvalidArgumentException;

/** A consumable allowance, shared by every consumer using this lane in a pass. */
final class RtWorkBudget
{
    public const int DEFAULT_STEPS = 128;
    public const int DEFAULT_BYTES = 65536;

    private int $usedSteps = 0;
    private int $usedBytes = 0;
    private bool $closed = false;

    /**
     * @param int $steps Structural allowance
     * @param int $bytes Logical byte allowance
     * @param ?self $shared Shared free allowance, supplied only by the pass owner
     * @throws InvalidArgumentException When an allowance is negative
     */
    public function __construct(private int $steps = self::DEFAULT_STEPS, private int $bytes = self::DEFAULT_BYTES, private ?self $shared = null)
    {
        if ($steps < 0 || $bytes < 0) {
            throw new InvalidArgumentException('RT work allowances cannot be negative');
        }
    }

    /**
     * Reserves before execution. A byte request may be split even inside one leaf.
     *
     * @param int $bytes Maximum bytes requested; zero means a structural step only
     * @return ?int Granted bytes, or null when this pass cannot advance
     * @throws InvalidArgumentException When a request is negative
     */
    public function take(int $bytes = 0): ?int
    {
        if ($bytes < 0) {
            throw new InvalidArgumentException('RT work requests cannot be negative');
        }
        if ($this->closed) {
            return null;
        }
        if ($this->steps === 0 && $this->shared !== null && $this->shared->steps > 0) {
            --$this->shared->steps;
            ++$this->steps;
        }
        if ($bytes > 0 && $this->bytes === 0 && $this->shared !== null) {
            $borrowed = min($bytes, $this->shared->bytes);
            $this->shared->bytes -= $borrowed;
            $this->bytes += $borrowed;
        }
        if ($this->steps === 0 || ($bytes > 0 && $this->bytes === 0)) {
            return null;
        }
        $granted = min($bytes, $this->bytes);
        --$this->steps;
        $this->bytes -= $granted;
        ++$this->usedSteps;
        $this->usedBytes += $granted;

        return $granted;
    }

    /**
     * Reserves a whole cursor step. Either exhausted limit defers the step to another pass.
     *
     * @param int $bytes Complete logical payload cost of the step
     * @return ?int Reserved bytes, or null without spending the allowance
     * @throws InvalidArgumentException When a request is negative
     */
    public function takeExact(int $bytes = 0): ?int
    {
        if ($bytes < 0) {
            throw new InvalidArgumentException('RT work requests cannot be negative');
        }
        $availableBytes = $this->bytes + ($this->shared?->bytes ?? 0);
        if ($this->closed || $availableBytes === 0 || $availableBytes < $bytes || $this->steps + ($this->shared?->steps ?? 0) === 0) {
            return null;
        }
        if ($this->shared !== null && $this->bytes < $bytes) {
            $this->shared->bytes -= $bytes - $this->bytes;
            $this->bytes = $bytes;
        }

        return $this->take($bytes);
    }

    /**
     * Returns the unvisited part of a scan's reservation immediately after that step.
     * The step remains spent even when it found its delimiter in the first byte.
     *
     * @param int $bytes Unvisited bytes from the immediately preceding reservation
     * @throws InvalidArgumentException When more bytes are returned than were reserved
     */
    public function refundUnusedBytes(int $bytes): void
    {
        if ($bytes < 0 || $bytes > $this->usedBytes) {
            throw new InvalidArgumentException('Cannot return bytes outside the work reservation');
        }
        $this->usedBytes -= $bytes;
        $this->bytes += $bytes;
    }

    /**
     * Closes this lane and makes only its unused share available for borrowing.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->shared !== null) {
            $this->shared->steps += $this->steps;
            $this->shared->bytes += $this->bytes;
        }
        $this->steps = 0;
        $this->bytes = 0;
    }

    /** @return int Steps still available from this lane and its shared allowance */
    public function availableSteps(): int
    {
        return $this->closed ? 0 : $this->steps + ($this->shared?->steps ?? 0);
    }

    /** @return int Bytes still available from this lane and its shared allowance */
    public function availableBytes(): int
    {
        return $this->closed ? 0 : $this->bytes + ($this->shared?->bytes ?? 0);
    }

    /** @return bool Whether a structural step can still run before either exact limit is reached */
    public function hasExactStep(): bool
    {
        return $this->availableSteps() > 0 && $this->availableBytes() > 0;
    }

    /** @return int Steps actually reserved in this lane */
    public function usedSteps(): int
    {
        return $this->usedSteps;
    }

    /** @return int Logical bytes actually reserved in this lane */
    public function usedBytes(): int
    {
        return $this->usedBytes;
    }
}
