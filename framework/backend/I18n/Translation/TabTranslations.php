<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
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
     * SCAFFOLD: navigation (HIL-2990), page strings and words (HIL-2991), and groups (HIL-2992) will call this.
     *
     * @param string $acceptKey Connection key of the recipient
     * @return self|null Translation context, or null without I18N or the required connection and language rows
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
        if ($row?->languageId === null) {
            return null;
        }

        $language = Hilos::$db->languages[$row->languageId] ?? null;
        if ($language === null) {
            return null;
        }

        $defaultCode = DefaultLanguage::code();
        if (!isset(Hilos::$db->languages[$defaultCode])) {
            return null;
        }

        $locale = Hilos::$db->locales[$row->localeId] ?? null;
        $variantLocale = $locale !== null && $locale->languageId === $row->languageId && $locale->countryId !== null
            ? $locale
            : null;

        return new self(
            $catalog,
            new TranslationTags($language->code, $variantLocale?->code, $defaultCode),
            $row->languageId,
            $variantLocale?->id,
        );
    }
}
