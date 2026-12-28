<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/** Substitutions of an interface text, written [[:name]]. */
final class TranslationPlaceholders
{
    private const string OPENING = '[[:';
    private const string PATTERN = '/\[\[:(.*?)\]\]/s';

    /**
     * A name may repeat and stand in any order; each declared one has to be there.
     *
     * @param string $text Text as its author wrote it
     * @param list<string> $params Declared substitution names
     * @return list<string> What is wrong with the names in the text, empty when they agree
     */
    public static function problems(string $text, array $params): array
    {
        preg_match_all(self::PATTERN, $text, $matches);
        $used = array_unique($matches[1]);

        $problems = [];
        foreach (array_diff($params, $used) as $name) {
            $problems[] = 'loses the declared name ' . TranslationDeclarationPath::quoted($name) . '.';
        }
        foreach (array_diff($used, $params) as $name) {
            $problems[] = 'uses the undeclared name ' . TranslationDeclarationPath::quoted($name) . '.';
        }
        // The space keeps brackets on both sides of a substitution from meeting into a new opening.
        if (str_contains(preg_replace(self::PATTERN, ' ', $text), self::OPENING)) {
            $problems[] = 'leaves "' . self::OPENING . '" unclosed.';
        }

        return $problems;
    }

    /**
     * Inserts the values as they are in one pass: a value that reads like a substitution is not expanded.
     *
     * @param string $text Text with substitutions
     * @param array<string, string> $values Ready texts by name
     * @return string Plain text
     */
    public static function fill(string $text, array $values): string
    {
        $pairs = [];
        foreach ($values as $name => $value) {
            $pairs[self::OPENING . $name . ']]'] = $value;
        }

        return strtr($text, $pairs);
    }
}
