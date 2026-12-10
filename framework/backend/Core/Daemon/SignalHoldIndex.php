<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Generator;

/** One local obligation index; finite readers keep no array snapshot or payload reference. */
final class SignalHoldIndex
{
    private int $watermark = 0;

    private ?SignalHoldIndexNode $root = null;

    /**
     * @param int $id Stable order identity
     * @param int $position Contributing physical position, zero for an index ordered only by identity
     */
    public function add(int $id, int $position = 0): void
    {
        $this->root = self::insert($this->root, $id, $position);
        $this->watermark = max($this->watermark, $id);
    }

    /** @param int $id Settled identity */
    public function remove(int $id): void
    {
        $this->root = self::removeNode($this->root, $id);
    }

    /** @return bool Whether this index has no outstanding member */
    public function isEmpty(): bool
    {
        return $this->root === null;
    }

    /** @return ?int Earliest contributing physical position, absent in an empty index */
    public function minimumPosition(): ?int
    {
        return $this->root?->minimumPosition;
    }

    /** @return ?int Last still-pending admission, absent when this exact cohort is empty */
    public function lastIdentity(): ?int
    {
        $node = $this->root;
        if ($node === null) {
            return null;
        }
        while ($node->right !== null) {
            $node = $node->right;
        }
        return $node->identity;
    }

    /**
     * @param ?int $watermark Last allowed predecessor, absent for the current finite cohort
     * @param int $tail Last contributing physical position
     * @return Generator<int, int> Original live identities, without later additions
     */
    public function candidates(?int $watermark = null, int $tail = PHP_INT_MAX): Generator
    {
        return $this->originalCandidates($this->root === null ? null
            : ($watermark === null ? $this->watermark : min($watermark, $this->watermark)), $tail);
    }

    /**
     * @param int $identity Exact indexed slot
     * @return ?int Current position of the slot, absent after removal
     */
    public function positionOf(int $identity): ?int
    {
        $node = $this->root;
        while ($node !== null && $node->identity !== $identity) {
            $node = $identity < $node->identity ? $node->left : $node->right;
        }

        return $node?->position;
    }

    /**
     * @param ?int $after Last visited identity, absent before the first visit
     * @param int $watermark Last admitted identity
     * @param int $tail Last contributing position
     * @return ?int First eligible live slot after the cursor
     */
    public function candidateAfter(?int $after, int $watermark, int $tail): ?int
    {
        return self::nextCandidate($this->root, $after, $watermark, $tail);
    }

    /**
     * @param ?int $after Previously visited identity, absent before the first visit
     * @return ?int First current identity strictly after the cursor, absent at the live end
     */
    public function successor(?int $after): ?int
    {
        $node = $this->root;
        $identity = null;
        while ($node !== null) {
            if ($after === null || $node->identity > $after) {
                $identity = $node->identity;
                $node = $node->left;
            } else {
                $node = $node->right;
            }
        }
        return $identity;
    }

    /**
     * @param int $before Exclusive upper bound
     * @return ?int Last current identity strictly below the bound
     */
    public function predecessor(int $before): ?int
    {
        $node = $this->root;
        $identity = null;
        while ($node !== null) {
            if ($node->identity < $before) {
                $identity = $node->identity;
                $node = $node->right;
            } else {
                $node = $node->left;
            }
        }
        return $identity;
    }

    /**
     * Each successor search follows O(log live identities) scalar branches. Deleted hash slots
     * cannot hide an unbounded walk inside next(), and canceled cursors retain no tree snapshot.
     *
     * @param ?int $watermark Original finite tail, absent for an empty captured index
     * @param int $tail Last contributing physical position
     * @return Generator<int, int> Still-present original identities
     */
    private function originalCandidates(?int $watermark, int $tail): Generator
    {
        if ($watermark === null) {
            return;
        }
        $after = null;
        while (($id = $this->candidateAfter($after, $watermark, $tail)) !== null) {
            $after = $id;
            yield $id;
        }
    }

    /**
     * Search the finite identity range in order. A subtree wholly beyond the physical tail costs one comparison.
     *
     * @param ?SignalHoldIndexNode $node Current branch
     * @param ?int $after Last visited identity
     * @param int $watermark Last admitted identity
     * @param int $tail Last contributing physical position
     * @return ?int First eligible live identity
     */
    private static function nextCandidate(?SignalHoldIndexNode $node, ?int $after, int $watermark, int $tail): ?int
    {
        if ($node === null || $node->minimumPosition > $tail) {
            return null;
        }
        if ($after !== null && $node->identity <= $after) {
            return self::nextCandidate($node->right, $after, $watermark, $tail);
        }
        $left = self::nextCandidate($node->left, $after, $watermark, $tail);
        if ($left !== null || $node->identity > $watermark) {
            return $left;
        }
        return $node->position <= $tail ? $node->identity : self::nextCandidate($node->right, $after, $watermark, $tail);
    }

    /**
     * @param ?SignalHoldIndexNode $node Current scalar subtree
     * @param int $identity Stable order identity
     * @param int $position Earliest contributing physical position
     * @return SignalHoldIndexNode Balanced subtree containing the identity once
     */
    private static function insert(?SignalHoldIndexNode $node, int $identity, int $position): SignalHoldIndexNode
    {
        if ($node === null) {
            return new SignalHoldIndexNode($identity, $position);
        }
        if ($identity < $node->identity) {
            $node->left = self::insert($node->left, $identity, $position);
        } elseif ($identity > $node->identity) {
            $node->right = self::insert($node->right, $identity, $position);
        } else {
            $node->position = $position;
        }
        return self::balance($node);
    }

    /**
     * @param ?SignalHoldIndexNode $node Current scalar subtree
     * @param int $identity Identity being retired
     * @return ?SignalHoldIndexNode Balanced remainder, absent when the subtree becomes empty
     */
    private static function removeNode(?SignalHoldIndexNode $node, int $identity): ?SignalHoldIndexNode
    {
        if ($node === null) {
            return null;
        }
        if ($identity < $node->identity) {
            $node->left = self::removeNode($node->left, $identity);
        } elseif ($identity > $node->identity) {
            $node->right = self::removeNode($node->right, $identity);
        } else {
            if ($node->left === null) {
                return $node->right;
            }
            if ($node->right === null) {
                return $node->left;
            }
            $successor = $node->right;
            while ($successor->left !== null) {
                $successor = $successor->left;
            }
            $node->identity = $successor->identity;
            $node->position = $successor->position;
            $node->right = self::removeNode($node->right, $successor->identity);
        }
        return self::balance($node);
    }

    /**
     * @param SignalHoldIndexNode $node Scalar subtree changed by one insertion or removal
     * @return SignalHoldIndexNode Root after restoring the AVL height invariant
     */
    private static function balance(SignalHoldIndexNode $node): SignalHoldIndexNode
    {
        self::refresh($node);
        if ($node->left !== null && self::height($node->left) - self::height($node->right) > 1) {
            if (self::height($node->left->left) < self::height($node->left->right)) {
                $node->left = self::rotateLeft($node->left);
            }
            return self::rotateRight($node);
        }
        if ($node->right !== null && self::height($node->right) - self::height($node->left) > 1) {
            if (self::height($node->right->right) < self::height($node->right->left)) {
                $node->right = self::rotateRight($node->right);
            }
            return self::rotateLeft($node);
        }
        return $node;
    }

    /**
     * @param SignalHoldIndexNode $node Subtree with a right child, established by balance()
     * @return SignalHoldIndexNode Rotated root with both heights updated
     */
    private static function rotateLeft(SignalHoldIndexNode $node): SignalHoldIndexNode
    {
        $pivot = $node->right;
        $node->right = $pivot->left;
        $pivot->left = $node;
        self::refresh($node);
        self::refresh($pivot);
        return $pivot;
    }

    /**
     * @param SignalHoldIndexNode $node Subtree with a left child, established by balance()
     * @return SignalHoldIndexNode Rotated root with both heights updated
     */
    private static function rotateRight(SignalHoldIndexNode $node): SignalHoldIndexNode
    {
        $pivot = $node->left;
        $node->left = $pivot->right;
        $pivot->right = $node;
        self::refresh($node);
        self::refresh($pivot);
        return $pivot;
    }

    /** @param SignalHoldIndexNode $node Branch whose children and physical position are current */
    private static function refresh(SignalHoldIndexNode $node): void
    {
        $node->height = max(self::height($node->left), self::height($node->right)) + 1;
        $node->minimumPosition = min($node->position, $node->left?->minimumPosition ?? PHP_INT_MAX, $node->right?->minimumPosition ?? PHP_INT_MAX);
    }

    /**
     * @param ?SignalHoldIndexNode $node Current scalar child
     * @return int Height, zero for an absent child
     */
    private static function height(?SignalHoldIndexNode $node): int
    {
        return $node?->height ?? 0;
    }
}
