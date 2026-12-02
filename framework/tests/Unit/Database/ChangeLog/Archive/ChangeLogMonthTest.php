<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Database\ChangeLog\Archive;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangeLogMonthTest extends TestCase
{
    public function testParsesAndComparesCalendarKeys(): void
    {
        $august = ChangeLogMonth::fromString('2026-08');
        $november = ChangeLogMonth::fromString('2026-11');
        self::assertSame('2026-08', $august->toString());
        self::assertTrue($august->isBefore($november));
        self::assertFalse($november->isBefore($august));
        self::assertFalse($august->isBefore(ChangeLogMonth::fromString('2026-08')));
    }

    #[DataProvider('invalidMonths')]
    public function testRejectsAnInvalidCalendarKey(string $month): void
    {
        $this->expectException(InvalidFormatException::class);
        ChangeLogMonth::fromString($month);
    }

    public static function invalidMonths(): iterable
    {
        yield 'single-digit month' => ['2026-8'];
        yield 'out-of-range month' => ['2026-13'];
        yield 'short year' => ['26-08'];
        yield 'extra line ending' => ["2026-08\n"];
    }

    public function testComputesUtcBoundsAndYearRolloverInAnotherProcessZone(): void
    {
        $previousZone = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');
        try {
            $november = ChangeLogMonth::fromString('2026-11');
            self::assertSame(1793491200000, $november->startMs());
            self::assertSame(1796083200000, $november->endMs());
            self::assertSame('2026-10', ChangeLogMonth::current(1793491199999)->toString());
            self::assertSame('2026-11', ChangeLogMonth::current(1793491200000)->toString());
            self::assertSame('2026-12', ChangeLogMonth::current(1798761599999)->toString());
            self::assertSame('2027-01', ChangeLogMonth::current(1798761600000)->toString());
            self::assertSame(1798761600000, ChangeLogMonth::fromString('2026-12')->endMs());
        } finally {
            date_default_timezone_set($previousZone);
        }
    }

    public function testCurrentKeepsTheLastMillisecondBeforeTheEpochInDecember(): void
    {
        self::assertSame('1969-12', ChangeLogMonth::current(-1)->toString());
        self::assertSame('1970-01', ChangeLogMonth::current(0)->toString());
    }
}
