<?php

declare(strict_types=1);

namespace Hilos\Auth\OAuth;

use Closure;
use Hilos\Auth\OAuth\Exception\OAuthLinkStateExpiredException;
use Hilos\Auth\OAuth\Exception\OAuthStateException;
use Hilos\Auth\OAuth\Exception\OAuthUnknownProviderException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Environment\InstallationOrigins;
use Hilos\HilosException;
use JsonException;
use Random\RandomException;

/**
 * The synchronous facade for the OAuth login flow (HIL-281).
 *
 * Owns the two side-effect-free steps that run inside page actions: minting the
 * authorize URL + signed state ({@see beginAuthorization()}, the start action),
 * and verifying the returned state ({@see verifyState()}, the callback action's
 * CSRF gate). It deliberately does NOT perform the token/userinfo exchange —
 * that is non-blocking work the OAuth async agent drives across ticks, resolving
 * a provider through {@see providerFor()}. Keeping the exchange out of the
 * facade is what lets the callback action stay synchronous while the network
 * round-trips run off the master.
 *
 * It also mints and verifies two stateless capabilities. The email-collision
 * branch issues an account-link token (HIL-282) for re-authentication; a new
 * provider account issues a session-bound first sign-in token (HIL-1235) for
 * consent before account creation. Their different domain tags prevent reuse.
 */
final class OAuthService
{
    /**
     * @param OAuthProviderRegistry $providers Configured provider registry
     * @param OAuthStateSigner $stateSigner Signer for the stateless state token
     * @param int $stateTtlSeconds Lifetime of a minted state token in seconds
     * @param OAuthLinkTokenSigner $linkTokenSigner Signer for the stateless account-link token (HIL-282)
     * @param int $linkTokenTtlSeconds Lifetime of a minted link token in seconds
     * @param OAuthAccountTokenSigner $accountTokenSigner Signer for the first sign-in token
     * @param int $accountTokenTtlSeconds Lifetime of a first sign-in token in seconds
     */
    public function __construct(
        private readonly OAuthProviderRegistry $providers,
        private readonly OAuthStateSigner $stateSigner,
        private readonly int $stateTtlSeconds,
        private readonly OAuthLinkTokenSigner $linkTokenSigner,
        private readonly int $linkTokenTtlSeconds,
        private readonly OAuthAccountTokenSigner $accountTokenSigner,
        private readonly int $accountTokenTtlSeconds,
    ) {
    }

    /**
     * Builds the authorization URL with a signed state for the initiating browser.
     *
     * @param string $providerKey Provider key, e.g. 'oauth:github'
     * @param string $sessionToken Initiating session token to bind into the state
     * @param string $mode Flow mode to bind ({@see OAuthStateSigner::MODE_LOGIN} default, {@see OAuthStateSigner::MODE_LINK})
     * @param ?string $openerOrigin Canonical installation origin required for either mode
     * @param ?int $linkUserId Person starting a link, taken from the connection
     * @return string Absolute authorization URL the browser is sent to
     * @throws OAuthUnknownProviderException When the provider is not configured
     * @throws OAuthStateException When the mode, origin or link owner is invalid or the state cannot be encoded
     * @throws EnvException When the installation origin configuration cannot be read
     * @throws EnvInvalidValueException When the installation origin configuration is invalid
     * @throws RandomException When the platform CSPRNG cannot produce a nonce
     */
    public function beginAuthorization(
        string $providerKey,
        string $sessionToken,
        string $mode = OAuthStateSigner::MODE_LOGIN,
        ?string $openerOrigin = null,
        ?int $linkUserId = null,
    ): string {
        $provider = $this->providerFor($providerKey);
        if ($mode !== OAuthStateSigner::MODE_LOGIN && $mode !== OAuthStateSigner::MODE_LINK) {
            throw new OAuthStateException('OAuth attempt mode is invalid');
        }
        $state = $this->stateSigner->issue(
            $sessionToken,
            $this->stateTtlSeconds,
            $mode,
            $providerKey,
            $this->requireOpenerOrigin($openerOrigin),
            $linkUserId,
        );

        return $provider->buildAuthorizeUrl($state);
    }

    /**
     * Verifies that the returned attempt may be exchanged for this provider and session.
     *
     * @param string $state State token returned to the callback
     * @param string $sessionToken Session token the callback arrived on
     * @param string $providerKey Provider named in the callback
     * @param ?int $userId Current person on the connection, required for linking
     * @return string Bound flow mode ({@see OAuthStateSigner::MODE_LOGIN} or {@see OAuthStateSigner::MODE_LINK})
     * @throws OAuthStateException When the attempt is invalid or the provider, session or link owner has changed
     * @throws OAuthUnknownProviderException When the signed provider is no longer configured
     * @throws EnvException When the installation origin configuration cannot be read
     * @throws EnvInvalidValueException When the installation origin configuration is invalid
     */
    public function verifyState(string $state, string $sessionToken, string $providerKey, ?int $userId = null): string
    {
        $data = $this->readState($state);
        if ($data->provider !== $providerKey) {
            throw new OAuthStateException('OAuth state is bound to a different provider');
        }
        if (!$data->matchesSession($sessionToken)) {
            throw new OAuthStateException('OAuth state is bound to a different session');
        }
        if ($data->mode === OAuthStateSigner::MODE_LINK && !$this->stateSigner->matchesLinkOwner($data, $userId)) {
            throw new OAuthStateException('OAuth link owner has changed');
        }

        return $data->mode;
    }

    /**
     * Mints an account-link token for a pending `(provider, subject)` collision (HIL-282).
     *
     * Issued by the email-collision branch in place of creating a user: it points
     * at the OAuth account waiting to be linked and the email that collided, and
     * is redeemed by the re-auth link action after the owner proves themselves.
     *
     * @param string $providerKey Provider key the pending link belongs to
     * @param string $subject Provider-immutable account id to link
     * @param string $email Colliding address — non-empty and already normalized by the provider
     * @param ?string $providerName Personal name reported by the provider
     * @return string Signed link token
     * @throws JsonException When the provider name cannot be encoded
     */
    public function issueLinkToken(string $providerKey, string $subject, string $email, ?string $providerName = null): string
    {
        return $this->linkTokenSigner->issue($providerKey, $subject, $email, $this->linkTokenTtlSeconds, $providerName);
    }

    /**
     * Verifies an account-link token and returns its capability, or null when invalid (HIL-282).
     *
     * @param string $token Signed link token returned by the re-auth link action
     * @return ?OAuthLinkTokenData Decoded capability, or null when the token is invalid or expired
     */
    public function verifyLinkToken(string $token): ?OAuthLinkTokenData
    {
        return $this->linkTokenSigner->verify($token);
    }

    /**
     * @param string $providerKey Provider key
     * @param string $subject Provider-immutable account id
     * @param ?string $email Provider-reported address
     * @param string $displayName Project name for a new account
     * @param string $sessionToken Browser session token
     * @param ?string $providerName Personal name reported by the provider
     * @return string Signed first sign-in token
     * @throws JsonException When provider facts cannot be encoded
     */
    public function issueAccountToken(
        string $providerKey,
        string $subject,
        ?string $email,
        string $displayName,
        string $sessionToken,
        ?string $providerName = null,
    ): string {
        return $this->accountTokenSigner->issue(
            $providerKey,
            $subject,
            $email,
            $displayName,
            $sessionToken,
            $this->accountTokenTtlSeconds,
            $providerName,
        );
    }

    /**
     * @param string $token Signed first sign-in token
     * @param string $sessionToken Browser session token
     * @return ?OAuthAccountTokenData Provider facts, or null when the token is invalid
     */
    public function verifyAccountToken(string $token, string $sessionToken): ?OAuthAccountTokenData
    {
        return $this->accountTokenSigner->verify($token, $sessionToken);
    }

    /**
     * Resolves a configured provider by key for the async exchange.
     *
     * @param string $providerKey Provider key, e.g. 'oauth:github'
     * @return OAuthProviderInterface Configured provider
     * @throws OAuthUnknownProviderException When the provider is not configured
     */
    public function providerFor(string $providerKey): OAuthProviderInterface
    {
        $provider = $this->providers->get($providerKey);
        if ($provider === null) {
            throw new OAuthUnknownProviderException("OAuth provider '{$providerKey}' is not configured");
        }

        return $provider;
    }

    /**
     * Reads a current installation attempt independently of the session presenting it.
     *
     * @param string $state State token returned by the provider
     * @return OAuthStateData Verified attempt fields
     * @throws OAuthStateException When the attempt or its opener origin is invalid
     * @throws OAuthUnknownProviderException When the signed provider is no longer configured
     * @throws EnvException When the installation origin configuration cannot be read
     * @throws EnvInvalidValueException When the installation origin configuration is invalid
     */
    public function readState(string $state): OAuthStateData
    {
        $data = $this->stateSigner->read($state);
        $this->assertAttemptConfigured($data->provider, $data->openerOrigin);

        return $data;
    }

    /**
     * Reads a return target, checking current availability before reporting an expired link.
     *
     * @param string $state State token returned by the provider
     * @param Closure(string): void $assertProviderOpen Sign-in method check for the signed provider
     * @return OAuthStateData Unexpired attempt fields
     * @throws OAuthLinkStateExpiredException When a link passed the current checks and has expired
     * @throws OAuthStateException When the attempt or its opener origin is invalid
     * @throws OAuthUnknownProviderException When the signed provider is no longer configured
     * @throws EnvException When the installation origin configuration cannot be read
     * @throws EnvInvalidValueException When the installation origin configuration is invalid
     * @throws HilosException When the supplied sign-in method check refuses the provider
     */
    public function readReturnTargetState(string $state, Closure $assertProviderOpen): OAuthStateData
    {
        return $this->stateSigner->read($state, function (string $provider, string $openerOrigin) use ($assertProviderOpen): void {
            $this->assertAttemptConfigured($provider, $openerOrigin);
            $assertProviderOpen($provider);
        });
    }

    /**
     * @param string $provider Signed provider key
     * @param string $openerOrigin Signed origin of the initiating tab
     * @throws OAuthUnknownProviderException When the signed provider is no longer configured
     * @throws OAuthStateException When the opener origin is outside the installation
     * @throws EnvException When the installation origin configuration cannot be read
     * @throws EnvInvalidValueException When the installation origin configuration is invalid
     */
    private function assertAttemptConfigured(string $provider, string $openerOrigin): void
    {
        $this->providerFor($provider);
        $this->requireOpenerOrigin($openerOrigin);
    }

    /**
     * @param ?string $openerOrigin Claimed origin of the initiating tab
     * @return string Exact origin of the initiating tab
     * @throws OAuthStateException When the supplied origin is absent or not a canonical installation origin
     * @throws EnvException When the installation origin configuration cannot be read
     * @throws EnvInvalidValueException When the installation origin configuration is invalid
     */
    private function requireOpenerOrigin(?string $openerOrigin): string
    {
        if ($openerOrigin === null || !in_array($openerOrigin, InstallationOrigins::fromEnv()->origins(), true)) {
            throw new OAuthStateException('OAuth opener origin is invalid');
        }

        return $openerOrigin;
    }
}
