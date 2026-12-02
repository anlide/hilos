<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronRuleOrigin;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use PHPUnit\Framework\TestCase;

final class ChangeLogNightlyTransferTest extends TestCase
{
    public function testRetainedWindowMovesAtTheStartOfDecemberUtc(): void
    {
        self::assertSame('2025-12', ChangeLogNightlyTransfer::keptFrom(12, 1796083200000)?->toString());
    }

    public function testRetainedWindowStaysInPlaceThroughTheLastMillisecondOfNovemberUtc(): void
    {
        self::assertSame('2025-11', ChangeLogNightlyTransfer::keptFrom(12, 1796083199999)?->toString());
    }

    public function testUnlimitedRetentionHasNoBoundaryOrDueMonths(): void
    {
        self::assertNull(ChangeLogNightlyTransfer::keptFrom(ChangeLogRetention::FOREVER, 1796083200000));
        self::assertSame([], ChangeLogNightlyTransfer::dueMonths(ChangeLogRetention::FOREVER, 1796083200000));
    }

    public function testThreeMonthsOfRetentionCrossTheYearBoundary(): void
    {
        self::assertSame('2026-11', ChangeLogNightlyTransfer::keptFrom(3, 1802649600000)?->toString());
    }

    public function testMonthShiftPreservesTheUtcKeyAtZeroAndCrossesTheYearBoundary(): void
    {
        $month = ChangeLogMonth::fromString('2027-01');
        self::assertSame('2027-01', $month->monthsEarlier(0)->toString());
        self::assertSame('2026-12', $month->monthsEarlier(1)->toString());
    }

    public function testCronRuleHasAFrameworkNameAndRunnableSchedule(): void
    {
        CronRule::assertNameOrigin(ChangeLogNightlyTransfer::RULE_NAME, CronRuleOrigin::FRAMEWORK);
        self::assertSame('hilos_change_log_transfer', ChangeLogNightlyTransfer::RULE_NAME);
        self::assertTrue(CronRule::isValidExpression(ChangeLogNightlyTransfer::SCHEDULE));
        self::assertSame('30 4 * * *', ChangeLogNightlyTransfer::SCHEDULE);
    }
}
