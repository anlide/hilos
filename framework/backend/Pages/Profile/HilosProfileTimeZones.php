<?php

declare(strict_types=1);

namespace Hilos\Pages\Profile;

use DateTimeZone;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\I18n\Country\IpCountryFile;

/** Projects the process tzdb catalog into the profile's scalar list snapshot. */
final class HilosProfileTimeZones
{
    public const string LIST = 'profileTimeZones';
    public const string SLOT = 'timeZone';
    public const string COUNTRY_CODE_SLOT = 'countryCode';

    /**
     * @return array{cleared: true, items: list<array{itemKey: string, slots: array{timeZone: string, countryCode: ?string}}>} Full sorted catalog
     *     snapshot
     */
    public static function toArray(): array
    {
        $timeZones = array_unique([...DateTimeZone::listIdentifiers(DateTimeZone::ALL), TimeConstants::UTC_TIME_ZONE]);
        sort($timeZones, SORT_STRING);
        $items = [];
        foreach ($timeZones as $timeZone) {
            $location = new DateTimeZone($timeZone)->getLocation();
            $code = is_array($location) ? ($location['country_code'] ?? null) : null;
            $items[] = [
                PagePayload::itemKey => $timeZone,
                PagePayload::slots => [
                    self::SLOT => $timeZone,
                    self::COUNTRY_CODE_SLOT => is_string($code) && IpCountryFile::isCountryCode($code) ? $code : null,
                ],
            ];
        }

        return [PagePayload::cleared => true, PagePayload::items => $items];
    }
}
