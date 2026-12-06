<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use Hilos\Runtime\Snapshot\RtWork;

/** @internal A read of physical marks and logical replica loss at one original cut. */
final readonly class RtStalenessRead
{
    /**
     * @param ?RtMetadataRead<float> $marks Original physical marks
     * @param ?RtMetadataRead<RtReplicaLossEpoch> $replicas Original row freshness episodes
     * @param int $throughLoss Last loss visible at this cut
     */
    public function __construct(
        private ?RtMetadataRead $marks,
        private ?RtMetadataRead $replicas,
        private int $throughLoss,
    ) {
    }

    /**
     * @param string $id Exact row id
     * @return ?float Original mark by id, or null when the row was fresh
     */
    public function since(string $id): ?float
    {
        return $this->sinceAt($id, $this->throughLoss);
    }

    /**
     * @param string $id Exact row id
     * @param int $throughLoss Last loss visible to a process checkpoint preceding this collection capture
     * @return ?float Original effective moment
     */
    public function sinceAt(string $id, int $throughLoss): ?float
    {
        $physical = $this->marks?->value($id);
        $logical = $this->replicas?->value($id)?->since($throughLoss);
        return $physical === null ? $logical : min($physical, $logical ?? $physical);
    }

    /**
     * @param callable(string, float): void $accept Destination of each original mark
     * @return Generator<int, RtWork, int, void> One physical mark or logical candidate per step
     */
    public function visit(callable $accept): Generator
    {
        if ($this->marks !== null) {
            foreach ($this->marks->entries() as $entry) {
                yield new RtWork();
                if ($entry !== null) {
                    $accept($entry[0], $this->since($entry[0]));
                }
            }
        }
        if ($this->replicas !== null) {
            foreach ($this->replicas->entries() as $entry) {
                yield new RtWork();
                if ($entry !== null && $this->marks?->value($entry[0]) === null) {
                    $since = $entry[1]->since($this->throughLoss);
                    if ($since !== null) {
                        $accept($entry[0], $since);
                    }
                }
            }
        }
    }
}
