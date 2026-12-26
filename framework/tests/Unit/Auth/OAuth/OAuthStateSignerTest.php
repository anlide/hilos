<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\OAuth;

use Hilos\Auth\OAuth\Exception\OAuthStateException;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Auth\OAuth\OAuthStateSigner;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use PHPUnit\Framework\TestCase;
use Random\RandomException;

/**
 * Unit tests for the stateless, signed OAuth state token (HIL-281).
 *
 * The signed attempt retains its fields during the provider round trip.
 */
final class OAuthStateSignerTest extends TestCase
{
    private const string SECRET = 'unit-test-signing-secret';
    private const string SESSION = 'session-token-abc123';
    private const string ORIGIN = 'https://login.example.test:8443';
    private const int TTL_SECONDS = 600;

    /**
     * The provider carries the complete login attempt, with a session hash and a fresh nonce.
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     * @throws OAuthStateException Never in the success path
     */
    public function testReadsVerifiedLoginFieldsFromTwoSeparateAttempts(): void
    {
        $signer = new OAuthStateSigner(self::SECRET);
        $before = time();
        $state = self::issueLogin($signer);
        $data = $signer->read($state);

        [$payload] = explode('.', $state, 2);
        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
        self::assertIsString($decoded);
        self::assertSame([
            'tag' => 'oauth-state',
            'sessionHash' => ProtectedModeRuntime::hashSessionToken(self::SESSION),
            'nonce' => $data->nonce,
            'expires' => $data->expires,
            'mode' => 'login',
            'provider' => OAuthProviderPreset::GITHUB->value,
            'openerOrigin' => self::ORIGIN,
        ], json_decode($decoded, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(ProtectedModeRuntime::hashSessionToken(self::SESSION), $data->sessionHash);
        self::assertSame(OAuthStateSigner::MODE_LOGIN, $data->mode);
        self::assertSame(OAuthProviderPreset::GITHUB->value, $data->provider);
        self::assertSame(self::ORIGIN, $data->openerOrigin);
        self::assertGreaterThanOrEqual($before + self::TTL_SECONDS, $data->expires);
        self::assertLessThanOrEqual(time() + self::TTL_SECONDS, $data->expires);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $data->nonce);
        self::assertNotSame($data->nonce, $signer->read(self::issueLogin($signer))->nonce);
    }

    /**
     * A link-mode state round-trips with an explicit null opener origin (HIL-401).
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     * @throws OAuthStateException Never in the success path
     */
    public function testLinkModeStateRoundTripsAndReturnsMode(): void
    {
        $signer = new OAuthStateSigner(self::SECRET);

        $state = $signer->issue(self::SESSION, self::TTL_SECONDS, OAuthStateSigner::MODE_LINK, OAuthProviderPreset::GITHUB->value, null);
        $data = $signer->read($state);

        self::assertSame(OAuthStateSigner::MODE_LINK, $data->mode);
        self::assertNull($data->openerOrigin);
    }

    /**
     * A state carrying an unknown mode is rejected even when otherwise well-formed (HIL-401).
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     */
    public function testUnknownModeIsRejected(): void
    {
        $signer = new OAuthStateSigner(self::SECRET);
        $state = $signer->issue(self::SESSION, self::TTL_SECONDS, 'not-a-real-mode', OAuthProviderPreset::GITHUB->value, self::ORIGIN);

        $this->expectException(OAuthStateException::class);
        $signer->read($state);
    }

    /**
     * A flipped signature byte is rejected.
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     */
    public function testTamperedSignatureIsRejected(): void
    {
        $signer = new OAuthStateSigner(self::SECRET);
        $state = self::issueLogin($signer);

        $tampered = substr($state, 0, -1) . ($state[-1] === 'A' ? 'B' : 'A');

        $this->expectException(OAuthStateException::class);
        $signer->read($tampered);
    }

    /**
     * A reader can inspect a valid attempt before establishing whether its session matches.
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     */
    public function testSessionMatchIsSeparateFromReadingTheAttempt(): void
    {
        $signer = new OAuthStateSigner(self::SECRET);
        $data = $signer->read(self::issueLogin($signer));

        self::assertTrue($data->matchesSession(self::SESSION));
        self::assertFalse($data->matchesSession('a-different-session'));
    }

    /**
     * A state whose expiry is in the past is rejected.
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     */
    public function testExpiredStateIsRejected(): void
    {
        $signer = new OAuthStateSigner(self::SECRET);
        $state = self::issueLogin($signer, -10);

        $this->expectException(OAuthStateException::class);
        $signer->read($state);
    }

    /**
     * A structurally malformed state is rejected.
     */
    public function testMalformedStateIsRejected(): void
    {
        $signer = new OAuthStateSigner(self::SECRET);

        $this->expectException(OAuthStateException::class);
        $signer->read('not-a-valid-state');
    }

    /**
     * A state signed with one secret does not verify under another.
     *
     * @throws RandomException When the CSPRNG cannot produce a nonce
     */
    public function testStateSignedWithAnotherSecretIsRejected(): void
    {
        $state = self::issueLogin(new OAuthStateSigner('secret-a'));

        $this->expectException(OAuthStateException::class);
        new OAuthStateSigner('secret-b')->read($state);
    }

    public function testReturnFromBeforeTheUpdateHasToStartAgain(): void
    {
        $payload = implode('|', [self::SESSION, str_repeat('a', 32), time() + self::TTL_SECONDS, 'login']);
        $encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $encoded, self::SECRET, true)), '+/', '-_'), '=');

        $this->expectException(OAuthStateException::class);
        $this->expectExceptionMessage('OAuth state payload is malformed');
        new OAuthStateSigner(self::SECRET)->read($encoded . '.' . $signature);
    }

    private static function issueLogin(OAuthStateSigner $signer, int $ttlSeconds = self::TTL_SECONDS): string
    {
        return $signer->issue(self::SESSION, $ttlSeconds, OAuthStateSigner::MODE_LOGIN, OAuthProviderPreset::GITHUB->value, self::ORIGIN);
    }
}
