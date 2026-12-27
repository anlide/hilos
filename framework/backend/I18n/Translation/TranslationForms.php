<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/** Plural forms one source declares on one tag, exactly those and no others. */
final readonly class TranslationForms
{
    /** @param array<string, string> $texts Declared texts by plural form from TranslationKey::FORMS */
    public function __construct(private array $texts)
    {
    }

    /**
     * @param string $form Plural form from TranslationKey::FORMS
     * @return string|null Its text, or null when the declaration left the form out
     */
    public function find(string $form): ?string
    {
        return $this->texts[$form] ?? null;
    }

    /** @return array<string, string> Declared texts by plural form, in declaration order */
    public function toArray(): array
    {
        return $this->texts;
    }
}
