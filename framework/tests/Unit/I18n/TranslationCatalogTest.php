<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n;

use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationForms;
use Hilos\I18n\Translation\TranslationSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Assembly of the framework and project declarations without DB or runtime.
 *
 * Declarations are spelled in literals: their field names are the form under test.
 */
final class TranslationCatalogTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>, string|null}> Project purpose field and what it reads as */
    public static function supplementPurposes(): iterable
    {
        yield 'purpose left out' => [[], null];
        yield 'purpose of its own' => [['purpose' => 'Shop shell: menu and greeting.'], 'Shop shell: menu and greeting.'];
    }

    /** @param array<string, string> $purpose Purpose field of the project declaration */
    #[DataProvider('supplementPurposes')]
    public function testGroupJoinsStringsAndKeepsTheTextsOfEachSourceApart(array $purpose, ?string $projectPurpose): void
    {
        $catalog = TranslationCatalog::fromDeclarations([
            'groups' => [
                'layout' => [
                    'purpose' => 'Application shell: menu and themes.',
                    'strings' => [
                        'menu_logout' => ['text' => ['en' => 'Sign out', 'ru' => 'Выход']],
                        'menu_theme' => ['text' => ['en' => 'Theme']],
                    ],
                ],
            ],
        ], [
            'groups' => [
                'presence' => ['purpose' => 'Online wording.'],
                'layout' => $purpose + [
                    'strings' => [
                        'greeting' => ['params' => ['name'], 'text' => ['en' => 'Hello, [[:name]]']],
                        'menu_logout' => ['text' => ['en' => 'Log out']],
                    ],
                ],
            ],
        ]);

        self::assertSame(['layout', 'presence'], array_column($catalog->groups(), 'key'));
        $layout = $catalog->group('layout');
        self::assertSame($catalog->groups()[0], $layout);
        self::assertSame([TranslationSource::FRAMEWORK, TranslationSource::PROJECT], $layout->sources);
        self::assertSame('Application shell: menu and themes.', $layout->purpose(TranslationSource::FRAMEWORK));
        self::assertSame($projectPurpose, $layout->purpose(TranslationSource::PROJECT));

        $strings = iterator_to_array($layout->strings);
        self::assertSame(['menu_logout', 'menu_theme', 'greeting'], array_column($strings, 'key'));
        self::assertSame([
            [TranslationSource::FRAMEWORK, TranslationSource::PROJECT],
            [TranslationSource::FRAMEWORK],
            [TranslationSource::PROJECT],
        ], array_column($strings, 'sources'));

        $logout = $layout->findString('menu_logout');
        self::assertSame('Sign out', $logout->text(TranslationSource::FRAMEWORK, 'en'));
        self::assertSame('Log out', $logout->text(TranslationSource::PROJECT, 'en'));
        self::assertSame('Выход', $logout->text(TranslationSource::FRAMEWORK, 'ru'));
        self::assertNull($logout->text(TranslationSource::PROJECT, 'ru'));
        self::assertSame('Theme', $layout->findString('menu_theme')->text(TranslationSource::FRAMEWORK, 'en'));
        self::assertSame('Hello, [[:name]]', $layout->findString('greeting')->text(TranslationSource::PROJECT, 'en'));

        self::assertSame([TranslationSource::PROJECT], $catalog->group('presence')->sources);
        self::assertSame([], iterator_to_array($catalog->group('presence')->strings));
    }

    public function testPageJoinsItsStringsAndTheWordsItNeedsFromBothSources(): void
    {
        $catalog = TranslationCatalog::fromDeclarations([
            'pages' => [
                'hilos_users' => [
                    'text' => ['en' => ['label' => 'Application users', 'breadcrumb' => 'Users', 'lead' => 'Everyone here.']],
                    'strings' => ['col_role' => ['text' => ['en' => 'Role']]],
                    'entities' => ['user', 'team', 'user'],
                ],
            ],
            'entities' => ['user' => ['en' => ['title' => 'users', 'one' => 'user', 'other' => 'users']]],
        ], [
            'pages' => [
                'members' => ['entities' => ['session']],
                'hilos_users' => [
                    'text' => ['en' => ['label' => 'Members']],
                    'strings' => [
                        'col_team' => ['text' => ['en' => 'Team']],
                        'col_role' => ['text' => ['en' => 'Position']],
                    ],
                    'entities' => ['session', 'user'],
                ],
            ],
            'entities' => [
                'team' => ['en' => ['title' => 'teams', 'one' => 'team', 'other' => 'teams']],
                'session' => [],
                'user' => ['en' => ['title' => 'members', 'one' => 'member', 'other' => 'members']],
            ],
        ]);

        self::assertSame(['hilos_users', 'members'], array_column($catalog->pages(), 'key'));
        $page = $catalog->page('hilos_users');
        self::assertSame($catalog->pages()[0], $page);
        self::assertSame([TranslationSource::FRAMEWORK, TranslationSource::PROJECT], $page->sources);
        self::assertSame(['user', 'team', 'session'], $page->nounKeys);
        self::assertSame(['col_role', 'col_team'], array_column(iterator_to_array($page->strings), 'key'));
        self::assertSame('Role', $page->findString('col_role')->text(TranslationSource::FRAMEWORK, 'en'));
        self::assertSame('Position', $page->findString('col_role')->text(TranslationSource::PROJECT, 'en'));
        self::assertSame('Application users', $page->text(TranslationSource::FRAMEWORK, 'en')->label);
        self::assertSame('Members', $page->text(TranslationSource::PROJECT, 'en')->label);
        self::assertNull($page->text(TranslationSource::PROJECT, 'en')->breadcrumb);
        self::assertNull($page->text(TranslationSource::PROJECT, 'en')->lead);

        self::assertSame(['user', 'team', 'session'], array_column($catalog->nouns(), 'key'));
        self::assertSame($catalog->nouns()[0], $catalog->noun('user'));
        self::assertSame([
            [TranslationSource::FRAMEWORK, TranslationSource::PROJECT],
            [TranslationSource::PROJECT],
            [TranslationSource::PROJECT],
        ], array_column($catalog->nouns(), 'sources'));
        self::assertSame('users', $catalog->noun('user')->text(TranslationSource::FRAMEWORK, 'en')->title);
        self::assertSame('members', $catalog->noun('user')->text(TranslationSource::PROJECT, 'en')->title);
    }

    public function testSameNameInDifferentPlacesIsIndependent(): void
    {
        $catalog = TranslationCatalog::fromDeclarations([
            'pages' => [
                'session' => ['strings' => ['title' => ['text' => ['en' => 'Page of a session']]]],
                'sessions' => ['strings' => ['title' => ['params' => ['name'], 'text' => ['en' => 'Sessions of [[:name]]']]]],
            ],
            'entities' => ['session' => ['en' => ['title' => 'sessions']]],
        ], [
            'groups' => [
                'session' => [
                    'purpose' => 'Session reminders.',
                    'strings' => ['title' => [
                        'params' => ['count'],
                        'number' => 'count',
                        'text' => ['en' => ['one' => '[[:count]] session', 'other' => '[[:count]] sessions']],
                    ]],
                ],
            ],
        ]);

        $onPage = $catalog->page('session')->findString('title');
        self::assertSame('Page of a session', $onPage->text(TranslationSource::FRAMEWORK, 'en'));
        self::assertSame([], $onPage->params);
        self::assertFalse($onPage->isCounted());
        self::assertSame(['name'], $catalog->page('sessions')->findString('title')->params);

        $inGroup = $catalog->group('session')->findString('title');
        self::assertSame([TranslationSource::PROJECT], $inGroup->sources);
        self::assertTrue($inGroup->isCounted());
        self::assertSame('count', $inGroup->number);
        self::assertNull($inGroup->text(TranslationSource::FRAMEWORK, 'en'));

        self::assertSame([TranslationSource::FRAMEWORK], $catalog->noun('session')->sources);
        self::assertSame('sessions', $catalog->noun('session')->text(TranslationSource::FRAMEWORK, 'en')->title);
        self::assertNull($catalog->noun('sessions'));
        self::assertNull($catalog->group('sessions'));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>, string|null}> Compatible pairs */
    public static function compatibleRedeclarations(): iterable
    {
        yield 'simple string with its names reordered' => [
            ['params' => ['name', 'team'], 'text' => ['en' => 'From [[:name]] to [[:team]]']],
            ['params' => ['team', 'name'], 'text' => ['en' => 'To [[:team]] from [[:name]]']],
            ['name', 'team'],
            null,
        ];
        yield 'counted phrase with its names reordered' => [
            ['params' => ['count', 'name'], 'number' => 'count', 'text' => ['en' => ['one' => '[[:name]]: [[:count]] file']]],
            ['params' => ['name', 'count'], 'number' => 'count', 'text' => ['en' => ['one' => '[[:count]] file of [[:name]]']]],
            ['count', 'name'],
            'count',
        ];
        yield 'name in brackets of its own and a name used twice' => [
            ['params' => ['name'], 'text' => ['en' => '[[[:name]][:]']],
            ['params' => ['name'], 'text' => ['en' => '[[:name]], is that you, [[:name]]?']],
            ['name'],
            null,
        ];
        yield 'names left out and declared empty' => [
            ['text' => ['en' => 'Sign out']],
            ['params' => [], 'text' => ['en' => 'Log out']],
            [],
            null,
        ];
    }

    /**
     * @param array<string, mixed> $framework Framework declaration of the string
     * @param array<string, mixed> $project Project declaration of the same string
     * @param list<string> $params Names of the joined string
     */
    #[DataProvider('compatibleRedeclarations')]
    public function testCompatibleRedeclarationKeepsBothTexts(array $framework, array $project, array $params, ?string $number): void
    {
        $string = TranslationCatalog::fromDeclarations(
            ['pages' => ['hilos_users' => ['strings' => ['line' => $framework]]]],
            ['pages' => ['hilos_users' => ['strings' => ['line' => $project]]]],
        )->page('hilos_users')->findString('line');

        self::assertSame($params, $string->params);
        self::assertSame($number, $string->number);
        foreach ([[TranslationSource::FRAMEWORK, $framework], [TranslationSource::PROJECT, $project]] as [$source, $declared]) {
            $text = $string->text($source, 'en');
            self::assertSame($declared['text']['en'], $text instanceof TranslationForms ? $text->toArray() : $text);
        }
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, array<string, string>}> Partial sets by place */
    public static function partialSets(): iterable
    {
        yield 'variant holds the form its base lacks' => [
            ['one' => 'сессия', 'few' => 'сессии'],
            ['many' => 'сессий'],
            ['one' => 'сеанс', 'few' => 'сеанса', 'many' => 'сеансов'],
        ];
        yield 'variant is declared without a single form' => [
            ['one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий'],
            [],
            ['few' => 'сеанса'],
        ];
        yield 'equal and empty texts stay separate forms' => [
            ['one' => 'сессия', 'few' => 'сессия', 'many' => ''],
            ['zero' => 'сессий', 'two' => 'сессии', 'other' => 'сессии'],
            ['one' => 'сеанс'],
        ];
    }

    /**
     * @param array<string, string> $projectBase Forms the project declares on ru
     * @param array<string, string> $projectVariant Forms the project declares on ru-RU
     * @param array<string, string> $frameworkBase Forms the framework declares on ru
     */
    #[DataProvider('partialSets')]
    public function testPartialSetIsNotCompletedFromAnotherTagOrSource(
        array $projectBase,
        array $projectVariant,
        array $frameworkBase,
    ): void {
        // A phrase names its count in every form that is not empty.
        $counted = static fn(array $forms): array => array_map(
            static fn(string $text): string => $text === '' ? '' : "[[:count]] {$text}",
            $forms,
        );
        $phrase = static fn(array $texts): array => [
            'params' => ['count'],
            'number' => 'count',
            'text' => array_map($counted, $texts),
        ];
        $catalog = TranslationCatalog::fromDeclarations([
            'entities' => ['session' => ['ru' => ['title' => 'сеансы'] + $frameworkBase]],
            'groups' => ['layout' => ['purpose' => 'Shell.', 'strings' => ['open' => $phrase(['ru' => $frameworkBase])]]],
        ], [
            'entities' => ['session' => ['ru' => ['title' => 'сессии'] + $projectBase, 'ru-RU' => $projectVariant]],
            'groups' => ['layout' => ['strings' => ['open' => $phrase(['ru' => $projectBase, 'ru-RU' => $projectVariant])]]],
        ]);

        $noun = $catalog->noun('session');
        $string = $catalog->group('layout')->findString('open');
        foreach ([
            [TranslationSource::FRAMEWORK, 'ru', 'сеансы', $frameworkBase],
            [TranslationSource::PROJECT, 'ru', 'сессии', $projectBase],
            [TranslationSource::PROJECT, 'ru-RU', null, $projectVariant],
        ] as [$source, $tag, $title, $forms]) {
            self::assertSame($title, $noun->text($source, $tag)->title);
            self::assertSame($forms, $noun->text($source, $tag)->forms->toArray());
            self::assertSame($counted($forms), $string->text($source, $tag)->toArray());
            foreach (['zero', 'one', 'two', 'few', 'many', 'other'] as $form) {
                self::assertSame($counted($forms)[$form] ?? null, $string->text($source, $tag)->find($form));
            }
        }
        self::assertNull($noun->text(TranslationSource::FRAMEWORK, 'ru-RU'));
        self::assertNull($string->text(TranslationSource::FRAMEWORK, 'ru-RU'));
    }

    /** @return iterable<string, array{array<string, string>, string|null, string|null, string|null}> Page text and its three fields */
    public static function pageTexts(): iterable
    {
        yield 'breadcrumb left out' => [['label' => 'Profile', 'lead' => 'Your data.'], 'Profile', null, 'Your data.'];
        yield 'breadcrumb declared empty' => [['label' => 'Profile', 'breadcrumb' => ''], 'Profile', '', null];
        yield 'label left out' => [['breadcrumb' => 'Me'], null, 'Me', null];
        yield 'label and lead declared empty' => [['label' => '', 'lead' => ''], '', null, ''];
        yield 'nothing declared' => [[], null, null, null];
    }

    /** @param array<string, string> $text Page text the project declares on ru */
    #[DataProvider('pageTexts')]
    public function testPageTextTellsAnAbsentFieldFromAnEmptyOne(
        array $text,
        ?string $label,
        ?string $breadcrumb,
        ?string $lead,
    ): void {
        $page = TranslationCatalog::fromDeclarations(
            ['pages' => ['profile' => ['text' => ['ru' => ['label' => 'Профиль', 'breadcrumb' => 'Вы', 'lead' => 'О вас.']]]]],
            ['pages' => ['profile' => ['text' => ['ru' => $text]]]],
        )->page('profile');

        $declared = $page->text(TranslationSource::PROJECT, 'ru');
        self::assertSame($label, $declared->label);
        self::assertSame($breadcrumb, $declared->breadcrumb);
        self::assertSame($lead, $declared->lead);
        self::assertSame('Вы', $page->text(TranslationSource::FRAMEWORK, 'ru')->breadcrumb);
        self::assertNull($page->text(TranslationSource::PROJECT, 'en'));
    }

    public function testDeclaredKeyWithoutTextsDiffersFromAnAbsentOneAndTagsStayAsWritten(): void
    {
        $empty = TranslationCatalog::fromDeclarations([], []);
        self::assertSame([], $empty->pages());
        self::assertSame([], $empty->nouns());
        self::assertSame([], $empty->groups());

        $catalog = TranslationCatalog::fromDeclarations([], [
            'pages' => ['draft' => [], 'about' => ['text' => [], 'strings' => ['later' => [], 'soon' => ['text' => []]]]],
            'entities' => ['order' => [], 'user' => ['en_GB' => ['title' => 'users'], 'xx-yy' => []]],
            'groups' => ['layout' => ['purpose' => 'Shell.', 'strings' => ['hint' => ['text' => ['en_GB' => 'Lift', 'pt-BR' => '']]]]],
        ]);

        self::assertSame([TranslationSource::PROJECT], $catalog->page('draft')->sources);
        self::assertSame([], $catalog->page('about')->tags(TranslationSource::PROJECT));
        self::assertSame(['later', 'soon'], array_column(iterator_to_array($catalog->page('about')->strings), 'key'));
        self::assertSame([], $catalog->page('about')->findString('later')->tags(TranslationSource::PROJECT));
        self::assertNull($catalog->page('about')->findString('never'));
        self::assertNull($catalog->page('About'));
        self::assertSame([], $catalog->noun('order')->tags(TranslationSource::PROJECT));
        self::assertNull($catalog->noun('orders'));
        self::assertNull($catalog->group('missing'));

        $noun = $catalog->noun('user');
        self::assertSame(['en_GB', 'xx-yy'], $noun->tags(TranslationSource::PROJECT));
        self::assertSame([], $noun->tags(TranslationSource::FRAMEWORK));
        self::assertSame('users', $noun->text(TranslationSource::PROJECT, 'en_GB')->title);
        self::assertNull($noun->text(TranslationSource::PROJECT, 'en-GB'));

        $hint = $catalog->group('layout')->findString('hint');
        self::assertSame(['en_GB', 'pt-BR'], $hint->tags(TranslationSource::PROJECT));
        self::assertNull($hint->text(TranslationSource::PROJECT, 'en-GB'));
        self::assertSame('', $hint->text(TranslationSource::PROJECT, 'pt-BR'));
        self::assertNull($hint->text(TranslationSource::PROJECT, 'pt'));
    }
}
