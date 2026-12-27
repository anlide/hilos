<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/** A word as one source declares it on one tag. */
final readonly class TranslationNounText
{
    /**
     * @param string|null $title Form of the word in a heading, or null when the declaration left it out
     * @param TranslationForms $forms Forms of the word beside a number
     */
    public function __construct(
        public ?string $title,
        public TranslationForms $forms,
    ) {
    }
}
