<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Session;

use DateTimeZone;
use Hilos\Auth\Session\BrowserTimeZone;
use Hilos\I18n\Country\IpCountryFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Unit tests for the exact-IANA check of a browser-reported time zone name (HIL-1582).
 */
final class BrowserTimeZoneTest extends TestCase
{
    public function testWireNamesAreFixed(): void
    {
        $this->assertSame('browserTimeZone', BrowserTimeZone::QUERY_PARAM);
        $this->assertSame('browser_time_zone_report', BrowserTimeZone::JOURNAL_ACTION);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function usableNames(): array
    {
        return [
            'canonical identifier' => ['Europe/Warsaw'],
            'two-segment identifier' => ['America/Argentina/Buenos_Aires'],
            'UTC' => ['UTC'],
            'backward alias' => ['US/Pacific'],
            'historical alias' => ['Asia/Calcutta'],
            'backward alias without region' => ['GB'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableNames(): array
    {
        return [
            'empty string' => [''],
            'only whitespace' => [' '],
            'leading whitespace' => [' Europe/Warsaw'],
            'trailing whitespace' => ['Europe/Warsaw '],
            'trailing newline' => ["Europe/Warsaw\n"],
            'wrong case' => ['europe/warsaw'],
            'unknown name' => ['Mars/Olympus_Mons'],
            'region without city' => ['Europe'],
            'numeric offset' => ['+02:00'],
            'compact numeric offset' => ['+0200'],
            'offset with sign only hours' => ['-05'],
            'abbreviation' => ['CEST'],
            'abbreviation with offset' => ['GMT+2'],
            'terminating byte' => ["Europe/Warsaw\0"],
        ];
    }

    #[DataProvider('usableNames')]
    public function testUsableNameIsValidAndKeptWithoutRewriting(string $name): void
    {
        $this->assertTrue(BrowserTimeZone::isValid($name));
        $this->assertSame($name, BrowserTimeZone::normalize($name));
    }

    #[DataProvider('unusableNames')]
    public function testUnusableNameIsNotValidAndNormalizesToNull(string $name): void
    {
        $this->assertFalse(BrowserTimeZone::isValid($name));
        $this->assertNull(BrowserTimeZone::normalize($name));
    }

    public function testMissingValueNormalizesToNull(): void
    {
        $this->assertNull(BrowserTimeZone::normalize(null));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function canonicalZonesWithCountry(): array
    {
        return [
            'Vienna' => ['Europe/Vienna', 'AT'],
            'Tokyo' => ['Asia/Tokyo', 'JP'],
            'London' => ['Europe/London', 'GB'],
            'Kyiv' => ['Europe/Kyiv', 'UA'],
            'New York' => ['America/New_York', 'US'],
            'Bratislava' => ['Europe/Bratislava', 'SK'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function backwardAliasesWithCountry(): array
    {
        return [
            'US/Pacific' => ['US/Pacific', 'US'],
            'Asia/Calcutta' => ['Asia/Calcutta', 'IN'],
            'Asia/Saigon' => ['Asia/Saigon', 'VN'],
            'America/Buenos_Aires' => ['America/Buenos_Aires', 'AR'],
            'GB' => ['GB', 'GB'],
            'Europe/Kiev' => ['Europe/Kiev', 'UA'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function countrylessZones(): array
    {
        return [
            'UTC' => ['UTC'],
            'Etc/UTC' => ['Etc/UTC'],
            'Etc/GMT-3' => ['Etc/GMT-3'],
            'GMT' => ['GMT'],
            'CET' => ['CET'],
            'EET' => ['EET'],
            'MET' => ['MET'],
            'WET' => ['WET'],
            'EST' => ['EST'],
            'MST' => ['MST'],
            'HST' => ['HST'],
            'EST5EDT' => ['EST5EDT'],
            'CST6CDT' => ['CST6CDT'],
            'MST7MDT' => ['MST7MDT'],
            'PST8PDT' => ['PST8PDT'],
            'GB-Eire' => ['GB-Eire'],
            'W-SU' => ['W-SU'],
        ];
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function missingAndUnusableValues(): iterable
    {
        yield 'missing' => [null];
        yield from self::unusableNames();
    }

    #[DataProvider('canonicalZonesWithCountry')]
    public function testCanonicalZoneResolvesItsCountryCode(string $timeZone, string $expectedCountry): void
    {
        $this->assertSame($expectedCountry, BrowserTimeZone::countryCode($timeZone));
    }

    #[DataProvider('backwardAliasesWithCountry')]
    public function testBackwardAliasResolvesItsCountryCode(string $timeZone, string $expectedCountry): void
    {
        $this->assertSame($expectedCountry, BrowserTimeZone::countryCode($timeZone));
    }

    public function testBackwardCanonicalMapEntriesResolveThroughCanonicalZones(): void
    {
        // Inspect the private alias catalog to verify every entry against live tzdb metadata.
        $map = new ReflectionClass(BrowserTimeZone::class)->getConstant('BACKWARD_CANONICAL');
        $this->assertIsArray($map);
        $this->assertNotEmpty($map);

        $canonicalZones = array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL));
        foreach ($map as $alias => $canonical) {
            $this->assertIsString($alias);
            $this->assertIsString($canonical);
            $this->assertTrue(BrowserTimeZone::isValid($alias), "Alias {$alias} must be valid in ALL_WITH_BC");
            $this->assertArrayNotHasKey($alias, $canonicalZones, "Alias {$alias} is already in DateTimeZone::ALL");
            $this->assertArrayHasKey($canonical, $canonicalZones, "Target {$canonical} for {$alias} must be in DateTimeZone::ALL");

            $canonicalCountry = BrowserTimeZone::countryCode($canonical);
            $this->assertNotNull($canonicalCountry, "Target {$canonical} for {$alias} must resolve a country code");
            $this->assertTrue(IpCountryFile::isCountryCode($canonicalCountry));
            $this->assertSame($canonicalCountry, BrowserTimeZone::countryCode($alias));
        }

        // Verify the private helper returns null without throwing when a target is absent from tzdb.
        $countryCodeOf = new ReflectionMethod(BrowserTimeZone::class, 'countryCodeOf');
        $this->assertNull($countryCodeOf->invoke(null, 'Mars/Olympus_Mons'));
    }

    #[DataProvider('countrylessZones')]
    public function testCountrylessZoneResolvesCountryCodeToNull(string $timeZone): void
    {
        $this->assertTrue(BrowserTimeZone::isValid($timeZone));
        $this->assertNull(BrowserTimeZone::countryCode($timeZone));
    }

    #[DataProvider('missingAndUnusableValues')]
    public function testMissingAndUnusableValuesResolveCountryCodeToNull(?string $value): void
    {
        $this->assertNull(BrowserTimeZone::countryCode($value));
    }
}
