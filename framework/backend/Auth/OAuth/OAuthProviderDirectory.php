<?php

declare(strict_types=1);

namespace Hilos\Auth\OAuth;

use Hilos\Auth\AuthMethodKey;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Utils\Logger;

/**
 * OAuthProviderDirectory - the code-side catalog of a project's OAuth providers (HIL-286).
 *
 * Maps a provider key to its {@see OAuthProviderDescriptor}. The framework ships this
 * empty base (no providers); a project points {@see Hilos::OAUTH_PROVIDER_DIRECTORY} at
 * its own subclass and declares providers by overriding {@see providers()} with
 * `array_replace(parent::providers(), [...])`.
 *
 * The directory is the one place that declares the set, and its order is the order of
 * the sign-in icons: {@see OAuthConfigResolver::registry()} keeps it, the registry hands
 * its keys back as configured and the surface draws them in that order. The admin
 * screens are built from the same list, so a provider the directory does not name can
 * be neither configured nor signed in with.
 */
abstract class OAuthProviderDirectory
{
    /**
     * The provider descriptors keyed by provider key, in sign-in order.
     *
     * A project overrides this and merges its own entries onto the parent's:
     *
     * ```php
     * protected static function providers(): array
     * {
     *     return array_replace(parent::providers(), [
     *         OAuthProviderPreset::GITHUB->value => OAuthProviderDescriptor::fromPreset(OAuthProviderPreset::GITHUB, 'GitHub'),
     *     ]);
     * }
     * ```
     *
     * @return array<string, OAuthProviderDescriptor> Descriptors keyed by provider key
     */
    protected static function providers(): array
    {
        return [];
    }

    /**
     * The env variable carrying the shared return address when the administrator has not entered one.
     *
     * The return address is one for the whole application, not one per provider, so it is
     * declared here rather than on a descriptor. Null means the project reads it from
     * nowhere but the admin setting.
     *
     * @return EnvConstants|string|null Env variable name, or null for none
     */
    public static function redirectUriEnvKey(): EnvConstants|string|null
    {
        return null;
    }

    /**
     * Returns every declared provider descriptor keyed by its own key, in sign-in order.
     *
     * Keyed by the descriptor rather than by the map it came from, so a key typed twice in
     * a project's map cannot name a provider other than the one it holds.
     *
     * @return array<string, OAuthProviderDescriptor> Descriptors keyed by provider key
     */
    public static function all(): array
    {
        $providers = [];
        foreach (static::providers() as $descriptor) {
            $providers[$descriptor->key] = $descriptor;
        }

        return $providers;
    }

    /**
     * Returns one provider descriptor by key, or null when the project does not declare it.
     *
     * @param string $key Provider key, e.g. 'oauth:github'
     * @return ?OAuthProviderDescriptor Descriptor, or null when unknown
     */
    public static function get(string $key): ?OAuthProviderDescriptor
    {
        return static::all()[$key] ?? null;
    }

    /**
     * Returns a declared provider by its exact name, or null when unknown.
     *
     * @param string $name Provider name without the OAuth key prefix
     * @return ?OAuthProviderDescriptor Descriptor, or null when unknown
     */
    public static function getByName(string $name): ?OAuthProviderDescriptor
    {
        if ($name === '') {
            return null;
        }

        return static::get(AuthMethodKey::OAUTH_PREFIX . $name);
    }

    /**
     * Appends the provider used by Integrations tests to exercise secret set and reset.
     *
     * @param array<string, OAuthProviderDescriptor> $providers Project providers in sign-in order
     * @return array<string, OAuthProviderDescriptor> Providers including the fixture under APP_ENV=test
     */
    protected static function withIntegrationsTestProvider(array $providers): array
    {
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
            Logger::warning('Integrations OAuth fixture skipped: test environment or OAuth endpoints could not be read');
        } catch (InvalidArgumentException) {
            Logger::warning('Integrations OAuth fixture skipped: the provider recipe is invalid');
        }

        return $providers;
    }
}
