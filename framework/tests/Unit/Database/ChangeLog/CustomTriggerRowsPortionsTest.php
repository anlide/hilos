<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog;

use Hilos\Database\ChangeLog\CustomTriggerRowsPortions;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use PHPUnit\Framework\TestCase;

final class CustomTriggerRowsPortionsTest extends TestCase
{
    public function testAReceiptWithoutTouchesHasNoPortions(): void
    {
        self::assertSame([], CustomTriggerRowsPortions::cut([]));
    }

    public function testAnExactRepeatTravelsOnce(): void
    {
        self::assertSame([
            $this->portion(update: [[7, 'a'], [8, 'b']]),
        ], CustomTriggerRowsPortions::cut([
            $this->touch([7, 'a'], 'update'),
            $this->touch([8, 'b'], 'update'),
            $this->touch([7, 'a'], 'update'),
        ]));
    }

    public function testAnIntegerAndAStringOfTheSameDigitsAreTwoKeys(): void
    {
        self::assertSame([
            $this->portion(update: [[7], ['7']]),
        ], CustomTriggerRowsPortions::cut([
            $this->touch([7], 'update'),
            $this->touch(['7'], 'update'),
        ]));
    }

    public function testADeleteAndARecreateOfOneKeyTravelTogether(): void
    {
        self::assertSame([
            $this->portion(create: [[7]], delete: [[7], [8]]),
        ], CustomTriggerRowsPortions::cut([
            $this->touch([7], 'delete'),
            $this->touch([8], 'delete'),
            $this->touch([7], 'create'),
        ]));
    }

    public function testAKeyRecreatedAfterThePortionClosedStillTravelsWithItsDelete(): void
    {
        self::assertSame([
            $this->portion(delete: [[1], [2]]),
            $this->portion(create: [[3]], delete: [[3]]),
        ], CustomTriggerRowsPortions::cut([
            $this->touch([1], 'delete'),
            $this->touch([2], 'delete'),
            $this->touch([3], 'delete'),
            $this->touch([3], 'create'),
        ], 2, 64));
    }

    public function testTheKeyLimitCutsEveryNKeys(): void
    {
        self::assertSame([
            $this->portion(update: [[1], [2], [3]]),
            $this->portion(update: [[4], [5], [6]]),
            $this->portion(update: [[7]]),
        ], CustomTriggerRowsPortions::cut(array_map(fn (int $id): array => $this->touch([$id], 'update'), range(1, 7)), 3, 64));
    }

    public function testTheByteLimitCutsWideKeysBeforeTheKeyLimit(): void
    {
        $first = [str_repeat('a', 20)];
        $second = [str_repeat('b', 20)];
        $third = [str_repeat('c', 20)];

        // Each key takes 24 bytes of JSON and a separator: two fit in 64 bytes, a third does not.
        self::assertSame([
            $this->portion(update: [$first, $second]),
            $this->portion(update: [$third]),
        ], CustomTriggerRowsPortions::cut([
            $this->touch($first, 'update'),
            $this->touch($second, 'update'),
            $this->touch($third, 'update'),
        ], 3, 64));
    }

    public function testBytesAreCountedOncePerListAKeyStandsIn(): void
    {
        $wide = [str_repeat('a', 20)];
        $next = [str_repeat('b', 20)];

        // The key in two lists takes 2 × 25 bytes, which leaves no room for 25 more within 64.
        self::assertSame([
            $this->portion(update: [$wide], delete: [$wide]),
            $this->portion(update: [$next]),
        ], CustomTriggerRowsPortions::cut([
            $this->touch($wide, 'update'),
            $this->touch($wide, 'delete'),
            $this->touch($next, 'update'),
        ], 3, 64));
    }

    public function testBytesAreMeasuredAsTheWorkerLineEncodesThem(): void
    {
        $letters = [str_repeat('ж', 10)];
        $next = [str_repeat('ы', 10)];

        // Unescaped, each key takes 24 bytes and a separator: two fit in 50. Escaped, one alone would take 65.
        self::assertSame([
            $this->portion(update: [$letters, $next]),
        ], CustomTriggerRowsPortions::cut([
            $this->touch($letters, 'update'),
            $this->touch($next, 'update'),
        ], 3, 50));
    }

    public function testAKeyWiderThanTheByteLimitTravelsAlone(): void
    {
        $narrow = ['a'];
        $wide = [str_repeat('w', 100)];

        self::assertSame([
            $this->portion(update: [$narrow], delete: [$narrow]),
            $this->portion(update: [$wide]),
            $this->portion(update: [['b']]),
        ], CustomTriggerRowsPortions::cut([
            $this->touch($narrow, 'update'),
            $this->touch($wide, 'update'),
            $this->touch($narrow, 'delete'),
            $this->touch(['b'], 'update'),
        ], 3, 64));
    }

    public function testPortionsFollowTheFirstTouchOfEachKey(): void
    {
        self::assertSame([
            $this->portion(create: [[2]], update: [[3], [1]], delete: [[1]]),
            $this->portion(update: [[4]]),
        ], CustomTriggerRowsPortions::cut([
            $this->touch([3], 'update'),
            $this->touch([2], 'create'),
            $this->touch([1], 'update'),
            $this->touch([4], 'update'),
            $this->touch([1], 'delete'),
        ], 3, 64));
    }

    /**
     * @param list<int|string> $key Primary key values
     * @param string $mutation Recorded mutation
     * @return array{record_key: list<int|string>, mutation_type: string} One journal touch
     */
    private function touch(array $key, string $mutation): array
    {
        return [ChangeLogEntry::record_key => $key, ChangeLogEntry::mutation_type => $mutation];
    }

    /**
     * @param list<list<int|string>> $create Keys recorded as created
     * @param list<list<int|string>> $update Keys recorded as updated
     * @param list<list<int|string>> $delete Keys recorded as deleted
     * @return array{create: list<list<int|string>>, update: list<list<int|string>>, delete: list<list<int|string>>} One portion
     */
    private function portion(array $create = [], array $update = [], array $delete = []): array
    {
        return [
            CustomTriggerRowsPortions::CREATE => $create,
            CustomTriggerRowsPortions::UPDATE => $update,
            CustomTriggerRowsPortions::DELETE => $delete,
        ];
    }
}
