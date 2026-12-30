<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Environment;

use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\Exception\MissingEnvironmentVariableException;
use Hilos\Environment\Exception\MissingRequiredEnvironmentException;
use Hilos\Environment\InstallationOrigin;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for HILOS_ORIGINS catalog metadata, parsing, header matching, and refusal statuses.
 */
final class InstallationOriginsTest extends TestCase
{
    private const string FIXTURE_PATH = __DIR__ . '/../../Fixtures/installation-origins.json';

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
        putenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::TEST->value);
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        parent::tearDown();
    }

    public function testCatalogRequiresNonSensitiveClusterWideStringWithoutDefault(): void
    {
        $entry = EnvCatalogStub::getCatalog()[EnvConstants::HILOS_ORIGINS->name];

        $this->assertSame(EnvCatalogConstants::TYPE_STRING, $entry[EnvCatalogConstants::CATALOG_ENTRY_TYPE]);
        $this->assertTrue($entry[EnvCatalogConstants::CATALOG_ENTRY_THROW_IF_MISSING]);
        $this->assertTrue($entry[EnvCatalogConstants::CATALOG_ENTRY_EMPTY_IS_MISSING]);
        $this->assertArrayNotHasKey(EnvCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE, $entry);
        $this->assertArrayNotHasKey(EnvCatalogConstants::CATALOG_ENTRY_PER_NODE, $entry);
        $this->assertFalse(Hilos::$env->sensitiveFor(EnvConstants::HILOS_ORIGINS));
        $this->assertFalse(Hilos::$env->perNodeFor(EnvConstants::HILOS_ORIGINS));
        $this->assertFalse(Hilos::$env->visibleInAdminViewMode(EnvConstants::HILOS_ORIGINS));
    }

    /** @return iterable<string, array{?string}> Missing, empty, and whitespace-only env values */
    public static function missingOriginValues(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
    }

    #[DataProvider('missingOriginValues')]
    public function testMissingEmptyAndWhitespaceOriginsAreListedAsMissingRequired(?string $value): void
    {
        if ($value !== null) {
            putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $value);
        }

        $missing = Hilos::$env->missingRequired();
        $this->assertContains(EnvConstants::HILOS_ORIGINS->name, $missing);
        $this->assertStringContainsString(
            "\n- " . EnvConstants::HILOS_ORIGINS->name,
            MissingRequiredEnvironmentException::forNames(Hilos::class, $missing)->getMessage(),
        );

        $this->expectException(MissingEnvironmentVariableException::class);
        $this->expectExceptionMessage(EnvConstants::HILOS_ORIGINS->name);
        InstallationOrigins::fromEnv();
    }

    public function testHttpMisdirectedRequestConstantAndReasonPhrase(): void
    {
        $this->assertSame(421, HttpConstants::HTTP_MISDIRECTED_REQUEST);
        $this->assertSame('Misdirected Request', HttpConstants::HTTP_STATUS_TEXTS[HttpConstants::HTTP_MISDIRECTED_REQUEST]);
    }

    public function testInstallationOriginDefaultPortsAndHasDefaultPort(): void
    {
        $this->assertSame(80, InstallationOrigin::defaultPortForScheme(InstallationOrigin::SCHEME_HTTP));
        $this->assertSame(443, InstallationOrigin::defaultPortForScheme(InstallationOrigin::SCHEME_HTTPS));

        $origins = InstallationOrigins::parse(
            'http://localhost,https://example.org,http://localhost:443,https://localhost:80',
            AppEnv::DEV,
        );
        $entries = $origins->entries();

        $this->assertTrue($entries[0]->hasDefaultPort());
        $this->assertTrue($entries[1]->hasDefaultPort());
        $this->assertFalse($entries[2]->hasDefaultPort());
        $this->assertFalse($entries[3]->hasDefaultPort());

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage('ws');
        InstallationOrigin::defaultPortForScheme('ws');
    }

    /**
     * @return iterable<string, array{string, ?string, string, list<string>, list<array{scheme: string, host: string, port: int, origin: string}>}>
     */
    public static function validFixtureCases(): iterable
    {
        $fixture = self::loadFixture();
        foreach ($fixture['valid'] as $case) {
            yield $case['name'] => [
                $case['input'],
                $case['appEnv'],
                $case['primaryOrigin'],
                $case['origins'],
                $case['entries'],
            ];
        }
    }

    /**
     * @param list<string> $expectedOrigins
     * @param list<array{scheme: string, host: string, port: int, origin: string}> $expectedEntries
     */
    #[DataProvider('validFixtureCases')]
    public function testParseAcceptsAllValidFixtureExamples(
        string $input,
        ?string $appEnvName,
        string $expectedPrimaryOrigin,
        array $expectedOrigins,
        array $expectedEntries,
    ): void {
        $appEnv = $appEnvName === null ? null : AppEnv::fromString($appEnvName);
        $parsed = InstallationOrigins::parse($input, $appEnv);

        $this->assertSame($expectedPrimaryOrigin, $parsed->primaryOrigin());
        $this->assertSame($expectedPrimaryOrigin, $parsed->primary()->origin);
        $this->assertSame($expectedOrigins, $parsed->origins());
        $this->assertCount(count($expectedEntries), $parsed->entries());

        foreach ($expectedEntries as $index => $expected) {
            $entry = $parsed->entries()[$index];
            $this->assertSame($expected['scheme'], $entry->scheme);
            $this->assertSame($expected['host'], $entry->host);
            $this->assertSame($expected['port'], $entry->port);
            $this->assertSame($expected['origin'], $entry->origin);
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function invalidFixtureCases(): iterable
    {
        $fixture = self::loadFixture();
        foreach ($fixture['invalid'] as $case) {
            yield $case['name'] => [
                $case['input'],
                $case['appEnv'],
            ];
        }
    }

    #[DataProvider('invalidFixtureCases')]
    public function testParseRejectsAllInvalidFixtureExamples(string $input, ?string $appEnvName): void
    {
        $appEnv = $appEnvName === null ? null : AppEnv::fromString($appEnvName);

        try {
            InstallationOrigins::parse($input, $appEnv);
        } catch (EnvInvalidValueException $exception) {
            $this->assertStringContainsString(EnvConstants::HILOS_ORIGINS->name, $exception->getMessage());
            $this->assertStringContainsString("in '", $exception->getMessage());

            return;
        }

        $this->fail("Invalid HILOS_ORIGINS '{$input}' was not rejected");
    }

    public function testParseEnforcesHostLengthLabelLengthAndPortBoundaries(): void
    {
        $maxLabel = str_repeat('a', 63);
        $maxHost = str_repeat('a.', 125) . 'aaa';
        $this->assertSame(253, strlen($maxHost));

        $accepted = InstallationOrigins::parse(
            "https://{$maxLabel}.example.org:1,https://{$maxHost}:65535",
            AppEnv::PROD,
        );
        $this->assertSame(
            ["https://{$maxLabel}.example.org:1", "https://{$maxHost}:65535"],
            $accepted->origins(),
        );

        $tooLongHost = str_repeat('a.', 126) . 'aa';
        $this->assertSame(254, strlen($tooLongHost));

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage(EnvConstants::HILOS_ORIGINS->name);
        InstallationOrigins::parse("https://{$tooLongHost}", AppEnv::PROD);
    }

    public function testParsePreservesOrderCollapsesCanonicalDuplicatesAndSwapsPrimary(): void
    {
        $first = InstallationOrigins::parse(
            'https://app.example.org:443,https://de.example.org,https://app.example.org,https://ws.example.org:8443',
            AppEnv::PROD,
        );
        $this->assertSame('https://app.example.org', $first->primaryOrigin());
        $this->assertSame(
            ['https://app.example.org', 'https://de.example.org', 'https://ws.example.org:8443'],
            $first->origins(),
        );

        $swapped = InstallationOrigins::parse(
            'https://de.example.org,https://app.example.org:443,https://ws.example.org:8443',
            AppEnv::PROD,
        );
        $this->assertSame('https://de.example.org', $swapped->primaryOrigin());
        $this->assertSame(
            ['https://de.example.org', 'https://app.example.org', 'https://ws.example.org:8443'],
            $swapped->origins(),
        );
    }

    public function testFromEnvReadsFreshValuesWithoutCachingAndRejectsUninitializedAccessor(): void
    {
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://first.example.org,https://second.example.org:8443');
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::PROD->value);

        $first = InstallationOrigins::fromEnv();
        $this->assertSame('https://first.example.org', $first->primaryOrigin());
        InstallationOrigins::assertConfigured();

        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://second.example.org:8443,https://first.example.org');
        $second = InstallationOrigins::fromEnv();
        $this->assertSame('https://second.example.org:8443', $second->primaryOrigin());

        putenv(EnvConstants::HILOS_ORIGINS->name . '=http://localhost:5173');
        putenv(EnvConstants::APP_ENV->name . '=production');
        try {
            InstallationOrigins::assertConfigured();
            $this->fail('http origin under APP_ENV=production was not rejected');
        } catch (EnvInvalidValueException $exception) {
            $this->assertStringContainsString(EnvConstants::HILOS_ORIGINS->name, $exception->getMessage());
            $this->assertStringContainsString('http://localhost:5173', $exception->getMessage());
        }

        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::DEV->value);
        $devOrigins = InstallationOrigins::fromEnv();
        $this->assertSame('http://localhost:5173', $devOrigins->primaryOrigin());

        $explicitAccessor = new EnvAccessor(EnvCatalogStub::class);
        Hilos::$env = null;
        $this->assertSame('http://localhost:5173', InstallationOrigins::fromEnv($explicitAccessor)->primaryOrigin());

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage(EnvConstants::HILOS_ORIGINS->name);
        InstallationOrigins::fromEnv();
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function hostHeaderCases(): iterable
    {
        yield 'default https port omitted' => ['example.org', true];
        yield 'default https port explicit' => ['example.org:443', true];
        yield 'uppercase host with omitted default port' => ['EXAMPLE.ORG', true];
        yield 'uppercase host with explicit default port' => ['EXAMPLE.ORG:443', true];
        yield 'custom port matched explicitly' => ['app.example.org:8443', true];
        yield 'uppercase custom port matched' => ['APP.EXAMPLE.ORG:8443', true];
        yield 'default http port omitted' => ['local.test', true];
        yield 'default http port explicit' => ['local.test:80', true];
        yield 'ipv4 custom port' => ['127.0.0.1:5173', true];
        yield 'ipv6 default https port omitted' => ['[2001:db8::1]', true];
        yield 'ipv6 uppercase with explicit default port' => ['[2001:DB8::1]:443', true];
        yield 'ipv6 custom port' => ['[::1]:5173', true];
        yield 'cross-scheme http on 443 matched with explicit port' => ['cross-http.test:443', true];
        yield 'cross-scheme https on 80 matched with explicit port' => ['cross-https.test:80', true];
        yield 'bare host rejected for custom 8443 entry' => ['app.example.org', false];
        yield 'port 80 rejected for https default entry' => ['example.org:80', false];
        yield 'port 443 rejected for http default entry' => ['local.test:443', false];
        yield 'bare host rejected for cross-scheme http on 443' => ['cross-http.test', false];
        yield 'bare host rejected for cross-scheme https on 80' => ['cross-https.test', false];
        yield 'bare ipv6 rejected for custom port entry' => ['[::1]', false];
        yield 'foreign host' => ['other.example.org', false];
        yield 'absent host' => [null, false];
        yield 'empty host' => ['', false];
        yield 'host with leading space' => [' example.org', false];
        yield 'host with trailing space' => ['example.org ', false];
        yield 'host with scheme' => ['https://example.org', false];
        yield 'host with path' => ['example.org/status', false];
        yield 'host with empty port' => ['example.org:', false];
        yield 'host with leading zero port' => ['example.org:0443', false];
        yield 'host with port above 65535' => ['example.org:65536', false];
        yield 'unbracketed ipv6' => ['2001:db8::1', false];
        yield 'non-canonical ipv6' => ['[0:0:0:0:0:0:0:1]:5173', false];
    }

    #[DataProvider('hostHeaderCases')]
    public function testIsAllowedHostMatrix(?string $hostHeader, bool $expected): void
    {
        $origins = InstallationOrigins::parse(
            implode(',', [
                'https://example.org',
                'https://app.example.org:8443',
                'http://local.test',
                'http://127.0.0.1:5173',
                'http://[::1]:5173',
                'https://[2001:db8::1]',
                'http://cross-http.test:443',
                'https://cross-https.test:80',
            ]),
            AppEnv::DEV,
        );

        $this->assertSame($expected, $origins->isAllowedHost($hostHeader));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function originHeaderCases(): iterable
    {
        yield 'exact https default port' => ['https://example.org', true];
        yield 'explicit https default port 443' => ['https://example.org:443', true];
        yield 'uppercase scheme and host' => ['HTTPS://EXAMPLE.ORG', true];
        yield 'uppercase scheme host and explicit default port' => ['HTTPS://EXAMPLE.ORG:443', true];
        yield 'exact custom port' => ['https://app.example.org:8443', true];
        yield 'exact http default port' => ['http://local.test', true];
        yield 'explicit http default port 80' => ['http://local.test:80', true];
        yield 'uppercase ipv6 origin' => ['HTTPS://[2001:DB8::1]:443', true];
        yield 'ipv6 custom port origin' => ['http://[::1]:5173', true];
        yield 'cross-scheme http on 443' => ['http://cross-http.test:443', true];
        yield 'cross-scheme https on 80' => ['https://cross-https.test:80', true];
        yield 'empty origin' => ['', false];
        yield 'opaque null origin' => ['null', false];
        yield 'wrong scheme for https entry' => ['http://example.org', false];
        yield 'wrong scheme with port 443' => ['http://example.org:443', false];
        yield 'wrong scheme for http entry' => ['https://local.test', false];
        yield 'omitted port for custom 8443 entry' => ['https://app.example.org', false];
        yield 'wrong port for https entry' => ['https://example.org:8443', false];
        yield 'trailing slash' => ['https://example.org/', false];
        yield 'path suffix' => ['https://example.org/app', false];
        yield 'query suffix' => ['https://example.org?a=1', false];
        yield 'fragment suffix' => ['https://example.org#s', false];
        yield 'userinfo present' => ['https://user@example.org', false];
        yield 'leading whitespace' => [' https://example.org', false];
        yield 'leading zero port' => ['https://example.org:0443', false];
        yield 'foreign origin' => ['https://other.example.org', false];
    }

    #[DataProvider('originHeaderCases')]
    public function testIsAllowedOriginMatrix(string $originHeader, bool $expected): void
    {
        $origins = InstallationOrigins::parse(
            implode(',', [
                'https://example.org',
                'https://app.example.org:8443',
                'http://local.test',
                'http://[::1]:5173',
                'https://[2001:db8::1]',
                'http://cross-http.test:443',
                'https://cross-https.test:80',
            ]),
            AppEnv::DEV,
        );

        $this->assertSame($expected, $origins->isAllowedOrigin($originHeader));
    }

    /**
     * Checks that Host and Origin matching scans past an earlier same-host entry
     * and requires scheme, host, and port of Origin to match the same declared entry.
     */
    public function testMatchesLaterEntryWithSameHostAndRequiresSingleEntryOriginMatch(): void
    {
        $origins = InstallationOrigins::parse(
            'https://example.org,http://example.org:8080',
            AppEnv::DEV,
        );

        $this->assertTrue($origins->isAllowedHost('example.org:8080'));
        $this->assertTrue($origins->isAllowedOrigin('http://example.org:8080'));
        $this->assertFalse($origins->isAllowedOrigin('https://example.org:8080'));
    }

    /** @return iterable<string, array{?string, ?string, bool, ?int, ?int}> */
    public static function refusalStatusCases(): iterable
    {
        yield 'allowed host without origin on ordinary route' => [
            'example.org',
            null,
            false,
            null,
            null,
        ];
        yield 'allowed host without origin on mounted mcp route' => [
            'example.org',
            null,
            true,
            null,
            null,
        ];
        yield 'allowed host and same origin' => [
            'app.example.org:8443',
            'https://app.example.org:8443',
            false,
            null,
            null,
        ];
        yield 'different allowed entries for host and origin' => [
            'ws.example.org:8443',
            'https://de.example.org',
            true,
            null,
            null,
        ];
        yield 'allowed host and foreign origin on ordinary route returns 421' => [
            'example.org',
            'https://other.example.org',
            false,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
        ];
        yield 'allowed host and foreign origin on mounted mcp route returns 403' => [
            'example.org',
            'https://other.example.org',
            true,
            HttpConstants::HTTP_FORBIDDEN,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
        ];
        yield 'allowed host and opaque null origin on mounted mcp route returns 403' => [
            'example.org',
            'null',
            true,
            HttpConstants::HTTP_FORBIDDEN,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
        ];
        yield 'allowed host and empty origin on ordinary route returns 421' => [
            'example.org',
            '',
            false,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
        ];
        yield 'foreign host without origin returns 421 even on mounted mcp route' => [
            'other.example.org',
            null,
            true,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
        ];
        yield 'missing host with allowed origin returns 421' => [
            null,
            'https://example.org',
            true,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
        ];
        yield 'foreign host takes precedence over foreign origin on mounted mcp route' => [
            'other.example.org',
            'https://other.example.org',
            true,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
            HttpConstants::HTTP_MISDIRECTED_REQUEST,
        ];
    }

    #[DataProvider('refusalStatusCases')]
    public function testHttpAndWebSocketRefusalStatusMatrix(
        ?string $hostHeader,
        ?string $originHeader,
        bool $isMountedMcpRoute,
        ?int $expectedHttpStatus,
        ?int $expectedWebSocketStatus,
    ): void {
        $origins = InstallationOrigins::parse(
            'https://example.org,https://app.example.org:8443,https://de.example.org,https://ws.example.org:8443',
            AppEnv::PROD,
        );

        $this->assertSame(
            $expectedHttpStatus,
            $origins->httpRefusalStatus($hostHeader, $originHeader, $isMountedMcpRoute),
        );
        $this->assertSame(
            $expectedWebSocketStatus,
            $origins->webSocketRefusalStatus($hostHeader, $originHeader),
        );
    }

    /**
     * @return array{
     *     valid: list<array{
     *         name: string,
     *         appEnv: ?string,
     *         input: string,
     *         primaryOrigin: string,
     *         origins: list<string>,
     *         entries: list<array{scheme: string, host: string, port: int, origin: string}>
     *     }>,
     *     invalid: list<array{name: string, appEnv: ?string, input: string}>
     * } Decoded shared origin examples fixture
     */
    private static function loadFixture(): array
    {
        $raw = file_get_contents(self::FIXTURE_PATH);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
