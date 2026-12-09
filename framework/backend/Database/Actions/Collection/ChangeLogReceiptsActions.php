<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use DateTimeImmutable;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\ExternalWriterException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Actions\Exception\CallbackNotSetException;
use Hilos\Database\ChangeLog\ChangeLogAgedReceipt;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\Transaction\NestedTransactionRefusedException;
use Hilos\Database\Object\Collection\ChangeLogReceipts as ObjectChangeLogReceipts;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\View\Collection\ChangeLogReceipts as DbCollectionChangeLogReceipts;
use Hilos\Database\View\Item\ChangeLogReceipt;
use Hilos\Environment\NonProductionGate;
use Hilos\HilosException;

/**
 * Writes one journal receipt through the owning object collection.
 *
 * @extends DbActions<ChangeLogReceipt, ObjectChangeLogReceipts>
 * @property-read DbCollectionChangeLogReceipts $collection
 * @property-read ObjectChangeLogReceipts $objectCollection
 */
class ChangeLogReceiptsActions extends DbActions
{
    /**
     * Inserts one receipt and returns the view of the row the object insert built.
     *
     * @param JournalReceiptData $data Attribution stored on the receipt
     * @param bool $retainLocal Whether the insert keeps one local handover
     * @return ChangeLogReceipt View of the receipt the insert stored
     * @throws CreateNotAllowedException When no truth source in this process may add a receipt
     * @throws ExternalWriterException When the mounted Entity declares an external database writer
     * @throws WriteNotAllowedException When the receipt table is not application-writable
     * @throws DatabaseException When the binding fails, the insert fails and is not recovered, or no id is returned
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     * @throws ObjectGetIdStringNotImplementedException When the stored row has no id
     * @throws CallbackNotSetException When the view factory callback is not set
     */
    public function createReceipt(JournalReceiptData $data, bool $retainLocal = false): ChangeLogReceipt
    {
        $this->ensureCanCreate();

        return $this->createDbItemFromObject($this->objectCollection->insertReceipt($data, $retainLocal));
    }

    /**
     * Records attribution without loading a receipt; a missing or unchanged row is a no-op.
     *
     * @param int $receiptId Global receipt row id
     * @param string $writerAgentId Agent that wrote the journaled business row
     * @throws WriteNotAllowedException When no truth source in this process may update receipts
     * @throws DatabaseException When the binding or update fails or a foreign transaction forbids the write
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     */
    public function recordWriter(int $receiptId, string $writerAgentId): void
    {
        $this->ensureCanWrite(TruthSourceOperation::Update);
        $this->objectCollection->recordWriter($receiptId, $writerAgentId);
    }

    /**
     * Moves closed test receipts into a month the caller already chose.
     *
     * An empty id list writes nothing. The same id is shifted once, at its first occurrence.
     *
     * @param list<int> $receiptIds Receipt ids in request order
     * @param DateTimeImmutable $month First instant of the target month, UTC
     * @param bool $split Whether the receipt lands on the last millisecond of the month
     * @return list<ChangeLogAgedReceipt> One result per distinct id, in request order
     * @throws ValidationException When the environment is not admitted for test writes, or a receipt is missing or still open
     * @throws WriteNotAllowedException When no truth source in this process may update receipts
     * @throws DatabaseException When the binding, the read, or the shift fails, or a foreign transaction forbids the write
     * @throws NestedTransactionRefusedException When a transaction is already open on the journal connection
     * @throws HilosException When a failed shift is rolled back
     */
    public function ageForTest(array $receiptIds, DateTimeImmutable $month, bool $split): array
    {
        if (!NonProductionGate::admitted()) {
            throw new ValidationException('Journal aging is test-only');
        }
        $this->ensureCanWrite(TruthSourceOperation::Update);

        return $this->objectCollection->ageForTest($receiptIds, $month, $split)->toArray();
    }
}
