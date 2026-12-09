<?php

declare(strict_types=1);

namespace Hilos\Tables\ChangeLog;

use Hilos\AdminViewMode\WireField;
use Hilos\Core\Browser\DTO\BrowserPageSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\Definition\ViewportTable;
use Hilos\Core\Table\DTO\TableAnchorDTO;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableRowMutationDTO;
use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Core\Table\Exception\TableRowKeyMissingException;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableWindowPlan;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryAnchor;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryFilter;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryRow;
use Hilos\Database\ChangeLog\Section\ChangeLogReadSnapshot;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Item\User as ObjectUser;
use Hilos\Database\View\Collection\ChangeLogEntries;
use Hilos\Hilos;
use Hilos\HilosException;

/** Server-windowed history of one journaled table, joined by the rows the journal publishes for it. */
class HilosChangeLogHistoryTable extends TableDefinition implements ViewportTable
{
    public const string TABLE = 'hilosChangeLogHistory';
    public const string FILTER_TABLE = 'table';
    public const string FILTER_RECORD = 'record';
    public const string FILTER_FIELD = 'field';
    public const string FILTER_PERIOD = 'period';

    private const string ROW_SLOT = 'history';
    private const int WINDOW_SIZE = 25;
    /** The order the history's SQL cuts a newest-first window by, in the names of its own boundaries. */
    private const array NEWEST_FIRST = [
        HilosChangeLogTableParts::ANCHOR_CREATED_AT => TableConstants::ORDER_DESC,
        HilosChangeLogTableParts::ANCHOR_ID => TableConstants::ORDER_DESC,
    ];
    /** The order the history's SQL cuts an oldest-first window by, in the names of its own boundaries. */
    private const array OLDEST_FIRST = [
        HilosChangeLogTableParts::ANCHOR_CREATED_AT => TableConstants::ORDER_ASC,
        HilosChangeLogTableParts::ANCHOR_ID => TableConstants::ORDER_ASC,
    ];

    /**
     * @param TableQueryDTO $query Window query
     * @return ?string Journaled table the window shows the history of, or null when it names none
     */
    public static function historyTable(TableQueryDTO $query): ?string
    {
        return HilosChangeLogTableParts::optionalFilter($query->filter[self::FILTER_TABLE] ?? null);
    }

    /** @return int Rows in the first window */
    public function windowSize(): int
    {
        return self::WINDOW_SIZE;
    }

    /** @return TableSortOrderDTO Default newest-first order */
    public function defaultSort(): ?TableSortOrderDTO
    {
        return TableSortOrderDTO::of(new TableSortDTO(
            HilosChangeLogHistoryTableRow::createdAt,
            TableConstants::ORDER_DESC,
        ));
    }

    /** @return ?TableRowMutationDTO Always null: no DB or RT source feeds this table, its rows arrive by publicationMutations() */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        return null;
    }

    /**
     * Builds what the journal rows of one receipt publish into a window of this history.
     *
     * Rows of other tables are cut away by the read itself; where each row lands is the window's
     * own decision, made by containsRow() and the place of the row.
     *
     * @param list<int> $entryIds Journal rows written under the receipt, of any table
     * @param TableQueryDTO $query Window the rows are published into; its table filter names the journaled table
     * @return list<TableRowMutationDTO> One Create per row of the window's table in the order given, none for a window
     *     without a table
     * @throws HilosException When the snapshot or journal, dictionary or person reads fail
     */
    public function publicationMutations(array $entryIds, TableQueryDTO $query): array
    {
        $table = self::historyTable($query);
        if ($table === null) {
            return [];
        }
        $mutations = [];
        foreach (Hilos::$db->changeLogEntries->historyRowsByIds($table, $entryIds) as $item) {
            $row = HilosChangeLogHistoryTableRow::fromItem($item);
            $mutations[] = $this->mutation(TableMutationType::Create, $row->getRowKey(), $row);
        }
        return $mutations;
    }

    /**
     * @param AbstractTableRow $row History row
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

    /** @return array<string, WireField> Origins of every history field */
    public function wireFields(): array
    {
        return [
            HilosChangeLogHistoryTableRow::rowKey => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::createdAt => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::recordKey => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::mutation => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::changes => WireField::each([
                HilosChangeLogHistoryTableRow::changeField => WireField::notPersonal(),
                HilosChangeLogHistoryTableRow::changeKind => WireField::notPersonal(),
                HilosChangeLogHistoryTableRow::changeOldPresent => WireField::notPersonal(),
                HilosChangeLogHistoryTableRow::changeNewPresent => WireField::notPersonal(),
                HilosChangeLogHistoryTableRow::changeOldValue => WireField::notPersonal(),
                HilosChangeLogHistoryTableRow::changeNewValue => WireField::notPersonal(),
                HilosChangeLogHistoryTableRow::changeCustomTriggerName => WireField::notPersonal(),
                HilosChangeLogHistoryTableRow::changeBodyOmitted => WireField::notPersonal(),
            ]),
            HilosChangeLogHistoryTableRow::receiptId => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::actorId => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::actorLabel => WireField::column(HilosDbContext::users, ObjectUser::name),
            HilosChangeLogHistoryTableRow::actorDeleted => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::subjectId => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::subjectLabel => WireField::column(HilosDbContext::users, ObjectUser::name),
            HilosChangeLogHistoryTableRow::subjectDeleted => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::channel => WireField::notPersonal(),
            HilosChangeLogHistoryTableRow::archivedReceiptMonth => WireField::notPersonal(),
        ];
    }

    /**
     * Answers whether the set a window describes holds one journal row, read through the filter its window is read through.
     *
     * @param string|int $rowKey Journal row number
     * @param TableQueryDTO $query Window query whose search and filters describe the set, its search scoped
     * @return ?bool Whether the row is in the set; false without SQL for a key that is no row number, a window without
     *     a table or a search hidden from the viewer
     * @throws InvalidArgumentException When the record filter or period is invalid, or the record key does not match the live primary key
     * @throws HilosException When the journal, dictionary, schema or person reads fail
     */
    public function containsRow(string|int $rowKey, TableQueryDTO $query): ?bool
    {
        $id = HilosChangeLogTableParts::rowNumber($rowKey);
        $filter = self::historyFilter($query);
        $table = self::historyTable($query);
        return $id !== null && $filter !== null && $table !== null
            && Hilos::$db->changeLogEntries->historyHolds($table, $filter, $id);
    }

    /**
     * Reads one journal row by its number from the journal's index instead of walking a history.
     *
     * The row number alone does not say which table's history holds the row, so the entry is read
     * first for its table and the row is then read the way that table's history serves it.
     *
     * @param string|int $rowKey Journal row number
     * @return ?AbstractTableRow The row as the history of its table shows it, or null when no journal row has the number
     * @throws HilosException When the snapshot or journal, dictionary or person reads fail
     */
    public function findRow(string|int $rowKey): ?AbstractTableRow
    {
        $id = HilosChangeLogTableParts::rowNumber($rowKey);
        if ($id === null) {
            return null;
        }
        return ChangeLogReadSnapshot::read(static function (array $months) use ($id): ?HilosChangeLogHistoryTableRow {
            $entry = Hilos::$db->changeLogEntries->sectionEntriesByIds([$id], false, $months)->get($id);
            $item = $entry === null ? null : Hilos::$db->changeLogEntries->historyRowsByIds($entry->table, [$id], $months)->get($id);
            return $item === null ? null : HilosChangeLogHistoryTableRow::fromItem($item);
        });
    }

    /**
     * Places one journal row against a window boundary by the lossless key the history's windows are cut by.
     *
     * @param AbstractTableRow $row History row to place
     * @param TableAnchorDTO $anchor Boundary in the history's own names: source moment and row number
     * @param TableQueryDTO $query Window query whose sort names the direction the place is read in
     * @return ?int Negative above the boundary, zero at it, positive below it, or null when anchorForRow() cannot
     *     name the row's place or the boundary lacks a component
     */
    public function placeRowAgainst(AbstractTableRow $row, TableAnchorDTO $anchor, TableQueryDTO $query): ?int
    {
        $place = $this->anchorForRow($row, $query);
        $order = self::keyOrder($query);
        return $place === null || $order === null ? null : HilosChangeLogTableParts::placeAgainst($place, $anchor, $order);
    }

    /**
     * Names the place of one journal row in the names its window boundaries are written in.
     *
     * The place is the row's source moment, not the display time it shows, so it is the very key
     * the window's boundaries and the next window's keyset are read by.
     *
     * @param AbstractTableRow $row History row to name the place of
     * @param TableQueryDTO $query Window query whose sort names the direction the place is read in
     * @return ?TableAnchorDTO Place of the row, or null when the window asked for no order or one over another field,
     *     or the row was read back from its payload and carries no source moment
     */
    public function anchorForRow(AbstractTableRow $row, TableQueryDTO $query): ?TableAnchorDTO
    {
        if (!$row instanceof HilosChangeLogHistoryTableRow || $row->sourceMoment === null || self::keyOrder($query) === null) {
            return null;
        }
        return self::anchorOf($row->sourceMoment, $row->rowKey);
    }

    /** @return array<string, string> Supported sort field and its journal column */
    protected function sortableFields(): array
    {
        return [HilosChangeLogHistoryTableRow::createdAt => 'created_at'];
    }

    /** @return array<string, string> Search fields scoped by the viewer's visible values */
    protected function searchableFields(): array
    {
        return [
            HilosChangeLogHistoryTableRow::actorId => 'actor_user_id',
            HilosChangeLogHistoryTableRow::subjectId => 'subject_user_id',
            HilosChangeLogHistoryTableRow::actorLabel => 'actor_name',
            HilosChangeLogHistoryTableRow::subjectLabel => 'subject_name',
        ];
    }

    /**
     * @param TableQueryDTO $query Scoped viewport request
     * @return TableSnapshotDTO Journal window read in one snapshot
     * @throws InvalidArgumentException When a filter or anchor is invalid
     * @throws HilosException When the snapshot or journal, dictionary, schema or person reads fail
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        $limit = $query->limit === TableConstants::NO_LIMIT
            ? ChangeLogEntries::MAX_WINDOW_ROWS : min($query->limit, ChangeLogEntries::MAX_WINDOW_ROWS);
        $served = $query->withLimit($limit);
        $filter = self::historyFilter($query);
        $anchor = $query->anchor === null ? null : self::readAnchor($query->anchor);
        $table = self::historyTable($query);
        if ($table === null || $filter === null) {
            return new TableSnapshotDTO(limit: $limit, rowsBefore: 0);
        }
        $newestFirst = self::newestFirst($query);
        return ChangeLogReadSnapshot::read(static function (array $months) use (
            $query, $table, $filter, $newestFirst, $anchor, $limit, $served,
        ): TableSnapshotDTO {
            $count = Hilos::$db->changeLogEntries->historyCount($table, $filter);
            $exact = $count <= TableConstants::COUNT_CEILING;
            $total = min($count, TableConstants::COUNT_CEILING);

            $direction = $query->anchorDirection;
            $skip = 0;
            $take = $limit;
            if ($query->pageIndex !== null) {
                $plan = TableWindowPlan::numberedSlice($query->pageIndex, $limit, $total, $exact);
                if ($plan === null) {
                    return new TableSnapshotDTO(
                        totalCount: $total, totalExact: $exact, limit: $limit,
                        rowsBefore: $exact ? TableWindowPlan::knownRowsBefore($served, null, $total) : null,
                    );
                }
                $direction = $plan['direction'];
                $skip = $plan['skip'];
                $take = $plan['take'];
            }
            $items = Hilos::$db->changeLogEntries->historyWindow(
                $table, $filter, $newestFirst, $anchor, $direction, $take, $skip, $months,
            );
            $first = $items->isEmpty() ? null : self::anchorFor($items->first());
            $last = $items->isEmpty() ? null : self::anchorFor($items->last());
            $rowsBefore = null;
            if ($exact) {
                $rowsBefore = TableWindowPlan::knownRowsBefore($served, $first, $total);
                if ($rowsBefore === null && $first !== null) {
                    $rowsBefore = Hilos::$db->changeLogEntries->historyCountBefore($table, $filter, $newestFirst, self::readAnchor($first));
                }
            }
            $rows = [];
            foreach ($items as $item) {
                $rows[] = HilosChangeLogHistoryTableRow::fromItem($item);
            }
            return new TableSnapshotDTO(
                rows: $rows,
                totalCount: $total,
                totalExact: $exact,
                limit: $limit,
                firstAnchor: $first,
                lastAnchor: $last,
                rowsBefore: $rowsBefore,
            );
        });
    }

    /** Configures the browser row representation. */
    protected function init(): void
    {
        $this->setRowClass(HilosChangeLogHistoryTableRow::class);
    }

    /**
     * Builds the set one window describes, but its table; query() and containsRow() both read it, so a row is placed in the set it is served from.
     *
     * @param TableQueryDTO $query Scoped viewport request
     * @return ?ChangeLogHistoryFilter Record, field, person and period filters, or null when the search names people
     *     hidden from the viewer
     * @throws InvalidArgumentException When the record filter or the period is invalid
     */
    private static function historyFilter(TableQueryDTO $query): ?ChangeLogHistoryFilter
    {
        $record = $query->filter[self::FILTER_RECORD] ?? null;
        if ($record !== null && (!is_array($record) || $record === [] || !array_is_list($record)
            || array_filter($record, static fn(mixed $part): bool => !is_int($part) && !is_string($part)) !== [])) {
            throw new InvalidArgumentException('Change log history record filter must be a list of key parts');
        }
        $who = HilosChangeLogTableParts::who($query);
        $since = HilosChangeLogTableParts::since($query->filter[self::FILTER_PERIOD] ?? null);
        return $who === false ? null : new ChangeLogHistoryFilter(
            recordKey: $record,
            field: HilosChangeLogTableParts::optionalFilter($query->filter[self::FILTER_FIELD] ?? null),
            who: $who,
            since: $since,
        );
    }

    /** @return bool Whether the window runs newest first: by default and when the When header asks for descending */
    private static function newestFirst(TableQueryDTO $query): bool
    {
        return $query->sort === null || $query->sort->last()->direction === TableConstants::ORDER_DESC;
    }

    /**
     * @param TableQueryDTO $query Window query whose sort names the direction
     * @return ?array<string, string> Key order the window is cut by, or null when it asked for no order or one over
     *     another field
     */
    private static function keyOrder(TableQueryDTO $query): ?array
    {
        $sort = $query->sort;
        if ($sort === null || count($sort->components) !== 1 || $sort->last()->field !== HilosChangeLogHistoryTableRow::createdAt) {
            return null;
        }
        return self::newestFirst($query) ? self::NEWEST_FIRST : self::OLDEST_FIRST;
    }

    /**
     * @param TableAnchorDTO $anchor Browser-returned boundary
     * @return ChangeLogHistoryAnchor Reader key
     * @throws InvalidArgumentException When any key component is invalid
     */
    private static function readAnchor(TableAnchorDTO $anchor): ChangeLogHistoryAnchor
    {
        return new ChangeLogHistoryAnchor(
            HilosChangeLogTableParts::readAnchorTime($anchor),
            HilosChangeLogTableParts::readAnchorId($anchor),
        );
    }

    /** @return TableAnchorDTO Lossless key of a journal row */
    private static function anchorFor(ChangeLogHistoryRow $item): TableAnchorDTO
    {
        return self::anchorOf($item->entry->createdAt, $item->entry->id);
    }

    /**
     * @param int $moment UTC source epoch milliseconds
     * @param int $id Journal row number
     * @return TableAnchorDTO Lossless key in the history's own boundary names
     */
    private static function anchorOf(int $moment, int $id): TableAnchorDTO
    {
        return new TableAnchorDTO([
            HilosChangeLogTableParts::ANCHOR_CREATED_AT => HilosChangeLogTableParts::anchorTime($moment),
            HilosChangeLogTableParts::ANCHOR_ID => $id,
        ]);
    }
}
