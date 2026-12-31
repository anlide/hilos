<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\DTO;

use Hilos\I18n\DTO\PageTranslations;
use Hilos\I18n\DTO\TranslatedNoun;
use Hilos\I18n\DTO\TranslatedString;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationReader;
use Hilos\I18n\Translation\TranslationStrings;
use Hilos\I18n\Translation\TranslationTags;
use PHPUnit\Framework\TestCase;

/** Assembled page translation sets keep catalog order, whole-winner rules, empty sides, and own-page scope. */
final class PageTranslationsTest extends TestCase
{
    /** Merges framework and project entries in catalog order, keeps one shared word, and excludes foreign keys. */
    public function testMergesFrameworkAndProjectInCatalogOrderWithoutDuplicatesOrForeignKeys(): void
    {
        $catalog = TranslationCatalog::fromDeclarations(
            [
                'pages' => [
                    'members' => [
                        'text' => [
                            'en' => ['label' => 'Members', 'breadcrumb' => 'Members', 'lead' => 'All members'],
                        ],
                        'strings' => [
                            'search' => ['text' => ['en' => 'Framework search', 'ru' => 'Поиск фреймворка']],
                            'fw_only' => ['text' => ['en' => 'Built-in hint', 'ru' => 'Подсказка фреймворка']],
                        ],
                        'entities' => ['user', 'team', 'user'],
                    ],
                    'neighbor' => [
                        'strings' => [
                            'neighbor_only' => ['text' => ['en' => 'Neighbor string', 'ru' => 'Чужая строка']],
                        ],
                        'entities' => ['invoice'],
                    ],
                ],
                'groups' => [
                    'layout' => [
                        'purpose' => 'Shell.',
                        'strings' => [
                            'menu_logout' => ['text' => ['en' => 'Sign out', 'ru' => 'Выйти']],
                        ],
                    ],
                ],
                'entities' => [
                    'user' => [
                        'en' => ['title' => 'Users', 'one' => 'user', 'other' => 'users'],
                        'ru' => [
                            'title' => 'Пользователи (ф)',
                            'one' => 'пользователь (ф)',
                            'few' => 'пользователя (ф)',
                            'many' => 'пользователей (ф)',
                        ],
                    ],
                    'team' => [
                        'en' => ['title' => 'Teams', 'one' => 'team', 'other' => 'teams'],
                        'ru' => ['title' => 'Команды', 'one' => 'команда', 'few' => 'команды', 'many' => 'команд'],
                    ],
                    'invoice' => ['en' => ['title' => 'Invoices', 'one' => 'invoice', 'other' => 'invoices']],
                    'orphan' => ['en' => ['title' => 'Orphans', 'one' => 'orphan', 'other' => 'orphans']],
                ],
            ],
            [
                'pages' => [
                    'members' => [
                        'strings' => [
                            'project_only' => ['text' => ['en' => 'Project notice', 'ru' => 'Заметка проекта']],
                            'search' => ['text' => ['ru' => 'Поиск проекта']],
                        ],
                        'entities' => ['session', 'user', 'team'],
                    ],
                    'neighbor' => [
                        'strings' => [
                            'neighbor_project' => ['text' => ['ru' => 'Чужой проект']],
                        ],
                    ],
                ],
                'entities' => [
                    'user' => [
                        'ru' => [
                            'title' => 'Участники',
                            'one' => 'участник',
                            'few' => 'участника',
                            'many' => 'участников',
                        ],
                    ],
                    'session' => [
                        'en' => ['title' => 'Sessions', 'one' => 'session', 'other' => 'sessions'],
                        'ru' => ['title' => 'Сессии', 'one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий'],
                    ],
                ],
            ],
        );

        $page = $catalog->page('members');
        self::assertNotNull($page);

        $translations = PageTranslations::fromPage($page, new TranslationReader($catalog, new TranslationTags('ru', null, 'en')));

        self::assertSame('pageTranslations', PageTranslations::WIRE_KEY);
        self::assertSame('strings', PageTranslations::STRINGS);
        self::assertSame('nouns', PageTranslations::NOUNS);
        self::assertSame(
            ['search', 'fw_only', 'project_only'],
            array_map(static fn (TranslatedString $string): string => $string->key, $translations->strings),
        );
        self::assertSame(
            ['user', 'team', 'session'],
            array_map(static fn (TranslatedNoun $noun): string => $noun->key, $translations->nouns),
        );
        self::assertSame([
            'strings' => [
                ['key' => 'search', 'tag' => 'ru', 'params' => [], 'number' => null, 'text' => 'Поиск проекта'],
                ['key' => 'fw_only', 'tag' => 'ru', 'params' => [], 'number' => null, 'text' => 'Подсказка фреймворка'],
                ['key' => 'project_only', 'tag' => 'ru', 'params' => [], 'number' => null, 'text' => 'Заметка проекта'],
            ],
            'nouns' => [
                [
                    'key' => 'user',
                    'tag' => 'ru',
                    'title' => 'Участники',
                    'forms' => ['one' => 'участник', 'few' => 'участника', 'many' => 'участников'],
                ],
                [
                    'key' => 'team',
                    'tag' => 'ru',
                    'title' => 'Команды',
                    'forms' => ['one' => 'команда', 'few' => 'команды', 'many' => 'команд'],
                ],
                [
                    'key' => 'session',
                    'tag' => 'ru',
                    'title' => 'Сессии',
                    'forms' => ['one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий'],
                ],
            ],
        ], $translations->toArray());
    }

    /** Resolves counted phrases and words with distinct whole winners and keeps missing entries with declared names. */
    public function testAssemblesCountedPhraseAndNounWithDifferentWholeWinnersAndMissingTranslations(): void
    {
        $catalog = TranslationCatalog::fromDeclarations(
            [
                'pages' => [
                    'inbox' => [
                        'strings' => [
                            'unread_summary' => [
                                'params' => ['count', 'folder'],
                                'number' => 'count',
                                'text' => [
                                    'en' => [
                                        'one' => '[[:folder]]: [[:count]] unread',
                                        'other' => '[[:folder]]: [[:count]] unread items',
                                    ],
                                    'ru' => [
                                        'one' => '[[:folder]]: [[:count]] новое',
                                        'few' => '[[:folder]]: [[:count]] новых (ф)',
                                        'many' => '[[:folder]]: [[:count]] новых',
                                    ],
                                ],
                            ],
                            'pending_quota' => [
                                'params' => ['count', 'limit'],
                                'number' => 'count',
                                'text' => [
                                    'ru' => [
                                        'one' => '[[:count]] из [[:limit]]',
                                        'few' => '[[:count]] из [[:limit]] (few)',
                                    ],
                                ],
                            ],
                            'empty_notice' => [
                                'params' => ['name'],
                                'text' => ['fr' => 'Bonjour, [[:name]]'],
                            ],
                        ],
                        'entities' => ['session', 'quota', 'archive'],
                    ],
                ],
                'entities' => [
                    'session' => [
                        'ru' => ['title' => 'Сеансы', 'one' => 'сеанс', 'few' => 'сеанса', 'many' => 'сеансов'],
                    ],
                    'quota' => [
                        'en' => ['title' => 'Quotas', 'one' => 'quota', 'other' => 'quotas'],
                    ],
                    'archive' => [
                        'ru' => ['title' => 'Архивы', 'one' => 'архив', 'many' => 'архивов'],
                    ],
                ],
            ],
            [
                'pages' => [
                    'inbox' => [
                        'strings' => [
                            'unread_summary' => [
                                'params' => ['count', 'folder'],
                                'number' => 'count',
                                'text' => [
                                    'ru-KZ' => [
                                        'one' => '[[:folder]]: [[:count]] не прочитано',
                                        'many' => '[[:folder]]: [[:count]] не прочитано (KZ)',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                'entities' => [
                    'session' => [
                        'ru-KZ' => [
                            'title' => 'Сессии KZ',
                            'one' => 'сессия KZ',
                            'few' => 'сессии KZ',
                            'many' => 'сессий KZ',
                        ],
                    ],
                    'quota' => [
                        'ru-KZ' => ['one' => 'квота', 'few' => 'квоты', 'many' => 'квот'],
                    ],
                ],
            ],
        );

        $page = $catalog->page('inbox');
        self::assertNotNull($page);

        $translations = PageTranslations::fromPage($page, new TranslationReader($catalog, new TranslationTags('ru', 'ru-KZ', 'en')));

        self::assertSame([
            'strings' => [
                [
                    'key' => 'unread_summary',
                    'tag' => 'ru',
                    'params' => ['count', 'folder'],
                    'number' => 'count',
                    'text' => [
                        'one' => '[[:folder]]: [[:count]] новое',
                        'few' => '[[:folder]]: [[:count]] новых (ф)',
                        'many' => '[[:folder]]: [[:count]] новых',
                    ],
                ],
                [
                    'key' => 'pending_quota',
                    'tag' => null,
                    'params' => ['count', 'limit'],
                    'number' => 'count',
                    'text' => null,
                ],
                [
                    'key' => 'empty_notice',
                    'tag' => null,
                    'params' => ['name'],
                    'number' => null,
                    'text' => null,
                ],
            ],
            'nouns' => [
                [
                    'key' => 'session',
                    'tag' => 'ru-KZ',
                    'title' => 'Сессии KZ',
                    'forms' => ['one' => 'сессия KZ', 'few' => 'сессии KZ', 'many' => 'сессий KZ'],
                ],
                [
                    'key' => 'quota',
                    'tag' => 'en',
                    'title' => 'Quotas',
                    'forms' => ['one' => 'quota', 'other' => 'quotas'],
                ],
                [
                    'key' => 'archive',
                    'tag' => null,
                    'title' => null,
                    'forms' => null,
                ],
            ],
        ], $translations->toArray());
    }

    /** Keeps the empty side as [] for one-sided pages and detects empty string and page declarations. */
    public function testPreservesEmptySideAsEmptyListAndDetectsEmptyDeclarations(): void
    {
        self::assertTrue((new TranslationStrings([]))->isEmpty());

        $catalog = TranslationCatalog::fromDeclarations(
            [
                'pages' => [
                    'only_strings' => [
                        'strings' => ['heading' => ['text' => ['en' => 'About']]],
                    ],
                    'only_nouns' => [
                        'entities' => ['session'],
                    ],
                    'text_only' => [
                        'text' => ['en' => ['label' => 'Info', 'breadcrumb' => 'Info', 'lead' => 'Summary']],
                    ],
                    'empty_page' => [],
                    'merged_strings' => [],
                ],
                'entities' => [
                    'session' => ['en' => ['title' => 'Sessions', 'one' => 'session', 'other' => 'sessions']],
                ],
            ],
            [
                'pages' => [
                    'merged_strings' => [
                        'strings' => ['note' => ['text' => ['en' => 'Project note']]],
                    ],
                ],
            ],
        );

        $reader = new TranslationReader($catalog, new TranslationTags('en', null, 'en'));

        $onlyStringsPage = $catalog->page('only_strings');
        self::assertNotNull($onlyStringsPage);
        self::assertFalse($onlyStringsPage->strings->isEmpty());
        self::assertSame([], $onlyStringsPage->nounKeys);
        $onlyStrings = PageTranslations::fromPage($onlyStringsPage, $reader);
        self::assertCount(1, $onlyStrings->strings);
        self::assertSame([], $onlyStrings->nouns);
        self::assertSame([
            'strings' => [
                ['key' => 'heading', 'tag' => 'en', 'params' => [], 'number' => null, 'text' => 'About'],
            ],
            'nouns' => [],
        ], $onlyStrings->toArray());

        $onlyNounsPage = $catalog->page('only_nouns');
        self::assertNotNull($onlyNounsPage);
        self::assertTrue($onlyNounsPage->strings->isEmpty());
        self::assertSame(['session'], $onlyNounsPage->nounKeys);
        $onlyNouns = PageTranslations::fromPage($onlyNounsPage, $reader);
        self::assertSame([], $onlyNouns->strings);
        self::assertCount(1, $onlyNouns->nouns);
        self::assertSame([
            'strings' => [],
            'nouns' => [
                [
                    'key' => 'session',
                    'tag' => 'en',
                    'title' => 'Sessions',
                    'forms' => ['one' => 'session', 'other' => 'sessions'],
                ],
            ],
        ], $onlyNouns->toArray());

        $textOnlyPage = $catalog->page('text_only');
        self::assertNotNull($textOnlyPage);
        self::assertTrue($textOnlyPage->strings->isEmpty());
        self::assertSame([], $textOnlyPage->nounKeys);
        self::assertSame(['strings' => [], 'nouns' => []], PageTranslations::fromPage($textOnlyPage, $reader)->toArray());

        $emptyPage = $catalog->page('empty_page');
        self::assertNotNull($emptyPage);
        self::assertTrue($emptyPage->strings->isEmpty());
        self::assertSame([], $emptyPage->nounKeys);
        self::assertSame(['strings' => [], 'nouns' => []], PageTranslations::fromPage($emptyPage, $reader)->toArray());

        $mergedStringsPage = $catalog->page('merged_strings');
        self::assertNotNull($mergedStringsPage);
        self::assertFalse($mergedStringsPage->strings->isEmpty());

        self::assertNull($catalog->page('undeclared'));
    }
}
