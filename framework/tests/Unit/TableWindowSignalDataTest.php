<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Table\DTO\TableAnchorDTO;
use Hilos\Core\Table\DTO\TableSortDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Core\Table\TableConstants;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the server-to-client table window signal payload.
 */
final class TableWindowSignalDataTest extends TestCase
{
    public function testRoundTripPreservesTheWindow(): void
    {
        $rows = [
            ['rowKey' => 'a', 'sources' => ['settings' => ['key' => 'a']]],
            ['rowKey' => 'b', 'sources' => ['settings' => ['key' => 'b']]],
        ];
        $dto = new TableWindowSignalData(
            page: 'hilos_settings',
            tableKey: 'settings',
            rows: $rows,
            totalCount: 42,
            totalExact: true,
            limit: 10,
            hasRowsBefore: false,
            hasRowsAfter: true,
            sort: null,
            firstAnchor: new TableAnchorDTO(['key' => 'a']),
            lastAnchor: new TableAnchorDTO(['key' => 'b']),
        );

        $restored = TableWindowSignalData::fromArray($dto->toArray());

        $this->assertSame('hilos_settings', $restored->page);
        $this->assertSame('settings', $restored->tableKey);
        $this->assertSame($rows, $restored->rows);
        $this->assertSame(42, $restored->totalCount);
        $this->assertTrue($restored->totalExact);
        $this->assertSame(10, $restored->limit);
        $this->assertSame(['key' => 'a'], $restored->firstAnchor?->toArray());
        $this->assertSame(['key' => 'b'], $restored->lastAnchor?->toArray());
    }

    public function testAnEmptyWindowTravelsWithNeitherBoundary(): void
    {
        $dto = new TableWindowSignalData(
            page: 'hilos_settings',
            tableKey: 'settings',
            rows: [],
            totalCount: 0,
            totalExact: true,
            limit: 10,
            hasRowsBefore: false,
            hasRowsAfter: false,
            sort: null,
        );

        $restored = TableWindowSignalData::fromArray($dto->toArray());

        $this->assertNull($restored->firstAnchor);
        $this->assertNull($restored->lastAnchor);
    }

    public function testACountStoppedAtItsCeilingTravelsSayingSo(): void
    {
        $dto = new TableWindowSignalData(
            page: 'hilos_notification_deliveries',
            tableKey: 'deliveries',
            rows: [],
            totalCount: TableConstants::COUNT_CEILING,
            totalExact: false,
            limit: 25,
            hasRowsBefore: false,
            hasRowsAfter: true,
            sort: null,
        );

        $restored = TableWindowSignalData::fromArray($dto->toArray());

        $this->assertSame(TableConstants::COUNT_CEILING, $restored->totalCount);
        $this->assertFalse($restored->totalExact);
    }

    public function testTheWindowSaysHowManyRowsStandBeforeIt(): void
    {
        $dto = new TableWindowSignalData(
            page: 'hilos_settings',
            tableKey: 'settings',
            rows: [],
            totalCount: 21,
            totalExact: true,
            limit: 10,
            hasRowsBefore: true,
            hasRowsAfter: false,
            sort: null,
            rowsBefore: 11,
        );

        $payload = $dto->toArray();

        $this->assertSame(11, $payload[TableWindowSignalData::rowsBefore]);
        $this->assertSame(11, TableWindowSignalData::fromArray($payload)->rowsBefore);
    }

    public function testAWindowOfASetCountedOnlyToItsCeilingCarriesNoPlaceAtAll(): void
    {
        $dto = new TableWindowSignalData(
            page: 'hilos_notification_deliveries',
            tableKey: 'deliveries',
            rows: [],
            totalCount: TableConstants::COUNT_CEILING,
            totalExact: false,
            limit: 25,
            hasRowsBefore: false,
            hasRowsAfter: true,
            sort: null,
        );

        $payload = $dto->toArray();

        $this->assertArrayNotHasKey(TableWindowSignalData::rowsBefore, $payload);
        $this->assertNull(TableWindowSignalData::fromArray($payload)->rowsBefore);
    }

    public function testTheWindowSaysWhichOfItsSidesHasRowsStandingBeyondIt(): void
    {
        // The two words differ, so a payload that wrote or read one under the other's key comes back swapped.
        $dto = new TableWindowSignalData(
            page: 'hilos_settings',
            tableKey: 'settings',
            rows: [],
            totalCount: 21,
            totalExact: true,
            limit: 10,
            hasRowsBefore: true,
            hasRowsAfter: false,
            sort: null,
            rowsBefore: 11,
        );

        $payload = $dto->toArray();
        $restored = TableWindowSignalData::fromArray($payload);

        $this->assertTrue($payload[TableWindowSignalData::hasRowsBefore]);
        $this->assertFalse($payload[TableWindowSignalData::hasRowsAfter]);
        $this->assertTrue($restored->hasRowsBefore);
        $this->assertFalse($restored->hasRowsAfter);
    }

    public function testTheWindowNamesTheOrderItWasServedInComponentByComponent(): void
    {
        $dto = new TableWindowSignalData(
            page: 'hilos_settings',
            tableKey: 'settings',
            rows: [],
            totalCount: 21,
            totalExact: true,
            limit: 10,
            hasRowsBefore: false,
            hasRowsAfter: true,
            sort: TableSortOrderDTO::of(
                new TableSortDTO('group', TableConstants::ORDER_DESC),
                new TableSortDTO('key', TableConstants::ORDER_ASC),
            ),
        );

        $payload = $dto->toArray();

        $this->assertSame(
            [['field' => 'group', 'direction' => 'desc'], ['field' => 'key', 'direction' => 'asc']],
            $payload[TableWindowSignalData::sort],
        );
        $this->assertSame($payload[TableWindowSignalData::sort], TableWindowSignalData::fromArray($payload)->sort?->toArray());
    }

    public function testAWindowServedInNoOrderCarriesAnEmptyListAndReadsBackAsNone(): void
    {
        $dto = new TableWindowSignalData(
            page: 'hilos_settings',
            tableKey: 'settings',
            rows: [],
            totalCount: 21,
            totalExact: true,
            limit: 10,
            hasRowsBefore: false,
            hasRowsAfter: true,
            sort: null,
        );

        $payload = $dto->toArray();

        // The key is always there and is a list, never an object: an empty PHP array is encoded as `[]`.
        $this->assertSame([], $payload[TableWindowSignalData::sort]);
        $this->assertSame('[]', json_encode($payload[TableWindowSignalData::sort]));
        $this->assertNull(TableWindowSignalData::fromArray($payload)->sort);
    }

    public function testFromArrayRefusesAWindowWithoutTheWordOnAnEdgeAndNamesTheKey(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(TableWindowSignalData::hasRowsAfter);

        TableWindowSignalData::fromArray([
            TableWindowSignalData::page => 'hilos_settings',
            TableWindowSignalData::tableKey => 'settings',
            TableWindowSignalData::rows => [],
            TableWindowSignalData::totalCount => 42,
            TableWindowSignalData::totalExact => true,
            TableWindowSignalData::limit => 10,
            TableWindowSignalData::hasRowsBefore => false,
            TableWindowSignalData::sort => [],
        ]);
    }

    public function testFromArrayRefusesAWindowWithoutItsOrderAndNamesTheKey(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(TableWindowSignalData::sort);

        TableWindowSignalData::fromArray([
            TableWindowSignalData::page => 'hilos_settings',
            TableWindowSignalData::tableKey => 'settings',
            TableWindowSignalData::rows => [],
            TableWindowSignalData::totalCount => 42,
            TableWindowSignalData::totalExact => true,
            TableWindowSignalData::limit => 10,
            TableWindowSignalData::hasRowsBefore => false,
            TableWindowSignalData::hasRowsAfter => false,
        ]);
    }

    public function testFromArrayRefusesAWindowWithoutTheWordOnItsCountAndNamesTheKey(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(TableWindowSignalData::totalExact);

        TableWindowSignalData::fromArray([
            TableWindowSignalData::page => 'hilos_settings',
            TableWindowSignalData::tableKey => 'settings',
            TableWindowSignalData::rows => [],
            TableWindowSignalData::totalCount => 42,
            TableWindowSignalData::limit => 10,
        ]);
    }

    public function testFromArrayRefusesAnEmptyPayloadInsteadOfAnEmptyWindow(): void
    {
        $this->expectException(InvalidFormatException::class);

        TableWindowSignalData::fromArray([]);
    }

    public function testFromArrayRefusesAWindowWithoutItsDescriptorAndNamesTheKey(): void
    {
        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessage(TableWindowSignalData::limit);

        TableWindowSignalData::fromArray([
            TableWindowSignalData::page => 'hilos_settings',
            TableWindowSignalData::tableKey => 'settings',
            TableWindowSignalData::rows => [],
            TableWindowSignalData::totalCount => 42,
            TableWindowSignalData::totalExact => true,
        ]);
    }
}
