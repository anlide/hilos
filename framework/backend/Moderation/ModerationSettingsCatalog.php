<?php

declare(strict_types=1);

namespace Hilos\Moderation;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\LLMConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\Settings\Validation\PositiveIntegerRule;
use Hilos\Database\Settings\Validation\SettingValueRuleInterface;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\LLM\Routing\LlmProvider;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Moderation\Validation\ModerationExternalUrlRule;
use Hilos\Moderation\Validation\ModerationModelRule;
use Hilos\Moderation\Validation\ModerationProviderRule;
use Hilos\Moderation\Validation\ModerationTimeoutRule;
use Hilos\Moderation\Validation\ModerationUrlRule;

/**
 * The framework settings-catalog fragment for the common moderator: the provider, model, local
 * and compatible service addresses and request timeout of its two LLM profiles, and the total
 * timeout of a check.
 *
 * The text and image roles own separate keys. Like {@see LogSettingsCatalog}, this catalog uses
 * environment defaults and lets a saved row override its key for every node of the cluster.
 * The provider default retains the exact value from the environment, including an unknown name.
 *
 * An empty URL keeps the address from the environment. The router reads the selected provider's
 * credentials separately from these settings.
 *
 * The fragment is part of every settings catalog the way the delivery-window fragment is: the
 * accessor folds it in under the project's own catalog.
 */
final class ModerationSettingsCatalog implements CatalogProviderInterface
{
    /** Provider of the text profile. */
    public const string TEXT_PROVIDER = 'moderation.text.provider';

    /** Model the text profile asks on its selected provider. */
    public const string TEXT_MODEL = 'moderation.text.model';

    /** Local address of the text profile; empty keeps the address its environment resolved. */
    public const string TEXT_URL = 'moderation.text.url';

    /** OpenAI-compatible base URL of the text profile; empty uses LLM_EXTERNAL_URL. */
    public const string TEXT_EXTERNAL_URL = 'moderation.text.external_url';

    /** Seconds one request of the text profile may take. */
    public const string TEXT_TIMEOUT_SEC = 'moderation.text.timeout_sec';

    /** Provider of the image profile. */
    public const string IMAGE_PROVIDER = 'moderation.image.provider';

    /** Vision model the image profile asks on its selected provider. */
    public const string IMAGE_MODEL = 'moderation.image.model';

    /** Local address of the image profile; empty keeps the address its environment resolved. */
    public const string IMAGE_URL = 'moderation.image.url';

    /** OpenAI-compatible base URL of the image profile; empty uses LLM_EXTERNAL_URL. */
    public const string IMAGE_EXTERNAL_URL = 'moderation.image.external_url';

    /** Seconds one request of the image profile may take. */
    public const string IMAGE_TIMEOUT_SEC = 'moderation.image.timeout_sec';

    /** Seconds one whole check may take before its answer is unavailable. */
    public const string CHECK_TIMEOUT_SEC = 'moderation.check_timeout_sec';

    /** Seconds a whole check may take when no row says otherwise. */
    public const int DEFAULT_CHECK_TIMEOUT_SEC = 90;

    /**
     * Builds the moderation settings entries with their defaults and write rules.
     *
     * @return array<string, array<string, mixed>> Catalog keyed by setting key
     */
    public static function getCatalog(): array
    {
        $providerMetadata = [
            SettingsCatalogConstants::CATALOG_ENTRY_VALUE_OPTIONS => array_map(
                static fn (LlmProvider $provider): array => [
                    SettingsCatalogConstants::VALUE_OPTION_VALUE => $provider->value,
                    SettingsCatalogConstants::VALUE_OPTION_LABEL => $provider->label(),
                ],
                LlmProvider::cases(),
            ),
        ];

        return [
            self::TEXT_PROVIDER => self::entry(
                SettingsCatalogConstants::TYPE_STRING,
                self::envString(EnvConstants::HILOS_MODERATION_TEXT_PROVIDER, LLMConstants::PROVIDER_LOCAL),
                ModerationProviderRule::class,
            ) + $providerMetadata,
            self::TEXT_MODEL => self::entry(
                SettingsCatalogConstants::TYPE_STRING,
                self::envString(EnvConstants::HILOS_MODERATION_TEXT_MODEL, ModerationLlmConstants::DEFAULT_TEXT_MODEL),
                ModerationModelRule::class,
            ),
            self::TEXT_URL => self::entry(
                SettingsCatalogConstants::TYPE_STRING,
                self::envString(EnvConstants::HILOS_MODERATION_TEXT_URL, ''),
                ModerationUrlRule::class,
            ),
            self::TEXT_EXTERNAL_URL => self::entry(SettingsCatalogConstants::TYPE_STRING, '', ModerationExternalUrlRule::class),
            self::TEXT_TIMEOUT_SEC => self::entry(
                SettingsCatalogConstants::TYPE_FLOAT,
                self::envFloat(EnvConstants::HILOS_MODERATION_TEXT_TIMEOUT_SEC, LLMConstants::DEFAULT_TIMEOUT_SEC),
                ModerationTimeoutRule::class,
            ),
            self::IMAGE_PROVIDER => self::entry(
                SettingsCatalogConstants::TYPE_STRING,
                self::envString(EnvConstants::HILOS_MODERATION_IMAGE_PROVIDER, LLMConstants::PROVIDER_LOCAL),
                ModerationProviderRule::class,
            ) + $providerMetadata,
            self::IMAGE_MODEL => self::entry(
                SettingsCatalogConstants::TYPE_STRING,
                self::envString(EnvConstants::HILOS_MODERATION_IMAGE_MODEL, ModerationLlmConstants::DEFAULT_IMAGE_MODEL),
                ModerationModelRule::class,
            ),
            self::IMAGE_URL => self::entry(
                SettingsCatalogConstants::TYPE_STRING,
                self::envString(EnvConstants::HILOS_MODERATION_IMAGE_URL, ''),
                ModerationUrlRule::class,
            ),
            self::IMAGE_EXTERNAL_URL => self::entry(SettingsCatalogConstants::TYPE_STRING, '', ModerationExternalUrlRule::class),
            self::IMAGE_TIMEOUT_SEC => self::entry(
                SettingsCatalogConstants::TYPE_FLOAT,
                self::envFloat(EnvConstants::HILOS_MODERATION_IMAGE_TIMEOUT_SEC, LLMConstants::DEFAULT_TIMEOUT_SEC),
                ModerationTimeoutRule::class,
            ),
            self::CHECK_TIMEOUT_SEC => self::entry(
                SettingsCatalogConstants::TYPE_INTEGER,
                self::DEFAULT_CHECK_TIMEOUT_SEC,
                PositiveIntegerRule::class,
            ),
        ];
    }

    /**
     * Builds one catalog entry, open to an admin view mode viewer.
     *
     * @param string $type Setting type
     * @param string|int|float $default Default value
     * @param class-string<SettingValueRuleInterface> $rule Rule a written value must pass
     * @return array<string, mixed> Catalog entry
     */
    private static function entry(string $type, string|int|float $default, string $rule): array
    {
        return [
            SettingsCatalogConstants::CATALOG_ENTRY_TYPE => $type,
            SettingsCatalogConstants::CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true,
            SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => $default,
            SettingsCatalogConstants::CATALOG_ENTRY_RULE => $rule,
        ];
    }

    /**
     * Reads a textual default from the environment.
     *
     * A project whose environment catalog does not carry the key at all falls back to the literal:
     * the fragment has to describe a complete key even where the environment says nothing.
     *
     * @param EnvConstants $key Environment variable backing this setting
     * @param string $fallback Value to use when the environment cannot answer
     * @return string Default value for the catalog entry
     */
    private static function envString(EnvConstants $key, string $fallback): string
    {
        $env = Hilos::$env;
        if ($env === null) {
            return $fallback;
        }

        try {
            return $env[$key]->string();
        } catch (EnvException) {
            return $fallback;
        }
    }

    /**
     * Reads a numeric default from the environment.
     *
     * @param EnvConstants $key Environment variable backing this setting
     * @param float $fallback Value to use when the environment cannot answer
     * @return float Default value for the catalog entry
     */
    private static function envFloat(EnvConstants $key, float $fallback): float
    {
        $env = Hilos::$env;
        if ($env === null) {
            return $fallback;
        }

        try {
            return $env[$key]->float();
        } catch (EnvException) {
            return $fallback;
        }
    }
}
