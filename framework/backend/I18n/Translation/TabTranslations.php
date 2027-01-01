<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\View\Item\Locale;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\I18n\DefaultLanguage;
use Hilos\I18n\Exception\TranslationCatalogException;
use Hilos\I18n\Exception\TranslationDeclarationException;

/** Interface translation context for one response to one connection. */
final readonly class TabTranslations
{
    public TranslationReader $reader;

    /**
     * @param TranslationCatalog $catalog Texts of the framework and the project
     * @param TranslationTags $tags Tags for the connection and the default language
     * @param int $languageId Primary id of the tab's language
     * @param ?int $variantLocaleId Primary id of a regional locale of that language, or null
     */
    private function __construct(
        public TranslationCatalog $catalog,
        public TranslationTags $tags,
        public int $languageId,
        public ?int $variantLocaleId,
    ) {
        $this->reader = new TranslationReader($catalog, $tags);
    }

    /**
     * Build a fresh context for each response from the language and locale recorded for its recipient.
     *
     * @param string $acceptKey Connection key of the recipient
     * @return self|null Context for the current membership, or null without I18N, an accepted language or the required rows
     * @throws TranslationCatalogException When the project's catalog provider cannot be read
     * @throws TranslationDeclarationException When a catalog declaration is malformed or incompatible
     * @throws EnvException When the default language key is absent from the environment catalog
     * @throws EnvInvalidValueException When the default language code is absent or unknown
     * @throws DatabaseException When reading the language or locale reference fails
     * @throws ItemNotFoundException When a reference row vanishes between its lookup and its read
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type or a tag is invalid
     */
    public static function forConnection(string $acceptKey): ?self
    {
        $catalog = Hilos::translationCatalog();
        if ($catalog === null) {
            return null;
        }

        $row = Hilos::$rt?->sessionConnectionsSource()?->get($acceptKey);
        if ($row?->languageId === null || $row->translationGeneration !== $row->membershipGeneration) {
            return null;
        }

        return self::forDecision($catalog, $row->languageId, $row->translationVariantId);
    }

    /**
     * @param TranslationCatalog $catalog Catalog supplying the requested texts
     * @param ?int $languageId Accepted language, absent when the tab has no translation context
     * @param ?int $variantLocaleId Accepted text variant, independent of the tab's formatting locale
     * @return ?self Reader context for this pair, or null without a language or the required rows
     * @throws EnvException When the default language key is absent from the environment catalog
     * @throws EnvInvalidValueException When the default language code is absent or unknown
     * @throws DatabaseException When reading the language or locale reference fails
     * @throws ItemNotFoundException When a reference row vanishes between its lookup and its read
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type or a tag is invalid
     */
    public static function forDecision(TranslationCatalog $catalog, ?int $languageId, ?int $variantLocaleId): ?self
    {
        if ($languageId === null) {
            return null;
        }
        $language = Hilos::$db->languages[$languageId] ?? null;
        if ($language === null) {
            return null;
        }

        $defaultCode = DefaultLanguage::code();
        if (!isset(Hilos::$db->languages[$defaultCode])) {
            return null;
        }

        $variantLocale = self::variantLocale($languageId, $variantLocaleId);

        return new self(
            $catalog,
            new TranslationTags($language->code, $variantLocale?->code, $defaultCode),
            $languageId,
            $variantLocale?->id,
        );
    }

    /**
     * @param ?int $languageId Language of the texts
     * @param ?int $localeId Candidate locale, which may supply formats in a different language
     * @return ?Locale Regional variant of this language, or null for base translations
     * @throws DatabaseException When reading the locale reference fails
     * @throws ItemNotFoundException When a locale disappears during lookup
     * @throws LogicException When collection classes are not configured
     * @throws InvalidArgumentException When a loaded object has the wrong type
     */
    public static function variantLocale(?int $languageId, ?int $localeId): ?Locale
    {
        if ($languageId === null || $localeId === null) {
            return null;
        }
        $locale = Hilos::$db->locales[$localeId] ?? null;

        return $locale !== null && $locale->languageId === $languageId && $locale->countryId !== null ? $locale : null;
    }
}
