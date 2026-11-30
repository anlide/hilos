<?php

declare(strict_types=1);

namespace Hilos\Auth\OAuth;

/**
 * The fully-resolved configuration for one OAuth provider (HIL-281).
 *
 * The immutable recipe a {@see GenericOAuthProvider} runs on, the OAuth analog
 * of an LLM profile: authorize/token/userinfo endpoints, the client credential
 * pair, the requested scope, the SPA callback the provider redirects to, and the
 * field map naming the subject/email/name keys in the userinfo payload.
 *
 * {@see OAuthConfigResolver} builds these from the project's directory. A stored client
 * id takes precedence over env and the recipe. Scope comes from the stored override or
 * the recipe. The client secret comes from the provider row or env. The callback is the
 * application's shared return address (HIL-286).
 *
 * The admin can store, replace or erase the secret. This object carries the value to the
 * token exchange and stays on the server. A project can build a recipe for a custom
 * provider by leaving its client secret empty.
 */
final readonly class OAuthProviderConfig
{
    /**
     * @param string $key Stable provider key, e.g. 'oauth:github'
     * @param string $clientId OAuth client id
     * @param string $clientSecret OAuth client secret (never synced to a client)
     * @param string $authorizeUrl Provider authorization endpoint URL
     * @param string $tokenUrl Provider token endpoint URL
     * @param string $userInfoUrl Provider userinfo endpoint URL
     * @param string $scope Space-separated requested scopes
     * @param string $redirectUri SPA callback the provider redirects back to
     * @param string $subjectKey Userinfo field holding the immutable subject id
     * @param string $emailKey Userinfo field holding the account email
     * @param string $nameKey Userinfo field holding the display name
     */
    public function __construct(
        public string $key,
        public string $clientId,
        public string $clientSecret,
        public string $authorizeUrl,
        public string $tokenUrl,
        public string $userInfoUrl,
        public string $scope,
        public string $redirectUri,
        public string $subjectKey,
        public string $emailKey,
        public string $nameKey,
    ) {
    }
}
