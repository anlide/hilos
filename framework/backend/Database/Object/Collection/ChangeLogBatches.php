<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\ChangeLogBatches as EntityChangeLogBatches;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\ResultSet\ResultSetCollection;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\Object\Objects;

/**
 * @extends Objects<ObjectChangeLogBatch>
 * @method ObjectChangeLogBatch|null first()
 * @method ObjectChangeLogBatch|null last()
 * @method ObjectChangeLogBatch|null get(int|string $key)
 * @method ObjectChangeLogBatch|null offsetGet(mixed $offset)
 */
class ChangeLogBatches extends Objects
{
    public const string OBJECT_CLASS = ObjectChangeLogBatch::class;
    public const string ENTITY_COLLECTION_CLASS = EntityChangeLogBatches::class;
    public const string COLLECTION_KEY = HilosDbContext::changeLogBatches;

    /**
     * @return array<int, string> Open receipt number to the month of its current archive file
     * @throws DatabaseException When the batch binding, SQL or a receipt snapshot cannot be read
     */
    public function openReceiptMonths(): array
    {
        $months = [];
        foreach ($this->readBatchFacts(
            '`month`, `open_receipts`',
            '`file_version` > 0 AND `state` <> ?',
            ChangeLogBatchState::Returned,
        )->rows() as $row) {
            foreach (ObjectChangeLogBatch::decodeOpenReceipts($row[EntityChangeLogBatch::open_receipts]) as $receipt) {
                $months[$receipt] = $row[EntityChangeLogBatch::month];
            }
        }
        return $months;
    }

    /**
     * @return list<string> Months with a published file and unfinished deletion
     * @throws DatabaseException When the batch binding or SQL cannot be read
     */
    public function interruptedMonths(): array
    {
        return array_column(
            $this->readBatchFacts('`month`', '`state` = ?', ChangeLogBatchState::Transferring)->rows(),
            EntityChangeLogBatch::month,
        );
    }

    /**
     * @return list<string> Months with an unfinished return
     * @throws DatabaseException When the batch binding or SQL cannot be read
     */
    public function interruptedReturnMonths(): array
    {
        return array_column(
            $this->readBatchFacts('`month`', '`state` = ?', ChangeLogBatchState::Returning)->rows(),
            EntityChangeLogBatch::month,
        );
    }

    /**
     * @return list<string> Months of batches unavailable for nightly transfer, including protected returns
     * @throws DatabaseException When the batch binding or SQL cannot be read
     */
    public function monthsKeptFromNight(): array
    {
        return array_column(
            $this->readBatchFacts(
                '`month`',
                'NOT (`state` = ? AND `protected_from_night` = FALSE)',
                ChangeLogBatchState::Returned,
            )->rows(),
            EntityChangeLogBatch::month,
        );
    }

    /**
     * @param string $month Batch key about to be acted on by the archive owner
     * @return ?ObjectChangeLogBatch Fresh persisted batch, or null before its first transfer
     * @throws DatabaseException When the batch cannot be read
     */
    public function readForTransfer(string $month): ?ObjectChangeLogBatch
    {
        $stored = $this->lazyLoadObject($month);
        if ($stored === null) {
            return null;
        }
        $held = $this->objects[$month] ?? null;
        if ($held !== null) {
            $held->refreshTransferState($stored);
            return $held;
        }
        $this->hydrate($month, $stored);
        return $stored;
    }

    /**
     * A receipt month is text. The shared loader casts its key to int, and 2025-08 then reads as 2025.
     *
     * @param int|string|null $key UTC receipt month, or null when the caller has no key
     * @return ?ObjectChangeLogBatch Batch stored under that month, or null when the key is not a month
     * @throws DatabaseException When the batch cannot be read
     */
    protected function lazyLoadObject(int|string|null $key): ?ObjectChangeLogBatch
    {
        if (!is_string($key)) {
            return null;
        }
        $entity = static::entityClass()::getById($key);

        return $entity === null ? null : static::OBJECT_CLASS::fromEntity($entity);
    }

    /**
     * The lazy mirror can be incomplete or predate a transfer committed by the previous owner.
     *
     * @param string $columns SQL projection of the facts the reader needs
     * @param string $predicate Fixed SQL predicate with one state parameter
     * @param ChangeLogBatchState $state State used for selection
     * @return ResultSetCollection Fresh rows on the binding's row connection, inside its snapshot when present
     * @throws DatabaseException When the batch binding or SQL cannot be read
     */
    private function readBatchFacts(string $columns, string $predicate, ChangeLogBatchState $state): ResultSetCollection
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException('Change log batch database is not configured');
        $table = $binding->getSqlTableName($this->getTableName());

        return Database::sql(
            "SELECT {$columns} FROM {$table} WHERE {$predicate} ORDER BY `month`",
            [$state->value],
            index: $binding->connectionIndex,
        );
    }
}
