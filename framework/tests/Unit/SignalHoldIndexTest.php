<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\Daemon\SignalHoldIndexNode;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use ReflectionClass;

/** Sparse cancellation and later membership changes cannot make one cursor step walk a hash roster. */
final class SignalHoldIndexTest extends TestCase
{
    public function testStableOrderKeysRemainSortedWhenAnOlderConnectionJoinsLater(): void
    {
        $index = new SignalHoldIndex();
        foreach ([30, 10, 40, 20] as $id) {
            $index->add($id);
        }
        self::assertSame([10, 20, 30, 40], iterator_to_array($index->candidates(), false));
        self::assertSame([10, 20, 30], iterator_to_array($index->candidates(30), false));
        self::assertSame(40, $index->lastIdentity());
        $index->add(20);
        $index->remove(40);
        $index->remove(99);
        self::assertSame(30, $index->lastIdentity());
        self::assertSame([10, 20, 30], iterator_to_array($index->candidates(), false));
    }

    public function testEmptyCaptureAndOriginalTailExcludeLaterAdmissions(): void
    {
        $index = new SignalHoldIndex();
        $empty = $index->candidates();
        $index->add(1);
        $index->add(2);
        $original = $index->candidates();
        $index->add(3);
        self::assertSame([], iterator_to_array($empty, false));
        self::assertSame([1, 2], iterator_to_array($original, false));
        self::assertSame([1, 2, 3], iterator_to_array($index->candidates(), false));
    }

    public function testOneSuccessorSearchTouchesOnlyTheBranchesLeadingToItsPhysicalRange(): void
    {
        $index = new SignalHoldIndex();
        for ($id = 1; $id <= 1023; $id++) {
            $index->add($id, $id === 1023 ? 1 : 2);
        }
        $nodeClass = new ReflectionClass(SignalHoldIndexNode::class);
        $visits = 0;
        $countVisits = static function (SignalHoldIndexNode $node) use (&$countVisits, &$visits, $nodeClass): SignalHoldIndexNode {
            return $nodeClass->newLazyProxy(static function () use ($node, &$countVisits, &$visits): SignalHoldIndexNode {
                $visits++;
                if ($node->left !== null) {
                    $node->left = $countVisits($node->left);
                }
                if ($node->right !== null) {
                    $node->right = $countVisits($node->right);
                }
                return $node;
            });
        };
        $root = new ReflectionProperty($index, 'root');
        $root->setValue($index, $countVisits($root->getValue($index)));
        self::assertSame([1023], iterator_to_array($index->candidates(tail: 1), false));
        self::assertGreaterThan(0, $visits);
        self::assertLessThanOrEqual(20, $visits, 'One search path and the excluded sibling at each level');
    }

    public function testPhysicalTailAndCohortWatermarkSurviveRotationsRemovalAndEarlierInheritance(): void
    {
        $index = new SignalHoldIndex();
        for ($id = 1; $id <= 255; $id++) {
            $index->add($id, 1000 + $id);
        }
        $index->add(1, 5);
        $index->add(32, 4);
        $index->add(240, 1);
        $cursor = $index->candidates(200, 5);
        self::assertSame(1, $cursor->current());
        $index->remove(32);
        $index->add(150, 3);
        $index->add(256, 1);
        $cursor->next();
        self::assertSame(150, $cursor->current());
        $cursor->next();
        self::assertFalse($cursor->valid());
        foreach ([1, 150, 240, 256] as $id) {
            $index->remove($id);
        }
        self::assertSame(1002, $index->minimumPosition());
        self::assertSame([], iterator_to_array($index->candidates(tail: 5)));
    }

    public function testSparseRemovalBetweenPortionsKeepsTheFiniteOriginalSuccessor(): void
    {
        $index = new SignalHoldIndex();
        for ($id = 1; $id <= 20000; $id++) {
            $index->add($id);
        }
        $cursor = $index->candidates();
        self::assertSame(1, $cursor->current());
        for ($id = 1; $id < 20000; $id++) {
            $index->remove($id);
        }
        $index->add(20001);
        $cursor->next();
        self::assertSame(20000, $cursor->current());
        $index->remove(20000);
        $cursor->next();
        self::assertFalse($cursor->valid());
        self::assertSame(20001, $index->lastIdentity());
        $index->remove(20001);
        self::assertNull($index->lastIdentity());
        self::assertTrue($index->isEmpty());
    }

    public function testAdversarialInsertionsAndRemovalsKeepLogarithmicDepthAndExactMembership(): void
    {
        $index = new SignalHoldIndex();
        for ($id = 8192; $id >= 1; $id--) {
            $index->add($id);
        }
        $root = new ReflectionProperty(SignalHoldIndex::class, 'root');
        self::assertLessThanOrEqual(19, $this->assertBalanced($root->getValue($index)));
        $remaining = [];
        for ($id = 1; $id <= 8192; $id++) {
            if ($id % 3 === 0) {
                $remaining[] = $id;
            } else {
                $index->remove($id);
            }
        }
        self::assertSame($remaining, iterator_to_array($index->candidates(), false));
        self::assertLessThanOrEqual(17, $this->assertBalanced($root->getValue($index)));
    }

    /**
     * @param ?SignalHoldIndexNode $node Scalar branch being audited
     * @return int Actual branch depth, after verifying every cached height and AVL balance
     */
    private function assertBalanced(?SignalHoldIndexNode $node): int
    {
        if ($node === null) {
            return 0;
        }
        $left = $this->assertBalanced($node->left);
        $right = $this->assertBalanced($node->right);
        self::assertLessThanOrEqual(1, abs($left - $right));
        self::assertSame(max($left, $right) + 1, $node->height);
        self::assertSame(min($node->position, $node->left?->minimumPosition ?? PHP_INT_MAX,
            $node->right?->minimumPosition ?? PHP_INT_MAX), $node->minimumPosition);
        return $node->height;
    }
}
