<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\Core\Exception\ValidationException;
use Hilos\HilosException;

/**
 * Guards account language and regional locale selection across creation and updates.
 *
 * The rule itself is {@see LanguageChoiceAvailability}'s: an account is given only what a tab may
 * choose, and a registration takes only what this guard lets through, so the three never disagree.
 */
final class AccountLanguageChoice
{
    public const string UNAVAILABLE_REFUSAL = LanguageChoiceAvailability::UNAVAILABLE_REFUSAL;
    public const string LANGUAGE_REFUSAL = LanguageChoiceAvailability::LANGUAGE_REFUSAL;
    public const string REGION_REFUSAL = LanguageChoiceAvailability::REGION_REFUSAL;

    /**
     * Asserts that the language and optional locale are available for account selection.
     *
     * @param int $languageId Stored language ID
     * @param ?int $localeId Stored regional dialect ID, or null
     * @throws ValidationException When the language or locale is invalid or switched off, or I18N is not enabled
     * @throws HilosException When a database lookup fails
     */
    public static function assertChoosable(int $languageId, ?int $localeId): void
    {
        LanguageChoiceAvailability::assertChoosable($languageId, $localeId);
    }
}
