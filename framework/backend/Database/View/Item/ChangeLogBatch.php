<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\HilosException;

/**
 * @extends DbItem<ObjectChangeLogBatch>
 * @method __construct(ObjectChangeLogBatch $object)
 *
 * @property-read string $month
 * @property-read string $state
 * @property-read bool $protected_from_night
 * @property-read int $entries
 * @property-read int $database_bytes
 * @property-read ?int $file_bytes
 */
class ChangeLogBatch extends DbItem
{
    /**
     * @param string $name Column name
     * @return mixed Scalar column value
     * @throws HilosException When the property does not exist or cannot be accessed
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            ObjectChangeLogBatch::month => $this->_object->month,
            ObjectChangeLogBatch::state => $this->_object->state,
            ObjectChangeLogBatch::protected_from_night => $this->_object->protected_from_night,
            ObjectChangeLogBatch::entries => $this->_object->entries,
            ObjectChangeLogBatch::database_bytes => $this->_object->database_bytes,
            ObjectChangeLogBatch::file_bytes => $this->_object->file_bytes,
            default => parent::__get($name),
        };
    }
}
