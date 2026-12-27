<?php

declare(strict_types=1);

namespace Hilos\Auth\OAuth;

use Hilos\Runtime\State\Item\ProtectedModeRuntime;

/** Verified fields of a signed OAuth attempt. */
final readonly class OAuthStateData
{
    /**
     * @param string $sessionHash Hash of the session that began the attempt
     * @param string $nonce Random identifier of this attempt
     * @param int $expires Unix timestamp in seconds when the attempt expires
     * @param string $mode Login or link
     * @param string $provider OAuth provider key bound to the attempt
     * @param string $openerOrigin Origin of the tab that began the attempt
     * @param ?string $linkOwnerTag Attempt-specific proof of the initiating person, absent for login
     */
    public function __construct(
        public string $sessionHash,
        public string $nonce,
        public int $expires,
        public string $mode,
        public string $provider,
        public string $openerOrigin,
        public ?string $linkOwnerTag,
    ) {
    }

    /**
     * @param string $sessionToken Current browser session token
     * @return bool Whether the session began this attempt
     */
    public function matchesSession(string $sessionToken): bool
    {
        return hash_equals($this->sessionHash, ProtectedModeRuntime::hashSessionToken($sessionToken));
    }
}
