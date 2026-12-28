<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Hilos\I18n\Exception\TranslationDeclarationException;

/**
 * Page texts, words and shared strings declared in code by the framework and by the project.
 *
 * The catalog joins the keys of both sources and keeps every text under its own source and tag. It
 * does not choose between them and does not judge whether a translation is complete.
 */
final readonly class TranslationCatalog
{
    /**
     * @param array<string, TranslationPage> $pages Pages by key
     * @param array<string, TranslationNoun> $nouns Words by key
     * @param array<string, TranslationGroup> $groups Groups by key
     */
    private function __construct(
        private array $pages,
        private array $nouns,
        private array $groups,
    ) {
    }

    /**
     * Only this boundary carries raw declarations; every record behind it is typed.
     *
     * Each declaration is a map of three sections, any of which may be left out:
     *
     *     pages[pageKey]     = {text?: {tag: {label, breadcrumb, lead}}, strings?: {key: string}, entities?: list<wordKey>}
     *     entities[wordKey]  = {tag: {title, zero, one, two, few, many, other}}
     *     groups[groupKey]   = {purpose?: text, strings?: {key: string}}
     *     string             = {params?: list<name>, number?: name, text?: {tag: text | {form: text}}}
     *
     * @param array<mixed> $framework Raw framework declaration
     * @param array<mixed> $project Raw project declaration
     * @return self Catalog of both sources, what the framework declares first
     * @throws TranslationDeclarationException When a declaration is malformed, a text and its string disagree on the
     *     substitution names, the project redeclares a string incompatibly, a page names an undeclared word, or a new
     *     group has no purpose
     */
    public static function fromDeclarations(array $framework, array $project): self
    {
        $builtIn = TranslationDeclarationReader::read($framework, TranslationSource::FRAMEWORK);
        $own = TranslationDeclarationReader::read($project, TranslationSource::PROJECT);

        $errors = [
            ...$builtIn->errors,
            ...$own->errors,
            ...self::purposeErrors($builtIn, $own),
            ...self::nounErrors($builtIn, $own),
            ...self::stringErrors(TranslationKey::PAGES, $builtIn->pages, $own->pages),
            ...self::stringErrors(TranslationKey::GROUPS, $builtIn->groups, $own->groups),
        ];
        if ($errors !== []) {
            throw new TranslationDeclarationException($errors);
        }

        return new self(
            self::merged($builtIn->pages, $own->pages),
            self::merged($builtIn->nouns, $own->nouns),
            self::merged($builtIn->groups, $own->groups),
        );
    }

    /**
     * @param string $key Exact, case-sensitive page key
     * @return TranslationPage|null Declared page, or null when absent
     */
    public function page(string $key): ?TranslationPage
    {
        return $this->pages[$key] ?? null;
    }

    /**
     * @param string $key Exact, case-sensitive word key
     * @return TranslationNoun|null Declared word, or null when absent
     */
    public function noun(string $key): ?TranslationNoun
    {
        return $this->nouns[$key] ?? null;
    }

    /**
     * @param string $key Exact, case-sensitive group key
     * @return TranslationGroup|null Declared group, or null when absent
     */
    public function group(string $key): ?TranslationGroup
    {
        return $this->groups[$key] ?? null;
    }

    /**
     * SCAFFOLD: no production caller yet; the list of translation gaps walks it first (HIL-2680).
     *
     * @return list<TranslationPage> Pages of the framework, then those only the project declares
     */
    public function pages(): array
    {
        return array_values($this->pages);
    }

    /**
     * SCAFFOLD: no production caller yet; the list of translation gaps walks it first (HIL-2680).
     *
     * @return list<TranslationNoun> Words of the framework, then those only the project declares
     */
    public function nouns(): array
    {
        return array_values($this->nouns);
    }

    /**
     * SCAFFOLD: no production caller yet; the list of translation gaps walks it first (HIL-2680).
     *
     * @return list<TranslationGroup> Groups of the framework, then those only the project declares
     */
    public function groups(): array
    {
        return array_values($this->groups);
    }

    /** @return list<string> Groups whose first declaration does not say what they are for */
    private static function purposeErrors(TranslationDeclaration $framework, TranslationDeclaration $project): array
    {
        $newGroups = [
            [TranslationSource::FRAMEWORK, $framework->groupsWithoutPurpose],
            [TranslationSource::PROJECT, $framework->groupKeys === null ? [] : array_filter(
                $project->groupsWithoutPurpose,
                static fn(string $key): bool => !isset($framework->groupKeys[$key]),
            )],
        ];

        $errors = [];
        foreach ($newGroups as [$source, $keys]) {
            foreach ($keys as $key) {
                $errors[] = TranslationDeclarationPath::root($source)->field(TranslationKey::GROUPS)->entry($key)
                    ->error('a new group needs a purpose for the translator.');
            }
        }

        return $errors;
    }

    /** @return list<string> Words named by a page and declared by neither source */
    private static function nounErrors(TranslationDeclaration $framework, TranslationDeclaration $project): array
    {
        if ($framework->nounKeys === null || $project->nounKeys === null) {
            return [];
        }

        $declared = $framework->nounKeys + $project->nounKeys;
        $errors = [];
        foreach ([[TranslationSource::FRAMEWORK, $framework->pages], [TranslationSource::PROJECT, $project->pages]] as [$source, $pages]) {
            foreach ($pages as $page) {
                foreach ($page->nounKeys as $nounKey) {
                    if (!isset($declared[$nounKey])) {
                        $errors[] = TranslationDeclarationPath::root($source)->field(TranslationKey::PAGES)->entry($page->key)
                            ->field(TranslationKey::ENTITIES)
                            ->error('no catalog declares the word ' . TranslationDeclarationPath::quoted($nounKey) . '.');
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @param string $section Section the owners stand in
     * @param array<string, TranslationPage>|array<string, TranslationGroup> $framework Framework owners by key
     * @param array<string, TranslationPage>|array<string, TranslationGroup> $project Project owners by key
     * @return list<string> Strings the project redeclares as something else
     */
    private static function stringErrors(string $section, array $framework, array $project): array
    {
        $errors = [];
        foreach ($project as $owner) {
            foreach ($owner->strings as $string) {
                $original = ($framework[$owner->key] ?? null)?->findString($string->key);
                if ($original === null) {
                    continue;
                }

                $path = TranslationDeclarationPath::root(TranslationSource::PROJECT)->field($section)->entry($owner->key)
                    ->field(TranslationKey::STRINGS)->entry($string->key);
                if ($string->isCounted() !== $original->isCounted()) {
                    $errors[] = $path->error($original->isCounted()
                        ? 'the framework declares a counted phrase, the project a simple string.'
                        : 'the framework declares a simple string, the project a counted phrase.');
                } elseif ($string->number !== $original->number) {
                    $errors[] = $path->field(TranslationKey::NUMBER)->error(
                        'the framework counts by ' . TranslationDeclarationPath::quoted($original->number)
                        . ', the project by ' . TranslationDeclarationPath::quoted($string->number) . '.',
                    );
                }
                if (array_diff($string->params, $original->params) !== [] || array_diff($original->params, $string->params) !== []) {
                    $errors[] = $path->field(TranslationKey::PARAMS)->error(
                        'the framework declares the names ' . TranslationDeclarationPath::quoted($original->params)
                        . ', the project ' . TranslationDeclarationPath::quoted($string->params) . '.',
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @template T of TranslationPage|TranslationNoun|TranslationGroup
     * @param array<string, T> $framework Framework records by key
     * @param array<string, T> $project Project records by key
     * @return array<string, T> Records of both sources
     */
    private static function merged(array $framework, array $project): array
    {
        foreach ($project as $key => $record) {
            $framework[$key] = isset($framework[$key]) ? $framework[$key]->mergedWith($record) : $record;
        }

        return $framework;
    }
}
