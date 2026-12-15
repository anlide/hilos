<?php

declare(strict_types=1);

namespace Hilos\Moderation\Validation;

use Hilos\Database\Settings\Validation\SettingValueRuleInterface;

/** Validates the optional base URL of an OpenAI-compatible service without contacting it. */
final class ModerationExternalUrlRule implements SettingValueRuleInterface
{
    /** Refusal text for an invalid base URL. */
    private const string REFUSAL = 'Value must be empty or an absolute HTTPS URL without user info, query or fragment';

    /**
     * @param mixed $value Value about to be written
     * @return ?string Refusal text for the admin, or null when the value is acceptable
     */
    public static function validate(mixed $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if (!is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return self::REFUSAL;
        }

        $parts = parse_url($value);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || strcasecmp($parts['scheme'], 'https') !== 0) {
            return self::REFUSAL;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return self::REFUSAL;
        }

        return null;
    }
}
