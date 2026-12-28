<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/** A candidate a translation lookup passed over. */
final readonly class TranslationSkip
{
    /**
     * @param TranslationSource $source Catalog of the candidate
     * @param string $tag Tag of the candidate
     * @param TranslationSkipReason $reason Why it did not win
     * @param list<string> $missing Absent or blank fields by their TranslationKey names, empty when the tag is not declared
     */
    public function __construct(
        public TranslationSource $source,
        public string $tag,
        public TranslationSkipReason $reason,
        public array $missing,
    ) {
    }
}
