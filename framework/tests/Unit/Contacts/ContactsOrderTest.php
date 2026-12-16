<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Contacts\ContactsMoveDirection;
use Hilos\Contacts\ContactsOrder;
use PHPUnit\Framework\TestCase;

/** The ↑ / ↓ step rule over sibling places, without the database. */
final class ContactsOrderTest extends TestCase
{
    public function testAStepInTheMiddleTradesPlacesWithTheNeighborAndTouchesNoOtherRow(): void
    {
        $siblings = [10 => 1, 20 => 2, 30 => 3, 40 => 4];

        self::assertSame([20 => 1, 10 => 2], ContactsOrder::step($siblings, 20, ContactsMoveDirection::Up));
        self::assertSame([30 => 4, 40 => 3], ContactsOrder::step($siblings, 30, ContactsMoveDirection::Down));
        self::assertSame([10, 30, 20, 40], self::orderAfter($siblings, 20, ContactsMoveDirection::Down));
    }

    public function testTheFirstRowUpAndTheLastRowDownChangeNothing(): void
    {
        $siblings = [10 => 1, 20 => 2, 30 => 3];

        self::assertSame([], ContactsOrder::step($siblings, 10, ContactsMoveDirection::Up));
        self::assertSame([], ContactsOrder::step($siblings, 30, ContactsMoveDirection::Down));
    }

    public function testPlacesWithGapsAreTradedAsTheyAreWithoutRenumbering(): void
    {
        $siblings = [10 => 2, 20 => 5, 30 => 9, 40 => 14];

        self::assertSame([30 => 5, 20 => 9], ContactsOrder::step($siblings, 30, ContactsMoveDirection::Up));
        self::assertSame([10 => 5, 20 => 2], ContactsOrder::step($siblings, 10, ContactsMoveDirection::Down));
        self::assertSame([20, 10, 30, 40], self::orderAfter($siblings, 10, ContactsMoveDirection::Down));
    }

    public function testAPairSharingOnePlaceRenumbersTheSiblingsAndReturnsOnlyTheChangedRows(): void
    {
        $siblings = [10 => 1, 20 => 2, 30 => 2, 40 => 3];

        self::assertSame([20 => 3, 40 => 4], ContactsOrder::step($siblings, 30, ContactsMoveDirection::Up));
        self::assertSame([10, 30, 20, 40], self::orderAfter($siblings, 30, ContactsMoveDirection::Up));
        self::assertSame([20 => 3, 40 => 4], ContactsOrder::step($siblings, 20, ContactsMoveDirection::Down));
    }

    public function testAPlaceAThirdRowAlsoHoldsRenumbersTheSiblingsAndReturnsOnlyTheChangedRows(): void
    {
        $siblings = [10 => 1, 20 => 3, 30 => 3, 40 => 7];

        self::assertSame([20 => 1, 10 => 2, 40 => 4], ContactsOrder::step($siblings, 10, ContactsMoveDirection::Down));
        self::assertSame([20, 10, 30, 40], self::orderAfter($siblings, 10, ContactsMoveDirection::Down));
        self::assertSame([20 => 2, 40 => 3, 30 => 4], ContactsOrder::step($siblings, 40, ContactsMoveDirection::Up));
        self::assertSame([10, 20, 40, 30], self::orderAfter($siblings, 40, ContactsMoveDirection::Up));
    }

    public function testASingleRowHasNowhereToGo(): void
    {
        self::assertSame([], ContactsOrder::step([10 => 4], 10, ContactsMoveDirection::Up));
        self::assertSame([], ContactsOrder::step([10 => 4], 10, ContactsMoveDirection::Down));
    }

    /**
     * @param array<int, int> $siblings Sibling id => place in (place, id) order
     * @param int $id Stepping row id
     * @param ContactsMoveDirection $direction Way of the step
     * @return list<int> Sibling ids in (place, id) order once the step's changes are applied
     */
    private static function orderAfter(array $siblings, int $id, ContactsMoveDirection $direction): array
    {
        $places = array_replace($siblings, ContactsOrder::step($siblings, $id, $direction));
        $ids = array_keys($places);
        usort($ids, static fn (int $a, int $b): int => ($places[$a] <=> $places[$b]) ?: ($a <=> $b));

        return $ids;
    }
}
