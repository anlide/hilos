<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n;

use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\I18n\DTO\TabLanguageAddresses;
use Hilos\I18n\LanguageAddresses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The declaration of language addresses and of the main host as the daemon preflight and the handshake read them. */
final class LanguageAddressesTest extends TestCase
{
    private const string DECLARED = 'de=de.example.org,ru=ru.example.org';
    private const string MAIN_HOST = 'www.example.org';

    private ?EnvAccessor $previousEnv;
    private string|false $previousHosts;
    private string|false $previousMainHost;
    private string|false $previousOrigins;
    private string|false $previousAppEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousHosts = getenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name);
        $this->previousMainHost = getenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name);
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        $this->previousAppEnv = getenv(EnvConstants::APP_ENV->name);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name);
        putenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::TEST->value);
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
    }

    protected function tearDown(): void
    {
        if ($this->previousHosts === false) {
            putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name);
        } else {
            putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . $this->previousHosts);
        }
        if ($this->previousMainHost === false) {
            putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name);
        } else {
            putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=' . $this->previousMainHost);
        }
        if ($this->previousOrigins === false) {
            putenv(EnvConstants::HILOS_ORIGINS->name);
        } else {
            putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $this->previousOrigins);
        }
        if ($this->previousAppEnv === false) {
            putenv(EnvConstants::APP_ENV->name);
        } else {
            putenv(EnvConstants::APP_ENV->name . '=' . $this->previousAppEnv);
        }
        Hilos::$env = $this->previousEnv;
        parent::tearDown();
    }

    public function testUnsetAndEmptyDeclareNoAddresses(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name);
        $this->assertSame([], LanguageAddresses::hosts());

        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=');
        $this->assertSame([], LanguageAddresses::hosts());

        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=  ');
        $this->assertSame([], LanguageAddresses::hosts());
    }

    public function testPairsAreTrimmedAndATrailingSeparatorIsSkipped(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=de=de.example.org, ru = ru.example.org ,');

        $this->assertSame(['de' => 'de.example.org', 'ru' => 'ru.example.org'], LanguageAddresses::hosts());
    }

    public function testHostIsReadInLowerCase(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=de=DE.Example.org');

        $this->assertSame(['de' => 'de.example.org'], LanguageAddresses::hosts());
    }

    public function testDeclaredValueIsReadAnewOnEveryCall(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=de=de.example.org');
        $this->assertSame('de', LanguageAddresses::languageOfOrigin('https://de.example.org'));

        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=ru=de.example.org');
        $this->assertSame('ru', LanguageAddresses::languageOfOrigin('https://de.example.org'));
    }

    /** @return iterable<string, array{string, string}> Malformed declaration and the element its refusal names */
    public static function malformedDeclarations(): iterable
    {
        yield 'no separator' => ['de', 'de'];
        yield 'no host' => ['de=', 'de='];
        yield 'no code' => ['=de.example.org', '=de.example.org'];
        yield 'two separators' => ['de=a=b', 'de=a=b'];
        yield 'uppercase code' => ['DE=de.example.org', 'DE=de.example.org'];
        yield 'unknown code' => ['ez=ez.example.org', 'ez=ez.example.org'];
        yield 'scheme' => ['de=https://de.example.org', 'de=https://de.example.org'];
        yield 'port' => ['de=de.example.org:8080', 'de=de.example.org:8080'];
        yield 'path' => ['de=de.example.org/de', 'de=de.example.org/de'];
        yield 'too long' => ['de=' . str_repeat('a.', 126) . 'aa', 'de=' . str_repeat('a.', 126) . 'aa'];
        yield 'second host for one language' => ['de=a.example.org,de=b.example.org', 'de=b.example.org'];
        yield 'second language for one host' => ['de=x.example.org,ru=X.example.org', 'ru=X.example.org'];
    }

    #[DataProvider('malformedDeclarations')]
    public function testMalformedDeclarationNamesTheVariableAndTheElement(string $declaration, string $element): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . $declaration);

        $this->assertRefused(static fn (): array => LanguageAddresses::hosts(), $element);
    }

    public function testLongestHostIsAccepted(): void
    {
        $host = str_repeat('a.', 125) . 'aaa';
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=de=' . $host);

        $this->assertSame(['de' => $host], LanguageAddresses::hosts());
    }

    /** @return iterable<string, array{?string, ?string}> Origin header and the language of its address */
    public static function origins(): iterable
    {
        yield 'declared host' => ['https://de.example.org', 'de'];
        yield 'case and port' => ['http://DE.Example.org:5173', 'de'];
        yield 'final dot' => ['https://de.example.org.', 'de'];
        yield 'another declared host' => ['https://ru.example.org', 'ru'];
        yield 'main address' => ['https://example.org', null];
        yield 'no header' => [null, null];
        yield 'empty header' => ['', null];
        yield 'opaque origin' => ['null', null];
        yield 'not a url' => ['not a url', null];
    }

    #[DataProvider('origins')]
    public function testOriginNamesTheLanguageOfItsHost(?string $origin, ?string $expected): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::DECLARED);

        $this->assertSame($expected, LanguageAddresses::languageOfOrigin($origin));
    }

    public function testWithoutDeclarationNoOriginNamesALanguage(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=');

        $this->assertNull(LanguageAddresses::languageOfOrigin('https://de.example.org'));
    }

    public function testAFacadeWithI18nIsRefusedAMalformedDeclaration(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=de=de.example.org,ez=ez.example.org');

        $this->assertRefused(static function (): void {
            LanguageAddresses::assertConfiguredFor(LanguageAddressesI18nHilos::class);
        }, 'ez=ez.example.org');
    }

    public function testAFacadeWithI18nAcceptsAWellFormedDeclaration(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::DECLARED);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=example.org');

        $this->expectNotToPerformAssertions();
        LanguageAddresses::assertConfiguredFor(LanguageAddressesI18nHilos::class);
    }

    public function testAFacadeWithI18nIsRefusedDeclaredAddressesWithoutAMainHost(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::DECLARED);

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage("'HILOS_LANGUAGE_MAIN_HOST' must name the main host");
        LanguageAddresses::assertConfiguredFor(LanguageAddressesI18nHilos::class);
    }

    public function testAFacadeWithoutI18nIsNotAskedForEitherVariable(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=de');
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=https://example.org');

        $this->expectNotToPerformAssertions();
        LanguageAddresses::assertConfiguredFor(LanguageAddressesWithoutI18nHilos::class);
    }

    public function testNoMainHostIsDeclaredWhileNoAddressIs(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=');
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=  ');

        $this->assertNull(LanguageAddresses::mainHost());
    }

    public function testMalformedMainHostIsRefusedWhileNoAddressIsDeclared(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=');
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=https://example.org');

        $this->assertRefused(
            static fn (): ?string => LanguageAddresses::mainHost(),
            'https://example.org',
            "'HILOS_LANGUAGE_MAIN_HOST' has a host that is not a bare host name",
        );
    }

    public function testMainHostIsReadInLowerCase(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::DECLARED);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=Example.org');

        $this->assertSame('example.org', LanguageAddresses::mainHost());
    }

    public function testDeclaredAddressesRequireAMainHost(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::DECLARED);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=');

        $this->expectException(EnvInvalidValueException::class);
        $this->expectExceptionMessage(
            "Environment variable 'HILOS_LANGUAGE_MAIN_HOST' must name the main host when HILOS_LANGUAGE_HOSTS declares language addresses",
        );
        LanguageAddresses::mainHost();
    }

    public function testMainHostThatIsTheHostOfALanguageIsRefused(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::DECLARED);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=RU.example.org');

        $this->assertRefused(
            static fn (): ?string => LanguageAddresses::mainHost(),
            'RU.example.org',
            "'HILOS_LANGUAGE_MAIN_HOST' has the host of language 'ru'",
        );
    }

    /** @return iterable<string, array{string}> Main host that is not a bare host name */
    public static function malformedMainHosts(): iterable
    {
        yield 'scheme' => ['https://example.org'];
        yield 'port' => ['example.org:8080'];
        yield 'path' => ['example.org/x'];
        yield 'space' => ['exa mple.org'];
    }

    #[DataProvider('malformedMainHosts')]
    public function testMalformedMainHostNamesTheVariableAndTheValue(string $mainHost): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::DECLARED);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=' . $mainHost);

        $this->assertRefused(
            static fn (): ?string => LanguageAddresses::mainHost(),
            $mainHost,
            "'HILOS_LANGUAGE_MAIN_HOST' has a host that is not a bare host name",
        );
    }

    public function testATabWhoseLanguageIsSetByItsAddressIsHandedEveryHostAndTheMainHost(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::DECLARED);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=example.org');

        $addresses = LanguageAddresses::forTab(true);

        $this->assertInstanceOf(TabLanguageAddresses::class, $addresses);
        $this->assertSame(
            ['hosts' => ['de' => 'de.example.org', 'ru' => 'ru.example.org'], 'mainHost' => 'example.org'],
            $addresses->toArray(),
        );
    }

    public function testATabWhoseLanguageIsNotSetByItsAddressIsHandedNothing(): void
    {
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . self::DECLARED);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=example.org');

        $this->assertNull(LanguageAddresses::forTab(false));
    }

    /** @return iterable<string, array{string, string}> HILOS_ORIGINS that lists the main host and every declared language host */
    public static function listedAddresses(): iterable
    {
        yield 'the primary origin is not the main host' => [
            'https://app.example.org,https://www.example.org,https://de.example.org,https://ru.example.org',
            self::DECLARED,
        ];
        yield 'a main host without language hosts' => ['https://app.example.org,https://www.example.org', ''];
        yield 'every address on a port of its own' => [
            'https://www.example.org:8443,https://de.example.org:8443,https://ru.example.org:8443',
            self::DECLARED,
        ];
        yield 'the main host on one more port, without language hosts there' => [
            'https://www.example.org,https://de.example.org,https://ru.example.org,https://www.example.org:8443',
            self::DECLARED,
        ];
        yield 'the whole set on two ports, entries interleaved' => [
            'https://de.example.org:8443,https://www.example.org,https://ru.example.org,'
            . 'https://www.example.org:8443,https://de.example.org,https://ru.example.org:8443',
            self::DECLARED,
        ];
    }

    #[DataProvider('listedAddresses')]
    public function testAFacadeWithI18nAcceptsAddressesTheOriginsList(string $origins, string $hosts): void
    {
        $this->declareAddresses($origins, $hosts, self::MAIN_HOST);

        $this->expectNotToPerformAssertions();
        LanguageAddresses::assertListedFor(LanguageAddressesI18nHilos::class);
    }

    /**
     * @return iterable<string, array{string, string, string, string}> HILOS_ORIGINS, language hosts, the variable with
     *     the problem and the element the refusal names
     */
    public static function unlistedAddresses(): iterable
    {
        yield 'a language host' => [
            'https://www.example.org,https://de.example.org',
            self::DECLARED,
            "'HILOS_LANGUAGE_HOSTS' has a host that HILOS_ORIGINS does not list",
            'ru=ru.example.org',
        ];
        yield 'the first of two language hosts' => [
            'https://www.example.org',
            self::DECLARED,
            "'HILOS_LANGUAGE_HOSTS' has a host that HILOS_ORIGINS does not list",
            'de=de.example.org',
        ];
        yield 'the main host ahead of the language hosts' => [
            'https://app.example.org',
            self::DECLARED,
            "'HILOS_LANGUAGE_MAIN_HOST' has a host that HILOS_ORIGINS does not list",
            'www.example.org',
        ];
        yield 'a main host without language hosts' => [
            'https://app.example.org',
            '',
            "'HILOS_LANGUAGE_MAIN_HOST' has a host that HILOS_ORIGINS does not list",
            'www.example.org',
        ];
        yield 'a language host listed on another port' => [
            'https://www.example.org:8443,https://de.example.org:8443,https://ru.example.org',
            self::DECLARED,
            "'HILOS_ORIGINS' has a language address whose language choice leads to unlisted 'https://ru.example.org:8443'",
            'https://de.example.org:8443',
        ];
        yield 'the main host listed under another scheme' => [
            'https://www.example.org,https://de.example.org,https://ru.example.org,http://de.example.org',
            self::DECLARED,
            "'HILOS_ORIGINS' has a language address whose language choice leads to unlisted 'http://www.example.org'",
            'http://de.example.org',
        ];
    }

    #[DataProvider('unlistedAddresses')]
    public function testAFacadeWithI18nIsRefusedAddressesTheOriginsDoNotList(
        string $origins,
        string $hosts,
        string $variableAndProblem,
        string $element,
    ): void {
        $this->declareAddresses($origins, $hosts, self::MAIN_HOST);

        $this->assertRefused(static function (): void {
            LanguageAddresses::assertListedFor(LanguageAddressesI18nHilos::class);
        }, $element, $variableAndProblem);
    }

    public function testAFacadeWithI18nThatDeclaresNoAddressesIsNotComparedWithTheOrigins(): void
    {
        $this->declareAddresses('https://app.example.org', '', '');

        $this->expectNotToPerformAssertions();
        LanguageAddresses::assertListedFor(LanguageAddressesI18nHilos::class);
    }

    public function testAFacadeWithoutI18nIsNotComparedWithTheOrigins(): void
    {
        $this->declareAddresses('https://app.example.org', self::DECLARED, self::MAIN_HOST);

        $this->expectNotToPerformAssertions();
        LanguageAddresses::assertListedFor(LanguageAddressesWithoutI18nHilos::class);
    }

    /**
     * @param string $origins Value of HILOS_ORIGINS
     * @param string $hosts Value of HILOS_LANGUAGE_HOSTS
     * @param string $mainHost Value of HILOS_LANGUAGE_MAIN_HOST
     */
    private function declareAddresses(string $origins, string $hosts, string $mainHost): void
    {
        putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $origins);
        putenv(EnvConstants::HILOS_LANGUAGE_HOSTS->name . '=' . $hosts);
        putenv(EnvConstants::HILOS_LANGUAGE_MAIN_HOST->name . '=' . $mainHost);
    }

    /**
     * @param callable(): mixed $read Read that must refuse the declaration
     * @param string $element Element the refusal must name
     * @param string $variableAndProblem The variable and the problem the refusal must name
     */
    private function assertRefused(
        callable $read,
        string $element,
        string $variableAndProblem = "'HILOS_LANGUAGE_HOSTS'",
    ): void {
        try {
            $read();
        } catch (EnvInvalidValueException $exception) {
            $this->assertStringContainsString($variableAndProblem, $exception->getMessage());
            $this->assertStringContainsString("in '{$element}'", $exception->getMessage());

            return;
        }
        $this->fail("The declaration was not refused at '{$element}'");
    }
}

/**
 * Facade standing in for a project that switches i18n on.
 *
 * Abstract because it carries a declaration and nothing else: the preflight reads the feature list
 * off the class and builds no layer from it.
 */
abstract class LanguageAddressesI18nHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::I18N];
}

/**
 * Facade standing in for a project without i18n; abstract for the same reason.
 */
abstract class LanguageAddressesWithoutI18nHilos extends Hilos
{
}
