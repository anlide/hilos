<?php

declare(strict_types=1);

namespace Hilos\Auth\WebAuthn;

use Hilos\Auth\AuthenticatorName;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;
use Hilos\HilosException;

/**
 * The fully-resolved WebAuthn configuration for the passkey ceremonies (HIL-284).
 *
 * The immutable recipe both ceremonies run on: the Relying Party identity
 * (`rpId` / `rpName`), the set of origins a `clientDataJSON.origin` may match,
 * the challenge lifetime and HMAC secret backing the stateless challenge token,
 * and the user-verification / timeout hints echoed into the client publicKey
 * options. The Relying Party name (`rpName`) comes from {@see AuthenticatorName}
 * and outside production carries the environment. The Relying Party id (`rpId`)
 * is the domain recorded in the database ({@see WebAuthnRpIdResolver}). The
 * allowed origins follow the current `HILOS_ORIGINS` list even when the
 * installation moves away from that domain.
 * `challengeSecret` is env-only and never synced to a client.
 */
final readonly class WebAuthnConfig
{
    public const string USER_VERIFICATION_REQUIRED = 'required';
    public const string USER_VERIFICATION_PREFERRED = 'preferred';
    public const string USER_VERIFICATION_DISCOURAGED = 'discouraged';

    /**
     * @param string $rpId Relying Party id (registrable domain, no scheme/port)
     * @param string $rpName Human-readable Relying Party name for the authenticator UI; outside production it carries the environment
     * @param list<string> $origins Allowed ceremony origins (scheme://host[:port]); clientDataJSON.origin must match one exactly
     * @param int $challengeTtlSeconds Seconds a challenge token stays valid
     * @param string $userVerification Requested UV level: required | preferred | discouraged
     * @param int $timeoutMs Client ceremony timeout in milliseconds
     * @param string $challengeSecret HMAC secret for the stateless challenge token (env-only)
     */
    public function __construct(
        public string $rpId,
        public string $rpName,
        public array $origins,
        public int $challengeTtlSeconds,
        public string $userVerification,
        public int $timeoutMs,
        public string $challengeSecret,
    ) {
    }

    /**
     * Reads the Relying Party id without writing it, using the same resolution as the users library.
     * Only the installation's configured origins are canonicalized. The browser's origin must match exactly.
     *
     * @return self Resolved configuration
     * @throws EnvException When the WebAuthn settings, installation origins or environment are missing or invalid
     * @throws HilosException When the recorded Relying Party id cannot be read
     */
    public static function fromEnv(): self
    {
        return new self(
            WebAuthnRpIdResolver::resolveFromEnv(),
            AuthenticatorName::fromEnv(),
            InstallationOrigins::fromEnv()->origins(),
            Hilos::$env[EnvConstants::HILOS_WEBAUTHN_CHALLENGE_TTL_SEC]->int(),
            Hilos::$env[EnvConstants::HILOS_WEBAUTHN_USER_VERIFICATION]->string(),
            Hilos::$env[EnvConstants::HILOS_WEBAUTHN_TIMEOUT_MS]->int(),
            Hilos::$env[EnvConstants::HILOS_WEBAUTHN_CHALLENGE_SECRET]->string(),
        );
    }

    /**
     * Whether a ceremony origin is one of the configured allowed origins.
     *
     * @param string $origin The `origin` field read from clientDataJSON
     * @return bool True when the origin matches a configured entry exactly
     */
    public function isAllowedOrigin(string $origin): bool
    {
        return in_array($origin, $this->origins, true);
    }

    /**
     * The raw SHA-256 of the RP id, as embedded in authenticatorData.
     *
     * @return string 32 raw bytes
     */
    public function rpIdHash(): string
    {
        return hash('sha256', $this->rpId, true);
    }

    /**
     * Whether the configured policy demands the user-verified (UV) flag be set.
     *
     * @return bool True only for the `required` level
     */
    public function requiresUserVerification(): bool
    {
        return $this->userVerification === self::USER_VERIFICATION_REQUIRED;
    }
}
