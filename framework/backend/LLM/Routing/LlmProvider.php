<?php

declare(strict_types=1);

namespace Hilos\LLM\Routing;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\LLMConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\View\CollectionNotFoundException;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\LLM\Exception\LLMConfigurationException;

/**
 * The provider a resolved LLM profile runs on, from a closed list in code.
 *
 * An explicit dimension of a profile, decoupled from credentials: a profile
 * states its provider directly. Each remote provider speaks one protocol and owns
 * its API key source and default address. A moderation role can supply its own
 * OpenAI-compatible base URL. The local provider takes its address from the role
 * and needs no key.
 */
enum LlmProvider: string
{
    /** A local Ollama at the address of the profile's role. */
    case LOCAL = LLMConstants::PROVIDER_LOCAL;

    /** An OpenAI-compatible service that defaults to the address in LLM_EXTERNAL_URL. */
    case EXTERNAL = LLMConstants::PROVIDER_EXTERNAL;

    /** OpenAI's own API. */
    case OPENAI = LLMConstants::PROVIDER_OPENAI;

    /** Anthropic's own API. */
    case CLAUDE = LLMConstants::PROVIDER_CLAUDE;

    /** @var string OpenAI's own API base URL */
    private const string OPENAI_URL = 'https://api.openai.com';

    /** @var string Anthropic's own API base URL */
    private const string CLAUDE_URL = 'https://api.anthropic.com';

    /** @var string Separator between the stand base URL and the provider's segment under it */
    private const string PATH_SEPARATOR = '/';

    /**
     * Parses a provider string (as read from env or a setting) into an enum case.
     *
     * @param string $value Provider value, e.g. 'local' or 'openai'
     * @return self Matching provider
     * @throws LLMConfigurationException When the value is not a known provider; the message lists the known ones
     */
    public static function fromValue(string $value): self
    {
        return self::tryFrom($value) ?? throw new LLMConfigurationException(
            "Unknown LLM provider '{$value}'; expected one of: "
            . implode(', ', array_map(static fn (self $provider): string => $provider->value, self::cases())),
        );
    }

    /** @return string Display name of this provider */
    public function label(): string
    {
        return match ($this) {
            self::LOCAL => 'Local (Ollama)',
            self::EXTERNAL => 'OpenAI-compatible service',
            self::OPENAI => 'OpenAI',
            self::CLAUDE => 'Claude',
        };
    }

    /**
     * The wire protocol this provider speaks, which decides the chat client built for it.
     *
     * @return LlmProtocol Protocol of this provider
     */
    public function protocol(): LlmProtocol
    {
        return match ($this) {
            self::LOCAL => LlmProtocol::OLLAMA,
            self::EXTERNAL, self::OPENAI => LlmProtocol::OPENAI_CHAT,
            self::CLAUDE => LlmProtocol::CLAUDE_MESSAGES,
        };
    }

    /**
     * The env variable holding this provider's API key.
     *
     * @return ?EnvConstants API key variable of a remote provider, or null for the keyless local one
     */
    public function apiKeyEnv(): ?EnvConstants
    {
        return match ($this) {
            self::LOCAL => null,
            self::EXTERNAL => EnvConstants::LLM_EXTERNAL_API_KEY,
            self::OPENAI => EnvConstants::LLM_OPENAI_API_KEY,
            self::CLAUDE => EnvConstants::LLM_CLAUDE_API_KEY,
        };
    }

    /** @return ?EnvConstants Address variable of a remote provider, or null when the role supplies the address */
    public function remoteUrlEnv(): ?EnvConstants
    {
        return match ($this) {
            self::LOCAL => null,
            self::EXTERNAL => EnvConstants::LLM_EXTERNAL_URL,
            self::OPENAI, self::CLAUDE => EnvConstants::LLM_PROVIDER_ENDPOINT_URL,
        };
    }

    /**
     * The base URL a remote provider is reached at.
     *
     * The external provider is wherever LLM_EXTERNAL_URL points. OpenAI and Claude are on their own
     * addresses, unless LLM_PROVIDER_ENDPOINT_URL is set: then OpenAI is `<base>/openai/v1` and
     * Claude is `<base>/claude`, with a trailing slash on the base forgiven. That base never moves
     * the external provider.
     *
     * @return string Endpoint base URL of this provider
     * @throws EnvException When the provider's address variable is missing from the catalog or of the wrong type
     * @throws LogicException When called on the local provider, whose address belongs to the profile's role
     */
    public function remoteUrl(): string
    {
        $urlEnv = $this->remoteUrlEnv() ?? throw new LogicException('The local LLM provider has no remote address; its role names it');
        $url = Hilos::$env[$urlEnv]->string();

        return match ($this) {
            self::OPENAI => $this->ownOrEndpointUrl($url, self::OPENAI_URL, self::OPENAI->value . '/v1'),
            self::CLAUDE => $this->ownOrEndpointUrl($url, self::CLAUDE_URL, self::CLAUDE->value),
            default => $url,
        };
    }

    /**
     * Reads this remote provider's env API key, refusing an empty one.
     *
     * The env-only path reads the variable belonging to this provider.
     *
     * @param string $profileKey Key of the profile that selected this provider, named in the refusal
     * @return string Non-empty API key
     * @throws EnvException When the key variable is missing from the catalog or of the wrong type
     * @throws LLMConfigurationException When this provider's key variable is empty
     * @throws LogicException When called on the local provider, which takes no key
     */
    public function requireApiKey(string $profileKey): string
    {
        $keyEnv = $this->apiKeyEnv() ?? throw new LogicException('The local LLM provider takes no API key');
        $apiKey = Hilos::$env[$keyEnv]->string();
        if ($apiKey === '') {
            throw new LLMConfigurationException(
                "LLM profile '{$profileKey}' selects provider '{$this->value}', but {$keyEnv->name} is empty",
            );
        }

        return $apiKey;
    }

    /**
     * Reads this provider's stored key afresh when the feature supplies its storage.
     *
     * @return ?string Stored key, or null when no override applies
     * @throws LLMConfigurationException When key storage is unavailable or the stored value is empty
     */
    public function readStoredApiKey(): ?string
    {
        if ($this === self::LOCAL || !Hilos::hasFeature(HilosFeature::MODERATION)) {
            return null;
        }
        if (Hilos::$db === null) {
            throw new LLMConfigurationException('LLM provider key storage is not initialized.');
        }

        try {
            $apiKey = Hilos::$db->llmProviderKeys->readApiKey($this);
        } catch (DatabaseException | CollectionNotFoundException | DbCollectionNotReadableException | ValidationException) {
            throw new LLMConfigurationException("Could not read the stored API key for LLM provider '{$this->value}'.");
        }
        if ($apiKey === '') {
            throw new LLMConfigurationException("The stored API key for LLM provider '{$this->value}' is empty.");
        }

        return $apiKey;
    }

    /**
     * A provider's own address, or its path under LLM_PROVIDER_ENDPOINT_URL when that is set.
     *
     * @param string $endpointUrl Configured shared endpoint base, possibly empty
     * @param string $ownUrl The provider's own base URL
     * @param string $endpointPath The provider path under the configured endpoint base
     * @return string Base URL the client calls
     */
    private function ownOrEndpointUrl(string $endpointUrl, string $ownUrl, string $endpointPath): string
    {
        if ($endpointUrl === '') {
            return $ownUrl;
        }

        return rtrim($endpointUrl, self::PATH_SEPARATOR) . self::PATH_SEPARATOR . $endpointPath;
    }
}
