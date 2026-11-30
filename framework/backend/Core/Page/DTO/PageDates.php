<?php

declare(strict_types=1);

namespace Hilos\Core\Page\DTO;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;

/** A page's creation and modification days on the calendar. */
final readonly class PageDates
{
    private const string FORMAT = 'Y-m-d';

    /**
     * @param string $createdOn Creation day, YYYY-MM-DD
     * @param string $modifiedOn Modification day, YYYY-MM-DD
     * @throws InvalidArgumentException When a date is invalid or modification precedes creation
     */
    public function __construct(
        public string $createdOn,
        public string $modifiedOn,
    ) {
        $calendarZone = new DateTimeZone(TimeConstants::UTC_TIME_ZONE);
        foreach ([$createdOn, $modifiedOn] as $day) {
            $parsed = str_contains($day, "\0") ? false : DateTimeImmutable::createFromFormat('!' . self::FORMAT, $day, $calendarZone);
            if ($parsed === false || $parsed->format(self::FORMAT) !== $day) {
                throw new InvalidArgumentException('Page dates must be valid YYYY-MM-DD calendar days');
            }
        }
        if ($createdOn > $modifiedOn) {
            throw new InvalidArgumentException('Page modification day cannot precede creation day');
        }
    }

    /**
     * @param int $createdAtMs Creation moment in Unix epoch milliseconds
     * @param int $modifiedAtMs Modification moment in Unix epoch milliseconds
     * @return self Calendar days of those moments in the project time zone
     * @throws EnvException When the project time zone cannot be read
     * @throws InvalidArgumentException When a day is outside YYYY-MM-DD or modification precedes creation
     */
    public static function fromMoments(int $createdAtMs, int $modifiedAtMs): self
    {
        $zone = new DateTimeZone(Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string());

        return new self(
            DateTimeImmutable::createFromTimestamp($createdAtMs / TimeConstants::MS_PER_SECOND)->setTimezone($zone)->format(self::FORMAT),
            DateTimeImmutable::createFromTimestamp($modifiedAtMs / TimeConstants::MS_PER_SECOND)->setTimezone($zone)->format(self::FORMAT),
        );
    }
}
