<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/** Texts, strings and words one page declares, with the texts of each source kept apart. */
final readonly class TranslationPage
{
    /**
     * @param string $key Page key
     * @param list<TranslationSource> $sources Catalogs that declare the page, the framework first
     * @param array<string, array<string, TranslationPageText>> $texts Declared texts by source value, then by tag
     * @param TranslationStrings $strings Strings of the page
     * @param list<string> $nounKeys Keys of the words the page needs, without repeats, the framework's first
     */
    public function __construct(
        public string $key,
        public array $sources,
        private array $texts,
        public TranslationStrings $strings,
        public array $nounKeys,
    ) {
    }

    /**
     * @param TranslationSource $source Catalog to read
     * @param string $tag Tag exactly as the catalog wrote it
     * @return TranslationPageText|null Fields declared there, or null when the catalog has no such tag
     */
    public function text(TranslationSource $source, string $tag): ?TranslationPageText
    {
        return $this->texts[$source->value][$tag] ?? null;
    }

    /**
     * @param TranslationSource $source Catalog to read
     * @return list<string> Tags the catalog declares for the page text, exactly as written
     */
    public function tags(TranslationSource $source): array
    {
        return array_keys($this->texts[$source->value] ?? []);
    }

    /**
     * @param string $key Exact, case-sensitive string key
     * @return TranslationString|null String of this page, or null when absent
     */
    public function findString(string $key): ?TranslationString
    {
        return $this->strings->find($key);
    }

    /**
     * @internal Joins the two sources while the catalog is assembled.
     * @param self $project Project declaration of the same page
     * @return self The page with the texts, strings and words of both sources
     */
    public function mergedWith(self $project): self
    {
        return new self(
            $this->key,
            [...$this->sources, ...$project->sources],
            $this->texts + $project->texts,
            $this->strings->mergedWith($project->strings),
            array_values(array_unique([...$this->nounKeys, ...$project->nounKeys])),
        );
    }
}
