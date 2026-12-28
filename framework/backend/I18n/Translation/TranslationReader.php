<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\I18n\DTO\TranslatedNoun;
use Hilos\I18n\DTO\TranslatedString;
use Hilos\I18n\Exception\UndeclaredTranslationException;

/**
 * Reads interface texts of one catalog by key for one reader's language.
 *
 * The language comes from the caller, never from the process. A record carries the set the lookup
 * chose, or no text at all when no candidate is complete; the catalog it came from is left out.
 *
 * SCAFFOLD: no production caller yet; reading in the language of a connection builds it first (HIL-2989).
 */
final readonly class TranslationReader
{
    /**
     * @param TranslationCatalog $catalog Texts of the framework and the project
     * @param TranslationTags $tags Tags of the reader's language and of the default one
     */
    public function __construct(
        private TranslationCatalog $catalog,
        private TranslationTags $tags,
    ) {
    }

    /**
     * @param string $page Page key
     * @param string $key Key of a string the page declares
     * @return TranslatedString Chosen text with the names it takes
     * @throws UndeclaredTranslationException When no catalog declares that string of the page
     * @throws InvalidArgumentException When a tag is not canonical
     */
    public function pageString(string $page, string $key): TranslatedString
    {
        return $this->string(
            $this->catalog->page($page)?->findString($key) ?? throw UndeclaredTranslationException::forPageString($page, $key),
        );
    }

    /**
     * @param string $group Group key
     * @param string $key Key of a string the group declares
     * @return TranslatedString Chosen text with the names it takes
     * @throws UndeclaredTranslationException When no catalog declares that string of the group
     * @throws InvalidArgumentException When a tag is not canonical
     */
    public function groupString(string $group, string $key): TranslatedString
    {
        return $this->string(
            $this->catalog->group($group)?->findString($key) ?? throw UndeclaredTranslationException::forGroupString($group, $key),
        );
    }

    /**
     * @param string $key Word key
     * @return TranslatedNoun Chosen heading and plural forms
     * @throws UndeclaredTranslationException When no catalog declares the word
     * @throws InvalidArgumentException When a tag is not canonical
     */
    public function noun(string $key): TranslatedNoun
    {
        $winner = TranslationResolver::noun(
            $this->catalog->noun($key) ?? throw UndeclaredTranslationException::forNoun($key),
            $this->tags,
        )->winner;

        return new TranslatedNoun(
            key: $key,
            tag: $winner?->tag,
            title: $winner?->text->title,
            forms: $winner?->text->forms->neededOn($winner->tag),
        );
    }

    /** @throws InvalidArgumentException When a tag is not canonical */
    private function string(TranslationString $string): TranslatedString
    {
        $winner = TranslationResolver::string($string, $this->tags)->winner;

        return new TranslatedString(
            key: $string->key,
            tag: $winner?->tag,
            params: $string->params,
            number: $string->number,
            text: $winner?->text instanceof TranslationForms ? $winner->text->neededOn($winner->tag) : $winner?->text,
        );
    }
}
