<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\WebAuthn;

use Hilos\Auth\WebAuthn\WebAuthnRpIdResolver;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Database\Actions\Collection\WebauthnRpsActions;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Object\Item\WebauthnRp as ObjectWebauthnRp;
use Hilos\Database\Object\Objects;
use Hilos\Database\View\Collection\PasskeyCredentials;
use Hilos\Database\View\Collection\WebauthnRps;
use Hilos\Database\View\Item\WebauthnRp;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which domain the installation registers passkeys under, and when it is recorded (HIL-2819).
 *
 * The recorded row and the presence of keys are doubles here; the table itself, a moved address and
 * a restored copy are integration cases.
 */
final class WebAuthnRpIdResolverTest extends TestCase
{
    private const string RETIRED_KEY = 'HILOS_WEBAUTHN_RP_ID';

    private const string PRIMARY_HOST = 'app.example.com';

    private ?EnvAccessor $previousEnv = null;

    private ?HilosDbContext $previousDb = null;

    private ?string $envFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousDb = Hilos::$db;
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
        Hilos::$db = null;
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::PROD->value);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://' . self::PRIMARY_HOST . ',https://old.example.org');
        putenv(self::RETIRED_KEY);
    }

    protected function tearDown(): void
    {
        Hilos::$env = $this->previousEnv;
        Hilos::$db = $this->previousDb;
        if ($this->envFile !== null) {
            unlink($this->envFile);
        }
        parent::tearDown();
    }

    public function testRetiredVariableIsGoneFromTheEnvironmentCatalog(): void
    {
        self::assertNotContains('HILOS_WEBAUTHN_RP_ID', array_column(EnvConstants::cases(), 'name'));
        self::assertArrayNotHasKey('HILOS_WEBAUTHN_RP_ID', EnvCatalogStub::getCatalog());
    }

    public function testRecordOfThisEnvironmentOutlivesAChangedAddress(): void
    {
        putenv(self::RETIRED_KEY . '=retired.example.net');
        $this->database($this->record('first.example.com', AppEnv::PROD), hasKeys: true);

        self::assertSame('first.example.com', WebAuthnRpIdResolver::resolveFromEnv());
    }

    public function testRecordOfAnotherEnvironmentGivesWayToThisAddressAndNotToTheRetiredVariable(): void
    {
        putenv(self::RETIRED_KEY . '=retired.example.net');
        $this->database($this->record('first.example.com', AppEnv::STAGING), hasKeys: true);

        self::assertSame(self::PRIMARY_HOST, WebAuthnRpIdResolver::resolveFromEnv());
    }

    public function testInstallationWithKeysAndNoRecordKeepsTheDomainItWasConfiguredBy(): void
    {
        putenv(self::RETIRED_KEY . '=retired.example.net');
        $this->database(null, hasKeys: true);

        self::assertSame('retired.example.net', WebAuthnRpIdResolver::resolveFromEnv());
    }

    public function testInstallationWithKeysNoRecordAndNoRetiredVariableTakesItsAddress(): void
    {
        $this->database(null, hasKeys: true);

        self::assertSame(self::PRIMARY_HOST, WebAuthnRpIdResolver::resolveFromEnv());
    }

    public function testInstallationWithoutKeysIgnoresTheRetiredVariable(): void
    {
        putenv(self::RETIRED_KEY . '=retired.example.net');
        $this->database(null, hasKeys: false);

        self::assertSame(self::PRIMARY_HOST, WebAuthnRpIdResolver::resolveFromEnv());
    }

    public function testUnrecognizedEnvironmentNameCountsAsProduction(): void
    {
        putenv(EnvConstants::APP_ENV->name . '=qa');

        self::assertSame('prod', WebAuthnRpIdResolver::currentEnvironment());
    }

    /**
     * @param ?AppEnv $recordedIn Environment of the stored record, or null when there is none
     * @param string $expected Domain the owner records and answers with
     */
    #[DataProvider('recordedDomains')]
    public function testOwnerRecordsTheDomainEveryReaderResolves(?AppEnv $recordedIn, string $expected): void
    {
        putenv(self::RETIRED_KEY . '=retired.example.net');
        $actions = $this->createMock(WebauthnRpsActions::class);
        $actions->expects(self::once())->method('record')->with($expected, 'prod');
        $this->database(
            $recordedIn === null ? null : $this->record('first.example.com', $recordedIn),
            hasKeys: true,
            actions: $actions,
        );

        self::assertSame($expected, WebAuthnRpIdResolver::ensureStored());
        self::assertSame($expected, WebAuthnRpIdResolver::resolveFromEnv());
    }

    /** @return iterable<string, array{?AppEnv, string}> Record's environment and the domain that follows from it */
    public static function recordedDomains(): iterable
    {
        yield 'no record' => [null, 'retired.example.net'];
        yield 'recorded here' => [AppEnv::PROD, 'first.example.com'];
        yield 'recorded elsewhere' => [AppEnv::STAGING, self::PRIMARY_HOST];
    }

    /**
     * @param string $configured Value the installation carried in the variable
     * @param ?string $expected Domain read from it, or null when the value is not one
     */
    #[DataProvider('retiredValues')]
    public function testRetiredVariableIsReadAsABareDomainOnly(string $configured, ?string $expected): void
    {
        putenv(self::RETIRED_KEY . '=' . $configured);
        $this->database(null, hasKeys: true);

        self::assertSame($expected, WebAuthnRpIdResolver::retiredEnvRpId());
        self::assertSame($expected ?? self::PRIMARY_HOST, WebAuthnRpIdResolver::resolveFromEnv());
    }

    /** @return iterable<string, array{string, ?string}> Configured value and the domain read from it */
    public static function retiredValues(): iterable
    {
        yield 'parent domain' => ['example.com', 'example.com'];
        yield 'single label' => ['localhost', 'localhost'];
        yield 'capitals and spaces around' => ['  Example.COM ', 'example.com'];
        yield 'longest label' => [str_repeat('a', 63) . '.com', str_repeat('a', 63) . '.com'];
        yield 'empty' => ['', null];
        yield 'with a scheme' => ['https://example.com', null];
        yield 'with a port' => ['example.com:8443', null];
        yield 'with a path' => ['example.com/login', null];
        yield 'two words' => ['example com', null];
        yield 'empty label' => ['example..com', null];
        yield 'label ending in a hyphen' => ['example-.com', null];
        yield 'label over 63 characters' => [str_repeat('a', 64) . '.com', null];
        yield 'name over 253 characters' => [str_repeat('a.', 126) . 'com', null];
    }

    public function testRetiredVariableIsReadFromTheEnvFileWhenTheProcessDoesNotCarryIt(): void
    {
        $this->envFile = (string)tempnam(sys_get_temp_dir(), 'hilos-webauthn-rp-');
        file_put_contents($this->envFile, self::RETIRED_KEY . "=file.example.net\n");
        Hilos::$env->load($this->envFile);

        self::assertSame('file.example.net', WebAuthnRpIdResolver::retiredEnvRpId());

        putenv(self::RETIRED_KEY . '=process.example.net');

        self::assertSame('process.example.net', WebAuthnRpIdResolver::retiredEnvRpId());
    }

    /**
     * @param string $rpId Recorded domain
     * @param AppEnv $environment Environment it was recorded in
     * @return WebauthnRp Double of the one stored row
     */
    private function record(string $rpId, AppEnv $environment): WebauthnRp
    {
        $record = $this->createStub(WebauthnRp::class);
        $record->method('__get')->willReturnMap([
            [ObjectWebauthnRp::rpId, $rpId],
            [ObjectWebauthnRp::environment, $environment->value],
        ]);

        return $record;
    }

    /**
     * Puts a database double in place that carries the record and says whether keys are registered.
     *
     * @param ?WebauthnRp $record Stored row, or null for an empty table
     * @param bool $hasKeys Whether the credential table holds a key
     * @param ?WebauthnRpsActions $actions Write actions of the record, when the case writes
     */
    private function database(?WebauthnRp $record, bool $hasKeys, ?WebauthnRpsActions $actions = null): void
    {
        $records = $this->createStub(WebauthnRps::class);
        $records->method('record')->willReturn($record);
        $records->method('__get')->willReturn($actions);
        $credentials = $this->createStub(PasskeyCredentials::class);
        $credentials->method('hasAny')->willReturn($hasKeys);
        $db = $this->createStub(HilosDbContext::class);
        $db->method('mountedObjectCollection')->willReturn($this->createStub(Objects::class));
        $db->method('__get')->willReturnMap([
            [HilosDbContext::webauthnRps, $records],
            [HilosDbContext::passkeyCredentials, $credentials],
        ]);
        Hilos::$db = $db;
    }
}
