<?php

declare(strict_types=1);

namespace Hilos\LLM\Routing;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\LLMConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\LLM\ClientFactory;
use Hilos\LLM\Contract\AsyncChatLLMInterface;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\Moderation\ModerationLlmConstants;
use Hilos\Moderation\ModerationSettingsCatalog;

/**
 * Resolves named LLM profiles and builds chat clients for them.
 *
 * The single policy layer above {@see ClientFactory}: it turns a profile key
 * into an immutable {@see LlmProfile} (provider explicit, resolved from the
 * env-backed catalog plus the runtime overrides), then builds the async chat
 * client for it. Replaces the global LLM_CHAT_PROVIDER switch read at multiple
 * call sites; that switch is now the `default` profile's provider env.
 *
 * The catalog it resolves from is the framework's {@see LlmProfileCatalogStub}
 * with the project's own catalog on top, so the built-in keys are declared in
 * every project. The overrides come in two layers: the project's optional source
 * first, then {@see FrameworkLlmProfileOverrideSource}, which the router always
 * applies, so the framework settings of a built-in key have the last word.
 */
class LlmRouter
{
    /** @var class-string<CatalogProviderInterface> Profile catalog provider class */
    private string $catalogClass;

    private ?LlmProfileOverrideSource $overrides;

    private FrameworkLlmProfileOverrideSource $frameworkOverrides;

    /**
     * @param class-string<CatalogProviderInterface> $catalogClass Project profile catalog provider class,
     *   folded over the framework catalog
     * @param ?LlmProfileOverrideSource $overrides Project runtime override source, or null when the
     *   project overrides nothing; the framework override runs either way
     */
    public function __construct(
        string $catalogClass = LlmProfileCatalogStub::class,
        ?LlmProfileOverrideSource $overrides = null,
    ) {
        $this->catalogClass = $catalogClass;
        $this->overrides = $overrides;
        $this->frameworkOverrides = new FrameworkLlmProfileOverrideSource();
    }

    /**
     * Exposes the profile catalog: keys plus each entry's env-variable map.
     *
     * The single source of catalog knowledge for callers that need to enumerate
     * profiles or read an entry's env-variable names (e.g. the `llm:ping` CLI),
     * so no code re-reads the catalog provider class directly. The framework
     * profiles lie under the project's own, so a project catalog that declares
     * only its keys still resolves the built-in ones, and an entry the project
     * declares under a built-in key replaces it.
     *
     * @return array<string, array<string, mixed>> Profiles keyed by profile key
     */
    public function catalog(): array
    {
        return array_replace(LlmProfileCatalogStub::getCatalog(), ($this->catalogClass)::getCatalog());
    }

    /**
     * Resolves a profile key to its effective profile, applying the overrides.
     *
     * A saved moderation provider can supply the base provider when the role env names an unknown one.
     * The project override still runs before the framework override, which reads its settings afresh.
     * The selected provider's credential is read after both overrides.
     *
     * @param string $profileKey Profile key, e.g. 'default'
     * @return LlmProfile Effective profile (base plus the runtime overrides)
     * @throws LLMConfigurationException When the key is not declared, the provider
     *   is invalid, or the selected provider's API key cannot be resolved
     * @throws LogicException When a remote provider is wired to the local address or key path
     * @throws EnvException When an env variable the profile names is missing, outside
     *   the catalog, or of the wrong type
     * @throws SettingException When a profile override cannot read its setting
     * @throws DatabaseException When the persisted provider lookup fails
     * @throws InvalidArgumentException When a setting object has the wrong collection type
     */
    public function resolve(string $profileKey): LlmProfile
    {
        $entry = $this->profileEntry($profileKey);
        $providerEnv = $entry[LlmProfileCatalogConstants::PROVIDER_ENV];
        $envProvider = Hilos::$env[$providerEnv]->string();
        $provider = LlmProvider::tryFrom($envProvider)
            ?? LlmProvider::fromValue($this->savedModerationProvider($profileKey, $providerEnv) ?? $envProvider);
        $base = $this->profileFromEnv($profileKey, $entry, $provider);
        $profile = $this->frameworkOverrides->override($this->overrides?->override($base) ?? $base);

        return $this->withApiKey($profile, effective: true);
    }

    /**
     * Resolves a profile key to its env-backed profile, before any override.
     *
     * Includes the env credential of the selected provider for operator diagnostics.
     *
     * @param string $profileKey Profile key, e.g. 'default'
     * @return LlmProfile Env-backed profile, before any runtime override
     * @throws LLMConfigurationException When the key is not declared, the provider
     *   is invalid, or a remote provider is selected without its own API key
     * @throws LogicException When a remote provider is wired to the local address or key path
     * @throws EnvException When an env variable the profile names is missing, outside
     *   the catalog, or of the wrong type
     */
    public function resolveBase(string $profileKey): LlmProfile
    {
        $entry = $this->profileEntry($profileKey);
        $provider = LlmProvider::fromValue(Hilos::$env[$entry[LlmProfileCatalogConstants::PROVIDER_ENV]]->string());

        return $this->withApiKey($this->profileFromEnv($profileKey, $entry, $provider), effective: false);
    }

    /**
     * Builds a chat client whose calls are journaled under the resolved profile and provider.
     *
     * @param string $profileKey Profile key, e.g. 'default'
     * @return AsyncChatLLMInterface Async chat client configured for the profile
     * @throws LLMConfigurationException When the profile cannot be resolved, a remote API key is missing,
     *   or the Claude base URL is invalid
     * @throws LogicException When a remote provider is wired to the local address or key path
     * @throws EnvException When an env variable the profile names is missing, outside
     *   the catalog, or of the wrong type
     * @throws SettingException When a profile override cannot read its setting
     * @throws DatabaseException When the persisted provider lookup fails
     * @throws InvalidArgumentException When a setting object has the wrong collection type
     */
    public function chatClientFor(string $profileKey): AsyncChatLLMInterface
    {
        return ClientFactory::createChatClientForProfile($this->resolve($profileKey));
    }

    /**
     * @param string $profileKey Profile key in the catalog
     * @return array<string, mixed> Profile catalog entry
     * @throws LLMConfigurationException When the profile key is unknown
     */
    private function profileEntry(string $profileKey): array
    {
        $catalog = $this->catalog();
        if (!array_key_exists($profileKey, $catalog)) {
            throw new LLMConfigurationException("LLM profile '{$profileKey}' is not declared in the catalog");
        }

        return $catalog[$profileKey];
    }

    /**
     * Recovers a built-in role's provider from a persisted setting. A catalog default alone leaves the env refusal in place.
     *
     * @param string $profileKey Profile that selects the provider
     * @param EnvConstants|string $providerEnv Catalog variable that names the unknown provider
     * @return ?string Saved role setting, or null when the env refusal should stand
     * @throws DatabaseException When the persisted provider lookup fails
     * @throws InvalidArgumentException When a setting object has the wrong collection type
     * @throws LogicException When the settings collection is misconfigured
     * @throws SettingException When the typed reader rejects the provider setting
     */
    private function savedModerationProvider(string $profileKey, EnvConstants|string $providerEnv): ?string
    {
        $providerEnvName = $providerEnv instanceof EnvConstants ? $providerEnv->name : $providerEnv;
        $settingKey = match (true) {
            $profileKey === ModerationLlmConstants::PROFILE_TEXT && $providerEnvName === EnvConstants::HILOS_MODERATION_TEXT_PROVIDER->name
                => ModerationSettingsCatalog::TEXT_PROVIDER,
            $profileKey === ModerationLlmConstants::PROFILE_IMAGE && $providerEnvName === EnvConstants::HILOS_MODERATION_IMAGE_PROVIDER->name
                => ModerationSettingsCatalog::IMAGE_PROVIDER,
            default => null,
        };

        if ($settingKey === null || Hilos::$setting === null || !(Hilos::$db instanceof HilosDbContext)
            || !isset(Hilos::$db->settings[$settingKey]) || Hilos::$db->settings[$settingKey]->value === null) {
            return null;
        }

        return Hilos::$setting[$settingKey]->string();
    }

    /**
     * Builds the routing inputs shared by env-only resolution and runtime overrides.
     *
     * @param string $profileKey Profile key in the catalog
     * @param array<string, mixed> $entry Profile catalog entry
     * @param LlmProvider $provider Provider to use when reading the catalog entry
     * @return LlmProfile Profile before any credential is attached
     * @throws LogicException When the local provider is asked for a remote address
     * @throws EnvException When a profile environment variable cannot be read
     */
    private function profileFromEnv(string $profileKey, array $entry, LlmProvider $provider): LlmProfile
    {
        if ($provider === LlmProvider::LOCAL) {
            $url = Hilos::$env->normalizedLlmUrl(
                $entry[LlmProfileCatalogConstants::LOCAL_URL_ENV],
                $entry[LlmProfileCatalogConstants::LOCAL_URL_FALLBACK_ENV] ?? null,
            );
            $model = Hilos::$env[$entry[LlmProfileCatalogConstants::LOCAL_MODEL_ENV]]->string();
        } else {
            $url = $provider->remoteUrl();
            $model = Hilos::$env[$entry[LlmProfileCatalogConstants::EXTERNAL_MODEL_ENV]]->string();
        }

        $timeoutEnv = $entry[LlmProfileCatalogConstants::TIMEOUT_ENV] ?? null;
        $timeoutSec = $timeoutEnv !== null
            ? Hilos::$env[$timeoutEnv]->float()
            : LLMConstants::DEFAULT_TIMEOUT_SEC;

        return new LlmProfile(
            $profileKey,
            $provider,
            $url,
            $model,
            null,
            $timeoutSec,
            $entry[LlmProfileCatalogConstants::PLACEMENT] ?? null,
        );
    }

    /**
     * Attaches the selected provider's key and its provenance in one resolution.
     *
     * @param LlmProfile $profile Routed profile
     * @param bool $effective Whether stored overrides apply
     * @return LlmProfile Profile ready for client construction
     * @throws LLMConfigurationException When the selected provider's key cannot be resolved
     * @throws EnvException When the selected provider's key variable cannot be read
     * @throws LogicException When the local provider is asked for a key
     */
    private function withApiKey(LlmProfile $profile, bool $effective): LlmProfile
    {
        if ($profile->provider === LlmProvider::LOCAL) {
            return $profile;
        }

        $storedKey = $effective ? $profile->provider->readStoredApiKey() : null;

        return new LlmProfile(
            $profile->key,
            $profile->provider,
            $profile->url,
            $profile->model,
            $storedKey ?? $profile->provider->requireApiKey($profile->key),
            $profile->timeoutSec,
            $profile->placement,
            $storedKey !== null ? LlmApiKeySource::DATABASE : LlmApiKeySource::ENV,
        );
    }
}
