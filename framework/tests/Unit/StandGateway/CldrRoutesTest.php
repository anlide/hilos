<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\StandGateway;

use Hilos\API\Router\HttpRouter;
use Hilos\Constants\HttpConstants;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\StandGateway\Behavior;
use Hilos\StandGateway\CldrRoutes;
use Hilos\StandGateway\GatewayRoutes;
use Hilos\StandGateway\StandGatewayHttpClient;
use Hilos\StandGateway\Store;
use PharData;
use PHPUnit\Framework\TestCase;
use RecursiveIteratorIterator;
use Socket;

/** Exercises the CLDR resident through the gateway's HTTP parser over socket pairs. */
final class CldrRoutesTest extends TestCase
{
    private const string CORE = 'cldr-core';
    private const string LOCALENAMES = 'cldr-localenames-full';
    private const string NUMBERS = 'cldr-numbers-full';
    private const array PACKAGES = [self::CORE, self::LOCALENAMES, self::NUMBERS];

    private const string OLD = '1.0.0';
    private const string NEW = '2.0.0';
    private const string MANIFEST = '/cldr/{key}/{package}/{version}';
    private const string ARCHIVE = '/cldr/{key}/{package}/-/{file}';
    private const string RELEASE = '/cldr/test/release';
    private const string FORGET = '/cldr/test/forget';
    private const string MODEL = '/model/api/generate';
    private const string ORIGIN = 'https://stand-gateway:18000';

    private const string CONTAINMENT = 'package/supplemental/territoryContainment.json';
    private const string CURRENCY_DATA = 'package/supplemental/currencyData.json';
    private const string CURRENCY_NAMES = 'package/main/en/currencies.json';
    private const array UN_MEMBERS = ['KR', 'IS', 'AE', 'PA'];
    private const array TERRITORIES = [...self::UN_MEMBERS, 'PS', 'VA', 'HK', 'TW', 'GG', 'AQ'];

    private string $directory;
    private int $archiveNumber = 0;

    public static function setUpBeforeClass(): void
    {
        foreach ([
            'InvalidBehaviorException', 'Behavior', 'Store', 'GatewayResident', 'StandGatewayHttpClient', 'StandGatewayTlsServer',
            'GatewayRoutes', 'InvalidCldrReleaseException', 'CldrRelease', 'CldrRoutes',
        ] as $class) {
            require_once dirname(__DIR__, 3) . '/docker/stand-gateway/src/' . $class . '.php';
        }
    }

    protected function setUp(): void
    {
        Store::reset();
        $this->directory = sys_get_temp_dir() . '/hilos-cldr-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        Store::reset();
    }

    public function testTheOldReleasePublishesThreeConsistentAndRepeatableArchives(): void
    {
        $this->publish('run-A', self::OLD);
        $files = [];
        foreach (self::PACKAGES as $package) {
            $manifest = $this->manifest('run-A', $package);
            $metadata = ['name' => $package, 'version' => self::OLD, 'license' => 'Unicode-3.0'];
            if ($package !== self::CORE) {
                $metadata['peerDependencies'] = [self::CORE => self::OLD];
            }
            $this->assertSame($metadata, array_diff_key($manifest, ['dist' => true]));
            $this->assertSame($manifest, $this->manifest('run-A', $package, self::OLD));

            $path = $this->archivePath('run-A', $package, self::OLD);
            $this->assertSame(self::ORIGIN . $path, $manifest['dist']['tarball']);
            $bytes = $this->archive($path);
            $this->assertSame($bytes, $this->archive($path));
            $files[$package] = $this->verifiedFiles($manifest, $bytes);
            $this->assertSame($metadata + ['cldrVersion' => self::OLD], $this->decode($files[$package]['package/package.json']));
            $this->assertSame(1, substr_count($files[$package]['package/LICENSE'], "\n"));
            $this->assertStringContainsString('Synthetic stand data', $files[$package]['package/LICENSE']);
        }

        $core = $files[self::CORE];
        $this->assertCount(4, $core);
        $this->assertSame(
            ['_contains' => self::UN_MEMBERS, '_grouping' => 'true'],
            $this->decode($core[self::CONTAINMENT])['supplemental']['territoryContainment']['UN'],
        );
        $this->assertSame([
            'KR' => [['KRW' => ['_from' => '2000-01-01']]],
            'IS' => [['ISK' => ['_from' => '2000-01-01']], ['ISJ' => ['_from' => '1950-01-01', '_to' => '2000-01-01']]],
            'AE' => [['AED' => ['_from' => '2000-01-01']]],
            'PA' => [['PAB' => ['_from' => '2000-01-01']], ['USD' => ['_from' => '2000-01-01']]],
            'PS' => [['ILS' => ['_from' => '2000-01-01']], ['JOD' => ['_from' => '2000-01-01']]],
            'VA' => [['EUR' => ['_from' => '2000-01-01']]],
            'HK' => [['HKD' => ['_from' => '2000-01-01']]],
            'TW' => [['TWD' => ['_from' => '2000-01-01']]],
            'GG' => [['GBP' => ['_from' => '2000-01-01']]],
            'AQ' => [['XXX' => ['_from' => '2000-01-01', '_tender' => 'false']]],
        ], $this->decode($core[self::CURRENCY_DATA])['supplemental']['currencyData']['region']);

        $languages = [];
        foreach (BuiltInI18nCatalog::languages() as $language) {
            $languages[] = $language->code;
        }
        $names = $files[self::LOCALENAMES];
        $this->assertCount(2 + 2 * count($languages), $names);
        foreach ($languages as $locale) {
            foreach (['territories' => self::TERRITORIES, 'languages' => $languages] as $list => $codes) {
                $label = $list === 'territories' ? 'Country' : 'Language';
                $expected = [];
                foreach ($codes as $code) {
                    $expected[$code] = "$label $code / $locale / " . self::OLD;
                }
                $this->assertSame($expected, $this->names($names, $locale, $list));
            }
        }

        $numbers = $files[self::NUMBERS];
        $this->assertCount(3, $numbers);
        $currencies = $this->decode($numbers[self::CURRENCY_NAMES])['main']['en']['numbers']['currencies'];
        $this->assertSame([
            'KRW' => ['₩', '₩'],
            'ISK' => ['ISK', 'kr'],
            'ISJ' => ['ISJ'],
            'AED' => ['AED'],
            'PAB' => ['PAB'],
            'USD' => ['$', '$'],
            'ILS' => ['₪', '₪'],
            'JOD' => ['JOD'],
            'EUR' => ['€', '€'],
            'HKD' => ['HK$', '$'],
            'TWD' => ['NT$', '$'],
            'GBP' => ['£', '£'],
            'XXX' => ['XXX'],
        ], array_map(static function (array $currency): array {
            unset($currency['displayName']);

            return array_values($currency);
        }, $currencies));
        foreach ($currencies as $code => $currency) {
            $this->assertSame("Currency $code / en / " . self::OLD, $currency['displayName']);
            $this->assertSame(isset($currency['symbol-alt-narrow']) ? ['displayName', 'symbol', 'symbol-alt-narrow'] : [
                'displayName',
                'symbol',
            ], array_keys($currency));
        }
    }

    public function testLatestMovesToTheNewReleaseAndTheOldNumberStaysAvailable(): void
    {
        $this->publish('run-A', self::OLD);
        $original = [];
        foreach (self::PACKAGES as $package) {
            $original[$package] = $this->manifest('run-A', $package);
        }
        $this->publish('run-A', self::NEW);

        $new = [];
        foreach (self::PACKAGES as $package) {
            $manifest = $this->manifest('run-A', $package);
            $this->assertSame(self::NEW, $manifest['version']);
            $this->assertSame($original[$package], $this->manifest('run-A', $package, self::OLD));
            $this->verifiedFiles($original[$package], $this->archive($this->archivePath('run-A', $package, self::OLD)));
            $new[$package] = $this->verifiedFiles($manifest, $this->archive($this->archivePath('run-A', $package, self::NEW)));
        }

        $this->assertSame(
            [...self::UN_MEMBERS, 'FJ'],
            $this->decode($new[self::CORE][self::CONTAINMENT])['supplemental']['territoryContainment']['UN']['_contains'],
        );
        $this->assertSame(
            [['FJD' => ['_from' => '2000-01-01']]],
            $this->decode($new[self::CORE][self::CURRENCY_DATA])['supplemental']['currencyData']['region']['FJ'],
        );
        $this->assertSame('Country FJ / en / 2.0.0', $this->names($new[self::LOCALENAMES], 'en', 'territories')['FJ']);
        $currencies = $this->decode($new[self::NUMBERS][self::CURRENCY_NAMES])['main']['en']['numbers']['currencies'];
        $this->assertSame('Íkr', $currencies['ISK']['symbol-alt-narrow']);
        $this->assertSame(['displayName' => 'Currency FJD / en / 2.0.0', 'symbol' => 'FJD', 'symbol-alt-narrow' => '$'], $currencies['FJD']);
    }

    public function testOmissionsRemoveExactlyTheNamedPairsAndKeepTheArchiveConsistent(): void
    {
        $this->publish('run-A', self::NEW);
        $path = $this->archivePath('run-A', self::LOCALENAMES, self::NEW);
        $original = $this->files($this->archive($path));
        $this->publish('run-A', self::NEW, ['omit' => [
            ['list' => 'territories', 'locale' => 'en', 'code' => 'FJ'],
            ['list' => 'languages', 'locale' => 'de', 'code' => 'de'],
        ]]);
        $files = $this->verifiedFiles($this->manifest('run-A', self::LOCALENAMES), $this->archive($path));

        $this->assertSame(array_keys($original), array_keys($files));
        foreach (['en' => ['territories', 'FJ'], 'de' => ['languages', 'de']] as $locale => [$list, $code]) {
            $expected = $this->names($original, $locale, $list);
            $this->assertArrayHasKey($code, $expected);
            unset($expected[$code]);
            $this->assertSame($expected, $this->names($files, $locale, $list));
            unset($original["package/main/$locale/$list.json"], $files["package/main/$locale/$list.json"]);
        }
        $this->assertSame($original, $files);

        $this->publish('run-A', self::NEW);
        $restored = $this->files($this->archive($path));
        $this->assertSame('Country FJ / en / 2.0.0', $this->names($restored, 'en', 'territories')['FJ']);
        $this->assertSame('Language de / de / 2.0.0', $this->names($restored, 'de', 'languages')['de']);
    }

    public function testMissingPartsFallBackAndInvalidPartsKeepFullArchiveMetadata(): void
    {
        $this->notPublished('/cldr/run-A/cldr-core/latest');
        $this->publish('run-A', self::NEW, ['parts' => [self::CORE => 'missing']]);
        $this->notPublished('/cldr/run-A/cldr-core/latest');

        $this->publish('run-A', self::OLD);
        $this->publish('run-A', self::NEW, ['parts' => [self::CORE => 'valid']]);
        $numbersPath = $this->archivePath('run-A', self::NUMBERS, self::NEW);
        $complete = $this->archive($numbersPath);
        $manifest = $this->manifest('run-A', self::NUMBERS);
        $this->publish('run-A', self::NEW, ['parts' => [self::CORE => 'missing', self::NUMBERS => 'invalid']]);

        $this->notPublished('/cldr/run-A/cldr-core/2.0.0');
        $this->notPublished($this->archivePath('run-A', self::CORE, self::NEW));
        $this->assertSame($this->manifest('run-A', self::CORE, self::OLD), $this->manifest('run-A', self::CORE));
        $this->assertSame($manifest, $this->manifest('run-A', self::NUMBERS));
        $short = $this->archive($numbersPath);
        $this->assertSame(substr($complete, 0, intdiv(strlen($complete), 2)), $short);
        $this->assertNotSame($manifest['dist']['integrity'], $this->integrity($short));

        $localenames = $this->manifest('run-A', self::LOCALENAMES);
        $this->assertSame(self::NEW, $localenames['version']);
        $this->verifiedFiles($localenames, $this->archive($this->archivePath('run-A', self::LOCALENAMES, self::NEW)));

        $this->publish('run-A', self::NEW, ['parts' => (object)[]]);
        $this->assertSame(self::NEW, $this->manifest('run-A', self::CORE)['version']);
        $this->assertSame($complete, $this->archive($numbersPath));
    }

    public function testEachProviderRouteSpendsOneRefusalForItsOwnPackageAcrossVersions(): void
    {
        $this->publish('run-A', self::OLD);
        $this->publish('run-A', self::NEW);
        $refusal = Behavior::fromFields(['status' => HttpConstants::HTTP_SERVICE_UNAVAILABLE]);
        Store::pushBehavior(self::MANIFEST, 'run-A:cldr-core', $refusal);
        Store::pushBehavior(self::ARCHIVE, 'run-A:cldr-core', $refusal);

        $this->assertSame(self::NEW, $this->manifest('run-A', self::NUMBERS)['version']);
        $this->archive($this->archivePath('run-A', self::NUMBERS, self::NEW));
        foreach ([
            self::MANIFEST,
            self::ARCHIVE,
            '/cldr/run-A/cldr-other/latest',
            '/cldr/run-A/cldr-core/3.0.0',
            '/cldr/run-A/cldr-core/-/cldr-numbers-2.0.0.tgz',
            '/cldr/run-A/cldr-core/-/cldr-core-latest.tgz',
        ] as $path) {
            $this->notPublished($path);
        }

        $error = ['ok' => false, 'error' => 'STATUS_DICTATED'];
        $manifestPath = '/cldr/run-A/cldr-core/1.0.0';
        $archivePath = $this->archivePath('run-A', self::CORE, self::NEW);
        $this->assertSame($error, $this->json(HttpConstants::METHOD_GET, $manifestPath, [], HttpConstants::HTTP_SERVICE_UNAVAILABLE));
        $this->assertSame(self::OLD, $this->manifest('run-A', self::CORE, self::OLD)['version']);
        $this->assertSame($error, $this->json(HttpConstants::METHOD_GET, $archivePath, [], HttpConstants::HTTP_SERVICE_UNAVAILABLE));
        $this->verifiedFiles($this->manifest('run-A', self::CORE), $this->archive($archivePath));
    }

    public function testRepeatedCleanupLeavesOtherKeysAndChannelsAlone(): void
    {
        $this->publish('run-A', self::OLD);
        $this->publish('run-A', self::NEW);
        $this->publish('run-AB', self::NEW);
        $refusal = Behavior::fromFields(['status' => HttpConstants::HTTP_SERVICE_UNAVAILABLE]);
        foreach ([self::MANIFEST, self::ARCHIVE] as $path) {
            foreach (['run-A:cldr-core', 'run-A:cldr-numbers-full', 'run-AB:cldr-core'] as $key) {
                Store::pushBehavior($path, $key, $refusal);
                Store::pushRelease($path, $key);
            }
        }
        Store::pushBehavior(self::MODEL, 'run-A:cldr-core', $refusal);
        Store::pushRelease(self::MODEL, 'run-A:cldr-core');
        Store::pushAnswer('run-A', 'local model answer');
        $this->forget('run-A');
        $this->forget('run-A');

        $this->notPublished('/cldr/run-A/cldr-core/latest');
        $this->notPublished('/cldr/run-A/cldr-numbers-full/1.0.0');
        $this->notPublished($this->archivePath('run-A', self::CORE, self::NEW));
        $this->assertSame(self::NEW, $this->manifest('run-AB', self::NUMBERS)['version']);
        $state = $this->decode((string)file_get_contents('/tmp/stand-gateway-state.json'));
        $this->assertSame(['run-AB' => [self::NEW => ['parts' => [], 'omit' => []]]], $state['cldr']);
        $this->assertSame([
            self::MANIFEST => ['run-AB:cldr-core' => [$refusal->toArray()]],
            self::ARCHIVE => ['run-AB:cldr-core' => [$refusal->toArray()]],
            self::MODEL => ['run-A:cldr-core' => [$refusal->toArray()]],
        ], $state['behaviors']);
        $this->assertSame([
            self::MANIFEST => ['run-AB:cldr-core' => 1],
            self::ARCHIVE => ['run-AB:cldr-core' => 1],
            self::MODEL => ['run-A:cldr-core' => 1],
        ], $state['releases']);
        $this->assertSame(['run-A' => ['local model answer']], $state['answers']);

        $this->forget('run-AB');
        $state = $this->decode((string)file_get_contents('/tmp/stand-gateway-state.json'));
        $this->assertSame([[], [self::MODEL], [self::MODEL]], [
            $state['cldr'],
            array_keys($state['behaviors']),
            array_keys($state['releases']),
        ]);

        $this->publish('2026', self::OLD);
        $this->assertSame(self::OLD, $this->manifest('2026', self::CORE)['version']);
        Store::reset();
        $this->notPublished('/cldr/2026/cldr-core/latest');
    }

    public function testMistakenDeclarationsNameTheFirstErrorAndPreserveThePublishedRelease(): void
    {
        $this->publish('run-A', self::OLD, [
            'parts' => [self::NUMBERS => 'missing'],
            'omit' => [['list' => 'territories', 'locale' => 'en', 'code' => 'IS']],
        ]);
        $prepared = Store::cldrReleases('run-A');
        $this->notPublished($this->archivePath('run-A', self::NUMBERS, self::OLD));
        $valid = ['key' => 'run-A', 'version' => self::OLD, 'parts' => [self::CORE => 'missing']];
        foreach ([
            [['key' => '', 'part' => self::CORE], 'FIELD_UNKNOWN'],
            [['key' => 'run A', 'version' => 'latest'], 'KEY_INVALID'],
            [['key' => 2026], 'KEY_INVALID'],
            [['version' => 'latest', 'parts' => null], 'VERSION_INVALID'],
            [['version' => 1], 'VERSION_INVALID'],
            [['parts' => null, 'omit' => null], 'PARTS_INVALID'],
            [['parts' => []], 'PARTS_INVALID'],
            [['parts' => ['valid']], 'PARTS_INVALID'],
            [['parts' => (object)['valid']], 'PARTS_INVALID'],
            [['parts' => ['cldr-number-full' => 'valid']], 'PARTS_INVALID'],
            [['parts' => [self::CORE => 'broken']], 'PARTS_INVALID'],
            [['omit' => null], 'OMIT_INVALID'],
            [['omit' => (object)[]], 'OMIT_INVALID'],
            [['omit' => (object)[['list' => 'territories', 'locale' => 'en', 'code' => 'IS']]], 'OMIT_INVALID'],
            [['omit' => ['countries' => 'IS']], 'OMIT_INVALID'],
            [['omit' => ['IS']], 'OMIT_INVALID'],
            [['omit' => [['territories', 'en', 'IS']]], 'OMIT_INVALID'],
            [['omit' => [['list' => 'territories', 'language' => 'en', 'code' => 'IS']]], 'OMIT_INVALID'],
            [['omit' => [['list' => 'countries', 'locale' => 'en', 'code' => 'IS']]], 'OMIT_INVALID'],
            [['omit' => [['list' => 'territories', 'locale' => 'EN', 'code' => 'IS']]], 'OMIT_INVALID'],
            [['omit' => [['list' => 'territories', 'locale' => 'en', 'code' => 'FJ']]], 'OMIT_INVALID'],
            [['omit' => [['list' => 'languages', 'locale' => 'en', 'code' => 'EN']]], 'OMIT_INVALID'],
        ] as [$mistake, $error]) {
            $this->assertSame(
                ['ok' => false, 'error' => $error],
                $this->json(HttpConstants::METHOD_POST, self::RELEASE, $mistake + $valid, HttpConstants::HTTP_BAD_REQUEST),
            );
            $this->assertSame($prepared, Store::cldrReleases('run-A'));
        }
        foreach ([[['key' => '', 'version' => self::OLD], 'FIELD_UNKNOWN'], [['key' => ''], 'KEY_INVALID']] as [$mistake, $error]) {
            $this->assertSame(
                ['ok' => false, 'error' => $error],
                $this->json(HttpConstants::METHOD_POST, self::FORGET, $mistake, HttpConstants::HTTP_BAD_REQUEST),
            );
            $this->assertSame($prepared, Store::cldrReleases('run-A'));
        }

        $this->publish('run-A', self::OLD, ['parts' => (object)[], 'omit' => []]);
        $this->assertSame([self::OLD => ['parts' => [], 'omit' => []]], Store::cldrReleases('run-A'));
        foreach (self::PACKAGES as $package) {
            $this->assertSame(self::OLD, $this->manifest('run-A', $package)['version']);
        }
        $files = $this->files($this->archive($this->archivePath('run-A', self::LOCALENAMES, self::OLD)));
        $this->assertSame('Country IS / en / 1.0.0', $this->names($files, 'en', 'territories')['IS']);
    }

    /** @param array<string, mixed> $options Extra release fields */
    private function publish(string $key, string $version, array $options = []): void
    {
        $this->assertSame(['ok' => true], $this->json(HttpConstants::METHOD_POST, self::RELEASE, ['key' => $key, 'version' => $version] + $options));
    }

    private function forget(string $key): void
    {
        $this->assertSame(['ok' => true], $this->json(HttpConstants::METHOD_POST, self::FORGET, ['key' => $key]));
    }

    /** @return array<string, mixed> JSON manifest received from the registry */
    private function manifest(string $key, string $package, string $version = 'latest'): array
    {
        return $this->json(HttpConstants::METHOD_GET, "/cldr/$key/$package/$version");
    }

    private function archivePath(string $key, string $package, string $version): string
    {
        return "/cldr/$key/$package/-/$package-$version.tgz";
    }

    private function archive(string $path): string
    {
        return $this->exchange(HttpConstants::METHOD_GET, $path, [], HttpConstants::HTTP_OK, HttpConstants::CONTENT_TYPE_OCTET_STREAM);
    }

    private function notPublished(string $path): void
    {
        $this->assertSame(
            ['ok' => false, 'error' => 'NOT_PUBLISHED'],
            $this->json(HttpConstants::METHOD_GET, $path, [], HttpConstants::HTTP_NOT_FOUND),
        );
    }

    /**
     * @param array<string, mixed> $manifest Metadata from the registry
     * @return array<string, string> Archive contents by relative path
     */
    private function verifiedFiles(array $manifest, string $bytes): array
    {
        $this->assertSame($this->integrity($bytes), $manifest['dist']['integrity']);
        $files = $this->files($bytes);
        $this->assertSame(count($files), $manifest['dist']['fileCount']);
        $this->assertSame(array_sum(array_map(strlen(...), $files)), $manifest['dist']['unpackedSize']);

        return $files;
    }

    private function integrity(string $bytes): string
    {
        return 'sha512-' . base64_encode(hash('sha512', $bytes, true));
    }

    /** @return array<string, string> Regular tar members read by PHP's archive reader */
    private function files(string $bytes): array
    {
        $path = $this->directory . '/' . ++$this->archiveNumber . '.tar.gz';
        $this->assertSame(strlen($bytes), file_put_contents($path, $bytes));
        $archive = new PharData($path);
        $files = [];
        foreach (new RecursiveIteratorIterator($archive) as $entry) {
            $relative = substr($entry->getPathname(), strlen('phar://' . $path . '/'));
            $this->assertSame(0644, $entry->getPerms() & 0777);
            $this->assertSame(0, $entry->getMTime());
            $files[$relative] = $entry->getContent();
        }
        ksort($files);

        return $files;
    }

    /**
     * @param array<string, string> $files Archive contents by path
     * @return array<string, string> One locale's names for the given list
     */
    private function names(array $files, string $locale, string $list): array
    {
        return $this->decode($files["package/main/$locale/$list.json"])['main'][$locale]['localeDisplayNames'][$list];
    }

    /** @return array<string, mixed> Decoded fixture or response */
    private function decode(string $json): array
    {
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $body Request fields
     * @return array<string, mixed> Decoded JSON response
     */
    private function json(string $method, string $path, array $body = [], int $status = HttpConstants::HTTP_OK): array
    {
        return $this->decode($this->exchange($method, $path, $body, $status, HttpConstants::CONTENT_TYPE_JSON));
    }

    /**
     * @param array<string, mixed> $body Request fields
     * @return string Exact response bytes, checked against the declared Content-Length
     */
    private function exchange(string $method, string $path, array $body, int $status, string $contentType): string
    {
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$server, $peer] = $pair;
        try {
            $this->assertTrue(socket_set_nonblock($server));
            $client = new StandGatewayHttpClient($server);
            $router = new HttpRouter();
            $client->setRouter($router);
            new CldrRoutes()->register(new GatewayRoutes($router, $client));
            $json = json_encode($body, JSON_THROW_ON_ERROR);
            $request = "$method $path HTTP/1.1\r\nHost: stand-gateway\r\nContent-Type: application/json\r\n"
                . 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json;
            $this->assertSame(strlen($request), socket_write($peer, $request));
            $client->read();
            $response = $this->receive($peer);
            while ($client->hasPendingWrite()) {
                $client->write();
                $chunk = $this->receive($peer);
                $this->assertNotSame('', $chunk, "Pending response bytes did not reach the peer for $path");
                $response .= $chunk;
            }
        } finally {
            socket_close($server);
            socket_close($peer);
        }

        $this->assertStringStartsWith("HTTP/1.1 $status ", $response, $path);
        [$head, $bytes] = explode("\r\n\r\n", $response, 2);
        $this->assertStringContainsString("\r\nContent-Type: $contentType\r\n", $head . "\r\n", $path);
        $this->assertStringContainsString("\r\nContent-Length: " . strlen($bytes) . "\r\n", $head . "\r\n", $path);

        return $bytes;
    }

    /** @return string All available bytes without waiting for the connection to close */
    private function receive(Socket $peer): string
    {
        $response = '';
        while (true) {
            $read = [$peer];
            $write = $except = null;
            if (socket_select($read, $write, $except, 0) !== 1) {
                return $response;
            }
            $chunk = socket_read($peer, 65536);
            if ($chunk === '' || $chunk === false) {
                return $response;
            }
            $response .= $chunk;
        }
    }
}
