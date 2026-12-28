<?php

declare(strict_types=1);

namespace Hilos\I18n\Exception;

use Hilos\I18n\Translation\TranslationDeclarationPath;

/** The calling code asked for an interface text that no catalog declares. */
final class UndeclaredTranslationException extends TranslationCatalogException
{
    /**
     * @param string $page Page key
     * @param string $key String key inside the page
     * @return self Refusal naming both, whichever of them is undeclared
     */
    public static function forPageString(string $page, string $key): self
    {
        return new self(
            'No catalog declares the string ' . TranslationDeclarationPath::quoted($key)
            . ' of the page ' . TranslationDeclarationPath::quoted($page) . '.',
        );
    }

    /**
     * @param string $group Group key
     * @param string $key String key inside the group
     * @return self Refusal naming both, whichever of them is undeclared
     */
    public static function forGroupString(string $group, string $key): self
    {
        return new self(
            'No catalog declares the string ' . TranslationDeclarationPath::quoted($key)
            . ' of the group ' . TranslationDeclarationPath::quoted($group) . '.',
        );
    }

    /**
     * @param string $key Word key
     * @return self Refusal naming the word
     */
    public static function forNoun(string $key): self
    {
        return new self('No catalog declares the word ' . TranslationDeclarationPath::quoted($key) . '.');
    }
}
