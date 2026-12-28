<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Closure;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\I18n\IntegerForms;

/**
 * Chooses one complete translation for one page, word or string of the catalog.
 *
 * The active language is searched before the default one, within a language the project before the
 * framework, within a catalog the variant before the base tag. The winner supplies every field: a
 * field it lacks is never taken from another source or tag.
 *
 * SCAFFOLD: no production caller yet; reading a text by its key calls it first (HIL-110).
 */
final class TranslationResolver
{
    /** @var list<TranslationSource> Catalogs in the order they are searched within one language */
    private const array SOURCES = [TranslationSource::PROJECT, TranslationSource::FRAMEWORK];

    /**
     * A page needs its heading alone; the breadcrumb and the lead stay as declared, absent or empty.
     *
     * @param TranslationPage $page Page of the catalog
     * @param TranslationTags $tags Tags to search
     * @return TranslationResolution<TranslationPageText> Chosen page text and the candidates passed over
     */
    public static function page(TranslationPage $page, TranslationTags $tags): TranslationResolution
    {
        return self::resolve(
            $page,
            $tags,
            static fn(TranslationPageText $text): array => [TranslationKey::LABEL => $text->label],
        );
    }

    /**
     * A word needs its heading and every plural form of the candidate's own tag.
     *
     * @param TranslationNoun $noun Word of the catalog
     * @param TranslationTags $tags Tags to search
     * @return TranslationResolution<TranslationNounText> Chosen word and the candidates passed over
     * @throws InvalidArgumentException When a tag is not canonical
     */
    public static function noun(TranslationNoun $noun, TranslationTags $tags): TranslationResolution
    {
        return self::resolve(
            $noun,
            $tags,
            static fn(TranslationNounText $text, string $tag): array => [
                TranslationKey::TITLE => $text->title,
                ...self::requiredForms($text->forms, $tag),
            ],
        );
    }

    /**
     * A counted phrase needs every plural form of the candidate's own tag, a simple string its text.
     *
     * @param TranslationString $string String of a page or a group
     * @param TranslationTags $tags Tags to search
     * @return TranslationResolution<string|TranslationForms> Chosen text or forms and the candidates passed over
     * @throws InvalidArgumentException When a tag is not canonical
     */
    public static function string(TranslationString $string, TranslationTags $tags): TranslationResolution
    {
        return self::resolve(
            $string,
            $tags,
            $string->isCounted()
                ? self::requiredForms(...)
                : static fn(string $text): array => [TranslationKey::TEXT => $text],
        );
    }

    /**
     * @param TranslationPage|TranslationNoun|TranslationString $translation Record to search
     * @param TranslationTags $tags Tags to search
     * @param Closure(mixed, string): array<string, string|null> $required Fields a declared text needs on its tag by name
     * @return TranslationResolution First complete candidate and those passed over before it
     */
    private static function resolve(
        TranslationPage|TranslationNoun|TranslationString $translation,
        TranslationTags $tags,
        Closure $required,
    ): TranslationResolution {
        $skipped = [];
        foreach ($tags->byLanguage() as $languageTags) {
            foreach (self::SOURCES as $source) {
                foreach ($languageTags as $tag) {
                    $text = $translation->text($source, $tag);
                    if ($text === null) {
                        $skipped[] = new TranslationSkip($source, $tag, TranslationSkipReason::NOT_DECLARED, []);
                        continue;
                    }

                    $missing = array_keys(array_filter(
                        $required($text, $tag),
                        static fn(?string $field): bool => $field === null || trim($field) === '',
                    ));
                    if ($missing === []) {
                        return new TranslationResolution($translation->key, new TranslationWinner($source, $tag, $text), $skipped);
                    }
                    $skipped[] = new TranslationSkip($source, $tag, TranslationSkipReason::INCOMPLETE, $missing);
                }
            }
        }

        return new TranslationResolution($translation->key, null, $skipped);
    }

    /**
     * @param TranslationForms $forms Declared forms
     * @param string $tag Tag they are declared on
     * @return array<string, string|null> Text of each form the tag needs, in CLDR order
     * @throws InvalidArgumentException When the tag is not canonical
     */
    private static function requiredForms(TranslationForms $forms, string $tag): array
    {
        $required = [];
        foreach (IntegerForms::forms($tag) as $form) {
            $required[$form->value] = $forms->find($form->value);
        }

        return $required;
    }
}
