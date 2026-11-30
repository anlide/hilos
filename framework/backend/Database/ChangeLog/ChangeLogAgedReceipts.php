<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use IteratorAggregate;
use Traversable;

/**
 * Aged journal receipts in the order the test request named them.
 *
 * @implements IteratorAggregate<int, ChangeLogAgedReceipt>
 */
final readonly class ChangeLogAgedReceipts implements IteratorAggregate
{
    /**
     * @param list<ChangeLogAgedReceipt> $receipts Aged receipts in request order
     */
    private function __construct(private array $receipts)
    {
    }

    /**
     * @param list<ChangeLogAgedReceipt> $receipts Aged receipts in request order; empty yields an empty collection
     * @return self Collection of those receipts, preserving order
     */
    public static function fromArray(array $receipts): self
    {
        return new self($receipts);
    }

    /** @return Traversable<int, ChangeLogAgedReceipt> Walk in request order */
    public function getIterator(): Traversable
    {
        yield from $this->receipts;
    }

    /** @return list<ChangeLogAgedReceipt> Explicit array conversion in request order */
    public function toArray(): array
    {
        return $this->receipts;
    }
}
