<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;

/** @internal A loss's original collection membership and row admissions. */
final class RtReplicaCohortRead
{
    private ?string $routerNode = null;

    /** @var array<string, true> Collection readiness released on the source FIFO */
    private array $releasedCopies = [];

    /**
     * @param ?RtMetadataRead<true> $collections Original nonempty collections of the replica origin
     * @param ?RtMetadataRead<array{string, string}> $rows Original rows of those collections
     */
    public function __construct(private readonly ?RtMetadataRead $collections = null, private ?RtMetadataRead $rows = null)
    {
    }

    /** @param string $node Router row covered by the exact peer's identity */
    public function includeRouterRow(string $node): void
    {
        $this->routerNode = $node;
    }

    /**
     * @param string $collection Collection to check against original membership
     * @return bool Whether the origin held rows in this collection at the loss
     */
    public function contains(string $collection): bool
    {
        return ($this->routerNode !== null && $collection === StateHilosClusterNode::RT_COLLECTION)
            || $this->collections?->value($collection) !== null;
    }

    /**
     * @param string $collection Transferable RT collection
     * @return bool Whether its first copy still owes this departure a release
     */
    public function holdsCopy(string $collection): bool
    {
        return !isset($this->releasedCopies[$collection]) && $this->contains($collection);
    }

    /** @param string $collection Copy whose original visits have settled */
    public function releaseCopy(string $collection): void
    {
        $this->releasedCopies[$collection] = true;
    }

    /** Retires the release cursor after the gate has removed this departure. */
    public function releaseCopies(): void
    {
        RtNativeRetirement::detach($this->releasedCopies);
    }

    /** @return Generator<int, ?string> One original collection position per step */
    public function collections(): Generator
    {
        if ($this->collections !== null) {
            foreach ($this->collections->entries() as $entry) {
                yield $entry[0] ?? null;
            }
        }
        if ($this->routerNode !== null && $this->collections?->value(StateHilosClusterNode::RT_COLLECTION) === null) {
            yield StateHilosClusterNode::RT_COLLECTION;
        }
    }

    /** @return Generator<int, array{string, string}|null> One original row position per step */
    public function rows(): Generator
    {
        if ($this->rows !== null) {
            foreach ($this->rows->entries() as $entry) {
                $row = $entry[1] ?? null;
                yield $this->routerNode !== null && ($row[0] ?? null) === StateHilosClusterNode::RT_COLLECTION ? null : $row;
            }
        }
        if ($this->routerNode !== null) {
            yield [StateHilosClusterNode::RT_COLLECTION, $this->routerNode];
        }
    }

    /** Gives up row history once batches and handover promises have been prepared. */
    public function releaseRows(): void
    {
        $this->rows = null;
    }
}
