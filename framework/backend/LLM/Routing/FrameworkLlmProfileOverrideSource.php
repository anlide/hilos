<?php

declare(strict_types=1);

namespace Hilos\LLM\Routing;

use Hilos\Constants\EnvConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Settings\Exception\SettingAccessorUnavailableException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\Moderation\ModerationLlmConstants;
use Hilos\Moderation\ModerationSettingsCatalog;

/**
 * Applies the framework settings on top of the env-resolved built-in LLM profiles (HIL-1625).
 *
 * The router runs this source on every resolve, after the project's own override source if the
 * project set one, so for the built-in keys the framework settings have the last word. The two
 * profiles of the common moderator, `hilos.moderation.text` and `hilos.moderation.image`, take
 * their provider, model, local and compatible service addresses, and timeout from the `moderation.text.*` and
 * `moderation.image.*` keys of {@see ModerationSettingsCatalog}; every other key, `default`
 * included, passes through unchanged.
 *
 * Each resolve reads the settings afresh through `Hilos::$setting`. The router attaches the
 * selected provider's credential after this source returns. An empty local URL uses the role's
 * env address, then LLM_LOCAL_URL. An empty compatible service URL uses LLM_EXTERNAL_URL.
 */
final class FrameworkLlmProfileOverrideSource implements LlmProfileOverrideSource
{
    /**
     * @param LlmProfile $profile Profile resolved from the catalog, after any project override
     * @return LlmProfile Effective profile with the framework settings applied to a built-in key
     * @throws EnvException When an env variable the profile falls back to is missing from the catalog or of the wrong type
     * @throws LLMConfigurationException When a setting names an unknown provider
     * @throws LogicException When the local provider is asked for a remote address
     * @throws SettingException When the settings accessor is not initialized or a profile setting cannot be read
     */
    public function override(LlmProfile $profile): LlmProfile
    {
        return match ($profile->key) {
            ModerationLlmConstants::PROFILE_TEXT => $this->fromSettings(
                $profile,
                ModerationSettingsCatalog::TEXT_PROVIDER,
                ModerationSettingsCatalog::TEXT_URL,
                ModerationSettingsCatalog::TEXT_EXTERNAL_URL,
                ModerationSettingsCatalog::TEXT_MODEL,
                ModerationSettingsCatalog::TEXT_TIMEOUT_SEC,
                EnvConstants::HILOS_MODERATION_TEXT_URL,
            ),
            ModerationLlmConstants::PROFILE_IMAGE => $this->fromSettings(
                $profile,
                ModerationSettingsCatalog::IMAGE_PROVIDER,
                ModerationSettingsCatalog::IMAGE_URL,
                ModerationSettingsCatalog::IMAGE_EXTERNAL_URL,
                ModerationSettingsCatalog::IMAGE_MODEL,
                ModerationSettingsCatalog::IMAGE_TIMEOUT_SEC,
                EnvConstants::HILOS_MODERATION_IMAGE_URL,
            ),
            default => $profile,
        };
    }

    /**
     * Rebuilds a built-in profile from its role settings, provider-aware.
     *
     * @param LlmProfile $profile Profile the settings replace (source of the key and placement)
     * @param string $providerKey Provider setting key
     * @param string $urlKey Local URL setting key
     * @param string $externalUrlKey OpenAI-compatible base URL setting key
     * @param string $modelKey Model setting key
     * @param string $timeoutKey Timeout setting key
     * @param EnvConstants $roleUrlEnv Role local URL env key an empty URL setting falls back to
     * @return LlmProfile Effective profile with the settings applied
     * @throws EnvException When an env variable the fallbacks name is missing from the catalog or of the wrong type
     * @throws LLMConfigurationException When the provider setting is unknown
     * @throws LogicException When the local provider is asked for a remote address
     * @throws SettingException When the settings accessor is not initialized or a profile setting cannot be read
     */
    private function fromSettings(
        LlmProfile $profile,
        string $providerKey,
        string $urlKey,
        string $externalUrlKey,
        string $modelKey,
        string $timeoutKey,
        EnvConstants $roleUrlEnv,
    ): LlmProfile {
        $settings = Hilos::$setting
            ?? throw new SettingAccessorUnavailableException('Settings accessor is not initialized');

        $provider = LlmProvider::fromValue($settings[$providerKey]->string());

        if ($provider === LlmProvider::LOCAL) {
            $url = $settings[$urlKey]->string();
            if ($url === '') {
                $url = Hilos::$env->normalizedLlmUrl($roleUrlEnv, EnvConstants::LLM_LOCAL_URL);
            }
        } elseif ($provider === LlmProvider::EXTERNAL) {
            $url = $settings[$externalUrlKey]->string();
            if ($url === '') {
                $url = $provider->remoteUrl();
            }
        } else {
            $url = $provider->remoteUrl();
        }

        return new LlmProfile(
            $profile->key,
            $provider,
            $url,
            $settings[$modelKey]->string(),
            null,
            $settings[$timeoutKey]->float(),
            $profile->placement,
        );
    }
}
