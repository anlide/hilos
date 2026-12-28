<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n;

use Hilos\I18n\Exception\TranslationDeclarationException;
use Hilos\I18n\Translation\TranslationCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Refusals of a malformed or contradictory declaration, each naming its source, place and reason.
 *
 * Every case compares the whole list of diagnostics, so a second one born of the same mistake fails it.
 */
final class TranslationCatalogValidationTest extends TestCase
{
    private const array SIMPLE = ['params' => ['name'], 'text' => ['en' => 'Hello, [[:name]]']];
    private const array COUNTED = [
        'params' => ['count', 'limit'],
        'number' => 'count',
        'text' => ['en' => ['one' => '[[:count]] of [[:limit]] file', 'other' => '[[:count]] of [[:limit]] files']],
    ];

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>}> String pairs and refusals after its place */
    public static function incompatibleStrings(): iterable
    {
        yield 'simple string redeclared as a counted phrase' => [
            self::SIMPLE,
            ['params' => ['name'], 'number' => 'name', 'text' => ['en' => ['other' => '[[:name]]']]],
            [': the framework declares a simple string, the project a counted phrase.'],
        ];
        yield 'counted phrase redeclared as a simple string' => [
            self::COUNTED,
            ['params' => ['count', 'limit'], 'text' => ['en' => '[[:count]] of [[:limit]]']],
            [': the framework declares a counted phrase, the project a simple string.'],
        ];
        yield 'counted by another name' => [
            self::COUNTED,
            array_replace(self::COUNTED, ['number' => 'limit']),
            ['.number: the framework counts by "count", the project by "limit".'],
        ];
        yield 'name lost' => [
            self::SIMPLE,
            ['text' => ['en' => 'Hello']],
            ['.params: the framework declares the names ["name"], the project [].'],
        ];
        yield 'name added' => [
            self::SIMPLE,
            ['params' => ['name', 'team'], 'text' => ['en' => 'Hello, [[:name]] of [[:team]]']],
            ['.params: the framework declares the names ["name"], the project ["name","team"].'],
        ];
        yield 'kind and names both differ' => [
            self::COUNTED,
            self::SIMPLE,
            [
                ': the framework declares a counted phrase, the project a simple string.',
                '.params: the framework declares the names ["count","limit"], the project ["name"].',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $framework Framework declaration of the string
     * @param array<string, mixed> $project Project declaration of the same string
     * @param list<string> $refusals Diagnostics after the place of the string
     */
    #[DataProvider('incompatibleStrings')]
    public function testIncompatibleRedeclarationIsRefused(array $framework, array $project, array $refusals): void
    {
        $page = static fn(array $string): array => ['pages' => ['hilos_users' => ['strings' => ['line' => $string]]]];
        self::assertRefused($page($framework), $page($project), array_map(
            static fn(string $refusal): string => 'TRANSLATION_CATALOG project.pages["hilos_users"].strings["line"]' . $refusal,
            $refusals,
        ));

        $group = static fn(array $string): array => ['groups' => ['layout' => ['purpose' => 'Shell.', 'strings' => ['line' => $string]]]];
        self::assertRefused($group($framework), $group($project), array_map(
            static fn(string $refusal): string => 'TRANSLATION_CATALOG project.groups["layout"].strings["line"]' . $refusal,
            $refusals,
        ));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>}> Both declarations and the refusals */
    public static function misplacedWords(): iterable
    {
        $vocabulary = ['user' => ['en' => ['title' => 'users']]];
        yield 'framework page names an unknown word' => [
            ['pages' => ['hilos_users' => ['entities' => ['user', 'usr']]], 'entities' => $vocabulary],
            [],
            ['TRANSLATION_CATALOG framework.pages["hilos_users"].entities: no catalog declares the word "usr".'],
        ];
        yield 'project page names an unknown word' => [
            ['entities' => $vocabulary],
            ['pages' => ['members' => ['entities' => ['User', 'user']]]],
            ['TRANSLATION_CATALOG project.pages["members"].entities: no catalog declares the word "User".'],
        ];
        yield 'words of a page are not a list of names' => [
            ['pages' => ['hilos_users' => ['entities' => 'user']], 'entities' => $vocabulary],
            ['pages' => ['members' => ['entities' => ['user' => true]], 'teams' => ['entities' => ['user', '', 7]]]],
            [
                'TRANSLATION_CATALOG framework.pages["hilos_users"].entities: must be a list of names.',
                'TRANSLATION_CATALOG project.pages["members"].entities: must be a list of names.',
                'TRANSLATION_CATALOG project.pages["teams"].entities[1]: must be a non-empty string.',
                'TRANSLATION_CATALOG project.pages["teams"].entities[2]: must be a non-empty string.',
            ],
        ];
        yield 'group has a list of words' => [
            ['entities' => $vocabulary],
            ['groups' => ['layout' => ['purpose' => 'Shell.', 'entities' => ['user']]]],
            ['TRANSLATION_CATALOG project.groups["layout"]: unknown field "entities", expected purpose, strings.'],
        ];
        yield 'refused word is not reported again by the page that names it' => [
            ['pages' => ['hilos_users' => ['entities' => ['user', '404']]], 'entities' => ['user' => 'users', '404' => []]],
            [],
            [
                'TRANSLATION_CATALOG framework.entities[404]: needs a non-empty, non-numeric key.',
                'TRANSLATION_CATALOG framework.entities["user"]: must be a map.',
            ],
        ];
        yield 'unreadable project vocabulary is not reported again by the pages' => [
            ['pages' => ['hilos_users' => ['entities' => ['user']]]],
            ['entities' => null],
            ['TRANSLATION_CATALOG project.entities: must be a map.'],
        ];
        yield 'unreadable framework vocabulary is not reported again by the pages' => [
            ['entities' => 'user'],
            ['pages' => ['members' => ['entities' => ['user']]]],
            ['TRANSLATION_CATALOG framework.entities: must be a map.'],
        ];
    }

    /**
     * @param array<string, mixed> $framework Framework declaration
     * @param array<string, mixed> $project Project declaration
     * @param list<string> $errors Expected diagnostics
     */
    #[DataProvider('misplacedWords')]
    public function testUnknownWordAndWordsOfAGroupAreRefused(array $framework, array $project, array $errors): void
    {
        self::assertRefused($framework, $project, $errors);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> String declaration and refusals after its place */
    public static function misdeclaredNames(): iterable
    {
        $text = ['text' => ['en' => ['other' => '[[:count]] files']]];
        yield 'name repeated twice' => [
            ['params' => ['name', 'team', 'name', 'name'], 'text' => ['en' => '[[:name]]']],
            ['.params: repeats "name".'],
        ];
        yield 'names are a map' => [
            ['params' => ['name' => 'string'], 'text' => ['en' => '[[:name]]']],
            ['.params: must be a list of names.'],
        ];
        yield 'name is empty' => [
            ['params' => ['name', ''], 'text' => ['en' => '[[:name]]']],
            ['.params[1]: must be a non-empty string.'],
        ];
        yield 'number is not among the names' => [
            ['params' => ['name'], 'number' => 'count'] + $text,
            ['.number: "count" is not one of the declared params.'],
        ];
        yield 'number without names' => [
            ['number' => 'count'] + $text,
            ['.number: "count" is not one of the declared params.'],
        ];
        yield 'number is a value and not a name' => [
            ['params' => ['count'], 'number' => 5] + $text,
            ['.number: must be a non-empty string.'],
        ];
        yield 'number is null' => [
            ['params' => ['count'], 'number' => null] + $text,
            ['.number: must be a non-empty string.'],
        ];
        yield 'number is not judged against refused names' => [
            ['params' => 'count', 'number' => 'count'] + $text,
            ['.params: must be a list of names.'],
        ];
    }

    /**
     * @param array<string, mixed> $string Declaration of the string
     * @param list<string> $refusals Diagnostics after the place of the string
     */
    #[DataProvider('misdeclaredNames')]
    public function testMisdeclaredNamesAreRefusedInEitherSource(array $string, array $refusals): void
    {
        $declaration = ['pages' => ['hilos_users' => ['strings' => ['line' => $string]]]];
        foreach (['framework' => [$declaration, []], 'project' => [[], $declaration]] as $source => [$framework, $project]) {
            self::assertRefused($framework, $project, array_map(
                static fn(string $refusal): string => "TRANSLATION_CATALOG {$source}.pages[\"hilos_users\"].strings[\"line\"]{$refusal}",
                $refusals,
            ));
        }
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> String declaration and refusals after its place */
    public static function textsAtOddsWithTheirNames(): iterable
    {
        $phrase = static fn(array $text): array => ['params' => ['count', 'name'], 'number' => 'count', 'text' => $text];
        yield 'declared name misspelled' => [
            ['params' => ['date'], 'text' => ['en' => 'Blocked since [[:date]]', 'ru' => 'Заблокирован с [[:dat]]']],
            [
                '.text["ru"]: loses the declared name "date".',
                '.text["ru"]: uses the undeclared name "dat".',
            ],
        ];
        yield 'name used and none declared' => [
            ['text' => ['en' => 'Hello, [[:name]] and [[:name]]']],
            ['.text["en"]: uses the undeclared name "name".'],
        ];
        yield 'names of another case and with spaces are other names' => [
            ['params' => ['name'], 'text' => ['en' => 'Hello, [[:Name]] or [[: name ]] or [[:name]]']],
            [
                '.text["en"]: uses the undeclared name "Name".',
                '.text["en"]: uses the undeclared name " name ".',
            ],
        ];
        yield 'closing brackets forgotten' => [
            ['params' => ['name', 'team'], 'text' => ['en' => 'From [[:name]] to [[:team]']],
            [
                '.text["en"]: loses the declared name "team".',
                '.text["en"]: leaves "[[:" unclosed.',
            ],
        ];
        yield 'opening left beside a name that is there' => [
            ['params' => ['name'], 'text' => ['en' => 'Hello, [[:name]] [[:']],
            ['.text["en"]: leaves "[[:" unclosed.'],
        ];
        yield 'only one form of a phrase loses the number' => [
            $phrase(['en' => ['one' => 'One message from [[:name]]', 'other' => '[[:count]] messages from [[:name]]']]),
            ['.text["en"]["one"]: loses the declared name "count".'],
        ];
        yield 'forms of two languages are wrong each in its own way' => [
            $phrase([
                'en' => ['one' => '[[:count]] from [[:name]]', 'other' => '[[:count]] from [[:team]]'],
                'ru' => ['few' => '[[:count]] от [[:name]]', 'many' => '[[:count]] от [[:name'],
            ]),
            [
                '.text["en"]["other"]: loses the declared name "name".',
                '.text["en"]["other"]: uses the undeclared name "team".',
                '.text["ru"]["many"]: loses the declared name "name".',
                '.text["ru"]["many"]: leaves "[[:" unclosed.',
            ],
        ];
        yield 'misspelled field of names is not reported again by the texts' => [
            ['param' => ['name'], 'text' => ['en' => 'Hello, [[:name]]']],
            [': unknown field "param", expected params, number, text.'],
        ];
    }

    /**
     * @param array<string, mixed> $string Declaration of the string
     * @param list<string> $refusals Diagnostics after the place of the string
     */
    #[DataProvider('textsAtOddsWithTheirNames')]
    public function testTextThatLosesOrAddsANameIsRefusedInEitherSource(array $string, array $refusals): void
    {
        $page = ['pages' => ['hilos_users' => ['strings' => ['line' => $string]]]];
        self::assertRefused($page, [], array_map(
            static fn(string $refusal): string => 'TRANSLATION_CATALOG framework.pages["hilos_users"].strings["line"]' . $refusal,
            $refusals,
        ));

        $group = ['groups' => ['layout' => ['purpose' => 'Shell.', 'strings' => ['line' => $string]]]];
        self::assertRefused([], $group, array_map(
            static fn(string $refusal): string => 'TRANSLATION_CATALOG project.groups["layout"].strings["line"]' . $refusal,
            $refusals,
        ));
    }

    /** @return iterable<string, array{array<mixed>, array<mixed>, list<string>}> Both declarations and the refusals */
    public static function malformedDeclarations(): iterable
    {
        yield 'unknown section' => [
            ['page' => []],
            [],
            ['TRANSLATION_CATALOG framework: unknown field "page", expected pages, entities, groups.'],
        ];
        yield 'both sources are wrong' => [
            ['pages' => 'hilos_users'],
            ['pages' => ['members' => ['title' => 'Members']]],
            [
                'TRANSLATION_CATALOG framework.pages: must be a map.',
                'TRANSLATION_CATALOG project.pages["members"]: unknown field "title", expected text, strings, entities.',
            ],
        ];
        yield 'unusable keys' => [
            ['pages' => ['' => []], 'entities' => ['user' => ['' => []]]],
            ['pages' => ['404' => [], 'members' => ['text' => ['Members'], 'strings' => ['7' => []]]]],
            [
                'TRANSLATION_CATALOG framework.pages[""]: needs a non-empty, non-numeric key.',
                'TRANSLATION_CATALOG framework.entities["user"][""]: needs a non-empty, non-numeric key.',
                'TRANSLATION_CATALOG project.pages[404]: needs a non-empty, non-numeric key.',
                'TRANSLATION_CATALOG project.pages["members"].text[0]: needs a non-empty, non-numeric key.',
                'TRANSLATION_CATALOG project.pages["members"].strings[7]: needs a non-empty, non-numeric key.',
            ],
        ];
        yield 'page text' => [
            [],
            ['pages' => [
                'about' => 'About',
                'members' => ['text' => [
                    'en' => 'Members',
                    'ru' => ['label' => 'Участники', 'breadcrumb' => null, 'hint' => ''],
                ]],
            ]],
            [
                'TRANSLATION_CATALOG project.pages["about"]: must be a map of text, strings, entities.',
                'TRANSLATION_CATALOG project.pages["members"].text["en"]: must be a map of label, breadcrumb, lead.',
                'TRANSLATION_CATALOG project.pages["members"].text["ru"]: unknown field "hint", expected label, breadcrumb, lead.',
                'TRANSLATION_CATALOG project.pages["members"].text["ru"]["breadcrumb"]: must be a string.',
            ],
        ];
        yield 'word' => [
            ['entities' => ['user' => ['en' => 'users', 'ru' => ['title' => 1, 'several' => 'пользователей', 'few' => ['пользователя']]]]],
            [],
            [
                'TRANSLATION_CATALOG framework.entities["user"]["en"]: must be a map of title, zero, one, two, few, many, other.',
                'TRANSLATION_CATALOG framework.entities["user"]["ru"]: unknown field "several", '
                    . 'expected title, zero, one, two, few, many, other.',
                'TRANSLATION_CATALOG framework.entities["user"]["ru"]["title"]: must be a string.',
                'TRANSLATION_CATALOG framework.entities["user"]["ru"]["few"]: must be a string.',
            ],
        ];
        yield 'string' => [
            ['pages' => ['hilos_users' => ['strings' => [
                'role' => 'Role',
                'hint' => ['en' => 'Hint'],
                'name' => ['text' => ['en' => ['one' => 'Name'], 'ru' => 'Имя']],
                'total' => ['params' => ['count'], 'number' => 'count', 'text' => [
                    'en' => '[[:count]] users',
                    'ru' => ['title' => 'Всего', 'one' => 1],
                ]],
            ]]]],
            [],
            [
                'TRANSLATION_CATALOG framework.pages["hilos_users"].strings["role"]: must be a map of params, number, text.',
                'TRANSLATION_CATALOG framework.pages["hilos_users"].strings["hint"]: unknown field "en", expected params, number, text.',
                'TRANSLATION_CATALOG framework.pages["hilos_users"].strings["name"].text["en"]: '
                    . 'must be a string: only a string with a number has plural forms.',
                'TRANSLATION_CATALOG framework.pages["hilos_users"].strings["total"].text["en"]: '
                    . 'must be a map of zero, one, two, few, many, other.',
                'TRANSLATION_CATALOG framework.pages["hilos_users"].strings["total"].text["ru"]: unknown field "title", '
                    . 'expected zero, one, two, few, many, other.',
                'TRANSLATION_CATALOG framework.pages["hilos_users"].strings["total"].text["ru"]["one"]: must be a string.',
            ],
        ];
        yield 'new group without a purpose' => [
            ['groups' => ['layout' => []]],
            ['groups' => ['layout' => [], 'presence' => ['strings' => []]]],
            [
                'TRANSLATION_CATALOG framework.groups["layout"]: a new group needs a purpose for the translator.',
                'TRANSLATION_CATALOG project.groups["presence"]: a new group needs a purpose for the translator.',
            ],
        ];
        yield 'purpose is not a text' => [
            ['groups' => ['layout' => ['purpose' => ['Shell.']]]],
            ['groups' => ['presence' => ['purpose' => ' ']]],
            [
                'TRANSLATION_CATALOG framework.groups["layout"].purpose: must be a non-blank string.',
                'TRANSLATION_CATALOG project.groups["presence"].purpose: must be a non-blank string.',
            ],
        ];
        yield 'refused group is not new for the project that extends it' => [
            ['groups' => ['layout' => 'Shell.']],
            ['groups' => ['layout' => ['strings' => []]]],
            ['TRANSLATION_CATALOG framework.groups["layout"]: must be a map of purpose, strings.'],
        ];
        yield 'unreadable groups leave the project ones unjudged' => [
            ['groups' => false],
            ['groups' => ['layout' => ['strings' => []]]],
            ['TRANSLATION_CATALOG framework.groups: must be a map.'],
        ];
        yield 'refused string is not compared' => [
            ['pages' => ['hilos_users' => ['strings' => ['total' => ['text' => ['en' => ['one' => '[[:count]] user']]]]]]],
            ['pages' => ['hilos_users' => ['strings' => ['total' => self::COUNTED]]]],
            [
                'TRANSLATION_CATALOG framework.pages["hilos_users"].strings["total"].text["en"]: '
                    . 'must be a string: only a string with a number has plural forms.',
            ],
        ];
    }

    /**
     * @param array<mixed> $framework Framework declaration
     * @param array<mixed> $project Project declaration
     * @param list<string> $errors Expected diagnostics
     */
    #[DataProvider('malformedDeclarations')]
    public function testMalformedDeclarationIsRefusedWithItsPlace(array $framework, array $project, array $errors): void
    {
        self::assertRefused($framework, $project, $errors);
    }

    /**
     * @param array<mixed> $framework Framework declaration
     * @param array<mixed> $project Project declaration
     * @param list<string> $errors Expected diagnostics, all of them and in order
     */
    private static function assertRefused(array $framework, array $project, array $errors): void
    {
        try {
            TranslationCatalog::fromDeclarations($framework, $project);
        } catch (TranslationDeclarationException $exception) {
            self::assertSame($errors, $exception->errors);
            self::assertSame(implode("\n", $errors), $exception->getMessage());
            return;
        }
        self::fail('The declaration was accepted.');
    }
}
