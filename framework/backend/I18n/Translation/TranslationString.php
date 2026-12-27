<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/**
 * One string of a page or a group with the texts of each source kept apart.
 *
 * A string with a counted parameter is a counted phrase: each tag carries whole phrases by plural
 * form. Any other string carries one text per tag. Substitution literals such as [[:name]] are
 * stored as written.
 */
final readonly class TranslationString
{
    /**
     * @param string $key String key inside its page or group
     * @param list<TranslationSource> $sources Catalogs that declare the string, the framework first
     * @param list<string> $params Substitution names in the order of the first declaration
     * @param string|null $number Parameter that selects the plural form, or null for a simple string
     * @param array<string, array<string, string|TranslationForms>> $texts Declared texts by source value, then by tag
     */
    public function __construct(
        public string $key,
        public array $sources,
        public array $params,
        public ?string $number,
        private array $texts,
    ) {
    }

    /**
     * @param TranslationSource $source Catalog to read
     * @param string $tag Tag exactly as the catalog wrote it
     * @return string|TranslationForms|null Text of a simple string, forms of a counted phrase, or null when the catalog
     *     has no such tag
     */
    public function text(TranslationSource $source, string $tag): string|TranslationForms|null
    {
        return $this->texts[$source->value][$tag] ?? null;
    }

    /**
     * @param TranslationSource $source Catalog to read
     * @return list<string> Tags the catalog declares, exactly as written
     */
    public function tags(TranslationSource $source): array
    {
        return array_keys($this->texts[$source->value] ?? []);
    }

    /** @return bool Whether the string carries plural forms instead of one text per tag */
    public function isCounted(): bool
    {
        return $this->number !== null;
    }

    /**
     * @internal Joins the two sources while the catalog is assembled.
     * @param self $project Compatible project declaration of the same string
     * @return self The string with the texts of both sources
     */
    public function mergedWith(self $project): self
    {
        return new self(
            $this->key,
            [...$this->sources, ...$project->sources],
            $this->params,
            $this->number,
            $this->texts + $project->texts,
        );
    }
}
