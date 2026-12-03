<?php

declare(strict_types=1);

namespace Hilos\Tables\ChangeLog;

use Hilos\AdminViewMode\WireField;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\Browser\Config\BrowserTableConfigKey;
use Hilos\Core\Browser\Config\BrowserTableFieldKey;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\Definition\ViewportTable;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\Exception\TableSearchFieldUnknownException;
use Hilos\Core\Table\Exception\TableSearchNotSupportedException;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Item\ChangeLogBatch as ObjectChangeLogBatch;
use Hilos\Database\View\Item\ChangeLogBatch;
use Hilos\Hilos;

/** In-memory windows over archive batches, one row per UTC receipt month. */
class HilosChangeLogBatchesTable extends TableDefinition implements ViewportTable
{
    public const string TABLE = 'hilosChangeLogBatches';

    public const string ROW_SLOT = 'batch';

    public const string FILTER_RETURNED = 'returned';

    private const int WINDOW_SIZE = 25;

    public const array BROWSER = [
        BrowserTableConfigKey::SOURCES => [
            [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => HilosDbContext::changeLogBatches],
        ],
        BrowserTableConfigKey::ROWS => [
            [
                BrowserTableFieldKey::SOURCE => [
                    BrowserSourceKey::TYPE => BrowserSourceType::DB,
                    BrowserSourceKey::KEY => HilosDbContext::changeLogBatches,
                ],
                BrowserTableFieldKey::ROW_KEY => ObjectChangeLogBatch::month,
                BrowserTableFieldKey::FIELDS => [
                    ObjectChangeLogBatch::month => HilosChangeLogBatchesTableRow::month,
                    ObjectChangeLogBatch::state => HilosChangeLogBatchesTableRow::state,
                    ObjectChangeLogBatch::entries => HilosChangeLogBatchesTableRow::entries,
                    ObjectChangeLogBatch::database_bytes => HilosChangeLogBatchesTableRow::databaseBytes,
                    ObjectChangeLogBatch::file_bytes => HilosChangeLogBatchesTableRow::fileBytes,
                    ObjectChangeLogBatch::protected_from_night => HilosChangeLogBatchesTableRow::protectedFromNight,
                ],
                BrowserTableFieldKey::COMPUTED => [
                    HilosChangeLogBatchesTableRow::canReturn,
                    HilosChangeLogBatchesTableRow::canSendBack,
                    HilosChangeLogBatchesTableRow::returnRefusal,
                ],
            ],
        ],
    ];

    /**
     * @return int Rows in the first window
     */
    public function windowSize(): int
    {
        return self::WINDOW_SIZE;
    }

    /**
     * @return TableSortOrderDTO Newest receipt month first
     */
    public function defaultSort(): TableSortOrderDTO
    {
        return TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogBatchesTableRow::month, TableConstants::ORDER_DESC));
    }

    /**
     * Stored columns keep the entity's not-personal verdict. Availability and refusal words are computed.
     *
     * @return array<string, WireField> Row field to where it comes from
     */
    public function wireFields(): array
    {
        return [
            HilosChangeLogBatchesTableRow::month => WireField::column(
                HilosDbContext::changeLogBatches,
                ObjectChangeLogBatch::month,
            ),
            HilosChangeLogBatchesTableRow::state => WireField::column(
                HilosDbContext::changeLogBatches,
                ObjectChangeLogBatch::state,
            ),
            HilosChangeLogBatchesTableRow::entries => WireField::column(
                HilosDbContext::changeLogBatches,
                ObjectChangeLogBatch::entries,
            ),
            HilosChangeLogBatchesTableRow::databaseBytes => WireField::column(
                HilosDbContext::changeLogBatches,
                ObjectChangeLogBatch::database_bytes,
            ),
            HilosChangeLogBatchesTableRow::fileBytes => WireField::column(
                HilosDbContext::changeLogBatches,
                ObjectChangeLogBatch::file_bytes,
            ),
            HilosChangeLogBatchesTableRow::protectedFromNight => WireField::column(
                HilosDbContext::changeLogBatches,
                ObjectChangeLogBatch::protected_from_night,
            ),
            HilosChangeLogBatchesTableRow::canReturn => WireField::notPersonal(),
            HilosChangeLogBatchesTableRow::canSendBack => WireField::notPersonal(),
            HilosChangeLogBatchesTableRow::returnRefusal => WireField::notPersonal(),
        ];
    }

    /**
     * @param SourceChange $change Committed source mutation
     * @return ?TableRowMutationDTO Current batch row, deletion or clear, or null when the source is not this collection
     * @throws DatabaseException When the changed batch cannot be read
     * @throws LogicException When the batch collection is not configured
     * @throws InvalidArgumentException When a loaded batch has the wrong type
     * @throws InvalidFormatException When a refused batch has an invalid month or file version
     */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        if (!$change->isDb() || $change->sourceKey !== HilosDbContext::changeLogBatches) {
            return null;
        }
        if ($change->mutationType === TableMutationType::Clear) {
            return $this->mutation(TableMutationType::Clear, self::TABLE);
        }
        $month = $change->sourceId;
        if ($change->mutationType === TableMutationType::Delete || !isset(Hilos::$db->changeLogBatches[$month])) {
            return $this->mutation(TableMutationType::Delete, $month);
        }

        return $this->mutation(
            $change->mutationType,
            $month,
            HilosChangeLogBatchesTableRow::fromBatch(Hilos::$db->changeLogBatches[$month]),
        );
    }

    /**
     * The month stays a string. A receipt month is not an integer id.
     *
     * @param SourceChange $change Committed source mutation
     * @return int|string|null Affected month, or null when unrelated or cleared
     */
    public function rowKeyForSourceEvent(SourceChange $change): int|string|null
    {
        return $change->isDb() && $change->sourceKey === HilosDbContext::changeLogBatches
            && $change->mutationType !== TableMutationType::Clear ? $change->sourceId : null;
    }

    /**
     * @param AbstractTableRow $row Batch row from this table's window or mutation
     * @return array{rowKey: int|string, sources: array<string, mixed>} Browser row envelope
     * @throws TableRowKeyMissingException When the row has no stable key
     */
    public function browserRow(AbstractTableRow $row): array
    {
        return [
            BrowserPageSignalData::rowKey => $row->requireRowKey(),
            BrowserPageSignalData::sources => [self::ROW_SLOT => $row->toArray()],
        ];
    }

    /**
     * One batch by its month, narrowed the way the window is. A missing month is not in the set.
     *
     * @param string|int $rowKey UTC receipt month
     * @param TableQueryDTO $query Window query whose filter and search describe the set
     * @return ?bool Whether the batch is in the set; this table always knows
     * @throws DatabaseException When the batch cannot be read
     * @throws LogicException When the batch collection is not configured
     * @throws InvalidArgumentException When a loaded batch has the wrong type, or the returned filter is unknown
     * @throws TableSearchNotSupportedException When a term arrives and this table declares no searchable fields
     * @throws TableSearchFieldUnknownException When a declared field is carried by no row of the set
     * @throws InvalidFormatException When a refused batch has an invalid month or file version
     */
    public function containsRow(string|int $rowKey, TableQueryDTO $query): ?bool
    {
        if (!is_string($rowKey) || !isset(Hilos::$db->changeLogBatches[$rowKey])) {
            return false;
        }
        $batch = Hilos::$db->changeLogBatches[$rowKey];

        return $this->containsRowInMemory(
            $this->narrow([HilosChangeLogBatchesTableRow::fromBatch($batch)->toArray()], $query),
            $batch->month,
            $this->scopeSearch($query),
        );
    }

    /**
     * @param string|int $rowKey UTC receipt month
     * @return ?AbstractTableRow Current row, including one outside the visible window
     * @throws DatabaseException When the batch cannot be read
     * @throws LogicException When the batch collection is not configured
     * @throws InvalidArgumentException When a loaded batch has the wrong type
     * @throws InvalidFormatException When a refused batch has an invalid month or file version
     */
    public function findRow(string|int $rowKey): ?AbstractTableRow
    {
        if (!is_string($rowKey) || !isset(Hilos::$db->changeLogBatches[$rowKey])) {
            return null;
        }

        return HilosChangeLogBatchesTableRow::fromBatch(Hilos::$db->changeLogBatches[$rowKey]);
    }

    /**
     * @return array<string, string> Sortable batch fields, each ordered by itself
     */
    protected function sortableFields(): array
    {
        return [
            HilosChangeLogBatchesTableRow::month => HilosChangeLogBatchesTableRow::month,
            HilosChangeLogBatchesTableRow::entries => HilosChangeLogBatchesTableRow::entries,
            HilosChangeLogBatchesTableRow::databaseBytes => HilosChangeLogBatchesTableRow::databaseBytes,
            HilosChangeLogBatchesTableRow::fileBytes => HilosChangeLogBatchesTableRow::fileBytes,
        ];
    }

    /**
     * @return array<string, string> Month searched as a substring of YYYY-MM
     */
    protected function searchableFields(): array
    {
        return [HilosChangeLogBatchesTableRow::month => HilosChangeLogBatchesTableRow::month];
    }

    /**
     * A batch with no archive file yet sorts after every batch that has one, in either direction.
     *
     * @return bool Keep a null file size last
     */
    protected function inMemoryNullsLast(): bool
    {
        return true;
    }

    /**
     * Every batch is one row per month, so the window is filtered in memory.
     *
     * @param TableQueryDTO $query Window query, its search already scoped
     * @return TableSnapshotDTO Batches window
     * @throws DatabaseException When the batches cannot be read
     * @throws LogicException When the batch collection is not configured
     * @throws InvalidArgumentException When a loaded batch has the wrong type, or the returned filter is unknown
     * @throws TableSearchNotSupportedException When a term arrives and this table declares no searchable fields
     * @throws TableSearchFieldUnknownException When a declared field is carried by no row of the set
     * @throws ValidationException When a collection-specific window filter is malformed
     * @throws InvalidFormatException When a refused batch has an invalid month or file version
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        return $this->filterInMemory($this->narrow($this->batchRows(), $query), $query);
    }

    /** Configures the batch row. Writes belong to the archive owner. */
    protected function init(): void
    {
        $this->setRowClass(HilosChangeLogBatchesTableRow::class);
    }

    /**
     * @return list<array<string, mixed>> Every batch, with no window filter applied yet
     * @throws DatabaseException When the batches cannot be read
     * @throws LogicException When the batch collection is not configured
     * @throws InvalidArgumentException When a loaded batch has the wrong type
     * @throws TableSearchNotSupportedException When a term arrives and this table declares no searchable fields
     * @throws TableSearchFieldUnknownException When a declared field names no column of the entity
     * @throws ValidationException When a collection-specific window filter is malformed
     * @throws InvalidFormatException When a refused batch has an invalid month or file version
     */
    protected function batchRows(): array
    {
        $result = Hilos::$db->changeLogBatches->queryPageItems(new TableQueryDTO());

        return array_map(
            static fn (ChangeLogBatch $batch): array => HilosChangeLogBatchesTableRow::fromBatch($batch)->toArray(),
            $result[TableConstants::RESULT_KEY_ROWS],
        );
    }

    /**
     * Absent or false keeps every batch. True keeps returned and returning. Anything else is refused.
     *
     * @param list<array<string, mixed>> $rows Every batch
     * @param TableQueryDTO $query Viewport filter map
     * @return list<array<string, mixed>> Batches the filter keeps
     * @throws InvalidArgumentException When the returned filter is unknown
     */
    private function narrow(array $rows, TableQueryDTO $query): array
    {
        if (!array_key_exists(self::FILTER_RETURNED, $query->filter)) {
            return $rows;
        }
        $returned = $query->filter[self::FILTER_RETURNED];
        if ($returned === false) {
            return $rows;
        }
        if ($returned !== true) {
            throw new InvalidArgumentException('Unknown change log batch filter');
        }

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => $row[HilosChangeLogBatchesTableRow::state] === ChangeLogBatchState::Returned->value
                || $row[HilosChangeLogBatchesTableRow::state] === ChangeLogBatchState::Returning->value,
        ));
    }
}
