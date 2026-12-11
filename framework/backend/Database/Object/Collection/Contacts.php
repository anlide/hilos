<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\Contacts as EntityContacts;
use Hilos\Database\Object\Item\Contact as ObjectContact;
use Hilos\Database\Object\Objects;

/**
 * Contacts belonging to public contact blocks, loaded whole on first read.
 *
 * @extends Objects<ObjectContact>
 * @method ObjectContact|null first()
 * @method ObjectContact|null last()
 * @method ObjectContact|null get(int|string $key)
 * @method ObjectContact|null offsetGet(mixed $offset)
 */
class Contacts extends Objects
{
    public const string OBJECT_CLASS = ObjectContact::class;
    public const string ENTITY_COLLECTION_CLASS = EntityContacts::class;
    public const string COLLECTION_KEY = HilosDbContext::contacts;
}
