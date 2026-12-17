<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Schema\Schema;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\LocaleTemplates;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Testing\IntegrationTest;
use PHPUnit\Framework\Attributes\DataProvider;

/** The i18n tables and their library's write claim, with English as the configured default language. */
abstract class I18nExampleInstallationEnvironment extends StubTablesRollbackEnvironment
{
    /** Agent the library's writes run as. */
    protected const string LIBRARY_WRITER = 'i18n-example-installation-test';

    /** Tables created from their migration stubs beside the parent's, in creation order. */
    private const array TABLES = ['hilos_language', 'hilos_country', 'hilos_locale', 'hilos_country_name', 'hilos_language_name'];

    private string|false $previousDefaultLanguage;
    private ?int $writerToken = null;

    /** Mounts the i18n tables and their writer before the rollback scope. */
    protected function prepareIntegrationEnvironment(): void
    {
        $this->previousDefaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        parent::prepareIntegrationEnvironment();
        $this->createStubTables(...self::TABLES);
        Schema::reset();
        Schema::initialize();
        foreach ([
            HilosDbContext::languages,
            HilosDbContext::countries,
            HilosDbContext::locales,
            HilosDbContext::languageNames,
            HilosDbContext::countryNames,
        ] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::LIBRARY_WRITER);
        }
        $this->writerToken = ExecutionContext::push(new ExecutionFrame(agentId: self::LIBRARY_WRITER));
    }

    /** Releases the writer and the test schema and restores the default language. */
    protected function releaseIntegrationEnvironment(): void
    {
        try {
            if ($this->writerToken !== null) {
                ExecutionContext::pop($this->writerToken);
                $this->writerToken = null;
            }
            TruthSourceRegistry::unregisterAgent(self::LIBRARY_WRITER);
        } finally {
            try {
                parent::releaseIntegrationEnvironment();
            } finally {
                putenv($this->previousDefaultLanguage === false
                    ? EnvConstants::HILOS_DEFAULT_LANGUAGE->name
                    : EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $this->previousDefaultLanguage);
            }
        }
    }
}

/**
 * test:i18n:example:install and test:i18n:example:clear (HIL-2645): the whole example of the mockups
 * in one command each, checked before the first write and written in one transaction.
 */
#[IntegrationTest]
final class I18nExampleInstallationCommandIntegrationTest extends I18nExampleInstallationEnvironment
{
    /** @var list<string> Locale codes of the example in its order */
    private const array EXAMPLE_LOCALES = [
        'ru', 'ru-BY', 'ru-RU', 'ru-UA', 'ru-KZ', 'de', 'de-AT', 'de-DE', 'pt', 'pt-BR', 'pt-PT', 'en-GB', 'en-US',
    ];

    /**
     * A stand's default language with its countries, where en-GB is already gb's default locale.
     *
     * @throws HilosException When a fixture row cannot be written
     */
    protected function setUpInTransaction(): void
    {
        Hilos::$db->countries->actions->takeFromCatalog();
        $english = Hilos::$db->languages->actions->createWithCatalogNames('en', 'English', false);
        $english->actions->switchOn();
        $british = Hilos::$db->locales->actions->create(
            $english,
            Hilos::$db->countries['gb'],
            LocaleFormats::ofCatalog(BuiltInI18nCatalog::locale('en-GB')),
        );
        $british->actions->switchOn();
        $gb = Hilos::$db->countries['gb'];
        $gb->actions->update($gb->currencySymbol, $gb->currencyCode, $british->id);
        $gb->actions->switchOn();
    }

    public function testInstallWritesTheWholeExampleAndRepliesRowsByCode(): void
    {
        $previousBritish = Hilos::$db->locales['en-GB']->id;

        $reply = $this->command(CliCommands::I18N_TEST_EXAMPLE_INSTALL, self::example());

        self::assertTrue($reply->isOk(), print_r($reply->payload, true));
        self::assertSame(['languages', 'countries', 'locales'], array_keys($reply->payload));
        self::assertSame(['ru', 'de', 'pt', 'uk'], array_keys($reply->payload['languages']));
        foreach (['ru' => true, 'de' => true, 'pt' => true, 'uk' => false] as $code => $enabled) {
            $language = Hilos::$db->languages[$code];
            self::assertSame(['id' => $language->id, 'code' => $code, 'enabled' => $enabled], $reply->payload['languages'][$code]);
            self::assertSame($enabled, $language->enabled);
        }
        self::assertSame('Русский', Hilos::$db->languages['ru']->nativeName);
        self::assertSame(['by', 'kz'], array_keys($reply->payload['countries']));
        foreach (['by' => ['Br', 'BYN'], 'kz' => ['₸', 'KZT']] as $code => [$symbol, $currency]) {
            $country = Hilos::$db->countries[$code];
            self::assertSame(['id' => $country->id, 'code' => $code, 'enabled' => false], $reply->payload['countries'][$code]);
            self::assertFalse($country->enabled);
            self::assertSame($symbol, $country->currencySymbol);
            self::assertSame($currency, $country->currencyCode);
        }
        self::assertSame(self::EXAMPLE_LOCALES, $reply->payload['locales']);

        foreach (self::EXAMPLE_LOCALES as $code) {
            self::assertSame($code !== 'ru-KZ', Hilos::$db->locales[$code]->enabled, $code);
        }
        self::assertSame(Hilos::$db->countries['by']->id, Hilos::$db->locales['ru-BY']->countryId);
        self::assertSame(Hilos::$db->countries['kz']->id, Hilos::$db->locales['ru-KZ']->countryId);
        self::assertSame(Hilos::$db->languages['ru']->id, Hilos::$db->locales['ru-KZ']->languageId);
        self::assertNull(Hilos::$db->locales['de']->countryId);
        self::assertEquals(LocaleTemplates::firsts(), LocaleFormats::ofLocale(Hilos::$db->locales['de']));
        self::assertEquals(
            LocaleFormats::ofCatalog(BuiltInI18nCatalog::locale('ru-KZ')),
            LocaleFormats::ofLocale(Hilos::$db->locales['ru-KZ']),
        );
        self::assertEquals(
            LocaleFormats::ofCatalog(BuiltInI18nCatalog::locale('pt-BR')),
            LocaleFormats::ofLocale(Hilos::$db->locales['pt-BR']),
        );

        // A reserved address is cleared as the locale clear does, then switched on anew.
        self::assertNotSame($previousBritish, Hilos::$db->locales['en-GB']->id);
        self::assertNull(Hilos::$db->countries['gb']->defaultLocaleId);
        self::assertTrue(Hilos::$db->countries['gb']->enabled);
        self::assertTrue(Hilos::$db->locales['en-US']->enabled);
    }

    public function testInstallBorrowsAKnownCountryAndSkipsALocaleLeftOff(): void
    {
        $payload = self::example();
        $payload['countries'][] = ['code' => 'gb', 'own' => false, 'currencySymbol' => '£', 'currencyCode' => 'GBP', 'enabled' => false];
        $payload['locales'][10]['enabled'] = false;

        $reply = $this->command(CliCommands::I18N_TEST_EXAMPLE_INSTALL, $payload);

        self::assertTrue($reply->isOk(), print_r($reply->payload, true));
        self::assertSame(['by', 'kz'], array_keys($reply->payload['countries']));
        self::assertTrue(Hilos::$db->countries['gb']->enabled);
        self::assertNotContains('pt-PT', $reply->payload['locales']);
        self::assertArrayNotHasKey('pt-PT', Hilos::$db->locales);
    }

    /** @return iterable<string, array{?Closure(): void, Closure(array): array, string}> */
    public static function refusedInstallations(): iterable
    {
        $unchanged = static fn (array $payload): array => $payload;
        yield 'occupied language' => [
            static function (): void {
                Hilos::$db->languages->actions->createWithCatalogNames('de', 'Deutsch', false);
            },
            $unchanged,
            "Language 'de' already exists.",
        ];
        yield 'occupied own country' => [
            static function (): void {
                Hilos::$db->countries->actions->create('kz', '₸', 'KZT');
            },
            $unchanged,
            "Country 'kz' already exists.",
        ];
        yield 'occupied manual locale' => [
            static function (): void {
                $german = Hilos::$db->languages->actions->createWithCatalogNames('de', 'Deutsch', false);
                Hilos::$db->locales->actions->create($german, null, LocaleTemplates::firsts());
            },
            static function (array $payload): array {
                unset($payload['languages'][1]);
                $payload['languages'] = array_values($payload['languages']);

                return $payload;
            },
            "Locale 'de' already exists.",
        ];
        yield 'locale language neither exists nor comes with the example' => [
            null,
            static function (array $payload): array {
                unset($payload['languages'][2]);
                $payload['languages'] = array_values($payload['languages']);

                return $payload;
            },
            "Language 'pt' does not exist",
        ];
        yield 'locale country neither exists nor comes with the example' => [
            null,
            static function (array $payload): array {
                unset($payload['countries'][0]);
                $payload['countries'] = array_values($payload['countries']);

                return $payload;
            },
            "Country 'by' does not exist",
        ];
        yield 'reserved default locale' => [
            null,
            static function (array $payload): array {
                $payload['locales'][] = ['code' => 'en', 'enabled' => true, 'reserved' => true];

                return $payload;
            },
            'The default locale cannot be removed by test cleanup.',
        ];
        yield 'catalog lacks a locale to switch on' => [
            null,
            static function (array $payload): array {
                unset($payload['locales'][5]['manual']);

                return $payload;
            },
            "The built-in catalog has no locale without a country for 'de'",
        ];
        yield 'malformed locale address' => [
            null,
            static function (array $payload): array {
                $payload['locales'][1]['code'] = 'ru-by';

                return $payload;
            },
            "Locale code 'ru-by' must be a language code or a language-COUNTRY pair",
        ];
        yield 'row without a required field' => [
            null,
            static function (array $payload): array {
                unset($payload['languages'][3]['nativeName']);

                return $payload;
            },
            'Payload carries no string under key nativeName',
        ];
        yield 'list that is not a list of rows' => [
            null,
            static function (array $payload): array {
                $payload['locales'] = 'ru';

                return $payload;
            },
            'Payload carries no array under key locales',
        ];
        yield 'write refused after the languages were written' => [
            null,
            static function (array $payload): array {
                $payload['countries'][1]['currencyCode'] = 'kzt';

                return $payload;
            },
            'Country currency code must have three uppercase letters',
        ];
    }

    /**
     * @param ?Closure(): void $prepare Rows written before the command, or null
     * @param Closure(array): array $change Change from the example to the refused request
     * @param string $message Exact refusal
     */
    #[DataProvider('refusedInstallations')]
    public function testRefusedInstallLeavesTheTablesAsBeforeTheCommand(?Closure $prepare, Closure $change, string $message): void
    {
        if ($prepare !== null) {
            $prepare();
        }
        $before = self::fixtureRows();

        $reply = $this->command(CliCommands::I18N_TEST_EXAMPLE_INSTALL, $change(self::example()));

        self::assertFalse($reply->isOk());
        self::assertSame($message, self::message($reply));
        self::assertSame($before, self::fixtureRows());
    }

    public function testClearRemovesTheExampleAndARepeatChangesNothing(): void
    {
        $languages = Database::sql('SELECT * FROM hilos_language ORDER BY id')->rows();
        $installed = $this->command(CliCommands::I18N_TEST_EXAMPLE_INSTALL, self::example())->payload;
        $codes = [
            'languages' => array_keys($installed['languages']),
            'countries' => array_keys($installed['countries']),
            'locales' => $installed['locales'],
        ];

        $reply = $this->command(CliCommands::I18N_TEST_EXAMPLE_CLEAR, $codes);

        self::assertTrue($reply->isOk(), print_r($reply->payload, true));
        self::assertSame($codes, $reply->payload);
        self::assertSame($languages, Database::sql('SELECT * FROM hilos_language ORDER BY id')->rows());
        foreach (['by', 'kz'] as $code) {
            self::assertArrayNotHasKey($code, Hilos::$db->countries);
        }
        foreach (self::EXAMPLE_LOCALES as $code) {
            self::assertArrayNotHasKey($code, Hilos::$db->locales);
        }
        $removed = array_column($installed['languages'], 'id');
        self::assertSame([], Database::sql(
            'SELECT * FROM hilos_country_name WHERE language_id IN (' . implode(',', $removed) . ')',
        )->rows());
        $after = self::fixtureRows();

        $repeat = $this->command(CliCommands::I18N_TEST_EXAMPLE_CLEAR, $codes);

        self::assertTrue($repeat->isOk(), print_r($repeat->payload, true));
        self::assertSame($codes, $repeat->payload);
        self::assertSame($after, self::fixtureRows());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function refusedClears(): iterable
    {
        yield 'default language' => ['languages', 'en', 'The default language cannot be removed by test cleanup.'];
        yield 'built-in country' => ['countries', 'gb', 'A built-in country cannot be removed by test cleanup.'];
        yield 'default locale' => ['locales', 'en', 'The default locale cannot be removed by test cleanup.'];
    }

    /**
     * @param string $list List the protected address is added to
     * @param string $code Protected address
     * @param string $message Exact refusal of the single clear command
     */
    #[DataProvider('refusedClears')]
    public function testClearRefusesAProtectedAddressBeforeTheFirstRemoval(string $list, string $code, string $message): void
    {
        $installed = $this->command(CliCommands::I18N_TEST_EXAMPLE_INSTALL, self::example())->payload;
        $codes = [
            'languages' => array_keys($installed['languages']),
            'countries' => array_keys($installed['countries']),
            'locales' => $installed['locales'],
        ];
        $codes[$list][] = $code;
        $before = self::fixtureRows();

        $reply = $this->command(CliCommands::I18N_TEST_EXAMPLE_CLEAR, $codes);

        self::assertFalse($reply->isOk());
        self::assertSame($message, self::message($reply));
        self::assertSame($before, self::fixtureRows());
    }

    public function testClearRefusesAListThatIsNotAListOfCodes(): void
    {
        $before = self::fixtureRows();

        $reply = $this->command(CliCommands::I18N_TEST_EXAMPLE_CLEAR, ['languages' => [], 'countries' => [], 'locales' => [['code' => 'en-GB']]]);

        self::assertFalse($reply->isOk());
        self::assertSame('Payload carries no list of codes under key locales', self::message($reply));
        self::assertSame($before, self::fixtureRows());
    }

    /** @return array<string, list<array<string, mixed>>> The example of framework/frontend/scripts/i18nFixtures.mjs */
    private static function example(): array
    {
        return [
            'languages' => [
                ['code' => 'ru', 'nativeName' => 'Русский', 'enabled' => true],
                ['code' => 'de', 'nativeName' => 'Deutsch', 'enabled' => true],
                ['code' => 'pt', 'nativeName' => 'Português', 'enabled' => true],
                ['code' => 'uk', 'nativeName' => 'Українська', 'enabled' => false],
            ],
            'countries' => [
                ['code' => 'by', 'own' => true, 'currencySymbol' => 'Br', 'currencyCode' => 'BYN', 'enabled' => false],
                ['code' => 'kz', 'own' => true, 'currencySymbol' => '₸', 'currencyCode' => 'KZT', 'enabled' => false],
            ],
            'locales' => [
                ['code' => 'ru', 'enabled' => true],
                ['code' => 'ru-BY', 'enabled' => true],
                ['code' => 'ru-RU', 'enabled' => true],
                ['code' => 'ru-UA', 'enabled' => true],
                ['code' => 'ru-KZ', 'enabled' => false, 'manual' => true],
                ['code' => 'de', 'enabled' => true, 'manual' => true],
                ['code' => 'de-AT', 'enabled' => true],
                ['code' => 'de-DE', 'enabled' => true],
                ['code' => 'pt', 'enabled' => true],
                ['code' => 'pt-BR', 'enabled' => true],
                ['code' => 'pt-PT', 'enabled' => true],
                ['code' => 'en-GB', 'enabled' => true, 'reserved' => true],
                ['code' => 'en-US', 'enabled' => true, 'reserved' => true],
            ],
        ];
    }

    /** @return array Independent snapshots of the i18n tables */
    private static function fixtureRows(): array
    {
        return [
            Database::sql('SELECT * FROM hilos_language ORDER BY id')->rows(),
            Database::sql('SELECT * FROM hilos_country ORDER BY id')->rows(),
            Database::sql('SELECT * FROM hilos_locale ORDER BY id')->rows(),
            Database::sql('SELECT * FROM hilos_country_name ORDER BY id')->rows(),
            Database::sql('SELECT * FROM hilos_language_name ORDER BY id')->rows(),
        ];
    }

    /**
     * @param CommandReplyDTO $reply Refusing command reply
     * @return string Its refusal text
     */
    private static function message(CommandReplyDTO $reply): string
    {
        return $reply->payload[CommandConstants::FIELD_MESSAGE];
    }

    /**
     * @param string $command Library fixture command
     * @param array<string, mixed> $payload Command payload
     * @return CommandReplyDTO The command's single correlated reply
     */
    private function command(string $command, array $payload): CommandReplyDTO
    {
        $previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        Hilos::$sr->dbSyncBroadcastEnabled = false;
        try {
            new I18nLibraryAgent()->onSignalCommand(new CommandRequestDTO('i18n-example', $command, $payload), 'cli', $command);
            $signal = Hilos::$sr->getNextQueuedSignal();
            self::assertNotNull($signal);
            self::assertSame(SignalTypeConstants::COMMAND_REPLY, $signal->signalType->getType());
            self::assertInstanceOf(CommandReplyDTO::class, $signal->data);
            self::assertSame('i18n-example', $signal->data->correlationId);
            self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'A fixture command replies exactly once');

            return $signal->data;
        } finally {
            Hilos::$sr = $previousRouter;
        }
    }
}
