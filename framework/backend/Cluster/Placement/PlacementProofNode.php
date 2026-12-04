<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\PeerCleanup;

/** A leaf pairs its exact key with its proof. Branches index the last key on each side. */
final readonly class PlacementProofNode
{
    /**
     * @param string $last Greatest key under this node, in binary string order
     * @param ?object $value Exact leaf value
     * @param int $height AVL height, one at a leaf
     * @param ?self $left Lower keys of a branch
     * @param ?self $right Higher keys of a branch
     */
    private function __construct(
        public string $last, public ?object $value, public int $height, public ?self $left = null, public ?self $right = null,
    ) {
    }

    /**
     * @param string $key Exact placement index key
     * @param object $value Live membership or coverage at that key
     * @return self Single paired entry
     */
    public static function leaf(string $key, object $value): self
    {
        return new self($key, $value, 1);
    }

    /**
     * @param ?self $left Lower ordered AVL tree
     * @param ?self $right Higher ordered AVL tree
     * @return ?self Balanced concatenation, sharing the branches off the joining path
     */
    public static function join(?self $left, ?self $right): ?self
    {
        if ($left === null || $right === null) {
            return $left ?? $right;
        }
        if ($left->height > $right->height + 1) {
            return self::balance($left->left, self::join($left->right, $right));
        }
        if ($right->height > $left->height + 1) {
            return self::balance(self::join($left, $right->left), $right->right);
        }
        return self::branch($left, $right);
    }

    /**
     * @param string $key Exact admission or address
     * @param ?object $value New membership, absent to retire that key
     * @return ?self Balanced result after editing one path
     */
    public function replace(string $key, ?object $value): ?self
    {
        if ($this->left === null) {
            $order = strcmp($key, $this->last);
            if ($order === 0) {
                return $value === null ? null : self::leaf($key, $value);
            }
            if ($value === null) {
                return $this;
            }
            $entry = self::leaf($key, $value);
            return $order < 0 ? self::branch($entry, $this) : self::branch($this, $entry);
        }
        if (strcmp($key, $this->left->last) <= 0) {
            return self::join($this->left->replace($key, $value), $this->right);
        }
        return self::join($this->left, $this->right->replace($key, $value));
    }

    /**
     * @param string $cut First possible key of the upper tree
     * @return array{?self, ?self} Keys strictly below the cut and keys at or above it
     */
    public function split(string $cut): array
    {
        if (strcmp($this->last, $cut) < 0) {
            return [$this, null];
        }
        if ($this->left === null) {
            return [null, $this];
        }
        if (strcmp($this->left->last, $cut) < 0) {
            [$before, $after] = $this->right->split($cut);
            return [self::join($this->left, $before), $after];
        }
        [$before, $after] = $this->left->split($cut);
        return [$before, self::join($after, $this->right)];
    }

    /**
     * @param PeerCleanup $cleanup Master queue which owns each child before the parent is released
     * @param ?Closure(object): void $release Transfers any nested ownership at a leaf
     */
    public function retire(PeerCleanup $cleanup, ?Closure $release): void
    {
        $cleanup->discard(function () use ($cleanup, $release): bool {
            if ($this->left !== null) {
                $this->left->retire($cleanup, $release);
                $this->right->retire($cleanup, $release);
            } else {
                $release?->__invoke($this->value);
            }
            return false;
        });
    }

    /**
     * @param self $left Lower subtree after a join
     * @param self $right Higher subtree after a join
     * @return self Joined subtree after at most a double rotation
     */
    private static function balance(self $left, self $right): self
    {
        if ($left->height > $right->height + 1) {
            if ($left->left->height >= $left->right->height) {
                return self::branch($left->left, self::branch($left->right, $right));
            }
            $pivot = $left->right;
            return self::branch(self::branch($left->left, $pivot->left), self::branch($pivot->right, $right));
        }
        if ($right->height > $left->height + 1) {
            if ($right->right->height >= $right->left->height) {
                return self::branch(self::branch($left, $right->left), $right->right);
            }
            $pivot = $right->left;
            return self::branch(self::branch($left, $pivot->left), self::branch($pivot->right, $right->right));
        }
        return self::branch($left, $right);
    }

    /**
     * @param self $left Balanced lower subtree
     * @param self $right Balanced higher subtree
     * @return self Parent with the exact upper bound and height
     */
    private static function branch(self $left, self $right): self
    {
        return new self($right->last, null, max($left->height, $right->height) + 1, $left, $right);
    }
}
