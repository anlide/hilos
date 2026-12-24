<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\WebauthnRps as EntityWebauthnRps;
use Hilos\Database\Object\Item\WebauthnRp as ObjectWebauthnRp;
use Hilos\Database\Object\Objects;

/**
 * The one-row record of the passkey domain, loaded whole on first read.
 *
 * @extends Objects<ObjectWebauthnRp>
 * @method ObjectWebauthnRp|null first()
 * @method ObjectWebauthnRp|null last()
 * @method ObjectWebauthnRp|null get(int|string $key)
 * @method ObjectWebauthnRp|null offsetGet(mixed $offset)
 */
class WebauthnRps extends Objects
{
    public const string OBJECT_CLASS = ObjectWebauthnRp::class;
    public const string ENTITY_COLLECTION_CLASS = EntityWebauthnRps::class;
    public const string COLLECTION_KEY = HilosDbContext::webauthnRps;
}
