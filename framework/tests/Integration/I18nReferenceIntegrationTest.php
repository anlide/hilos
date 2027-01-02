<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Backup\Anonymization\AnonymizationCoverageValidator;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceChangeSubscriberInterface;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\Entity\Item\Setting as EntitySetting;
use Hilos\Database\Entity\Item\Language as EntityLanguage;
use Hilos\Database\Entity\Item\LanguageName as EntityLanguageName;
use Hilos\Database\Entity\Item\CountryName as EntityCountryName;
use Hilos\Database\Entity\Item\Locale as EntityLocale;
use Hilos\Database\Object\Collection\CountryNames as ObjectCountryNames;
use Hilos\Database\Object\Collection\LanguageNames as ObjectLanguageNames;
use Hilos\Database\Object\Collection\Locales as ObjectLocales;
use Hilos\Database\Object\Item\Locale as ObjectLocale;
use Hilos\Database\Object\Item\CountryName as ObjectCountryName;
use Hilos\Database\Object\Item\LanguageName as ObjectLanguageName;
use Hilos\Database\Object\Objects;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\View\Collection\LanguageNames;
use Hilos\Database\View\Collection\Locales;
use Hilos\Database\Entity\Item\Country as EntityCountry;
use Hilos\Database\Object\Item\Country as ObjectCountry;
use Hilos\Database\View\Collection\CountryNames;
use Hilos\Database\Exception\SqlRuntime\DuplicateEntryException;
use Hilos\Database\Exception\SqlRuntime\ForeignKeyConstraintException;
use Hilos\Database\Schema\Schema;
use Hilos\Database\View\Item\Country;
use Hilos\Database\View\Item\Language;
use Hilos\Database\View\Item\Locale;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\Exception\I18nRowFrozenException;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\DTO\LanguageCardSummary;
use Hilos\I18n\Translation\TabTranslations;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Weekday;
use PHPUnit\Framework\Attributes\DataProvider;

/** Reference rows and their action doors against the live framework schema. */
final class I18nReferenceIntegrationTest extends FrameworkIntegrationTestCase
{
    /** People are here because a language's card counts the accounts that chose it. */
    private const array TABLES = [
        'hilos_user', 'hilos_setting', 'hilos_language', 'hilos_country', 'hilos_locale', 'hilos_language_name', 'hilos_country_name',
    ];
    private const string OWNER_AGENT_ID = 'test-agent:i18n-library';

    private ?DbContext $previousDb = null;
    private string|false $previousDefaultLanguage;
    private I18nChangeRecorder $changes;

    /**
     * @throws DatabaseException When a migration stub or schema refresh fails
     * @throws HilosException When the context cannot be configured
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDefaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        // These cases exercise ordinary reference rows, not the configured default.
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=es');
        self::runStubs(down: true);
        self::runStubs(down: false);
        Schema::reset();
        Schema::initialize();

        $this->previousDb = Hilos::$db;
        $db = new I18nReferenceTestDbContext();
        $db->configure();
        Hilos::$db = $db;

        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::languages, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::countries, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::locales, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::languageNames, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        TruthSourceRegistry::register(HilosDbContext::countryNames, TruthSourceKeys::all(), self::OWNER_AGENT_ID);
        ExecutionContext::setCurrentAgentId(self::OWNER_AGENT_ID);
        SourceChangeBus::reset();
        $this->changes = new I18nChangeRecorder();
        SourceChangeBus::subscribe($this->changes);
    }

    /** @throws DatabaseException When dropping the stub table fails */
    protected function tearDown(): void
    {
        ExecutionContext::setCurrentAgentId(null);
        TruthSourceRegistry::unregisterAgent(self::OWNER_AGENT_ID);
        SourceChangeBus::reset();
        Hilos::$db = $this->previousDb;
        self::runStubs(down: true);
        Schema::reset();
        if ($this->previousDefaultLanguage === false) {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        } else {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $this->previousDefaultLanguage);
        }
        parent::tearDown();
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testLanguageReadsByCodeAndIdAndStartsSwitchedOff(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);

        $this->assertNotNull($language->id);
        $this->assertSame('en', $language->code);
        $this->assertSame('English', $language->nativeName);
        $this->assertFalse($language->enabled);
        $this->assertSame($language->id, Hilos::$db->languages['en']->id);
        $this->assertSame($language->id, Hilos::$db->languages[$language->id]->id);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testLanguageRejectsMalformedCodesAndDuplicateCode(): void
    {
        foreach (['EN', 'eng', ''] as $code) {
            try {
                Hilos::$db->languages->actions->create($code, 'English', false);
                $this->fail("Expected malformed language code {$code} to be refused");
            } catch (ValidationException) {
                $this->assertArrayNotHasKey($code, Hilos::$db->languages);
            }
        }

        Hilos::$db->languages->actions->create('en', 'English', false);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Language 'en' already exists.");
        Hilos::$db->languages->actions->create('en', 'Duplicate', false);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testLanguageIsFrozenOnlyWhileSwitchedOn(): void
    {
        $language = Hilos::$db->languages->actions->create('ar', 'Arabic', true);
        $language->actions->switchOn();
        $this->assertTrue($language->enabled);

        try {
            $language->actions->update('Changed', false);
            $this->fail('Expected a switched-on language to refuse an edit');
        } catch (I18nRowFrozenException $error) {
            $this->assertStringContainsString("Language 'ar' is switched on", $error->getMessage());
        }
        $this->assertSame('Arabic', EntityLanguage::get([EntityLanguage::code => 'ar'])->first()?->native_name);

        $language->actions->switchOff();
        $language->actions->update('Modern Arabic', false);
        $language->actions->switchOn();
        $this->assertSame('Modern Arabic', $language->nativeName);
        $this->assertFalse($language->rtl);
        $this->assertTrue($language->enabled);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testLanguageSwitchesAreIdempotent(): void
    {
        $language = Hilos::$db->languages->actions->create('fr', 'Français', false);
        $before = $this->changes->count;
        $language->actions->switchOff();
        $this->assertSame($before, $this->changes->count);
        $language->actions->switchOn();
        $this->assertSame($before + 1, $this->changes->count);
        $language->actions->switchOn();
        $this->assertSame($before + 1, $this->changes->count);
        $language->actions->switchOff();
        $this->assertSame($before + 2, $this->changes->count);
        $language->actions->switchOff();
        $this->assertSame($before + 2, $this->changes->count);

        $this->assertFalse($language->enabled);
        $this->assertFalse(EntityLanguage::get([EntityLanguage::code => 'fr'])->first()?->enabled);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testLanguageCreationRequiresAnOwner(): void
    {
        ExecutionContext::setCurrentAgentId('test-agent:outsider');
        $this->expectException(CreateNotAllowedException::class);
        Hilos::$db->languages->actions->create('de', 'Deutsch', false);
    }

    /** Every helper entrance honors the production whole-table promise on its first read. */
    public function testColdReferenceHelpersLoadWholeTablesOnce(): void
    {
        Hilos::$db->settings->actions->addOrphan('first', SettingsCatalogConstants::TYPE_STRING, 'one', []);
        Hilos::$db->settings->actions->addOrphan('second', SettingsCatalogConstants::TYPE_STRING, 'two', []);
        $en = Hilos::$db->languages->actions->create('en', 'English', false);
        $fr = Hilos::$db->languages->actions->create('fr', 'French', false);
        $country = Hilos::$db->countries->actions->create('qx', '$', 'USD');
        Hilos::$db->countries->actions->create('qy', '$', 'USD');
        self::createLocale($en, null);
        $regional = self::createLocale($en, $country);
        Hilos::$db->countryNames->actions->createCatalogBase($country, $en, 'Country');
        Hilos::$db->countryNames->actions->createManual($country, $fr, null, 'Pays');
        Hilos::$db->languageNames->actions->createManual($fr, $en, null, 'French');
        Hilos::$db->languageNames->actions->createManual($en, $fr, null, 'Anglais');

        foreach ([
            [HilosDbContext::settings, static fn () => Hilos::$db->settings->getObjectCollection()->findByKey('first')],
            [HilosDbContext::languages, static fn () => Hilos::$db->languages->getObjectCollection()->findByCode('en')],
            [HilosDbContext::countries, static fn () => Hilos::$db->countries->getObjectCollection()->findByCode('qx')],
            [HilosDbContext::locales, static fn () => Hilos::$db->locales->getObjectCollection()->findByCode('en')],
            [HilosDbContext::locales, static fn () => Hilos::$db->locales->countForLanguage($en->id)],
            [HilosDbContext::locales, static fn () => Hilos::$db->locales->countEnabledForLanguage($en->id)],
            [HilosDbContext::locales, static fn () => Hilos::$db->locales->countrylessEnabled($en->id)],
            [HilosDbContext::countryNames, static fn () => Hilos::$db->countryNames->findBase($country->id, $en->id)],
            [HilosDbContext::countryNames, static fn () => Hilos::$db->countryNames->hasForCountry($country->id)],
            [HilosDbContext::countryNames, static fn () => Hilos::$db->countryNames->namesForLanguageVariant($en->id, $regional->id)],
            [
                HilosDbContext::countryNames,
                static fn () => Hilos::$db->countryNames->namesForLanguageVariant($en->id, $regional->id, $country->id),
            ],
            [HilosDbContext::languageNames, static fn () => Hilos::$db->languageNames->findBase($fr->id, $en->id)],
            [HilosDbContext::languageNames, static fn () => Hilos::$db->languageNames->countBaseNamesForLanguage($fr->id)],
        ] as [$key, $read]) {
            Hilos::$db = new I18nReferenceTestDbContext();
            Hilos::$db->configure();
            $objects = Hilos::$db->{$key}->getObjectCollection();
            self::assertFalse($objects->isAllLoaded());
            $before = self::selectCount();
            $found = $read();
            self::assertSame($before + 1, self::selectCount(), $key . ' loads once at the helper entrance');
            self::assertTrue($objects->isAllLoaded());
            $this->assertQuietReads(function () use ($read, $found, $objects): void {
                self::assertSame($found, $read());
                self::assertCount(2, $objects, 'The first lookup must hold unrelated rows too');
            });
        }
    }

    /** Key lookups reuse held instances and track local create, update and delete actions. */
    public function testWarmReferenceKeysTrackActionsWithoutSelects(): void
    {
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $setting = Hilos::$db->settings->actions->addOrphan('probe', SettingsCatalogConstants::TYPE_STRING, 'one', []);
        $language = Hilos::$db->languages->actions->create('qk', 'Own', false);
        $country = Hilos::$db->countries->actions->create('qx', '$', 'USD');
        $locale = self::createLocale($language, null);
        $regional = self::createLocale($language, $country);
        count(Hilos::$db->languageNames);
        count(Hilos::$db->countryNames);

        $this->assertQuietReads(function () use ($setting, $language, $country, $locale, $regional): void {
            self::assertSame($setting->getObject(), Hilos::$db->settings->getObjectCollection()->findByKey('probe'));
            self::assertSame($language->getObject(), Hilos::$db->languages->getObjectCollection()->findByCode('qk'));
            self::assertSame($country->getObject(), Hilos::$db->countries->getObjectCollection()->findByCode('qx'));
            self::assertSame($locale->getObject(), Hilos::$db->locales->getObjectCollection()->findByCode('qk'));
            self::assertSame(Hilos::$db->settings['probe'], Hilos::$db->settings[$setting->id]);
            self::assertSame(Hilos::$db->languages['qk'], Hilos::$db->languages[$language->id]);
            self::assertSame(Hilos::$db->countries['qx'], Hilos::$db->countries[$country->id]);
            self::assertSame(Hilos::$db->locales['qk-QX'], Hilos::$db->locales[$regional->id]);
            foreach ([HilosDbContext::settings, HilosDbContext::languages, HilosDbContext::countries, HilosDbContext::locales] as $key) {
                self::assertArrayNotHasKey('', Hilos::$db->{$key});
                self::assertArrayNotHasKey('missing', Hilos::$db->{$key});
            }
            self::assertSame(2, Hilos::$db->locales->countForLanguage($language->id));
            self::assertFalse(Hilos::$db->locales->countrylessEnabled($language->id));
            self::assertSame(0, Hilos::$db->locales->countForLanguage(-1));
            self::assertNull(Hilos::$db->locales->countrylessEnabled(-1));
            $card = Hilos::$db->languages->cardSummary($language->id);
            self::assertSame(2, $card->localeCount);
            self::assertSame(0, $card->enabledLocaleCount);
            self::assertSame(0, $card->nameCount);
            self::assertSame(LanguageCardSummary::COUNTRYLESS_OFF, $card->countrylessLocale);
            self::assertSame(LanguageCardSummary::DELETE_LOCALES, $card->deleteReason);
            self::assertSame(Country::DELETE_LOCALES, $country->deleteReason());
        }, 1);

        $setting->actions->updateValue('two');
        $language->actions->update('Renamed', false);
        $locale->actions->switchOn();
        $this->assertQuietReads(function () use ($setting, $language): void {
            self::assertSame($setting->getObject(), Hilos::$db->settings->getObjectCollection()->findByKey('probe'));
            self::assertSame('two', Hilos::$db->settings['probe']->value);
            self::assertSame('Renamed', Hilos::$db->languages['qk']->nativeName);
            self::assertTrue(Hilos::$db->locales->countrylessEnabled($language->id));
            self::assertSame(LanguageCardSummary::COUNTRYLESS_ON, Hilos::$db->languages->cardSummary($language->id)->countrylessLocale);
            self::assertSame(1, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        }, 2);
        $locale->actions->switchOff();
        $locale->actions->delete();
        $regional->actions->delete();
        $this->assertQuietReads(function () use ($language, $country): void {
            self::assertSame(0, Hilos::$db->locales->countForLanguage($language->id));
            self::assertNull(Hilos::$db->locales->countrylessEnabled($language->id));
            self::assertSame(0, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
            self::assertTrue(Hilos::$db->languages->cardSummary($language->id)->canDelete);
            self::assertNull($country->deleteReason());
        }, 2);
        $setting->actions->delete();
        $language->actions->delete();
        $country->actions->delete();
        $this->assertQuietReads(function (): void {
            self::assertArrayNotHasKey('probe', Hilos::$db->settings);
            self::assertArrayNotHasKey('qk', Hilos::$db->languages);
            self::assertArrayNotHasKey('qx', Hilos::$db->countries);
            self::assertArrayNotHasKey('qk', Hilos::$db->locales);
            self::assertArrayNotHasKey('qk-QX', Hilos::$db->locales);
        });
    }

    /** The scoped count includes countryless and regional rows, even from a partial store. */
    public function testEnabledLocaleCountTracksOnlyItsLanguagesCompleteSet(): void
    {
        $language = Hilos::$db->languages->actions->create('qk', 'Own', false);
        $other = Hilos::$db->languages->actions->create('ql', 'Other', false);
        $country = Hilos::$db->countries->actions->create('qx', '$', 'USD');
        $secondCountry = Hilos::$db->countries->actions->create('qy', '$', 'USD');
        self::assertSame(0, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        self::assertSame(0, Hilos::$db->locales->countEnabledForLanguage(-1));

        $countryless = self::createLocale($language, null);
        self::assertSame(0, Hilos::$db->locales->countEnabledForLanguage($language->id));
        $countryless->actions->switchOn();
        self::assertSame(1, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        $regional = self::createLocale($language, $country);
        $secondRegional = self::createLocale($language, $secondCountry);
        $otherLocale = self::createLocale($other, $country);
        $regional->actions->switchOn();
        $otherLocale->actions->switchOn();
        self::assertSame(2, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        self::assertSame(1, Hilos::$db->languages->cardSummary($other->id)->enabledLocaleCount);

        $partial = ObjectLocales::initDB(Objects::LAZY_STRATEGY_KEY);
        self::assertNotNull($partial[$otherLocale->id]);
        self::assertFalse($partial->isAllLoaded());
        self::assertSame(2, $partial->countEnabledForLanguage($language->id));
        self::assertFalse($partial->isAllLoaded(), 'A scoped count must not load the whole table');

        $secondRegional->actions->switchOn();
        self::assertSame(3, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        $countryless->actions->switchOff();
        self::assertSame(2, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        $countryless->actions->delete();
        self::assertSame(2, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        $regional->actions->switchOff();
        self::assertSame(1, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        $regional->actions->delete();
        self::assertSame(1, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        $secondRegional->actions->switchOff();
        $secondRegional->actions->delete();
        self::assertSame(0, Hilos::$db->languages->cardSummary($language->id)->enabledLocaleCount);
        self::assertSame(1, Hilos::$db->languages->cardSummary($other->id)->enabledLocaleCount);
    }

    /** Base and override predicates retain their independent empty, locked and language conditions. */
    public function testWarmNameHelpersTrackActionsWithoutSelects(): void
    {
        $named = Hilos::$db->languages->actions->create('qf', 'Named', false);
        $writing = Hilos::$db->languages->actions->create('qe', 'Writing', false);
        $other = Hilos::$db->languages->actions->create('qg', 'Other', false);
        $country = Hilos::$db->countries->actions->create('qx', '$', 'USD');
        $emptyCountry = Hilos::$db->countries->actions->create('qy', '$', 'USD');
        $locale = self::createLocale($writing, null);
        $base = Hilos::$db->countryNames->actions->createCatalogBase($country, $writing, 'Country');
        $empty = Hilos::$db->countryNames->actions->createManual($emptyCountry, $writing, null, '');
        $override = Hilos::$db->countryNames->actions->createManual($country, $writing, $locale, '');
        $selfName = Hilos::$db->languageNames->actions->createManual($named, $named, null, 'Self');
        $name = Hilos::$db->languageNames->actions->createManual($named, $writing, null, '');
        $translation = Hilos::$db->languageNames->actions->createManual($named, $other, null, 'Translation');
        $nameOverride = Hilos::$db->languageNames->actions->createManual($named, $writing, $locale, 'Override');
        Database::sqlRun('UPDATE `hilos_language_name` SET `locked` = 0 WHERE `id` = ?', [$translation->id]);
        $translation->getObject()->locked = false;

        $this->assertQuietReads(function () use (
            $named, $writing, $other, $country, $emptyCountry, $locale, $base, $name, $override, $translation,
        ): void {
            self::assertSame($base->getObject(), Hilos::$db->countryNames->findBase($country->id, $writing->id)->getObject());
            self::assertSame($override->getObject(), Hilos::$db->countryNames->findOverride($country->id, $writing->id, $locale->id)->getObject());
            self::assertSame($name->getObject(), Hilos::$db->languageNames->findBase($named->id, $writing->id)->getObject());
            self::assertSame(Hilos::$db->countryNames[$base->id], Hilos::$db->countryNames->findBase($country->id, $writing->id));
            self::assertSame(Hilos::$db->languageNames[$name->id], Hilos::$db->languageNames->findBase($named->id, $writing->id));
            self::assertSame(1, Hilos::$db->countryNames->countBaseNamesForCountry($country->id));
            self::assertSame(0, Hilos::$db->countryNames->countBaseNamesForCountry($emptyCountry->id));
            self::assertTrue(Hilos::$db->countryNames->hasForCountry($emptyCountry->id));
            self::assertTrue(Hilos::$db->countryNames->hasLockedNameInLanguage($writing->id));
            self::assertFalse(Hilos::$db->countryNames->hasLockedNameInLanguage($other->id));
            self::assertSame(Country::DELETE_NAMES, $emptyCountry->deleteReason());
            self::assertSame([$base->id], Hilos::$db->countryNames->getObjectCollection()->unlockedBaseNamesInLanguage($writing->id)->keys());
            self::assertSame(1, Hilos::$db->languageNames->countBaseNamesForLanguage($named->id));
            self::assertTrue(Hilos::$db->languageNames->hasManualNameForLanguage($named->id));
            self::assertTrue(Hilos::$db->languageNames->hasManualNameForLanguage($writing->id), 'The writing side of OR also counts');
            $languageNames = Hilos::$db->languageNames;
            foreach ([$named->id, $other->id] as $languageId) {
                self::assertSame([$translation->id], $languageNames->getObjectCollection()->unlockedBaseNamesForLanguage($languageId)->keys());
                $unlocked = $languageNames->unlockedBaseNamesForLanguage($languageId);
                self::assertCount(1, $unlocked);
                self::assertSame($languageNames[$translation->id], $unlocked->first());
            }
            self::assertCount(0, $languageNames->unlockedBaseNamesForLanguage($writing->id));
            self::assertSame(LanguageCardSummary::DELETE_NAMES, Hilos::$db->languages->cardSummary($named->id)->deleteReason);
            self::assertSame(1, Hilos::$db->languages->cardSummary($named->id)->nameCount);
            self::assertFalse(Hilos::$db->countryNames->hasForCountry(-1));
            self::assertFalse(Hilos::$db->countryNames->hasLockedNameInLanguage(-1));
            self::assertFalse(Hilos::$db->languageNames->hasManualNameForLanguage(-1));
            self::assertSame(0, Hilos::$db->countryNames->countBaseNamesForCountry(-1));
            self::assertSame(0, Hilos::$db->languageNames->countBaseNamesForLanguage(-1));
            self::assertNull(Hilos::$db->countryNames->findBase($country->id, $other->id));
            self::assertNull(Hilos::$db->countryNames->findOverride($country->id, $writing->id, -1));
            self::assertNull(Hilos::$db->languageNames->findBase($writing->id, $named->id));
            self::assertNull(Hilos::$db->languageNames->findOverride($named->id, $writing->id, -1));
        }, 2);

        $countrySubset = Hilos::$db->countryNames->overridesFor($country->id, $writing->id);
        $languageSubset = Hilos::$db->languageNames->overridesFor($named->id, $writing->id);
        $base->actions->edit('');
        $translation->actions->edit('');
        $name->actions->edit('Name');
        $this->assertQuietReads(function () use ($named, $writing, $other, $country, $name, $nameOverride, $override): void {
            self::assertCount(0, Hilos::$db->countryNames->unlockedBaseNamesInLanguage($writing->id));
            foreach ([$named->id, $writing->id, $other->id] as $languageId) {
                self::assertCount(0, Hilos::$db->languageNames->unlockedBaseNamesForLanguage($languageId));
            }
            self::assertSame(0, Hilos::$db->countryNames->countBaseNamesForCountry($country->id));
            self::assertSame(1, Hilos::$db->languageNames->countBaseNamesForLanguage($named->id));
            self::assertSame($name->getObject(), Hilos::$db->languageNames->findBase($named->id, $writing->id)->getObject());
            self::assertSame([$override->id], Hilos::$db->countryNames->getObjectCollection()->overridesFor($country->id, $writing->id)->keys());
            self::assertSame([$nameOverride->id], Hilos::$db->languageNames->getObjectCollection()->overridesFor($named->id, $writing->id)->keys());
        });
        $base->actions->delete();
        $name->actions->delete();
        $selfName->actions->delete();
        $translation->actions->delete();
        $empty->actions->delete();
        $this->assertQuietReads(function () use ($named, $writing, $country, $emptyCountry, $countrySubset, $languageSubset): void {
            self::assertCount(0, Hilos::$db->countryNames->overridesFor($country->id, $writing->id));
            self::assertCount(0, Hilos::$db->languageNames->overridesFor($named->id, $writing->id));
            self::assertCount(1, $countrySubset, 'A detached selection retains its original membership');
            self::assertCount(1, $languageSubset);
            self::assertFalse(Hilos::$db->countryNames->hasForCountry($country->id));
            self::assertFalse(Hilos::$db->countryNames->hasLockedNameInLanguage($writing->id));
            self::assertFalse(Hilos::$db->languageNames->hasManualNameForLanguage($named->id));
            self::assertFalse(Hilos::$db->languageNames->hasManualNameForLanguage($writing->id));
            self::assertSame(0, Hilos::$db->languageNames->countBaseNamesForLanguage($named->id));
            self::assertNull($emptyCountry->deleteReason());
            self::assertTrue(Hilos::$db->languages->cardSummary($named->id)->canDelete);
        }, 1);
    }

    /** Persisted foreign writes reach all six warm helper paths through the real sync applicator. */
    public function testWarmReferenceHelpersFollowDeliveredDbSync(): void
    {
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        $writer = Hilos::$db;
        $reader = new I18nReferenceTestDbContext();
        $reader->configure();
        foreach ([
            HilosDbContext::settings, HilosDbContext::languages, HilosDbContext::countries,
            HilosDbContext::locales, HilosDbContext::countryNames, HilosDbContext::languageNames,
        ] as $key) {
            self::assertCount(0, $reader->{$key});
        }

        $setting = $writer->settings->actions->addOrphan('synced', SettingsCatalogConstants::TYPE_STRING, 'old', []);
        $language = $writer->languages->actions->create('qk', 'Old', false);
        $country = $writer->countries->actions->create('qx', '$', 'USD');
        $locale = self::createLocale($language, null);
        $countryName = $writer->countryNames->actions->createManual($country, $language, null, 'Old country');
        $languageName = $writer->languageNames->actions->createManual($language, $language, null, 'Old language');
        $rows = [
            [HilosDbContext::settings, 'hilos_setting', $setting->id, [EntitySetting::value => 'new'],
                static fn () => Hilos::$db->settings['synced']],
            [HilosDbContext::languages, 'hilos_language', $language->id, [EntityLanguage::native_name => 'New'],
                static fn () => Hilos::$db->languages['qk']],
            [HilosDbContext::countries, 'hilos_country', $country->id, [EntityCountry::currency_symbol => '¤'],
                static fn () => Hilos::$db->countries['qx']],
            [HilosDbContext::locales, 'hilos_locale', $locale->id, [EntityLocale::enabled => true],
                static fn () => Hilos::$db->locales['qk']],
            [HilosDbContext::countryNames, 'hilos_country_name', $countryName->id,
                [EntityCountryName::name => '', EntityCountryName::locked => false],
                static fn () => Hilos::$db->countryNames->findBase($country->id, $language->id)],
            [HilosDbContext::languageNames, 'hilos_language_name', $languageName->id,
                [EntityLanguageName::name => '', EntityLanguageName::locked => false],
                static fn () => Hilos::$db->languageNames->findBase($language->id, $language->id)],
        ];
        Hilos::$db = $reader;
        foreach ($rows as [$key, $table, $id, $diff, $read]) {
            $row = Database::sql("SELECT * FROM `{$table}` WHERE `id` = ?", [$id])->firstRow();
            DbSyncApplicator::applyCreated(new DbSyncCreatedSignalData($key, (string)$id, $row), originNodeId: 'other-node');
            $this->assertQuietReads(function () use ($id, $read): void {
                self::assertSame($id, $read()->id);
            });
            $held = $read();
            foreach ($diff as $column => $value) {
                Database::sqlRun("UPDATE `{$table}` SET `{$column}` = ? WHERE `id` = ?", [is_bool($value) ? (int)$value : $value, $id]);
            }
            DbSyncApplicator::applyUpdated(new DbSyncUpdatedSignalData($key, (string)$id, $diff));
            $this->assertQuietReads(function () use ($read, $held, $diff): void {
                self::assertSame($held, $read());
                foreach ($diff as $column => $value) {
                    self::assertSame($value, $read()->getObject()->valueForColumn($column));
                }
            });
        }
        $this->assertQuietReads(function () use ($country, $language): void {
            self::assertTrue(Hilos::$db->locales->countrylessEnabled($language->id));
            self::assertSame(0, Hilos::$db->countryNames->countBaseNamesForCountry($country->id));
            self::assertTrue(Hilos::$db->countryNames->hasForCountry($country->id));
            self::assertFalse(Hilos::$db->countryNames->hasLockedNameInLanguage($language->id));
            self::assertCount(1, Hilos::$db->countryNames->unlockedBaseNamesInLanguage($language->id));
            self::assertFalse(Hilos::$db->languageNames->hasManualNameForLanguage($language->id));
        });
        foreach (array_reverse($rows) as [$key, $table, $id]) {
            Database::sqlRun("DELETE FROM `{$table}` WHERE `id` = ?", [$id]);
            DbSyncApplicator::applyDeleted(new DbSyncDeletedSignalData($key, (string)$id));
            $this->assertQuietReads(function () use ($key, $id): void {
                self::assertArrayNotHasKey($id, Hilos::$db->{$key});
                self::assertCount(0, Hilos::$db->{$key});
            });
        }
        $this->assertQuietReads(function () use ($country, $language): void {
            self::assertArrayNotHasKey('synced', Hilos::$db->settings);
            self::assertArrayNotHasKey('qk', Hilos::$db->languages);
            self::assertArrayNotHasKey('qx', Hilos::$db->countries);
            self::assertArrayNotHasKey('qk', Hilos::$db->locales);
            self::assertSame(0, Hilos::$db->locales->countForLanguage($language->id));
            self::assertFalse(Hilos::$db->countryNames->hasForCountry($country->id));
            self::assertNull(Hilos::$db->countryNames->findBase($country->id, $language->id));
            self::assertNull(Hilos::$db->languageNames->findBase($language->id, $language->id));
        });
    }

    /** A name override alone still protects a country, even with no base or nonempty text. */
    public function testWarmCountryNameExistenceIncludesAnEmptyOverrideWithoutBase(): void
    {
        $language = Hilos::$db->languages->actions->create('qk', 'Own', false);
        $country = Hilos::$db->countries->actions->create('qx', '$', 'USD');
        $locale = self::createLocale($language, null);
        $base = Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Base');
        Hilos::$db->countryNames->actions->createManual($country, $language, $locale, '');
        Database::sqlRun('DELETE FROM `hilos_country_name` WHERE `id` = ?', [$base->id]);
        DbSyncApplicator::applyDeleted(new DbSyncDeletedSignalData(HilosDbContext::countryNames, (string)$base->id));
        $this->assertQuietReads(function () use ($country, $language): void {
            self::assertTrue(Hilos::$db->countryNames->hasForCountry($country->id));
            self::assertSame(0, Hilos::$db->countryNames->countBaseNamesForCountry($country->id));
            self::assertNull(Hilos::$db->countryNames->findBase($country->id, $language->id));
            self::assertSame(Country::DELETE_NAMES, $country->deleteReason());
        });
    }

    /** Late-static name selections keep the configured item subtype and never widen on a helper read. */
    public function testNameSubsetsKeepSubtypesKeysAndHeldObjects(): void
    {
        $language = Hilos::$db->languages->actions->create('qk', 'Own', false);
        $country = Hilos::$db->countries->actions->create('qx', '$', 'USD');
        $locale = self::createLocale($language, null);
        $countryBase = Hilos::$db->countryNames->actions->createCatalogBase($country, $language, 'Country');
        $countryOverride = Hilos::$db->countryNames->actions->createManual($country, $language, $locale, 'Override');
        $languageBase = Hilos::$db->languageNames->actions->createManual($language, $language, null, 'Language');
        $languageOverride = Hilos::$db->languageNames->actions->createManual($language, $language, $locale, 'Override');
        $countries = I18nCountryNamesSubtype::initDB(Objects::LAZY_STRATEGY_NONE);
        $languages = I18nLanguageNamesSubtype::initDB(Objects::LAZY_STRATEGY_NONE);
        $heldCountry = $countries->findBase($country->id, $language->id);
        $heldLanguage = $languages->findBase($language->id, $language->id);
        self::assertInstanceOf(I18nCountryNameSubtype::class, $heldCountry);
        self::assertInstanceOf(I18nLanguageNameSubtype::class, $heldLanguage);

        $this->assertQuietReads(function () use (
            $country, $language, $locale, $countryBase, $countryOverride, $languageBase, $languageOverride,
            $countries, $languages, $heldCountry, $heldLanguage,
        ): void {
            $unlocked = $countries->unlockedBaseNamesInLanguage($language->id);
            self::assertInstanceOf(I18nCountryNamesSubtype::class, $unlocked);
            self::assertSame([$countryBase->id], $unlocked->keys());
            self::assertSame($heldCountry, $unlocked->findBase($country->id, $language->id));
            self::assertCount(0, $unlocked->overridesFor($country->id, $language->id));
            $countryOverrides = $countries->overridesFor($country->id, $language->id);
            self::assertInstanceOf(I18nCountryNamesSubtype::class, $countryOverrides);
            self::assertSame([$countryOverride->id], $countryOverrides->keys());
            self::assertInstanceOf(I18nCountryNameSubtype::class, $countryOverrides[$countryOverride->id]);
            self::assertSame($countries[$countryOverride->id], $countryOverrides->findOverride($country->id, $language->id, $locale->id));
            self::assertNull($countryOverrides->findBase($country->id, $language->id));
            self::assertSame(0, $countryOverrides->countBaseNamesForCountry($country->id));
            self::assertTrue($countryOverrides->hasForCountry($country->id));
            $languageOverrides = $languages->overridesFor($language->id, $language->id);
            self::assertInstanceOf(I18nLanguageNamesSubtype::class, $languageOverrides);
            self::assertSame([$languageOverride->id], $languageOverrides->keys());
            self::assertInstanceOf(I18nLanguageNameSubtype::class, $languageOverrides[$languageOverride->id]);
            self::assertSame($languages[$languageOverride->id], $languageOverrides->findOverride($language->id, $language->id, $locale->id));
            self::assertNull($languageOverrides->findBase($language->id, $language->id));
            self::assertSame($heldCountry, $countries[$countryBase->id]);
            self::assertSame($heldLanguage, $languages[$languageBase->id]);
        });
    }

    /** @throws HilosException When actions, bridges or the SQL counter fail */
    public function testCountryLocaleBridgeLoadsOnceAndTracksWritesWithoutWarmSelects(): void
    {
        $english = Hilos::$db->languages->actions->create('en', 'English', false);
        $german = Hilos::$db->languages->actions->create('de', 'Deutsch', false);
        $country = Hilos::$db->countries->actions->create('qx', '¤', 'XXX');
        $foreign = Hilos::$db->countries->actions->create('qy', '¤', 'XXX');
        $empty = Hilos::$db->countries->actions->create('qz', '¤', 'XXX');
        $bare = self::createLocale($english, null);
        $regional = self::createLocale($english, $country);
        $foreignLocale = self::createLocale($english, $foreign);
        $countryId = $country->id;
        $regionalId = $regional->id;

        // A new context mounts the production eager collections, without preloading locales.
        Hilos::$db = new I18nReferenceTestDbContext();
        Hilos::$db->configure();
        $country = Hilos::$db->countries[$countryId];
        $before = (int) Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
        $locales = $country->locales;
        $after = (int) Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
        self::assertSame(1, $after - $before, 'The cold bridge loads the complete locale table once.');
        self::assertInstanceOf(Locales::class, $locales);
        self::assertCount(1, $locales);
        self::assertSame(Hilos::$db->locales[$regionalId], $locales[$regionalId]);
        self::assertArrayNotHasKey($bare->id, $locales);
        self::assertArrayNotHasKey($foreignLocale->id, $locales);
        self::assertCount(0, Hilos::$db->countries[$empty->id]->locales);
        self::assertCount(0, Hilos::$db->locales->forCountryId(null));
        self::assertCount(0, new Country(ObjectCountry::fromEntity(new EntityCountry()))->locales);
        $this->assertWarmCountryLocales($country, ['en-QX' => false], null, null);

        $added = self::createLocale($german, $country);
        $this->assertWarmCountryLocales($country, ['de-QX' => false, 'en-QX' => false], null, null);
        Hilos::$db->locales[$regionalId]->actions->switchOn();
        $this->assertWarmCountryLocales($country, ['de-QX' => false, 'en-QX' => true], null, null);
        $country->actions->update('¤', 'XXX', $regionalId);
        $this->assertWarmCountryLocales($country, ['de-QX' => false, 'en-QX' => true], 'en-QX', true);
        Hilos::$db->locales[$regionalId]->actions->switchOff();
        $this->assertWarmCountryLocales($country, ['de-QX' => false, 'en-QX' => false], 'en-QX', false);
        $country->actions->update('¤', 'XXX', $added->id);
        $this->assertWarmCountryLocales($country, ['de-QX' => false, 'en-QX' => false], 'de-QX', false);
        $country->actions->update('¤', 'XXX', null);
        $this->assertWarmCountryLocales($country, ['de-QX' => false, 'en-QX' => false], null, null);
        $added->actions->delete();
        $this->assertWarmCountryLocales($country, ['en-QX' => false], null, null);
        Hilos::$db->locales[$regionalId]->actions->delete();
        $this->assertWarmCountryLocales($country, [], null, null);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testCountryAndLocaleCodesAndBridges(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $bare = self::createLocale($language, null);
        $regional = self::createLocale($language, $country);

        $this->assertSame('en', $bare->code);
        $this->assertNull($bare->country);
        $this->assertSame('en-GB', $regional->code);
        $this->assertSame($language->id, $regional->language?->id);
        $this->assertSame($country->id, $regional->country?->id);
        $this->assertSame(MeasurementSystem::METRIC, $regional->measurementSystem);
        $this->assertFalse($country->enabled);
        $this->assertFalse($regional->enabled);
        $this->assertSame($country->id, Hilos::$db->countries['gb']->id);
        $this->assertSame($country->id, Hilos::$db->countries[$country->id]->id);
        $this->assertSame($regional->id, Hilos::$db->locales['en-GB']->id);
        $this->assertSame($regional->id, Hilos::$db->locales[$regional->id]->id);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testCountryValidationAndFrozenEdits(): void
    {
        foreach (['GB', 'gbr', ''] as $code) {
            try {
                Hilos::$db->countries->actions->create($code, '£', 'GBP');
                $this->fail("Expected malformed country code {$code} to be refused");
            } catch (ValidationException) {
                $this->assertArrayNotHasKey($code, Hilos::$db->countries);
            }
        }
        foreach (['usd', 'USDD'] as $currencyCode) {
            try {
                Hilos::$db->countries->actions->create('us', '$', $currencyCode);
                $this->fail("Expected malformed currency code {$currencyCode} to be refused");
            } catch (ValidationException) {
                $this->assertArrayNotHasKey('us', Hilos::$db->countries);
            }
        }

        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        try {
            Hilos::$db->countries->actions->create('gb', 'Again', 'GBP');
            $this->fail('Expected a duplicate country code to be refused');
        } catch (ValidationException $error) {
            $this->assertSame("Country 'gb' already exists.", $error->getMessage());
            $this->assertSame($country->id, Hilos::$db->countries['gb']->id);
        }
        $country->actions->switchOn();
        try {
            $country->actions->update('€', 'EUR', null);
            $this->fail('Expected a switched-on country to refuse an edit');
        } catch (I18nRowFrozenException) {
            $this->assertSame('GBP', $country->currencyCode);
        }
        Database::sql('SELECT `currency_code` FROM `hilos_country` WHERE `id` = ?', [$country->id]);
        $this->assertSame('GBP', Database::row()['currency_code']);

        $country->actions->switchOff();
        $country->actions->update('€', 'EUR', null);
        $country->actions->switchOn();
        $this->assertSame('EUR', $country->currencyCode);
        $this->assertTrue($country->enabled);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testLocaleValidationDuplicateAndFrozenEdits(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $locale = self::createLocale($language, null);

        try {
            self::createLocale($language, null);
            $this->fail('Expected a second countryless locale to be refused');
        } catch (ValidationException $error) {
            $this->assertSame("Locale 'en' already exists.", $error->getMessage());
            $this->assertSame($locale->id, Hilos::$db->locales['en']->id);
        }

        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $regional = self::createLocale($language, $country);
        try {
            self::createLocale($language, $country);
            $this->fail('Expected a second locale of one language-country pair to be refused');
        } catch (ValidationException $error) {
            $this->assertSame("Locale 'en-GB' already exists.", $error->getMessage());
            $this->assertSame($regional->id, Hilos::$db->locales['en-GB']->id);
        }

        $otherCountry = Hilos::$db->countries->actions->create('us', '$', 'USD');
        try {
            Hilos::$db->locales->actions->create(
                $language,
                $otherCountry,
                new LocaleFormats(
                    '', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                    'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
                ),
            );
            $this->fail('Expected an empty format to be refused');
        } catch (ValidationException $error) {
            $this->assertSame("Date format '' is not recognized: expected one of the known templates.", $error->getMessage());
            $this->assertArrayNotHasKey('en-US', Hilos::$db->locales);
        }

        $locale->actions->switchOn();
        try {
            $locale->actions->update(new LocaleFormats(
                'unknown', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                'Street, House, City, Index', MeasurementSystem::IMPERIAL, 'und', Weekday::MONDAY,
            ));
            $this->fail('Expected a switched-on locale to refuse an edit');
        } catch (I18nRowFrozenException) {
            $this->assertSame('YYYY-MM-DD', $locale->dateFormat);
        }
        Database::sql('SELECT `date_format` FROM `hilos_locale` WHERE `id` = ?', [$locale->id]);
        $this->assertSame('YYYY-MM-DD', Database::row()['date_format']);

        $locale->actions->switchOff();
        try {
            $locale->actions->update(new LocaleFormats(
                '', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                'Street, House, City, Index', MeasurementSystem::IMPERIAL, 'und', Weekday::MONDAY,
            ));
            $this->fail('Expected an empty updated format to be refused');
        } catch (ValidationException $error) {
            $this->assertSame("Date format '' is not recognized: expected one of the known templates.", $error->getMessage());
            $this->assertSame('YYYY-MM-DD', $locale->dateFormat);
        }
        $locale->actions->update(new LocaleFormats(
            'DD/MM/YYYY', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
            'Street, House, City, Index', MeasurementSystem::IMPERIAL, 'und', Weekday::MONDAY,
        ));
        $locale->actions->switchOn();
        $this->assertSame('DD/MM/YYYY', $locale->dateFormat);
        $this->assertSame(MeasurementSystem::IMPERIAL, $locale->measurementSystem);
        $this->assertTrue($locale->enabled);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testCountryDefaultLocaleIsRestrictedToItsOwnLocales(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $gb = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $us = Hilos::$db->countries->actions->create('us', '$', 'USD');
        $gbLocale = self::createLocale($language, $gb);
        $usLocale = self::createLocale($language, $us);

        $gb->actions->update('£', 'GBP', $gbLocale->id);
        $this->assertSame($gbLocale->id, $gb->defaultLocale?->id);

        try {
            $gb->actions->update('£', 'GBP', $usLocale->id);
            $this->fail('Expected another country\'s locale to be refused before a write');
        } catch (ValidationException) {
            $this->assertSame($gbLocale->id, $gb->defaultLocaleId);
        }

        $this->expectException(ForeignKeyConstraintException::class);
        Database::sqlRun('UPDATE `hilos_country` SET `default_locale_id` = ? WHERE `id` = ?', [$usLocale->id, $gb->id]);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testReferencesPreventDeletionUntilTheDefaultIsCleared(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('qx', '£', 'GBP');
        $locale = self::createLocale($language, $country);
        $country->actions->update('£', 'GBP', $locale->id);

        try {
            $locale->actions->delete();
            $this->fail('Expected a default locale to be protected before the country key');
        } catch (ValidationException $failure) {
            $this->assertSame(
                "Locale 'en-QX' is the country's default: choose another locale for the country first.",
                $failure->getMessage(),
            );
            $this->assertArrayHasKey($locale->id, Hilos::$db->locales);
        }
        try {
            $language->actions->delete();
            $this->fail('Expected a language with a locale to be protected');
        } catch (ValidationException $failure) {
            $this->assertSame("Language 'en' cannot be deleted: it has locales.", $failure->getMessage());
            $this->assertArrayHasKey($language->id, Hilos::$db->languages);
        }

        $country->actions->update('£', 'GBP', null);
        $locale->actions->delete();
        $this->assertArrayNotHasKey($locale->id, Hilos::$db->locales);
        $language->actions->delete();
        $this->assertArrayNotHasKey($language->id, Hilos::$db->languages);
        $country->actions->delete();
        $this->assertArrayNotHasKey($country->id, Hilos::$db->countries);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testCountryAndLocaleSwitchesAreIdempotent(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = self::createLocale($language, $country);

        foreach ([$country, $locale] as $row) {
            $before = $this->changes->count;
            $row->actions->switchOff();
            $this->assertSame($before, $this->changes->count);
            $row->actions->switchOn();
            $this->assertSame($before + 1, $this->changes->count);
            $row->actions->switchOn();
            $this->assertSame($before + 1, $this->changes->count);
            $row->actions->switchOff();
            $this->assertSame($before + 2, $this->changes->count);
            $row->actions->switchOff();
            $this->assertSame($before + 2, $this->changes->count);
            $this->assertFalse($row->enabled);
        }
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testLanguageNamesKeepLiteralValuesAndDeleteTheirOverrides(): void
    {
        $named = Hilos::$db->languages->actions->create('fr', 'Français', false);
        $writing = Hilos::$db->languages->actions->create('en', 'English', false);
        $locale = self::createLocale($writing, null);

        $base = Hilos::$db->languageNames->actions->createManual($named, $writing, null, '');
        $this->assertSame('', $base->name);
        $this->assertTrue($base->locked);
        $this->assertNull($base->locale);
        $this->assertSame($named->id, $base->language->id);
        $this->assertSame($writing->id, $base->inLanguage->id);
        $this->assertSame($base->id, Hilos::$db->languageNames->findBase($named->id, $writing->id)?->id);
        $this->assertSame($base->id, Hilos::$db->languageNames[$base->id]->id);

        $override = Hilos::$db->languageNames->actions->createManual($named, $writing, $locale, 'French');
        $this->assertSame($locale->id, $override->locale?->id);
        $this->assertSame(
            $override->id,
            Hilos::$db->languageNames->findOverride($named->id, $writing->id, $locale->id)?->id,
        );
        $override->actions->edit('');
        $this->assertSame('', $override->name);
        $override->actions->delete();
        $this->assertArrayNotHasKey($override->id, Hilos::$db->languageNames);
        $this->assertArrayHasKey($base->id, Hilos::$db->languageNames);

        $another = Hilos::$db->languageNames->actions->createManual($named, $writing, $locale, 'Français');
        $base->actions->delete();
        $this->assertArrayNotHasKey($base->id, Hilos::$db->languageNames);
        $this->assertArrayNotHasKey($another->id, Hilos::$db->languageNames);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testCountryNamesHaveCatalogAndManualWriteDoors(): void
    {
        $writing = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = self::createLocale($writing, $country);

        $base = Hilos::$db->countryNames->actions->createCatalogBase($country, $writing, 'United Kingdom');
        $this->assertFalse($base->locked);
        $this->assertSame($country->id, $base->country->id);
        $this->assertSame($writing->id, $base->language->id);
        $this->assertSame($base->id, Hilos::$db->countryNames->findBase($country->id, $writing->id)?->id);
        $this->assertTrue($base->actions->refreshFromCatalog('Britain'));
        $this->assertSame('Britain', $base->name);
        $base->actions->edit('');
        $this->assertTrue($base->locked);
        $this->assertSame('', $base->name);
        $this->assertFalse($base->actions->refreshFromCatalog('Ignored'));
        $this->assertSame('', $base->name);

        $override = Hilos::$db->countryNames->actions->createManual($country, $writing, $locale, 'UK');
        $this->assertTrue($override->locked);
        $this->assertSame($locale->id, $override->locale?->id);
        $this->assertSame(
            $override->id,
            Hilos::$db->countryNames->findOverride($country->id, $writing->id, $locale->id)?->id,
        );
        try {
            $override->actions->refreshFromCatalog('No');
            $this->fail('Catalog refresh of an override must be refused');
        } catch (ValidationException) {
            $this->assertSame('UK', $override->name);
        }
        $base->actions->delete();
        $this->assertArrayNotHasKey($override->id, Hilos::$db->countryNames);
    }

    /** A reader's locale chooses literal names within the requested language. */
    public function testCountryNamesForLanguageVariantProjectBatchAndSingleCountry(): void
    {
        $en = Hilos::$db->languages->actions->create('en', 'English', false);
        $es = Hilos::$db->languages->actions->create('es', 'Español', false);
        $fr = Hilos::$db->languages->actions->create('fr', 'Français', false);
        $us = Hilos::$db->countries->actions->create('us', '$', 'USD');
        $gb = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $ca = Hilos::$db->countries->actions->create('ca', '$', 'CAD');
        $de = Hilos::$db->countries->actions->create('de', '€', 'EUR');
        $foreignOnly = Hilos::$db->countries->actions->create('es', '€', 'EUR');
        $missing = Hilos::$db->countries->actions->create('jp', '¥', 'JPY');
        $zero = Hilos::$db->countries->actions->create('nz', '$', 'NZD');
        $spaces = Hilos::$db->countries->actions->create('au', '$', 'AUD');
        $gbLocale = self::createLocale($en, $gb);
        $usLocale = self::createLocale($en, $us);

        Hilos::$db->countryNames->actions->createCatalogBase($us, $en, 'United States');
        Hilos::$db->countryNames->actions->createManual($us, $en, $gbLocale, 'the United States');
        Hilos::$db->countryNames->actions->createManual($us, $en, $usLocale, 'USA');
        Hilos::$db->countryNames->actions->createCatalogBase($gb, $en, 'United Kingdom');
        Hilos::$db->countryNames->actions->createManual($ca, $en, null, '');
        Hilos::$db->countryNames->actions->createManual($ca, $en, $gbLocale, 'Canada');
        Hilos::$db->countryNames->actions->createManual($de, $en, null, '');
        Hilos::$db->countryNames->actions->createCatalogBase($foreignOnly, $es, 'España');
        Hilos::$db->countryNames->actions->createManual($foreignOnly, $fr, null, 'Espagne');
        Hilos::$db->countryNames->actions->createManual($zero, $en, null, '0');
        Hilos::$db->countryNames->actions->createManual($spaces, $en, null, '   ');

        $before = $this->countryNameRows();
        $countryIds = [$us->id, $gb->id, $ca->id, $de->id, $foreignOnly->id, $missing->id, $zero->id, $spaces->id];
        $this->assertQuietReads(function () use ($en, $us, $gb, $ca, $zero, $spaces, $gbLocale, $usLocale, $countryIds): void {
            $commonNames = [$gb->id => 'United Kingdom', $zero->id => '0', $spaces->id => '   '];
            foreach ([
                [null, [$us->id => 'United States'] + $commonNames],
                [$gbLocale->id, [$us->id => 'the United States', $ca->id => 'Canada'] + $commonNames],
                [$usLocale->id, [$us->id => 'USA'] + $commonNames],
            ] as [$localeId, $expected]) {
                ksort($expected);
                foreach ([Hilos::$db->countryNames, Hilos::$db->countryNames->getObjectCollection()] as $names) {
                    $batch = $names->namesForLanguageVariant($en->id, $localeId);
                    ksort($batch);
                    self::assertSame($expected, $batch);
                    foreach ($countryIds as $countryId) {
                        self::assertSame(
                            isset($expected[$countryId]) ? [$countryId => $expected[$countryId]] : [],
                            $names->namesForLanguageVariant($en->id, $localeId, $countryId),
                        );
                    }
                }
            }
        });
        self::assertSame($before, $this->countryNameRows());
    }

    /** A saved empty override hides the base until the override is deleted. */
    public function testCountryNamesForLanguageVariantTrackClearedAndDeletedOverride(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('us', '$', 'USD');
        $gb = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $gbLocale = self::createLocale($language, $gb);
        $usLocale = self::createLocale($language, $country);
        $base = Hilos::$db->countryNames->actions->createCatalogBase($country, $language, 'United States');
        $gbOverride = Hilos::$db->countryNames->actions->createManual($country, $language, $gbLocale, 'the United States');
        $usOverride = Hilos::$db->countryNames->actions->createManual($country, $language, $usLocale, 'USA');

        $rows = array_column($this->countryNameRows(), null, EntityCountryName::id);
        self::assertSame([$base->id, $gbOverride->id, $usOverride->id], array_keys($rows));
        self::assertSame([0, 1, 1], array_map('intval', array_column($rows, EntityCountryName::locked)));
        $assertStage = function (array $expected, array $expectedRows) use ($language, $country, $gbLocale, $usLocale): void {
            $before = array_column($this->countryNameRows(), null, EntityCountryName::id);
            self::assertSame($expectedRows, $before);
            $this->assertQuietReads(function () use ($expected, $language, $country, $gbLocale, $usLocale): void {
                $otherLocale = [$country->id => 'USA'];
                foreach ([Hilos::$db->countryNames, Hilos::$db->countryNames->getObjectCollection()] as $names) {
                    self::assertSame($expected, $names->namesForLanguageVariant($language->id, $gbLocale->id));
                    self::assertSame($expected, $names->namesForLanguageVariant($language->id, $gbLocale->id, $country->id));
                    self::assertSame($otherLocale, $names->namesForLanguageVariant($language->id, $usLocale->id));
                    self::assertSame($otherLocale, $names->namesForLanguageVariant($language->id, $usLocale->id, $country->id));
                }
            });
            self::assertSame($before, array_column($this->countryNameRows(), null, EntityCountryName::id));
        };

        $assertStage([$country->id => 'the United States'], $rows);

        $gbOverride->actions->edit('');
        $rows[$gbOverride->id][EntityCountryName::name] = '';
        $assertStage([], $rows);

        $gbOverride->actions->delete();
        unset($rows[$gbOverride->id]);
        $assertStage([$country->id => 'United States'], $rows);
    }

    /** Every pair a tab can stand on finds the list its own join would answer with, switched off ones included. */
    public function testAvailableLanguagesAreWrittenOnceForEveryPairOfReaders(): void
    {
        $es = Hilos::$db->languages->actions->create('es', 'Español', false);
        $en = Hilos::$db->languages->actions->create('en', 'English', false);
        $fr = Hilos::$db->languages->actions->create('fr', 'Français', false);
        $es->actions->switchOn();
        $en->actions->switchOn();
        $us = Hilos::$db->countries->actions->create('us', '$', 'USD');
        $gb = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $ca = Hilos::$db->countries->actions->create('ca', '$', 'CAD');
        $us->actions->switchOn();
        $gb->actions->switchOn();
        $enBase = self::createLocale($en, null);
        $enUs = self::createLocale($en, $us);
        $enGb = self::createLocale($en, $gb);
        $enCa = self::createLocale($en, $ca);
        $frCa = self::createLocale($fr, $ca);
        $esUs = self::createLocale($es, $us);
        foreach ([$enBase, $enUs, $enGb, $enCa] as $locale) {
            $locale->actions->switchOn();
        }
        $names = Hilos::$db->countryNames->actions;
        $names->createCatalogBase($us, $es, 'Estados Unidos');
        $names->createCatalogBase($gb, $es, 'Reino Unido');
        $names->createCatalogBase($us, $en, 'United States');
        $names->createCatalogBase($gb, $en, 'United Kingdom');
        $names->createCatalogBase($ca, $en, 'Canada');
        $names->createManual($us, $en, $enGb, '');
        $names->createManual($ca, $en, $enUs, 'Not offered, so it splits no edition');

        $usRow = [$enUs->id, 'en-US', 'us'];
        $gbRow = [$enGb->id, 'en-GB', 'gb'];
        $list = static fn (array ...$regional): array => ['languages' => [
            ['id' => $en->id, 'code' => 'en', 'nativeName' => 'English', 'locales' => array_map(
                static fn (array $locale): array => array_combine(['id', 'code', 'countryCode', 'countryName'], $locale),
                [[$enBase->id, 'en', null, null], ...$regional],
            )],
            ['id' => $es->id, 'code' => 'es', 'nativeName' => 'Español', 'locales' => []],
        ]];
        $inCodes = $list([...$gbRow, 'GB'], [...$usRow, 'US']);

        Hilos::$db->languages->availableByReaders();
        $this->assertQuietReads(function () use ($es, $en, $fr, $enUs, $enGb, $enCa, $frCa, $esUs, $usRow, $gbRow, $list, $inCodes): void {
            $this->assertAvailableEditions([
                [[[null, null], [$es->id, null], [$es->id, $esUs->id]], $list([...$usRow, 'Estados Unidos'], [...$gbRow, 'Reino Unido'])],
                [
                    [[$en->id, null], [$en->id, $enUs->id], [$en->id, $enCa->id]],
                    $list([...$gbRow, 'United Kingdom'], [...$usRow, 'United States']),
                ],
                [[[$fr->id, null], [$fr->id, $frCa->id]], $inCodes],
                [[[$en->id, $enGb->id]], $list([...$gbRow, 'United Kingdom'], [...$usRow, 'US'])],
            ]);

            // The default language has no row yet: no tab has a translation context, so all of them read codes.
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=de');
            $this->assertAvailableEditions([[
                [
                    [null, null], [$es->id, null], [$en->id, null], [$fr->id, null], [$en->id, $enUs->id],
                    [$en->id, $enGb->id], [$en->id, $enCa->id], [$fr->id, $frCa->id], [$es->id, $esUs->id],
                ],
                $inCodes,
            ]]);
        });
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testNameActionsRejectMissingBaseForeignLocaleAndWideName(): void
    {
        $named = Hilos::$db->languages->actions->create('fr', 'Français', false);
        $writing = Hilos::$db->languages->actions->create('en', 'English', false);
        $foreign = Hilos::$db->languages->actions->create('de', 'Deutsch', false);
        $foreignLocale = self::createLocale($foreign, null);
        $ownLocale = self::createLocale($writing, null);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');

        foreach ([HilosDbContext::languageNames, HilosDbContext::countryNames] as $key) {
            $subject = $key === HilosDbContext::languageNames ? $named : $country;
            try {
                Hilos::$db->$key->actions->createManual($subject, $writing, $ownLocale, 'Orphan');
                $this->fail('An override without a base must be refused');
            } catch (ValidationException) {
                $this->assertNull(Hilos::$db->$key->findBase($subject->id, $writing->id));
            }
            $base = Hilos::$db->$key->actions->createManual($subject, $writing, null, 'Base');
            try {
                Hilos::$db->$key->actions->createManual($subject, $writing, $foreignLocale, 'Wrong language');
                $this->fail('A locale of another writing language must be refused');
            } catch (ValidationException) {
                $this->assertSame('Base', $base->name);
            }
            try {
                Hilos::$db->$key->actions->createManual($subject, $writing, null, str_repeat('x', 256));
                $this->fail('A name exceeding VARCHAR(255) must be refused');
            } catch (ValidationException) {
                $this->assertSame('Base', $base->name);
            }
        }
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testGeneratedSlotRefusesRawDuplicateBaseAndOverride(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = self::createLocale($language, $country);
        Hilos::$db->languageNames->actions->createManual($language, $language, null, 'English');
        Hilos::$db->languageNames->actions->createManual($language, $language, $locale, 'English GB');
        Hilos::$db->countryNames->actions->createManual($country, $language, null, 'United Kingdom');
        Hilos::$db->countryNames->actions->createManual($country, $language, $locale, 'Britain');

        foreach ([
            ['hilos_language_name', $language->id, $language->id, 'in_language_id'],
            ['hilos_country_name', $country->id, $language->id, 'language_id'],
        ] as [$table, $subjectId, $writingId, $writingColumn]) {
            $subjectColumn = $table === 'hilos_language_name' ? 'language_id' : 'country_id';
            foreach ([null, $locale->id] as $localeId) {
                try {
                    Database::sqlRun(
                        "INSERT INTO `{$table}` (`{$subjectColumn}`, `{$writingColumn}`, `locale_id`, `name`)"
                            . ' VALUES (?, ?, ?, ?)',
                        [$subjectId, $writingId, $localeId, 'Duplicate'],
                    );
                    $this->fail('The generated slot must reject a duplicate, including a null base slot');
                } catch (DuplicateEntryException) {
                    $this->assertNotNull($localeId === null
                        ? ($table === 'hilos_language_name'
                            ? Hilos::$db->languageNames->findBase($subjectId, $writingId)
                            : Hilos::$db->countryNames->findBase($subjectId, $writingId))
                        : ($table === 'hilos_language_name'
                            ? Hilos::$db->languageNames->findOverride($subjectId, $writingId, $localeId)
                            : Hilos::$db->countryNames->findOverride($subjectId, $writingId, $localeId)));
                }
            }
        }
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testNamesProtectParentsAndOtherAgentsCannotWrite(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = self::createLocale($language, $country);
        $languageName = Hilos::$db->languageNames->actions->createManual($language, $language, null, 'English');
        $countryName = Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Britain');
        Hilos::$db->countryNames->actions->createManual($country, $language, $locale, 'UK');

        foreach ([
            ['hilos_language', $language->id], ['hilos_country', $country->id], ['hilos_locale', $locale->id],
        ] as [$table, $id]) {
            try {
                Database::sqlRun("DELETE FROM `{$table}` WHERE `id` = ?", [$id]);
                $this->fail('A name must protect its referenced parent');
            } catch (ForeignKeyConstraintException) {
                $this->assertArrayHasKey($languageName->id, Hilos::$db->languageNames);
            }
        }

        ExecutionContext::setCurrentAgentId('test-agent:outsider');
        try {
            Hilos::$db->languageNames->actions->createManual($language, $language, null, 'No');
            $this->fail('A foreign agent must not create a name');
        } catch (CreateNotAllowedException) {
            $this->assertSame('English', $languageName->name);
        } finally {
            ExecutionContext::setCurrentAgentId(self::OWNER_AGENT_ID);
        }
        ExecutionContext::setCurrentAgentId('test-agent:outsider');
        try {
            $countryName->actions->edit('No');
            $this->fail('A foreign agent must not edit a name');
        } catch (WriteNotAllowedException) {
            $this->assertSame('Britain', $countryName->name);
        } finally {
            ExecutionContext::setCurrentAgentId(self::OWNER_AGENT_ID);
        }
        ExecutionContext::setCurrentAgentId('test-agent:outsider');
        try {
            $languageName->actions->delete();
            $this->fail('A foreign agent must not delete a name');
        } catch (WriteNotAllowedException) {
            $this->assertSame('English', $languageName->name);
        } finally {
            ExecutionContext::setCurrentAgentId(self::OWNER_AGENT_ID);
        }
        $this->assertSame('Britain', $countryName->name);
    }

    /** @throws HilosException When a database or action fails unexpectedly */
    public function testFailedBaseDeletionRestoresOverridesAndCachedRows(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = self::createLocale($language, $country);
        $base = Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Britain');
        $override = Hilos::$db->countryNames->actions->createManual($country, $language, $locale, 'UK');

        Database::sqlRun('DROP TABLE IF EXISTS `test_hil_1468_name_blocker`');
        Database::sqlRun('CREATE TABLE `test_hil_1468_name_blocker` ('
            . ' `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,'
            . ' `name_id` INT UNSIGNED NOT NULL,'
            . ' CONSTRAINT `fk_test_hil_1468_name_blocker` FOREIGN KEY (`name_id`) REFERENCES `hilos_country_name` (`id`)'
            . ') ENGINE=InnoDB');
        try {
            Database::sqlRun('INSERT INTO `test_hil_1468_name_blocker` (`name_id`) VALUES (?)', [$base->id]);
            try {
                $base->actions->delete();
                $this->fail('A restricted base deletion must roll back its override deletion');
            } catch (ForeignKeyConstraintException) {
                $this->assertSame($base->id, Hilos::$db->countryNames[$base->id]->id);
                $this->assertSame($override->id, Hilos::$db->countryNames[$override->id]->id);
                $this->assertSame($override->id, Hilos::$db->countryNames->findOverride(
                    $country->id, $language->id, $locale->id,
                )?->id);
            }
        } finally {
            Database::sqlRun('DROP TABLE IF EXISTS `test_hil_1468_name_blocker`');
        }
    }

    /** @throws HilosException When a PII verdict or live schema read fails */
    public function testEveryNameColumnHasANonpersonalVerdict(): void
    {
        $registry = PiiRegistry::collect();
        $index = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $schemas = LiveSchemaReader::read($index);
        AnonymizationCoverageValidator::validateLiveSchema($registry, [
            $index => [
                'hilos_language_name' => $schemas['hilos_language_name'],
                'hilos_country_name' => $schemas['hilos_country_name'],
            ],
        ]);
        foreach (['hilos_language_name', 'hilos_country_name'] as $table) {
            $this->assertSame([], $registry->strategiesFor($index, $table));
            $this->assertContains('locale_slot', $registry->notPersonalColumns($index, $table));
        }
    }

    /** @throws HilosException When the catalog restore or a fixture write fails */
    public function testCountryNameRestoresCatalogUnlockedAndRemovesAllOverrides(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('us', '$', 'USD');
        $gb = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $gbLocale = self::createLocale($language, $gb);
        $usLocale = self::createLocale($language, $country);
        $base = Hilos::$db->countryNames->actions->createCatalogBase($country, $language, 'Old catalog value');
        $base->actions->edit('');
        $gbName = Hilos::$db->countryNames->actions->createManual($country, $language, $gbLocale, 'British correction');
        $usName = Hilos::$db->countryNames->actions->createManual($country, $language, $usLocale, '');
        $oldIds = [$base->id, $gbName->id, $usName->id];
        foreach ([$language, $country, $gbLocale, $usLocale] as $parent) {
            $parent->actions->switchOn();
        }
        $base->actions->deleteAndRestoreCatalog();

        $restored = Hilos::$db->countryNames->findBase($country->id, $language->id);
        self::assertNotNull($restored);
        self::assertSame(BuiltInI18nCatalog::countryName('us', 'en'), $restored->name);
        self::assertFalse($restored->locked);
        self::assertCount(0, Hilos::$db->countryNames->overridesFor($country->id, $language->id));
        foreach ($oldIds as $id) {
            self::assertArrayNotHasKey($id, Hilos::$db->countryNames);
        }
        foreach ([$language, $country, $gbLocale, $usLocale] as $parent) {
            self::assertTrue($parent->enabled);
        }
    }

    /** @return iterable<string, array{string, string}> Pairs without a catalog name */
    public static function ownNameCoordinates(): iterable
    {
        yield 'own country' => ['qj', 'en'];
        yield 'own writing language' => ['us', 'qk'];
        yield 'both own' => ['qj', 'qk'];
    }

    /**
     * @param string $countryCode Country absent from the catalog, or us
     * @param string $languageCode Writing language absent from the catalog, or en
     * @throws HilosException When a fixture write or deletion fails
     */
    #[DataProvider('ownNameCoordinates')]
    public function testCountryNameWithoutCatalogValueDisappears(string $countryCode, string $languageCode): void
    {
        $country = Hilos::$db->countries->actions->create($countryCode, '$', 'USD');
        $language = Hilos::$db->languages->actions->create($languageCode, 'Writing', false);
        $locale = self::createLocale($language, $country);
        $base = Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Own base');
        Hilos::$db->countryNames->actions->createManual($country, $language, $locale, 'Own correction');
        $base->actions->deleteAndRestoreCatalog();
        self::assertNull(Hilos::$db->countryNames->findBase($country->id, $language->id));
        self::assertCount(0, Hilos::$db->countryNames->overridesFor($country->id, $language->id));
    }

    /** @throws HilosException When fixture setup or an ordinary deletion fails */
    public function testOrdinaryCountryNameDeletionNeverRestoresBaseOrCorrection(): void
    {
        $country = Hilos::$db->countries->actions->create('us', '$', 'USD');
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $locale = self::createLocale($language, $country);
        $base = Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Own base');
        $correction = Hilos::$db->countryNames->actions->createManual($country, $language, $locale, '');
        $correction->actions->delete();
        self::assertNull(Hilos::$db->countryNames->findOverride($country->id, $language->id, $locale->id));
        self::assertSame($base->getObject(), Hilos::$db->countryNames->findBase($country->id, $language->id)->getObject());
        $base->actions->delete();
        self::assertNull(Hilos::$db->countryNames->findBase($country->id, $language->id));
    }

    /** @throws HilosException When setup fails or the expected correction refusal is raised */
    public function testCountryNameRestoreDoorRefusesAnOverride(): void
    {
        $country = Hilos::$db->countries->actions->create('us', '$', 'USD');
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $locale = self::createLocale($language, $country);
        Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Own base');
        $correction = Hilos::$db->countryNames->actions->createManual($country, $language, $locale, '');
        $before = $this->countryNameRows();
        try {
            $correction->actions->deleteAndRestoreCatalog();
            self::fail('Only a base may ask for catalog restoration');
        } catch (ValidationException) {
            self::assertSame($before, $this->countryNameRows());
        }
    }

    /** @return iterable<string, array{string, bool}> Failures before and after the cascade finishes */
    public static function nameRemovalFailures(): iterable
    {
        yield 'known base blocked by foreign key' => ['us', false];
        yield 'own base blocked by foreign key' => ['qj', false];
        yield 'known base insert refused after cascade' => ['us', true];
    }

    /**
     * SQL is only the failure fixture and an independent persisted-row oracle. The write uses the item door.
     * The same objects remain usable after rollback, and neither source reactions nor DB-sync frames escape.
     *
     * @param string $countryCode Named country
     * @param bool $insertFailure Fail restoration rather than the base deletion
     * @throws HilosException When fixture setup, rollback inspection or cleanup fails
     */
    #[DataProvider('nameRemovalFailures')]
    public function testFailedCountryNameRemovalRestoresRowsCachesAndAnnouncements(string $countryCode, bool $insertFailure): void
    {
        $country = Hilos::$db->countries->actions->create($countryCode, '$', 'USD');
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $gb = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $gbLocale = self::createLocale($language, $gb);
        $ownLocale = self::createLocale($language, $country);
        $base = Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Saved base');
        $gbName = Hilos::$db->countryNames->actions->createManual($country, $language, $gbLocale, 'Saved correction');
        $ownName = Hilos::$db->countryNames->actions->createManual($country, $language, $ownLocale, '');
        $before = $this->countryNameRows();
        $beforeChanges = $this->changes->count;
        $previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        try {
            if ($insertFailure) {
                Database::sqlRun('CREATE TRIGGER `test_hil_1501_restore_failure` BEFORE INSERT ON `hilos_country_name` '
                    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced country name restore refusal'");
            } else {
                Database::sqlRun('CREATE TABLE `test_hil_1501_name_blocker` ('
                    . ' `name_id` INT UNSIGNED NOT NULL PRIMARY KEY,'
                    . ' FOREIGN KEY (`name_id`) REFERENCES `hilos_country_name` (`id`)) ENGINE=InnoDB');
                Database::sqlRun('INSERT INTO `test_hil_1501_name_blocker` (`name_id`) VALUES (?)', [$base->id]);
            }
            try {
                $base->actions->deleteAndRestoreCatalog();
                self::fail('The failure fixture must refuse the write');
            } catch (DatabaseException $failure) {
                if ($insertFailure) {
                    self::assertStringContainsString('forced country name restore refusal', $failure->getMessage());
                } else {
                    self::assertInstanceOf(ForeignKeyConstraintException::class, $failure);
                }
            }
            self::assertSame($before, $this->countryNameRows());
            self::assertSame($beforeChanges, $this->changes->count);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            foreach ([$base, $gbName, $ownName] as $name) {
                self::assertSame($name->getObject(), Hilos::$db->countryNames[$name->id]->getObject());
                self::assertTrue($name->locked);
            }
            self::assertSame('Saved base', $base->name);
            self::assertSame('Saved correction', $gbName->name);
            self::assertSame('', $ownName->name);
            self::assertSame($base->id, Hilos::$db->countryNames->findBase($country->id, $language->id)->id);
            self::assertCount(2, Hilos::$db->countryNames->overridesFor($country->id, $language->id));
        } finally {
            Database::sqlRun('DROP TRIGGER IF EXISTS `test_hil_1501_restore_failure`');
            Database::sqlRun('DROP TABLE IF EXISTS `test_hil_1501_name_blocker`');
            Hilos::$sr = $previousRouter;
        }
        $base->actions->deleteAndRestoreCatalog();
        self::assertSame(BuiltInI18nCatalog::countryName($countryCode, 'en'),
            Hilos::$db->countryNames->findBase($country->id, $language->id)?->name);
        self::assertCount(0, Hilos::$db->countryNames->overridesFor($country->id, $language->id));
    }

    /** @return iterable<string, array{bool}> Both locale address shapes */
    public static function localeAddressShapes(): iterable
    {
        yield 'countryless' => [false];
        yield 'pair' => [true];
    }

    /**
     * @param bool $regional Whether the locale has a country
     * @throws HilosException When fixture creation or deletion fails
     */
    #[DataProvider('localeAddressShapes')]
    public function testLocaleDeletionEvictsBothCachesAndAnnouncesOnlyItsRemoval(bool $regional): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = self::createLocale($language, $regional ? $country : null);
        $other = self::createLocale($language, $regional ? null : $country);
        $languageBase = Hilos::$db->languageNames->actions->createManual($language, $language, null, '');
        $countryBase = Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Britain');
        $otherName = Hilos::$db->countryNames->actions->createManual($country, $language, $other, 'Other edition');
        $id = $locale->id;
        $code = $locale->code;
        self::assertSame($locale->getObject(), Hilos::$db->locales[$id]->getObject());
        self::assertSame(Hilos::$db->locales[$id], Hilos::$db->locales[$code]);
        self::assertNull($locale->deleteReason());
        $before = $this->changes->count;

        // The caller already holds a transaction, as the existing test-cleanup command does.
        Database::transactionStart();
        try {
            $locale->actions->delete();
            self::assertArrayNotHasKey($id, Hilos::$db->locales);
            self::assertSame($before, $this->changes->count);
            Database::transactionCommit();
        } catch (HilosException $failure) {
            Database::transactionRollback();
            throw $failure;
        }

        self::assertSame($before + 1, $this->changes->count);
        $change = $this->changes->last;
        self::assertNotNull($change);
        self::assertSame(HilosDbContext::locales, $change->sourceKey);
        self::assertSame((string) $id, $change->sourceId);
        self::assertSame(TableMutationType::Delete, $change->mutationType);
        self::assertArrayNotHasKey($id, Hilos::$db->locales);
        self::assertArrayNotHasKey($code, Hilos::$db->locales);
        self::assertNull(Hilos::$db->locales->getObjectCollection()[$id]);
        self::assertSame(0, EntityLocale::count([EntityLocale::id => $id]));
        self::assertSame($other->getObject(), Hilos::$db->locales[$other->id]->getObject());
        self::assertSame($languageBase->getObject(), Hilos::$db->languageNames[$languageBase->id]->getObject());
        self::assertSame($countryBase->getObject(), Hilos::$db->countryNames[$countryBase->id]->getObject());
        self::assertSame($otherName->getObject(), Hilos::$db->countryNames[$otherName->id]->getObject());
        self::assertSame(1, EntityLanguageName::count([EntityLanguageName::id => $languageBase->id]));
        self::assertSame(2, EntityCountryName::count());
    }

    /** @throws HilosException When fixture writes or the deletion rule fail */
    public function testLocaleDeletionReasonsFollowCurrentStateInPriorityOrder(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = self::createLocale($language, $country);
        Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Britain');
        $override = Hilos::$db->countryNames->actions->createManual($country, $language, $locale, '');
        $country->actions->update('£', 'GBP', $locale->id);
        $locale->actions->switchOn();
        self::assertSame(Locale::DELETE_ENABLED, $locale->deleteReason());
        $this->assertLocaleDeleteRefused($locale, I18nRowFrozenException::class,
            "Locale 'en-GB' is switched on: switch it off before deleting it.");

        $locale->actions->switchOff();
        foreach ([false, true] as $countryEnabled) {
            if ($countryEnabled) {
                $country->actions->switchOn();
            }
            self::assertSame(Locale::DELETE_COUNTRY_DEFAULT, $locale->deleteReason());
            $this->assertLocaleDeleteRefused($locale, ValidationException::class,
                "Locale 'en-GB' is the country's default: choose another locale for the country first.");
        }
        $country->actions->switchOff();
        $country->actions->update('£', 'GBP', null);
        self::assertSame(Locale::DELETE_NAMES, $locale->deleteReason());
        $this->assertLocaleDeleteRefused($locale, ValidationException::class,
            "Locale 'en-GB' has name overrides: remove them before deleting it.");
        $override->actions->delete();
        self::assertNull($locale->deleteReason());
        $locale->actions->delete();
        self::assertArrayNotHasKey('en-GB', Hilos::$db->locales);
    }

    /** @return iterable<string, array{bool, string, bool}> Every referenced name protects the locale */
    public static function localeNameOverrides(): iterable
    {
        foreach ([false, true] as $countryName) {
            foreach (['', 'Correction'] as $name) {
                foreach ([false, true] as $locked) {
                    yield ($countryName ? 'country' : 'language') . ' ' . var_export([$name, $locked], true)
                        => [$countryName, $name, $locked];
                }
            }
        }
    }

    /**
     * @param bool $countryName Which names collection references the locale
     * @param string $name Literal override, including the empty string
     * @param bool $locked Whether the override is locked
     * @throws HilosException When fixture setup, inspection or removal fails
     */
    #[DataProvider('localeNameOverrides')]
    public function testAnyNameOverrideProtectsTheLocaleUntilTheLastOneIsRemoved(bool $countryName, string $name, bool $locked): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = self::createLocale($language, $country);
        $collection = $countryName ? Hilos::$db->countryNames : Hilos::$db->languageNames;
        $subject = $countryName ? $country : $language;
        $base = $collection->actions->createManual($subject, $language, null, 'Base');
        $overrideId = $collection->actions->createManual($subject, $language, $locale, $name)->id;
        if (!$locked) {
            // An unlocked override is a deliberately unusual fixture, with no public unlock door.
            $table = $countryName ? 'hilos_country_name' : 'hilos_language_name';
            Database::sqlRun("UPDATE `{$table}` SET `locked` = 0 WHERE `id` = ?", [$overrideId]);
            $collection->getObjectCollection()->reHydrate();
            $collection->clearCache();
        }
        $override = $collection[$overrideId];
        $baseObject = $collection[$base->id]->getObject();
        self::assertSame(Locale::DELETE_NAMES, $locale->deleteReason());
        $this->assertLocaleDeleteRefused($locale, ValidationException::class,
            "Locale 'en-GB' has name overrides: remove them before deleting it.");
        self::assertSame($override, $collection[$overrideId]);
        self::assertSame($name, $override->name);
        self::assertSame($locked, $override->locked);
        self::assertSame($baseObject, $collection[$base->id]->getObject());

        $override->actions->delete();
        self::assertNull($locale->deleteReason());
        $locale->actions->delete();
        self::assertArrayNotHasKey('en-GB', Hilos::$db->locales);
        self::assertSame($baseObject, $collection[$base->id]->getObject());
        self::assertSame('Base', $collection[$base->id]->name);
    }

    /** @throws HilosException When fixture writes, bridges or query measurement fail */
    public function testLocaleNameBridgesAreTypedFreshAndReadWarmCollectionsWithoutSelects(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $country = Hilos::$db->countries->actions->create('gb', '£', 'GBP');
        $locale = self::createLocale($language, $country);
        $other = self::createLocale($language, null);
        Hilos::$db->languageNames->actions->createManual($language, $language, null, 'English');
        Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Britain');
        $foreignLanguageName = Hilos::$db->languageNames->actions->createManual($language, $language, $other, 'Other');
        $foreignCountryName = Hilos::$db->countryNames->actions->createManual($country, $language, $other, 'Other');
        self::assertInstanceOf(LanguageNames::class, $locale->languageNames);
        self::assertInstanceOf(CountryNames::class, $locale->countryNames);
        self::assertCount(0, $locale->languageNames);
        self::assertCount(0, $locale->countryNames);
        foreach ([null, PHP_INT_MAX] as $missing) {
            self::assertCount(0, Hilos::$db->languageNames->forLocaleId($missing));
            self::assertCount(0, Hilos::$db->countryNames->forLocaleId($missing));
        }
        $unpersisted = new Locale(ObjectLocale::fromEntity(new EntityLocale()));
        self::assertCount(0, $unpersisted->languageNames);
        self::assertCount(0, $unpersisted->countryNames);

        $languageName = Hilos::$db->languageNames->actions->createManual($language, $language, $locale, '');
        $countryName = Hilos::$db->countryNames->actions->createManual($country, $language, $locale, 'Correction');
        self::assertSame(Hilos::$db->languageNames[$languageName->id], $locale->languageNames[$languageName->id]);
        self::assertSame(Hilos::$db->countryNames[$countryName->id], $locale->countryNames[$countryName->id]);
        self::assertArrayNotHasKey($foreignLanguageName->id, $locale->languageNames);
        self::assertArrayNotHasKey($foreignCountryName->id, $locale->countryNames);
        self::assertSame($country->getObject(), $locale->country->getObject());
        $before = (int) Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
        self::assertCount(1, $locale->languageNames);
        self::assertCount(1, $locale->countryNames);
        self::assertSame(Locale::DELETE_NAMES, $locale->deleteReason());
        self::assertSame($before, (int) Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value']);

        $languageName->actions->delete();
        self::assertCount(0, $locale->languageNames);
        self::assertSame(Locale::DELETE_NAMES, $locale->deleteReason());
        $countryName->actions->delete();
        self::assertCount(0, $locale->countryNames);
        self::assertNull($locale->deleteReason());
        self::assertSame(Hilos::$db->languageNames[$foreignLanguageName->id], $other->languageNames[$foreignLanguageName->id]);
        self::assertSame(Hilos::$db->countryNames[$foreignCountryName->id], $other->countryNames[$foreignCountryName->id]);
    }

    /** @throws HilosException When fixture setup or the ownership check fails */
    public function testLocaleDeletionRequiresTheOwnerBeforeCheckingDomainReasons(): void
    {
        $language = Hilos::$db->languages->actions->create('en', 'English', false);
        $locale = self::createLocale($language, null);
        $locale->actions->switchOn();
        ExecutionContext::setCurrentAgentId('test-agent:outsider');
        $this->expectException(WriteNotAllowedException::class);
        $locale->actions->delete();
    }

    /**
     * SQL instrumentation observes reads only; actions complete before this window starts.
     *
     * @param Country $country Current country item
     * @param array<string, bool> $expected Locale switches keyed by code, in ascending order
     * @param ?string $defaultCode Chosen default, or null
     * @param ?bool $defaultEnabled Chosen default switch, or null
     * @throws HilosException When reading the bridge or counter fails
     */
    private function assertWarmCountryLocales(Country $country, array $expected, ?string $defaultCode, ?bool $defaultEnabled): void
    {
        $before = (int) Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
        for ($read = 0; $read < 2; $read++) {
            $actual = [];
            foreach ($country->locales as $locale) {
                $actual[$locale->code] = $locale->enabled;
            }
            ksort($actual);
            self::assertSame($expected, $actual);
            self::assertCount(count($expected), $country->locales);
            self::assertSame($defaultCode, $country->defaultLocale?->code);
            self::assertSame($defaultEnabled, $country->defaultLocale?->enabled);
        }
        self::assertSame($before, (int) Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value']);
    }

    /**
     * SQL snapshots are an independent persistence oracle; the mutation uses the item door.
     *
     * @param Locale $locale Cached target
     * @param class-string<ValidationException> $exception Expected refusal class
     * @param string $message Exact domain refusal
     * @throws HilosException When the oracle or action fails unexpectedly
     */
    private function assertLocaleDeleteRefused(Locale $locale, string $exception, string $message): void
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = Database::sql("SELECT * FROM `{$table}` ORDER BY `id`")->rows();
        }
        $before = $this->changes->count;
        $object = $locale->getObject();
        $cached = Hilos::$db->locales[$locale->id];
        try {
            $locale->actions->delete();
            self::fail('The locale must remain protected');
        } catch (ValidationException $failure) {
            self::assertSame($exception, $failure::class);
            self::assertSame($message, $failure->getMessage());
        }
        self::assertSame($before, $this->changes->count);
        self::assertSame($cached, Hilos::$db->locales[$locale->id]);
        self::assertSame($cached, Hilos::$db->locales[$locale->code]);
        self::assertSame($object, Hilos::$db->locales->getObjectCollection()[$locale->id]);
        self::assertTrue($object->isRelated());
        foreach (self::TABLES as $table) {
            self::assertSame($rows[$table], Database::sql("SELECT * FROM `{$table}` ORDER BY `id`")->rows());
        }
    }

    /** @throws HilosException When fixture setup or queries fail */
    public function testCountryNamesUnlockedBaseNamesInLanguageSubsetsBothLayers(): void
    {
        $emptyLang = Hilos::$db->languages->actions->create('qk', 'Empty', false);

        $emptyObj = Hilos::$db->countryNames->getObjectCollection()->unlockedBaseNamesInLanguage($emptyLang->id);
        self::assertInstanceOf(ObjectCountryNames::class, $emptyObj);
        self::assertCount(0, $emptyObj);
        self::assertNull($emptyObj->first());

        $emptyView = Hilos::$db->countryNames->unlockedBaseNamesInLanguage($emptyLang->id);
        self::assertInstanceOf(CountryNames::class, $emptyView);
        self::assertCount(0, $emptyView);
        self::assertNull($emptyView->first());

        $en = Hilos::$db->languages->actions->create('en', 'English', false);
        $fr = Hilos::$db->languages->actions->create('fr', 'French', false);
        $us = Hilos::$db->countries->actions->create('us', '$', 'USD');
        $ca = Hilos::$db->countries->actions->create('ca', '$', 'CAD');
        $gb = Hilos::$db->countries->actions->create('gb', '£', 'GBP');

        $usEn = Hilos::$db->countryNames->actions->createManual($us, $en, null, 'United States');
        Database::sqlRun('UPDATE `hilos_country_name` SET `locked` = 0 WHERE `id` = ?', [$usEn->id]);
        $usEn->getObject()->locked = false;

        $caEn = Hilos::$db->countryNames->actions->createManual($ca, $en, null, 'Canada');
        Database::sqlRun('UPDATE `hilos_country_name` SET `locked` = 0 WHERE `id` = ?', [$caEn->id]);
        $caEn->getObject()->locked = false;

        $gbEnLocked = Hilos::$db->countryNames->actions->createManual($gb, $en, null, 'Great Britain');

        $usLocale = self::createLocale($en, $us);
        $usEnOverride = Hilos::$db->countryNames->actions->createManual($us, $en, $usLocale, 'USA');
        Database::sqlRun('UPDATE `hilos_country_name` SET `locked` = 0 WHERE `id` = ?', [$usEnOverride->id]);
        $usEnOverride->getObject()->locked = false;

        $usFr = Hilos::$db->countryNames->actions->createManual($us, $fr, null, 'États-Unis');
        Database::sqlRun('UPDATE `hilos_country_name` SET `locked` = 0 WHERE `id` = ?', [$usFr->id]);
        $usFr->getObject()->locked = false;

        $beforeSelects = self::selectCount();
        $beforeChanges = $this->changes->count;
        $objRes = Hilos::$db->countryNames->getObjectCollection()->unlockedBaseNamesInLanguage($en->id);
        $viewRes = Hilos::$db->countryNames->unlockedBaseNamesInLanguage($en->id);
        self::assertSame($beforeChanges, $this->changes->count);

        self::assertInstanceOf(ObjectCountryNames::class, $objRes);
        self::assertInstanceOf(CountryNames::class, $viewRes);
        self::assertCount(2, $objRes);
        self::assertCount(2, $viewRes);

        $expectedIds = [$usEn->id, $caEn->id];
        self::assertSame($expectedIds, array_keys(iterator_to_array($objRes)));
        self::assertSame($expectedIds, array_keys(iterator_to_array($viewRes)));

        self::assertSame($usEn->getObject(), $objRes->first());
        self::assertSame($caEn->getObject(), $objRes->last());
        foreach ($objRes as $id => $item) {
            self::assertSame($item, Hilos::$db->countryNames->getObjectCollection()[$id]);
            self::assertSame($id, $item->id);
        }

        self::assertSame($usEn->getObject(), $viewRes->first()?->getObject());
        self::assertSame($caEn->getObject(), $viewRes->last()?->getObject());
        foreach ($viewRes as $id => $item) {
            self::assertSame($item->getObject(), Hilos::$db->countryNames[$id]->getObject());
            self::assertSame($id, $item->id);
        }

        self::assertArrayNotHasKey($gbEnLocked->id, $objRes);
        self::assertArrayNotHasKey($usEnOverride->id, $objRes);
        self::assertArrayNotHasKey($usFr->id, $objRes);
        self::assertFalse(isset($objRes[$gbEnLocked->id]));

        self::assertArrayNotHasKey($gbEnLocked->id, $viewRes);
        self::assertArrayNotHasKey($usEnOverride->id, $viewRes);
        self::assertArrayNotHasKey($usFr->id, $viewRes);
        self::assertArrayNotHasKey($gbEnLocked->id, $viewRes);

        self::assertCount(2, $objRes);
        count($objRes);
        foreach ($objRes as $unused) {}
        self::assertCount(2, $objRes);

        self::assertCount(2, $viewRes);
        count($viewRes);
        foreach ($viewRes as $unused) {}
        self::assertCount(2, $viewRes);
        self::assertSame($beforeSelects, self::selectCount());
        self::assertSame($beforeChanges, $this->changes->count);
    }

    /** @throws HilosException When fixture setup or queries fail */
    public function testCountryNamesOverridesForSubsetsBothLayers(): void
    {
        $emptyCountry = Hilos::$db->countries->actions->create('qk', '$', 'QKD');
        $emptyLang = Hilos::$db->languages->actions->create('qk', 'Empty', false);

        $emptyObj = Hilos::$db->countryNames->getObjectCollection()->overridesFor($emptyCountry->id, $emptyLang->id);
        self::assertInstanceOf(ObjectCountryNames::class, $emptyObj);
        self::assertCount(0, $emptyObj);
        self::assertNull($emptyObj->first());

        $emptyView = Hilos::$db->countryNames->overridesFor($emptyCountry->id, $emptyLang->id);
        self::assertInstanceOf(CountryNames::class, $emptyView);
        self::assertCount(0, $emptyView);
        self::assertNull($emptyView->first());

        $country = Hilos::$db->countries->actions->create('us', '$', 'USD');
        $otherCountry = Hilos::$db->countries->actions->create('ca', '$', 'CAD');
        $lang = Hilos::$db->languages->actions->create('en', 'English', false);
        $otherLang = Hilos::$db->languages->actions->create('es', 'Spanish', false);

        $locale1 = self::createLocale($lang, $country);
        $locale2 = self::createLocale($lang, null);

        $base = Hilos::$db->countryNames->actions->createManual($country, $lang, null, 'United States');
        $ov1 = Hilos::$db->countryNames->actions->createManual($country, $lang, $locale1, 'USA');
        $ov2 = Hilos::$db->countryNames->actions->createManual($country, $lang, $locale2, '');
        Database::sqlRun('UPDATE `hilos_country_name` SET `locked` = 0 WHERE `id` = ?', [$ov2->id]);
        $ov2->getObject()->locked = false;

        Hilos::$db->countryNames->actions->createManual($otherCountry, $lang, null, 'Canada');
        $ovOtherCountry = Hilos::$db->countryNames->actions->createManual($otherCountry, $lang, $locale1, 'Other');

        $otherLocale = self::createLocale($otherLang, null);
        Hilos::$db->countryNames->actions->createManual($country, $otherLang, null, 'Estados Unidos');
        $ovOtherLang = Hilos::$db->countryNames->actions->createManual($country, $otherLang, $otherLocale, 'EE. UU.');

        $beforeSelects = self::selectCount();
        $beforeChanges = $this->changes->count;
        $objRes = Hilos::$db->countryNames->getObjectCollection()->overridesFor($country->id, $lang->id);
        $viewRes = Hilos::$db->countryNames->overridesFor($country->id, $lang->id);
        self::assertSame($beforeChanges, $this->changes->count);

        self::assertInstanceOf(ObjectCountryNames::class, $objRes);
        self::assertInstanceOf(CountryNames::class, $viewRes);
        self::assertCount(2, $objRes);
        self::assertCount(2, $viewRes);

        $expectedIds = [$ov1->id, $ov2->id];
        self::assertSame($expectedIds, array_keys(iterator_to_array($objRes)));
        self::assertSame($expectedIds, array_keys(iterator_to_array($viewRes)));

        self::assertSame($ov1->getObject(), $objRes->first());
        self::assertSame($ov2->getObject(), $objRes->last());
        foreach ($objRes as $id => $item) {
            self::assertSame($item, Hilos::$db->countryNames->getObjectCollection()[$id]);
            self::assertSame($id, $item->id);
        }

        self::assertSame($ov1->getObject(), $viewRes->first()?->getObject());
        self::assertSame($ov2->getObject(), $viewRes->last()?->getObject());
        foreach ($viewRes as $id => $item) {
            self::assertSame($item->getObject(), Hilos::$db->countryNames[$id]->getObject());
            self::assertSame($id, $item->id);
        }

        self::assertArrayNotHasKey($base->id, $objRes);
        self::assertArrayNotHasKey($ovOtherCountry->id, $objRes);
        self::assertArrayNotHasKey($ovOtherLang->id, $objRes);
        self::assertFalse(isset($objRes[$base->id]));

        self::assertArrayNotHasKey($base->id, $viewRes);
        self::assertArrayNotHasKey($ovOtherCountry->id, $viewRes);
        self::assertArrayNotHasKey($ovOtherLang->id, $viewRes);
        self::assertArrayNotHasKey($base->id, $viewRes);

        self::assertCount(2, $objRes);
        count($objRes);
        foreach ($objRes as $unused) {}
        self::assertCount(2, $objRes);

        self::assertCount(2, $viewRes);
        count($viewRes);
        foreach ($viewRes as $unused) {}
        self::assertCount(2, $viewRes);
        self::assertSame($beforeSelects, self::selectCount());
        self::assertSame($beforeChanges, $this->changes->count);
    }

    /** @throws HilosException When fixture setup or queries fail */
    public function testLanguageNamesOverridesForSubsetsBothLayers(): void
    {
        $emptyLang = Hilos::$db->languages->actions->create('qk', 'Empty', false);
        $emptyInLang = Hilos::$db->languages->actions->create('ql', 'Empty In', false);

        $emptyObj = Hilos::$db->languageNames->getObjectCollection()->overridesFor($emptyLang->id, $emptyInLang->id);
        self::assertInstanceOf(ObjectLanguageNames::class, $emptyObj);
        self::assertCount(0, $emptyObj);
        self::assertNull($emptyObj->first());

        $emptyView = Hilos::$db->languageNames->overridesFor($emptyLang->id, $emptyInLang->id);
        self::assertInstanceOf(LanguageNames::class, $emptyView);
        self::assertCount(0, $emptyView);
        self::assertNull($emptyView->first());

        $fr = Hilos::$db->languages->actions->create('fr', 'French', false);
        $en = Hilos::$db->languages->actions->create('en', 'English', false);
        $de = Hilos::$db->languages->actions->create('de', 'German', false);
        $us = Hilos::$db->countries->actions->create('us', '$', 'USD');

        $locale1 = self::createLocale($en, null);
        $locale2 = self::createLocale($en, $us);

        $base = Hilos::$db->languageNames->actions->createManual($fr, $en, null, 'French');
        $ov1 = Hilos::$db->languageNames->actions->createManual($fr, $en, $locale1, 'French (Intl)');
        $ov2 = Hilos::$db->languageNames->actions->createManual($fr, $en, $locale2, '');
        Database::sqlRun('UPDATE `hilos_language_name` SET `locked` = 0 WHERE `id` = ?', [$ov2->id]);
        $ov2->getObject()->locked = false;

        Hilos::$db->languageNames->actions->createManual($de, $en, null, 'German');
        $ovOtherLang = Hilos::$db->languageNames->actions->createManual($de, $en, $locale1, 'German (Intl)');

        $deLocale = self::createLocale($de, null);
        Hilos::$db->languageNames->actions->createManual($fr, $de, null, 'Französisch');
        $ovOtherInLang = Hilos::$db->languageNames->actions->createManual($fr, $de, $deLocale, 'Französisch (AT)');

        $beforeSelects = self::selectCount();
        $beforeChanges = $this->changes->count;
        $objRes = Hilos::$db->languageNames->getObjectCollection()->overridesFor($fr->id, $en->id);
        $viewRes = Hilos::$db->languageNames->overridesFor($fr->id, $en->id);
        self::assertSame($beforeChanges, $this->changes->count);

        self::assertInstanceOf(ObjectLanguageNames::class, $objRes);
        self::assertInstanceOf(LanguageNames::class, $viewRes);
        self::assertCount(2, $objRes);
        self::assertCount(2, $viewRes);

        $expectedIds = [$ov1->id, $ov2->id];
        self::assertSame($expectedIds, array_keys(iterator_to_array($objRes)));
        self::assertSame($expectedIds, array_keys(iterator_to_array($viewRes)));

        self::assertSame($ov1->getObject(), $objRes->first());
        self::assertSame($ov2->getObject(), $objRes->last());
        foreach ($objRes as $id => $item) {
            self::assertSame($item, Hilos::$db->languageNames->getObjectCollection()[$id]);
            self::assertSame($id, $item->id);
        }

        self::assertSame($ov1->getObject(), $viewRes->first()?->getObject());
        self::assertSame($ov2->getObject(), $viewRes->last()?->getObject());
        foreach ($viewRes as $id => $item) {
            self::assertSame($item->getObject(), Hilos::$db->languageNames[$id]->getObject());
            self::assertSame($id, $item->id);
        }

        self::assertArrayNotHasKey($base->id, $objRes);
        self::assertArrayNotHasKey($ovOtherLang->id, $objRes);
        self::assertArrayNotHasKey($ovOtherInLang->id, $objRes);
        self::assertFalse(isset($objRes[$base->id]));

        self::assertArrayNotHasKey($base->id, $viewRes);
        self::assertArrayNotHasKey($ovOtherLang->id, $viewRes);
        self::assertArrayNotHasKey($ovOtherInLang->id, $viewRes);
        self::assertArrayNotHasKey($base->id, $viewRes);

        self::assertCount(2, $objRes);
        count($objRes);
        foreach ($objRes as $unused) {}
        self::assertCount(2, $objRes);

        self::assertCount(2, $viewRes);
        count($viewRes);
        foreach ($viewRes as $unused) {}
        self::assertCount(2, $viewRes);
        self::assertSame($beforeSelects, self::selectCount());
        self::assertSame($beforeChanges, $this->changes->count);
    }

    /** @return int SELECT statements executed on the real test connection */
    private static function selectCount(): int
    {
        return (int) Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
    }

    /**
     * @param Closure(): void $read Warm lookups whose reads must be silent and query-free
     * @param int $languageCards Language cards read inside, each asking the database how many people chose the language
     */
    private function assertQuietReads(Closure $read, int $languageCards = 0): void
    {
        $selects = self::selectCount();
        $changes = $this->changes->count;
        $read();
        self::assertSame($selects + $languageCards, self::selectCount(), 'Warm helpers must not SELECT beyond the people count of a card');
        self::assertSame($changes, $this->changes->count, 'Reads must not announce source changes');
    }

    /**
     * @param list<array{list<array{?int, ?int}>, array<string, mixed>}> $expected Readers and list of every edition
     */
    private function assertAvailableEditions(array $expected): void
    {
        $catalog = TranslationCatalog::fromDeclarations([], []);
        $actual = [];
        foreach (Hilos::$db->languages->availableByReaders()->editions as $edition) {
            $readers = [];
            foreach ($edition->readers as $reader) {
                $readers[] = [$reader->languageId, $reader->variantLocaleId];
                $joined = Hilos::$db->languages->available(
                    TabTranslations::forDecision($catalog, $reader->languageId, $reader->variantLocaleId),
                );
                self::assertSame($joined->toArray(), $edition->data->toArray());
            }
            $actual[] = [$readers, $edition->data->toArray()];
        }
        self::assertSame($expected, $actual);
    }

    /**
     * @return list<array<string, mixed>> Persisted names, independent of the ORM cache
     * @throws DatabaseException When the test oracle cannot read the table
     */
    private function countryNameRows(): array
    {
        Database::sql('SELECT * FROM `hilos_country_name` ORDER BY `id`');
        return Database::rows();
    }

    /**
     * The formats are test data shared by cases concerned with row behavior, not formatting.
     *
     * @param Language $language Locale's language
     * @param ?Country $country Its country, or null for a countryless locale
     * @return Locale New locale
     * @throws HilosException When the locale cannot be created
     */
    private static function createLocale(Language $language, ?Country $country): Locale
    {
        return Hilos::$db->locales->actions->create(
            $language,
            $country,
            new LocaleFormats(
                'YYYY-MM-DD', 'HH:mm:ss', '1,000.00', '+XX-XXXX-XXXX',
                'Street, House, City, Index', MeasurementSystem::METRIC, 'und', Weekday::MONDAY,
            ),
        );
    }

    /**
     * @param bool $down Drop tables when true, create them when false
     * @throws DatabaseException When a stub statement fails
     */
    private static function runStubs(bool $down): void
    {
        // external-boundary: the up stub carries no suffix.
        $suffix = $down ? '_down' : '';
        foreach ($down ? array_reverse(self::TABLES) : self::TABLES as $table) {
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }
}

/** The framework's reference catalogs with no project extension. */
final class I18nReferenceTestDbContext extends HilosDbContext
{
}

/** Name item variant used to check late-static Object construction. */
final class I18nCountryNameSubtype extends ObjectCountryName
{
}

/** Name item variant used to check late-static Object construction. */
final class I18nLanguageNameSubtype extends ObjectLanguageName
{
}

/** Name collection variant whose subsets must retain its concrete class. */
final class I18nCountryNamesSubtype extends ObjectCountryNames
{
    public const string OBJECT_CLASS = I18nCountryNameSubtype::class;
}

/** Name collection variant whose subsets must retain its concrete class. */
final class I18nLanguageNamesSubtype extends ObjectLanguageNames
{
    public const string OBJECT_CLASS = I18nLanguageNameSubtype::class;
}

/** Counts announcements to prove repeated switches do not write or sync. */
final class I18nChangeRecorder implements SourceChangeSubscriberInterface
{
    public int $count = 0;
    public ?SourceChange $last = null;

    /**
     * @param SourceChange $change Announced reference mutation
     * @param SourceChangeProvenance $provenance Mutation origin (unused)
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        $this->count++;
        $this->last = $change;
    }
}
