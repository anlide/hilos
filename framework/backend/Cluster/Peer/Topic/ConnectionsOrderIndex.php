<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Generator;

/** Ordered, copy-on-write index whose updated path contains only bounded arrays. */
final class ConnectionsOrderIndex
{
    private const int BITS_PER_BRANCH = 6;
    private const int BRANCH_MASK = (1 << self::BITS_PER_BRANCH) - 1;
    private const int LAST_KEY_BIT = PHP_INT_SIZE * 8 - 1;
    private const int ROOT_SHIFT = self::LAST_KEY_BIT - self::LAST_KEY_BIT % self::BITS_PER_BRANCH;

    /** @var array<int, array|ConnectionsOrder> Indexed branches in numeric order */
    private array $root = [];
    public private(set) int $reassessments = 0;

    /**
     * @param int $id Publisher's order number
     * @return ?ConnectionsOrder Outstanding order with that number
     */
    public function get(int $id): ?ConnectionsOrder
    {
        $branch = $this->root;
        for ($shift = self::ROOT_SHIFT; $shift > 0; $shift -= self::BITS_PER_BRANCH) {
            $branch = $branch[($id >> $shift) & self::BRANCH_MASK] ?? null;
            if ($branch === null) {
                return null;
            }
        }
        return $branch[$id & self::BRANCH_MASK] ?? null;
    }

    /**
     * @param int $id Publisher's order number
     * @param ?ConnectionsOrder $order Canonical order, or null to withdraw it
     */
    public function replace(int $id, ?ConnectionsOrder $order): void
    {
        $old = $this->get($id);
        if ($old === $order) {
            return;
        }
        $this->reassessments += (int)($order?->kind->requiresAfterWrites() ?? false) - (int)($old?->kind->requiresAfterWrites() ?? false);
        self::put($this->root, self::ROOT_SHIFT, $id, $order);
    }

    /** @param ConnectionsOrder $order Previously resolved order still present in this index */
    public function remove(ConnectionsOrder $order): void
    {
        $this->reassessments -= (int)$order->kind->requiresAfterWrites();
        self::put($this->root, self::ROOT_SHIFT, $order->id, null);
    }

    /** @return ?int Latest open number, absent in an empty index */
    public function lastId(): ?int
    {
        $branch = $this->root;
        while (is_array($branch)) {
            $key = array_key_last($branch);
            if ($key === null) {
                return null;
            }
            $branch = $branch[$key];
        }
        return $branch->id;
    }

    /** @return Generator<int, ConnectionsOrder> Open orders in publisher-issued order */
    public function orders(): Generator
    {
        yield from self::walk($this->root);
    }

    /**
     * @param array<int, array|ConnectionsOrder> $branch Current node on the updated path
     * @param int $shift Offset of this branch's key bits
     * @param int $id Publisher's order number
     * @param ?ConnectionsOrder $order Canonical order, or null to withdraw it
     */
    private static function put(array &$branch, int $shift, int $id, ?ConnectionsOrder $order): void
    {
        $slot = ($id >> $shift) & self::BRANCH_MASK;
        if ($shift > 0) {
            $child = $branch[$slot] ?? [];
            self::put($child, $shift - self::BITS_PER_BRANCH, $id, $order);
            if ($child === []) {
                unset($branch[$slot]);
                return;
            }
            $branch[$slot] = $child;
        } elseif ($order === null) {
            unset($branch[$slot]);
            return;
        } else {
            $branch[$slot] = $order;
        }
        ksort($branch);
    }

    /**
     * @param array<int, array|ConnectionsOrder> $branch One bounded index branch
     * @return Generator<int, ConnectionsOrder> Ordered original leaves
     */
    private static function walk(array $branch): Generator
    {
        foreach ($branch as $entry) {
            if ($entry instanceof ConnectionsOrder) {
                yield $entry->id => $entry;
            } else {
                yield from self::walk($entry);
            }
        }
    }
}
