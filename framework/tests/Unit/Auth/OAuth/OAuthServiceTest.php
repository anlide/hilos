<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\OAuth;

use Hilos\Auth\OAuth\Exception\OAuthLinkStateExpiredException;
use Hilos\Auth\OAuth\Exception\OAuthStateException;
use Hilos\Auth\OAuth\Exception\OAuthUnknownProviderException;
use Hilos\Auth\OAuth\GenericOAuthProvider;
use Hilos\Auth\OAuth\OAuthAccountTokenSigner;
use Hilos\Auth\OAuth\OAuthLinkTokenSigner;
use Hilos\Auth\OAuth\OAuthProviderConfig;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Auth\OAuth\OAuthProviderRegistry;
use Hilos\Auth\OAuth\OAuthService;
use Hilos\Auth\OAuth\OAuthStateSigner;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\RandomException;

/**
 * Unit tests for the synchronous OAuth facade (HIL-281).
 *
 * The start action mints a provider URL + session-bound state, the callback
 * gate verifies that state, and both reject an unconfigured provider — all
 * without touching the network (the exchange is the async agent's job).
 */
final class OAuthServiceTest extends TestCase
{
    private const string SESSION = 'session-token-abc123';
    private const string PRIMARY_ORIGIN = 'https://app.example';
    private const string OPENER_ORIGIN = 'https://login.example.test:8443';
    private const string SIGNING_SECRET = 'unit-secret';

    private ?EnvAccessor $previousEnv;

    /** @var array<string, string|false> Original installation environment */
    private array $previousValues;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor(EnvCatalogStub::class);
        $this->previousValues = [];
        foreach ([EnvConstants::APP_ENV, EnvConstants::HILOS_ORIGINS] as $entry) {
            $this->previousValues[$entry->name] = getenv($entry->name);
        }
        putenv(EnvConstants::APP_ENV->name . '=' . AppEnv::TEST->value);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=' . self::PRIMARY_ORIGIN . ',' . self::OPENER_ORIGIN);
    }

    protected function tearDown(): void
    {
        foreach ($this->previousValues as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        Hilos::$env = $this->previousEnv;
        parent::tearDown();
    }

    /**
     * The provider every case configures: a real one over the GitHub preset.
     *
     * @return OAuthProviderConfig GitHub preset filled with this test's client data
     * @throws EnvException When OAUTH_ENDPOINT_URL cannot be read
     */
    private function providerConfig(): OAuthProviderConfig
    {
        return OAuthProviderPreset::GITHUB->config('client-123', 'secret-xyz', self::PRIMARY_ORIGIN . '/auth/callback');
    }

    /**
     * @return OAuthService Facade over a registry holding the one configured provider
     * @throws EnvException When OAUTH_ENDPOINT_URL cannot be read
     */
    private function service(): OAuthService
    {
        $registry = new OAuthProviderRegistry([new GenericOAuthProvider($this->providerConfig())]);

        return new OAuthService(
            $registry,
            new OAuthStateSigner(self::SIGNING_SECRET),
            600,
            new OAuthLinkTokenSigner(self::SIGNING_SECRET),
            600,
            new OAuthAccountTokenSigner(self::SIGNING_SECRET),
            1800,
        );
    }

    /** @throws EnvException When OAUTH_ENDPOINT_URL cannot be read */
    public function testAccountTokenRoundTripsThroughService(): void
    {
        $service = $this->service();
        $token = $service->issueAccountToken(
            OAuthProviderPreset::GITHUB->value,
            'subject-123',
            'user@example.test',
            'Project Person',
            self::SESSION,
            '李 | Provider Name',
        );

        $data = $service->verifyAccountToken($token, self::SESSION);
        self::assertNotNull($data);
        self::assertSame('subject-123', $data->subject);
        self::assertSame('Project Person', $data->displayName);
        self::assertSame('李 | Provider Name', $data->providerName);
        self::assertNull($service->verifyAccountToken($token, 'other-session'));
    }

    /**
     * beginAuthorization yields a URL whose state the facade then verifies for
     * the same session.
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     * @throws OAuthStateException Never in the success path
     * @throws EnvException When OAUTH_ENDPOINT_URL cannot be read
     */
    public function testBeginAuthorizationMintsAStateThatVerifies(): void
    {
        $service = $this->service();

        $provider = OAuthProviderPreset::GITHUB->value;
        $url = $service->beginAuthorization($provider, self::SESSION, openerOrigin: self::OPENER_ORIGIN);
        $state = self::stateFromAuthorizeUrl($url);

        $mode = $service->verifyState($state, self::SESSION, $provider);
        self::assertSame(OAuthStateSigner::MODE_LOGIN, $mode);
        self::assertSame(self::OPENER_ORIGIN, new OAuthStateSigner(self::SIGNING_SECRET)->read($state)->openerOrigin);
        self::assertStringStartsWith($this->providerConfig()->authorizeUrl . '?', $url);
        self::assertStringContainsString('redirect_uri=' . rawurlencode(self::PRIMARY_ORIGIN . '/auth/callback'), $url);
    }

    /**
     * A link start verifies for its owner and requires that owner at exchange.
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     * @throws OAuthStateException When the return no longer has a signed-in person
     * @throws EnvException When OAUTH_ENDPOINT_URL cannot be read
     */
    public function testBeginAuthorizationBindsLinkModeThatVerifiesBack(): void
    {
        $service = $this->service();

        $url = $service->beginAuthorization(
            OAuthProviderPreset::GITHUB->value,
            self::SESSION,
            OAuthStateSigner::MODE_LINK,
            self::OPENER_ORIGIN,
            42,
        );

        $state = self::stateFromAuthorizeUrl($url);
        self::assertSame(OAuthStateSigner::MODE_LINK, $service->verifyState($state, self::SESSION, OAuthProviderPreset::GITHUB->value, 42));
        self::assertSame(self::OPENER_ORIGIN, new OAuthStateSigner(self::SIGNING_SECRET)->read($state)->openerOrigin);

        $this->expectException(OAuthStateException::class);
        $service->verifyState($state, self::SESSION, OAuthProviderPreset::GITHUB->value);
    }

    /**
     * An unknown provider key is rejected synchronously at start.
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     * @throws EnvException When OAUTH_ENDPOINT_URL cannot be read
     */
    public function testBeginAuthorizationRejectsUnknownProvider(): void
    {
        $this->expectException(OAuthUnknownProviderException::class);
        $this->service()->beginAuthorization('oauth:nope', self::SESSION, openerOrigin: self::OPENER_ORIGIN);
    }

    /** @return iterable<string, array{string, ?string, ?int}> Invalid combinations of mode, origin and owner */
    public static function invalidAttempts(): iterable
    {
        yield 'login without origin' => [OAuthStateSigner::MODE_LOGIN, null, null];
        yield 'login with full page address' => [OAuthStateSigner::MODE_LOGIN, self::OPENER_ORIGIN . '/sign-in', null];
        yield 'login without configured port' => [OAuthStateSigner::MODE_LOGIN, 'https://login.example.test', null];
        yield 'login with noncanonical host spelling' => [OAuthStateSigner::MODE_LOGIN, 'https://LOGIN.example.test:8443', null];
        yield 'link without origin' => [OAuthStateSigner::MODE_LINK, null, 42];
        yield 'link without configured port' => [OAuthStateSigner::MODE_LINK, 'https://login.example.test', 42];
        yield 'link without owner' => [OAuthStateSigner::MODE_LINK, self::OPENER_ORIGIN, null];
        yield 'link without a signed-in person' => [OAuthStateSigner::MODE_LINK, self::OPENER_ORIGIN, 0];
        yield 'unknown mode' => ['unknown', self::OPENER_ORIGIN, null];
    }

    /**
     * @param string $mode Requested mode
     * @param ?string $origin Origin of the initiating tab
     * @param ?int $linkUserId Person linking a provider
     */
    #[DataProvider('invalidAttempts')]
    public function testStartRefusesAnInvalidAttempt(string $mode, ?string $origin, ?int $linkUserId): void
    {
        $this->expectException(OAuthStateException::class);
        $this->service()->beginAuthorization(OAuthProviderPreset::GITHUB->value, self::SESSION, $mode, $origin, $linkUserId);
    }

    /** @return iterable<string, array{string, ?int}> Attempts subject to the same installation address check */
    public static function attemptModes(): iterable
    {
        yield 'login' => [OAuthStateSigner::MODE_LOGIN, null];
        yield 'link' => [OAuthStateSigner::MODE_LINK, 42];
    }

    /**
     * @param string $mode Attempt mode
     * @param ?int $linkUserId Person linking a provider
     */
    #[DataProvider('attemptModes')]
    public function testExchangeRefusesAnOriginRemovedSinceStart(string $mode, ?int $linkUserId): void
    {
        $service = $this->service();
        $provider = OAuthProviderPreset::GITHUB->value;
        $state = self::stateFromAuthorizeUrl($service->beginAuthorization($provider, self::SESSION, $mode, self::OPENER_ORIGIN, $linkUserId));
        self::assertSame($mode, $service->verifyState($state, self::SESSION, $provider, $linkUserId));
        putenv(EnvConstants::HILOS_ORIGINS->name . '=' . self::PRIMARY_ORIGIN);

        $this->expectException(OAuthStateException::class);
        $service->verifyState($state, self::SESSION, $provider, $linkUserId);
    }

    public function testExchangeRefusesAnExpiredLink(): void
    {
        $service = $this->service();
        $provider = OAuthProviderPreset::GITHUB->value;
        $linkUserId = 42;
        $state = new OAuthStateSigner(self::SIGNING_SECRET)->issue(
            self::SESSION,
            -10,
            OAuthStateSigner::MODE_LINK,
            $provider,
            self::OPENER_ORIGIN,
            $linkUserId,
        );

        $this->expectException(OAuthLinkStateExpiredException::class);
        $service->verifyState($state, self::SESSION, $provider, $linkUserId);
    }

    /**
     * providerFor returns the configured provider and rejects the unknown.
     *
     * @throws EnvException When OAUTH_ENDPOINT_URL cannot be read
     */
    public function testProviderForResolvesAndRejects(): void
    {
        $service = $this->service();

        self::assertSame(
            OAuthProviderPreset::GITHUB->value,
            $service->providerFor(OAuthProviderPreset::GITHUB->value)->getKey(),
        );

        $this->expectException(OAuthUnknownProviderException::class);
        $service->providerFor('oauth:nope');
    }

    /**
     * issueLinkToken mints a link token the same service then verifies back to its
     * provider, subject, and email (HIL-282).
     *
     * @throws EnvException When OAUTH_ENDPOINT_URL cannot be read
     */
    public function testIssueLinkTokenMintsATokenThatVerifiesBack(): void
    {
        $service = $this->service();

        $token = $service->issueLinkToken(OAuthProviderPreset::GITHUB->value, '4242', 'user@example.com', '李 | Provider Name');

        $data = $service->verifyLinkToken($token);
        self::assertNotNull($data);
        self::assertSame(OAuthProviderPreset::GITHUB->value, $data->provider);
        self::assertSame('4242', $data->subject);
        self::assertSame('user@example.com', $data->email);
        self::assertSame('李 | Provider Name', $data->providerName);
    }

    /**
     * A tampered link token does not verify (HIL-282).
     *
     * @throws EnvException When OAUTH_ENDPOINT_URL cannot be read
     */
    public function testVerifyLinkTokenRejectsATamperedToken(): void
    {
        $service = $this->service();

        $token = $service->issueLinkToken(OAuthProviderPreset::GITHUB->value, '4242', 'user@example.com');

        self::assertNull($service->verifyLinkToken($token . 'x'));
    }

    private static function stateFromAuthorizeUrl(string $url): string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $params);
        self::assertArrayHasKey('state', $params);
        self::assertIsString($params['state']);

        return $params['state'];
    }
}
