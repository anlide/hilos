<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\AdminViewMode\WireField;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Table\DTO\TableQueryDTO;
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
}
