<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/**
 * The complete set a translation lookup chose, exactly as its source declares it.
 *
 * @template T of string|TranslationForms|TranslationNounText|TranslationPageText
 */
final readonly class TranslationWinner
{
    /**
     * @param TranslationSource $source Catalog that declares the set
     * @param string $tag Tag the set is declared on
     * @param T $text Record of the catalog
     */
    public function __construct(
        public TranslationSource $source,
        public string $tag,
        public string|TranslationForms|TranslationNounText|TranslationPageText $text,
    ) {
    }
}
