<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Actions\Collection\LanguageNamesActions;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\CollectionNotManualException;
use Hilos\Database\Object\Collection\LanguageNames as ObjectLanguageNames;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\LanguageName as ObjectLanguageName;
use Hilos\Database\View\Item\LanguageName;
use Hilos\HilosException;

/**
 * Translated language names use primary ids as offsets.
 *
 * @extends DbCollection<LanguageName, ObjectLanguageNames>
 * @property-read LanguageNamesActions $actions
 * @method ObjectLanguageNames|null getObjectCollection()
 * @method LanguageName|null first()
 * @method LanguageName|null last()
 * @method LanguageName offsetGet(mixed $offset)
 */
class LanguageNames extends DbCollection
{
    public const string DB_ITEM_CLASS = LanguageName::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectLanguageNames::class;

    /**
     * @param ?int $localeId Override locale primary id; null selects no rows
     * @return static Current overrides for the locale, excluding base names
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws DatabaseException When loading the names fails
     * @throws ObjectGetIdStringNotImplementedException When a name has no object key contract
     * @throws CollectionNotManualException When the filtered collection refuses an item
     */
    public function forLocaleId(?int $localeId): static
    {
        return $localeId === null
            ? static::initEmpty()
            : $this->filter(static fn (LanguageName $name): bool => $name->localeId === $localeId);
    }

    /**
     * @param int $languageId Named language primary id
     * @return int Number of nonempty base names in other languages
     * @throws DatabaseException When the query fails
     * @throws InvalidArgumentException When the entity column is invalid
     * @throws LogicException When collection classes are not configured
     */
    public function countBaseNamesForLanguage(int $languageId): int
    {
        return $this->objectCollection->countBaseNamesForLanguage($languageId);
    }

    /**
     * @param int $languageId Language primary id
     * @return bool Whether a locked name names it or is written in it
     * @throws DatabaseException When the query fails
     * @throws InvalidArgumentException When the entity column is invalid
     * @throws LogicException When collection classes are not configured
     */
    public function hasManualNameForLanguage(int $languageId): bool
    {
        return $this->objectCollection->hasManualNameForLanguage($languageId);
    }

    /**
     * @param int $languageId Named or writing language primary id
     * @return static Unlocked base names referencing the language, indexed by primary id
     * @throws DatabaseException When the query fails
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When the query is invalid or a loaded object has the wrong type
     * @throws HilosException When the empty collection refuses direct initialization
     * @throws ObjectGetIdStringNotImplementedException When a name has no object key contract
     * @throws CollectionNotManualException When the manual collection refuses an item
     */
    public function unlockedBaseNamesForLanguage(int $languageId): static
    {
        $names = static::initEmpty();
        foreach ($this->objectCollection->unlockedBaseNamesForLanguage($languageId) as $object) {
            $name = $this->wrap($object);
            if ($name !== null) {
                $names->add($name);
            }
        }
        return $names;
    }

    /**
     * @param int $languageId Named language id
     * @param int $inLanguageId Writing language id
     * @return ?LanguageName Base row, or null
     * @throws DatabaseException When the query fails
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     */
    public function findBase(int $languageId, int $inLanguageId): ?LanguageName
    {
        return $this->wrap($this->objectCollection->findBase($languageId, $inLanguageId));
    }

    /**
     * @param int $languageId Named language id
     * @param int $inLanguageId Writing language id
     * @param int $localeId Override locale id
     * @return ?LanguageName Override row, or null
     * @throws DatabaseException When the query fails
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     */
    public function findOverride(int $languageId, int $inLanguageId, int $localeId): ?LanguageName
    {
        return $this->wrap($this->objectCollection->findOverride($languageId, $inLanguageId, $localeId));
    }

    /**
     * @param int $languageId Named language id
     * @param int $inLanguageId Writing language id
     * @return static Overrides of the base, indexed by primary id
     * @throws DatabaseException When the query fails
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     * @throws HilosException When the empty collection refuses direct initialization
     * @throws ObjectGetIdStringNotImplementedException When a name has no object key contract
     * @throws CollectionNotManualException When the manual collection refuses an item
     */
    public function overridesFor(int $languageId, int $inLanguageId): static
    {
        $names = static::initEmpty();
        foreach ($this->objectCollection->overridesFor($languageId, $inLanguageId) as $object) {
            $name = $this->wrap($object);
            if ($name !== null) {
                $names->add($name);
            }
        }
        return $names;
    }

    /**
     * @param ?ObjectLanguageName $object Scalar row, if present
     * @return ?LanguageName View row, if present
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     */
    private function wrap(?ObjectLanguageName $object): ?LanguageName
    {
        if ($object?->id === null) {
            return null;
        }
        /** @var ?LanguageName $item */
        $item = $this->getItemForKey($object->id);
        return $item;
    }
}
