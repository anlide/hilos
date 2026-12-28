<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/**
 * Reads one source's raw declaration into typed records and collects everything wrong with its form.
 *
 * A gap in the translation is not an error: an empty or absent map of texts or strings, a field or
 * a plural form left out, an empty text and an unknown tag are all kept as declared. A text that is
 * there has to use exactly the names its string declares.
 *
 * @internal Used by TranslationCatalog.
 */
final class TranslationDeclarationReader
{
    private const array CATALOG_FIELDS = [TranslationKey::PAGES, TranslationKey::ENTITIES, TranslationKey::GROUPS];
    private const array PAGE_FIELDS = [TranslationKey::TEXT, TranslationKey::STRINGS, TranslationKey::ENTITIES];
    private const array PAGE_TEXT_FIELDS = [TranslationKey::LABEL, TranslationKey::BREADCRUMB, TranslationKey::LEAD];
    private const array NOUN_TEXT_FIELDS = [TranslationKey::TITLE, ...TranslationKey::FORMS];
    private const array GROUP_FIELDS = [TranslationKey::PURPOSE, TranslationKey::STRINGS];
    private const array STRING_FIELDS = [TranslationKey::PARAMS, TranslationKey::NUMBER, TranslationKey::TEXT];

    /** @var list<string> Diagnostics in check order */
    private array $errors = [];

    /** @var list<string> Keys of the groups that leave the purpose out */
    private array $groupsWithoutPurpose = [];

    private function __construct(private readonly TranslationSource $source)
    {
    }

    /**
     * @param array<mixed> $declaration Raw declaration of one catalog
     * @param TranslationSource $source Catalog it belongs to
     * @return TranslationDeclaration Readable records together with the diagnostics
     */
    public static function read(array $declaration, TranslationSource $source): TranslationDeclaration
    {
        return new self($source)->readCatalog($declaration);
    }

    /** @param array<mixed> $declaration Raw declaration of one catalog */
    private function readCatalog(array $declaration): TranslationDeclaration
    {
        $path = TranslationDeclarationPath::root($this->source);
        $this->checkFields($declaration, self::CATALOG_FIELDS, $path);

        return new TranslationDeclaration(
            pages: $this->readPages($declaration, $path),
            nouns: $this->readNouns($declaration, $path),
            groups: $this->readGroups($declaration, $path),
            nounKeys: self::declaredKeys($declaration, TranslationKey::ENTITIES),
            groupKeys: self::declaredKeys($declaration, TranslationKey::GROUPS),
            groupsWithoutPurpose: $this->groupsWithoutPurpose,
            errors: $this->errors,
        );
    }

    /**
     * @param array<mixed> $declaration Raw declaration of one catalog
     * @return array<string, TranslationPage> Readable pages by key
     */
    private function readPages(array $declaration, TranslationDeclarationPath $catalog): array
    {
        $pages = [];
        foreach ($this->readMapField($declaration, TranslationKey::PAGES, $catalog) as $key => $entry) {
            $path = $catalog->field(TranslationKey::PAGES)->entry($key);
            if (!$this->isEntry($entry, self::PAGE_FIELDS, $path)) {
                continue;
            }

            $texts = [];
            foreach ($this->readMapField($entry, TranslationKey::TEXT, $path) as $tag => $value) {
                $fields = $this->readTexts($value, self::PAGE_TEXT_FIELDS, $path->field(TranslationKey::TEXT)->entry($tag));
                $texts[$tag] = new TranslationPageText(
                    label: $fields[TranslationKey::LABEL] ?? null,
                    breadcrumb: $fields[TranslationKey::BREADCRUMB] ?? null,
                    lead: $fields[TranslationKey::LEAD] ?? null,
                );
            }
            $pages[$key] = new TranslationPage(
                key: $key,
                sources: [$this->source],
                texts: [$this->source->value => $texts],
                strings: $this->readStrings($entry, $path),
                nounKeys: $this->readNounKeys($entry, $path),
            );
        }

        return $pages;
    }

    /**
     * @param array<mixed> $page Raw page entry
     * @return list<string> Keys of the words the page names, without repeats
     */
    private function readNounKeys(array $page, TranslationDeclarationPath $path): array
    {
        if (!array_key_exists(TranslationKey::ENTITIES, $page)) {
            return [];
        }

        return array_values(array_unique(
            $this->readNames($page[TranslationKey::ENTITIES], $path->field(TranslationKey::ENTITIES)),
        ));
    }

    /**
     * @param array<mixed> $declaration Raw declaration of one catalog
     * @return array<string, TranslationNoun> Readable words by key
     */
    private function readNouns(array $declaration, TranslationDeclarationPath $catalog): array
    {
        $nouns = [];
        foreach ($this->readMapField($declaration, TranslationKey::ENTITIES, $catalog) as $key => $entry) {
            $path = $catalog->field(TranslationKey::ENTITIES)->entry($key);
            $texts = [];
            foreach ($this->readMap($entry, $path) as $tag => $value) {
                $fields = $this->readTexts($value, self::NOUN_TEXT_FIELDS, $path->entry($tag));
                $title = $fields[TranslationKey::TITLE] ?? null;
                unset($fields[TranslationKey::TITLE]);
                $texts[$tag] = new TranslationNounText($title, new TranslationForms($fields));
            }
            $nouns[$key] = new TranslationNoun($key, [$this->source], [$this->source->value => $texts]);
        }

        return $nouns;
    }

    /**
     * @param array<mixed> $declaration Raw declaration of one catalog
     * @return array<string, TranslationGroup> Readable groups by key
     */
    private function readGroups(array $declaration, TranslationDeclarationPath $catalog): array
    {
        $groups = [];
        foreach ($this->readMapField($declaration, TranslationKey::GROUPS, $catalog) as $key => $entry) {
            $path = $catalog->field(TranslationKey::GROUPS)->entry($key);
            if (!$this->isEntry($entry, self::GROUP_FIELDS, $path)) {
                continue;
            }

            $purposes = [];
            if (!array_key_exists(TranslationKey::PURPOSE, $entry)) {
                $this->groupsWithoutPurpose[] = $key;
            } elseif (is_string($entry[TranslationKey::PURPOSE]) && trim($entry[TranslationKey::PURPOSE]) !== '') {
                $purposes[$this->source->value] = $entry[TranslationKey::PURPOSE];
            } else {
                $this->errors[] = $path->field(TranslationKey::PURPOSE)->error('must be a non-blank string.');
            }
            $groups[$key] = new TranslationGroup($key, [$this->source], $purposes, $this->readStrings($entry, $path));
        }

        return $groups;
    }

    /** @param array<mixed> $owner Raw page or group entry */
    private function readStrings(array $owner, TranslationDeclarationPath $path): TranslationStrings
    {
        $strings = [];
        foreach ($this->readMapField($owner, TranslationKey::STRINGS, $path) as $key => $entry) {
            $string = $this->readString($key, $entry, $path->field(TranslationKey::STRINGS)->entry($key));
            if ($string !== null) {
                $strings[$key] = $string;
            }
        }

        return new TranslationStrings($strings);
    }

    /** @return TranslationString|null The string, or null when anything in it was refused */
    private function readString(string $key, mixed $entry, TranslationDeclarationPath $path): ?TranslationString
    {
        $errorsBefore = count($this->errors);
        if (!$this->isEntry($entry, self::STRING_FIELDS, $path)) {
            return null;
        }

        $params = $this->readParams($entry, $path);
        $counted = array_key_exists(TranslationKey::NUMBER, $entry);
        $number = $counted ? $entry[TranslationKey::NUMBER] : null;
        if ($counted && (!is_string($number) || $number === '')) {
            $this->errors[] = $path->field(TranslationKey::NUMBER)->error('must be a non-empty string.');
        } elseif ($counted && $params !== null && !in_array($number, $params, true)) {
            $this->errors[] = $path->field(TranslationKey::NUMBER)
                ->error(TranslationDeclarationPath::quoted($number) . ' is not one of the declared params.');
        }

        // Against names or a number refused above every text would repeat the same mistake.
        $names = count($this->errors) === $errorsBefore ? $params : null;
        $texts = [];
        foreach ($this->readMapField($entry, TranslationKey::TEXT, $path) as $tag => $value) {
            $textPath = $path->field(TranslationKey::TEXT)->entry($tag);
            if ($counted) {
                $forms = $this->readTexts($value, TranslationKey::FORMS, $textPath);
                foreach ($forms as $form => $text) {
                    $this->checkNames($text, $names, $textPath->entry($form));
                }
                $texts[$tag] = new TranslationForms($forms);
            } elseif (is_string($value)) {
                $this->checkNames($value, $names, $textPath);
                $texts[$tag] = $value;
            } else {
                $this->errors[] = $textPath->error('must be a string: only a string with a number has plural forms.');
            }
        }

        return count($this->errors) === $errorsBefore
            ? new TranslationString($key, [$this->source], $params ?? [], $number, [$this->source->value => $texts])
            : null;
    }

    /**
     * @param array<mixed> $string Raw string entry
     * @return list<string>|null Substitution names, or null when the list was refused
     */
    private function readParams(array $string, TranslationDeclarationPath $path): ?array
    {
        if (!array_key_exists(TranslationKey::PARAMS, $string)) {
            return [];
        }

        $errorsBefore = count($this->errors);
        $path = $path->field(TranslationKey::PARAMS);
        $params = $this->readNames($string[TranslationKey::PARAMS], $path);
        foreach (array_unique(array_diff_key($params, array_unique($params))) as $repeated) {
            $this->errors[] = $path->error('repeats ' . TranslationDeclarationPath::quoted($repeated) . '.');
        }

        return count($this->errors) === $errorsBefore ? $params : null;
    }

    /**
     * A blank text is a gap in the translation and loses nothing.
     *
     * @param list<string>|null $names Declared substitution names, or null when the declaration of the string was refused
     */
    private function checkNames(string $text, ?array $names, TranslationDeclarationPath $path): void
    {
        if ($names === null || trim($text) === '') {
            return;
        }

        foreach (TranslationPlaceholders::problems($text, $names) as $problem) {
            $this->errors[] = $path->error($problem);
        }
    }

    /** @return list<string> Non-empty names from the list; whatever else it holds is reported */
    private function readNames(mixed $value, TranslationDeclarationPath $path): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->errors[] = $path->error('must be a list of names.');
            return [];
        }

        $names = [];
        foreach ($value as $position => $name) {
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            } else {
                $this->errors[] = $path->entry($position)->error('must be a non-empty string.');
            }
        }

        return $names;
    }

    /**
     * @param list<string> $fields Fields the map may have, each holding a text
     * @return array<string, string> Declared texts by field, in declaration order
     */
    private function readTexts(mixed $value, array $fields, TranslationDeclarationPath $path): array
    {
        if (!$this->isEntry($value, $fields, $path)) {
            return [];
        }

        $texts = [];
        foreach ($value as $field => $text) {
            if (!in_array($field, $fields, true)) {
                continue;
            }
            if (is_string($text)) {
                $texts[$field] = $text;
            } else {
                $this->errors[] = $path->entry($field)->error('must be a string.');
            }
        }

        return $texts;
    }

    /**
     * @param array<mixed> $owner Raw entry that may leave the map out
     * @return array<string, mixed> Entries of the map under usable keys
     */
    private function readMapField(array $owner, string $field, TranslationDeclarationPath $path): array
    {
        return array_key_exists($field, $owner) ? $this->readMap($owner[$field], $path->field($field)) : [];
    }

    /** @return array<string, mixed> Entries under usable keys; an unusable key is reported and left out */
    private function readMap(mixed $value, TranslationDeclarationPath $path): array
    {
        if (!is_array($value)) {
            $this->errors[] = $path->error('must be a map.');
            return [];
        }

        $entries = [];
        foreach ($value as $key => $entry) {
            // PHP turns a numeric-string key into an integer, so such a key is refused as well.
            if (is_string($key) && $key !== '') {
                $entries[$key] = $entry;
            } else {
                $this->errors[] = $path->entry($key)->error('needs a non-empty, non-numeric key.');
            }
        }

        return $entries;
    }

    /**
     * @param list<string> $fields Fields the entry may have
     * @return bool Whether the value is a map at all; its unknown fields are reported either way
     */
    private function isEntry(mixed $value, array $fields, TranslationDeclarationPath $path): bool
    {
        if (!is_array($value)) {
            $this->errors[] = $path->error('must be a map of ' . implode(', ', $fields) . '.');
            return false;
        }
        $this->checkFields($value, $fields, $path);

        return true;
    }

    /**
     * @param array<mixed> $entry Raw field map
     * @param list<string> $fields Fields it may have
     */
    private function checkFields(array $entry, array $fields, TranslationDeclarationPath $path): void
    {
        foreach (array_keys($entry) as $field) {
            if (!in_array($field, $fields, true)) {
                $this->errors[] = $path->error(
                    'unknown field ' . TranslationDeclarationPath::quoted($field) . ', expected ' . implode(', ', $fields) . '.',
                );
            }
        }
    }

    /**
     * @param array<mixed> $declaration Raw declaration of one catalog
     * @return array<array-key, true>|null Every key of the section, refused ones included, or null when it is not a map
     */
    private static function declaredKeys(array $declaration, string $section): ?array
    {
        if (!array_key_exists($section, $declaration)) {
            return [];
        }

        return is_array($declaration[$section]) ? array_fill_keys(array_keys($declaration[$section]), true) : null;
    }
}
