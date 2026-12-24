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
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedAnchor;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedFilter;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItem;
use Hilos\Database\ChangeLog\Section\ChangeLogFeedItemKind;
use Hilos\Database\ChangeLog\Section\ChangeLogReadSnapshot;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Item\User as ObjectUser;
use Hilos\Database\View\Collection\ChangeLogEntries;
use Hilos\Core\Table\TableWindowPlan;
use Hilos\Hilos;
use Hilos\HilosException;

/** Server-windowed feed of nonempty receipts and bare journal writes, newest first, joined by rows the journal publishes. */
class HilosChangeLogFeedTable extends TableDefinition implements ViewportTable
{
    public const string TABLE = 'hilosChangeLogFeed';
    public const string FILTER_CHANNEL = 'channel';
    public const string FILTER_TABLE = 'table';
    public const string FILTER_PERIOD = 'period';

    private const string ROW_SLOT = 'feed';
    private const int WINDOW_SIZE = 25;
    /** The one order the feed's SQL cuts its windows by, in the names of its own boundaries. */
    private const array KEY_ORDER = [
        HilosChangeLogTableParts::ANCHOR_CREATED_AT => TableConstants::ORDER_DESC,
        HilosChangeLogTableParts::ANCHOR_KIND => TableConstants::ORDER_ASC,
        HilosChangeLogTableParts::ANCHOR_ID => TableConstants::ORDER_DESC,
    ];

    /**
     * @param TableQueryDTO $query Window query
     * @return ?string Journaled table the window's set is cut to, or null for every table
     */
    public static function feedTable(TableQueryDTO $query): ?string
    {
        return HilosChangeLogTableParts::optionalFilter($query->filter[self::FILTER_TABLE] ?? null);
    }

    /** @return int Rows in the first window */
    public function windowSize(): int
    {
        return self::WINDOW_SIZE;
    }

    /**
     * Declares the one order the feed runs in, so that a window knows where a published row lands.
     *
     * A window asking for another order is still cut newest first. Live placement uses the order
     * reported by that window.
     *
     * @return TableSortOrderDTO Newest first
     */
    public function defaultSort(): ?TableSortOrderDTO
    {
        return TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogFeedTableRow::createdAt, TableConstants::ORDER_DESC));
    }

    /** @return ?TableRowMutationDTO Always null: no DB or RT source feeds this table, its rows arrive by publicationMutations() */
    public function buildMutationForSourceEvent(SourceChange $change): ?TableRowMutationDTO
    {
        return null;
    }

    /**
     * Builds what one write to the journal publishes into a window of this feed.
     *
     * Where the row lands is the window's own decision, made by containsRow() and the place of the
     * row; this only reads the row as the feed shows it.
     *
     * @param ChangeLogFeedItemKind $kind Receipt or bare entry
     * @param int $id Row number of that kind
     * @param bool $first Whether this is the row's first publication: Create, otherwise Update
     * @return list<TableRowMutationDTO> The row's one mutation, or none for an empty receipt or an entry that is not bare
     * @throws HilosException When the journal or person reads fail
     */
    public function publicationMutations(ChangeLogFeedItemKind $kind, int $id, bool $first): array
    {
        $item = Hilos::$db->changeLogReceipts->feedItem($kind, $id);
        if ($item === null) {
            return [];
        }
        $row = HilosChangeLogFeedTableRow::fromItem($item);
        return [$this->mutation($first ? TableMutationType::Create : TableMutationType::Update, $row->getRowKey(), $row)];
    }

    /**
     * @param AbstractTableRow $row Feed row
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

    /** @return array<string, WireField> Origins of every feed field */
    public function wireFields(): array
    {
        return [
            HilosChangeLogFeedTableRow::rowKey => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::kind => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::receiptId => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::entryId => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::createdAt => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::actorId => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::actorLabel => WireField::column(HilosDbContext::users, ObjectUser::name),
            HilosChangeLogFeedTableRow::actorDeleted => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::subjectId => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::subjectLabel => WireField::column(HilosDbContext::users, ObjectUser::name),
            HilosChangeLogFeedTableRow::subjectDeleted => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::channel => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::action => WireField::notPersonal(),
            HilosChangeLogFeedTableRow::touched => WireField::each([
                HilosChangeLogFeedTableRow::touchedTable => WireField::notPersonal(),
                HilosChangeLogFeedTableRow::touchedRecords => WireField::notPersonal(),
                HilosChangeLogFeedTableRow::touchedRecordKey => WireField::notPersonal(),
                HilosChangeLogFeedTableRow::touchedMutation => WireField::notPersonal(),
                HilosChangeLogFeedTableRow::touchedChangedFields => WireField::notPersonal(),
            ]),
            HilosChangeLogFeedTableRow::archivedReceiptMonth => WireField::notPersonal(),
        ];
    }

    /**
     * Answers whether the set a window describes holds one feed row, read through the filter its window is read through.
     *
     * @param string|int $rowKey Feed row key, "receipt:<id>" or "entry:<id>"
     * @param TableQueryDTO $query Window query whose search and filters describe the set, its search scoped
     * @return ?bool Whether the row is in the set; false without SQL for a key no feed row carries or a search hidden
     *     from the viewer
     * @throws InvalidArgumentException When the channel or period filter is invalid
     * @throws HilosException When the snapshot or journal or person reads fail
     */
    public function containsRow(string|int $rowKey, TableQueryDTO $query): ?bool
    {
        $key = HilosChangeLogFeedTableRow::readRowKey($rowKey);
        $filter = self::feedFilter($query);
        return $key !== null && $filter !== null && Hilos::$db->changeLogReceipts->feedHolds($filter, $key[0], $key[1]);
    }

    /**
     * Reads one feed row by its key from the journal's index instead of walking the feed.
     *
     * @param string|int $rowKey Feed row key, "receipt:<id>" or "entry:<id>"
     * @return ?AbstractTableRow The row as the feed shows it, or null for a key no feed row carries, an empty receipt
     *     or an entry that is not bare
     * @throws HilosException When the snapshot or journal or person reads fail
     */
    public function findRow(string|int $rowKey): ?AbstractTableRow
    {
        $key = HilosChangeLogFeedTableRow::readRowKey($rowKey);
        $item = $key === null ? null : Hilos::$db->changeLogReceipts->feedItem($key[0], $key[1]);
        return $item === null ? null : HilosChangeLogFeedTableRow::fromItem($item);
    }

    /**
     * Places one feed row against a window boundary by the lossless key the feed's windows are cut by.
     *
     * @param AbstractTableRow $row Feed row to place
     * @param TableAnchorDTO $anchor Boundary in the feed's own names: source moment, kind and row number
     * @param TableQueryDTO $query Window query whose sort names the order the place is read in
     * @return ?int Negative above the boundary, zero at it, positive below it, or null when anchorForRow() cannot
     *     name the row's place or the boundary lacks a component
     */
    public function placeRowAgainst(AbstractTableRow $row, TableAnchorDTO $anchor, TableQueryDTO $query): ?int
    {
        $place = $this->anchorForRow($row, $query);
        return $place === null ? null : HilosChangeLogTableParts::placeAgainst($place, $anchor, self::KEY_ORDER);
    }

    /**
     * Names the place of one feed row in the names its window boundaries are written in.
     *
     * The place is the row's source moment, not the display time it shows, so it is the very key
     * the window's boundaries and the next window's keyset are read by.
     *
     * @param AbstractTableRow $row Feed row to name the place of
     * @param TableQueryDTO $query Window query whose sort names the order the place is read in
     * @return ?TableAnchorDTO Place of the row, or null when the window runs in an order other than the declared one,
     *     or the row was read back from its payload and carries no source moment
     */
    public function anchorForRow(AbstractTableRow $row, TableQueryDTO $query): ?TableAnchorDTO
    {
        if (!$row instanceof HilosChangeLogFeedTableRow || $row->sourceMoment === null
            || $query->sort?->toArray() !== $this->defaultSort()?->toArray()) {
            return null;
        }
        $key = HilosChangeLogFeedTableRow::readRowKey($row->rowKey);
        return $key === null ? null : self::anchorOf($row->sourceMoment, $key[0], $key[1]);
    }

    /** @return array<string, string> The time the one declared order runs by, named for the sort vocabulary */
    protected function sortableFields(): array
    {
        return [HilosChangeLogFeedTableRow::createdAt => 'created_at'];
    }

    /** @return array<string, string> Search fields scoped by the viewer's visible values */
    protected function searchableFields(): array
    {
        return [
            HilosChangeLogFeedTableRow::actorId => 'actor_user_id',
            HilosChangeLogFeedTableRow::subjectId => 'subject_user_id',
            HilosChangeLogFeedTableRow::actorLabel => 'actor_name',
            HilosChangeLogFeedTableRow::subjectLabel => 'subject_name',
        ];
    }

    /**
     * Reads one window newest first, whatever order the request names.
     *
     * @param TableQueryDTO $query Scoped viewport request
     * @return TableSnapshotDTO Journal window read in one snapshot
     * @throws InvalidArgumentException When a filter or anchor is invalid
     * @throws HilosException When the snapshot or journal or person reads fail
     */
    protected function query(TableQueryDTO $query): TableSnapshotDTO
    {
        $limit = $query->limit === TableConstants::NO_LIMIT
            ? ChangeLogEntries::MAX_WINDOW_ROWS : min($query->limit, ChangeLogEntries::MAX_WINDOW_ROWS);
        $served = $query->withLimit($limit)->withVisibleSort($this->defaultSort());
        $filter = self::feedFilter($query);
        $anchor = $query->anchor === null ? null : self::readAnchor($query->anchor);
        if ($filter === null) {
            return new TableSnapshotDTO(limit: $limit, rowsBefore: 0, appliedQuery: $served);
        }
        return ChangeLogReadSnapshot::read(static function (array $months) use ($query, $filter, $anchor, $limit, $served): TableSnapshotDTO {
            $count = Hilos::$db->changeLogReceipts->feedCount($filter, openReceiptMonths: $months);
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
                        appliedQuery: $served,
                    );
                }
                $direction = $plan['direction'];
                $skip = $plan['skip'];
                $take = $plan['take'];
            }
            $items = Hilos::$db->changeLogReceipts->feedWindow($filter, $anchor, $direction, $take, $skip, $months);
            $first = $items->isEmpty() ? null : self::anchorFor($items->first());
            $last = $items->isEmpty() ? null : self::anchorFor($items->last());
            $rowsBefore = null;
            if ($exact) {
                $rowsBefore = TableWindowPlan::knownRowsBefore($served, $first, $total);
                if ($rowsBefore === null && $first !== null) {
                    $rowsBefore = Hilos::$db->changeLogReceipts->feedCountBefore($filter, self::readAnchor($first), openReceiptMonths: $months);
                }
            }
            $rows = [];
            foreach ($items as $item) {
                $rows[] = HilosChangeLogFeedTableRow::fromItem($item);
            }
            return new TableSnapshotDTO(
                rows: $rows,
                totalCount: $total,
                totalExact: $exact,
                limit: $limit,
                firstAnchor: $served->sort === null ? null : $first,
                lastAnchor: $served->sort === null ? null : $last,
                rowsBefore: $rowsBefore,
                appliedQuery: $served,
            );
        });
    }

    /** Configures the browser row representation. */
    protected function init(): void
    {
        $this->setRowClass(HilosChangeLogFeedTableRow::class);
    }

    /**
     * Builds the set one window describes; query() and containsRow() both read it, so a row is placed in the set it is served from.
     *
     * @param TableQueryDTO $query Scoped viewport request
     * @return ?ChangeLogFeedFilter Receipt and bare-entry filters, or null when the search names people hidden from the viewer
     * @throws InvalidArgumentException When the channel or period filter is invalid
     */
    private static function feedFilter(TableQueryDTO $query): ?ChangeLogFeedFilter
    {
        $who = HilosChangeLogTableParts::who($query);
        $filter = new ChangeLogFeedFilter(
            who: $who === false ? null : $who,
            channel: HilosChangeLogTableParts::optionalFilter($query->filter[self::FILTER_CHANNEL] ?? null),
            table: self::feedTable($query),
            since: HilosChangeLogTableParts::since($query->filter[self::FILTER_PERIOD] ?? null),
        );
        return $who === false ? null : $filter;
    }

    /**
     * @param TableAnchorDTO $anchor Browser-returned boundary
     * @return ChangeLogFeedAnchor Reader key
     * @throws InvalidArgumentException When any key component is invalid
     */
    private static function readAnchor(TableAnchorDTO $anchor): ChangeLogFeedAnchor
    {
        $kind = $anchor->values[HilosChangeLogTableParts::ANCHOR_KIND] ?? null;
        if (!is_string($kind) || ChangeLogFeedItemKind::tryFrom($kind) === null) {
            throw new InvalidArgumentException('Change log feed anchor carries no kind');
        }
        return new ChangeLogFeedAnchor(
            HilosChangeLogTableParts::readAnchorTime($anchor),
            ChangeLogFeedItemKind::from($kind),
            HilosChangeLogTableParts::readAnchorId($anchor),
        );
    }

    /** @return TableAnchorDTO Lossless key of a feed item */
    private static function anchorFor(ChangeLogFeedItem $item): TableAnchorDTO
    {
        return self::anchorOf($item->createdAt, $item->kind, $item->receipt?->id ?? $item->entry?->id);
    }

    /**
     * @param int $moment UTC source epoch milliseconds
     * @param ChangeLogFeedItemKind $kind Receipt or bare entry
     * @param ?int $id Row number of that kind
     * @return TableAnchorDTO Lossless key in the feed's own boundary names
     */
    private static function anchorOf(int $moment, ChangeLogFeedItemKind $kind, ?int $id): TableAnchorDTO
    {
        return new TableAnchorDTO([
            HilosChangeLogTableParts::ANCHOR_CREATED_AT => HilosChangeLogTableParts::anchorTime($moment),
            HilosChangeLogTableParts::ANCHOR_KIND => $kind->value,
            HilosChangeLogTableParts::ANCHOR_ID => $id,
        ]);
    }
}
