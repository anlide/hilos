<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Session;

use Hilos\Auth\Session\SessionCookieDomain;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for session cookie Domain resolution and startup validation (HIL-2559).
 */
final class SessionCookieDomainTest extends TestCase
{
    private ?EnvAccessor $previousEnv = null;
    private string|false $previousDomain = false;
    private string|false $previousCookieName = false;
    private string|false $previousDbDatabase = false;
    private string|false $previousDbName = false;
    private string|false $previousOrigins = false;
    private string|false $previousAppEnv = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousDomain = getenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name);
        $this->previousCookieName = getenv(EnvConstants::HILOS_SESSION_COOKIE_NAME->name);
        $this->previousDbDatabase = getenv(EnvConstants::DB_DATABASE->name);
        $this->previousDbName = getenv(EnvConstants::DB_NAME->name);
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        $this->previousAppEnv = getenv(EnvConstants::APP_ENV->name);

        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name);
        putenv(EnvConstants::HILOS_SESSION_COOKIE_NAME->name);
        putenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::TEST->value);
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
    }

    protected function tearDown(): void
    {
        $this->restoreEnv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN, $this->previousDomain);
        $this->restoreEnv(EnvConstants::HILOS_SESSION_COOKIE_NAME, $this->previousCookieName);
        $this->restoreEnv(EnvConstants::DB_DATABASE, $this->previousDbDatabase);
        $this->restoreEnv(EnvConstants::DB_NAME, $this->previousDbName);
        $this->restoreEnv(EnvConstants::HILOS_ORIGINS, $this->previousOrigins);
        $this->restoreEnv(EnvConstants::APP_ENV, $this->previousAppEnv);
        Hilos::$env = $this->previousEnv;
        parent::tearDown();
    }

    public function testForHostReturnsNullWhenDomainIsNotDeclared(): void
    {
        $this->assertNull(SessionCookieDomain::forHost('example.org'));
        $this->assertNull(SessionCookieDomain::forHost('ws.example.org'));

        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=');
        $this->assertNull(SessionCookieDomain::forHost('example.org'));

        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=   ');
        $this->assertNull(SessionCookieDomain::forHost('example.org'));
    }

    /** @return iterable<string, array{string, string}> Matching Host header and expected lowercase domain */
    public static function matchingHosts(): iterable
    {
        yield 'exact domain' => ['example.org', 'example.org'];
        yield 'direct subdomain' => ['ws.example.org', 'example.org'];
        yield 'nested subdomain' => ['a.b.example.org', 'example.org'];
        yield 'exact domain with port' => ['example.org:8080', 'example.org'];
        yield 'subdomain with port' => ['ws.example.org:443', 'example.org'];
        yield 'uppercase exact domain' => ['EXAMPLE.ORG', 'example.org'];
        yield 'uppercase subdomain with port' => ['WS.EXAMPLE.ORG:8443', 'example.org'];
    }

    #[DataProvider('matchingHosts')]
    public function testForHostReturnsDeclaredDomainForMatchingHosts(string $hostHeader, string $expected): void
    {
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=example.org');

        $this->assertSame($expected, SessionCookieDomain::forHost($hostHeader));
    }

    public function testForHostNormalizesUppercaseDeclaredDomain(): void
    {
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=Example.ORG');

        $this->assertSame('example.org', SessionCookieDomain::forHost('ws.example.org:8080'));
    }

    /** @return iterable<string, array{?string}> Non-matching or malformed Host headers */
    public static function nonMatchingHosts(): iterable
    {
        yield 'absent header' => [null];
        yield 'empty header' => [''];
        yield 'whitespace header' => ['   '];
        yield 'foreign domain' => ['other.org'];
        yield 'foreign domain with port' => ['other.org:8080'];
        yield 'suffix without dot boundary' => ['evilexample.org'];
        yield 'suffix without dot boundary with port' => ['evilexample.org:443'];
        yield 'localhost' => ['localhost:8080'];
        yield 'ipv4 literal' => ['127.0.0.1:8080'];
        yield 'ipv6 literal with port' => ['[::1]:8080'];
        yield 'ipv6 literal without port' => ['[::1]'];
        yield 'bare ipv6' => ['::1'];
        yield 'leading dot host' => ['.example.org'];
        yield 'trailing dot host' => ['ws.example.org.'];
        yield 'non-numeric port' => ['ws.example.org:abc'];
        yield 'empty port' => ['ws.example.org:'];
    }

    #[DataProvider('nonMatchingHosts')]
    public function testForHostReturnsNullForForeignOrMalformedHosts(?string $hostHeader): void
    {
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=example.org');

        $this->assertNull(SessionCookieDomain::forHost($hostHeader));
    }

    public function testAssertConfiguredAllowsUnsetEmptyAndWhitespaceEvenWithHostCookiePrefix(): void
    {
        putenv(EnvConstants::HILOS_SESSION_COOKIE_NAME->name . '=__Host-session');

        $this->expectNotToPerformAssertions();
        SessionCookieDomain::assertConfigured();

        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=');
        SessionCookieDomain::assertConfigured();

        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=  ');
        SessionCookieDomain::assertConfigured();
    }

    /** @return iterable<string, array{string}> Valid session cookie domains */
    public static function validDomains(): iterable
    {
        yield 'two-label domain' => ['example.org'];
        yield 'test tld' => ['chat.test'];
        yield 'subdomain parent' => ['app.example.org'];
        yield 'uppercase domain' => ['Example.ORG'];
        yield 'longest valid host' => [str_repeat('a.', 125) . 'aaa'];
    }

    #[DataProvider('validDomains')]
    public function testAssertConfiguredAcceptsValidDomains(string $domain): void
    {
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=' . $domain);

        $this->expectNotToPerformAssertions();
        SessionCookieDomain::assertConfigured();

        putenv(EnvConstants::HILOS_SESSION_COOKIE_NAME->name . '=__Secure-session');
        SessionCookieDomain::assertConfigured();
    }

    /** @return iterable<string, array{string, string}> Invalid domain and expected reason fragment */
    public static function invalidDomains(): iterable
    {
        yield 'single label without dot' => ['localhost', 'without a dot'];
        yield 'ipv4 address' => ['127.0.0.1', 'an IP address'];
        yield 'ipv6 address' => ['::1', 'an IP address'];
        yield 'with scheme' => ['https://example.org', 'not a bare host name'];
        yield 'with port' => ['example.org:8080', 'not a bare host name'];
        yield 'with path' => ['example.org/chat', 'not a bare host name'];
        yield 'leading dot' => ['.example.org', 'not a bare host name'];
        yield 'trailing dot' => ['example.org.', 'not a bare host name'];
        yield 'inner space' => ['exa mple.org', 'not a bare host name'];
        yield 'too long' => [str_repeat('a.', 126) . 'aa', 'not a bare host name'];
    }

    #[DataProvider('invalidDomains')]
    public function testAssertConfiguredRejectsInvalidDomains(string $domain, string $reasonFragment): void
    {
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=' . $domain);

        try {
            SessionCookieDomain::assertConfigured();
        } catch (EnvInvalidValueException $exception) {
            $this->assertStringContainsString(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name, $exception->getMessage());
            $this->assertStringContainsString($reasonFragment, $exception->getMessage());
            $this->assertStringContainsString("in '{$domain}'", $exception->getMessage());

            return;
        }

        $this->fail("Domain '{$domain}' was not rejected");
    }

    public function testAssertConfiguredRejectsHostPrefixCookieNameWhenDomainIsDeclared(): void
    {
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=example.org');
        putenv(EnvConstants::HILOS_SESSION_COOKIE_NAME->name . '=__Host-session');

        try {
            SessionCookieDomain::assertConfigured();
        } catch (EnvInvalidValueException $exception) {
            $this->assertStringContainsString(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name, $exception->getMessage());
            $this->assertStringContainsString('__Host-', $exception->getMessage());
            $this->assertStringContainsString('__Host-session', $exception->getMessage());

            return;
        }

        $this->fail('Declared domain with __Host- session cookie name was not rejected');
    }

    /** @return iterable<string, array{string, string, string}> Declared domain, HILOS_ORIGINS and the startup line */
    public static function coverageLines(): iterable
    {
        yield 'no domain, several hosts' => [
            '',
            'https://app.example.org,https://www.example.org,https://de.example.org',
            'Session cookie domain is not set (HILOS_SESSION_COOKIE_DOMAIN): each installation host keeps its own session cookie: '
            . 'app.example.org (primary), www.example.org, de.example.org',
        ];
        yield 'no domain, one host' => [
            '',
            'https://app.example.org',
            'Session cookie domain is not set (HILOS_SESSION_COOKIE_DOMAIN): each installation host keeps its own session cookie: '
            . 'app.example.org (primary)',
        ];
        yield 'every host under the domain' => [
            'example.org',
            'https://app.example.org,https://www.example.org,https://de.example.org,https://ws.example.org',
            "Session cookie domain 'example.org' covers installation hosts: "
            . 'app.example.org (primary), www.example.org, de.example.org, ws.example.org',
        ];
        yield 'some hosts under the domain, the primary outside' => [
            'chat.test',
            'https://chat-nginx-test,https://chat.test,https://ws.chat.test',
            "Session cookie domain 'chat.test' covers installation hosts: chat.test, ws.chat.test; "
            . 'outside it: chat-nginx-test (primary)',
        ];
        yield 'no host under the domain' => [
            'example.org',
            'https://app.example.net,https://www.example.net',
            "Session cookie domain 'example.org' covers no installation host; "
            . 'outside it: app.example.net (primary), www.example.net',
        ];
        yield 'one host on two ports' => [
            'example.org',
            'https://app.example.org,https://ws.example.org,https://app.example.org:8443',
            "Session cookie domain 'example.org' covers installation hosts: app.example.org (primary), ws.example.org",
        ];
        yield 'IP addresses' => [
            'example.org',
            'https://app.example.org,http://127.0.0.1:8080,http://[::1]:8080',
            "Session cookie domain 'example.org' covers installation hosts: app.example.org (primary); outside it: 127.0.0.1, [::1]",
        ];
        yield 'domain in upper case' => [
            'Example.ORG',
            'https://app.example.org',
            "Session cookie domain 'example.org' covers installation hosts: app.example.org (primary)",
        ];
    }

    #[DataProvider('coverageLines')]
    public function testCoverageNamesTheHostsUnderTheDomainAndOutsideIt(string $domain, string $origins, string $expected): void
    {
        putenv(EnvConstants::HILOS_SESSION_COOKIE_DOMAIN->name . '=' . $domain);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $origins);

        $this->assertSame($expected, SessionCookieDomain::coverage());
    }

    private function restoreEnv(EnvConstants $key, string|false $value): void
    {
        if ($value === false) {
            putenv($key->name);
        } else {
            putenv($key->name . '=' . $value);
        }
    }
}
