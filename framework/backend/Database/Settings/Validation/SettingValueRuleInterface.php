<?php

declare(strict_types=1);

namespace Hilos\Database\Settings\Validation;

/**
 * Declares whether a value may be written to a setting key that names this rule.
 *
 * A catalog entry names its rule in SettingsCatalogConstants::CATALOG_ENTRY_RULE.
 * {@see SettingValueRules::normalizeForWrite()} passes the normalized value to the rule by default.
 * The rule supplies the refusal text so every calling path can report the same mistake consistently.
 */
interface SettingValueRuleInterface
{
    /**
     * Checks a value against the rule.
     *
     * @param mixed $value Value about to be written
     * @return ?string Refusal text for the admin, or null when the value is acceptable
     */
    public static function validate(mixed $value): ?string;
}
