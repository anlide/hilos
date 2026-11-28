<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Hilos;
use Hilos\HilosException;

/**
 * Decides whether a person may choose a language and, optionally, a region of it.
 *
 * One check for both places a choice is written: the account (`hilos_user`, HIL-2298) and a guest's
 * browser session (`hilos_session`, HIL-2299). Both refuse with the same words, so a person meets one
 * refusal whichever of the two keeps the choice.
 */
final class LanguageChoiceAvailability
{
    /**
     * Refuses a choice that is not offered to people right now.
     *
     * The project must have I18N; the language must exist and be switched on; a region, when given,
     * must exist, belong to that language and be available — itself, its language and its country,
     * if it has one, all switched on.
     *
     * @param int $languageId Stored language ID
     * @param ?int $localeId Stored regional dialect ID, or null when only the language is chosen
     * @throws ValidationException When I18N is off, or the language or the region is missing or switched off
     * @throws HilosException On database failure while reading the reference collections
     */
    public static function assertChoosable(int $languageId, ?int $localeId): void
    {
        if (!Hilos::hasFeature(HilosFeature::I18N)) {
            throw new ValidationException('Language choice is not available here.');
        }
        $language = Hilos::$db->languages->offsetExists($languageId) ? Hilos::$db->languages[$languageId] : null;
        if ($language === null || !$language->enabled) {
            throw new ValidationException('Choose a language that is switched on.');
        }
        if ($localeId !== null) {
            $locale = Hilos::$db->locales->offsetExists($localeId) ? Hilos::$db->locales[$localeId] : null;
            if ($locale === null || $locale->languageId !== $languageId || !Hilos::$db->locales->isAvailable($locale)) {
                throw new ValidationException('Choose a region of this language that is switched on.');
            }
        }
    }
}
