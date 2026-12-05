<?php

declare(strict_types=1);

namespace Demo\Tasks\Auth;

use Demo\Tasks\Constants\TasksEnvConstants;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;

/**
 * TasksOAuthProviderDirectory - the OAuth providers the tasks demo offers sign-in with (HIL-286).
 *
 * The one place that declares the set, and its order is the order of the icon row. Each
 * provider rides a recipe Hilos ships ({@see OAuthProviderPreset}) and names the env
 * variables that carry its client pair when an administrator has entered none in the
 * admin. The test stand also declares a provider whose secret can be set and reset
 * independently of the providers used by the sign-in journeys.
 */
final class TasksOAuthProviderDirectory extends OAuthProviderDirectory
{
    /**
     * GitHub, then Google, followed by the Integrations fixture on the test stand.
     *
     * @return array<string, OAuthProviderDescriptor> Descriptors keyed by provider key
     */
    protected static function providers(): array
    {
        $providers = array_replace(parent::providers(), [
            OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GITHUB,
                'GitHub',
                TasksEnvConstants::OAUTH_GITHUB_CLIENT_ID,
                TasksEnvConstants::OAUTH_GITHUB_CLIENT_SECRET,
            ),
            OAuthProviderPreset::GOOGLE->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GOOGLE,
                'Google',
                TasksEnvConstants::OAUTH_GOOGLE_CLIENT_ID,
                TasksEnvConstants::OAUTH_GOOGLE_CLIENT_SECRET,
            ),
        ]);

        return self::withIntegrationsTestProvider($providers);
    }

    /**
     * The env variable carrying the SPA callback when an administrator has entered none.
     *
     * @return string Env variable name
     */
    public static function redirectUriEnvKey(): string
    {
        return TasksEnvConstants::OAUTH_REDIRECT_URI;
    }
}
