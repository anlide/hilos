<?php

declare(strict_types=1);

namespace Demo\Polls\Auth;

use Demo\Polls\Constants\PollsEnvConstants;
use Hilos\Auth\AuthMethodKey;
use Hilos\Auth\OAuth\OAuthProviderConfig;
use Hilos\Auth\OAuth\OAuthProviderDescriptor;
use Hilos\Auth\OAuth\OAuthProviderDirectory;
use Hilos\Auth\OAuth\OAuthProviderPreset;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Utils\Logger;

/**
 * PollsOAuthProviderDirectory - the OAuth providers the polls demo offers sign-in with (HIL-286).
 *
 * The one place that declares the set, and its order is the order of the icon row. Each
 * provider rides a recipe Hilos ships ({@see OAuthProviderPreset}) and names the env
 * variables that carry its client pair when an administrator has entered none in the
 * admin. The test stand also declares a provider whose secret can be set and reset
 * independently of the providers used by the sign-in journeys.
 */
final class PollsOAuthProviderDirectory extends OAuthProviderDirectory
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
                PollsEnvConstants::OAUTH_GITHUB_CLIENT_ID,
                PollsEnvConstants::OAUTH_GITHUB_CLIENT_SECRET,
            ),
            OAuthProviderPreset::GOOGLE->value => OAuthProviderDescriptor::fromPreset(
                OAuthProviderPreset::GOOGLE,
                'Google',
                PollsEnvConstants::OAUTH_GOOGLE_CLIENT_ID,
                PollsEnvConstants::OAUTH_GOOGLE_CLIENT_SECRET,
            ),
        ]);

        try {
            if (
                !isset(Hilos::$env[EnvConstants::APP_ENV])
                || AppEnv::fromString(Hilos::$env[EnvConstants::APP_ENV]->string()) !== AppEnv::TEST
            ) {
                return $providers;
            }

            $standRecipe = OAuthProviderPreset::GITHUB->config('', '', '');
            $fixture = OAuthProviderDescriptor::fromRecipe(
                new OAuthProviderConfig(
                    key: AuthMethodKey::OAUTH_PREFIX . 'integrations-test',
                    clientId: 'stand-integrations-client',
                    clientSecret: '',
                    authorizeUrl: $standRecipe->authorizeUrl,
                    tokenUrl: $standRecipe->tokenUrl,
                    userInfoUrl: $standRecipe->userInfoUrl,
                    scope: $standRecipe->scope,
                    redirectUri: '',
                    subjectKey: $standRecipe->subjectKey,
                    emailKey: $standRecipe->emailKey,
                    nameKey: $standRecipe->nameKey,
                ),
                'Integrations Test',
            );
            $providers[$fixture->key] = $fixture;
        } catch (EnvException) {
            Logger::warning('Polls Integrations OAuth fixture skipped: test environment or OAuth endpoints could not be read');
        } catch (InvalidArgumentException) {
            Logger::warning('Polls Integrations OAuth fixture skipped: the provider recipe is invalid');
        }

        return $providers;
    }

    /**
     * The env variable carrying the SPA callback when an administrator has entered none.
     *
     * @return string Env variable name
     */
    public static function redirectUriEnvKey(): string
    {
        return PollsEnvConstants::OAUTH_REDIRECT_URI;
    }
}
