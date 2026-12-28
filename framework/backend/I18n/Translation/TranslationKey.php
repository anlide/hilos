<?php

declare(strict_types=1);

namespace Hilos\I18n\Translation;

use Hilos\I18n\IntegerForm;

/**
 * Field names of a translation catalog declaration.
 *
 * The names between them are the author's own: page, word, group and string keys, and tags.
 *
 * @see TranslationCatalog
 */
final class TranslationKey
{
    /** @var string Catalog section: page declarations by page key */
    public const string PAGES = 'pages';

    /** @var string Catalog section: words by word key; in a page, the list of word keys it needs */
    public const string ENTITIES = 'entities';

    /** @var string Catalog section: groups of shared strings by group key */
    public const string GROUPS = 'groups';

    /** @var string Page or string: its texts by tag */
    public const string TEXT = 'text';

    /** @var string Page or group: its own strings by string key */
    public const string STRINGS = 'strings';

    /** @var string Page text: heading of the page */
    public const string LABEL = 'label';

    /** @var string Page text: breadcrumb caption; an empty one omits the link, an absent one does not */
    public const string BREADCRUMB = 'breadcrumb';

    /** @var string Page text: one-line description under the heading */
    public const string LEAD = 'lead';

    /** @var string Group: note for the translator on where the strings are used */
    public const string PURPOSE = 'purpose';

    /** @var string String: list of the substitution names, all of which every text of it uses */
    public const string PARAMS = 'params';

    /** @var string String: the one parameter whose count selects the plural form */
    public const string NUMBER = 'number';

    /** @var string Word: its form in a heading, outside the plural forms */
    public const string TITLE = 'title';

    /** @var string Plural form: zero */
    public const string ZERO = IntegerForm::ZERO->value;

    /** @var string Plural form: one */
    public const string ONE = IntegerForm::ONE->value;

    /** @var string Plural form: two */
    public const string TWO = IntegerForm::TWO->value;

    /** @var string Plural form: few */
    public const string FEW = IntegerForm::FEW->value;

    /** @var string Plural form: many */
    public const string MANY = IntegerForm::MANY->value;

    /** @var string Plural form: other */
    public const string OTHER = IntegerForm::OTHER->value;

    /** @var list<string> Every plural form a declaration may name; which of them a language needs is not decided here */
    public const array FORMS = [
        self::ZERO,
        self::ONE,
        self::TWO,
        self::FEW,
        self::MANY,
        self::OTHER,
    ];
}
