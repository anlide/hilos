<?php

declare(strict_types=1);

namespace Hilos\Core\Browser\Context;

use Hilos\HilosException;

/**
 * Answers for database rows it holds itself, so the browser context does not read them again (HIL-2699).
 *
 * The context asks the agent serving the subscription before it reads a database source of a
 * browser row. The declaration of the source does not change with the answer: its row key, WHERE,
 * VIA and FIELDS are applied to these rows exactly as they are to the rows of a collection.
 */
interface BrowserSourceOwner
{
    /**
     * Hands over the rows whose column holds one value, when this owner answers for that set.
     *
     * Null and an empty list are two different answers. Null says the set is somebody else's, and
     * the caller reads the collection. A list says the set is this owner's and whole, an empty one
     * included, and the collection is not read. An owner that cannot vouch for its own set throws:
     * the exception reaches the caller of the delivery, and no read of the collection stands in for it.
     *
     * @param string $collectionKey Database collection the source names
     * @param string $joinColumn Column the source is joined by, as its declaration spells it
     * @param int|string $joinValue Value the column must hold
     * @return ?list<mixed> The owner's items, read by field as the collection's items are; null when the set is not this owner's
     * @throws HilosException When the owner cannot answer for a set of its own
     */
    public function ownedSourceItems(string $collectionKey, string $joinColumn, int|string $joinValue): ?array;
}
