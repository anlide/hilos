<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Generator;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Runtime\Snapshot\RtWorkBudget;

/** A bounded JSON scan may encounter a delimiter before spending its byte reservation. */
final class FreezeJsonScan
{
    public int $unusedBytes = 0;

    /** @param int $bytes Maximum raw bytes remaining in the current part */
    public function __construct(public readonly int $bytes)
    {
    }

    /**
     * @param RtWorkBudget $budget Current dispatch allowance
     * @param self|int|null $step Scan allowance or exact operation cost
     * @return ?int Bytes reserved before the cursor runs
     * @throws InvalidArgumentException When a cursor reports a negative cost
     */
    public static function reserve(RtWorkBudget $budget, self|int|null $step): ?int
    {
        return $step instanceof self ? $budget->take($step->bytes) : $budget->takeExact($step ?? 0);
    }

    /**
     * @param Generator<int, self|int|null> $cursor Work suspended before the reserved operation
     * @param RtWorkBudget $budget Current dispatch allowance
     * @param self|int|null $step Reserved operation
     * @param int $granted Bytes reserved to execute the operation
     * @throws InvalidArgumentException When a scan returns bytes outside its reservation
     */
    public static function resume(Generator $cursor, RtWorkBudget $budget, self|int|null $step, int $granted): void
    {
        if ($step instanceof self) {
            $step->unusedBytes = $granted;
        }
        try {
            $cursor->send($granted);
        } finally {
            if ($step instanceof self) {
                $budget->refundUnusedBytes($step->unusedBytes);
            }
        }
    }
}
