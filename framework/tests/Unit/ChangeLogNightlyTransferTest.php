<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\Cron\CronRule;
use Hilos\Core\Daemon\Cron\CronRuleOrigin;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\ChangeLogNightlyTransfer;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangeLogNightlyTransferTest extends TestCase
{
    private ?EnvAccessor $previousEnv;

    private string|false $previousProjectZone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousProjectZone = getenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
    }

    protected function tearDown(): void
    {
        if ($this->previousProjectZone === false) {
            putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);
        } else {
            putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . '=' . $this->previousProjectZone);
        }
        Hilos::$env = $this->previousEnv;
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string}> Project zone, UTC now and the expected UTC night */
    public static function nights(): iterable
    {
        yield 'before 04:30 in Warsaw runs the same local night' => ['Europe/Warsaw', '2026-12-03 03:29:59', '2026-12-03 03:30:00'];
        yield 'exactly 04:30 in Warsaw waits for the next night' => ['Europe/Warsaw', '2026-12-03 03:30:00', '2026-12-04 03:30:00'];
        yield 'after 04:30 in Warsaw waits for the next night' => ['Europe/Warsaw', '2026-12-03 12:00:00', '2026-12-04 03:30:00'];
        yield 'past local midnight while UTC is still on the previous day' => ['Europe/Warsaw', '2026-12-03 23:30:00', '2026-12-04 03:30:00'];
        yield 'the local night falls on the previous UTC day' => ['Asia/Tokyo', '2026-12-03 18:00:00', '2026-12-03 19:30:00'];
        yield 'after the local night the next one is a UTC day later' => ['Asia/Tokyo', '2026-12-03 19:31:00', '2026-12-04 19:30:00'];
    }

    #[DataProvider('nights')]
    public function testNextRunIsTheNextHalfPastFourOfTheProjectClock(string $zone, string $nowUtc, string $nightUtc): void
    {
        putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . '=' . $zone);
        $nowMs = strtotime("{$nowUtc} UTC") * TimeConstants::MS_PER_SECOND + 999;

        self::assertSame(strtotime("{$nightUtc} UTC") * TimeConstants::MS_PER_SECOND, ChangeLogNightlyTransfer::nextRunMs($nowMs));
    }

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
