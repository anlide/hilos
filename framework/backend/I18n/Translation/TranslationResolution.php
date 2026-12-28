<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/**
 * Outcome of one translation lookup.
 *
 * @template T of string|TranslationForms|TranslationNounText|TranslationPageText
 */
final readonly class TranslationResolution
{
    /**
     * @param string $key Key of the page, word or string
     * @param TranslationWinner<T>|null $winner Chosen set, or null when no candidate is complete
     * @param list<TranslationSkip> $skipped Candidates passed over before the winner, in lookup order
     */
    public function __construct(
        public string $key,
        public ?TranslationWinner $winner,
        public array $skipped,
    ) {
    }
}
