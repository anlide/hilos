<?php

declare(strict_types=1);

namespace Hilos\I18n\Library;

use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\Hilos\AbstractHilosAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\View\Item\Country;
use Hilos\Database\View\Item\CountryName;
use Hilos\Database\View\Item\Language;
use Hilos\Database\View\Item\LanguageName;
use Hilos\Database\View\Item\Locale;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\AvailableLanguagesAudience;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\DefaultLanguage;
use Hilos\I18n\DTO\I18nTestCountryCreateDTO;
use Hilos\I18n\DTO\I18nTestExampleClearDTO;
use Hilos\I18n\DTO\I18nTestExampleInstallDTO;
use Hilos\I18n\DTO\I18nTestLanguageCreateDTO;
use Hilos\I18n\DTO\I18nTestLocaleCreateDTO;
use Hilos\I18n\DTO\LocaleFormats;
use Hilos\I18n\DTO\StringsGroupSignalData;
use Hilos\I18n\DTO\TranslatedGroupRefreshSignalData;
use Hilos\I18n\Exception\TranslationCatalogException;
use Hilos\I18n\I18nTestCommandConstants;
use Hilos\I18n\LocaleTemplates;
use Hilos\I18n\TabLanguageReassessment;
use Hilos\I18n\Translation\TabTranslationDecision;
use Hilos\I18n\Translation\TabTranslations;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Item\HilosUsedStringGroup;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Utils\Logger;
use Hilos\WiringRefusal;
use JsonException;
use LogicException as NativeLogicException;
use Random\RandomException;
use Throwable;

/** Cluster library that serves i18n section pages and owns its five reference tables and the reflow record. */
final class I18nLibraryAgent extends AbstractHilosAgent
{
    /** @var array<string, list<TruthSourceOperation>> Whole-table write claims */
    public const array OWNS_DB = [
        HilosDbContext::languages => TruthSourceOperation::ALL,
        HilosDbContext::countries => TruthSourceOperation::ALL,
        HilosDbContext::locales => TruthSourceOperation::ALL,
        HilosDbContext::languageNames => TruthSourceOperation::ALL,
        HilosDbContext::countryNames => TruthSourceOperation::ALL,
        HilosDbContext::i18nReflows => TruthSourceOperation::ALL,
    ];

    /** @var array<string, list<TruthSourceOperation>> Full ownership includes the initial snapshot for joining nodes */
    public const array OWNS_RT = [
        HilosUsedStringGroup::RT_COLLECTION => TruthSourceOperation::ALL,
    ];

    public const string AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH => TranslatedGroupRefreshSignalData::class,
    ];

    /** The test-only i18n setup is answered here because this library owns the rows of its tables. */
    public const array AGENT_COMMANDS = [
        CliCommands::I18N_TEST_LANGUAGE_CREATE,
        CliCommands::I18N_TEST_COUNTRY_CREATE,
        CliCommands::I18N_TEST_LOCALE_CREATE,
        CliCommands::I18N_TEST_LANGUAGE_CLEAR,
        CliCommands::I18N_TEST_COUNTRY_CLEAR,
        CliCommands::I18N_TEST_LOCALE_CLEAR,
        CliCommands::I18N_TEST_LANGUAGE_ON,
        CliCommands::I18N_TEST_LANGUAGE_OFF,
        CliCommands::I18N_TEST_LANGUAGE_DELETE,
        CliCommands::I18N_TEST_LOCALE_DELETE,
        CliCommands::I18N_TEST_LOCALE_ON,
        CliCommands::I18N_TEST_COUNTRY_OFF,
        CliCommands::I18N_TEST_COUNTRY_ON,
        CliCommands::I18N_TEST_COUNTRY_SET,
        CliCommands::I18N_TEST_LANGUAGE_NAMES_SEED,
        CliCommands::I18N_TEST_LANGUAGE_NAMES_CLEAR,
        CliCommands::I18N_TEST_COUNTRY_NAMES_SEED,
        CliCommands::I18N_TEST_COUNTRY_NAMES_CLEAR,
        CliCommands::I18N_TEST_EXAMPLE_INSTALL,
        CliCommands::I18N_TEST_EXAMPLE_CLEAR,
    ];

    /** Catalog reflow finishes on start; subsequent work arrives in frames. */
    protected const MAX_IDLE_SLEEP_SECONDS = 600;

    /** A locale address: a language code, or a language-COUNTRY pair. */
    private const string LOCALE_CODE_PATTERN = '/^[a-z]{2}(?:-[A-Z]{2})?$/D';

    private const string LANGUAGE_NAMES_TARGET_CODE = 'qv';
    private const string LANGUAGE_NAMES_WRITING_CODE = 'qw';
    private const string LANGUAGE_NAMES_REVERSE_COUNTRY_CODE = 'gb';

    /** @var array<string, string> Fixed fixture addresses and their ownership markers */
    private const array LANGUAGE_NAMES_MARKERS = [
        self::LANGUAGE_NAMES_TARGET_CODE => 'HIL-1490 target',
        self::LANGUAGE_NAMES_WRITING_CODE => 'HIL-1490 writing',
    ];

    /** @var array<string, string> Existing country codes and literal correction values */
    private const array LANGUAGE_NAMES_CORRECTIONS = ['gb' => 'Fixture correction', 'us' => ''];

    private const string COUNTRY_NAMES_TARGET_CODE = 'qj';
    private const string COUNTRY_NAMES_WRITING_CODE = 'qk';
    private const string COUNTRY_NAMES_CURRENCY_SYMBOL = 'H1501';
    private const string COUNTRY_NAMES_CURRENCY_CODE = 'QJJ';
    private const string COUNTRY_NAMES_WRITING_MARKER = 'HIL-1501 writing';
    private const string COUNTRY_NAMES_ADD_LOCALE_COUNTRY = 'fr';
    private const string COUNTRY_NAMES_ADD_LANGUAGE = 'en';

    /** @var array<string, string> Existing country codes and literal correction values */
    private const array COUNTRY_NAMES_CORRECTIONS = ['gb' => 'Fixture correction', 'us' => ''];

    /**
     * @param AgentSignalData $data Internal request envelope
     * @param string $sender Full signal source
     * @param string $name Routed signal name
     * @throws AgentUnknownSignalException When the library does not serve this signal from this sender
     * @throws InvalidAgentSignalPayloadException When the declared payload is missing
     * @throws InvalidArgumentException When the answer cannot be addressed or numbered
     * @throws HilosException When wiring refuses access to the reference
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_TRANSLATED_GROUP_REFRESH:
                $request = $data->data;
                if (!$request instanceof TranslatedGroupRefreshSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, TranslatedGroupRefreshSignalData::class, $request);
                }
                if ($sender !== SignalSource::DAEMON) {
                    throw new AgentUnknownSignalException($name);
                }
                $this->refreshTranslatedGroup($request);
                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * @param CommandRequestDTO $data Command request
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused; the request names the command)
     * @throws HilosException When the command reply cannot be sent
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        switch ($data->command) {
            case CliCommands::I18N_TEST_LANGUAGE_CREATE:
                $this->handleLanguageCreateCommand($data);
                return;
            case CliCommands::I18N_TEST_COUNTRY_CREATE:
                $this->handleCountryCreateCommand($data);
                return;
            case CliCommands::I18N_TEST_LOCALE_CREATE:
                $this->handleLocaleCreateCommand($data);
                return;
            case CliCommands::I18N_TEST_LANGUAGE_CLEAR:
            case CliCommands::I18N_TEST_COUNTRY_CLEAR:
            case CliCommands::I18N_TEST_LOCALE_CLEAR:
                $this->handleFixtureClearCommand($data);
                return;
            case CliCommands::I18N_TEST_LANGUAGE_ON:
                $this->handleLanguageOnCommand($data);
                return;
            case CliCommands::I18N_TEST_LANGUAGE_OFF:
                $this->handleLanguageOffCommand($data);
                return;
            case CliCommands::I18N_TEST_LANGUAGE_DELETE:
                $this->handleLanguageDeleteCommand($data);
                return;
            case CliCommands::I18N_TEST_LOCALE_DELETE:
                $this->handleLocaleDeleteCommand($data);
                return;
            case CliCommands::I18N_TEST_LOCALE_ON:
                $this->handleLocaleOnCommand($data);
                return;
            case CliCommands::I18N_TEST_COUNTRY_OFF:
                $this->handleCountryOffCommand($data);
                return;
            case CliCommands::I18N_TEST_COUNTRY_ON:
                $this->handleCountryOnCommand($data);
                return;
            case CliCommands::I18N_TEST_COUNTRY_SET:
                $this->handleCountrySetCommand($data);
                return;
            case CliCommands::I18N_TEST_LANGUAGE_NAMES_SEED:
                $this->handleLanguageNamesSeedCommand($data);
                return;
            case CliCommands::I18N_TEST_LANGUAGE_NAMES_CLEAR:
                $this->handleLanguageNamesClearCommand($data);
                return;
            case CliCommands::I18N_TEST_COUNTRY_NAMES_SEED:
                $this->handleCountryNamesSeedCommand($data);
                return;
            case CliCommands::I18N_TEST_COUNTRY_NAMES_CLEAR:
                $this->handleCountryNamesClearCommand($data);
                return;
            case CliCommands::I18N_TEST_EXAMPLE_INSTALL:
                $this->handleExampleInstallCommand($data);
                return;
            case CliCommands::I18N_TEST_EXAMPLE_CLEAR:
                $this->handleExampleClearCommand($data);
                return;
            default:
                $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));
        }
    }

    /**
     * Creates and enables the configured default language and its countryless locale, then takes
     * the built-in catalog in when its fingerprint differs from the one recorded (HIL-1472).
     *
     * The two are separate transactions: the default language is what the node promises, and a
     * failed reflow must not take it back. A default language created on this start gets the
     * catalog's country names in it inside its own transaction.
     *
     * @throws HilosException When configuration, ownership or persistence refuses provision or the reflow
     * @throws NativeLogicException When the inherited agent startup rejects its state
     * @throws RandomException When inherited startup cannot draw secure entropy
     */
    public function onStart(): void
    {
        parent::onStart();
        $definition = DefaultLanguage::definition();
        Database::transactionStart();
        try {
            $language = Hilos::$db->languages[$definition->code]
                ?? Hilos::$db->languages->actions->createWithCatalogNames(
                    $definition->code,
                    $definition->nativeName,
                    $definition->rtl,
                );
            $language->actions->switchOn();

            $this->switchOnCatalogCountrylessLocale($language);

            Database::transactionCommit();
        } catch (HilosException $failure) {
            Database::transactionRollback();
            throw $failure;
        }

        $this->reflowIfChanged();
    }

    /**
     * Sends one update for catalog writes committed since the previous tick, and carries them to the open tabs.
     *
     * The pass over the open tabs is caught and logged: the write it follows is committed already, and a
     * failure of the pass neither undoes it nor stops the tick ({@see TabLanguageReassessment}).
     *
     * @throws HilosException When a reference read or group delivery fails
     * @throws NativeLogicException When a project item factory rejects a returned row
     */
    public function onTick(): void
    {
        parent::onTick();
        AvailableLanguagesAudience::onAgentTick($this);
        try {
            TabLanguageReassessment::onAgentTick($this);
        } catch (Throwable $e) {
            $this->logAgentError('Tab language reassessment failed: ' . $e->getMessage());
        }
    }

    /**
     * Discards pending catalog notifications and the pending pass over the open tabs on stop.
     *
     * @throws HilosException When inherited agent cleanup fails
     */
    public function onStop(): void
    {
        AvailableLanguagesAudience::reset();
        TabLanguageReassessment::reset();
        parent::onStop();
    }

    /**
     * A ready local row can retire an older request. The socket master's pair selects the content even when this copy is behind.
     *
     * @param TranslatedGroupRefreshSignalData $request One accepted join and translation decision
     * @throws InvalidArgumentException When the answer cannot be addressed or numbered
     * @throws HilosException When wiring refuses access to the reference
     */
    private function refreshTranslatedGroup(TranslatedGroupRefreshSignalData $request): void
    {
        $collection = Hilos::$rt?->sessionConnectionsSource()?->getCollectionName();
        if ($collection !== null && SourceInterestRegistry::isReady(SourceChange::KIND_RT, $collection)
            && RtStaleness::staleSince($collection, $request->acceptKey) === null) {
            $local = TabTranslationDecision::capture($request->acceptKey);
            if ($local?->generation === $request->membershipGeneration && $local->revision > $request->translationRevision) {
                return;
            }
        }

        try {
            $catalog = Hilos::translationCatalog();
            $translations = $catalog === null
                ? null
                : TabTranslations::forDecision($catalog, $request->languageId, $request->variantLocaleId);
            $catalogKey = $request->catalogKey();
            if ($catalogKey === null) {
                $content = Hilos::$db->languages->available($translations);
            } else {
                $group = $catalog?->group($catalogKey)
                    ?? throw new TranslationCatalogException('The accepted translation group is no longer declared');
                $content = StringsGroupSignalData::fromGroup($group, $translations?->reader);
            }
            $answer = new GroupResponseSignalData($request->group, $content, $request->translationRevision);
        } catch (WiringRefusal $refusal) {
            // The failed delivery makes the socket master refuse the tab in the same words.
            throw $refusal;
        } catch (Throwable $failure) {
            Logger::error("Cannot refresh group {$request->group}: {$failure->getMessage()}");
            $answer = GroupSubscriptionErrorSignalData::internalError($request->group, $request->translationRevision);
        }
        Hilos::$sr->queueGroupSubscriptionAnswer(
            $this->getAgentSignalSource(), $request->acceptKey, $answer, $request->membershipGeneration, $request->groupOperationId,
            acceptedGroup: $request->group,
        );
    }

    /**
     * @param CommandRequestDTO $data Request with no arguments
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleCountryNamesSeedCommand(CommandRequestDTO $data): void
    {
        try {
            if ($data->payload !== []) {
                throw new ValidationException('The country names fixture command takes no arguments.');
            }
            $this->seedCountryNamesFixture();
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId));
    }

    /**
     * @throws ValidationException When a fixture address is occupied or a required country is missing
     * @throws HilosException When ownership or persistence refuses the fixture
     */
    private function seedCountryNamesFixture(): void
    {
        if (isset(Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE])
            || isset(Hilos::$db->languages[self::COUNTRY_NAMES_WRITING_CODE])) {
            throw new ValidationException('The country names fixture already exists. Clear it before seeding again.');
        }

        Database::transactionStart();
        try {
            $country = Hilos::$db->countries->actions->create(
                self::COUNTRY_NAMES_TARGET_CODE,
                self::COUNTRY_NAMES_CURRENCY_SYMBOL,
                self::COUNTRY_NAMES_CURRENCY_CODE,
            );
            $language = Hilos::$db->languages->actions->create(
                self::COUNTRY_NAMES_WRITING_CODE,
                self::COUNTRY_NAMES_WRITING_MARKER,
                false,
            );
            Hilos::$db->countryNames->actions->createManual($country, $language, null, 'Fixture base');
            foreach (self::COUNTRY_NAMES_CORRECTIONS as $countryCode => $correction) {
                $localeCountry = Hilos::$db->countries[$countryCode]
                    ?? throw new ValidationException('Missing fixture country: ' . $countryCode);
                $locale = Hilos::$db->locales->actions->create($language, $localeCountry, LocaleTemplates::firsts());
                Hilos::$db->countryNames->actions->createManual($country, $language, $locale, $correction);
            }
            Hilos::$db->locales->actions->create(
                $language,
                Hilos::$db->countries[self::COUNTRY_NAMES_ADD_LOCALE_COUNTRY]
                    ?? throw new ValidationException('Missing fixture country: ' . self::COUNTRY_NAMES_ADD_LOCALE_COUNTRY),
                LocaleTemplates::firsts(),
            );
            Database::transactionCommit();
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            throw $failure;
        }
    }

    /**
     * Checks both markers before writing and resumes cleanup through the ordinary item guards.
     * No outer transaction encloses the base name's own cascade.
     *
     * @param CommandRequestDTO $data Request with no arguments
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleCountryNamesClearCommand(CommandRequestDTO $data): void
    {
        try {
            if ($data->payload !== []) {
                throw new ValidationException('The country names fixture command takes no arguments.');
            }
            $this->assertCountryNamesFixtureMarkers();
            if (isset(Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE])
                && isset(Hilos::$db->languages[self::COUNTRY_NAMES_ADD_LANGUAGE])) {
                Hilos::$db->countryNames->findBase(
                    Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE]->id,
                    Hilos::$db->languages[self::COUNTRY_NAMES_ADD_LANGUAGE]->id,
                )?->actions->delete();
            }
            if (isset(Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE])
                && isset(Hilos::$db->languages[self::COUNTRY_NAMES_WRITING_CODE])) {
                Hilos::$db->countryNames->findBase(
                    Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE]->id,
                    Hilos::$db->languages[self::COUNTRY_NAMES_WRITING_CODE]->id,
                )?->actions->delete();
            }
            foreach ([...array_keys(self::COUNTRY_NAMES_CORRECTIONS), self::COUNTRY_NAMES_ADD_LOCALE_COUNTRY] as $countryCode) {
                if (isset(Hilos::$db->locales[self::COUNTRY_NAMES_WRITING_CODE . '-' . strtoupper($countryCode)])) {
                    Hilos::$db->locales[self::COUNTRY_NAMES_WRITING_CODE . '-' . strtoupper($countryCode)]->actions->delete();
                }
            }
            if (isset(Hilos::$db->languages[self::COUNTRY_NAMES_WRITING_CODE])) {
                Hilos::$db->languages[self::COUNTRY_NAMES_WRITING_CODE]->actions->delete();
            }
            if (isset(Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE])) {
                Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE]->actions->delete();
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId));
    }

    /**
     * @throws ValidationException When another row occupies either fixture code
     * @throws HilosException When the marker lookup fails
     */
    private function assertCountryNamesFixtureMarkers(): void
    {
        if (isset(Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE])
            && (Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE]->currencySymbol !== self::COUNTRY_NAMES_CURRENCY_SYMBOL
                || Hilos::$db->countries[self::COUNTRY_NAMES_TARGET_CODE]->currencyCode !== self::COUNTRY_NAMES_CURRENCY_CODE)) {
            throw new ValidationException('Country qj is not the country names fixture.');
        }
        if (isset(Hilos::$db->languages[self::COUNTRY_NAMES_WRITING_CODE])
            && (Hilos::$db->languages[self::COUNTRY_NAMES_WRITING_CODE]->nativeName !== self::COUNTRY_NAMES_WRITING_MARKER
                || Hilos::$db->languages[self::COUNTRY_NAMES_WRITING_CODE]->rtl)) {
            throw new ValidationException('Language qk is not the country names fixture.');
        }
    }

    /**
     * @param CommandRequestDTO $data Request with no arguments
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleLanguageNamesSeedCommand(CommandRequestDTO $data): void
    {
        try {
            if ($data->payload !== []) {
                throw new ValidationException('The language names fixture command takes no arguments.');
            }
            $this->seedLanguageNamesFixture();
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId));
    }

    /**
     * Every row is created together; repeat setup requires explicit cleanup first.
     *
     * @throws ValidationException When a fixture address is occupied or a required country is missing
     * @throws HilosException When ownership, persistence or rollback fails
     */
    private function seedLanguageNamesFixture(): void
    {
        $this->assertLanguageNamesFixtureMarkers();
        foreach (array_keys(self::LANGUAGE_NAMES_MARKERS) as $code) {
            if (isset(Hilos::$db->languages[$code])) {
                throw new ValidationException('The language names fixture already exists. Clear it before seeding again.');
            }
        }

        Database::transactionStart();
        try {
            $language = Hilos::$db->languages->actions->create(
                self::LANGUAGE_NAMES_TARGET_CODE,
                self::LANGUAGE_NAMES_MARKERS[self::LANGUAGE_NAMES_TARGET_CODE],
                false,
            );
            $inLanguage = Hilos::$db->languages->actions->create(
                self::LANGUAGE_NAMES_WRITING_CODE,
                self::LANGUAGE_NAMES_MARKERS[self::LANGUAGE_NAMES_WRITING_CODE],
                false,
            );
            Hilos::$db->languageNames->actions->createManual($language, $inLanguage, null, 'Fixture base');
            foreach (self::LANGUAGE_NAMES_CORRECTIONS as $countryCode => $correction) {
                $country = Hilos::$db->countries[$countryCode]
                    ?? throw new ValidationException('Missing fixture country: ' . $countryCode);
                $locale = Hilos::$db->locales->actions->create($inLanguage, $country, LocaleTemplates::firsts());
                Hilos::$db->languageNames->actions->createManual($language, $inLanguage, $locale, $correction);
            }
            Hilos::$db->locales->actions->create(
                $language,
                Hilos::$db->countries[self::LANGUAGE_NAMES_REVERSE_COUNTRY_CODE]
                    ?? throw new ValidationException('Missing fixture country: ' . self::LANGUAGE_NAMES_REVERSE_COUNTRY_CODE),
                LocaleTemplates::firsts(),
            );
            Database::transactionCommit();
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            throw $failure;
        }
    }

    /**
     * Cleanup is resumable and opens no transaction around the base name's own cascade.
     * Both markers are checked before the first write; only fixed fixture coordinates are touched.
     *
     * @param CommandRequestDTO $data Request with no arguments
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleLanguageNamesClearCommand(CommandRequestDTO $data): void
    {
        try {
            if ($data->payload !== []) {
                throw new ValidationException('The language names fixture command takes no arguments.');
            }
            $this->assertLanguageNamesFixtureMarkers();
            if (isset(Hilos::$db->languages[self::LANGUAGE_NAMES_TARGET_CODE])
                && isset(Hilos::$db->languages[self::LANGUAGE_NAMES_WRITING_CODE])) {
                $language = Hilos::$db->languages[self::LANGUAGE_NAMES_TARGET_CODE];
                $inLanguage = Hilos::$db->languages[self::LANGUAGE_NAMES_WRITING_CODE];
                Hilos::$db->languageNames->findBase($language->id, $inLanguage->id)?->actions->delete();
                Hilos::$db->languageNames->findBase($inLanguage->id, $language->id)?->actions->delete();
            }
            foreach (array_keys(self::LANGUAGE_NAMES_CORRECTIONS) as $countryCode) {
                $localeCode = self::LANGUAGE_NAMES_WRITING_CODE . '-' . strtoupper($countryCode);
                if (isset(Hilos::$db->locales[$localeCode])) {
                    Hilos::$db->locales[$localeCode]->actions->switchOff();
                }
                if (isset(Hilos::$db->locales[$localeCode])) {
                    Hilos::$db->locales[$localeCode]->actions->delete();
                }
            }
            $reverseLocaleCode = self::LANGUAGE_NAMES_TARGET_CODE . '-' . strtoupper(self::LANGUAGE_NAMES_REVERSE_COUNTRY_CODE);
            if (isset(Hilos::$db->locales[$reverseLocaleCode])) {
                Hilos::$db->locales[$reverseLocaleCode]->actions->switchOff();
            }
            if (isset(Hilos::$db->locales[$reverseLocaleCode])) {
                Hilos::$db->locales[$reverseLocaleCode]->actions->delete();
            }
            foreach (array_keys(self::LANGUAGE_NAMES_MARKERS) as $code) {
                if (isset(Hilos::$db->languages[$code])) {
                    Hilos::$db->languages[$code]->actions->delete();
                }
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId));
    }

    /**
     * @throws ValidationException When another row occupies either fixture code
     * @throws HilosException When the marker lookup fails
     */
    private function assertLanguageNamesFixtureMarkers(): void
    {
        foreach (self::LANGUAGE_NAMES_MARKERS as $code => $marker) {
            if (isset(Hilos::$db->languages[$code]) && Hilos::$db->languages[$code]->nativeName !== $marker) {
                throw new ValidationException("Language '{$code}' is not the language names fixture.");
            }
        }
    }

    /**
     * @param CommandRequestDTO $data Request to create one language fixture
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleLanguageCreateCommand(CommandRequestDTO $data): void
    {
        try {
            $dto = I18nTestLanguageCreateDTO::fromArray($data->payload);
            Database::transactionStart();
            try {
                $language = $this->createLanguageFixture($dto);
                Database::transactionCommit();
            } catch (Throwable $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, $this->fixtureRow($language->id, $language->code, $language->enabled)));
    }

    /**
     * @param CommandRequestDTO $data Request to create one country fixture
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleCountryCreateCommand(CommandRequestDTO $data): void
    {
        try {
            $dto = I18nTestCountryCreateDTO::fromArray($data->payload);
            Database::transactionStart();
            try {
                $country = $this->createCountryFixture($dto);
                Database::transactionCommit();
            } catch (Throwable $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, $this->fixtureRow($country->id, $country->code, $country->enabled)));
    }

    /**
     * @param CommandRequestDTO $data Request to create one locale fixture
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleLocaleCreateCommand(CommandRequestDTO $data): void
    {
        try {
            $dto = I18nTestLocaleCreateDTO::fromArray($data->payload);
            Database::transactionStart();
            try {
                if (!isset(Hilos::$db->languages[$dto->languageId])) {
                    throw new ValidationException('Locale language does not exist');
                }
                if ($dto->countryId !== null && !isset(Hilos::$db->countries[$dto->countryId])) {
                    throw new ValidationException('Locale country does not exist');
                }
                $locale = $this->createLocaleFixture(
                    Hilos::$db->languages[$dto->languageId],
                    $dto->countryId === null ? null : Hilos::$db->countries[$dto->countryId],
                    $dto->enabled,
                );
                Database::transactionCommit();
            } catch (Throwable $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, $this->fixtureRow($locale->id, $locale->code, $locale->enabled)));
    }

    /**
     * @param CommandRequestDTO $data Request with exactly one code string
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleFixtureClearCommand(CommandRequestDTO $data): void
    {
        try {
            $code = $data->payload[I18nTestCommandConstants::FIELD_CODE] ?? null;
            $pattern = $data->command === CliCommands::I18N_TEST_LOCALE_CLEAR ? self::LOCALE_CODE_PATTERN : '/^[a-z]{2}$/D';
            if (count($data->payload) !== 1 || !is_string($code) || preg_match($pattern, $code) !== 1) {
                throw new ValidationException('The fixture clear command requires exactly one valid code string.');
            }
            $this->clearFixture($data->command, $code);
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_CODE => $code,
        ]));
    }

    /**
     * Checks the whole example before its first write, then writes it in one transaction: a refusal
     * at any step leaves the tables as they were before the command.
     *
     * @param CommandRequestDTO $data Request carrying the example installation
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleExampleInstallCommand(CommandRequestDTO $data): void
    {
        try {
            $dto = I18nTestExampleInstallDTO::fromArray($data->payload);
            $this->checkExampleInstall($dto);
            Database::transactionStart();
            try {
                $installed = $this->installExample($dto);
                Database::transactionCommit();
            } catch (Throwable $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, $installed));
    }

    /**
     * Clears locales, then countries, then languages, each through the clear of its single command;
     * every address is checked before the first removal, and an absent one is skipped.
     *
     * @param CommandRequestDTO $data Request carrying the codes the install replied
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleExampleClearCommand(CommandRequestDTO $data): void
    {
        try {
            $dto = I18nTestExampleClearDTO::fromArray($data->payload);
            $addresses = [
                CliCommands::I18N_TEST_LOCALE_CLEAR => $dto->locales,
                CliCommands::I18N_TEST_COUNTRY_CLEAR => $dto->countries,
                CliCommands::I18N_TEST_LANGUAGE_CLEAR => $dto->languages,
            ];
            foreach ($addresses as $command => $codes) {
                foreach ($codes as $code) {
                    $this->refuseProtectedFixtureClear($command, $code);
                }
            }
            foreach ($addresses as $command => $codes) {
                foreach ($codes as $code) {
                    $this->clearFixture($command, $code);
                }
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, $dto->toArray()));
    }

    /**
     * Refuses an example the library cannot install whole, before its first write: an occupied
     * address of a language, an own country or a manual locale; a locale whose language or country
     * neither exists nor comes with the example; a reserved address test cleanup may not take; a
     * locale switched on from the built-in catalog that the catalog does not have.
     *
     * @param I18nTestExampleInstallDTO $dto Example installation
     * @throws ValidationException When an address is occupied, missing or protected
     * @throws HilosException When the environment or a collection cannot be read
     */
    private function checkExampleInstall(I18nTestExampleInstallDTO $dto): void
    {
        $languages = [];
        foreach ($dto->languages as $language) {
            if (isset(Hilos::$db->languages[$language->code])) {
                throw new ValidationException("Language '{$language->code}' already exists.");
            }
            $languages[$language->code] = true;
        }
        $countries = [];
        foreach ($dto->countries as $row) {
            if (!$row->own) {
                continue;
            }
            if (isset(Hilos::$db->countries[$row->country->code])) {
                throw new ValidationException("Country '{$row->country->code}' already exists.");
            }
            $countries[$row->country->code] = true;
        }
        foreach ($dto->locales as $locale) {
            [$languageCode, $countryCode] = $this->localeAddress($locale->code);
            if (!isset($languages[$languageCode]) && !isset(Hilos::$db->languages[$languageCode])) {
                throw new ValidationException("Language '{$languageCode}' does not exist");
            }
            if ($countryCode !== null && !isset($countries[$countryCode]) && !isset(Hilos::$db->countries[$countryCode])) {
                throw new ValidationException("Country '{$countryCode}' does not exist");
            }
            if ($locale->manual) {
                if (isset(Hilos::$db->locales[$locale->code])) {
                    throw new ValidationException("Locale '{$locale->code}' already exists.");
                }
                continue;
            }
            if ($locale->reserved) {
                $this->refuseProtectedFixtureClear(CliCommands::I18N_TEST_LOCALE_CLEAR, $locale->code);
            }
            $this->requireCatalogLocale($locale->code, $countryCode);
        }
    }

    /**
     * Writes a checked example within the caller's transaction, in the order of the request:
     * languages, own countries, then locales - a manual one created as test:i18n:locale:create does,
     * a reserved one cleared as test:i18n:locale:clear does, and an enabled one switched on as
     * test:i18n:locale:on does.
     *
     * @param I18nTestExampleInstallDTO $dto Checked example installation
     * @return array<string, mixed> Reply: languages and own countries by code, and the codes of the locales created or switched on
     * @throws ValidationException When an address or a format template refuses the write
     * @throws HilosException When the environment, ownership or persistence refuses the write
     */
    private function installExample(I18nTestExampleInstallDTO $dto): array
    {
        $languages = [];
        foreach ($dto->languages as $request) {
            $language = $this->createLanguageFixture($request);
            $languages[$language->code] = $this->fixtureRow($language->id, $language->code, $language->enabled);
        }
        $countries = [];
        foreach ($dto->countries as $row) {
            if (!$row->own) {
                continue;
            }
            $country = $this->createCountryFixture($row->country);
            $countries[$country->code] = $this->fixtureRow($country->id, $country->code, $country->enabled);
        }
        $locales = [];
        foreach ($dto->locales as $request) {
            if ($request->manual) {
                [$languageCode, $countryCode] = $this->localeAddress($request->code);
                $this->createLocaleFixture(
                    Hilos::$db->languages[$languageCode],
                    $countryCode === null ? null : Hilos::$db->countries[$countryCode],
                    $request->enabled,
                );
                $locales[] = $request->code;
                continue;
            }
            if ($request->reserved && isset(Hilos::$db->locales[$request->code])) {
                $this->clearLocaleInTransaction(Hilos::$db->locales[$request->code]->id);
            }
            if ($request->enabled) {
                $this->switchOnCatalogLocale($request->code);
                $locales[] = $request->code;
            }
        }

        return [
            I18nTestCommandConstants::FIELD_LANGUAGES => $languages,
            I18nTestCommandConstants::FIELD_COUNTRIES => $countries,
            I18nTestCommandConstants::FIELD_LOCALES => $locales,
        ];
    }

    /**
     * @param int $id Primary id of the fixture row
     * @param string $code Its address
     * @param bool $enabled Its switch
     * @return array<string, int|string|bool> Reply row of a created fixture
     */
    private function fixtureRow(int $id, string $code, bool $enabled): array
    {
        return [
            I18nTestCommandConstants::FIELD_ID => $id,
            I18nTestCommandConstants::FIELD_CODE => $code,
            I18nTestCommandConstants::FIELD_ENABLED => $enabled,
        ];
    }

    /**
     * Creates a language fixture within the caller's transaction.
     *
     * @param I18nTestLanguageCreateDTO $dto Language to create
     * @return Language Created language, switched on when the request asks
     * @throws ValidationException When the code exists or the language or catalog names are invalid
     * @throws HilosException When ownership or persistence refuses the write
     */
    private function createLanguageFixture(I18nTestLanguageCreateDTO $dto): Language
    {
        $language = Hilos::$db->languages->actions->createWithCatalogNames($dto->code, $dto->nativeName, $dto->rtl);
        if ($dto->enabled) {
            $language->actions->switchOn();
        }

        return $language;
    }

    /**
     * Creates a country fixture within the caller's transaction.
     *
     * @param I18nTestCountryCreateDTO $dto Country to create
     * @return Country Created country, switched on when the request asks
     * @throws ValidationException When the code or currency is malformed, or the code exists
     * @throws HilosException When ownership or persistence refuses the write
     */
    private function createCountryFixture(I18nTestCountryCreateDTO $dto): Country
    {
        $country = Hilos::$db->countries->actions->create($dto->code, $dto->currencySymbol, $dto->currencyCode);
        if ($dto->enabled) {
            $country->actions->switchOn();
        }

        return $country;
    }

    /**
     * Creates a locale fixture within the caller's transaction, with the catalog's formats when the
     * built-in catalog has its code and the first template of every format otherwise.
     *
     * @param Language $language Locale's language
     * @param ?Country $country Its country, or null for a countryless locale
     * @param bool $enabled Whether to switch the locale on
     * @return Locale Created locale
     * @throws ValidationException When the pair exists or a format is not a known template
     * @throws HilosException When ownership or persistence refuses the write
     */
    private function createLocaleFixture(Language $language, ?Country $country, bool $enabled): Locale
    {
        $definition = BuiltInI18nCatalog::locale($this->localeCode($language, $country));
        $locale = Hilos::$db->locales->actions->create(
            $language,
            $country,
            $definition === null ? LocaleTemplates::firsts() : LocaleFormats::ofCatalog($definition),
        );
        if ($enabled) {
            $locale->actions->switchOn();
        }

        return $locale;
    }

    /**
     * Removes the fixture at an address with every row that depends on it; an absent address is
     * left as it is.
     *
     * @param string $command Language, country or locale fixture clear command naming the table
     * @param string $code Address in that table
     * @throws ValidationException When the address is the default language or locale or a built-in country
     * @throws HilosException When the environment, lookup, ownership or a guarded action refuses cleanup
     */
    private function clearFixture(string $command, string $code): void
    {
        $this->refuseProtectedFixtureClear($command, $code);
        switch ($command) {
            case CliCommands::I18N_TEST_LANGUAGE_CLEAR:
                if (isset(Hilos::$db->languages[$code])) {
                    $this->clearLanguageFixture(Hilos::$db->languages[$code]->id);
                }
                break;
            case CliCommands::I18N_TEST_COUNTRY_CLEAR:
                if (isset(Hilos::$db->countries[$code])) {
                    $this->clearCountryFixture(Hilos::$db->countries[$code]->id);
                }
                break;
            case CliCommands::I18N_TEST_LOCALE_CLEAR:
                if (isset(Hilos::$db->locales[$code])) {
                    $this->clearLocaleFixture(Hilos::$db->locales[$code]->id);
                }
                break;
        }
    }

    /**
     * @param string $command Language, country or locale fixture clear command naming the table
     * @param string $code Address in that table
     * @throws ValidationException When the address is the default language or locale or a built-in country
     * @throws HilosException When the default language cannot be read from the environment
     */
    private function refuseProtectedFixtureClear(string $command, string $code): void
    {
        switch ($command) {
            case CliCommands::I18N_TEST_LANGUAGE_CLEAR:
                if ($code === DefaultLanguage::code()) {
                    throw new ValidationException('The default language cannot be removed by test cleanup.');
                }
                break;
            case CliCommands::I18N_TEST_COUNTRY_CLEAR:
                if (BuiltInI18nCatalog::country($code) !== null) {
                    throw new ValidationException('A built-in country cannot be removed by test cleanup.');
                }
                break;
            case CliCommands::I18N_TEST_LOCALE_CLEAR:
                if ($code === DefaultLanguage::code()) {
                    throw new ValidationException('The default locale cannot be removed by test cleanup.');
                }
                break;
        }
    }

    /**
     * Captures the dependent set before its base-name cascades change membership.
     * Each base and the language keep their own transaction; the graph has no outer one.
     *
     * @param int $languageId Captured fixture language primary id
     * @throws HilosException When lookup, ownership or a guarded action refuses cleanup
     */
    private function clearLanguageFixture(int $languageId): void
    {
        $languageNames = Hilos::$db->languageNames->filter(
            static fn (LanguageName $name): bool => $name->languageId === $languageId || $name->inLanguageId === $languageId,
        );
        foreach ($languageNames as $name) {
            if (isset(Hilos::$db->languageNames[$name->id])) {
                Hilos::$db->languageNames[$name->id]->actions->delete();
            }
        }
        $countryNames = Hilos::$db->countryNames->filter(static fn (CountryName $name): bool => $name->languageId === $languageId);
        foreach ($countryNames as $name) {
            if (isset(Hilos::$db->countryNames[$name->id])) {
                Hilos::$db->countryNames[$name->id]->actions->delete();
            }
        }
        $locales = Hilos::$db->locales->filter(static fn (Locale $locale): bool => $locale->languageId === $languageId);
        foreach ($locales as $locale) {
            $this->clearLocaleFixture($locale->id);
        }
        if (Hilos::$db->languages[$languageId]->enabled) {
            Hilos::$db->languages[$languageId]->actions->switchOff();
        }
        Hilos::$db->languages[$languageId]->actions->delete();
    }

    /**
     * Captures names before base cascades and locales before removing the country.
     *
     * @param int $countryId Captured fixture country primary id
     * @throws HilosException When lookup, ownership or a guarded action refuses cleanup
     */
    private function clearCountryFixture(int $countryId): void
    {
        $names = Hilos::$db->countryNames->filter(static fn (CountryName $name): bool => $name->countryId === $countryId);
        foreach ($names as $name) {
            if (isset(Hilos::$db->countryNames[$name->id])) {
                Hilos::$db->countryNames[$name->id]->actions->delete();
            }
        }
        $locales = Hilos::$db->locales->filter(static fn (Locale $locale): bool => $locale->countryId === $countryId);
        foreach ($locales as $locale) {
            $this->clearLocaleFixture($locale->id);
        }
        if (Hilos::$db->countries[$countryId]->enabled) {
            Hilos::$db->countries[$countryId]->actions->switchOff();
        }
        Hilos::$db->countries[$countryId]->actions->delete();
    }

    /**
     * Removes a locale with its name overrides in one transaction of its own.
     *
     * @param int $localeId Captured fixture locale primary id
     * @throws HilosException When lookup, ownership, a guarded action or the transaction refuses cleanup
     */
    private function clearLocaleFixture(int $localeId): void
    {
        Database::transactionStart();
        try {
            $this->clearLocaleInTransaction($localeId);
            Database::transactionCommit();
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            throw $failure;
        }
    }

    /**
     * Joins the caller's open transaction. Only a matching country default is cleared, and the
     * country's switch is restored around it.
     *
     * @param int $localeId Captured fixture locale primary id
     * @throws HilosException When lookup, ownership or a guarded action refuses cleanup
     */
    private function clearLocaleInTransaction(int $localeId): void
    {
        foreach (Hilos::$db->languageNames->forLocaleId($localeId) as $name) {
            Hilos::$db->languageNames[$name->id]->actions->delete();
        }
        foreach (Hilos::$db->countryNames->forLocaleId($localeId) as $name) {
            Hilos::$db->countryNames[$name->id]->actions->delete();
        }
        $countryId = Hilos::$db->locales[$localeId]->countryId;
        if ($countryId !== null && Hilos::$db->countries[$countryId]->defaultLocaleId === $localeId) {
            $enabled = Hilos::$db->countries[$countryId]->enabled;
            if ($enabled) {
                Hilos::$db->countries[$countryId]->actions->switchOff();
            }
            Hilos::$db->countries[$countryId]->actions->update(
                Hilos::$db->countries[$countryId]->currencySymbol,
                Hilos::$db->countries[$countryId]->currencyCode,
                null,
            );
            if ($enabled) {
                Hilos::$db->countries[$countryId]->actions->switchOn();
            }
        }
        if (Hilos::$db->locales[$localeId]->enabled) {
            Hilos::$db->locales[$localeId]->actions->switchOff();
        }
        Hilos::$db->locales[$localeId]->actions->delete();
    }

    /**
     * @param CommandRequestDTO $data Request carrying a built-in language code
     * @throws HilosException When the command reply cannot be sent
     */
    private function handleLanguageOnCommand(CommandRequestDTO $data): void
    {
        $code = $data->payload[I18nTestCommandConstants::FIELD_CODE] ?? null;
        if (!is_string($code)) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Language code must be a string'));

            return;
        }
        $definition = BuiltInI18nCatalog::language($code);
        if ($definition === null) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                "Unknown built-in language code '{$code}'",
            ));

            return;
        }

        try {
            Database::transactionStart();
            $language = Hilos::$db->languages[$definition->code]
                ?? Hilos::$db->languages->actions->createWithCatalogNames($definition->code, $definition->nativeName, $definition->rtl);
            $language->actions->switchOn();
            Database::transactionCommit();
        } catch (WiringRefusal $refusal) {
            Database::transactionRollback();
            throw $refusal;
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_CODE => $definition->code,
            I18nTestCommandConstants::FIELD_ENABLED => true,
        ]));
    }

    /**
     * @param CommandRequestDTO $data Request carrying a built-in language code
     * @throws HilosException When the command reply cannot be sent
     */
    private function handleLanguageOffCommand(CommandRequestDTO $data): void
    {
        $code = $data->payload[I18nTestCommandConstants::FIELD_CODE] ?? null;
        if (!is_string($code)) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Language code must be a string'));
            return;
        }
        $definition = BuiltInI18nCatalog::language($code);
        if ($definition === null) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown built-in language code '{$code}'"));
            return;
        }

        try {
            Database::transactionStart();
            $language = Hilos::$db->languages[$definition->code]
                ?? Hilos::$db->languages->actions->createWithCatalogNames($definition->code, $definition->nativeName, $definition->rtl);
            $language->actions->switchOff();
            Database::transactionCommit();
        } catch (WiringRefusal $refusal) {
            Database::transactionRollback();
            throw $refusal;
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));
            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_CODE => $definition->code,
            I18nTestCommandConstants::FIELD_ENABLED => false,
        ]));
    }

    /**
     * The item action removes the fixture and its unlocked base language and country names in its own transaction.
     * An absent fixture is already clean, so teardown may follow a failed setup too.
     *
     * @param CommandRequestDTO $data Request carrying a built-in language code
     * @throws HilosException When wiring refuses the read or the command reply cannot be sent
     */
    private function handleLanguageDeleteCommand(CommandRequestDTO $data): void
    {
        $code = $data->payload[I18nTestCommandConstants::FIELD_CODE] ?? null;
        if (!is_string($code) || BuiltInI18nCatalog::language($code) === null) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'A built-in language code is required'));

            return;
        }

        try {
            if (isset(Hilos::$db->languages[$code])) {
                Hilos::$db->languages[$code]->actions->delete();
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_CODE => $code,
        ]));
    }

    /**
     * Cleanup is limited to a non-default built-in countryless locale; an absent fixture is clean.
     *
     * @param CommandRequestDTO $data Request carrying the fixture's locale code
     * @throws HilosException When wiring refuses the read or the command reply cannot be sent
     */
    private function handleLocaleDeleteCommand(CommandRequestDTO $data): void
    {
        $code = $data->payload[I18nTestCommandConstants::FIELD_CODE] ?? null;
        if (!is_string($code) || preg_match('/^[a-z]{2}$/D', $code) !== 1 || BuiltInI18nCatalog::locale($code) === null) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'A built-in countryless locale code is required'));

            return;
        }

        try {
            if ($code === DefaultLanguage::code()) {
                $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'The default locale cannot be removed by test cleanup'));

                return;
            }
            Database::transactionStart();
            if (isset(Hilos::$db->locales[$code])) {
                Hilos::$db->locales[$code]->actions->switchOff();
            }
            if (isset(Hilos::$db->locales[$code])) {
                Hilos::$db->locales[$code]->actions->delete();
            }
            Database::transactionCommit();
        } catch (WiringRefusal $refusal) {
            Database::transactionRollback();
            throw $refusal;
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_CODE => $code,
        ]));
    }

    /**
     * @param CommandRequestDTO $data Request carrying a locale code (language or language-COUNTRY pair)
     * @throws HilosException When wiring refuses access or the reply cannot be sent
     */
    private function handleLocaleOnCommand(CommandRequestDTO $data): void
    {
        $code = $data->payload[I18nTestCommandConstants::FIELD_CODE] ?? null;
        if (!is_string($code)) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Locale code must be a string'));

            return;
        }

        try {
            Database::transactionStart();
            try {
                $this->switchOnCatalogLocale($code);
                Database::transactionCommit();
            } catch (Throwable $failure) {
                Database::transactionRollbackSilent();
                throw $failure;
            }
        } catch (WiringRefusal $refusal) {
            throw $refusal;
        } catch (Throwable $failure) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_CODE => $code,
            I18nTestCommandConstants::FIELD_ENABLED => true,
        ]));
    }

    /**
     * Switches the built-in catalog's locale at a code on within the caller's transaction, creating
     * it when absent; its language and country must already exist.
     *
     * @param string $code Locale code: a language code or a language-COUNTRY pair
     * @throws ValidationException When the code is malformed, its language or country is absent, or the catalog lacks it
     * @throws HilosException When ownership, database or collection refuses creation or activation
     */
    private function switchOnCatalogLocale(string $code): void
    {
        [$languageCode, $countryCode] = $this->localeAddress($code);
        if (!isset(Hilos::$db->languages[$languageCode])) {
            throw new ValidationException("Language '{$languageCode}' does not exist");
        }
        if ($countryCode !== null && !isset(Hilos::$db->countries[$countryCode])) {
            throw new ValidationException("Country '{$countryCode}' does not exist");
        }
        $this->requireCatalogLocale($code, $countryCode);
        $this->switchOnCatalogCountrylessLocale(
            Hilos::$db->languages[$languageCode],
            $countryCode === null ? null : Hilos::$db->countries[$countryCode],
        );
    }

    /**
     * @param string $code Locale code
     * @return array{string, ?string} Its language code, and its country code in lower case or null for a countryless locale
     * @throws ValidationException When the code is neither a language code nor a language-COUNTRY pair
     */
    private function localeAddress(string $code): array
    {
        if (preg_match(self::LOCALE_CODE_PATTERN, $code) !== 1) {
            throw new ValidationException("Locale code '{$code}' must be a language code or a language-COUNTRY pair");
        }
        $parts = explode('-', $code, 2);

        return [$parts[0], isset($parts[1]) ? strtolower($parts[1]) : null];
    }

    /**
     * @param Language $language Locale's language
     * @param ?Country $country Its country, or null for a countryless locale
     * @return string The locale's code
     */
    private function localeCode(Language $language, ?Country $country): string
    {
        return $country === null ? $language->code : $language->code . '-' . strtoupper($country->code);
    }

    /**
     * @param string $code Locale code
     * @param ?string $countryCode Its country code, or null for a countryless locale
     * @throws ValidationException When the built-in catalog has no locale at the code
     */
    private function requireCatalogLocale(string $code, ?string $countryCode): void
    {
        if (BuiltInI18nCatalog::locale($code) !== null) {
            return;
        }

        throw new ValidationException($countryCode === null
            ? "The built-in catalog has no locale without a country for '{$code}'"
            : "The built-in catalog has no locale '{$code}'");
    }

    /**
     * @param CommandRequestDTO $data Request carrying a built-in country code
     * @throws HilosException When the command reply cannot be sent
     */
    private function handleCountryOnCommand(CommandRequestDTO $data): void
    {
        $this->switchBuiltInCountry($data, true);
    }

    /**
     * @param CommandRequestDTO $data Request carrying a built-in country code
     * @throws HilosException When the command reply cannot be sent
     */
    private function handleCountryOffCommand(CommandRequestDTO $data): void
    {
        $this->switchBuiltInCountry($data, false);
    }

    /**
     * @param CommandRequestDTO $data Request carrying a built-in country code
     * @param bool $enabled Target enabled state
     * @throws HilosException When the command reply cannot be sent
     */
    private function switchBuiltInCountry(CommandRequestDTO $data, bool $enabled): void
    {
        $code = $data->payload[I18nTestCommandConstants::FIELD_CODE] ?? null;
        if (!is_string($code)) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'Country code must be a string'));

            return;
        }
        $definition = BuiltInI18nCatalog::country($code);
        if ($definition === null) {
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown built-in country code '{$code}'"));

            return;
        }

        try {
            Database::transactionStart();
            $country = Hilos::$db->countries[$definition->code]
                ?? Hilos::$db->countries->actions->create(
                    $definition->code,
                    $definition->currencySymbol,
                    $definition->currencyCode,
                );
            if ($enabled) {
                $country->actions->switchOn();
            } else {
                $country->actions->switchOff();
            }
            Database::transactionCommit();
        } catch (WiringRefusal $refusal) {
            Database::transactionRollback();
            throw $refusal;
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_CODE => $definition->code,
            I18nTestCommandConstants::FIELD_ENABLED => $enabled,
        ]));
    }

    /**
     * Sets one country's switch and default locale, the country step of a stand (HIL-2311).
     *
     * previous is what cleanup sends back through this same call to restore what it found.
     * Cleanup does not delete a built-in country: test:i18n:country:clear refuses with
     * "A built-in country cannot be removed by test cleanup.", so this call puts it back.
     *
     * @param CommandRequestDTO $data Request with a country code, an enabled flag and a default locale or null
     * @throws HilosException When the command reply cannot be sent
     */
    private function handleCountrySetCommand(CommandRequestDTO $data): void
    {
        $payload = $data->payload;
        $code = $payload[I18nTestCommandConstants::FIELD_CODE] ?? null;
        $enabled = $payload[I18nTestCommandConstants::FIELD_ENABLED] ?? null;
        $defaultLocale = array_key_exists(I18nTestCommandConstants::FIELD_DEFAULT_LOCALE, $payload)
            ? $payload[I18nTestCommandConstants::FIELD_DEFAULT_LOCALE]
            : false;
        $localeAccepted = $defaultLocale === null
            || (is_string($defaultLocale) && preg_match('/^[a-z]{2}-[A-Z]{2}$/D', $defaultLocale) === 1);
        if (
            count($payload) !== 3
            || !array_key_exists(I18nTestCommandConstants::FIELD_CODE, $payload)
            || !array_key_exists(I18nTestCommandConstants::FIELD_ENABLED, $payload)
            || !array_key_exists(I18nTestCommandConstants::FIELD_DEFAULT_LOCALE, $payload)
            || !is_string($code)
            || preg_match('/^[a-z]{2}$/D', $code) !== 1
            || !is_bool($enabled)
            || !$localeAccepted
        ) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'The country set command requires a country code, an enabled flag and a default locale code or null',
            ));

            return;
        }

        try {
            if (!isset(Hilos::$db->countries[$code])) {
                $this->replyToCommand(CommandReplyDTO::error(
                    $data->correlationId,
                    "Country '{$code}' does not exist",
                ));

                return;
            }
            if ($defaultLocale !== null && !isset(Hilos::$db->locales[$defaultLocale])) {
                $this->replyToCommand(CommandReplyDTO::error(
                    $data->correlationId,
                    "Locale '{$defaultLocale}' does not exist",
                ));

                return;
            }

            Database::transactionStart();
            $previousEnabled = Hilos::$db->countries[$code]->enabled;
            $previousDefaultLocale = Hilos::$db->countries[$code]->defaultLocale?->code;
            if ($previousEnabled) {
                Hilos::$db->countries[$code]->actions->switchOff();
            }
            Hilos::$db->countries[$code]->actions->update(
                Hilos::$db->countries[$code]->currencySymbol,
                Hilos::$db->countries[$code]->currencyCode,
                $defaultLocale === null ? null : Hilos::$db->locales[$defaultLocale]->id,
            );
            if ($enabled) {
                Hilos::$db->countries[$code]->actions->switchOn();
            }
            Database::transactionCommit();
        } catch (WiringRefusal $refusal) {
            Database::transactionRollback();
            throw $refusal;
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            $this->replyToCommand(CommandReplyDTO::error($data->correlationId, $failure->getMessage()));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, [
            I18nTestCommandConstants::FIELD_CODE => $code,
            I18nTestCommandConstants::FIELD_ENABLED => $enabled,
            I18nTestCommandConstants::FIELD_DEFAULT_LOCALE => $defaultLocale,
            I18nTestCommandConstants::FIELD_PREVIOUS => [
                I18nTestCommandConstants::FIELD_ENABLED => $previousEnabled,
                I18nTestCommandConstants::FIELD_DEFAULT_LOCALE => $previousDefaultLocale,
            ],
        ]));
    }

    /**
     * @param Language $language Language whose catalog locale may be provisioned
     * @param ?Country $country Country whose catalog locale may be provisioned, or null for countryless
     * @throws HilosException When ownership, database or collection refuses creation or activation
     * @throws ValidationException When the pair exists or a format template is unknown
     */
    private function switchOnCatalogCountrylessLocale(Language $language, ?Country $country = null): void
    {
        $code = $this->localeCode($language, $country);
        $localeDefinition = BuiltInI18nCatalog::locale($code);
        if ($localeDefinition === null) {
            return;
        }

        $locale = Hilos::$db->locales[$code]
            ?? Hilos::$db->locales->actions->create($language, $country, LocaleFormats::ofCatalog($localeDefinition));
        $locale->actions->switchOn();
    }

    /**
     * Takes the built-in catalog into the reference tables when its fingerprint differs from the
     * recorded one - a fresh installation, a new or an older framework, a restored archive - and
     * records the new fingerprint as the last step. An equal fingerprint writes nothing at all.
     * Logs the fingerprint after the reflow transaction commits successfully.
     *
     * One transaction: a failure rolls the whole reflow back with the record, so the next start
     * runs it again. The walk is over the catalog, so a row of the installation's own is never
     * reached; a row that is switched on and a name someone locked are left as they are.
     *
     * @throws LogicException When the built-in catalog cannot be fingerprinted
     * @throws HilosException When ownership, a write door or the database refuses the reflow
     */
    private function reflowIfChanged(): void
    {
        try {
            $fingerprint = BuiltInI18nCatalog::fingerprint();
        } catch (JsonException $unencodable) {
            throw new LogicException('The built-in i18n catalog cannot be fingerprinted', 0, $unencodable);
        }
        if (Hilos::$db->i18nReflows->recordedFingerprint() === $fingerprint) {
            return;
        }

        Database::transactionStart();
        try {
            Hilos::$db->countries->actions->takeFromCatalog();
            Hilos::$db->languages->actions->refreshFromCatalog();
            Hilos::$db->locales->actions->refreshFromCatalog();
            foreach (Hilos::$db->languages as $language) {
                Hilos::$db->countryNames->actions->takeAllFromCatalog($language);
            }
            Hilos::$db->i18nReflows->actions->record($fingerprint);
            Database::transactionCommit();
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent();
            throw $failure;
        }

        Logger::info("I18n catalog reflow committed: {$fingerprint}");
    }
}
