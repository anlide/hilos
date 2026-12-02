<?php

declare(strict_types=1);

namespace Hilos\Database\View\Item;

use Hilos\Database\Actions\Item\ChangeLogBatchActions;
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
 * @property-read int $fileVersion
 * @property-read ?string $fileSha256
 * @property-read list<int> $openReceipts
 * @property-read ?string $returnRefusal
 * @property-read ?string $returnManifestSha256
 * @property-read ChangeLogBatchActions $actions Batch writes
 */
class ChangeLogBatch extends DbItem
{
    /**
     * @param string $name Property name
     * @return mixed Batch field value
     * @throws HilosException When the property cannot be read or the open receipt snapshot is malformed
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
            ObjectChangeLogBatch::fileVersion => $this->_object->fileVersion,
            ObjectChangeLogBatch::fileSha256 => $this->_object->fileSha256,
            ObjectChangeLogBatch::openReceipts => $this->_object->openReceipts,
            ObjectChangeLogBatch::returnRefusal => $this->_object->returnRefusal,
            ObjectChangeLogBatch::returnManifestSha256 => $this->_object->returnManifestSha256,
            default => parent::__get($name),
        };
    }
}
