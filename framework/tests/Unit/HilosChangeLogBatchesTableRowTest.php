<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnRefusal;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTableRow;
use PHPUnit\Framework\TestCase;

/** Batch rows carry return flags and round-trip, including a file that is not written yet. */
final class HilosChangeLogBatchesTableRowTest extends TestCase
{
    public function testFromBatchSetsFlagsForEachStateAndAnUnprotectedReturn(): void
    {
        $archived = $this->row(ChangeLogBatchState::Archived, false, 99614720);
        self::assertTrue($archived->canReturn);
        self::assertFalse($archived->canSendBack);
        self::assertSame(ChangeLogBatchState::Archived->value, $archived->state);
        self::assertSame(1100000, $archived->entries);
        self::assertSame(398458880, $archived->databaseBytes);
        self::assertSame(99614720, $archived->fileBytes);
        self::assertFalse($archived->protectedFromNight);

        $transferring = $this->row(ChangeLogBatchState::Transferring, false, null);
        self::assertFalse($transferring->canReturn);
        self::assertFalse($transferring->canSendBack);

        $returning = $this->row(ChangeLogBatchState::Returning, true, 1);
        self::assertFalse($returning->canReturn);
        self::assertFalse($returning->canSendBack);
        self::assertTrue($returning->protectedFromNight);

        $protected = $this->row(ChangeLogBatchState::Returned, true, 1);
        self::assertFalse($protected->canReturn);
        self::assertTrue($protected->canSendBack);

        $sentBack = $this->row(ChangeLogBatchState::Returned, false, null);
        self::assertFalse($sentBack->canReturn);
        self::assertFalse($sentBack->canSendBack);
        self::assertNull($sentBack->fileBytes);
    }

    public function testToArrayRoundTripsIncludingANullFileSize(): void
    {
        $row = $this->row(ChangeLogBatchState::Archived, false, null);
        self::assertNull($row->fileBytes);
        self::assertSame('2025-08', $row->getRowKey());
        self::assertSame(HilosChangeLogBatchesTableRow::month, $row::keyField());
        self::assertSame($row->toArray(), HilosChangeLogBatchesTableRow::fromArray($row->toArray())->toArray());
        self::assertArrayNotHasKey('rowKey', $row->toArray());

        $table = new HilosChangeLogBatchesTable();
        $envelope = $table->browserRow($row);
        self::assertSame('2025-08', $envelope[BrowserPageSignalData::rowKey]);
        self::assertSame([HilosChangeLogBatchesTable::ROW_SLOT => $row->toArray()], $envelope[BrowserPageSignalData::sources]);
        self::assertSame(array_keys($row->toArray()), array_keys($table->wireFields()));
    }

    public function testOnlyAnArchivedBatchCarriesReturnRefusalWords(): void
    {
        $refusal = ChangeLogBatchReturnRefusal::FileMissing;
        $archived = $this->row(ChangeLogBatchState::Archived, false, 1, $refusal);
        self::assertTrue($archived->canReturn);
        self::assertSame('Month 2025-08 stays in the archive: its file 2025-08.v3.jsonl.gz is missing', $archived->returnRefusal);
        self::assertSame($archived->returnRefusal, HilosChangeLogBatchesTableRow::fromArray($archived->toArray())->returnRefusal);
        self::assertNull($this->row(ChangeLogBatchState::Archived, false, 1)->returnRefusal);
        self::assertNull($this->row(ChangeLogBatchState::Returning, false, 1, $refusal)->returnRefusal);
        self::assertNull($this->row(ChangeLogBatchState::Returned, true, 1, $refusal)->returnRefusal);
        self::assertNull($this->row(ChangeLogBatchState::Transferring, false, 1, $refusal)->returnRefusal);
    }

    private function row(
        ChangeLogBatchState $state,
        bool $protectedFromNight,
        ?int $fileBytes,
        ?ChangeLogBatchReturnRefusal $refusal = null,
    ): HilosChangeLogBatchesTableRow {
        $entity = EntityChangeLogBatch::fromRow([
            EntityChangeLogBatch::month => '2025-08',
            EntityChangeLogBatch::state => $state->value,
            EntityChangeLogBatch::protected_from_night => $protectedFromNight,
            EntityChangeLogBatch::entries => 1100000,
            EntityChangeLogBatch::database_bytes => 398458880,
            EntityChangeLogBatch::file_bytes => $fileBytes,
            EntityChangeLogBatch::file_version => 3,
            EntityChangeLogBatch::return_refusal => $refusal?->value,
        ]);

        return HilosChangeLogBatchesTableRow::fromBatch(new ChangeLogBatch(ObjectChangeLogBatch::fromEntity($entity)));
    }
}
