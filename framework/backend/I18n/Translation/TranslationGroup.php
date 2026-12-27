<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/**
 * A named group of shared strings with the declarations of each source kept apart.
 *
 * It is not a subscription group: nothing here reads or matches the project's GROUPS registry.
 */
final readonly class TranslationGroup
{
    /**
     * @param string $key Group key
     * @param list<TranslationSource> $sources Catalogs that declare the group, the framework first
     * @param array<string, string> $purposes Declared notes for the translator by source value
     * @param TranslationStrings $strings Strings of the group
     */
    public function __construct(
        public string $key,
        public array $sources,
        private array $purposes,
        public TranslationStrings $strings,
    ) {
    }

    /**
     * The note is for whoever translates the strings: it is neither translated nor sent to a visitor.
     *
     * @param TranslationSource $source Catalog to read
     * @return string|null Purpose declared there, or null when the catalog left it out
     */
    public function purpose(TranslationSource $source): ?string
    {
        return $this->purposes[$source->value] ?? null;
    }

    /**
     * @param string $key Exact, case-sensitive string key
     * @return TranslationString|null String of this group, or null when absent
     */
    public function findString(string $key): ?TranslationString
    {
        return $this->strings->find($key);
    }

    /**
     * @internal Joins the two sources while the catalog is assembled.
     * @param self $project Project declaration of the same group
     * @return self The group with the purposes and strings of both sources
     */
    public function mergedWith(self $project): self
    {
        return new self(
            $this->key,
            [...$this->sources, ...$project->sources],
            $this->purposes + $project->purposes,
            $this->strings->mergedWith($project->strings),
        );
    }
}
