<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Generator;

/**
 * Builds the policy's stable SORT_REGULAR order in steps. Mixed numeric and textual ids can
 * compare non-transitively in PHP, so the partition order must match sort(), as well as the
 * comparison. Refusal lists use the same walk with a string comparison.
 */
final class PlacementNodeOrder
{
    /** Size of a partition that PHP sorts by insertion. */
    private const int SMALL_PARTITION = 16;

    /** Partition size at which PHP chooses its pivot from five entries. */
    private const int WIDE_SAMPLE = 1024;

    /**
     * @param list<int|string> $ids Candidate keys in registry order
     * @param bool $lexical Whether to compare their textual forms for diagnostics
     * @param ?Closure(array&): void $retire Disposal of an abandoned drain partition
     */
    public function __construct(
        private readonly array $ids, private readonly bool $lexical = false, private readonly ?Closure $retire = null,
    ) {
    }

    /** @return Generator<int, null, void, list<int>> Original positions in placement order */
    public function prepare(): Generator
    {
        $positions = [];
        try {
            foreach ($this->ids as $position => $nodeId) {
                yield;
                $positions[] = $position;
            }
            yield from $this->partition($positions, 0, count($positions));

            $result = $positions;
            $positions = [];
            return $result;
        } finally {
            ($this->retire)?->__invoke($positions);
        }
    }

    /**
     * @param list<int> $positions Positions being rearranged in place
     * @param int $first Start of the partition
     * @param int $end Exclusive upper bound
     * @return Generator<int, null, void, void> Paid partition visits and bounded leaf sorts
     */
    private function partition(array &$positions, int $first, int $end): Generator
    {
        while (($size = $end - $first) > self::SMALL_PARTITION) {
            yield;
            $middle = $first + intdiv($size, 2);
            $last = $end - 1;
            $quarter = intdiv($size, 4);
            $sample = $size < self::WIDE_SAMPLE ? [$first, $middle, $last]
                : [$first, $first + $quarter, $middle, $middle + $quarter, $last];
            $values = [];
            foreach ($sample as $slot) {
                $values[] = $positions[$slot];
            }
            usort($values, $this->compare(...));
            foreach ($sample as $index => $slot) {
                $positions[$slot] = $values[$index];
            }

            $pivotSlot = $first + 1;
            $pivot = $positions[$middle];
            $positions[$middle] = $positions[$pivotSlot];
            $positions[$pivotSlot] = $pivot;
            $left = $pivotSlot + 1;
            $right = $last;
            while ($left < $right) {
                yield;
                while ($this->compare($pivot, $positions[$left]) > 0) {
                    if (++$left === $right) {
                        break 2;
                    }
                    yield;
                }
                while (--$right > $left) {
                    yield;
                    if ($this->compare($positions[$right], $pivot) <= 0) {
                        break;
                    }
                }
                if ($left === $right) {
                    break;
                }
                [$positions[$left], $positions[$right]] = [$positions[$right], $positions[$left]];
                ++$left;
            }
            $positions[$pivotSlot] = $positions[$left - 1];
            $positions[$left - 1] = $pivot;

            // Recurse into the smaller partition so retained stack depth is logarithmic.
            if ($left - 1 - $first < $end - $left) {
                yield from $this->partition($positions, $first, $left - 1);
                $first = $left;
            } else {
                yield from $this->partition($positions, $left, $end);
                $end = $left - 1;
            }
        }
        if ($size > 1) {
            yield;
            $values = array_slice($positions, $first, $size);
            usort($values, $this->compare(...));
            foreach ($values as $index => $position) {
                $positions[$first + $index] = $position;
            }
        }
    }

    /**
     * @param int $left Original position of one id
     * @param int $right Original position of the other id
     * @return int Stable PHP ordering of the two positions
     */
    private function compare(int $left, int $right): int
    {
        $order = $this->lexical
            ? strcmp((string)$this->ids[$left], (string)$this->ids[$right])
            : $this->ids[$left] <=> $this->ids[$right];

        return $order === 0 ? $left <=> $right : $order;
    }
}
