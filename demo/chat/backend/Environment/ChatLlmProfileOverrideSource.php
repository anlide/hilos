<?php

declare(strict_types=1);

namespace Demo\Chat\Environment;

use Demo\Chat\Constants\ChatLLMConstants;
use Demo\Chat\Database\Settings\ChatSettingsConstants;
use Demo\Chat\Hilos;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Environment\Exception\EnvException;
use Hilos\LLM\Exception\LLMConfigurationException;
use Hilos\LLM\Routing\LlmProfile;
use Hilos\LLM\Routing\LlmProfileOverrideSource;
use Hilos\LLM\Routing\LlmProvider;

/**
 * Applies admin-editable settings on top of the env-resolved chat LLM profiles.
 *
 * The runtime settings-override the router's ADR leaves as a seam: the bot
 * profile becomes authoritative from the CHAT_*_PROVIDER/MODEL/URL/TIMEOUT
 * settings (admin-editable via the settings page), while the analyzer
 * (routing from env) and framework profiles pass through.
 * Provider is taken from the setting, so an admin can switch a role between
 * local and a remote provider. The router attaches the selected provider's
 * credential after the routing overrides.
 * An empty URL setting leaves the address the profile got from env, so an address
 * the environment gives one role (the test stand) reaches that role's agent.
 */
final class ChatLlmProfileOverrideSource implements LlmProfileOverrideSource
{
    /**
     * @param LlmProfile $profile Env-resolved profile to override
     * @return LlmProfile Effective profile with chat settings applied
     * @throws EnvException When a required environment fallback is unavailable
     * @throws LLMConfigurationException When the provider setting names an unknown provider
     * @throws LogicException When the local provider is asked for a remote address
     * @throws SettingException When a profile setting cannot be read
     */
    public function override(LlmProfile $profile): LlmProfile
    {
        return match ($profile->key) {
            ChatLLMConstants::PROFILE_BOT => $this->fromSettings(
                $profile,
                ChatSettingsConstants::CHAT_BOT_PROVIDER,
                ChatSettingsConstants::CHAT_BOT_URL,
                ChatSettingsConstants::CHAT_BOT_MODEL,
                ChatSettingsConstants::CHAT_BOT_TIMEOUT_SEC,
            ),
            default => $profile,
        };
    }

    /**
     * Rebuilds a profile from its role settings, provider-aware.
     *
     * @param LlmProfile $profile Env-resolved profile (source of placement and of the timeout and local URL fallbacks)
     * @param string $providerKey Provider setting key
     * @param string $urlKey Local URL setting key
     * @param string $modelKey Model setting key
     * @param string $timeoutKey Timeout setting key
     * @return LlmProfile Effective profile with settings applied
     * @throws EnvException When an env variable the fallbacks name is missing from the catalog or of the wrong type
     * @throws LLMConfigurationException When the setting names an unknown provider
     * @throws LogicException When the local provider is asked for a remote address
     * @throws SettingException When a profile setting cannot be read
     */
    private function fromSettings(
        LlmProfile $profile,
        string $providerKey,
        string $urlKey,
        string $modelKey,
        string $timeoutKey,
    ): LlmProfile {
        $provider = LlmProvider::fromValue(Hilos::$setting[$providerKey]->string());
        $model = Hilos::$setting[$modelKey]->string();
        $timeout = Hilos::$setting[$timeoutKey]->float();
        $timeout = $timeout > 0.0 ? $timeout : $profile->timeoutSec;

        if ($provider === LlmProvider::LOCAL) {
            $url = Hilos::$setting[$urlKey]->string() ?: $this->localUrlFromEnv($profile);
        } else {
            $url = $provider->remoteUrl();
        }

        return new LlmProfile($profile->key, $provider, $url, $model, null, $timeout, $profile->placement);
    }

    /**
     * The local address env gives a role whose URL setting is empty.
     *
     * A profile env resolved as local already carries the role's own address with
     * the global one behind it. One env resolved to a remote provider carries that
     * provider's endpoint, which a local client cannot talk to, so the global local address
     * stands in — the settings may still switch such a role to local.
     *
     * @param LlmProfile $profile Env-resolved profile
     * @return string Local endpoint base URL as env names it
     * @throws EnvException When LLM_LOCAL_URL is missing from the catalog or of the wrong type
     */
    private function localUrlFromEnv(LlmProfile $profile): string
    {
        return $profile->provider === LlmProvider::LOCAL
            ? $profile->url
            : Hilos::$env[EnvConstants::LLM_LOCAL_URL]->string();
    }
}
