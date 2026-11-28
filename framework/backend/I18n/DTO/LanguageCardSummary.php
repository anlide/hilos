<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

/** Read-only facts shown on a language's main card. */
final readonly class LanguageCardSummary
{
    public const string DELETE_DEFAULT = 'default';
    public const string DELETE_CHOSEN = 'chosen';
    public const string DELETE_LOCALES = 'locales';
    public const string DELETE_NAMES = 'names';

    public const string COUNTRYLESS_MISSING = 'missing';
    public const string COUNTRYLESS_OFF = 'off';
    public const string COUNTRYLESS_ON = 'on';

    public bool $canDelete;
    public ?string $deleteReason;
    /** What rows of the database hold the language — locales or names — without the default and people's choices */
    public ?string $dependencyReason;
    public string $countrylessLocale;

    /**
     * @param bool $isDefault Whether this is the installation default
     * @param bool $isOwn Whether the code is absent from the built-in catalog
     * @param int $localeCount All locales, including disabled ones
     * @param int $enabledLocaleCount Enabled locales, including the countryless one
     * @param int $nameCount Nonempty base names written in other languages
     * @param ?bool $countrylessLocaleEnabled Whether the language's countryless locale is switched on; null when it has none
     * @param bool $hasManualLanguageName Whether a locked name references this language
     * @param bool $hasLockedCountryName Whether a locked country name is written in this language
     * @param int $chosenCount Accounts that chose the language; guests are not counted
     */
    public function __construct(
        public bool $isDefault,
        public bool $isOwn,
        public int $localeCount,
        public int $enabledLocaleCount,
        public int $nameCount,
        ?bool $countrylessLocaleEnabled,
        bool $hasManualLanguageName,
        bool $hasLockedCountryName,
        public int $chosenCount,
    ) {
        $this->countrylessLocale = match ($countrylessLocaleEnabled) {
            null => self::COUNTRYLESS_MISSING,
            false => self::COUNTRYLESS_OFF,
            true => self::COUNTRYLESS_ON,
        };
        $this->dependencyReason = match (true) {
            $localeCount > 0 => self::DELETE_LOCALES,
            $hasManualLanguageName, $hasLockedCountryName => self::DELETE_NAMES,
            default => null,
        };
        $this->deleteReason = match (true) {
            $isDefault => self::DELETE_DEFAULT,
            $chosenCount > 0 => self::DELETE_CHOSEN,
            default => $this->dependencyReason,
        };
        $this->canDelete = $this->deleteReason === null;
    }

    /** @return array<string, bool|int|string|null> Browser payload fields */
    public function toArray(): array
    {
        return [
            'isDefault' => $this->isDefault,
            'isOwn' => $this->isOwn,
            'localeCount' => $this->localeCount,
            'enabledLocaleCount' => $this->enabledLocaleCount,
            'nameCount' => $this->nameCount,
            'countrylessLocale' => $this->countrylessLocale,
            'canDelete' => $this->canDelete,
            'deleteReason' => $this->deleteReason,
        ];
    }
}
