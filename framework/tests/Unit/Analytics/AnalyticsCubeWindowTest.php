<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsCubeWindow;
use Hilos\Core\Calendar\CalendarPeriod;
use Hilos\Core\Exception\InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** The hour here is [1000, 2000) of a day that starts at 500. */
final class AnalyticsCubeWindowTest extends TestCase
{
    public function testTheConfirmationHasToReachTheFirstMomentOfTheHour(): void
    {
        foreach ([
            'ends before the hour' => [0, 999, null, false],
            'ends at its first moment' => [0, 1000, 1000, false],
            'ends one millisecond short of it all' => [0, 1998, 1998, false],
            'ends at its last moment' => [0, 1999, 1999, true],
            'goes on past the hour' => [0, 5000, 1999, true],
            'starts at the first moment' => [1000, 5000, 1999, true],
            'starts one millisecond late' => [1001, 5000, null, false],
            'has no known start' => [null, 5000, null, false],
            'has no known end' => [0, null, null, false],
        ] as $case => [$coveredFromTs, $coveredThroughTs, $throughTs, $isWhole]) {
            $window = AnalyticsCubeWindow::within(self::hour(), 500, $coveredFromTs, $coveredThroughTs);
            self::assertSame($throughTs, $window?->throughTs, $case);
            self::assertSame($isWhole, $window?->isWhole() ?? false, $case);
        }

        self::assertNull(AnalyticsCubeWindow::within(new CalendarPeriod(0, 1000, 0), 0, 0, null));

        $window = AnalyticsCubeWindow::within(self::hour(), 500, 0, 1500);
        self::assertEquals(self::hour(), $window?->period);
        self::assertSame(500, $window?->dayStartTs);
    }

    public function testAWindowEndsInsideItsHourAndStartsInsideItsDay(): void
    {
        self::assertSame([1000, 1000], [
            new AnalyticsCubeWindow(self::hour(), 1000, 1000)->dayStartTs,
            new AnalyticsCubeWindow(self::hour(), 1000, 1000)->throughTs,
        ]);
        self::assertTrue(new AnalyticsCubeWindow(self::hour(), 1000, 1999)->isWhole());

        foreach ([
            'ends before its hour' => [500, 999],
            'ends at the start of the next hour' => [500, 2000],
            'belongs to a day that starts later' => [1001, 1999],
        ] as $case => [$dayStartTs, $throughTs]) {
            try {
                new AnalyticsCubeWindow(self::hour(), $dayStartTs, $throughTs);
            } catch (InvalidArgumentException) {
                continue;
            }
            self::fail("A window was accepted that $case");
        }
    }

    private static function hour(): CalendarPeriod
    {
        return new CalendarPeriod(1000, 2000, 0);
    }
}
