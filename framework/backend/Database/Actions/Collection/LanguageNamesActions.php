<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\LanguageName as EntityLanguageName;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Object\Collection\LanguageNames as ObjectLanguageNames;
use Hilos\Database\View\Collection\LanguageNames as DbCollectionLanguageNames;
use Hilos\Database\View\Item\Language;
use Hilos\Database\View\Item\Locale;
use Hilos\Database\View\Item\LanguageName;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;

/**
 * @extends DbActions<LanguageName, ObjectLanguageNames>
 * @property-read DbCollectionLanguageNames $collection
 * @property-read ObjectLanguageNames $objectCollection
 */
class LanguageNamesActions extends DbActions
{
    /**
     * @param Language $language Named language
     * @param Language $inLanguage Writing language
     * @param ?Locale $locale Override locale, or null for base
     * @param string $name Literal name, including an empty string
     * @return LanguageName Locked manual row
     * @throws ValidationException When references or name are invalid
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function createManual(Language $language, Language $inLanguage, ?Locale $locale, string $name): LanguageName
    {
        return $this->createName($language, $inLanguage, $locale, $name, true);
    }

    /**
     * SCAFFOLD: HIL-2962 will call this inside the transaction that also records the accepted portion.
     * Every text is checked before any write. The caller must open and close the transaction to
     * roll back the whole portion on a database failure.
     *
     * @param Language $inLanguage Installed writing language
     * @param array<string, string> $names CLDR texts indexed by named language code
     * @return int Number of base names created or refreshed
     * @throws ValidationException When a text exceeds the column width or a write has invalid references
     * @throws DatabaseException When a reference lookup fails
     * @throws InvalidArgumentException When a lookup is invalid or a loaded object has the wrong type
     * @throws LogicException When collection classes are not configured
     * @throws ItemNotFoundException When a required language row is missing at lookup
     * @throws ItemNotFoundForUpdateException When a base has no persisted id
     * @throws HilosException When ownership or persistence refuses a write
     */
    public function takeFromCldr(Language $inLanguage, array $names): int
    {
        foreach ($names as $name) {
            if (mb_strlen($name) > EntityLanguageName::NAME_MAX_CHARS) {
                throw new ValidationException('Name exceeds its column width');
            }
        }

        $inLanguageId = $inLanguage->id;
        if ($inLanguageId === null || BuiltInI18nCatalog::language($inLanguage->code) === null
            || !isset(Hilos::$db->languages[$inLanguageId])) {
            return 0;
        }

        $changed = 0;
        foreach ($names as $code => $name) {
            if (BuiltInI18nCatalog::language($code) === null || !isset(Hilos::$db->languages[$code])) {
                continue;
            }
            $language = Hilos::$db->languages[$code];
            if ($language->id === $inLanguageId) {
                continue;
            }

            $base = $this->collection->findBase($language->id, $inLanguageId);
            if ($base === null) {
                $this->createName($language, $inLanguage, null, $name, false);
                ++$changed;
            } elseif ($base->name !== $name && $base->actions->refreshFromCldr($name)) {
                ++$changed;
            }
        }
        return $changed;
    }

    /**
     * @param Language $language Named language
     * @param Language $inLanguage Writing language
     * @param ?Locale $locale Override locale, or null for base
     * @param string $name Literal name
     * @param bool $locked Manual rows are locked
     * @return LanguageName New name row
     * @throws ValidationException When references or name are invalid
     * @throws HilosException When ownership or persistence refuses the write
     */
    private function createName(Language $language, Language $inLanguage, ?Locale $locale, string $name, bool $locked): LanguageName
    {
        $languageId = $language->id;
        $inLanguageId = $inLanguage->id;
        if ($languageId === null || !isset(Hilos::$db->languages[$languageId])
            || $inLanguageId === null || !isset(Hilos::$db->languages[$inLanguageId])) {
            throw new ValidationException('Name references must exist');
        }
        $this->ensureCanCreateInSet((string)$languageId);
        if (mb_strlen($name) > EntityLanguageName::NAME_MAX_CHARS) {
            throw new ValidationException('Name exceeds its column width');
        }
        if ($locale !== null) {
            if ($locale->id === null || !isset(Hilos::$db->locales[$locale->id])
                || $locale->languageId !== $inLanguageId
                || $this->collection->findBase($languageId, $inLanguageId) === null) {
                throw new ValidationException('Override needs its base and a locale of the writing language');
            }
        }

        $objectClass = $this->objectCollection::OBJECT_CLASS;
        $row = $objectClass::create();
        $row->languageId = $languageId;
        $row->inLanguageId = $inLanguageId;
        $row->localeId = $locale?->id;
        $row->name = $name;
        $row->locked = $locked;
        $row->sync();
        $this->addObjectToCollection($row);
        return $this->createDbItemFromObject($row);
    }
}
