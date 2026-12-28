<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\I18n\IntegerForms;

/** Tags a translation is looked up by: those of the active language, then the default language. */
final readonly class TranslationTags
{
    /**
     * @param string $language Tag of the active language
     * @param string|null $variant Regional tag of the active language, or null to read its base tag only
     * @param string $defaultLanguage Tag of the default language, which is read without a variant
     * @throws InvalidArgumentException When a tag is not canonical or the variant belongs to another language
     */
    public function __construct(
        private string $language,
        private ?string $variant,
        private string $defaultLanguage,
    ) {
        if ($variant !== null && !str_starts_with($variant, $language . '-')) {
            throw new InvalidArgumentException('Expected a translation variant of the active language.');
        }
        foreach (array_merge(...$this->byLanguage()) as $tag) {
            // The forms are not needed here: the call refuses a tag that is not canonical.
            IntegerForms::forms($tag);
        }
    }

    /** @return list<list<string>> Tags by language in lookup order, the more specific tag of a language first */
    public function byLanguage(): array
    {
        $active = $this->variant === null ? [$this->language] : [$this->variant, $this->language];

        return $this->language === $this->defaultLanguage ? [$active] : [$active, [$this->defaultLanguage]];
    }
}
