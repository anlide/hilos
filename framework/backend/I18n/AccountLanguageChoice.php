<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Exception\ValidationException;
use Hilos\Hilos;
use Hilos\HilosException;

/** Guards account language and regional locale selection across creation and updates. */
final class AccountLanguageChoice
{
    public const string UNAVAILABLE_REFUSAL = 'Language choice is not available here.';
    public const string LANGUAGE_REFUSAL = 'Choose a language that is switched on.';
    public const string REGION_REFUSAL = 'Choose a region of this language that is switched on.';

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
        if (!Hilos::hasFeature(HilosFeature::I18N)) {
            throw new ValidationException(self::UNAVAILABLE_REFUSAL);
        }
        $language = Hilos::$db->languages->offsetExists($languageId) ? Hilos::$db->languages[$languageId] : null;
        if ($language === null || !$language->enabled) {
            throw new ValidationException(self::LANGUAGE_REFUSAL);
        }
        if ($localeId !== null) {
            $locale = Hilos::$db->locales->offsetExists($localeId) ? Hilos::$db->locales[$localeId] : null;
            if ($locale === null || $locale->languageId !== $languageId || !Hilos::$db->locales->isAvailable($locale)) {
                throw new ValidationException(self::REGION_REFUSAL);
            }
        }
    }
}
