<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\Worker;

use Hilos\Socket\Worker\WorkerSilenceWatch;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WorkerSilenceWatchTest extends TestCase
{
    public function testSilenceAllowsOneQuestionUntilTheNextFrame(): void
    {
        $watch = new WorkerSilenceWatch();
        self::assertNull($watch->staleAt());
        $watch->frameReceived(100);
        self::assertSame(110.0, $watch->pingAt());
        $watch->pingSent(110);
        self::assertNull($watch->pingAt());
        self::assertSame(160.0, $watch->staleAt());
        $watch->frameReceived(125);
        self::assertSame(135.0, $watch->pingAt());
        self::assertSame(185.0, $watch->staleAt());
    }

    public function testMasterPausePreservesTheAllowanceAndFreshFramesReleaseIt(): void
    {
        $watch = new WorkerSilenceWatch();
        $watch->declared(100, 1000.25, 'agent', 'copy', 2_000_000_000);
        $busy = $watch->busy();
        self::assertSame(1100.25, $busy->untilMonotonic);
        self::assertSame(3000250, $busy->untilEpochMs);
        self::assertSame(1160.25, $watch->staleAt());
        $watch->restartSilence(500);
        self::assertSame(1160.25, $watch->staleAt());
        $watch->restartSilence(2000);
        self::assertSame(2060.0, $watch->staleAt());
        self::assertSame($busy, $watch->busy());
        $watch->frameReceived(2001);
        self::assertNull($watch->busy());
        self::assertSame(2061.0, $watch->staleAt());
    }

    public function testTheDisplayLimitDoesNotShortenTheLogicalDeadline(): void
    {
        $watch = new WorkerSilenceWatch();
        $watch->declared(100, 1e308, 'archive', 'copy', 2_000_000_000);
        self::assertSame(1e308, $watch->busy()->untilMonotonic);
        self::assertSame(8_640_000_000_000_000, $watch->busy()->untilEpochMs);
        self::assertSame(1e308, $watch->staleAt());
        self::assertSame(110.0, $watch->nextWakeAt(100));
        $watch->pingSent(110);
        $wake = $watch->nextWakeAt(110);
        self::assertSame(86510.0, $wake);
        self::assertSame(172910.0, $watch->nextWakeAt($wake));
        self::assertNull($watch->killAt());
    }

    /**
     * @param int $receivedAtUs Wall clock at declaration receipt in Unix microseconds
     * @param float $seconds Declared allowance
     * @param int $deadlineAtMs Original signal deadline
     * @param bool $reachesDeadline Whether the allowance covers the remaining time
     */
    #[TestWith([1_800_000_000_900_600, 29.2503999, 1_800_000_030_151, false])]
    #[TestWith([1_800_000_000_901_000, 29.25 - 2 ** -48, 1_800_000_030_151, false])]
    #[TestWith([1_800_000_000_901_000, 29.25, 1_800_000_030_151, true])]
    #[TestWith([1_800_000_000_901_000, 29.25 + 2 ** -48, 1_800_000_030_151, true])]
    #[TestWith([1_800_000_000_000_000, 0.3, 1_800_000_000_300, false])]
    #[TestWith([1_800_000_000_000_000, 0.30000000000000004, 1_800_000_000_300, true])]
    #[TestWith([1_800_000_000_000_999, 5e-324, 1_800_000_000_001, false])]
    #[TestWith([1_800_000_000_000_000, 5e-324, 1_800_000_000_000, true])]
    #[TestWith([0, 9_223_372_036_854_774.0, PHP_INT_MAX, false])]
    #[TestWith([0, 9_223_372_036_854_776.0, PHP_INT_MAX, true])]
    #[TestWith([2_000_000_000, 1e308, PHP_INT_MAX, true])]
    public function testTheAllowanceIsComparedWithTheExactTimeRemaining(
        int $receivedAtUs, float $seconds, int $deadlineAtMs, bool $reachesDeadline,
    ): void {
        $watch = new WorkerSilenceWatch();
        $watch->declared(100, $seconds, 'agent', 'copy', $receivedAtUs);
        $busy = $watch->busy();
        self::assertNotNull($busy);
        self::assertSame($reachesDeadline, $busy->endsAtOrAfter($deadlineAtMs));
    }

    public function testTheVerdictSurvivesFramesANewDeclarationAndALateMaster(): void
    {
        $watch = new WorkerSilenceWatch();
        $watch->declared(100, 10, 'agent', 'first', 2_000_000_000);
        $busy = $watch->busy();
        $watch->beginStop(170);
        $watch->frameReceived(171);
        $watch->declared(172, 1000, 'other', 'second', 2_000_000_000);
        $watch->restartSilence(173);
        $watch->beginStop(174);
        self::assertNull($watch->staleAt());
        self::assertNull($watch->pingAt());
        self::assertSame(175.0, $watch->killAt());
        self::assertSame($busy, $watch->busy());
        $watch->markKilled();
        self::assertTrue($watch->isStopping());
        self::assertNull($watch->killAt());
    }
}
