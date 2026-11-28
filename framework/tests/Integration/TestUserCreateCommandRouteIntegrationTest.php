<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\Library\AbstractUsersLibraryAgent;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Hilos;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Weekday;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSignificance;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tests\Unit\Core\CLI\Commands\UserTestFixtureCommandsTest;
use PHPUnit\Framework\Attributes\DataProvider;

/** Exercises real commits and rollbacks through the users owner's command handler. */
final class TestUserCreateCommandRouteIntegrationTest extends HilosSessionIntegrationTestCase
{
    private const array I18N_TABLES = ['hilos_language', 'hilos_country', 'hilos_locale'];
    private const string I18N_OWNER = 'test-agent:i18n-reference';

    private string $previousAppClass;
    private ?SignalRouter $previousRouter = null;
    private ?RtContext $previousRt = null;
    private string|false $previousDefaultLanguage = false;
    private TestUserCreateRouteLibrary $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDefaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        self::runI18nStubs(down: true);
        self::runI18nStubs(down: false);
        $this->previousAppClass = Hilos::appClass();
        TestUserCreateLegalHilos::initBrowser();
        $this->previousRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = null;
        $this->library = new TestUserCreateRouteLibrary();
        OwnershipDeclaration::claimDb($this->library::class, $this->library->getId());
        Database::configure(
            index: 1,
            host: Hilos::$env[EnvConstants::DB_HOST]->string(),
            user: Hilos::$env[EnvConstants::DB_USERNAME]->string(),
            password: Hilos::$env[EnvConstants::DB_PASSWORD]->string(),
            database: Hilos::$env[EnvConstants::DB_DATABASE]->string(),
            port: Hilos::$env[EnvConstants::DB_PORT]->int(),
            charset: DatabaseConnectionDefaults::CHARSET,
        );
        Database::connect(1);
    }

    protected function tearDown(): void
    {
        TruthSourceRegistry::unregisterAgent(self::I18N_OWNER);
        self::runI18nStubs(down: true);
        if ($this->previousDefaultLanguage === false) {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        } else {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $this->previousDefaultLanguage);
        }
        TruthSourceRegistry::unregisterAgent($this->library->getId());
        SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->library->getId()));
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRt;
        $this->previousAppClass::initBrowser();
        parent::tearDown();
    }

    /** @return iterable<string, array{?string, ?string, ?string}> Identity and theme choices */
    public static function creations(): iterable
    {
        yield 'password null theme' => [UserTestFixtureCommandsTest::FIXTURE_PASSWORD_HASH, null, null];
        yield 'password SMS dark' => [UserTestFixtureCommandsTest::FIXTURE_PASSWORD_HASH, '+48123456789', 'dark'];
        yield 'passwordless light' => [null, null, 'light'];
        yield 'passwordless SMS system' => [null, '+48123456789', 'system'];
    }

    /**
     * @param ?string $hash Precomputed hash or passwordless
     * @param ?string $phone Optional SMS identity
     * @param ?string $theme Optional theme
     */
    #[DataProvider('creations')]
    public function testCreatesCommittedVerifiedIdentitiesAndCurrentAcceptances(?string $hash, ?string $phone, ?string $theme): void
    {
        $reply = $this->command(['email' => ' Fixture@Example.test ', 'passwordHash' => $hash, 'themePick' => $theme, 'phone' => $phone]);
        self::assertTrue($reply->isOk(), json_encode($reply->payload));
        $userId = $reply->payload['userId'];
        self::assertIsInt($userId);
        self::assertGreaterThan(0, $userId);
        self::assertSame(['userId' => $userId, 'email' => 'fixture@example.test', 'name' => 'fixture'], $reply->payload);
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame([[ $userId, 'fixture@example.test', false ]], $this->library->hooks);
        self::assertSame([1], $this->library->committedRowsAtHook);
        self::assertSame($phone === null ? 4 : 5, $this->library->syncFrames);

        $person = Database::sql('SELECT `name`, `theme_pick`, `theme_pick_initialized` FROM `hilos_user` WHERE `id` = ?', [$userId], index: 1);
        $row = $person->first()->row();
        self::assertSame(['name' => 'fixture', 'theme_pick' => $theme, 'theme_pick_initialized' => $theme === null ? '0' : '1'], $row);
        $identities = Database::sql('SELECT `user_id`, `type`, `identifier`, `secret`, `verified` FROM `hilos_identity` ORDER BY `id`', index: 1);
        $expected = [['user_id' => (string)$userId, 'type' => $hash === null ? 'magic_link' : 'password',
            'identifier' => 'fixture@example.test', 'secret' => $hash, 'verified' => '1']];
        if ($phone !== null) {
            $expected[] = ['user_id' => (string)$userId, 'type' => 'sms', 'identifier' => $phone, 'secret' => null, 'verified' => '1'];
        }
        self::assertSame($expected, $identities->first()->rows());
        $acceptances = Database::sql('SELECT `user_id`, `document`, `revision_id` FROM `hilos_legal_acceptance` ORDER BY `document`', index: 1);
        self::assertSame([
            ['user_id' => (string)$userId, 'document' => 'privacy', 'revision_id' => 'privacy-current'],
            ['user_id' => (string)$userId, 'document' => 'terms', 'revision_id' => 'terms-current'],
        ], $acceptances->first()->rows());
    }

    public function testTheSharedFixtureHashMatchesThePasswordWithoutHashingInTheHandler(): void
    {
        self::assertTrue(password_verify(UserTestFixtureCommandsTest::PASSWORD, UserTestFixtureCommandsTest::FIXTURE_PASSWORD_HASH));
    }

    public function testNoCatalogAndOmittedPhoneCreateOneIdentityAndNoAcceptances(): void
    {
        TestUserCreateEmptyHilos::initBrowser();
        self::assertTrue($this->command(['email' => 'empty@example.test', 'passwordHash' => null, 'themePick' => null])->isOk());
        self::assertSame([1, 1, 0], self::rowCounts());
        self::assertCount(1, $this->library->hooks);
    }

    public function testFailureAfterTheFirstWriteRollsBackAndPublishesNoPartialAccount(): void
    {
        $this->library->failAfterCreate = true;
        $reply = $this->command(self::payload());
        self::assertFalse($reply->isOk());
        self::assertSame(1, $this->library->createCalls);
        self::assertSame([0, 0, 0], self::rowCounts());
        self::assertArrayNotHasKey($this->library->attemptedUserId, Hilos::$db->users);
        self::assertFalse(Database::hasOpenTransactions());
        self::assertSame([], $this->library->hooks);
        self::assertSame(0, $this->library->syncFrames);
    }

    public function testDuplicateEmailAndPhoneRollBackWithoutAnOrphanOrSecondHook(): void
    {
        $payload = [...self::payload(), 'phone' => '+48123456789'];
        $created = $this->command($payload);
        self::assertTrue($created->isOk());
        foreach ([$payload, [...$payload, 'email' => 'different@example.test']] as $duplicate) {
            $beforeSync = $this->library->syncFrames;
            self::assertFalse($this->command($duplicate)->isOk());
            self::assertSame([1, 2, 2], self::rowCounts());
            self::assertArrayNotHasKey($this->library->attemptedUserId, Hilos::$db->users);
            self::assertFalse(Database::hasOpenTransactions());
            self::assertCount(1, $this->library->hooks);
            self::assertSame($beforeSync, $this->library->syncFrames);
        }
    }

    /** @return iterable<string, array{array}> Invalid JSON payloads */
    public static function invalidPayloads(): iterable
    {
        foreach (['email', 'passwordHash', 'themePick'] as $key) {
            $payload = self::payload();
            unset($payload[$key]);
            yield 'missing ' . $key => [$payload];
        }
        foreach ([false, 1, [], null, '', 'invalid'] as $i => $email) {
            yield 'email ' . $i => [[...self::payload(), 'email' => $email]];
        }
        foreach ([false, 1, [], '', 'plaintext', '$2y$broken'] as $i => $hash) {
            yield 'hash ' . $i => [[...self::payload(), 'passwordHash' => $hash]];
        }
        foreach ([false, 1, [], '', 'blue'] as $i => $theme) {
            yield 'theme ' . $i => [[...self::payload(), 'themePick' => $theme]];
        }
        foreach ([false, 1, [], '', '48123456789', '+48 123456789', '+01234567890', '+123'] as $i => $phone) {
            yield 'phone ' . $i => [[...self::payload(), 'phone' => $phone]];
        }
        foreach ([false, 1, [], ''] as $i => $languageCode) {
            yield 'languageCode ' . $i => [[...self::payload(), 'languageCode' => $languageCode]];
        }
        foreach ([false, 1, [], ''] as $i => $localeCode) {
            yield 'localeCode ' . $i => [[...self::payload(), 'languageCode' => 'ru', 'localeCode' => $localeCode]];
        }
        yield 'localeCode without languageCode' => [[...self::payload(), 'localeCode' => 'ru-UA']];
    }

    /** @param array $payload Malformed command payload */
    #[DataProvider('invalidPayloads')]
    public function testInvalidBoundaryOrValuesNeverReachTheFirstWrite(array $payload): void
    {
        self::assertFalse($this->command($payload)->isOk());
        self::assertSame(0, $this->library->createCalls);
        self::assertSame([0, 0, 0], self::rowCounts());
        self::assertSame([], $this->library->hooks);
    }

    /**
     * @param array<string, mixed> $payload Incoming JSON boundary
     * @return CommandReplyDTO Exactly one reply from the real handler
     */
    private function command(array $payload): CommandReplyDTO
    {
        ExecutionContext::run(new ExecutionFrame(agentId: $this->library->getId()), fn () => $this->library->onSignalCommand(
            new CommandRequestDTO('create-cid', CliCommands::USER_TEST_CREATE, $payload), '', '',
        ));
        $replies = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof CommandReplyDTO) {
                $replies[] = $signal->data;
            } elseif ($signal->signalSource->getSource() === SignalSource::DB) {
                $this->library->syncFrames++;
            }
        }
        self::assertCount(1, $replies);
        self::assertSame('create-cid', $replies[0]->correlationId);

        return $replies[0];
    }

    public function testCreatesAccountWithLanguageAndLocale(): void
    {
        TestUserCreateI18nHilos::initBrowser();
        $ids = $this->seedI18nReference();

        // 1. Language and regional variant
        $reply = $this->command([
            ...self::payload(),
            'email' => 'variant@example.test',
            'languageCode' => 'ru',
            'localeCode' => 'ru-UA',
        ]);
        self::assertTrue($reply->isOk(), json_encode($reply->payload));
        $userId = $reply->payload['userId'];
        self::assertSame(['userId' => $userId, 'email' => 'variant@example.test', 'name' => 'variant'], $reply->payload);
        $person = Database::sql(
            'SELECT `name`, `theme_pick`, `theme_pick_initialized`, `language_id`, `locale_id` FROM `hilos_user` WHERE `id` = ?',
            [$userId],
            index: 1,
        );
        $row = $person->first()->row();
        self::assertSame((string)$ids['ruId'], $row['language_id']);
        self::assertSame((string)$ids['ruUaId'], $row['locale_id']);

        // 2. Language only
        $replyLangOnly = $this->command([
            ...self::payload(),
            'email' => 'langonly@example.test',
            'languageCode' => 'ru',
            'localeCode' => null,
        ]);
        self::assertTrue($replyLangOnly->isOk(), json_encode($replyLangOnly->payload));
        $userIdLangOnly = $replyLangOnly->payload['userId'];
        self::assertSame(['userId' => $userIdLangOnly, 'email' => 'langonly@example.test', 'name' => 'langonly'], $replyLangOnly->payload);
        $personLangOnly = Database::sql(
            'SELECT `name`, `theme_pick`, `theme_pick_initialized`, `language_id`, `locale_id` FROM `hilos_user` WHERE `id` = ?',
            [$userIdLangOnly],
            index: 1,
        );
        $rowLangOnly = $personLangOnly->first()->row();
        self::assertSame((string)$ids['ruId'], $rowLangOnly['language_id']);
        self::assertNull($rowLangOnly['locale_id']);

        // 3. Variant without country
        $replyNoCountry = $this->command([
            ...self::payload(),
            'email' => 'nocountry@example.test',
            'languageCode' => 'ru',
            'localeCode' => 'ru',
        ]);
        self::assertTrue($replyNoCountry->isOk(), json_encode($replyNoCountry->payload));
        $userIdNoCountry = $replyNoCountry->payload['userId'];
        self::assertSame(['userId' => $userIdNoCountry, 'email' => 'nocountry@example.test', 'name' => 'nocountry'], $replyNoCountry->payload);
        $personNoCountry = Database::sql(
            'SELECT `name`, `theme_pick`, `theme_pick_initialized`, `language_id`, `locale_id` FROM `hilos_user` WHERE `id` = ?',
            [$userIdNoCountry],
            index: 1,
        );
        $rowNoCountry = $personNoCountry->first()->row();
        self::assertSame((string)$ids['ruId'], $rowNoCountry['language_id']);
        self::assertSame((string)$ids['ruLocaleId'], $rowNoCountry['locale_id']);
    }

    public function testRefusesInvalidLanguageAndLocaleChoices(): void
    {
        TestUserCreateI18nHilos::initBrowser();
        $this->seedI18nReference();

        $cases = [
            'switched-off de' => [
                'payload' => [...self::payload(), 'languageCode' => 'de', 'localeCode' => null],
                'expectedRefusal' => 'Choose a language that is switched on.',
            ],
            'unknown fr' => [
                'payload' => [...self::payload(), 'languageCode' => 'fr', 'localeCode' => null],
                'expectedRefusal' => 'Choose a language that is switched on.',
            ],
            'ru-KZ' => [
                'payload' => [...self::payload(), 'languageCode' => 'ru', 'localeCode' => 'ru-KZ'],
                'expectedRefusal' => 'Choose a region of this language that is switched on.',
            ],
            'foreign language variant' => [
                'payload' => [...self::payload(), 'languageCode' => 'ru', 'localeCode' => 'en'],
                'expectedRefusal' => 'Choose a region of this language that is switched on.',
            ],
            'switched-off country variant' => [
                'payload' => [...self::payload(), 'languageCode' => 'ru', 'localeCode' => 'ru-BY'],
                'expectedRefusal' => 'Choose a region of this language that is switched on.',
            ],
        ];

        foreach ($cases as $label => $case) {
            $reply = $this->command($case['payload']);
            self::assertFalse($reply->isOk(), "Case {$label} should have failed");
            self::assertSame($case['expectedRefusal'], $reply->payload['message'] ?? null, "Case {$label}");
            self::assertSame([0, 0, 0], self::rowCounts(), "Case {$label} rowCounts");
            self::assertSame([], $this->library->hooks, "Case {$label} hooks");
        }
    }

    public function testRefusesLanguageChoiceWithoutI18nFeature(): void
    {
        TestUserCreateLegalHilos::initBrowser();
        $reply = $this->command([...self::payload(), 'languageCode' => 'ru', 'localeCode' => null]);
        self::assertFalse($reply->isOk());
        self::assertSame('Language choice is not available here.', $reply->payload['message'] ?? null);
        self::assertSame([0, 0, 0], self::rowCounts());
        self::assertSame([], $this->library->hooks);
    }

    /**
     * Seeds reference languages, locales and countries for i18n tests.
     *
     * @return array<string, int> Stored ids of reference rows
     */
    private function seedI18nReference(): array
    {
        foreach ([HilosDbContext::languages, HilosDbContext::countries, HilosDbContext::locales] as $collection) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::I18N_OWNER);
        }

        return ExecutionContext::run(new ExecutionFrame(agentId: self::I18N_OWNER), static function (): array {
            $formats = new LocaleFormats(
                'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
            );

            $en = Hilos::$db->languages->actions->create('en', 'English', false);
            $en->actions->switchOn();
            $enLocale = Hilos::$db->locales->actions->create($en, null, $formats);
            $enLocale->actions->switchOn();

            $ru = Hilos::$db->languages->actions->create('ru', 'Русский', false);
            $ru->actions->switchOn();
            $ruLocale = Hilos::$db->locales->actions->create($ru, null, $formats);
            $ruLocale->actions->switchOn();

            $ua = Hilos::$db->countries->actions->create('ua', '₴', 'UAH');
            $ua->actions->switchOn();
            $ruUa = Hilos::$db->locales->actions->create($ru, $ua, $formats);
            $ruUa->actions->switchOn();

            $kz = Hilos::$db->countries->actions->create('kz', '₸', 'KZT');
            $kz->actions->switchOn();
            $ruKz = Hilos::$db->locales->actions->create($ru, $kz, $formats);

            $de = Hilos::$db->languages->actions->create('de', 'Deutsch', false);

            $by = Hilos::$db->countries->actions->create('by', 'Br', 'BYN');
            $ruBy = Hilos::$db->locales->actions->create($ru, $by, $formats);
            $ruBy->actions->switchOn();

            return [
                'ruId' => $ru->id,
                'ruLocaleId' => $ruLocale->id,
                'ruUaId' => $ruUa->id,
                'ruKzId' => $ruKz->id,
                'deId' => $de->id,
                'enLocaleId' => $enLocale->id,
                'ruById' => $ruBy->id,
            ];
        });
    }

    private static function runI18nStubs(bool $down): void
    {
        foreach ($down ? array_reverse(self::I18N_TABLES) : self::I18N_TABLES as $table) {
            $filename = $down ? "create_{$table}_down.sql" : "create_{$table}.sql";
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$filename}";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }

    /** @return array<string, mixed> Valid password fixture request */
    private static function payload(): array
    {
        return ['email' => 'fixture@example.test', 'passwordHash' => UserTestFixtureCommandsTest::FIXTURE_PASSWORD_HASH, 'themePick' => null];
    }

    /** @return list<int> Committed counts seen outside the handler's connection */
    private static function rowCounts(): array
    {
        $counts = [];
        foreach (['hilos_user', 'hilos_identity', 'hilos_legal_acceptance'] as $table) {
            $count = Database::sql('SELECT COUNT(*) AS n FROM `' . $table . '`', index: 1);
            $counts[] = (int)$count->first()->row()['n'];
        }

        return $counts;
    }
}

/** Keeps the owner's normal writes and provides a failure immediately after the user insert. */
final class TestUserCreateRouteLibrary extends AbstractUsersLibraryAgent
{
    public bool $failAfterCreate = false;
    public int $createCalls = 0;
    public ?int $attemptedUserId = null;
    public array $hooks = [];
    public array $committedRowsAtHook = [];
    public int $syncFrames = 0;

    /**
     * @param string $displayName Derived account name
     * @param ?string $themePick Account theme
     * @param ?int $languageId Stored language ID; null when not chosen
     * @param ?int $localeId Stored regional dialect ID; null when not chosen
     * @return int Real created row id
     */
    public function createUser(
        string $displayName,
        ?string $themePick,
        ?int $languageId = null,
        ?int $localeId = null,
    ): int {
        $this->createCalls++;
        $this->attemptedUserId = parent::createUser($displayName, $themePick, $languageId, $localeId);
        if ($this->failAfterCreate) {
            throw new ValidationException('Forced failure after user insert');
        }

        return $this->attemptedUserId;
    }

    /**
     * @param int $userId Created account
     * @param string $identifier Normalized email
     */
    public function afterUserCreated(int $userId, string $identifier): void
    {
        $this->hooks[] = [$userId, $identifier, Database::hasOpenTransactions()];
        $count = Database::sql('SELECT COUNT(*) AS n FROM `hilos_user` WHERE `id` = ?', [$userId], index: 1);
        $this->committedRowsAtHook[] = (int)$count->first()->row()['n'];
    }
}

final class TestUserCreateLegalCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Current and historical fixture revisions */
    public static function revisions(): array
    {
        return [
            'terms' => [
                new LegalRevision(LegalDocument::TERMS, 'terms-old', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
                new LegalRevision(LegalDocument::TERMS, 'terms-current', '2026-02-01', 1, LegalSignificance::EDITORIAL, '2026-02-01', []),
            ],
            'privacy' => [
                new LegalRevision(LegalDocument::PRIVACY, 'privacy-current', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
            ],
        ];
    }
}

abstract class TestUserCreateLegalHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = TestUserCreateLegalCatalog::class;
}

abstract class TestUserCreateI18nHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = TestUserCreateLegalCatalog::class;
    protected const array FEATURES = [HilosFeature::AUTH, HilosFeature::I18N];
}

abstract class TestUserCreateEmptyHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = null;
}
