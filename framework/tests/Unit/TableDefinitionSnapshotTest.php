<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\DTO\TableAnchorDTO;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Row\GenericTableRow;
use Hilos\Core\Table\TableConstants;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the table full snapshot API.
 */
final class TableDefinitionSnapshotTest extends TestCase
{
    public function testGetFullSnapshotReturnsTypedRowsAndMetadata(): void
    {
        $snapshot = $this->makeTable()->getFullSnapshot();

        $this->assertSame(1, $snapshot->totalCount);
        $this->assertSame(TableConstants::NO_LIMIT, $snapshot->limit);
        $this->assertCount(1, $snapshot->rows);
        $this->assertInstanceOf(GenericTableRow::class, $snapshot->rows[0]);
        $this->assertSame(['id' => 1, 'name' => 'Ada'], $snapshot->rows[0]->toArray());
    }

    public function testGetPageRunsTheQueryAndReturnsTypedWindowRows(): void
    {
        $sort = TableSortOrderDTO::of(new TableSortDTO('name'));
        $snapshot = $this->makeTable()->getPage(new TableQueryDTO(sort: $sort, limit: 5, pageIndex: 2));

        $this->assertSame($sort, $snapshot->appliedQuery?->sort);
        $this->assertSame(5, $snapshot->limit);
        $this->assertSame(10, $snapshot->rowsBefore);
        $this->assertSame(['id' => 1], $snapshot->lastAnchor?->toArray());
        $this->assertSame(1, $snapshot->totalCount);
        $this->assertCount(1, $snapshot->rows);
        $this->assertInstanceOf(GenericTableRow::class, $snapshot->rows[0]);
        $this->assertSame(['id' => 1, 'name' => 'Ada'], $snapshot->rows[0]->toArray());
    }

    public function testMemoryWindowKeepsSourceOrderWhenNoRowCarriesTheRequestedField(): void
    {
        $table = new class extends TableDefinition {
            protected function query(TableQueryDTO $query): TableSnapshotDTO
            {
                return $this->filterInMemory($query->filter === [] ? [
                    ['id' => 2, 'label' => null, 'name' => 'Zed'],
                    ['id' => 1, 'label' => null, 'name' => 'Ada'],
                ] : [], $query);
            }

            protected function searchableFields(): array
            {
                return ['name' => 'name'];
            }
        };

        $missing = $table->getPage(new TableQueryDTO(sort: TableSortOrderDTO::of(new TableSortDTO('oldName')), limit: 1));
        self::assertNotNull($missing->appliedQuery);
        self::assertNull($missing->appliedQuery->sort);
        self::assertSame(2, $missing->rows[0]->getRowKey());
        self::assertSame(['id' => 2], $missing->lastAnchor?->values);

        foreach (['label', 'name'] as $field) {
            $order = TableSortOrderDTO::of(new TableSortDTO($field));
            $window = $table->getPage(new TableQueryDTO(sort: $order, limit: 1));
            self::assertSame($order, $window->appliedQuery?->sort);
            self::assertSame(1, $window->rows[0]->getRowKey());
            self::assertArrayHasKey($field, $window->lastAnchor?->values);
        }

        $order = TableSortOrderDTO::of(new TableSortDTO('oldName'));
        $empty = $table->getPage(new TableQueryDTO(sort: $order, filter: ['empty' => true]));
        self::assertSame([], $empty->rows);
        self::assertSame($order, $empty->appliedQuery?->sort);
        $emptySearch = $table->getPage(new TableQueryDTO(search: 'No match', sort: $order));
        self::assertSame([], $emptySearch->rows);
        self::assertSame($order, $emptySearch->appliedQuery?->sort);
    }

    /**
     * The default walks the table's own set - the read a window with nothing narrowing it makes - and picks by key.
     */
    public function testFindRowReadsARowOfTheOwnSetByItsKey(): void
    {
        $row = $this->makeTable()->findRow(1);

        $this->assertInstanceOf(GenericTableRow::class, $row);
        $this->assertSame(['id' => 1, 'name' => 'Ada'], $row->toArray());
        // A key travels as a string on the wire and as whatever the source holds inside; both find the row.
        $this->assertSame(['id' => 1, 'name' => 'Ada'], $this->makeTable()->findRow('1')?->toArray());
    }

    public function testFindRowAnswersNullForAKeyTheOwnSetDoesNotHold(): void
    {
        $this->assertNull($this->makeTable()->findRow(2));
    }

    private function makeTable(): TableDefinition
    {
        return new class extends TableDefinition {
            /**
             * Returns a single-row table snapshot for tests.
             *
             * @param TableQueryDTO $query Query parameters created by getFullSnapshot()
             * @return TableSnapshotDTO Raw snapshot rows and metadata
             */
            protected function query(TableQueryDTO $query): TableSnapshotDTO
            {
                return new TableSnapshotDTO(
                    rows: [['id' => 1, 'name' => 'Ada']],
                    totalCount: 1,
                    limit: $query->limit,
                    firstAnchor: new TableAnchorDTO(['id' => 1]),
                    lastAnchor: new TableAnchorDTO(['id' => 1]),
                    rowsBefore: $query->pageIndex === null ? 0 : $query->pageIndex * $query->limit,
                );
            }
        };
    }
}

