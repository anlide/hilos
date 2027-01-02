<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Core\Exception\ItemNotFoundForDeleteException;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Actions\Exception\ObjectCollectionNullException;
use Hilos\Database\Database;
use Hilos\Database\Object\Item\Language as ObjectLanguage;
use Hilos\Database\View\Item\Language;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\LanguageCardSummary;
use Hilos\I18n\Exception\I18nRowFrozenException;
use Hilos\I18n\DefaultLanguage;
use Hilos\I18n\Exception\DefaultLanguageProtectedException;
use Throwable;

/**
 * @extends DbActions<Language, ObjectLanguage>
 * @property-read ObjectLanguage $object
 */
class LanguageActions extends DbActions
{
    /**
     * @param string $nativeName Name in the language itself
     * @param bool $rtl Whether writing runs right to left
     * @throws ItemNotFoundForUpdateException When the row has no persisted id
     * @throws I18nRowFrozenException When the language is switched on
     * @throws ValidationException When the name is malformed
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function update(string $nativeName, bool $rtl): void
    {
        $this->ensureCanWrite();
        if ($this->object->id === null) {
            throw new ItemNotFoundForUpdateException('Language not found for update (id is null)');
        }
        if ($this->object->enabled) {
            throw new I18nRowFrozenException(
                "Language '{$this->object->code}' is switched on: switch it off, edit it, switch it on",
            );
        }
        if (trim($nativeName) === '' || mb_strlen($nativeName) > 64) {
            throw new ValidationException('Language native name must have 1..64 characters');
        }

        $this->object->nativeName = $nativeName;
        $this->object->rtl = $rtl;
        $this->object->sync();
    }

    /** @throws HilosException When ownership or persistence refuses the write */
    public function switchOn(): void
    {
        $this->ensureCanWrite();
        if ($this->object->enabled) {
            return;
        }
        $this->object->enabled = true;
        $this->object->sync();
    }

    /**
     * @throws DefaultLanguageProtectedException When this is the configured default language
     * @throws HilosException When ownership or persistence refuses the write
     */
    public function switchOff(): void
    {
        $this->ensureCanWrite();
        if ($this->object->code === DefaultLanguage::code()) {
            throw new DefaultLanguageProtectedException(
                "Default language '{$this->object->code}' cannot be switched off",
            );
        }
        if (!$this->object->enabled) {
            return;
        }
        $this->object->enabled = false;
        $this->object->sync();
    }

    /**
     * Removes the language and its associated unlocked base language and country names in one transaction.
     *
     * People's choices are not counted here: the admin's delete actions refuse a chosen language before calling this;
     * test cleanup removes a language under its people, whose choice then reads as the default language.
     *
     * @throws ItemNotFoundForDeleteException When the row has no persisted id
     * @throws ObjectCollectionNullException When the item is detached from its collection
     * @throws DefaultLanguageProtectedException When this is the configured default language
     * @throws ValidationException When locales or manual names reference the language
     * @throws HilosException When ownership, the database or collection refuses removal
     */
    public function delete(): void
    {
        $this->ensureCanWrite(TruthSourceOperation::Remove);
        if ($this->object->code === DefaultLanguage::code()) {
            throw new DefaultLanguageProtectedException(
                "Default language '{$this->object->code}' cannot be deleted",
            );
        }
        if ($this->object->id === null) {
            throw new ItemNotFoundForDeleteException('Language not found for delete (id is null)');
        }

        $objectCollection = $this->getObjectCollection()
            ?? throw new ObjectCollectionNullException('Object collection is null');
        $idString = $this->object->getIdString();
        Database::transactionStart();
        try {
            $summary = Hilos::$db->languages->cardSummary($this->object->id);
            if ($summary->dependencyReason === LanguageCardSummary::DELETE_LOCALES) {
                throw new ValidationException("Language '{$this->object->code}' cannot be deleted: it has locales.");
            }
            if ($summary->dependencyReason === LanguageCardSummary::DELETE_NAMES) {
                throw new ValidationException("Language '{$this->object->code}' cannot be deleted: manual names reference it.");
            }

            foreach (Hilos::$db->countryNames->unlockedBaseNamesInLanguage($this->object->id) as $countryName) {
                $countryName->actions->deleteUnlockedBaseInTransaction();
            }
            foreach (Hilos::$db->languageNames->unlockedBaseNamesForLanguage($this->object->id) as $languageName) {
                $languageName->actions->deleteUnlockedBaseInTransaction();
            }
            $this->object->delete();
            unset($objectCollection[$idString]);
            $this->item->getCollection()?->forgetCachedItem($idString);
            Database::transactionCommit();
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            throw $failure;
        }
    }
}
