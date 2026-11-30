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
 * One rule for every place a choice is written or taken: the account (`hilos_user`, HIL-2298), a
 * guest's browser session (`hilos_session`, HIL-2299), and the language a registration gives the new
 * account (HIL-2305). The writers refuse with the same words, so a person meets one refusal whichever
 * of them keeps the choice; the registration asks without refusing, because a sign-up is never turned
 * away over its language.
 */
final class LanguageChoiceAvailability
{
    public const string UNAVAILABLE_REFUSAL = 'Language choice is not available here.';
    public const string LANGUAGE_REFUSAL = 'Choose a language that is switched on.';
    public const string REGION_REFUSAL = 'Choose a region of this language that is switched on.';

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
        $refusal = self::refusal($languageId, $localeId);
        if ($refusal !== null) {
            throw new ValidationException($refusal);
        }
    }

    /**
     * Tells whether a choice is offered to people right now, by the rule {@see assertChoosable()} refuses with.
     *
     * For a caller that takes what is available and drops the rest rather than refusing: the landing
     * of a registration gives the new account only a choice the account write will accept.
     *
     * @param int $languageId Stored language ID
     * @param ?int $localeId Stored regional dialect ID, or null when only the language is chosen
     * @return bool True when the choice may be written
     * @throws HilosException On database failure while reading the reference collections
     */
    public static function isChoosable(int $languageId, ?int $localeId): bool
    {
        return self::refusal($languageId, $localeId) === null;
    }

    /**
     * Names the first rule a choice breaks; the order of the checks picks the words a person reads.
     *
     * @param int $languageId Stored language ID
     * @param ?int $localeId Stored regional dialect ID, or null when only the language is chosen
     * @return ?string Refusal text, or null when the choice is offered
     * @throws HilosException On database failure while reading the reference collections
     */
    private static function refusal(int $languageId, ?int $localeId): ?string
    {
        if (!Hilos::hasFeature(HilosFeature::I18N)) {
            return self::UNAVAILABLE_REFUSAL;
        }
        $language = Hilos::$db->languages->offsetExists($languageId) ? Hilos::$db->languages[$languageId] : null;
        if ($language === null || !Hilos::$db->languages->isAvailable($language)) {
            return self::LANGUAGE_REFUSAL;
        }
        if ($localeId !== null) {
            $locale = Hilos::$db->locales->offsetExists($localeId) ? Hilos::$db->locales[$localeId] : null;
            if ($locale === null || $locale->languageId !== $languageId || !Hilos::$db->locales->isAvailable($locale)) {
                return self::REGION_REFUSAL;
            }
        }

        return null;
    }
}
