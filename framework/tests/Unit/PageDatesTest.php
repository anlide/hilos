<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use DateTimeImmutable;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\DTO\PageDates;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageDatesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> Invalid or reversed date pairs */
    public static function invalidDates(): iterable
    {
        yield 'February overflow' => ['2026-02-30', '2026-03-03'];
        yield 'missing leading zero' => ['2026-01-01', '2026-1-5'];
        yield 'embedded null byte' => ["2026-01-01\0", '2026-01-01'];
        yield 'reversed' => ['2026-01-06', '2026-01-05'];
    }

    #[DataProvider('invalidDates')]
    public function testInvalidDatesAreRefused(string $createdOn, string $modifiedOn): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PageDates($createdOn, $modifiedOn);
    }

    public function testCreationAndModificationCanFallOnTheSameDay(): void
    {
        $dates = new PageDates('2026-01-05', '2026-01-05');

        self::assertSame('2026-01-05', $dates->createdOn);
        self::assertSame('2026-01-05', $dates->modifiedOn);
    }

    public function testMomentsBecomeCalendarDaysInTheProjectTimeZone(): void
    {
        $previousEnv = Hilos::$env;
        Hilos::$env = new class extends EnvAccessor {
            public function effectiveValueFor(string $key): mixed
            {
                return 'Europe/Moscow';
            }
        };
        try {
            $dates = PageDates::fromMoments(
                new DateTimeImmutable('2026-12-31T20:30:00Z')->getTimestamp() * TimeConstants::MS_PER_SECOND,
                new DateTimeImmutable('2026-12-31T22:30:00Z')->getTimestamp() * TimeConstants::MS_PER_SECOND,
            );
        } finally {
            Hilos::$env = $previousEnv;
        }

        self::assertSame('2026-12-31', $dates->createdOn);
        self::assertSame('2027-01-01', $dates->modifiedOn);
    }

    public function testPayloadKeepsDatesThroughAnOverlayWithoutSerializingThem(): void
    {
        $under = new PagePayload(dates: new PageDates('2026-01-01', '2026-01-02'));
        $over = new PagePayload(dates: new PageDates('2026-01-01', '2026-01-03'));

        self::assertSame($under->dates, new PagePayload()->over($under)->dates);
        self::assertSame($over->dates, $over->over($under)->dates);
        self::assertTrue($over->isEmpty());
        self::assertSame([], $over->toArray());
    }
}
