<?php

declare(strict_types=1);

namespace Hilos\LLM\Routing;

use Hilos\Core\Exception\LogicException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Environment\Exception\EnvException;
use Hilos\LLM\Exception\LLMConfigurationException;

/**
 * Routing override seam for LLM profiles before credentials are attached.
 *
 * The router resolves a profile from the env-backed catalog, then hands it to the
 * project's override source (if one is set) and after it to the framework's own,
 * {@see FrameworkLlmProfileOverrideSource}; either may return a modified profile.
 * This is the runtime settings-override hook the admin LLM config (HIL-262) plugs
 * into: a project's source owns its own keys, the framework's owns the built-in
 * ones and runs last.
 */
interface LlmProfileOverrideSource
{
    /**
     * Applies runtime routing overrides before the router selects a credential.
     *
     * @param LlmProfile $profile Profile routed from the env-backed catalog
     * @return LlmProfile Profile with any routing changes applied
     * @throws EnvException When a required environment value is unavailable
     * @throws LLMConfigurationException When the provider configuration is invalid
     * @throws LogicException When an override asks the local provider for a remote address
     * @throws SettingException When a setting cannot be read
     */
    public function override(LlmProfile $profile): LlmProfile;
}
