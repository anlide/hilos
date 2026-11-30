<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Database\Database;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Hilos;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTable;
use Hilos\Tables\ChangeLog\HilosChangeLogBatchesTableRow;

/** Archive batches are read from the journal database through the batches table. */
final class ChangeLogBatchesTableIntegrationTest extends IntegrationTestCase
{
    private const string MONTH_ARCHIVED = '2025-08';

    private const string MONTH_TRANSFERRING = '2025-01';

    private const string MONTH_RETURNED = '2024-11';

    private const string MONTH_RETURNING = '2025-03';

    /** @var list<string> Months this case inserts and removes */
    private const array FIXTURE_MONTHS = [
        self::MONTH_ARCHIVED,
        self::MONTH_TRANSFERRING,
        self::MONTH_RETURNED,
        self::MONTH_RETURNING,
    ];

    /** Connects, points migrations at the chat list, and inserts this case's batches. */
    protected function setUp(): void
    {
        parent::setUp();
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Migration::setMigrationListPath(dirname(__DIR__, 2) . '/backend/Database/Migration');
        Migration::setMigrationName('Schema');
        // SQL writes bypass the identity map, and an earlier case in this process may already hold these months.
        Hilos::$db->forgetLoadedDataForTest();
        $this->insertBatches();
    }

    /** Removes only the months this case inserted. */
    protected function tearDown(): void
    {
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $placeholders = implode(', ', array_fill(0, count(self::FIXTURE_MONTHS), '?'));
        Database::sqlRun(
            "DELETE FROM {$journal}.`hilos_change_log_batch` WHERE `month` IN ({$placeholders})",
            self::FIXTURE_MONTHS,
        );
        parent::tearDown();
    }

    /** The first window is newest month first and counts every inserted batch. */
    public function testDefaultWindowCountsInsertedRowsNewestMonthFirst(): void
    {
        $window = $this->window();

        self::assertSame(4, $window->totalCount);
        self::assertTrue($window->totalExact);
        self::assertSame(
            [self::MONTH_ARCHIVED, self::MONTH_RETURNING, self::MONTH_TRANSFERRING, self::MONTH_RETURNED],
            $this->months($window->rows),
        );
    }

    /** A search term is a substring of the receipt month. */
    public function testSearchMatchesAMonthSubstring(): void
    {
        $year = $this->window(search: '2025');
        $month = $this->window(search: '2025-08');

        self::assertSame(3, $year->totalCount);
        self::assertSame(
            [self::MONTH_ARCHIVED, self::MONTH_RETURNING, self::MONTH_TRANSFERRING],
            $this->months($year->rows),
        );
        self::assertSame(1, $month->totalCount);
        self::assertSame([self::MONTH_ARCHIVED], $this->months($month->rows));
    }

    /** The returned filter keeps returned and returning batches. */
    public function testReturnedFilterKeepsReturnedAndReturning(): void
    {
        $window = $this->window(filter: [HilosChangeLogBatchesTable::FILTER_RETURNED => true]);

        self::assertSame(2, $window->totalCount);
        self::assertSame([self::MONTH_RETURNING, self::MONTH_RETURNED], $this->months($window->rows));
        self::assertSame(
            [ChangeLogBatchState::Returning->value, ChangeLogBatchState::Returned->value],
            $this->states($window->rows),
        );
    }

    /** A missing archive file sorts after every file size, ascending and descending. */
    public function testFileBytesSortKeepsNullLastInBothDirections(): void
    {
        $ascending = $this->window(sort: TableSortOrderDTO::of(
            new TableSortDTO(HilosChangeLogBatchesTableRow::fileBytes, TableConstants::ORDER_ASC),
        ));
        $descending = $this->window(sort: TableSortOrderDTO::of(
            new TableSortDTO(HilosChangeLogBatchesTableRow::fileBytes, TableConstants::ORDER_DESC),
        ));

        self::assertSame([1000, 2000, 3000, null], $this->fileBytes($ascending->rows));
        self::assertSame([3000, 2000, 1000, null], $this->fileBytes($descending->rows));
    }

    /** An update is read back from the collection, not from the event body. */
    public function testUpdateMutationReadsTheStoredReturningState(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql(
            "UPDATE {$journal}.`hilos_change_log_batch` SET `state` = ? WHERE `month` = ?",
            [ChangeLogBatchState::Returning->value, self::MONTH_ARCHIVED],
        );
        // The window cases load these months. Drop that map so this read sees the SQL update.
        Hilos::$db->forgetLoadedDataForTest();

        $mutation = (new HilosChangeLogBatchesTable())->buildMutationForSourceEvent(
            SourceChange::dbUpdated(HilosDbContext::changeLogBatches, self::MONTH_ARCHIVED, []),
        );

        self::assertNotNull($mutation);
        self::assertSame(TableMutationType::Update, $mutation->type);
        self::assertInstanceOf(HilosChangeLogBatchesTableRow::class, $mutation->row);
        self::assertSame(ChangeLogBatchState::Returning->value, $mutation->row->state);
        self::assertFalse($mutation->row->canReturn);
    }

    /** Inserts the four fixture months into the journal batch table. */
    private function insertBatches(): void
    {
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        Database::sql(
            "INSERT INTO {$journal}.`hilos_change_log_batch` (`month`, `state`, `file_bytes`) VALUES "
            . '(?, ?, ?), (?, ?, ?), (?, ?, ?), (?, ?, ?)',
            [
                self::MONTH_ARCHIVED, ChangeLogBatchState::Archived->value, 3000,
                self::MONTH_TRANSFERRING, ChangeLogBatchState::Transferring->value, 1000,
                self::MONTH_RETURNED, ChangeLogBatchState::Returned->value, 2000,
                self::MONTH_RETURNING, ChangeLogBatchState::Returning->value, null,
            ],
        );
    }

    /**
     * @param ?string $search Month substring, or null for the whole set
     * @param ?TableSortOrderDTO $sort Window order, or null for newest month first
     * @param array<string, mixed> $filter Viewport filter
     * @return TableSnapshotDTO First window of the batches table
     */
    private function window(?string $search = null, ?TableSortOrderDTO $sort = null, array $filter = []): TableSnapshotDTO
    {
        $table = new HilosChangeLogBatchesTable();

        return $table->getPage(new TableQueryDTO(
            search: $search,
            sort: $sort ?? $table->defaultSort(),
            limit: $table->windowSize(),
            filter: $filter,
        ));
    }

    /**
     * @param list<AbstractTableRow> $rows Window rows
     * @return list<string> Receipt months in window order
     */
    private function months(array $rows): array
    {
        $months = [];
        foreach ($rows as $row) {
            self::assertInstanceOf(HilosChangeLogBatchesTableRow::class, $row);
            $months[] = $row->month;
        }

        return $months;
    }

    /**
     * @param list<AbstractTableRow> $rows Window rows
     * @return list<string> Batch states in window order
     */
    private function states(array $rows): array
    {
        $states = [];
        foreach ($rows as $row) {
            self::assertInstanceOf(HilosChangeLogBatchesTableRow::class, $row);
            $states[] = $row->state;
        }

        return $states;
    }

    /**
     * @param list<AbstractTableRow> $rows Window rows
     * @return list<?int> Archive file sizes in window order
     */
    private function fileBytes(array $rows): array
    {
        $sizes = [];
        foreach ($rows as $row) {
            self::assertInstanceOf(HilosChangeLogBatchesTableRow::class, $row);
            $sizes[] = $row->fileBytes;
        }

        return $sizes;
    }
}
