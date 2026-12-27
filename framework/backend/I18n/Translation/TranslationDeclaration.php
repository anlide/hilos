<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

/**
 * One source's declaration after its own form was checked.
 *
 * Records hold only what was readable. The key sets also name what was declared and refused, so
 * that comparing the two sources does not report one mistake twice.
 *
 * @internal Between TranslationDeclarationReader and TranslationCatalog.
 */
final readonly class TranslationDeclaration
{
    /**
     * @param array<string, TranslationPage> $pages Readable pages by key
     * @param array<string, TranslationNoun> $nouns Readable words by key
     * @param array<string, TranslationGroup> $groups Readable groups by key
     * @param array<array-key, true>|null $nounKeys Every declared word key, or null when the section is unreadable
     * @param array<array-key, true>|null $groupKeys Every declared group key, or null when the section is unreadable
     * @param list<string> $groupsWithoutPurpose Keys of the groups that leave the purpose out
     * @param list<string> $errors Diagnostics of this source in check order
     */
    public function __construct(
        public array $pages,
        public array $nouns,
        public array $groups,
        public ?array $nounKeys,
        public ?array $groupKeys,
        public array $groupsWithoutPurpose,
        public array $errors,
    ) {
    }
}
