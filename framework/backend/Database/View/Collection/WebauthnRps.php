<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Actions\Collection\WebauthnRpsActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\WebauthnRp as EntityWebauthnRp;
use Hilos\Database\Object\Collection\WebauthnRps as ObjectWebauthnRps;
use Hilos\Database\View\Item\WebauthnRp;

/**
 * The one-row record of the passkey domain; its offset is the primary id, always 1.
 *
 * @extends DbCollection<WebauthnRp, ObjectWebauthnRps>
 * @property-read WebauthnRpsActions $actions
 * @method ObjectWebauthnRps|null getObjectCollection()
 * @method WebauthnRp|null first()
 * @method WebauthnRp|null last()
 * @method WebauthnRp offsetGet(mixed $offset)
 */
class WebauthnRps extends DbCollection
{
    public const string DB_ITEM_CLASS = WebauthnRp::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectWebauthnRps::class;

    /**
     * @return ?WebauthnRp The recorded domain, or null when none was recorded yet
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws DatabaseException When the first read of the table fails
     */
    public function record(): ?WebauthnRp
    {
        return isset($this[EntityWebauthnRp::ROW_ID]) ? $this[EntityWebauthnRp::ROW_ID] : null;
    }
}
