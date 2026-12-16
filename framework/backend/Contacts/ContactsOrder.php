<?php

declare(strict_types=1);

namespace Hilos\Contacts;

use Hilos\Core\Exception\InvalidArgumentException;

/**
 * The ↑ / ↓ step of one contact block among all blocks, or of one contact among the contacts of its block.
 *
 * A pure rule over the siblings' places, without the database. The row trades places with the
 * neighbor in the direction, so two rows change and every other row keeps its place. When the pair
 * shares a place, or a third sibling holds the place of either of them — only test commands that
 * name an explicit place leave such a set behind — the siblings are numbered 1…n in the new order
 * instead and only the rows whose place changed are returned. A row without a neighbor in the
 * direction stays where it is.
 */
final class ContactsOrder
{
    /** Place of the first sibling when the set is numbered afresh. */
    private const int FIRST_PLACE = 1;

    /**
     * Places that change when one row steps by one place among its siblings.
     *
     * @param array<int, int> $siblings Sibling id => place in (place, id) order, the stepping row among them
     * @param int $id Stepping row id
     * @param ContactsMoveDirection $direction Way of the step
     * @return array<int, int> Row id => new place for each row whose place changes; empty at the edge
     * @throws InvalidArgumentException When the stepping row is not among the siblings
     */
    public static function step(array $siblings, int $id, ContactsMoveDirection $direction): array
    {
        $ids = array_keys($siblings);
        $index = array_search($id, $ids, true);
        if ($index === false) {
            throw new InvalidArgumentException('The stepping row is not among its siblings.');
        }
        $neighborIndex = $direction === ContactsMoveDirection::Up ? $index - 1 : $index + 1;
        if (!isset($ids[$neighborIndex])) {
            return [];
        }

        $neighborId = $ids[$neighborIndex];
        $place = $siblings[$id];
        $neighborPlace = $siblings[$neighborId];
        $holders = array_count_values($siblings);
        if ($holders[$place] === 1 && $holders[$neighborPlace] === 1) {
            return [$id => $neighborPlace, $neighborId => $place];
        }

        $ids[$index] = $neighborId;
        $ids[$neighborIndex] = $id;
        $changes = [];
        foreach ($ids as $offset => $siblingId) {
            $newPlace = self::FIRST_PLACE + $offset;
            if ($siblings[$siblingId] !== $newPlace) {
                $changes[$siblingId] = $newPlace;
            }
        }

        return $changes;
    }
}
