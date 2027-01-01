<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Actions\Collection\CountriesActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Exception\View\CollectionNotFoundException;
use Hilos\Database\Object\Collection\Countries as ObjectCountries;
use Hilos\Database\View\Item\Country;
use Hilos\Database\View\Item\Locale;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\DTO\CountryCardSummary;
use Hilos\I18n\DTO\CountryLocaleChoice;
use Hilos\I18n\DTO\CountryOverviewTally;
use Hilos\I18n\Translation\TabTranslations;

/**
 * Countries support code strings and primary-id integers as offsets.
 *
 * @extends DbCollection<Country, ObjectCountries>
 * @property-read CountriesActions $actions
 * @method ObjectCountries|null getObjectCollection()
 * @method Country|null first()
 * @method Country|null last()
 */
class Countries extends DbCollection
{
    public const string DB_ITEM_CLASS = Country::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectCountries::class;

    /**
     * @return CountryOverviewTally Counts over installed rows, classified by catalog membership
     * @throws DatabaseException When reading the reference fails
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws LogicException When collection classes are not configured
     */
    public function overviewTally(): CountryOverviewTally
    {
        $enabledCount = 0;
        $totalCount = 0;
        $builtInCount = 0;
        foreach ($this->getIterator() as $country) {
            ++$totalCount;
            if ($country->enabled) {
                ++$enabledCount;
            }
            if (BuiltInI18nCatalog::country($country->code) !== null) {
                ++$builtInCount;
            }
        }

        return new CountryOverviewTally($enabledCount, $totalCount, $builtInCount, $totalCount - $builtInCount);
    }

    /**
     * @param int $countryId Country primary id
     * @param ?TabTranslations $reader Translation context of the card's tab, or null for the default language
     * @return CountryCardSummary Current read-only card facts, the name in the reader's language
     * @throws DatabaseException When a country or dependent row query fails
     * @throws InvalidArgumentException When the country no longer exists
     * @throws LogicException When collection classes are not configured
     * @throws EnvException When the default language setting is absent
     * @throws EnvInvalidValueException When its configured code is unknown
     * @throws InvalidFormatException When a projected ID is not positive
     * @throws ItemNotFoundException When the default language disappears during lookup
     * @throws CollectionNotFoundException When the country names collection is missing
     * @throws DbCollectionNotReadableException When the country names collection is unreadable
     */
    public function cardSummary(int $countryId, ?TabTranslations $reader = null): CountryCardSummary
    {
        if (!isset($this[$countryId])) {
            throw new InvalidArgumentException("Country {$countryId} does not exist");
        }

        $country = $this[$countryId];
        $locales = $country->locales;
        $defaultLocale = $country->defaultLocale;
        $choices = array_values($locales->map(static fn (Locale $locale): CountryLocaleChoice => new CountryLocaleChoice(
            $locale->id,
            $locale->code,
            $locale->enabled,
        )));
        usort($choices, static fn (CountryLocaleChoice $a, CountryLocaleChoice $b): int => strcmp($a->code, $b->code));

        return new CountryCardSummary(
            name: $this->nameForReader($countryId, $reader),
            isOwn: BuiltInI18nCatalog::country($country->code) === null,
            defaultLocaleId: $country->defaultLocaleId,
            defaultLocaleCode: $defaultLocale?->code,
            defaultLocaleEnabled: $defaultLocale?->enabled,
            localeCount: count($locales),
            nameCount: Hilos::$db->countryNames->countBaseNamesForCountry($countryId),
            locales: $choices,
            catalogDefaultLocaleCode: BuiltInI18nCatalog::defaultLocale($country->code),
            deleteReason: $country->deleteReason(),
        );
    }

    /**
     * @param int $countryId Country primary id
     * @return ?string Base name in the default language, or null when missing or empty
     * @throws DatabaseException When the language or country name lookup fails
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws ItemNotFoundException When the language disappears during lookup
     * @throws EnvException When the default language setting is absent
     * @throws EnvInvalidValueException When its configured code is unknown
     */
    public function nameInDefaultLanguage(int $countryId): ?string
    {
        $defaultLanguageId = Hilos::$db->languages->defaultLanguageId();

        return $defaultLanguageId === null ? null : Hilos::$db->countryNames->labelOf($countryId, $defaultLanguageId);
    }

    /**
     * @param int $countryId Country primary id
     * @param ?TabTranslations $reader Translation context of the recipient's tab, or null for the default language
     * @return ?string Selected name, or null when missing or empty
     * @throws DatabaseException When the lookup fails
     * @throws InvalidArgumentException When the entity column is invalid
     * @throws LogicException When collection classes are not configured
     * @throws CollectionNotFoundException When the country names collection is missing
     * @throws DbCollectionNotReadableException When the country names collection is unreadable
     * @throws ItemNotFoundException When the default language disappears during lookup
     * @throws EnvException When the default language setting is absent
     * @throws EnvInvalidValueException When its configured code is unknown
     */
    public function nameForReader(int $countryId, ?TabTranslations $reader): ?string
    {
        if ($reader === null) {
            return $this->nameInDefaultLanguage($countryId);
        }

        return Hilos::$db->countryNames->namesForLanguageVariant(
            $reader->languageId,
            $reader->variantLocaleId,
            $countryId,
        )[$countryId] ?? null;
    }

    /**
     * SCAFFOLD: the countries table will call this too (HIL-3002).
     *
     * @param ?TabTranslations $reader Translation context of the recipient's tab, or null for the default language
     * @return array<int, string> Nonempty selected names by country primary id, empty without the default language row
     * @throws DatabaseException When the lookup fails
     * @throws InvalidArgumentException When the entity column is invalid
     * @throws LogicException When collection classes are not configured
     * @throws CollectionNotFoundException When the country names collection is missing
     * @throws DbCollectionNotReadableException When the country names collection is unreadable
     * @throws ItemNotFoundException When the default language disappears during lookup
     * @throws EnvException When the default language setting is absent
     * @throws EnvInvalidValueException When its configured code is unknown
     */
    public function namesForReader(?TabTranslations $reader): array
    {
        $languageId = $reader === null ? Hilos::$db->languages->defaultLanguageId() : $reader->languageId;

        return $languageId === null
            ? []
            : Hilos::$db->countryNames->namesForLanguageVariant($languageId, $reader?->variantLocaleId);
    }

    /**
     * @param mixed $offset Country code or primary id
     * @return bool Whether the country exists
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
     * @param mixed $offset Country code or primary id of a row the caller requires
     * @return Country Country at the code or id
     * @throws ItemNotFoundException When no country holds the code or id, `null` or another unsupported offset included
     * @throws DatabaseException When the lookup fails
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     */
    public function offsetGet(mixed $offset): Country
    {
        if (is_string($offset)) {
            $object = $this->objectCollection->findByCode($offset);
            return $this->getItemForKey($object?->id) ?? throw new ItemNotFoundException(static::class, $offset);
        }
        if (!is_int($offset)) {
            throw new ItemNotFoundException(static::class, $offset);
        }

        /** @var Country $country */
        $country = parent::offsetGet($offset);
        return $country;
    }
}
