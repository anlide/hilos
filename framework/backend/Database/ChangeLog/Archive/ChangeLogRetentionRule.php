<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Hilos\Database\Settings\Validation\RawSettingValueRuleInterface;

/** Restricts change log retention to the supported windows. */
final class ChangeLogRetentionRule implements RawSettingValueRuleInterface
{
    private const string REFUSAL = 'Retention must be 0 (forever), 3, 6, 12, 24 or 60 months';

    /**
     * @param mixed $value Retention in months as an integer or a digits-only string
     * @return ?string Refusal text for an unsupported value, or null when accepted
     */
    public static function validate(mixed $value): ?string
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int)$value;
        }

        return in_array($value, ChangeLogRetention::MONTHS, true) ? null : self::REFUSAL;
    }
}
