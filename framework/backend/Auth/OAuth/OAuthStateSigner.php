<?php

declare(strict_types=1);

namespace Hilos\Auth\OAuth;

use Closure;
use Hilos\Auth\OAuth\Exception\OAuthLinkStateExpiredException;
use Hilos\Auth\OAuth\Exception\OAuthStateException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Utils\Helpers\RandomHelper;
use JsonException;
use Random\RandomException;

/**
 * Issues and verifies the stateless, signed OAuth `state` token (HIL-281).
 *
 * The provider carries a signed JSON payload as `base64url(payload).base64url(HMAC)`.
 * Its session hash, nonce, expiry, mode, provider and opener origin describe one
 * attempt without storing a server-side record. The service decides whether the
 * verified attempt may proceed to exchange.
 */
final class OAuthStateSigner
{
    /** Flow mode carried in the state for a plain sign-in. */
    public const string MODE_LOGIN = 'login';

    /** Flow mode carried in the state: linking a provider to the already signed-in initiator (HIL-401). */
    public const string MODE_LINK = 'link';

    private const string DOMAIN_TAG = 'oauth-state';
    private const string LINK_OWNER_DOMAIN = 'oauth-link-owner';
    private const string PART_SEPARATOR = '.';
    private const int NONCE_BYTES = 16;
    private const int LOGIN_FIELD_COUNT = 7;
    private const int LINK_FIELD_COUNT = 8;
    private const string FIELD_TAG = 'tag';
    private const string FIELD_SESSION_HASH = 'sessionHash';
    private const string FIELD_NONCE = 'nonce';
    private const string FIELD_EXPIRES = 'expires';
    private const string FIELD_MODE = 'mode';
    private const string FIELD_PROVIDER = 'provider';
    private const string FIELD_OPENER_ORIGIN = 'openerOrigin';
    private const string FIELD_LINK_OWNER_TAG = 'linkOwnerTag';

    /**
     * @param string $secret HMAC signing secret (env-sourced by the caller)
     */
    public function __construct(
        private readonly string $secret,
    ) {
    }

    /**
     * Mints a signed state for one OAuth attempt.
     *
     * @param string $sessionToken Initiating session token to bind
     * @param int $ttlSeconds Lifetime in seconds from now
     * @param string $mode Flow mode to bind ({@see MODE_LOGIN} or {@see MODE_LINK})
     * @param string $provider OAuth provider key
     * @param string $openerOrigin Origin of the tab that began the attempt
     * @param ?int $linkUserId Person starting a link, absent for login
     * @return string Signed state token
     * @throws RandomException When the platform CSPRNG cannot produce a nonce
     * @throws OAuthStateException When a link has no owner or the attempt fields cannot be encoded
     */
    public function issue(
        string $sessionToken,
        int $ttlSeconds,
        string $mode,
        string $provider,
        string $openerOrigin,
        ?int $linkUserId = null,
    ): string {
        $sessionHash = ProtectedModeRuntime::hashSessionToken($sessionToken);
        $nonce = RandomHelper::secureHex(self::NONCE_BYTES);
        $fields = [
            self::FIELD_TAG => self::DOMAIN_TAG,
            self::FIELD_SESSION_HASH => $sessionHash,
            self::FIELD_NONCE => $nonce,
            self::FIELD_EXPIRES => time() + $ttlSeconds,
            self::FIELD_MODE => $mode,
            self::FIELD_PROVIDER => $provider,
            self::FIELD_OPENER_ORIGIN => $openerOrigin,
        ];
        if ($mode === self::MODE_LINK) {
            if ($linkUserId === null || $linkUserId <= 0) {
                throw new OAuthStateException('OAuth link requires a signed-in person');
            }
            $fields[self::FIELD_LINK_OWNER_TAG] = $this->linkOwnerTag($sessionHash, $nonce, $linkUserId);
        }

        try {
            $payload = json_encode($fields, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new OAuthStateException('OAuth attempt fields cannot be encoded', previous: $exception);
        }
        $encodedPayload = $this->base64UrlEncode($payload);

        return $encodedPayload . self::PART_SEPARATOR . $this->sign($encodedPayload);
    }

    /**
     * Reads a signed, unexpired attempt independently of the current session.
     * A return-target check can refuse a link before its expiry is classified.
     *
     * @param string $state State token returned by the provider
     * @param ?Closure(string, string): void $assertTargetAvailable Check of the signed provider and opener origin
     * @return OAuthStateData Verified attempt fields
     * @throws OAuthStateException When the format, signature, mode or expiry is invalid
     */
    public function read(string $state, ?Closure $assertTargetAvailable = null): OAuthStateData
    {
        $parts = explode(self::PART_SEPARATOR, $state, 2);
        if (count($parts) !== 2) {
            throw new OAuthStateException('OAuth state is malformed');
        }

        [$encodedPayload, $signature] = $parts;
        if (!hash_equals($this->sign($encodedPayload), $signature)) {
            throw new OAuthStateException('OAuth state signature is invalid');
        }

        $payload = $this->base64UrlDecode($encodedPayload);
        if ($payload === null) {
            throw new OAuthStateException('OAuth state payload is malformed');
        }

        $fields = json_decode($payload, true);
        if (!is_array($fields)
            || ($fields[self::FIELD_TAG] ?? null) !== self::DOMAIN_TAG
            || !is_string($fields[self::FIELD_SESSION_HASH] ?? null)
            || !is_string($fields[self::FIELD_NONCE] ?? null)
            || !is_int($fields[self::FIELD_EXPIRES] ?? null)
            || !is_string($fields[self::FIELD_PROVIDER] ?? null) || $fields[self::FIELD_PROVIDER] === ''
            || !is_string($fields[self::FIELD_OPENER_ORIGIN] ?? null)
        ) {
            throw new OAuthStateException('OAuth state payload is malformed');
        }

        $mode = $fields[self::FIELD_MODE] ?? null;
        if ($mode !== self::MODE_LOGIN && $mode !== self::MODE_LINK) {
            throw new OAuthStateException('OAuth state carries an unknown mode');
        }
        $linkOwnerTag = $fields[self::FIELD_LINK_OWNER_TAG] ?? null;
        if ($mode === self::MODE_LINK) {
            if (count($fields) !== self::LINK_FIELD_COUNT || !is_string($linkOwnerTag) || $linkOwnerTag === '') {
                throw new OAuthStateException('OAuth link state is malformed');
            }
        } elseif (count($fields) !== self::LOGIN_FIELD_COUNT) {
            throw new OAuthStateException('OAuth login state is malformed');
        }

        if ($mode === self::MODE_LOGIN && time() > $fields[self::FIELD_EXPIRES]) {
            throw new OAuthStateException('OAuth state has expired');
        }
        $assertTargetAvailable?->__invoke($fields[self::FIELD_PROVIDER], $fields[self::FIELD_OPENER_ORIGIN]);
        if ($mode === self::MODE_LINK && time() > $fields[self::FIELD_EXPIRES]) {
            throw new OAuthLinkStateExpiredException(OAuthLinkStateExpiredException::MESSAGE);
        }

        return new OAuthStateData(
            $fields[self::FIELD_SESSION_HASH],
            $fields[self::FIELD_NONCE],
            $fields[self::FIELD_EXPIRES],
            $mode,
            $fields[self::FIELD_PROVIDER],
            $fields[self::FIELD_OPENER_ORIGIN],
            $linkOwnerTag,
        );
    }

    /**
     * @param OAuthStateData $attempt Verified attempt returned by the provider
     * @param ?int $userId Person currently signed in on the initiating session
     * @return bool Whether that person started the link
     */
    public function matchesLinkOwner(OAuthStateData $attempt, ?int $userId): bool
    {
        return $userId !== null && $attempt->linkOwnerTag !== null
            && hash_equals($this->linkOwnerTag($attempt->sessionHash, $attempt->nonce, $userId), $attempt->linkOwnerTag);
    }

    /**
     * The separator cannot occur in either hex field or the decimal id.
     *
     * @param string $sessionHash Hash of the initiating session
     * @param string $nonce Random identifier of this attempt
     * @param int $userId Initiating person
     * @return string Opaque signature specific to this person and attempt
     */
    private function linkOwnerTag(string $sessionHash, string $nonce, int $userId): string
    {
        return $this->sign(implode(self::PART_SEPARATOR, [self::LINK_OWNER_DOMAIN, $sessionHash, $nonce, $userId]));
    }

    /**
     * @param string $encodedPayload Encoded state or domain-separated link owner data
     * @return string base64url-encoded HMAC-SHA256 signature
     */
    private function sign(string $encodedPayload): string
    {
        return $this->base64UrlEncode(hash_hmac('sha256', $encodedPayload, $this->secret, true));
    }

    /**
     * @param string $value Raw value to encode
     * @return string URL-safe, unpadded base64
     */
    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @param string $value URL-safe base64 to decode
     * @return ?string Decoded value, or null when it is not valid base64
     */
    private function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
