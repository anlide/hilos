<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\AdminViewMode\WireField;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Table\DTO\TableAnchorDTO;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\Section\ChangeLogEntry;
use Hilos\Database\ChangeLog\Section\ChangeLogFieldChange;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryRow;
use Hilos\Database\ChangeLog\Section\ChangeLogPerson;
use Hilos\Database\ChangeLog\Section\ChangeLogReceiptHeader;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTable;
use Hilos\Tables\ChangeLog\HilosChangeLogHistoryTableRow;
use Hilos\Tables\ChangeLog\HilosChangeLogPeriod;
use Hilos\Tables\ChangeLog\HilosChangeLogTableParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** History rows keep field presence and omit long bodies on the browser wire. */
final class HilosChangeLogHistoryTableTest extends TestCase
{
    public function testHistoryRowRoundTripsItsChangesAndAttribution(): void
    {
        $time = 1791540672123;
        $entry = new ChangeLogEntry(9, $time, 7, 'bot', [3], 'update', [
            new ChangeLogFieldChange('name', 'inline', true, true, 'old', 'new', false, customTriggerName: 'SetBotName'),
            new ChangeLogFieldChange('body', 'long', true, true, null, null, true),
        ]);
        $header = new ChangeLogReceiptHeader(
            7, $time, new ChangeLogPerson(4, 'Deleted user #4', true), null, null, 'web', 'bot.update', null, null,
        );
        $row = HilosChangeLogHistoryTableRow::fromItem(new ChangeLogHistoryRow($entry, $header));
        self::assertSame(9, $row->getRowKey());
        self::assertSame('2026-10-09T10:11:12.123Z', $row->createdAt);
        self::assertTrue($row->actorDeleted);
        self::assertSame('long', $row->changes[1]['kind']);
        self::assertTrue($row->changes[1]['bodyOmitted']);
        self::assertSame(['SetBotName', null], array_column($row->changes, 'customTriggerName'));
        self::assertNull($row->archivedReceiptMonth);
        self::assertArrayNotHasKey('id', $row->toArray());
        self::assertSame($row->toArray(), HilosChangeLogHistoryTableRow::fromArray($row->toArray())->toArray());
        $wireFields = new HilosChangeLogHistoryTable()->wireFields();
        self::assertSame(array_keys($row->toArray()), array_keys($wireFields));
        self::assertEquals(WireField::notPersonal(), $wireFields[HilosChangeLogHistoryTableRow::changes]->fields['customTriggerName']);
        self::assertSame(TableConstants::ORDER_DESC, new HilosChangeLogHistoryTable()->defaultSort()->last()->direction);
    }

    public function testArchivedReceiptMonthRoundTripsAndRefusesAnInvalidMonth(): void
    {
        $row = HilosChangeLogHistoryTableRow::fromItem(new ChangeLogHistoryRow(
            new ChangeLogEntry(9, 1791504000000, null, 'bot', [3], 'delete', [], '2026-08'), null,
        ));
        self::assertNull($row->receiptId);
        self::assertSame('2026-08', $row->archivedReceiptMonth);
        $data = $row->toArray();
        self::assertSame($data, HilosChangeLogHistoryTableRow::fromArray($data)->toArray());
        $data[HilosChangeLogHistoryTableRow::archivedReceiptMonth] = '2026-13';
        $this->expectException(InvalidFormatException::class);
        HilosChangeLogHistoryTableRow::fromArray($data);
    }

    public function testMalformedChangeItemIsRefused(): void
    {
        $time = 1791504000000;
        $row = HilosChangeLogHistoryTableRow::fromItem(new ChangeLogHistoryRow(
            new ChangeLogEntry(9, $time, null, 'bot', [3], 'delete', []), null,
        ));
        $data = $row->toArray();
        $data[HilosChangeLogHistoryTableRow::changes] = [3];
        $this->expectException(InvalidFormatException::class);
        HilosChangeLogHistoryTableRow::fromArray($data);
    }

    public function testMissingTableIsAnEmptyWindowWithoutSql(): void
    {
        $page = new HilosChangeLogHistoryTable()->getPage(new TableQueryDTO());
        self::assertSame([], $page->rows);
        self::assertSame(0, $page->totalCount);
        self::assertSame(0, $page->rowsBefore);
    }

    public function testInvalidPeriodIsRefusedEvenWithoutTable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HilosChangeLogHistoryTable()->getPage(new TableQueryDTO(filter: [
            HilosChangeLogHistoryTable::FILTER_PERIOD => 'year',
        ]));
    }

    public function testBadRecordFilterIsRefusedBeforeSql(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HilosChangeLogHistoryTable()->getPage(new TableQueryDTO(filter: [
            HilosChangeLogHistoryTable::FILTER_TABLE => 'bot',
            HilosChangeLogHistoryTable::FILTER_RECORD => ['id' => 3],
        ]));
    }

    public function testPeriodBoundsAndUnknownValue(): void
    {
        $now = new DateTimeImmutable('2026-10-09 12:00:00', new DateTimeZone('UTC'));
        self::assertSame('2026-10-09 11:00:00', HilosChangeLogPeriod::HOUR->since($now)->format('Y-m-d H:i:s'));
        self::assertSame('2026-09-09 12:00:00', HilosChangeLogPeriod::MONTH->since($now)->format('Y-m-d H:i:s'));
        $this->expectException(InvalidArgumentException::class);
        HilosChangeLogTableParts::since('year');
    }

    public function testContainsRowWithoutTableIsNotInTheSetWithoutSql(): void
    {
        self::assertFalse(new HilosChangeLogHistoryTable()->containsRow(9, new TableQueryDTO()));
    }

    public function testContainsRowRefusesSearchHiddenFromViewerWithoutSql(): void
    {
        $table = new HilosChangeLogHistoryTable();
        $query = $table->scopeSearch(new TableQueryDTO(
            search: 'Ada',
            filter: [HilosChangeLogHistoryTable::FILTER_TABLE => 'bot'],
            shownFields: [HilosChangeLogHistoryTableRow::actorId, HilosChangeLogHistoryTableRow::subjectId],
        ));
        self::assertFalse($table->containsRow(9, $query));
    }

    /** @param string|int $rowKey A key that is no journal row number */
    #[DataProvider('foreignRowKeys')]
    public function testForeignRowKeyIsNoHistoryRowWithoutSql(string|int $rowKey): void
    {
        $table = new HilosChangeLogHistoryTable();
        self::assertFalse($table->containsRow($rowKey, new TableQueryDTO(filter: [HilosChangeLogHistoryTable::FILTER_TABLE => 'bot'])));
        self::assertNull($table->findRow($rowKey));
    }

    /** @return array<string, array{string|int}> Zero, a negative, a feed key and a non-decimal number */
    public static function foreignRowKeys(): array
    {
        return ['zero' => [0], 'negative' => [-9], 'feed key' => ['entry:9'], 'leading zero' => ['09']];
    }

    public function testContainsRowRefusesBadRecordFilterLikeTheWindow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HilosChangeLogHistoryTable()->containsRow(9, new TableQueryDTO(filter: [
            HilosChangeLogHistoryTable::FILTER_TABLE => 'bot',
            HilosChangeLogHistoryTable::FILTER_RECORD => ['id' => 3],
        ]));
    }

    public function testPublicationIntoWindowWithoutTableIsEmptyWithoutSql(): void
    {
        self::assertSame([], new HilosChangeLogHistoryTable()->publicationMutations([9, 10], new TableQueryDTO()));
    }

    public function testRowPlaceIsItsLosslessSourceKeyNotItsDisplayTime(): void
    {
        $table = new HilosChangeLogHistoryTable();
        $row = self::historyRow(9, self::time());
        self::assertSame([
            HilosChangeLogTableParts::ANCHOR_CREATED_AT => 1791540672123,
            HilosChangeLogTableParts::ANCHOR_ID => 9,
        ], $table->anchorForRow($row, self::ordered(TableConstants::ORDER_DESC))?->values);
        self::assertArrayNotHasKey('sourceMoment', $row->toArray());
        $readBack = HilosChangeLogHistoryTableRow::fromArray($row->toArray());
        self::assertNull($table->anchorForRow($readBack, self::ordered(TableConstants::ORDER_DESC)));
        self::assertNull($table->placeRowAgainst($readBack, self::boundary(self::time(), 9), self::ordered(TableConstants::ORDER_DESC)));
    }

    public function testRowAboveInsideAndBelowNewestFirstBoundaries(): void
    {
        $table = new HilosChangeLogHistoryTable();
        $row = self::historyRow(9, self::time());
        $query = self::ordered(TableConstants::ORDER_DESC);
        self::assertLessThan(0, $table->placeRowAgainst($row, self::boundary(self::time() - 1, 99), $query));
        self::assertSame(0, $table->placeRowAgainst($row, self::boundary(self::time(), 9), $query));
        self::assertGreaterThan(0, $table->placeRowAgainst($row, self::boundary(self::time() + 1, 1), $query));
        self::assertGreaterThan(0, $table->placeRowAgainst($row, self::boundary(self::time(), 10), $query));
        self::assertLessThan(0, $table->placeRowAgainst($row, self::boundary(self::time(), 8), $query));
    }

    public function testRowAboveInsideAndBelowOldestFirstBoundaries(): void
    {
        $table = new HilosChangeLogHistoryTable();
        $row = self::historyRow(9, self::time());
        $query = self::ordered(TableConstants::ORDER_ASC);
        self::assertLessThan(0, $table->placeRowAgainst($row, self::boundary(self::time() + 1, 1), $query));
        self::assertSame(0, $table->placeRowAgainst($row, self::boundary(self::time(), 9), $query));
        self::assertGreaterThan(0, $table->placeRowAgainst($row, self::boundary(self::time() - 1, 99), $query));
        self::assertGreaterThan(0, $table->placeRowAgainst($row, self::boundary(self::time(), 8), $query));
        self::assertLessThan(0, $table->placeRowAgainst($row, self::boundary(self::time(), 10), $query));
    }

    public function testRowIsNotPlacedInAWindowWithoutTheTimeOrder(): void
    {
        $table = new HilosChangeLogHistoryTable();
        $row = self::historyRow(9, self::time());
        $byActor = new TableQueryDTO(sort: TableSortOrderDTO::of(
            new TableSortDTO(HilosChangeLogHistoryTableRow::actorLabel, TableConstants::ORDER_DESC),
        ));
        foreach ([new TableQueryDTO(), $byActor] as $query) {
            self::assertNull($table->anchorForRow($row, $query));
            self::assertNull($table->placeRowAgainst($row, self::boundary(self::time() + 1, 1), $query));
        }
    }

    public function testBoundaryMissingAKeyComponentPlacesNothing(): void
    {
        $boundary = new TableAnchorDTO([HilosChangeLogTableParts::ANCHOR_CREATED_AT => self::time()]);
        self::assertNull(new HilosChangeLogHistoryTable()->placeRowAgainst(
            self::historyRow(9, self::time()),
            $boundary,
            self::ordered(TableConstants::ORDER_DESC),
        ));
    }

    /** @return int A UTC epoch-ms moment with a subsecond component */
    private static function time(): int
    {
        return 1791540672123;
    }

    /** @return HilosChangeLogHistoryTableRow History row built from its reader item */
    private static function historyRow(int $id, int $moment): HilosChangeLogHistoryTableRow
    {
        return HilosChangeLogHistoryTableRow::fromItem(new ChangeLogHistoryRow(
            new ChangeLogEntry($id, $moment, null, 'bot', [3], 'delete', []), null,
        ));
    }

    /** @return TableAnchorDTO Window boundary in the history's own names */
    private static function boundary(int $moment, int $id): TableAnchorDTO
    {
        return new TableAnchorDTO([
            HilosChangeLogTableParts::ANCHOR_CREATED_AT => $moment,
            HilosChangeLogTableParts::ANCHOR_ID => $id,
        ]);
    }

    /** @return TableQueryDTO Window of one table ordered by time in the given direction */
    private static function ordered(string $direction): TableQueryDTO
    {
        return new TableQueryDTO(
            sort: TableSortOrderDTO::of(new TableSortDTO(HilosChangeLogHistoryTableRow::createdAt, $direction)),
            filter: [HilosChangeLogHistoryTable::FILTER_TABLE => 'bot'],
        );
    }
}
