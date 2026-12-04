<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\PeerCleanup;

/** Process-local placement evidence. Only live leaves contribute to the height of a lookup or edit. */
final class PlacementProofMap
{
    private ?PlacementProofNode $root = null;

    /** @return bool Whether all entries have left this generation */
    public function isEmpty(): bool
    {
        return $this->root === null;
    }

    /**
     * @param string $key Exact address or admission key
     * @return ?object Live value registered under that key
     */
    public function get(string $key): ?object
    {
        $node = $this->root;
        while ($node?->left !== null) {
            $node = strcmp($node->left->last, $key) < 0 ? $node->right : $node->left;
        }
        return $node?->last === $key ? $node->value : null;
    }

    /**
     * @param string $key Last visited key
     * @return ?string First live key strictly beyond the cursor
     */
    public function successor(string $key): ?string
    {
        $node = $this->root;
        if ($node === null || strcmp($node->last, $key) <= 0) {
            return null;
        }
        while ($node->left !== null) {
            $node = strcmp($node->left->last, $key) <= 0 ? $node->right : $node->left;
        }
        return $node->last;
    }

    /**
     * @param string $key Exact membership key
     * @param ?object $value Replacement value, or null to remove that one registration
     */
    public function set(string $key, ?object $value): void
    {
        if ($this->root !== null) {
            $this->root = $this->root->replace($key, $value);
        } elseif ($value !== null) {
            $this->root = PlacementProofNode::leaf($key, $value);
        }
    }

    /**
     * @param PeerCleanup $cleanup Independent owner of each detached branch until its final release
     * @param ?string $from Inclusive lower bound, absent for the whole prefix
     * @param ?string $until Exclusive upper bound, absent through the end
     * @param ?Closure(object): void $release Transfers nested indexes when their address leaf is visited
     */
    public function retire(PeerCleanup $cleanup, ?string $from = null, ?string $until = null, ?Closure $release = null): void
    {
        $removed = $this->root;
        $before = $after = null;
        if ($from !== null && $removed !== null) {
            [$before, $removed] = $removed->split($from);
        }
        if ($until !== null && $removed !== null) {
            [$removed, $after] = $removed->split($until);
        }
        $this->root = PlacementProofNode::join($before, $after);
        $removed?->retire($cleanup, $release);
    }
}
