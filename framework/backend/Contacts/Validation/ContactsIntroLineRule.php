<?php

declare(strict_types=1);

namespace Hilos\Contacts\Validation;

use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Database\Settings\Validation\SettingValueRuleInterface;

/**
 * Accepts an empty string or a single-line UTF-8 string up to ContactsSettingsCatalog::MAX_INTRO_LINE_CHARS characters.
 */
final class ContactsIntroLineRule implements SettingValueRuleInterface
{
    private const string CONTROL_CHAR_PATTERN = '/[\x00-\x1F\x7F]/';

    private const string REFUSAL_TYPE = 'Intro line must be text.';
    private const string REFUSAL_UTF8 = 'Intro line must be valid UTF-8 text.';
    private const string REFUSAL_SINGLE_LINE = 'Intro line must be a single line without control characters.';

    /**
     * Checks that the intro line is empty or a single-line string within the character limit.
     *
     * @param mixed $value Value about to be written
     * @return ?string Refusal text for the admin, or null when the value is acceptable
     */
    public static function validate(mixed $value): ?string
    {
        if (!is_string($value)) {
            return self::REFUSAL_TYPE;
        }

        if ($value === '') {
            return null;
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            return self::REFUSAL_UTF8;
        }

        if (preg_match(self::CONTROL_CHAR_PATTERN, $value) === 1) {
            return self::REFUSAL_SINGLE_LINE;
        }

        if (mb_strlen($value, 'UTF-8') > ContactsSettingsCatalog::MAX_INTRO_LINE_CHARS) {
            return 'Intro line must be at most ' . ContactsSettingsCatalog::MAX_INTRO_LINE_CHARS . ' characters.';
        }

        return null;
    }
}
