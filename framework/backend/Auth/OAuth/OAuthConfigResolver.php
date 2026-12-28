<?php

declare(strict_types=1);

namespace Hilos\Auth\OAuth;

use Hilos\Constants\EnvConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Collection\OAuthProviders;
use Hilos\Database\View\Item\OAuthProvider;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\InstallationOrigins;
use Hilos\Hilos;

/**
 * OAuthConfigResolver - resolves what an OAuth provider actually runs on (HIL-286).
 *
 * The one place the precedence of an OAuth provider's fields lives: what the administrator
 * entered (the provider's row in hilos_oauth_provider) on top of the env value on top of
 * the recipe's own value. The admin screens read it to show which layer won, and every
 * caller that builds a provider registry reads it to build one, so the screen and the
 * sign-in never disagree about the credentials in force.
 *
 * The address every provider redirects back to has no layers: it is {@see CALLBACK_PATH} on
 * the installation's primary address, the first entry of HILOS_ORIGINS, its port included.
 *
 * The client secret is resolved to its source and its set/not-set state only
 * ({@see resolve()}); the one method that hands its value out builds the configuration
 * the exchange runs on ({@see providerConfig()}), which never travels to a browser.
 * Its value comes only from the provider row or env, never from a recipe.
 *
 * Nothing here is cached. A registry is built from the rows as they are at the moment of
 * the build, so a changed credential is in force on the next sign-in, on every node. The
 * rows themselves the process holds in memory ({@see OAuthProviders}) and receives their
 * changes by synchronization, so reading them costs no query and the answer is still
 * current on every node.
 */
final class OAuthConfigResolver
{
    /** Field name the shared return address resolves under. */
    public const string REDIRECT_URI_FIELD = 'redirect_uri';

    /** Path every provider redirects back to; AUTH_OAUTH_CALLBACK_PATH on the frontend. */
    public const string CALLBACK_PATH = '/auth/callback';

    /**
     * @param ?class-string<OAuthProviderDirectory> $directoryClass Directory to read, or null for the project's own
     */
    public function __construct(private readonly ?string $directoryClass = null)
    {
    }

    /**
     * Resolves the effective value and source of one field of one provider.
     *
     * @param OAuthProviderDescriptor $descriptor Provider the field belongs to
     * @param OAuthConfigField $field Field to resolve
     * @return ResolvedOAuthConfig Effective value and its source (value null for the client secret)
     * @throws DatabaseException When the provider's row cannot be read
     * @throws EnvException When an env value is invalid for its type, or a preset's endpoint base cannot be read
     * @throws LogicException When the collection classes are misconfigured or the descriptor has no recipe
     * @throws InvalidArgumentException When the provider row lookup is given an invalid query
     */
    public function resolve(OAuthProviderDescriptor $descriptor, OAuthConfigField $field): ResolvedOAuthConfig
    {
        return $this->resolveField($descriptor, $field, $this->row($descriptor->key));
    }

    /**
     * Resolves env and recipe layers without reading or changing the stored override.
     *
     * @param OAuthProviderDescriptor $descriptor Provider the field belongs to
     * @param OAuthConfigField $field Field to resolve
     * @return ResolvedOAuthConfig Default value and source, value always null for the client secret
     * @throws DatabaseException Declared by the shared secret-state reader; no row is read here
     * @throws EnvException When env metadata or a value is invalid, or a preset's endpoint base cannot be read
     * @throws LogicException When the descriptor has no recipe
     */
    public function resolveDefault(OAuthProviderDescriptor $descriptor, OAuthConfigField $field): ResolvedOAuthConfig
    {
        return $this->resolveField($descriptor, $field, null);
    }

    /**
     * Whether a provider can sign anybody in: its client id and client secret both resolve non-empty.
     *
     * The same answer {@see providerConfig()} gives by returning a configuration rather than
     * null, asked without resolving the secret's value.
     *
     * @param OAuthProviderDescriptor $descriptor Provider to ask about
     * @return bool True when the client pair is complete
     * @throws DatabaseException When the provider's row cannot be read
     * @throws EnvException When an env value is invalid for its type, or a preset's endpoint base cannot be read
     * @throws LogicException When the collection classes are misconfigured or the descriptor has no recipe
     * @throws InvalidArgumentException When the provider row lookup is given an invalid query
     */
    public function isReady(OAuthProviderDescriptor $descriptor): bool
    {
        return $this->resolve($descriptor, OAuthConfigField::CLIENT_ID)->isSet
            && $this->resolve($descriptor, OAuthConfigField::CLIENT_SECRET)->isSet;
    }

    /**
     * Resolves the shared return address every provider redirects back to.
     *
     * @return ResolvedOAuthConfig Return address on the primary origin, always set and always from env
     * @throws EnvException When HILOS_ORIGINS or APP_ENV cannot be read, or HILOS_ORIGINS is invalid
     */
    public function resolveRedirectUri(): ResolvedOAuthConfig
    {
        return new ResolvedOAuthConfig(self::REDIRECT_URI_FIELD, OAuthConfigSource::ENV, self::redirectUri(), true);
    }

    /**
     * Builds the configuration one provider signs in on, or null when it cannot sign anyone in.
     *
     * A provider whose client id or secret resolves empty is not an error but a provider
     * this installation does not offer, the same on every node (HIL-924): the caller leaves
     * it out, and it is gone from the icon row, the identifier detection and the agent at once.
     *
     * @param OAuthProviderDescriptor $descriptor Provider to build
     * @return ?OAuthProviderConfig Effective configuration, or null when the client pair is incomplete
     * @throws DatabaseException When the provider's row cannot be read
     * @throws EnvException When an env value is invalid for its type, or a preset's endpoint base or HILOS_ORIGINS cannot be read
     * @throws LogicException When the collection classes are misconfigured or the descriptor has no recipe
     * @throws InvalidArgumentException When a row lookup is given an invalid query
     */
    public function providerConfig(OAuthProviderDescriptor $descriptor): ?OAuthProviderConfig
    {
        $row = $this->row($descriptor->key);
        $recipe = $descriptor->recipeConfig();

        [, $clientId] = $this->pick($row?->clientId, $descriptor->envClientIdKey, $recipe->clientId);
        $clientSecret = $row?->readClientSecret() ?? $this->envValue($descriptor->envClientSecretKey);
        if ($clientId === '' || $clientSecret === null || $clientSecret === '') {
            return null;
        }
        [, $scope] = $this->pick($row?->scope, null, $recipe->scope);

        return new OAuthProviderConfig(
            key: $recipe->key,
            clientId: $clientId,
            clientSecret: $clientSecret,
            authorizeUrl: $recipe->authorizeUrl,
            tokenUrl: $recipe->tokenUrl,
            userInfoUrl: $recipe->userInfoUrl,
            scope: $scope,
            redirectUri: self::redirectUri(),
            subjectKey: $recipe->subjectKey,
            emailKey: $recipe->emailKey,
            nameKey: $recipe->nameKey,
        );
    }

    /**
     * Builds the registry of every declared provider that can sign someone in, in directory order.
     *
     * @return OAuthProviderRegistry Providers keyed by provider key, in sign-in order
     * @throws DatabaseException When a provider's row cannot be read
     * @throws EnvException When an env value is invalid for its type, or a preset's endpoint base or HILOS_ORIGINS cannot be read
     * @throws LogicException When the collection classes are misconfigured or a descriptor has no recipe
     * @throws InvalidArgumentException When a row lookup is given an invalid query
     */
    public function registry(): OAuthProviderRegistry
    {
        $providers = [];
        foreach ($this->directoryClass()::all() as $descriptor) {
            $config = $this->providerConfig($descriptor);
            if ($config !== null) {
                $providers[] = new GenericOAuthProvider($config);
            }
        }

        return new OAuthProviderRegistry($providers);
    }

    /**
     * @param OAuthProviderDescriptor $descriptor Provider the field belongs to
     * @param OAuthConfigField $field Field to resolve
     * @param ?OAuthProvider $row Stored layer, or null to resolve only env and recipe
     * @return ResolvedOAuthConfig Winning value and source, value always null for the client secret
     * @throws DatabaseException When the stored secret state cannot be read
     * @throws EnvException When env metadata or a value is invalid, or a preset's endpoint base cannot be read
     * @throws LogicException When the descriptor has no recipe
     */
    private function resolveField(
        OAuthProviderDescriptor $descriptor,
        OAuthConfigField $field,
        ?OAuthProvider $row,
    ): ResolvedOAuthConfig {
        if ($field === OAuthConfigField::CLIENT_SECRET) {
            return $this->secretState($descriptor, $row);
        }

        $recipe = $descriptor->recipeConfig();

        return match ($field) {
            OAuthConfigField::CLIENT_ID => $this->layered(
                $field->value,
                $row?->clientId,
                $descriptor->envClientIdKey,
                $recipe->clientId,
            ),
            OAuthConfigField::SCOPE => $this->layered($field->value, $row?->scope, null, $recipe->scope),
        };
    }

    /**
     * Resolves one non-secret field through the three layers.
     *
     * @param string $field Field name the resolution is reported under
     * @param ?string $stored What the administrator entered, or null for nothing
     * @param EnvConstants|string|null $envKey Env variable backing the field, or null for none
     * @param string $default The recipe's own value
     * @return ResolvedOAuthConfig Effective value and the layer it came from
     * @throws EnvException When the env variable value is invalid for its type
     */
    private function layered(string $field, ?string $stored, EnvConstants|string|null $envKey, string $default): ResolvedOAuthConfig
    {
        [$source, $value] = $this->pick($stored, $envKey, $default);

        return new ResolvedOAuthConfig($field, $source, $value, $value !== '');
    }

    /**
     * Picks the layer a non-secret value comes from, and the value.
     *
     * A stored or env value counts only when it is non-empty: an empty one is a layer
     * that says nothing, and the next one down answers.
     *
     * @param ?string $stored What the administrator entered, or null for nothing
     * @param EnvConstants|string|null $envKey Env variable backing the value, or null for none
     * @param string $default The recipe's own value
     * @return array{0: OAuthConfigSource, 1: string} Winning layer and its value
     * @throws EnvException When the env variable value is invalid for its type
     */
    private function pick(?string $stored, EnvConstants|string|null $envKey, string $default): array
    {
        if ($stored !== null && $stored !== '') {
            return [OAuthConfigSource::DB, $stored];
        }

        $envValue = $this->envValue($envKey);
        if ($envValue !== null) {
            return [OAuthConfigSource::ENV, $envValue];
        }

        return [OAuthConfigSource::DEFAULT, $default];
    }

    /**
     * Builds the return address on the first validated origin in HILOS_ORIGINS.
     *
     * @return string Absolute return address
     * @throws EnvException When HILOS_ORIGINS or APP_ENV cannot be read, or HILOS_ORIGINS is invalid
     */
    private static function redirectUri(): string
    {
        return InstallationOrigins::fromEnv()->primaryOrigin() . self::CALLBACK_PATH;
    }

    /**
     * Reports where the client secret comes from and whether there is one, never its value.
     *
     * @param OAuthProviderDescriptor $descriptor Provider the secret belongs to
     * @param ?OAuthProvider $row The provider's row, or null when it has none
     * @return ResolvedOAuthConfig Source and set/not-set state, value always null
     * @throws DatabaseException When the secret lookup query fails
     * @throws EnvException When the env variable value is invalid for its type
     */
    private function secretState(
        OAuthProviderDescriptor $descriptor,
        ?OAuthProvider $row,
    ): ResolvedOAuthConfig {
        $field = OAuthConfigField::CLIENT_SECRET->value;
        if ($row?->hasClientSecret() === true) {
            return new ResolvedOAuthConfig($field, OAuthConfigSource::DB, null, true);
        }
        if ($this->envValue($descriptor->envClientSecretKey) !== null) {
            return new ResolvedOAuthConfig($field, OAuthConfigSource::ENV, null, true);
        }

        return new ResolvedOAuthConfig($field, OAuthConfigSource::DEFAULT, null, false);
    }

    /**
     * Reads the provider's row, or null when it has none or no framework database is mounted.
     *
     * @param string $providerKey Provider key
     * @return ?OAuthProvider Provider row, or null
     * @throws DatabaseException When the row lookup fails
     * @throws LogicException When the collection classes are misconfigured
     * @throws InvalidArgumentException When the row lookup is given an invalid query
     */
    private function row(string $providerKey): ?OAuthProvider
    {
        if (!Hilos::$db instanceof HilosDbContext) {
            return null;
        }

        return Hilos::$db->oauthProviders[$providerKey] ?? null;
    }

    /**
     * Reads a non-empty env value, or null when the key is absent, unset or empty.
     *
     * @param EnvConstants|string|null $envKey Env variable name, or null for none
     * @return ?string Non-empty env value, or null
     * @throws EnvException When the env variable value is invalid for its type
     */
    private function envValue(EnvConstants|string|null $envKey): ?string
    {
        if ($envKey === null || Hilos::$env === null) {
            return null;
        }

        $value = Hilos::$env[$envKey]->string();

        return $value !== '' ? $value : null;
    }

    /**
     * The directory this resolver reads: the one it was given, or the project's own.
     *
     * @return class-string<OAuthProviderDirectory> Directory class
     */
    private function directoryClass(): string
    {
        return $this->directoryClass ?? Hilos::oauthProviderDirectoryClass();
    }
}
