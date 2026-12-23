<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Calendar\CalendarPeriod;
use Hilos\Core\Calendar\ProjectCalendar;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Real hours and days of a zone, written out as UTC boundaries and an offset in seconds.
 *
 * Every date is in the past, so no later change of a zone's rules can move an expectation.
 */
final class ProjectCalendarTest extends TestCase
{
    private const string WARSAW = 'Europe/Warsaw';

    private const string LORD_HOWE = 'Australia/Lord_Howe';

    private const string CAIRO = 'Africa/Cairo';

    private const string APIA = 'Pacific/Apia';

    private const string ST_JOHNS = 'America/St_Johns';

    private ?EnvAccessor $previousEnv;

    private string $previousProcessZone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousProcessZone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousProcessZone);
        Hilos::$env = $this->previousEnv;
        parent::tearDown();
    }

    #[DataProvider('hours')]
    public function testHourContainingAMoment(string $zone, string $moment, string $start, string $end, int $offset): void
    {
        self::assertPeriod($start, $end, $offset, self::calendar($zone)->hourAt(self::ms($moment)));
    }

    /** @return iterable<string, array{string, string, string, string, int}> Zone, moment, start, end, offset */
    public static function hours(): iterable
    {
        yield 'repeated hour, first' => [self::WARSAW, '2026-10-25T00:50Z', '2026-10-25T00:00Z', '2026-10-25T01:00Z', 7200];
        yield 'repeated hour, second' => [self::WARSAW, '2026-10-25T01:10Z', '2026-10-25T01:00Z', '2026-10-25T02:00Z', 3600];
        yield 'last millisecond before the repeat' => [
            self::WARSAW, '2026-10-25T00:59:59.999Z', '2026-10-25T00:00Z', '2026-10-25T01:00Z', 7200,
        ];
        yield 'first millisecond of the repeat' => [
            self::WARSAW, '2026-10-25T01:00:00.000Z', '2026-10-25T01:00Z', '2026-10-25T02:00Z', 3600,
        ];
        yield 'last millisecond before a gap' => [
            self::WARSAW, '2026-03-29T00:59:59.999Z', '2026-03-29T00:00Z', '2026-03-29T01:00Z', 3600,
        ];
        yield 'hour after a gap' => [self::WARSAW, '2026-03-29T01:00Z', '2026-03-29T01:00Z', '2026-03-29T02:00Z', 7200];

        yield 'before a half-hour gap' => [self::LORD_HOWE, '2026-10-03T15:00Z', '2026-10-03T14:30Z', '2026-10-03T15:30Z', 37800];
        yield 'half an hour left by a gap' => [
            self::LORD_HOWE, '2026-10-03T15:30Z', '2026-10-03T15:30Z', '2026-10-03T16:00Z', 39600,
        ];
        yield 'after a half-hour gap' => [self::LORD_HOWE, '2026-10-03T16:00Z', '2026-10-03T16:00Z', '2026-10-03T17:00Z', 39600];
        yield 'before a half-hour repeat' => [
            self::LORD_HOWE, '2026-04-04T14:30Z', '2026-04-04T14:00Z', '2026-04-04T15:00Z', 39600,
        ];
        yield 'repeated half hour' => [self::LORD_HOWE, '2026-04-04T15:00Z', '2026-04-04T15:00Z', '2026-04-04T15:30Z', 37800];
        yield 'after a half-hour repeat' => [
            self::LORD_HOWE, '2026-04-04T15:30Z', '2026-04-04T15:30Z', '2026-04-04T16:30Z', 37800,
        ];

        yield 'gap at midnight' => [self::CAIRO, '2023-04-27T22:00Z', '2023-04-27T22:00Z', '2023-04-27T23:00Z', 10800];
        yield 'repeat at midnight, first' => [self::CAIRO, '2023-10-26T20:30Z', '2023-10-26T20:00Z', '2023-10-26T21:00Z', 10800];
        yield 'repeat at midnight, second' => [self::CAIRO, '2023-10-26T21:30Z', '2023-10-26T21:00Z', '2023-10-26T22:00Z', 7200];

        yield 'one minute before the date goes back' => [
            self::ST_JOHNS, '2010-11-07T02:30Z', '2010-11-07T02:30Z', '2010-11-07T02:31Z', -9000,
        ];
        yield 'rest of the hour the date went back into' => [
            self::ST_JOHNS, '2010-11-07T02:45Z', '2010-11-07T02:31Z', '2010-11-07T03:30Z', -12600,
        ];
        yield 'midnight reached again' => [self::ST_JOHNS, '2010-11-07T03:30Z', '2010-11-07T03:30Z', '2010-11-07T04:30Z', -12600];
        // The zone's name changed at 23:00Z, at 20:30 on its clocks; the offset did not.
        yield 'transition that keeps the offset' => [
            self::ST_JOHNS, '1945-08-14T23:10Z', '1945-08-14T22:30Z', '1945-08-14T23:30Z', -9000,
        ];

        yield 'UTC' => ['UTC', '2026-06-01T23:59:59.999Z', '2026-06-01T23:00Z', '2026-06-02T00:00Z', 0];
        yield 'half-hour offset' => ['Asia/Kolkata', '2026-06-01T10:00Z', '2026-06-01T09:30Z', '2026-06-01T10:30Z', 19800];
        yield 'zone without a transition table' => ['EST', '2026-06-01T10:20Z', '2026-06-01T10:00Z', '2026-06-01T11:00Z', -18000];
    }

    #[DataProvider('days')]
    public function testDayContainingAMoment(string $zone, string $moment, string $start, string $end, int $offset): void
    {
        self::assertPeriod($start, $end, $offset, self::calendar($zone)->dayAt(self::ms($moment)));
    }

    /** @return iterable<string, array{string, string, string, string, int}> Zone, moment, start, end, offset */
    public static function days(): iterable
    {
        foreach (['2026-10-25T00:50Z', '2026-10-25T01:10Z', '2026-10-25T00:59:59.999Z', '2026-10-25T01:00:00.000Z'] as $moment) {
            yield "25 hours, at {$moment}" => [self::WARSAW, $moment, '2026-10-24T22:00Z', '2026-10-25T23:00Z', 7200];
        }
        foreach (['2026-03-29T00:59:59.999Z', '2026-03-29T01:00Z'] as $moment) {
            yield "23 hours, at {$moment}" => [self::WARSAW, $moment, '2026-03-28T23:00Z', '2026-03-29T22:00Z', 3600];
        }
        foreach (['2026-10-03T15:00Z', '2026-10-03T15:30Z', '2026-10-03T16:00Z'] as $moment) {
            yield "23.5 hours, at {$moment}" => [self::LORD_HOWE, $moment, '2026-10-03T13:30Z', '2026-10-04T13:00Z', 37800];
        }
        foreach (['2026-04-04T14:30Z', '2026-04-04T15:00Z', '2026-04-04T15:30Z'] as $moment) {
            yield "24.5 hours, at {$moment}" => [self::LORD_HOWE, $moment, '2026-04-04T13:00Z', '2026-04-05T13:30Z', 39600];
        }

        yield 'day before a gap at midnight' => [
            self::CAIRO, '2023-04-27T21:59:59.999Z', '2023-04-26T22:00Z', '2023-04-27T22:00Z', 7200,
        ];
        yield 'day that starts after a gap' => [self::CAIRO, '2023-04-27T22:00Z', '2023-04-27T22:00Z', '2023-04-28T21:00Z', 10800];
        foreach (['2023-10-26T20:30Z', '2023-10-26T21:30Z'] as $moment) {
            yield "repeat before midnight, at {$moment}" => [
                self::CAIRO, $moment, '2023-10-25T21:00Z', '2023-10-26T22:00Z', 10800,
            ];
        }
        yield 'day after a repeat before midnight' => [
            self::CAIRO, '2023-10-26T22:00Z', '2023-10-26T22:00Z', '2023-10-27T22:00Z', 7200,
        ];

        yield 'day before a skipped date' => [
            self::APIA, '2011-12-30T09:59:59.999Z', '2011-12-29T10:00Z', '2011-12-30T10:00Z', -36000,
        ];
        yield 'day after a skipped date' => [self::APIA, '2011-12-30T10:00Z', '2011-12-30T10:00Z', '2011-12-31T10:00Z', 50400];

        yield 'day before the date goes back' => [
            self::ST_JOHNS, '2010-11-07T02:29:59.999Z', '2010-11-06T02:30Z', '2010-11-07T02:30Z', -9000,
        ];
        foreach (['2010-11-07T02:30Z', '2010-11-07T02:45Z', '2010-11-07T03:30Z'] as $moment) {
            yield "date gone back, at {$moment}" => [self::ST_JOHNS, $moment, '2010-11-07T02:30Z', '2010-11-08T03:30Z', -9000];
        }

        yield 'UTC' => ['UTC', '2026-06-01T23:59:59.999Z', '2026-06-01T00:00Z', '2026-06-02T00:00Z', 0];
        yield 'half-hour offset' => ['Asia/Kolkata', '2026-06-01T10:00Z', '2026-05-31T18:30Z', '2026-06-01T18:30Z', 19800];
        yield 'zone without a transition table' => ['EST', '2026-06-01T10:20Z', '2026-06-01T05:00Z', '2026-06-02T05:00Z', -18000];
    }

    public function testMomentsBeforeTheEpochRoundDown(): void
    {
        $calendar = self::calendar('UTC');

        self::assertSame([-3600000, 0, 0], self::fields($calendar->hourAt(-1)));
        self::assertSame([-86400000, 0, 0], self::fields($calendar->dayAt(-1)));
        self::assertSame([0, 3600000, 0], self::fields($calendar->hourAt(0)));
    }

    #[DataProvider('walks')]
    public function testHoursFollowEachOtherAndStayInsideOneDay(string $zone, string $from): void
    {
        $calendar = self::calendar($zone);
        $hour = $calendar->hourAt(self::ms($from));

        for ($step = 0; $step < 30; $step++) {
            $next = $calendar->hourAt($hour->endMs);

            self::assertSame($hour->endMs, $next->startMs);
            self::assertLessThan($next->endMs, $next->startMs);
            self::assertSame(
                self::fields($calendar->dayAt($next->startMs)),
                self::fields($calendar->dayAt($next->endMs - 1)),
            );
            $hour = $next;
        }
    }

    /** @return iterable<string, array{string, string}> Zone and the moment the walk starts from */
    public static function walks(): iterable
    {
        yield 'across a repeated hour' => [self::WARSAW, '2026-10-24T20:00Z'];
        yield 'across a repeated half hour' => [self::LORD_HOWE, '2026-04-04T12:00Z'];
    }

    public function testFromEnvUsesTheProjectZone(): void
    {
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
        $moment = self::ms('2026-10-25T00:50Z');

        putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . '=' . self::WARSAW);
        self::assertPeriod('2026-10-25T00:00Z', '2026-10-25T01:00Z', 7200, ProjectCalendar::fromEnv()->hourAt($moment));
        self::assertPeriod('2026-10-24T22:00Z', '2026-10-25T23:00Z', 7200, ProjectCalendar::fromEnv()->dayAt($moment));

        putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);
        self::assertPeriod('2026-10-25T00:00Z', '2026-10-25T01:00Z', 0, ProjectCalendar::fromEnv()->hourAt($moment));
        self::assertPeriod('2026-10-25T00:00Z', '2026-10-26T00:00Z', 0, ProjectCalendar::fromEnv()->dayAt($moment));
    }

    public function testProcessZoneDoesNotMoveThePeriods(): void
    {
        date_default_timezone_set('Asia/Tokyo');
        $moment = self::ms('2026-10-25T01:10Z');

        self::assertPeriod('2026-10-25T01:00Z', '2026-10-25T02:00Z', 3600, self::calendar(self::WARSAW)->hourAt($moment));
        self::assertPeriod('2026-10-24T22:00Z', '2026-10-25T23:00Z', 7200, self::calendar(self::WARSAW)->dayAt($moment));
    }

    private static function calendar(string $zone): ProjectCalendar
    {
        return new ProjectCalendar(new DateTimeZone($zone));
    }

    private static function assertPeriod(string $start, string $end, int $offset, CalendarPeriod $period): void
    {
        self::assertSame([self::ms($start), self::ms($end), $offset], self::fields($period));
    }

    /** @return array{int, int, int} Start, end and offset, compared as one value */
    private static function fields(CalendarPeriod $period): array
    {
        return [$period->startMs, $period->endMs, $period->offsetSeconds];
    }

    /** @param string $moment UTC moment with an explicit Z, to the minute or to the millisecond */
    private static function ms(string $moment): int
    {
        return (int)new DateTimeImmutable($moment)->format('Uv');
    }
}
