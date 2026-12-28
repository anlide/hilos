<?php

declare(strict_types=1);

namespace Hilos\Auth\Session;

use DateTimeZone;
use Hilos\I18n\Country\IpCountryFile;

/**
 * BrowserTimeZone - the one place that says whether a name a browser reported is a usable time zone (HIL-1582).
 *
 * A browser names its IANA zone on every socket connection. The name is a person's data, so it is kept only
 * when it is exactly an identifier of the IANA catalog, backward aliases included: UTC and the historical
 * aliases are accepted as they are, never rewritten to a canonical name. An empty or padded string, an
 * unknown name, a numeric offset and an abbreviation are not zones and are not kept.
 *
 * Stateless: the catalog is asked on every call, nothing is cached and no offset is computed here.
 */
final class BrowserTimeZone
{
    /** @var string Query parameter of the socket address that carries the browser's zone */
    public const string QUERY_PARAM = 'browserTimeZone';

    /** @var string Change-log action of the receipt under which the person's agent writes the last usable zone */
    public const string JOURNAL_ACTION = 'browser_time_zone_report';

    /**
     * Unambiguous single-country backward aliases mapped to canonical DateTimeZone::ALL targets.
     *
     * Source: IANA tzdb backward (2026f, public domain), aligned with PHP's zone.tab catalog so
     * territories with their own DateTimeZone::ALL entry resolve to their own ISO 3166-1 alpha-2
     * code. Countryless zones (UTC, GMT, Etc/*, UCT, Universal, Zulu, Greenwich, Factory), 11
     * multi-country POSIX names (CET, EET, MET, WET, EST, MST, HST, EST5EDT, CST6CDT, MST7MDT,
     * PST8PDT) and 2 historically multi-country names (GB-Eire, W-SU) are deliberately excluded
     * so countryCode() answers null for them.
     *
     * @var array<string, string>
     */
    private const array BACKWARD_CANONICAL = [
        'Africa/Asmera' => 'Africa/Asmara',
        'Africa/Timbuktu' => 'Africa/Bamako',
        'America/Argentina/ComodRivadavia' => 'America/Argentina/Catamarca',
        'America/Atka' => 'America/Adak',
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires',
        'America/Catamarca' => 'America/Argentina/Catamarca',
        'America/Coral_Harbour' => 'America/Atikokan',
        'America/Cordoba' => 'America/Argentina/Cordoba',
        'America/Ensenada' => 'America/Tijuana',
        'America/Fort_Wayne' => 'America/Indiana/Indianapolis',
        'America/Godthab' => 'America/Nuuk',
        'America/Indianapolis' => 'America/Indiana/Indianapolis',
        'America/Jujuy' => 'America/Argentina/Jujuy',
        'America/Knox_IN' => 'America/Indiana/Knox',
        'America/Louisville' => 'America/Kentucky/Louisville',
        'America/Mendoza' => 'America/Argentina/Mendoza',
        'America/Montreal' => 'America/Toronto',
        'America/Nipigon' => 'America/Toronto',
        'America/Pangnirtung' => 'America/Iqaluit',
        'America/Porto_Acre' => 'America/Rio_Branco',
        'America/Rainy_River' => 'America/Winnipeg',
        'America/Rosario' => 'America/Argentina/Cordoba',
        'America/Santa_Isabel' => 'America/Tijuana',
        'America/Shiprock' => 'America/Denver',
        'America/Thunder_Bay' => 'America/Toronto',
        'America/Virgin' => 'America/St_Thomas',
        'America/Yellowknife' => 'America/Edmonton',
        'Antarctica/South_Pole' => 'Antarctica/McMurdo',
        'Asia/Ashkhabad' => 'Asia/Ashgabat',
        'Asia/Calcutta' => 'Asia/Kolkata',
        'Asia/Choibalsan' => 'Asia/Ulaanbaatar',
        'Asia/Chongqing' => 'Asia/Shanghai',
        'Asia/Chungking' => 'Asia/Shanghai',
        'Asia/Dacca' => 'Asia/Dhaka',
        'Asia/Harbin' => 'Asia/Shanghai',
        'Asia/Istanbul' => 'Europe/Istanbul',
        'Asia/Kashgar' => 'Asia/Urumqi',
        'Asia/Katmandu' => 'Asia/Kathmandu',
        'Asia/Macao' => 'Asia/Macau',
        'Asia/Rangoon' => 'Asia/Yangon',
        'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
        'Asia/Tel_Aviv' => 'Asia/Jerusalem',
        'Asia/Thimbu' => 'Asia/Thimphu',
        'Asia/Ujung_Pandang' => 'Asia/Makassar',
        'Asia/Ulan_Bator' => 'Asia/Ulaanbaatar',
        'Atlantic/Faeroe' => 'Atlantic/Faroe',
        'Atlantic/Jan_Mayen' => 'Arctic/Longyearbyen',
        'Australia/ACT' => 'Australia/Sydney',
        'Australia/Canberra' => 'Australia/Sydney',
        'Australia/Currie' => 'Australia/Hobart',
        'Australia/LHI' => 'Australia/Lord_Howe',
        'Australia/NSW' => 'Australia/Sydney',
        'Australia/North' => 'Australia/Darwin',
        'Australia/Queensland' => 'Australia/Brisbane',
        'Australia/South' => 'Australia/Adelaide',
        'Australia/Tasmania' => 'Australia/Hobart',
        'Australia/Victoria' => 'Australia/Melbourne',
        'Australia/West' => 'Australia/Perth',
        'Australia/Yancowinna' => 'Australia/Broken_Hill',
        'Brazil/Acre' => 'America/Rio_Branco',
        'Brazil/DeNoronha' => 'America/Noronha',
        'Brazil/East' => 'America/Sao_Paulo',
        'Brazil/West' => 'America/Manaus',
        'Canada/Atlantic' => 'America/Halifax',
        'Canada/Central' => 'America/Winnipeg',
        'Canada/Eastern' => 'America/Toronto',
        'Canada/Mountain' => 'America/Edmonton',
        'Canada/Newfoundland' => 'America/St_Johns',
        'Canada/Pacific' => 'America/Vancouver',
        'Canada/Saskatchewan' => 'America/Regina',
        'Canada/Yukon' => 'America/Whitehorse',
        'Chile/Continental' => 'America/Santiago',
        'Chile/EasterIsland' => 'Pacific/Easter',
        'Cuba' => 'America/Havana',
        'Egypt' => 'Africa/Cairo',
        'Eire' => 'Europe/Dublin',
        'Europe/Belfast' => 'Europe/London',
        'Europe/Kiev' => 'Europe/Kyiv',
        'Europe/Nicosia' => 'Asia/Nicosia',
        'Europe/Tiraspol' => 'Europe/Chisinau',
        'Europe/Uzhgorod' => 'Europe/Kyiv',
        'Europe/Zaporozhye' => 'Europe/Kyiv',
        'GB' => 'Europe/London',
        'Hongkong' => 'Asia/Hong_Kong',
        'Iceland' => 'Atlantic/Reykjavik',
        'Iran' => 'Asia/Tehran',
        'Israel' => 'Asia/Jerusalem',
        'Jamaica' => 'America/Jamaica',
        'Japan' => 'Asia/Tokyo',
        'Kwajalein' => 'Pacific/Kwajalein',
        'Libya' => 'Africa/Tripoli',
        'Mexico/BajaNorte' => 'America/Tijuana',
        'Mexico/BajaSur' => 'America/Mazatlan',
        'Mexico/General' => 'America/Mexico_City',
        'NZ' => 'Pacific/Auckland',
        'NZ-CHAT' => 'Pacific/Chatham',
        'Navajo' => 'America/Denver',
        'PRC' => 'Asia/Shanghai',
        'Pacific/Enderbury' => 'Pacific/Kanton',
        'Pacific/Johnston' => 'Pacific/Honolulu',
        'Pacific/Ponape' => 'Pacific/Pohnpei',
        'Pacific/Samoa' => 'Pacific/Pago_Pago',
        'Pacific/Truk' => 'Pacific/Chuuk',
        'Pacific/Yap' => 'Pacific/Chuuk',
        'Poland' => 'Europe/Warsaw',
        'Portugal' => 'Europe/Lisbon',
        'ROC' => 'Asia/Taipei',
        'ROK' => 'Asia/Seoul',
        'Singapore' => 'Asia/Singapore',
        'Turkey' => 'Europe/Istanbul',
        'US/Alaska' => 'America/Anchorage',
        'US/Aleutian' => 'America/Adak',
        'US/Arizona' => 'America/Phoenix',
        'US/Central' => 'America/Chicago',
        'US/East-Indiana' => 'America/Indiana/Indianapolis',
        'US/Eastern' => 'America/New_York',
        'US/Hawaii' => 'Pacific/Honolulu',
        'US/Indiana-Starke' => 'America/Indiana/Knox',
        'US/Michigan' => 'America/Detroit',
        'US/Mountain' => 'America/Denver',
        'US/Pacific' => 'America/Los_Angeles',
        'US/Samoa' => 'Pacific/Pago_Pago',
    ];

    /**
     * Turns what the browser sent into what may be kept.
     *
     * Never refuses a connection: a zone that cannot be kept is simply absent.
     *
     * @param ?string $value Raw value of the query parameter, or null when the browser sent none
     * @return ?string The same name when it is a usable zone, null otherwise
     */
    public static function normalize(?string $value): ?string
    {
        if ($value === null || !self::isValid($value)) {
            return null;
        }

        return $value;
    }

    /**
     * Predicate indicating whether the name is exactly an identifier of the IANA catalog.
     *
     * @param string $value Name as the browser reported it
     * @return bool True for UTC, a canonical identifier or a backward alias, byte for byte
     */
    public static function isValid(string $value): bool
    {
        return in_array($value, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }

    /**
     * Resolves the country of a browser-reported time zone name from the process tzdb catalog.
     *
     * Canonical identifiers resolve directly from tzdb metadata; unambiguous single-country backward
     * aliases resolve through BACKWARD_CANONICAL. Unusable names, countryless zones (such as UTC,
     * GMT, and Etc/GMT offsets), and multi-country legacy names answer null.
     *
     * @param ?string $timeZone Raw or normalized browser time zone name, or null
     * @return ?string Two-letter uppercase ISO 3166-1 alpha-2 country code, or null when unknown
     */
    public static function countryCode(?string $timeZone): ?string
    {
        $normalized = self::normalize($timeZone);
        if ($normalized === null) {
            return null;
        }

        return self::countryCodeOf($normalized)
            ?? self::countryCodeOf(self::BACKWARD_CANONICAL[$normalized] ?? null);
    }

    /**
     * Reads the ISO 3166-1 alpha-2 country code from PHP's tzdb metadata for a single identifier.
     *
     * Verifies self::isValid() before instantiating DateTimeZone so a map target absent from
     * another tzdb version returns null without throwing.
     *
     * @param ?string $timeZone Candidate time zone identifier, or null
     * @return ?string Two-letter uppercase ISO 3166-1 alpha-2 country code, or null when unknown
     */
    private static function countryCodeOf(?string $timeZone): ?string
    {
        if ($timeZone === null || !self::isValid($timeZone)) {
            return null;
        }

        $location = new DateTimeZone($timeZone)->getLocation();
        $code = is_array($location) ? ($location['country_code'] ?? null) : null;

        return is_string($code) && IpCountryFile::isCountryCode($code) ? $code : null;
    }
}
