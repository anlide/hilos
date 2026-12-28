<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\I18n\Translation\HilosTranslationCatalog;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationNoun;
use Hilos\I18n\Translation\TranslationPage;
use Hilos\I18n\Translation\TranslationResolution;
use Hilos\I18n\Translation\TranslationResolver;
use Hilos\I18n\Translation\TranslationSkip;
use Hilos\I18n\Translation\TranslationSkipReason;
use Hilos\I18n\Translation\TranslationSource;
use Hilos\I18n\Translation\TranslationString;
use Hilos\I18n\Translation\TranslationTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Choice of one complete translation without DB or runtime.
 *
 * Declarations are spelled in literals: their field names and tags are the form under test.
 */
final class TranslationResolverTest extends TestCase
{
    /** @return iterable<string, array{array, array, array{string, ?string, string}, ?TranslationSource, ?string}> Candidates and winner */
    public static function collisions(): iterable
    {
        $line = static fn(array $text): array => ['text' => $text];
        $phrase = static fn(array $text): array => ['params' => ['count'], 'number' => 'count', 'text' => $text];
        $onRussianTab = ['ru', 'ru-RU', 'en'];

        yield 'project variant before its base and the framework variant' => [
            $line(['ru-RU' => 'Сеансы в РФ']),
            $line(['ru' => 'Сессии', 'ru-RU' => 'Сессии в РФ']),
            $onRussianTab,
            TranslationSource::PROJECT,
            'ru-RU',
        ];
        yield 'project base before the framework variant' => [
            $line(['ru-RU' => 'Сеансы в РФ']),
            $line(['ru' => 'Сессии']),
            $onRussianTab,
            TranslationSource::PROJECT,
            'ru',
        ];
        yield 'framework in the active language before the project in the default one' => [
            $line(['ru' => 'Сеансы', 'ru-RU' => 'Сеансы в РФ']),
            $line(['en' => 'Shop sessions']),
            $onRussianTab,
            TranslationSource::FRAMEWORK,
            'ru-RU',
        ];
        yield 'complete framework phrase before a project phrase with a gap' => [
            $phrase(['ru' => [
                'one' => 'Открыта [[:count]] сессия',
                'few' => 'Открыты [[:count]] сессии',
                'many' => 'Открыто [[:count]] сессий',
            ]]),
            $phrase(['ru' => ['one' => 'Активна [[:count]] сессия', 'few' => 'Активны [[:count]] сессии']]),
            $onRussianTab,
            TranslationSource::FRAMEWORK,
            'ru',
        ];
        yield 'project before the framework in the default language' => [
            $line(['en' => 'Sessions']),
            $line(['en' => 'Shop sessions']),
            $onRussianTab,
            TranslationSource::PROJECT,
            'en',
        ];
        yield 'no complete candidate' => [
            $line(['en' => ' ', 'he' => 'הפעלות']),
            $line(['ru' => '']),
            $onRussianTab,
            null,
            null,
        ];
        yield 'read without a variant' => [
            $line(['ru' => 'Сеансы']),
            $line(['ru-RU' => 'Сессии в РФ']),
            ['ru', null, 'en'],
            TranslationSource::FRAMEWORK,
            'ru',
        ];
        yield 'active language equal to the default keeps its variant' => [
            $line(['en' => 'Sessions', 'en-GB' => 'British sessions']),
            $line([]),
            ['en', 'en-GB', 'en'],
            TranslationSource::FRAMEWORK,
            'en-GB',
        ];
        yield 'default language is read by its base tag alone' => [
            $line(['en' => 'Sessions']),
            $line(['en-GB' => 'British sessions']),
            $onRussianTab,
            TranslationSource::FRAMEWORK,
            'en',
        ];
        yield 'tag misspelled in the catalog is not found' => [
            $line(['en' => 'Sessions']),
            $line(['ru_RU' => 'Сессии в РФ']),
            $onRussianTab,
            TranslationSource::FRAMEWORK,
            'en',
        ];
    }

    /**
     * @param array<string, mixed> $framework Framework declaration of the string
     * @param array<string, mixed> $project Project declaration of the same string
     * @param array{string, ?string, string} $tags Active language, its variant and the default language
     */
    #[DataProvider('collisions')]
    public function testFirstCompleteCandidateWins(
        array $framework,
        array $project,
        array $tags,
        ?TranslationSource $source,
        ?string $tag,
    ): void {
        $string = TranslationCatalog::fromDeclarations(
            ['pages' => ['hilos_users' => ['strings' => ['sessions' => $framework]]]],
            ['pages' => ['hilos_users' => ['strings' => ['sessions' => $project]]]],
        )->page('hilos_users')->findString('sessions');

        $resolution = TranslationResolver::string($string, new TranslationTags(...$tags));

        self::assertSame('sessions', $resolution->key);
        self::assertSame($source, $resolution->winner?->source);
        self::assertSame($tag, $resolution->winner?->tag);
        self::assertSame($source === null ? null : $string->text($source, $tag), $resolution->winner?->text);
    }

    /** @return iterable<string, array{array, array, list<string>}> Gapped project set, complete framework set and the gaps */
    public static function incompleteSets(): iterable
    {
        $word = static fn(array $text): array => ['entities' => ['session' => ['ru' => $text]]];
        $string = static fn(array $entry): array => [
            'groups' => ['layout' => ['purpose' => 'Shell.', 'strings' => ['session' => $entry]]],
        ];
        $phrase = static fn(array $forms): array => $string([
            'params' => ['count'],
            'number' => 'count',
            'text' => ['ru' => $forms],
        ]);
        $completeWord = $word(['title' => 'Сеансы', 'one' => 'сеанс', 'few' => 'сеанса', 'many' => 'сеансов']);

        yield 'word without a heading' => [
            $word(['one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий']),
            $completeWord,
            ['title'],
        ];
        yield 'word without one form' => [
            $word(['title' => 'Сессии', 'one' => 'сессия', 'many' => 'сессий']),
            $completeWord,
            ['few'],
        ];
        yield 'word with a form of blanks' => [
            $word(['title' => 'Сессии', 'one' => 'сессия', 'few' => 'сессии', 'many' => " \n"]),
            $completeWord,
            ['many'],
        ];
        yield 'phrase without one form' => [
            $phrase(['one' => '[[:count]] сессия', 'few' => '[[:count]] сессии']),
            $phrase(['one' => '[[:count]] сеанс', 'few' => '[[:count]] сеанса', 'many' => '[[:count]] сеансов']),
            ['many'],
        ];
        yield 'empty simple string' => [
            $string(['text' => ['ru' => '']]),
            $string(['text' => ['ru' => 'Сеанс']]),
            ['text'],
        ];
    }

    /**
     * @param array<string, mixed> $project Project declaration of one record
     * @param array<string, mixed> $framework Framework declaration of the same record
     * @param list<string> $missing Fields the project set lacks
     */
    #[DataProvider('incompleteSets')]
    public function testIncompleteSetIsSkippedWhole(array $project, array $framework, array $missing): void
    {
        $catalog = TranslationCatalog::fromDeclarations($framework, $project);
        $record = $catalog->noun('session') ?? $catalog->group('layout')->findString('session');

        $resolution = self::resolve($record, new TranslationTags('ru', null, 'en'));

        self::assertSame(TranslationSource::FRAMEWORK, $resolution->winner->source);
        self::assertSame('ru', $resolution->winner->tag);
        self::assertSame($record->text(TranslationSource::FRAMEWORK, 'ru'), $resolution->winner->text);
        self::assertEquals(
            [new TranslationSkip(TranslationSource::PROJECT, 'ru', TranslationSkipReason::INCOMPLETE, $missing)],
            $resolution->skipped,
        );
    }

    public function testRequiredFormsFollowTheTagOfTheCandidate(): void
    {
        $noun = TranslationCatalog::fromDeclarations([], [
            'entities' => ['session' => [
                'ru' => ['title' => 'Сессии', 'one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий'],
                'uk' => ['title' => 'Сесії', 'one' => 'сесія', 'few' => 'сесії', 'many' => 'сесій', 'other' => 'сесії'],
                'he' => ['title' => 'הפעלות', 'one' => 'הפעלה', 'other' => 'הפעלות'],
                'en' => ['title' => 'Sessions', 'one' => 'session', 'other' => 'sessions'],
            ]],
        ])->noun('session');

        self::assertSame('ru', TranslationResolver::noun($noun, new TranslationTags('ru', null, 'en'))->winner->tag);
        self::assertSame('uk', TranslationResolver::noun($noun, new TranslationTags('uk', null, 'en'))->winner->tag);

        $hebrew = TranslationResolver::noun($noun, new TranslationTags('he', null, 'en'));
        self::assertEquals(
            new TranslationSkip(TranslationSource::PROJECT, 'he', TranslationSkipReason::INCOMPLETE, ['two']),
            $hebrew->skipped[0],
        );
        self::assertSame('en', $hebrew->winner->tag);
    }

    public function testPageNeedsItsHeadingAlone(): void
    {
        $catalog = TranslationCatalog::fromDeclarations([
            'pages' => [
                'profile' => ['text' => ['ru' => ['label' => 'Личный кабинет', 'breadcrumb' => 'Кабинет', 'lead' => 'Настройки.']]],
                'members' => ['text' => ['ru' => ['label' => 'Участники', 'breadcrumb' => 'Участники', 'lead' => 'Все здесь.']]],
                'about' => ['text' => ['ru' => ['label' => 'О проекте']]],
            ],
        ], [
            'pages' => [
                'profile' => ['text' => ['ru' => ['label' => 'Профиль', 'breadcrumb' => '', 'lead' => '']]],
                'members' => ['text' => ['ru' => ['label' => 'Люди']]],
                'about' => ['text' => ['ru' => ['label' => '', 'breadcrumb' => 'О нас', 'lead' => 'Кто мы.']]],
            ],
        ]);
        $tags = new TranslationTags('ru', null, 'en');

        $profile = TranslationResolver::page($catalog->page('profile'), $tags)->winner;
        self::assertSame($catalog->page('profile')->text(TranslationSource::PROJECT, 'ru'), $profile->text);
        self::assertSame('', $profile->text->breadcrumb);
        self::assertSame('', $profile->text->lead);

        $members = TranslationResolver::page($catalog->page('members'), $tags)->winner;
        self::assertSame($catalog->page('members')->text(TranslationSource::PROJECT, 'ru'), $members->text);
        self::assertNull($members->text->breadcrumb);
        self::assertNull($members->text->lead);

        $about = TranslationResolver::page($catalog->page('about'), $tags);
        self::assertSame($catalog->page('about')->text(TranslationSource::FRAMEWORK, 'ru'), $about->winner->text);
        self::assertEquals(
            [new TranslationSkip(TranslationSource::PROJECT, 'ru', TranslationSkipReason::INCOMPLETE, ['label'])],
            $about->skipped,
        );
    }

    public function testResolutionListsSkippedCandidatesInOrder(): void
    {
        $noun = TranslationCatalog::fromDeclarations([
            'entities' => ['session' => [
                'ru' => ['many' => 'сеансов', 'one' => 'сеанс', 'title' => 'Сеансы'],
                'en' => ['title' => 'Sessions'],
            ]],
        ], [
            'entities' => ['session' => ['ru-RU' => ['many' => '', 'few' => 'сессии']]],
        ])->noun('session');

        $resolution = TranslationResolver::noun($noun, new TranslationTags('ru', 'ru-RU', 'en'));

        self::assertSame('session', $resolution->key);
        self::assertNull($resolution->winner);
        self::assertEquals([
            new TranslationSkip(TranslationSource::PROJECT, 'ru-RU', TranslationSkipReason::INCOMPLETE, ['title', 'one', 'many']),
            new TranslationSkip(TranslationSource::PROJECT, 'ru', TranslationSkipReason::NOT_DECLARED, []),
            new TranslationSkip(TranslationSource::FRAMEWORK, 'ru-RU', TranslationSkipReason::NOT_DECLARED, []),
            new TranslationSkip(TranslationSource::FRAMEWORK, 'ru', TranslationSkipReason::INCOMPLETE, ['few']),
            new TranslationSkip(TranslationSource::PROJECT, 'en', TranslationSkipReason::NOT_DECLARED, []),
            new TranslationSkip(TranslationSource::FRAMEWORK, 'en', TranslationSkipReason::INCOMPLETE, ['one', 'other']),
        ], $resolution->skipped);

        self::assertEquals([
            new TranslationSkip(TranslationSource::PROJECT, 'en', TranslationSkipReason::NOT_DECLARED, []),
            new TranslationSkip(TranslationSource::FRAMEWORK, 'en', TranslationSkipReason::INCOMPLETE, ['one', 'other']),
        ], TranslationResolver::noun($noun, new TranslationTags('en', null, 'en'))->skipped);
    }

    /** @return iterable<string, array{string, string|null, string}> Active language, its variant and the default language */
    public static function mistakenTags(): iterable
    {
        yield 'variant of another language' => ['ru', 'en-US', 'en'];
        yield 'variant of a language with a longer code' => ['fi', 'fil-PH', 'en'];
        yield 'language written as a locale of another system' => ['ru_RU', null, 'en'];
        yield 'variant with a lowercase region' => ['ru', 'ru-ru', 'en'];
        yield 'default language written as a locale of another system' => ['ru', null, 'en_US'];
    }

    #[DataProvider('mistakenTags')]
    public function testMistakenTagsAreRefused(string $language, ?string $variant, string $defaultLanguage): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TranslationTags($language, $variant, $defaultLanguage);
    }

    public function testEveryBuiltInTextIsCompleteOnEachOfItsTags(): void
    {
        $catalog = TranslationCatalog::fromDeclarations(HilosTranslationCatalog::getCatalog(), []);
        $records = [...$catalog->pages(), ...$catalog->nouns()];
        foreach ([...$catalog->pages(), ...$catalog->groups()] as $owner) {
            $records = [...$records, ...$owner->strings];
        }

        $checkedKinds = [];
        foreach ($records as $record) {
            foreach ($record->tags(TranslationSource::FRAMEWORK) as $tag) {
                self::assertEquals([
                    new TranslationSkip(TranslationSource::PROJECT, $tag, TranslationSkipReason::NOT_DECLARED, []),
                ], self::resolve($record, new TranslationTags($tag, null, $tag))->skipped, "$record->key, $tag");
                $checkedKinds[$record::class] = true;
            }
        }
        self::assertCount(3, $checkedKinds);
    }

    /** @return TranslationResolution Lookup of a record of any kind */
    private static function resolve(
        TranslationPage|TranslationNoun|TranslationString $record,
        TranslationTags $tags,
    ): TranslationResolution {
        return match ($record::class) {
            TranslationPage::class => TranslationResolver::page($record, $tags),
            TranslationNoun::class => TranslationResolver::noun($record, $tags),
            TranslationString::class => TranslationResolver::string($record, $tags),
        };
    }
}
