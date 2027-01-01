<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Group\DTO\TranslatedGroupEdition;
use Hilos\Core\Group\DTO\TranslatedGroupSignalData;
use Hilos\Database\Actions\Collection\LanguagesActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Exception\View\CollectionNotFoundException;
use Hilos\Database\Object\Collection\Languages as ObjectLanguages;
use Hilos\Database\View\Item\Language;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\AvailableLanguagesComposition;
use Hilos\I18n\DefaultLanguage;
use Hilos\I18n\DTO\AvailableLanguageRow;
use Hilos\I18n\DTO\AvailableLanguagesSignalData;
use Hilos\I18n\DTO\AvailableLocaleRow;
use Hilos\I18n\DTO\LanguageCardSummary;
use Hilos\I18n\DTO\LanguageOverviewTally;
use Hilos\I18n\Translation\TabTranslations;
use Hilos\I18n\Translation\TranslationPair;

/**
 * Languages support code strings and primary-id integers as offsets.
 *
 * @extends DbCollection<Language, ObjectLanguages>
 * @property-read LanguagesActions $actions
 * @method ObjectLanguages|null getObjectCollection()
 * @method Language|null first()
 * @method Language|null last()
 */
class Languages extends DbCollection
{
    public const string DB_ITEM_CLASS = Language::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectLanguages::class;

    /**
     * @return LanguageOverviewTally Counts over the full reference and the current default row's name
     * @throws DatabaseException When reading the reference fails
     * @throws ItemNotFoundException When the required default language row is missing
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws LogicException When collection classes are not configured
     * @throws EnvException When the default language environment key is absent
     * @throws EnvInvalidValueException When the configured default code is unknown
     */
    public function overviewTally(): LanguageOverviewTally
    {
        $enabledCount = 0;
        $totalCount = 0;
        foreach ($this->getIterator() as $language) {
            ++$totalCount;
            if ($language->enabled) {
                ++$enabledCount;
            }
        }
        $defaultLanguageCode = DefaultLanguage::code();

        return new LanguageOverviewTally(
            $enabledCount,
            $totalCount,
            $defaultLanguageCode,
            $this[$defaultLanguageCode]->nativeName,
        );
    }

    /**
     * @param Language $language Stored language
     * @return bool Whether the language is switched on and offered to people
     * @throws HilosException When the stored language cannot be read
     */
    public function isAvailable(Language $language): bool
    {
        return $language->enabled;
    }

    /**
     * @return ?int Primary id of the configured default language, or null before its row is created
     * @throws DatabaseException When the language cannot be read
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws ItemNotFoundException When the language disappears during lookup
     * @throws EnvException When the default language setting is absent
     * @throws EnvInvalidValueException When its configured code is unknown
     */
    public function defaultLanguageId(): ?int
    {
        $code = DefaultLanguage::code();

        return isset($this[$code]) ? $this[$code]->id : null;
    }

    /**
     * Projects the complete catalog held by the i18n library.
     *
     * @param ?TabTranslations $reader Translation context of the recipient's tab, or null for the default language
     * @return AvailableLanguagesSignalData Available languages with their available locales, countries named for the reader
     * @throws DatabaseException When the reference cannot be read
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws LogicException When collection classes are not configured
     * @throws CollectionNotFoundException When a reference collection is missing
     * @throws DbCollectionNotReadableException When a reference collection is unreadable
     * @throws ItemNotFoundException When a locale's required country is missing
     * @throws EnvException When the default language setting is absent
     * @throws EnvInvalidValueException When its configured code is unknown
     * @throws HilosException When a language or a locale's relations cannot be read
     */
    public function available(?TabTranslations $reader): AvailableLanguagesSignalData
    {
        $composition = $this->composition();

        return $composition->labeled($composition->countryLabels(Hilos::$db->countries->namesForReader($reader)));
    }

    /**
     * Writes the list for every pair a tab may stand on: each language alone and each of its regional locales,
     * switched off ones included, because a tab keeps its pair until its language is reassessed. Each pair reads
     * what {@see self::available()} gives the tab holding it.
     *
     * @return TranslatedGroupSignalData Distinct lists, the one for a reader without a language among them
     * @throws DatabaseException When the reference cannot be read
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws InvalidFormatException When a reader pair or an edition is inconsistent
     * @throws LogicException When collection classes are not configured
     * @throws CollectionNotFoundException When a reference collection is missing
     * @throws DbCollectionNotReadableException When a reference collection is unreadable
     * @throws ItemNotFoundException When a locale's required country is missing
     * @throws EnvException When the default language setting is absent
     * @throws EnvInvalidValueException When its configured code is unknown
     * @throws HilosException When a language or a locale's relations cannot be read
     */
    public function availableByReaders(): TranslatedGroupSignalData
    {
        $pairs = [new TranslationPair(null, null)];
        foreach ($this->getIterator() as $language) {
            $pairs[] = new TranslationPair($language->id, null);
        }
        foreach (Hilos::$db->locales as $locale) {
            if (TabTranslations::variantLocale($locale->languageId, $locale->id) !== null) {
                $pairs[] = new TranslationPair($locale->languageId, $locale->id);
            }
        }

        $composition = $this->composition();
        $names = Hilos::$db->countryNames->variants();
        $defaultLanguageId = $this->defaultLanguageId();
        $labels = [];
        $readers = [];
        foreach ($pairs as $pair) {
            // No tab gets a translation context before the default language row exists, so no pair has names either.
            $pairLabels = $composition->countryLabels($defaultLanguageId === null
                ? []
                : $names->select($pair->languageId ?? $defaultLanguageId, $pair->variantLocaleId));
            $content = serialize($pairLabels);
            $labels[$content] = $pairLabels;
            $readers[$content][] = $pair;
        }

        $editions = [];
        foreach ($readers as $content => $sameReaders) {
            $editions[] = new TranslatedGroupEdition($sameReaders, $composition->labeled($labels[$content]));
        }

        return new TranslatedGroupSignalData($editions);
    }

    /**
     * @param int $languageId Language primary id
     * @return LanguageCardSummary Current read-only card facts
     * @throws DatabaseException When a language or dependent row query fails
     * @throws InvalidArgumentException When the language no longer exists
     * @throws LogicException When collection classes are not configured
     * @throws EnvException When the default language setting is absent
     * @throws EnvInvalidValueException When its configured code is unknown
     */
    public function cardSummary(int $languageId): LanguageCardSummary
    {
        return $this->objectCollection->cardSummary($languageId);
    }

    /**
     * @param mixed $offset Language code or primary id
     * @return bool Whether the language exists
     * @throws DatabaseException When the lookup fails
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     */
    public function offsetExists(mixed $offset): bool
    {
        if (is_string($offset)) {
            $object = $this->objectCollection->findByCode($offset);
            return $this->getItemForKey($object?->id) !== null;
        }
        if (!is_int($offset)) {
            return false;
        }

        return $this->getItemForKey($offset) !== null;
    }

    /**
     * @param mixed $offset Language code or primary id of a row the caller requires
     * @return Language Language at the code or id
     * @throws ItemNotFoundException When no language holds the code or id, `null` or another unsupported offset included
     * @throws DatabaseException When the lookup fails
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     */
    public function offsetGet(mixed $offset): Language
    {
        if (is_string($offset)) {
            $object = $this->objectCollection->findByCode($offset);
            return $this->getItemForKey($object?->id) ?? throw new ItemNotFoundException(static::class, $offset);
        }
        if (!is_int($offset)) {
            throw new ItemNotFoundException(static::class, $offset);
        }

        /** @var Language $language */
        $language = parent::offsetGet($offset);
        return $language;
    }

    /**
     * @return AvailableLanguagesComposition What is on offer, before any reader's country names
     * @throws DatabaseException When the reference cannot be read
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws LogicException When collection classes are not configured
     * @throws CollectionNotFoundException When a reference collection is missing
     * @throws DbCollectionNotReadableException When a reference collection is unreadable
     * @throws ItemNotFoundException When a locale's required country is missing
     * @throws HilosException When a language or a locale's relations cannot be read
     */
    private function composition(): AvailableLanguagesComposition
    {
        $localesByLanguage = [];
        $countryCodes = [];
        foreach (Hilos::$db->locales as $locale) {
            if (!Hilos::$db->locales->isAvailable($locale)) {
                continue;
            }

            $countryCode = null;
            if ($locale->countryId !== null) {
                $countryCode = Hilos::$db->countries[$locale->countryId]->code;
                $countryCodes[$locale->countryId] = $countryCode;
            }
            $localesByLanguage[$locale->languageId][] = new AvailableLocaleRow($locale->id, $locale->code, $countryCode, null);
        }

        $languages = [];
        foreach ($this->getIterator() as $language) {
            if ($this->isAvailable($language)) {
                $languages[] = new AvailableLanguageRow(
                    $language->id,
                    $language->code,
                    $language->nativeName,
                    $localesByLanguage[$language->id] ?? [],
                );
            }
        }
        usort($languages, static fn (AvailableLanguageRow $first, AvailableLanguageRow $second): int => strcmp($first->code, $second->code));

        return new AvailableLanguagesComposition($languages, $countryCodes);
    }
}
