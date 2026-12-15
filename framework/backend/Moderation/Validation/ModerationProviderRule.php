<?php

declare(strict_types=1);

namespace Hilos\Moderation\Validation;

use Hilos\Database\Settings\Validation\SettingValueRuleInterface;
use Hilos\LLM\Routing\LlmProvider;

/**
 * Accepts the exact name of a provider declared by the LLM router.
 *
 * The match is exact: the stored value is read back as the provider name, so a different case or
 * a padded name would be saved and then fail to resolve to a provider when the next check starts.
 */
final class ModerationProviderRule implements SettingValueRuleInterface
{
    /**
     * Checks that the value names a supported LLM provider.
     *
     * @param mixed $value Value about to be written
     * @return ?string Refusal text for the admin, or null when the value is acceptable
     */
    public static function validate(mixed $value): ?string
    {
        if (is_string($value) && LlmProvider::tryFrom($value) !== null) {
            return null;
        }

        return 'Value must be one of: '
            . implode(', ', array_map(static fn (LlmProvider $provider): string => $provider->value, LlmProvider::cases()));
    }
}
