<?php

declare(strict_types=1);

namespace Demo\SolarSystemModel\Constants;

/** Solar System Model OAuth environment keys. */
final class SolarSystemModelEnvConstants
{
    /**
     * Secret for signing the stateless OAuth `state` token (HMAC-bound to the
     * session, expiring). Env-only; the dev/e2e default is non-empty so a stand
     * signs in with no setup, but a real deployment must override it.
     */
    public const string OAUTH_STATE_SECRET = 'OAUTH_STATE_SECRET';

    /** GitHub OAuth client id. Empty leaves GitHub out - no icon, no sign-in. */
    public const string OAUTH_GITHUB_CLIENT_ID = 'OAUTH_GITHUB_CLIENT_ID';

    /** GitHub OAuth client secret (env-only). Empty leaves GitHub out. */
    public const string OAUTH_GITHUB_CLIENT_SECRET = 'OAUTH_GITHUB_CLIENT_SECRET';

    /** Google OAuth client id. Empty leaves Google out - no icon, no sign-in. */
    public const string OAUTH_GOOGLE_CLIENT_ID = 'OAUTH_GOOGLE_CLIENT_ID';

    /** Google OAuth client secret (env-only). Empty leaves Google out. */
    public const string OAUTH_GOOGLE_CLIENT_SECRET = 'OAUTH_GOOGLE_CLIENT_SECRET';
}
