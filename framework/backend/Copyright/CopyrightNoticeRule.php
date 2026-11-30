<?php

declare(strict_types=1);

namespace Hilos\Copyright;

use Hilos\Database\Settings\Validation\SettingValueRuleInterface;

/** Accepts the three date formats of a copyright mark. */
final class CopyrightNoticeRule implements SettingValueRuleInterface
{
    /**
     * @param mixed $value Value about to be written
     * @return ?string Refusal, or null for an accepted format
     */
    public static function validate(mixed $value): ?string
    {
        return in_array($value, CopyrightSettings::NOTICES, true) ? null : 'Value must be one of: none, year, date';
    }
}
