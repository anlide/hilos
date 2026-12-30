<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n;

use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Pages\PageCatalogConstants;
use Hilos\Database\Pages\PageCatalogProviderInterface;
use Hilos\Database\Pages\PageCatalogResolver;
use Hilos\Hilos;
use Hilos\I18n\Exception\TranslationDeclarationException;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationForms;
use Hilos\I18n\Translation\TranslationSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** Exercises the translation catalog through the facade and startup topology validation. */
final class TranslationCatalogTopologyTest extends TestCase
{
    /** Restores the base facade as the running one. */
    protected function tearDown(): void
    {
        Hilos::initBrowser();
        Hilos::resetBrowser();

        parent::tearDown();
    }

    public function testFrameworkTextsStandInThreeLanguagesWithoutAProjectCatalog(): void
    {
        TranslationTopologyHilos::validateTopology();
        $catalog = Hilos::translationCatalogOf(TranslationTopologyHilos::class);

        self::assertNotNull($catalog);
        self::assertSame(['hilos_users'], array_column($catalog->pages(), 'key'));
        self::assertSame(['session'], array_column($catalog->nouns(), 'key'));
        self::assertSame(['layout'], array_column($catalog->groups(), 'key'));

        $source = TranslationSource::FRAMEWORK;
        $users = $catalog->page('hilos_users');
        $session = $catalog->noun('session');
        $layout = $catalog->group('layout');
        self::assertSame([$source], $users->sources);
        self::assertSame(['session'], $users->nounKeys);
        self::assertSame(['search_placeholder'], array_column(iterator_to_array($users->strings), 'key'));
        self::assertSame('Application shell: menu, themes, sign-out, connection state.', $layout->purpose($source));
        self::assertSame(['menu_logout', 'tab_overview'], array_column(iterator_to_array($layout->strings), 'key'));

        $search = $users->findString('search_placeholder');
        $logout = $layout->findString('menu_logout');
        $overview = $layout->findString('tab_overview');
        self::assertSame([], $overview->params);
        self::assertFalse($overview->isCounted());
        foreach ([$users, $session, $search, $logout, $overview] as $record) {
            self::assertSame(['en', 'ru', 'he'], $record->tags($source));
        }

        $english = $users->text($source, 'en');
        self::assertSame('Users', $english->label);
        self::assertSame('Users', $english->breadcrumb);
        self::assertSame('Application users and panel operators: presence, roles, and access.', $english->lead);
        self::assertSame('Search users…', $search->text($source, 'en'));
        self::assertSame('Sessions', $session->text($source, 'en')->title);
        self::assertSame(['one' => 'session', 'other' => 'sessions'], $session->text($source, 'en')->forms->toArray());
        self::assertSame('Sign out', $logout->text($source, 'en'));
        self::assertSame('Overview', $overview->text($source, 'en'));

        $russian = $users->text($source, 'ru');
        self::assertSame('Пользователи', $russian->label);
        self::assertSame('Пользователи', $russian->breadcrumb);
        self::assertSame('Пользователи приложения и операторы панели: присутствие, роли и доступ.', $russian->lead);
        self::assertSame('Поиск пользователей…', $search->text($source, 'ru'));
        self::assertSame('Сессии', $session->text($source, 'ru')->title);
        self::assertSame(
            ['one' => 'сессия', 'few' => 'сессии', 'many' => 'сессий'],
            $session->text($source, 'ru')->forms->toArray(),
        );
        self::assertSame('Выйти', $logout->text($source, 'ru'));
        self::assertSame('Обзор', $overview->text($source, 'ru'));

        $hebrew = $users->text($source, 'he');
        self::assertSame('משתמשים', $hebrew->label);
        self::assertSame('משתמשים', $hebrew->breadcrumb);
        self::assertSame('משתמשי האפליקציה ומפעילי לוח הניהול: נוכחות, תפקידים וגישה.', $hebrew->lead);
        self::assertSame('חיפוש משתמשים…', $search->text($source, 'he'));
        self::assertSame('הפעלות', $session->text($source, 'he')->title);
        self::assertSame(
            ['one' => 'הפעלה', 'two' => 'הפעלות', 'other' => 'הפעלות'],
            $session->text($source, 'he')->forms->toArray(),
        );
        self::assertSame('התנתקות', $logout->text($source, 'he'));
        self::assertSame('סקירה כללית', $overview->text($source, 'he'));
    }

    public function testReadsTheRunningAndTheNamedFacadeApart(): void
    {
        TranslationTopologyMembersHilos::initBrowser();
        TranslationTopologyInboxHilos::validateTopology();

        $running = Hilos::translationCatalog();
        self::assertNotNull($running);
        self::assertSame(['menu_logout', 'tab_overview', 'greeting'], self::layoutKeys($running));
        $users = $running->page(HilosPageConstants::HILOS_USERS);
        self::assertSame(
            ['search_placeholder', 'blocked_since', 'total'],
            array_column(iterator_to_array($users->strings), 'key'),
        );
        self::assertSame('Blocked since [[:date]]', $users->findString('blocked_since')->text(TranslationSource::PROJECT, 'en'));
        self::assertEquals(
            new TranslationForms(['one' => '[[:count]] member', 'other' => '[[:count]] members']),
            $users->findString('total')->text(TranslationSource::PROJECT, 'en'),
        );
        self::assertSame(
            'Hello, [[:name]]',
            $running->group('layout')->findString('greeting')->text(TranslationSource::PROJECT, 'en'),
        );

        $named = Hilos::translationCatalogOf(TranslationTopologyInboxHilos::class);
        self::assertNotNull($named);
        self::assertSame(['menu_logout', 'tab_overview', 'unread_total'], self::layoutKeys($named));
        self::assertSame(
            ['search_placeholder'],
            array_column(iterator_to_array($named->page(HilosPageConstants::HILOS_USERS)->strings), 'key'),
        );
        self::assertEquals(
            new TranslationForms(['one' => '[[:count]] unread', 'other' => '[[:count]] unread']),
            $named->group('layout')->findString('unread_total')->text(TranslationSource::PROJECT, 'en'),
        );

        // A named facade is judged by its own declarations even while the running one is broken.
        TranslationTopologyConflictHilos::initBrowser();
        TranslationTopologyInboxHilos::validateTopology();
    }

    public function testCatalogIsAssembledOncePerFacade(): void
    {
        CountedFixtureTranslations::$asked = 0;
        TranslationTopologyCountedHilos::validateTopology();
        $catalog = Hilos::translationCatalogOf(TranslationTopologyCountedHilos::class);
        TranslationTopologyCountedHilos::initBrowser();

        self::assertSame($catalog, Hilos::translationCatalog());
        self::assertSame(1, CountedFixtureTranslations::$asked);

        // Another facade with the same provider has a catalog of its own.
        self::assertNotSame($catalog, Hilos::translationCatalogOf(TranslationTopologyCountedTwinHilos::class));
        self::assertSame(2, CountedFixtureTranslations::$asked);

        // A refusal is not kept: the declaration is read and refused again.
        foreach ([1, 2] as $attempt) {
            try {
                Hilos::translationCatalogOf(TranslationTopologyConflictHilos::class);
                self::fail("Attempt {$attempt} was accepted.");
            } catch (TranslationDeclarationException $exception) {
                self::assertCount(3, $exception->errors);
            }
        }
    }

    /** @return iterable<string, array{TranslationTopologyBrokenPageHilos, list<string>}> Facades with unusable translations */
    public static function refusedCatalogs(): iterable
    {
        yield 'misspelled provider class' => [
            new class extends TranslationTopologyBrokenPageHilos {
                protected const ?string TRANSLATION_CATALOG = 'App\I18n\MissingTranslations';
            },
            ['TRANSLATION_CATALOG project: class "App\I18n\MissingTranslations" does not exist.'],
        ];
        yield 'class that is no catalog provider' => [
            new class extends TranslationTopologyBrokenPageHilos {
                protected const ?string TRANSLATION_CATALOG = stdClass::class;
            },
            ['TRANSLATION_CATALOG project: class "stdClass" must implement Hilos\Core\Catalog\CatalogProviderInterface.'],
        ];
        yield 'provider left abstract' => [
            new class extends TranslationTopologyBrokenPageHilos {
                protected const ?string TRANSLATION_CATALOG = AbstractFixtureTranslations::class;
            },
            [
                'TRANSLATION_CATALOG project: class "Hilos\Tests\Unit\I18n\AbstractFixtureTranslations"'
                    . ' must implement getCatalog(), which is asked without an instance.',
            ],
        ];
        yield 'declarations at odds with the framework' => [
            new TranslationTopologyConflictHilos(),
            [
                'TRANSLATION_CATALOG project.groups["presence"]: a new group needs a purpose for the translator.',
                'TRANSLATION_CATALOG project.groups["layout"].strings["menu_logout"]: '
                    . 'the framework declares a simple string, the project a counted phrase.',
                'TRANSLATION_CATALOG project.groups["layout"].strings["menu_logout"].params: '
                    . 'the framework declares the names [], the project ["count"].',
            ],
        ];
    }

    /** @param list<string> $errors Diagnostics of the translations, all of them and in order */
    #[DataProvider('refusedCatalogs')]
    public function testTopologyRefusesUnusableTranslationsAlongsideOtherErrors(
        TranslationTopologyBrokenPageHilos $facade,
        array $errors,
    ): void {
        try {
            $facade::validateTopology();
        } catch (InvalidTopologyException $exception) {
            $lines = explode("\n- ", $exception->getMessage());
            self::assertSame(
                $errors,
                array_values(array_filter($lines, static fn(string $line): bool => str_contains($line, 'TRANSLATION_CATALOG'))),
            );
            self::assertStringContainsString('PAGES[fixture_page] class stdClass must extend', $exception->getMessage());
            return;
        }
        self::fail('Expected topology validation to reject the translations.');
    }

    public function testWithoutTheFeatureNoProviderIsAsked(): void
    {
        TranslationTopologyWithoutI18nHilos::validateTopology();
        self::assertNull(Hilos::translationCatalogOf(TranslationTopologyWithoutI18nHilos::class));

        // The same declaration is asked as soon as the feature is there.
        $this->expectExceptionObject(new LogicException(UnaskedFixtureTranslations::ASKED));
        Hilos::translationCatalogOf(TranslationTopologyAskedHilos::class);
    }

    public function testAPageWithoutTranslationsKeepsItsIdentityAndBreadcrumb(): void
    {
        TranslationTopologyPageCatalogHilos::validateTopology();
        TranslationTopologyPageCatalogHilos::initBrowser();

        $catalog = Hilos::translationCatalog();
        self::assertNotNull($catalog);
        self::assertNotNull($catalog->group('layout')->findString('greeting'));
        self::assertNull($catalog->page(FixturePageCatalog::QUEUE));

        self::assertSame(
            [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Moderation queue',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Reports waiting for a moderator.',
            ],
            PageCatalogResolver::identity(FixturePageCatalog::QUEUE),
        );
        self::assertSame(
            [
                [
                    PageCatalogConstants::WIRE_CRUMB_PAGE => HilosPageConstants::HILOS_DASHBOARD,
                    PageCatalogConstants::WIRE_CRUMB_LABEL => 'Hilos',
                ],
                [
                    PageCatalogConstants::WIRE_CRUMB_PAGE => FixturePageCatalog::QUEUE,
                    PageCatalogConstants::WIRE_CRUMB_LABEL => 'Moderation queue',
                ],
            ],
            PageCatalogResolver::breadcrumb(FixturePageCatalog::QUEUE),
        );
    }

    /** @return list<string> Keys of the strings in the application shell group */
    private static function layoutKeys(TranslationCatalog $catalog): array
    {
        return array_column(iterator_to_array($catalog->group('layout')->strings), 'key');
    }
}

/** Declares the feature and no texts of its own. */
class TranslationTopologyHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::I18N];

    /** @return HilosDbContext Unused database context */
    protected static function createDb(): HilosDbContext
    {
        throw new LogicException('Topology validation must not create a database context.');
    }
}

final class TranslationTopologyMembersHilos extends TranslationTopologyHilos
{
    protected const ?string TRANSLATION_CATALOG = MembersFixtureTranslations::class;
}

final class TranslationTopologyInboxHilos extends TranslationTopologyHilos
{
    protected const ?string TRANSLATION_CATALOG = InboxFixtureTranslations::class;
}

final class TranslationTopologyCountedHilos extends TranslationTopologyHilos
{
    protected const ?string TRANSLATION_CATALOG = CountedFixtureTranslations::class;
}

final class TranslationTopologyCountedTwinHilos extends TranslationTopologyHilos
{
    protected const ?string TRANSLATION_CATALOG = CountedFixtureTranslations::class;
}

final class TranslationTopologyWithoutI18nHilos extends TranslationTopologyHilos
{
    protected const array FEATURES = [];

    protected const ?string TRANSLATION_CATALOG = UnaskedFixtureTranslations::class;
}

final class TranslationTopologyAskedHilos extends TranslationTopologyHilos
{
    protected const ?string TRANSLATION_CATALOG = UnaskedFixtureTranslations::class;
}

final class TranslationTopologyPageCatalogHilos extends TranslationTopologyHilos
{
    protected const string PAGE_CATALOG = FixturePageCatalog::class;

    protected const ?string TRANSLATION_CATALOG = MembersFixtureTranslations::class;
}

/** Carries a topology error that has nothing to do with translations. */
class TranslationTopologyBrokenPageHilos extends TranslationTopologyHilos
{
    public const array PAGES = ['fixture_page' => stdClass::class];
}

final class TranslationTopologyConflictHilos extends TranslationTopologyBrokenPageHilos
{
    protected const ?string TRANSLATION_CATALOG = ConflictFixtureTranslations::class;
}

/** Adds strings to a framework page and one to the framework's shell group. */
final class MembersFixtureTranslations implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Fixture project declaration */
    public static function getCatalog(): array
    {
        return [
            'pages' => [
                'hilos_users' => [
                    'strings' => [
                        'blocked_since' => ['params' => ['date'], 'text' => ['en' => 'Blocked since [[:date]]']],
                        'total' => [
                            'params' => ['count'],
                            'number' => 'count',
                            'text' => ['en' => ['one' => '[[:count]] member', 'other' => '[[:count]] members']],
                        ],
                    ],
                ],
            ],
            'groups' => [
                'layout' => ['strings' => ['greeting' => ['params' => ['name'], 'text' => ['en' => 'Hello, [[:name]]']]]],
            ],
        ];
    }
}

/** Adds another string to the same framework group. */
final class InboxFixtureTranslations implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Fixture project declaration */
    public static function getCatalog(): array
    {
        return [
            'groups' => [
                'layout' => [
                    'strings' => [
                        'unread_total' => [
                            'params' => ['count'],
                            'number' => 'count',
                            'text' => ['en' => ['one' => '[[:count]] unread', 'other' => '[[:count]] unread']],
                        ],
                    ],
                ],
            ],
        ];
    }
}

/** Counts how many times it was asked. */
final class CountedFixtureTranslations implements CatalogProviderInterface
{
    public static int $asked = 0;

    /** @return array<string, array<string, mixed>> Empty project declaration */
    public static function getCatalog(): array
    {
        self::$asked++;

        return [];
    }
}

/** Leaves a new group without a purpose and turns the framework's simple string into a counted phrase. */
final class ConflictFixtureTranslations implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> Fixture project declaration */
    public static function getCatalog(): array
    {
        return [
            'groups' => [
                'presence' => ['strings' => ['online' => ['text' => ['en' => 'Online']]]],
                'layout' => [
                    'strings' => [
                        'menu_logout' => [
                            'params' => ['count'],
                            'number' => 'count',
                            'text' => ['en' => ['one' => 'Sign out of [[:count]] tab', 'other' => 'Sign out of [[:count]] tabs']],
                        ],
                    ],
                ],
            ],
        ];
    }
}

abstract class AbstractFixtureTranslations implements CatalogProviderInterface
{
}

final class UnaskedFixtureTranslations implements CatalogProviderInterface
{
    public const string ASKED = 'The translation provider was asked.';

    /** @return array<string, array<string, mixed>> Never returned */
    public static function getCatalog(): array
    {
        throw new LogicException(self::ASKED);
    }
}

/** A page declared the way it was before translations: only in the page catalog. */
final class FixturePageCatalog implements PageCatalogProviderInterface
{
    public const string QUEUE = 'fixture_queue';

    /** @return array<string, array{label: string, lead: string, parent: string}> Fixture page */
    public static function pages(): array
    {
        return [
            self::QUEUE => [
                PageCatalogConstants::CATALOG_ENTRY_LABEL => 'Moderation queue',
                PageCatalogConstants::CATALOG_ENTRY_LEAD => 'Reports waiting for a moderator.',
                PageCatalogConstants::CATALOG_ENTRY_PARENT => HilosPageConstants::HILOS_DASHBOARD,
            ],
        ];
    }

    /** @return list<array{title: string, description: string, items: list<string>}> No dashboard cards */
    public static function dashboardSections(): array
    {
        return [];
    }
}
