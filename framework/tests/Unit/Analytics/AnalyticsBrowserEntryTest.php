<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsBrowserEntryTest extends TestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function testTheBrowserFieldsAreNormalizedIndependently(): void
    {
        $entry = AnalyticsBrowserEntry::fromBrowser(
            'app.example', self::KEY, 'XN--BCHER-KVA.Example.', '  Newsletter ',
            ' email ', ['incorrect list'], 123, '  Été ✨  ',
        );

        self::assertNotNull($entry);
        self::assertSame(self::KEY, $entry->entryKey);
        self::assertSame('xn--bcher-kva.example', $entry->referrerDomain);
        self::assertSame('Newsletter', $entry->utmSource);
        self::assertSame('email', $entry->utmMedium);
        self::assertNull($entry->utmCampaign);
        self::assertNull($entry->utmTerm);
        self::assertSame('Été ✨', $entry->utmContent);
    }

    public function testTheKeyMustMatchThroughTheAbsoluteEnd(): void
    {
        foreach ([null, 123, str_repeat('a', 31), strtoupper(self::KEY), self::KEY . "\n"] as $key) {
            self::assertNull(AnalyticsBrowserEntry::fromBrowser(null, $key));
        }
    }

    /**
     * @param ?string $origin The connection's Origin
     * @param string $domain Candidate referring domain
     * @param ?string $expected Canonical external DNS name
     */
    #[DataProvider('domainCases')]
    public function testOnlyAnExternalDnsNameIsKept(?string $origin, string $domain, ?string $expected): void
    {
        $entry = AnalyticsBrowserEntry::fromBrowser(AnalyticsBrowserEntry::originHost($origin), self::KEY, $domain);
        self::assertNotNull($entry);
        self::assertSame($expected, $entry->referrerDomain);
    }

    /** @return iterable<string, array{?string, string, ?string}> Origin, domain and expected result */
    public static function domainCases(): iterable
    {
        yield 'same host' => ['https://App.Example.:8443', 'app.example.', null];
        yield 'subdomain is distinct' => ['https://app.example', 'news.app.example', 'news.app.example'];
        yield 'absent origin' => [null, 'news.example', null];
        yield 'opaque origin' => ['null', 'news.example', null];
        yield 'origin with a path' => ['https://app.example/page', 'news.example', null];
        yield 'IPv6 origin' => ['http://[::1]:8080', 'news.example', 'news.example'];
        yield 'pasted URL' => ['https://app.example', 'https://news.example', null];
        yield 'domain with path' => ['https://app.example', 'news.example/home', null];
        yield 'domain with port' => ['https://app.example', 'news.example:443', null];
        yield 'domain with parameters' => ['https://app.example', 'news.example?item=1', null];
        yield 'IPv4 referrer' => ['https://app.example', '192.0.2.1', null];
        yield 'IPv6 referrer' => ['https://app.example', '2001:db8::1', null];
        yield 'unencoded international name' => ['https://app.example', 'bücher.example', null];
        yield 'empty label' => ['https://app.example', 'news..example', null];
        yield 'trailing hyphen' => ['https://app.example', 'news-.example', null];
        yield 'label too long' => ['https://app.example', str_repeat('a', 64) . '.example', null];
        $longName = str_repeat(str_repeat('a', 63) . '.', 3) . str_repeat('a', 61);
        yield '253 characters' => ['https://app.example', $longName . '.', $longName];
        yield '254 characters' => ['https://app.example', $longName . 'a', null];
    }

    /**
     * @param string $label Candidate campaign label
     * @param ?string $expected Canonical campaign label
     */
    #[DataProvider('labelCases')]
    public function testCampaignLabelsMustBeIndividualUnicodeValues(string $label, ?string $expected): void
    {
        $entry = AnalyticsBrowserEntry::fromBrowser(null, self::KEY, utmSource: $label, utmMedium: 'Email');
        self::assertNotNull($entry);
        self::assertSame($expected, $entry->utmSource);
        self::assertSame('Email', $entry->utmMedium);
    }

    /** @return iterable<string, array{string, ?string}> Label and expected result */
    public static function labelCases(): iterable
    {
        yield 'blank' => ['  ', null];
        yield 'trailing line break' => ["Newsletter\n", null];
        yield 'embedded tab' => ["Spring\tCatalog", null];
        yield 'invalid UTF-8' => ["Summer \xC3", null];
        yield 'pasted link inside label' => ['See https://news.example', null];
        yield 'pasted address link' => ['Contact mailto:news@example.test', null];
        yield 'pasted relative path' => ['spring/catalog', null];
        yield 'pasted fragment' => ['#spring', null];
        yield 'pasted parameters' => ['source=news&medium=email', null];
        yield 'encoded path' => ['spring%2Fcatalog', null];
        yield 'encoded query' => ['spring%3fyear%3D2026', null];
        yield 'encoded fragment' => ['spring%23catalog', null];
        yield 'punctuation in text' => ['Spring & Summer: Preview 50%', 'Spring & Summer: Preview 50%'];
        yield '255 Unicode characters' => [str_repeat('界', 255), str_repeat('界', 255)];
        yield '256 Unicode characters' => [str_repeat('界', 256), null];
    }
}
