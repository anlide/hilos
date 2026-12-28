<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\HilosException;

/** Removal of an invisible visit row after its children have left through their own actions. */
trait DeletesVisitRow
{
    /** @throws HilosException When ownership, storage or the collection refuses removal */
    public function delete(): void
    {
        $this->ensureCanWrite(TruthSourceOperation::Remove);
        $id = $this->object->getIdString();
        $this->object->delete();
        unset($this->getObjectCollection()[$id]);
    }
}
