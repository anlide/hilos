<?php

declare(strict_types=1);

namespace Hilos\Pages\I18n;

use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\LanguageCardSummary;
use Hilos\I18n\Exception\DefaultLanguageProtectedException;
use Hilos\I18n\MessageLabel;
use Hilos\Pages\I18n\Details\DTO\AbstractHilosI18nLanguageDeleteActionDTO;

/**
 * One transactional removal, entered through either language page.
 *
 * People's choices are counted here, before the row's removal and outside its transaction: the removal itself checks
 * only what rows of the database hold, so every door that deletes a language asks the verdict first.
 */
trait HilosI18nLanguageDeleteTrait
{
    /**
     * @param AbstractHilosI18nLanguageDeleteActionDTO $dto Language address
     * @throws TableActionException When the language does not exist
     * @throws DefaultLanguageProtectedException When this is the configured default
     * @throws ValidationException When the language is chosen in an account, has locales or manual names reference it
     * @throws HilosException When ownership, the verdict's lookups or transactional removal fail
     */
    protected function deleteLanguage(AbstractHilosI18nLanguageDeleteActionDTO $dto): void
    {
        $language = Hilos::$db->languages[$dto->languageId]
            ?? throw new TableActionException('Unknown language: ' . $dto->languageId);
        $label = MessageLabel::language($language);
        $summary = Hilos::$db->languages->cardSummary($language->id);
        if ($summary->deleteReason === LanguageCardSummary::DELETE_CHOSEN) {
            throw new ValidationException(self::chosenRefusal($language->code, $summary->chosenCount));
        }
        $language->actions->delete();
        $this->setActionSuccessMessage("Language {$label} deleted.");
    }

    /**
     * @param string $code Language code
     * @param int $count Accounts that chose the language, at least one
     * @return string Refusal sentence naming how many people chose the language
     */
    private static function chosenRefusal(string $code, int $count): string
    {
        return $count === 1
            ? "Language '{$code}' cannot be deleted: 1 person has chosen it."
            : "Language '{$code}' cannot be deleted: {$count} people have chosen it.";
    }
}
