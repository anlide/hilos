<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTableRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The batches window filters returned months in memory and ignores every other source. */
final class HilosChangeLogBatchesTableTest extends TestCase
{
    public function testReturnedFilterKeepsReturningAndReturnedOnlyWhenAsked(): void
    {
        $table = new ChangeLogBatchesFixtureTable(self::rows());
        $all = [ChangeLogBatchState::Archived->value, ChangeLogBatchState::Returned->value,
            ChangeLogBatchState::Returning->value, ChangeLogBatchState::Transferring->value];
        self::assertSame($all, self::states($table->getPage(new TableQueryDTO())));
        self::assertSame($all, self::states($table->getPage(new TableQueryDTO(
            filter: [HilosChangeLogBatchesTable::FILTER_RETURNED => false],
        ))));
        self::assertSame(
            [ChangeLogBatchState::Returned->value, ChangeLogBatchState::Returning->value],
            self::states($table->getPage(new TableQueryDTO(
                filter: [HilosChangeLogBatchesTable::FILTER_RETURNED => true],
            ))),
        );
    }

    /** @param mixed $returned Unknown filter value */
    #[DataProvider('invalidReturnedFilters')]
    public function testUnknownReturnedFilterIsRefused(mixed $returned): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown change log batch filter');
        new ChangeLogBatchesFixtureTable(self::rows())->getPage(new TableQueryDTO(
            filter: [HilosChangeLogBatchesTable::FILTER_RETURNED => $returned],
        ));
    }

    /** @return iterable<string, array{mixed}> Values that are neither absent, false, nor true */
    public static function invalidReturnedFilters(): iterable
    {
        yield 'string' => ['returned'];
        yield 'null' => [null];
        yield 'number' => [1];
    }

    public function testSortableFieldsKeepNullFileSizesLast(): void
    {
        $table = new ChangeLogBatchesSortProbe();
        self::assertSame(25, $table->windowSize());
        self::assertSame(
            [['field' => HilosChangeLogBatchesTableRow::month, 'direction' => TableConstants::ORDER_DESC]],
            $table->defaultSort()->toArray(),
        );
        self::assertSame([
            HilosChangeLogBatchesTableRow::month => HilosChangeLogBatchesTableRow::month,
            HilosChangeLogBatchesTableRow::entries => HilosChangeLogBatchesTableRow::entries,
            HilosChangeLogBatchesTableRow::databaseBytes => HilosChangeLogBatchesTableRow::databaseBytes,
            HilosChangeLogBatchesTableRow::fileBytes => HilosChangeLogBatchesTableRow::fileBytes,
        ], $table->columns());
        self::assertArrayNotHasKey(HilosChangeLogBatchesTableRow::state, $table->columns());
        self::assertTrue($table->nullsLast());
        self::assertSame(HilosDbContext::changeLogBatches, $table->wireFields()[HilosChangeLogBatchesTableRow::fileBytes]->collection);
        self::assertSame(ObjectChangeLogBatch::file_bytes, $table->wireFields()[HilosChangeLogBatchesTableRow::fileBytes]->field);
        self::assertNull($table->wireFields()[HilosChangeLogBatchesTableRow::canReturn]->collection);
        self::assertNull($table->wireFields()[HilosChangeLogBatchesTableRow::canReturn]->field);
        self::assertNull($table->wireFields()[HilosChangeLogBatchesTableRow::canSendBack]->collection);
        self::assertNull($table->wireFields()[HilosChangeLogBatchesTableRow::canSendBack]->field);
        self::assertNull($table->wireFields()[HilosChangeLogBatchesTableRow::returnRefusal]->collection);
        self::assertNull($table->wireFields()[HilosChangeLogBatchesTableRow::returnRefusal]->field);
    }

    public function testAForeignSourceBuildsNoMutationAndAClearKeepsTheMonthAString(): void
    {
        $table = new HilosChangeLogBatchesTable();
        self::assertNull($table->buildMutationForSourceEvent(SourceChange::dbUpdated(
            HilosDbContext::changeLogTables, '2025-08', [],
        )));
        self::assertNull($table->buildMutationForSourceEvent(new SourceChange(
            SourceChange::KIND_RT, HilosDbContext::changeLogBatches, '2025-08', TableMutationType::Update,
        )));
        self::assertNull($table->rowKeyForSourceEvent(SourceChange::dbUpdated(
            HilosDbContext::changeLogTables, '2025-08', [],
        )));

        $clear = $table->buildMutationForSourceEvent(SourceChange::dbCleared(HilosDbContext::changeLogBatches));
        self::assertNotNull($clear);
        self::assertSame(TableMutationType::Clear, $clear->type);
        self::assertSame(HilosChangeLogBatchesTable::TABLE, $clear->rowKey);
        self::assertSame('2025-08', $table->rowKeyForSourceEvent(SourceChange::dbUpdated(
            HilosDbContext::changeLogBatches, '2025-08', [],
        )));
        self::assertNull($table->rowKeyForSourceEvent(SourceChange::dbCleared(HilosDbContext::changeLogBatches)));
    }

    /**
     * @return list<array<string, mixed>> One batch of each state
     */
    private static function rows(): array
    {
        return [
            self::payload('2025-06', ChangeLogBatchState::Transferring),
            self::payload('2025-07', ChangeLogBatchState::Returning),
            self::payload('2025-08', ChangeLogBatchState::Archived),
            self::payload('2025-09', ChangeLogBatchState::Returned),
        ];
    }

    /**
     * @return array<string, mixed> One batch payload
     */
    private static function payload(string $month, ChangeLogBatchState $state): array
    {
        return [
            HilosChangeLogBatchesTableRow::month => $month,
            HilosChangeLogBatchesTableRow::state => $state->value,
            HilosChangeLogBatchesTableRow::entries => 1,
            HilosChangeLogBatchesTableRow::databaseBytes => 2,
            HilosChangeLogBatchesTableRow::fileBytes => null,
            HilosChangeLogBatchesTableRow::protectedFromNight => false,
            HilosChangeLogBatchesTableRow::canReturn => false,
            HilosChangeLogBatchesTableRow::canSendBack => false,
            HilosChangeLogBatchesTableRow::returnRefusal => null,
        ];
    }

    /**
     * @return list<string> States of the window, sorted
     */
    private static function states(TableSnapshotDTO $snapshot): array
    {
        $states = [];
        foreach ($snapshot->rows as $row) {
            self::assertInstanceOf(HilosChangeLogBatchesTableRow::class, $row);
            $states[] = $row->state;
        }
        sort($states);

        return $states;
    }
}

/** Supplies batches without a database so the filter can be read on its own. */
final class ChangeLogBatchesFixtureTable extends HilosChangeLogBatchesTable
{
    /** @param list<array<string, mixed>> $rows Batch payloads */
    public function __construct(private readonly array $rows)
    {
        parent::__construct();
    }

    /**
     * @return list<array<string, mixed>> Batches the test handed in
     */
    protected function batchRows(): array
    {
        return $this->rows;
    }
}

/** Opens the sort declaration the window keeps protected. */
final class ChangeLogBatchesSortProbe extends HilosChangeLogBatchesTable
{
    /**
     * @return array<string, string> Declared sortable columns
     */
    public function columns(): array
    {
        return $this->sortableFields();
    }

    /**
     * @return bool Whether a null file size stays last
     */
    public function nullsLast(): bool
    {
        return $this->inMemoryNullsLast();
    }
}
