<?php

declare(strict_types=1);

namespace Hilos\I18n\DTO;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\I18n\Exception\UndeclaredTranslationException;
use Hilos\I18n\Translation\TranslationPage;
use Hilos\I18n\Translation\TranslationReader;

/** Immutable page translation set assembled for one subscription; arrays are wire boundary shapes. */
final readonly class PageTranslations
{
    public const string WIRE_KEY = 'pageTranslations';
    public const string STRINGS = 'strings';
    public const string NOUNS = 'nouns';

    /**
     * @param list<TranslatedString> $strings Resolved strings of the page in catalog order
     * @param list<TranslatedNoun> $nouns Resolved words of the page in catalog order
     */
    public function __construct(
        public array $strings,
        public array $nouns,
    ) {
    }

    /**
     * Collects only the strings and words declared directly on the page, in catalog order.
     *
     * @param TranslationPage $page Page declaration from the catalog
     * @param TranslationReader $reader Reader bound to the catalog and target language tags
     * @return self Resolved strings and words of the page
     * @throws UndeclaredTranslationException When the reader's catalog lacks a string or word declared by the page
     * @throws InvalidArgumentException When a tag is not canonical
     */
    public static function fromPage(TranslationPage $page, TranslationReader $reader): self
    {
        $strings = [];
        foreach ($page->strings as $string) {
            $strings[] = $reader->pageString($page->key, $string->key);
        }

        $nouns = [];
        foreach ($page->nounKeys as $nounKey) {
            $nouns[] = $reader->noun($nounKey);
        }

        return new self($strings, $nouns);
    }

    /**
     * @return array{
     *     strings: list<array<string, mixed>>,
     *     nouns: list<array<string, mixed>>
     * } Page translations as wire rows
     */
    public function toArray(): array
    {
        return [
            self::STRINGS => array_map(static fn (TranslatedString $string): array => $string->toArray(), $this->strings),
            self::NOUNS => array_map(static fn (TranslatedNoun $noun): array => $noun->toArray(), $this->nouns),
        ];
    }
}
