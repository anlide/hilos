<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\WebAuthn;

use Hilos\Auth\WebAuthn\ClientData;
use Hilos\Auth\WebAuthn\Exception\WebAuthnVerificationException;
use Hilos\Auth\WebAuthn\WebAuthnConfig;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the resolved WebAuthn configuration value object (HIL-284).
 *
 * The config gates ceremony origins, derives the RP-id hash the verifiers compare
 * against, and reports whether policy demands user verification.
 */
final class WebAuthnConfigTest extends TestCase
{
    /**
     * Only an exactly-listed origin is allowed.
     */
    public function testAllowsOnlyConfiguredOrigins(): void
    {
        $config = $this->config(origins: ['https://example.com', 'https://www.example.com']);

        self::assertTrue($config->isAllowedOrigin('https://example.com'));
        self::assertTrue($config->isAllowedOrigin('https://www.example.com'));
        self::assertFalse($config->isAllowedOrigin('https://evil.example.com'));
        self::assertFalse($config->isAllowedOrigin('http://example.com'));
    }

    /**
     * The RP-id hash is the raw SHA-256 of the RP id.
     */
    public function testRpIdHashIsSha256OfRpId(): void
    {
        $config = $this->config(rpId: 'example.com');

        self::assertSame(hash('sha256', 'example.com', true), $config->rpIdHash());
    }

    /**
     * With nothing on record the RP id is the bare host of the first public address.
     *
     * @param string $origins Value of HILOS_ORIGINS
     * @param string $rpId RP id the configuration carries
     */
    #[DataProvider('firstAddresses')]
    public function testFromEnvTakesTheRpIdFromTheFirstAddress(string $origins, string $rpId): void
    {
        $config = $this->configFromEnv($origins);

        self::assertSame($rpId, $config->rpId);
        self::assertSame(hash('sha256', $rpId, true), $config->rpIdHash());
    }

    /** @return iterable<string, array{string, string}> Declared addresses and the RP id of the first one */
    public static function firstAddresses(): iterable
    {
        yield 'DNS name before a second address' => ['https://app.example.com,https://old.example.org', 'app.example.com'];
        yield 'localhost on a port of its own' => ['http://localhost:8206', 'localhost'];
        yield 'IPv6 literal' => ['http://[::1]:8206', '::1'];
    }

    /** Only the installation list is canonicalized. The browser's origin must already match it exactly. */
    public function testFromEnvUsesAllCanonicalInstallationOriginsAndIgnoresTheRetiredList(): void
    {
        putenv('HILOS_WEBAUTHN_ORIGIN=https://other.example.net');
        $config = $this->configFromEnv(
            'https://app.example.org:443,https://app.example.org,https://pl.example.org:8443,https://app.example.org:8443',
        );

        self::assertSame(['https://app.example.org', 'https://pl.example.org:8443', 'https://app.example.org:8443'], $config->origins);
        self::assertFalse($config->isAllowedOrigin('https://other.example.net'));
        $vectors = new WebAuthnTestVectors($config->rpId);
        $clientData = ClientData::parse($vectors->clientDataJson('challenge', 'https://app.example.org:443'));
        $this->expectException(WebAuthnVerificationException::class);
        $this->expectExceptionMessage('clientDataJSON origin is not allowed');
        $clientData->assertValid($config, ClientData::TYPE_CREATE, 'challenge');
    }

    /**
     * @param string $type Ceremony requested by the server
     * @param string $origin Origin reported by the browser
     * @param ?string $expectedError Exact refusal or null for an accepted origin
     */
    #[DataProvider('ceremonyOrigins')]
    public function testClientDataChecksTheInstallationOriginForBothCeremonies(string $type, string $origin, ?string $expectedError): void
    {
        $config = $this->configFromEnv('https://app.example.org,https://pl.example.org:8443,https://app.example.org:8443');
        $vectors = new WebAuthnTestVectors($config->rpId);
        $clientData = ClientData::parse($vectors->clientDataJson('challenge', $origin, $type));

        $error = null;
        try {
            $clientData->assertValid($config, $type, 'challenge');
        } catch (WebAuthnVerificationException $failure) {
            $error = $failure->getMessage();
        }

        self::assertSame($expectedError, $error);
    }

    /** @return iterable<string, array{string, string, ?string}> Ceremony type, browser origin and expected refusal */
    public static function ceremonyOrigins(): iterable
    {
        foreach ([ClientData::TYPE_CREATE, ClientData::TYPE_GET] as $type) {
            yield "$type on the primary address" => [$type, 'https://app.example.org', null];
            yield "$type on the language address" => [$type, 'https://pl.example.org:8443', null];
            yield "$type on another port" => [$type, 'https://pl.example.org:8444', 'clientDataJSON origin is not allowed'];
        }
    }

    /** The installation list is the sole environment setting for ceremony origins. */
    public function testRetiredOriginVariableIsGoneFromTheEnvironmentCatalog(): void
    {
        self::assertNotContains('HILOS_WEBAUTHN_ORIGIN', array_column(EnvConstants::cases(), 'name'));
        self::assertArrayNotHasKey('HILOS_WEBAUTHN_ORIGIN', EnvCatalogStub::getCatalog());
    }

    /**
     * User verification is required only for the `required` level.
     */
    public function testRequiresUserVerificationOnlyWhenRequired(): void
    {
        self::assertTrue($this->config(userVerification: WebAuthnConfig::USER_VERIFICATION_REQUIRED)->requiresUserVerification());
        self::assertFalse($this->config(userVerification: WebAuthnConfig::USER_VERIFICATION_PREFERRED)->requiresUserVerification());
        self::assertFalse($this->config(userVerification: WebAuthnConfig::USER_VERIFICATION_DISCOURAGED)->requiresUserVerification());
    }

    /**
     * @param string $origins Value of HILOS_ORIGINS
     * @return WebAuthnConfig Configuration for an installation without a recorded domain
     */
    private function configFromEnv(string $origins): WebAuthnConfig
    {
        $previousEnv = Hilos::$env;
        $previousDb = Hilos::$db;
        try {
            Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
            Hilos::$db = null;
            putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::TEST->value);
            putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $origins);

            return WebAuthnConfig::fromEnv();
        } finally {
            Hilos::$env = $previousEnv;
            Hilos::$db = $previousDb;
        }
    }

    /**
     * @param string $rpId RP id
     * @param list<string> $origins Allowed origins
     * @param string $userVerification UV level
     * @return WebAuthnConfig Config under test
     */
    private function config(
        string $rpId = 'localhost',
        array $origins = ['http://localhost'],
        string $userVerification = WebAuthnConfig::USER_VERIFICATION_PREFERRED,
    ): WebAuthnConfig {
        return new WebAuthnConfig($rpId, 'Hilos', $origins, 300, $userVerification, 60000, 'secret');
    }
}
