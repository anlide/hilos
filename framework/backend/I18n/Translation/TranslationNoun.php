<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/** One word of the shared vocabulary with the texts of each source kept apart. */
final readonly class TranslationNoun
{
    /**
     * @param string $key Word key
     * @param list<TranslationSource> $sources Catalogs that declare the word, the framework first
     * @param array<string, array<string, TranslationNounText>> $texts Declared texts by source value, then by tag
     */
    public function __construct(
        public string $key,
        public array $sources,
        private array $texts,
    ) {
    }

    /**
     * @param TranslationSource $source Catalog to read
     * @param string $tag Tag exactly as the catalog wrote it
     * @return TranslationNounText|null Fields declared there, or null when the catalog has no such tag
     */
    public function text(TranslationSource $source, string $tag): ?TranslationNounText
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

    /**
     * @internal Joins the two sources while the catalog is assembled.
     * @param self $project Project declaration of the same word
     * @return self The word with the texts of both sources
     */
    public function mergedWith(self $project): self
    {
        return new self($this->key, [...$this->sources, ...$project->sources], $this->texts + $project->texts);
    }
}
