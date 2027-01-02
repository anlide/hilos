<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\InvalidCommandPayloadException;
use Hilos\Core\Agent\Hilos\AbstractHilosAnalyticsAgent;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalAgentDaemon;
use Hilos\Core\Analytics\AnalyticsSectionReader;
use Hilos\Core\Analytics\AnalyticsSettingsCatalog;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Analytics\AnalyticsWriterAgent;
use Hilos\Core\Analytics\AnalyticsWriterAgentDaemon;
use Hilos\Core\Analytics\DTO\AnalyticsSessionlessRequestCommandData;
use Hilos\Core\Analytics\DTO\AnalyticsSettingChangesCommandData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Feature\Definition\AnalyticsFeature;
use Hilos\Core\Feature\Exception\IncompleteFeatureActivationException;
use Hilos\Core\Feature\FeatureRegistry;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Hilos;
use Hilos\Legal\Deviation;
use Hilos\Legal\DeviationDirection;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSignificance;
use Hilos\Legal\StandardSetCatalog;
use Hilos\Pages\AbstractHilosAnalyticsPage;
use Hilos\Tables\Analytics\HilosAnalyticsActionsTable;
use Hilos\Tables\Analytics\HilosAnalyticsBrowserSessionsTable;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Turning analytics on requires the section, the journal and both writers,
 * and the start refuses missing journal storage or privacy declaration.
 */
final class AnalyticsActivationTest extends TestCase
{
    private const array SESSIONLESS_PROBE = [
        'probeId' => '0123456789abcdef0123456789abcdef',
        'expectedIpSha256' => '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
    ];

    protected function tearDown(): void
    {
        Hilos::$ac = null;
        Hilos::initBrowser();
        Hilos::resetBrowser();
        parent::tearDown();
    }

    public function testTheFeatureRequiresTheSectionAndTheJournal(): void
    {
        $requirements = (new AnalyticsFeature())->requirements();

        self::assertSame(
            [HilosAgentType::HILOS_ANALYTICS, HilosAgentType::HILOS_ANALYTICS_JOURNAL,
                HilosAgentType::HILOS_ANALYTICS_WRITER, HilosAgentType::HILOS_ANALYTICS_VISITS],
            $requirements->requiredAgents,
        );
        self::assertSame([AbstractHilosAnalyticsPage::class], $requirements->requiredPages);
        self::assertSame(HilosFeature::ANALYTICS, (new AnalyticsFeature())->feature());
        self::assertSame([AnalyticsSettingsCatalog::class], $requirements->requiredCatalogFragments);
        self::assertSame(
            [HilosAnalyticsActionsTable::class, HilosAnalyticsBrowserSessionsTable::class],
            $requirements->requiredTables,
        );
    }

    /** @throws IncompleteFeatureActivationException When the fixture has neither section artifact */
    public function testDeclaredAnalyticsWithoutItsSectionIsRefused(): void
    {
        $this->expectException(IncompleteFeatureActivationException::class);
        $this->expectExceptionMessage('agent ' . HilosAgentType::HILOS_ANALYTICS . ' is not registered in AGENTS');
        AnalyticsActivationHilos::validateFeatureActivation();
    }

    public function testAnalyticsRequiresTheVisitWriter(): void
    {
        $this->expectException(IncompleteFeatureActivationException::class);
        $this->expectExceptionMessage('agent hilos_analytics_visits is not registered in AGENTS');
        AnalyticsActivationHilos::validateFeatureActivation();
    }

    /** The active facade controls mounting and delivery independently of the installed schema. */
    public function testWithoutAnalyticsTheVisitCollectionsAndRoutesAreAbsentAndTheWriterIsRefused(): void
    {
        Hilos::initBrowser();
        self::assertFalse(Hilos::hasFeature(HilosFeature::ANALYTICS));
        $db = new class extends HilosDbContext {};
        $db->configure();
        $mounted = array_map(static fn (string $class): string => $class::COLLECTION_KEY, $db->getObjectCollectionClasses());
        self::assertSame([
            HilosDbContext::analyticsVisitHeads,
            HilosDbContext::analyticsVisitSnapshots,
            HilosDbContext::analyticsVisitRecords,
            HilosDbContext::analyticsVisitEvents,
            HilosDbContext::analyticsVisitAnchors,
            HilosDbContext::analyticsVisitHolds,
            HilosDbContext::analyticsVisitUserTraces,
            HilosDbContext::analyticsVisitSlices,
        ], array_keys(AnalyticsVisitsAgent::OWNS_DB));
        foreach ([HilosDbContext::analyticsVisitHolds, HilosDbContext::analyticsVisitUserTraces, HilosDbContext::analyticsVisitSlices] as $key) {
            self::assertSame([TruthSourceOperation::Add, TruthSourceOperation::Remove], AnalyticsVisitsAgent::OWNS_DB[$key]);
        }
        $required = array_merge(...array_column(new FrameworkSchemaCatalog()->selectedUnits(Hilos::class), 'tables'));
        self::assertNotContains('hilos_analytics_visit_slice', $required);
        self::assertNotContains('hilos_analytics_journal_progress', $required);
        foreach (array_keys(AnalyticsVisitsAgent::OWNS_DB) as $key) {
            self::assertNotContains($key, $mounted);
        }
        self::assertArrayNotHasKey(HilosSignalConstants::ANALYTICS_VISITS_CHANGED, Hilos::getAgentSignalRoutes());
        self::assertArrayNotHasKey(HilosSignalConstants::ANALYTICS_VISITS_RESTORE_CHECKED, Hilos::getAgentSignalRoutes());
        $this->expectException(IncompleteFeatureActivationException::class);
        $this->expectExceptionMessage('AGENTS registers hilos_analytics_visits but HilosFeature::ANALYTICS is not declared in FEATURES');
        AnalyticsVisitsOnlyHilos::validateFeatureActivation();
    }

    /** The journal agent and the writer carry the proof of a journal into its table, so neither may run without the feature. */
    public function testTheJournalAndItsWriterWithoutTheFeatureAreRefused(): void
    {
        foreach ([
            'hilos_analytics_journal' => AnalyticsJournalOnlyHilos::class,
            'hilos_analytics_writer' => AnalyticsWriterOnlyHilos::class,
        ] as $agent => $facade) {
            try {
                $facade::validateFeatureActivation();
                self::fail("Registration of {$agent} requires the Analytics feature");
            } catch (IncompleteFeatureActivationException $exception) {
                self::assertStringContainsString(
                    "AGENTS registers {$agent} but HilosFeature::ANALYTICS is not declared in FEATURES",
                    $exception->getMessage(),
                );
            }
        }
    }

    /** @throws IncompleteFeatureActivationException When an undeclared section page is registered */
    public function testSectionPageWithoutTheFeatureIsRefused(): void
    {
        $this->expectException(IncompleteFeatureActivationException::class);
        $this->expectExceptionMessage('PAGES registers ' . AnalyticsActivationPage::class
            . ' but HilosFeature::ANALYTICS is not declared in FEATURES');
        AnalyticsActivationPageOnlyHilos::validateFeatureActivation();
    }

    /** @throws IncompleteFeatureActivationException When either analytics table is registered without its feature */
    public function testSectionTablesWithoutTheFeatureAreRefused(): void
    {
        foreach ([AnalyticsActivationActionsOnlyHilos::class, AnalyticsActivationSessionsOnlyHilos::class] as $facade) {
            try {
                $facade::validateFeatureActivation();
                self::fail('Analytics table registration requires the Analytics feature');
            } catch (IncompleteFeatureActivationException $exception) {
                self::assertStringContainsString('TABLES registers', $exception->getMessage());
                self::assertStringContainsString('HilosFeature::ANALYTICS is not declared in FEATURES', $exception->getMessage());
            }
        }
    }

    public function testSectionAgentProvidesTheTypedReader(): void
    {
        $agent = new class extends AbstractHilosAnalyticsAgent {
        };

        self::assertInstanceOf(AnalyticsSectionReader::class, $agent->sectionReader());
    }

    public function testBrowserSessionProbeDeclaresItsTestOnlyCommand(): void
    {
        self::assertContains(AnalyticsCommandConstants::TEST_BROWSER_SESSION, AbstractHilosAnalyticsAgent::AGENT_COMMANDS);
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly(AnalyticsCommandConstants::TEST_BROWSER_SESSION));
    }

    public function testBrowserSessionProbeRejectsMalformedUserIdsWithoutReading(): void
    {
        foreach ([[], ['userId' => null], ['userId' => '7'], ['userId' => ''], ['userId' => 1.5],
            ['userId' => 0], ['userId' => -1], ['userId' => true], ['userId' => []]] as $payload) {
            $agent = new AnalyticsProbeValidationAgent();
            $agent->onSignalCommand(new CommandRequestDTO('probe-invalid', AnalyticsCommandConstants::TEST_BROWSER_SESSION, $payload), '', '');

            self::assertCount(1, $agent->replies);
            self::assertSame('probe-invalid', $agent->replies[0]->correlationId);
            self::assertFalse($agent->replies[0]->isOk());
            self::assertStringContainsString('positive integer userId', $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
        }
    }

    public function testBrowserSessionProbeAnswersUnknownCommandsExactlyOnce(): void
    {
        $agent = new AnalyticsProbeValidationAgent();
        $agent->onSignalCommand(new CommandRequestDTO('probe-unknown', 'analytics:no-such-command'), '', '');

        self::assertCount(1, $agent->replies);
        self::assertSame('probe-unknown', $agent->replies[0]->correlationId);
        self::assertFalse($agent->replies[0]->isOk());
        self::assertStringContainsString('Unknown command', $agent->replies[0]->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testBrowserEntryProbeAnswersOnceWithoutReadingWhenTheParsedPayloadIsMissing(): void
    {
        $agent = new AnalyticsProbeValidationAgent();
        $request = new CommandRequestDTO('entry-probe-unparsed', CliCommands::ANALYTICS_TEST_BROWSER_ENTRY);
        $agent->onSignalCommand($request, '', '');

        self::assertCount(1, $agent->replies);
        $reply = $agent->replies[0];
        self::assertSame($request->correlationId, $reply->correlationId);
        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame(['message' => 'Invalid analytics browser entry probe'], $reply->payload);
    }

    public function testVisitProbeAnswersOnceWithoutReadingWhenTheParsedPayloadIsMissing(): void
    {
        foreach ([null, AnalyticsSessionlessRequestCommandData::fromArray(self::SESSIONLESS_PROBE)] as $parsedPayload) {
            $agent = new AnalyticsProbeValidationAgent();
            $request = new CommandRequestDTO(
                'visit-probe-unparsed',
                AnalyticsCommandConstants::TEST_VISIT,
                [
                    AnalyticsCommandConstants::FIELD_AFTER_GENERATION => 0,
                    AnalyticsCommandConstants::FIELD_ACTIONS => [[
                        SignalPayloadConstants::FIELD_ENTRY_KEY => '0123456789abcdef0123456789abcdef',
                        AnalyticsCommandConstants::FIELD_ACTION_NAME => 'Save_Item',
                        AnalyticsCommandConstants::FIELD_OCCURRENCE => 1,
                    ]],
                ],
                parsedPayload: $parsedPayload,
            );
            $agent->onSignalCommand($request, '', '');

            self::assertCount(1, $agent->replies);
            $reply = $agent->replies[0];
            self::assertSame($request->correlationId, $reply->correlationId);
            self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
            self::assertSame(['message' => 'Invalid analytics visit probe'], $reply->payload);
        }
    }

    public function testSessionlessRequestProbeRoutesAndHydratesItsTwoFields(): void
    {
        $command = CliCommands::ANALYTICS_TEST_SESSIONLESS_REQUEST;
        self::assertSame('test:analytics:sessionless-request', $command);
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly($command));
        self::assertSame(HilosAgentType::HILOS_ANALYTICS, AnalyticsProbeValidationHilos::getCommandAgentRoutes()[$command]);
        self::assertSame(AnalyticsSessionlessRequestCommandData::class, AnalyticsProbeValidationHilos::getCommandDtoRoutes()[$command]);
        self::assertArrayNotHasKey($command, AnalyticsProbeValidationHilos::getCommandAddressRoutes());

        $request = new CommandRequestDTO('sessionless-probe', $command, array_reverse(self::SESSIONLESS_PROBE));
        $parsed = new AnalyticsProbeValidationRouter()->createCommandPayloadDTO($command, $request);
        self::assertSame($request->correlationId, $parsed->correlationId);
        self::assertSame($request->toArray(), $parsed->toArray());
        self::assertInstanceOf(AnalyticsSessionlessRequestCommandData::class, $parsed->parsedPayload);
        self::assertSame(self::SESSIONLESS_PROBE, $parsed->parsedPayload->toArray());
        self::assertSame(
            self::SESSIONLESS_PROBE,
            AnalyticsSessionlessRequestCommandData::fromArray($parsed->parsedPayload->toArray())->toArray(),
        );
    }

    /** @param array<string, mixed> $payload Probe with an ordinary format mistake */
    #[DataProvider('malformedSessionlessProbes')]
    public function testSessionlessRequestProbeRefusesMalformedPayloadWithoutEchoingIt(array $payload): void
    {
        $command = CliCommands::ANALYTICS_TEST_SESSIONLESS_REQUEST;
        $request = new CommandRequestDTO('sessionless-invalid', $command, $payload);
        try {
            new AnalyticsProbeValidationRouter()->createCommandPayloadDTO($command, $request);
            self::fail('A malformed probe must be refused before it reaches the agent');
        } catch (InvalidCommandPayloadException $exception) {
            self::assertInstanceOf(InvalidFormatException::class, $exception->getPrevious());
            self::assertSame('Invalid sessionless request probe payload', $exception->getPrevious()->getMessage());
            self::assertSame(
                'Invalid payload type for ' . $command . ': expected ' . AnalyticsSessionlessRequestCommandData::class
                . ', got array; fromArray failed: ' . InvalidFormatException::class . ': Invalid sessionless request probe payload',
                $exception->getMessage(),
            );
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> Mistakes in each part of the probe payload */
    public static function malformedSessionlessProbes(): iterable
    {
        yield 'missing id' => [['expectedIpSha256' => self::SESSIONLESS_PROBE['expectedIpSha256']]];
        yield 'missing digest' => [['probeId' => self::SESSIONLESS_PROBE['probeId']]];
        yield 'extra field' => [self::SESSIONLESS_PROBE + ['testLabel' => 'test-only marker']];
        yield 'mistyped key' => [[
            'probeID' => self::SESSIONLESS_PROBE['probeId'],
            'expectedIpSha256' => self::SESSIONLESS_PROBE['expectedIpSha256'],
        ]];
        foreach (self::SESSIONLESS_PROBE as $key => $value) {
            foreach ([
                'type' => 7,
                'uppercase' => strtoupper($value),
                'too short' => substr($value, 1),
                'too long' => $value . 'a',
                'non-hex' => 'g' . substr($value, 1),
                'trailing newline' => $value . "\n",
            ] as $mistake => $invalid) {
                yield "{$key} {$mistake}" => [[$key => $invalid] + self::SESSIONLESS_PROBE];
            }
        }
    }

    public function testSessionlessRequestProbeRequiresItsParsedPayloadBeforeReading(): void
    {
        foreach ([null, new CommandRequestDTO('other', 'other')] as $parsedPayload) {
            $agent = new AnalyticsProbeValidationAgent();
            $agent->onSignalCommand(new CommandRequestDTO(
                'sessionless-unparsed',
                CliCommands::ANALYTICS_TEST_SESSIONLESS_REQUEST,
                self::SESSIONLESS_PROBE,
                parsedPayload: $parsedPayload,
            ), '', '');

            self::assertCount(1, $agent->replies);
            self::assertSame('sessionless-unparsed', $agent->replies[0]->correlationId);
            self::assertFalse($agent->replies[0]->isOk());
            self::assertSame(['message' => 'Invalid analytics sessionless request probe'], $agent->replies[0]->payload);
        }
    }

    public function testSettingChangesProbeRoutesAndHydratesOnlyTheSettingKey(): void
    {
        $command = CliCommands::ANALYTICS_TEST_SETTING_CHANGES;
        self::assertSame('test:analytics:setting-changes', $command);
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly($command));
        self::assertSame(HilosAgentType::HILOS_ANALYTICS, AnalyticsProbeValidationHilos::getCommandAgentRoutes()[$command]);
        self::assertSame(AnalyticsSettingChangesCommandData::class, AnalyticsProbeValidationHilos::getCommandDtoRoutes()[$command]);
        self::assertArrayNotHasKey($command, AnalyticsProbeValidationHilos::getCommandAddressRoutes());

        $payload = ['settingKey' => 'example_string'];
        $request = new CommandRequestDTO('setting-changes-probe', $command, $payload);
        $parsed = new AnalyticsProbeValidationRouter()->createCommandPayloadDTO($command, $request);
        self::assertSame($request->correlationId, $parsed->correlationId);
        self::assertSame($request->toArray(), $parsed->toArray());
        self::assertInstanceOf(AnalyticsSettingChangesCommandData::class, $parsed->parsedPayload);
        self::assertSame('example_string', $parsed->parsedPayload->settingKey);
        self::assertSame($payload, $parsed->parsedPayload->toArray());
        self::assertSame($payload, AnalyticsSettingChangesCommandData::fromArray($parsed->parsedPayload->toArray())->toArray());
    }

    /** @param array<string, mixed> $payload Probe with an ordinary format mistake */
    #[DataProvider('malformedSettingChangesProbes')]
    public function testSettingChangesProbeRefusesMalformedPayloadWithoutEchoingIt(array $payload): void
    {
        $command = CliCommands::ANALYTICS_TEST_SETTING_CHANGES;
        $request = new CommandRequestDTO('setting-changes-invalid', $command, $payload);
        try {
            new AnalyticsProbeValidationRouter()->createCommandPayloadDTO($command, $request);
            self::fail('A malformed probe must be refused before it reaches the agent');
        } catch (InvalidCommandPayloadException $exception) {
            self::assertInstanceOf(InvalidFormatException::class, $exception->getPrevious());
            self::assertSame('Invalid setting changes probe payload', $exception->getPrevious()->getMessage());
            self::assertSame(
                'Invalid payload type for ' . $command . ': expected ' . AnalyticsSettingChangesCommandData::class
                . ', got array; fromArray failed: ' . InvalidFormatException::class . ': Invalid setting changes probe payload',
                $exception->getMessage(),
            );
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> Mistakes in the setting key payload */
    public static function malformedSettingChangesProbes(): iterable
    {
        yield 'missing key' => [[]];
        yield 'wrong field' => [['key' => 'example_string']];
        yield 'extra field' => [['settingKey' => 'example_string', 'testLabel' => 'old label']];
        yield 'non-string key' => [['settingKey' => 7]];
        yield 'unknown key' => [['settingKey' => 'example_text']];
        yield 'different case' => [['settingKey' => 'Example_string']];
        yield 'trailing space' => [['settingKey' => 'example_string ']];
    }

    public function testSettingChangesProbeRequiresItsParsedPayloadBeforeReading(): void
    {
        foreach ([null, AnalyticsSessionlessRequestCommandData::fromArray(self::SESSIONLESS_PROBE)] as $parsedPayload) {
            $agent = new AnalyticsProbeValidationAgent();
            $request = new CommandRequestDTO(
                'setting-changes-unparsed',
                CliCommands::ANALYTICS_TEST_SETTING_CHANGES,
                ['settingKey' => 'example_string'],
                parsedPayload: $parsedPayload,
            );
            $agent->onSignalCommand($request, '', '');

            self::assertCount(1, $agent->replies);
            self::assertSame($request->correlationId, $agent->replies[0]->correlationId);
            self::assertSame(CommandConstants::STATUS_ERROR, $agent->replies[0]->status);
            self::assertSame(['message' => 'Invalid analytics setting changes probe'], $agent->replies[0]->payload);
        }
    }

    public function testTheRegistryKnowsTheFeature(): void
    {
        $features = array_map(
            static fn($definition): HilosFeature => $definition->feature(),
            (new FeatureRegistry())->all(),
        );

        self::assertContains(HilosFeature::ANALYTICS, $features);
    }

    /**
     * @throws IncompleteFeatureActivationException When the fixture registers no journal directory
     */
    public function testAProjectWithAnalyticsAndNoJournalDirectoryIsRefused(): void
    {
        $previousFs = Hilos::$fs;
        Hilos::$fs = null;
        try {
            $this->expectException(IncompleteFeatureActivationException::class);
            $this->expectExceptionMessage('analytics_journal');
            AnalyticsActivationHilos::checkDirectory();
        } finally {
            Hilos::$fs = $previousFs;
        }
    }

    /**
     * @throws IncompleteFeatureActivationException When the fixture registers no journal directory
     */
    public function testARegisteredJournalDirectoryPasses(): void
    {
        $previousFs = Hilos::$fs;
        Hilos::$fs = new class extends FsContext {
            /** Registers an intentionally uncreated path: the journal agent creates it on its start. */
            public function configure(): void
            {
                $this->registerDirectory(self::ANALYTICS_JOURNAL, '/uncreated/analytics-journal', DirectoryScope::NODE);
            }
        };
        Hilos::$fs->configure();
        try {
            AnalyticsActivationHilos::checkDirectory();
            self::assertSame([], Hilos::$fs->declarationErrors());
        } finally {
            Hilos::$fs = $previousFs;
        }
    }

    public function testAJournalDirectoryDeclaredTheClustersIsAFault(): void
    {
        $fs = new class extends FsContext {
            /** Declares the node's journal on a volume every node shares. */
            public function configure(): void
            {
                $this->registerDirectory(self::ANALYTICS_JOURNAL, '/shared/analytics-journal', DirectoryScope::CLUSTER);
            }
        };
        $fs->configure();

        self::assertSame(
            ["FS directory [analytics_journal] is the node's: register it with DirectoryScope::NODE"],
            $fs->declarationErrors(),
        );
    }

    /** @throws IncompleteFeatureActivationException When the Privacy declaration is absent */
    public function testAnalyticsWithoutAPrivacyRevisionIsRefused(): void
    {
        AnalyticsActivationHilos::initBrowser();

        $this->expectException(IncompleteFeatureActivationException::class);
        $this->expectExceptionMessage('standard.deletion');
        AnalyticsActivationHilos::checkPrivacy();
    }

    /** @throws IncompleteFeatureActivationException When a direct collector start has no Privacy declaration */
    public function testCollectorInitializationAlsoRefusesMissingPrivacy(): void
    {
        AnalyticsActivationHilos::initBrowser();

        $this->expectException(IncompleteFeatureActivationException::class);
        $this->expectExceptionMessage('standard.deletion');
        AnalyticsActivationHilos::initAnalytics();
    }

    public function testCollectorInitializationRefusesAMissingFeatureBeforeCreatingTheCollector(): void
    {
        $this->expectException(IncompleteFeatureActivationException::class);
        $this->expectExceptionMessage('Hilos::initAnalytics() needs HilosFeature::ANALYTICS');
        try {
            AnalyticsActivationPageOnlyHilos::initAnalytics();
        } finally {
            self::assertNull(Hilos::$ac);
        }
    }

    /** @throws IncompleteFeatureActivationException When the current revision drops the declaration */
    public function testOnlyTheCurrentPrivacyRevisionCounts(): void
    {
        AnalyticsActivationOldPrivacyHilos::initBrowser();

        $this->expectException(IncompleteFeatureActivationException::class);
        $this->expectExceptionMessage('standard.deletion');
        AnalyticsActivationOldPrivacyHilos::checkPrivacy();
    }

    public function testCurrentPrivacyDeclarationAllowsCollectorInitialization(): void
    {
        AnalyticsActivationDeclaredHilos::initBrowser();

        AnalyticsActivationDeclaredHilos::checkPrivacy();
        AnalyticsActivationDeclaredHilos::initAnalytics();

        self::assertInstanceOf(AnalyticsCollector::class, Hilos::$ac);
    }
}

abstract class AnalyticsActivationHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];

    /**
     * @throws IncompleteFeatureActivationException When the fixture registers no journal directory
     */
    public static function checkDirectory(): void
    {
        static::refuseAnalyticsWithoutJournalDirectory();
    }

    /** @throws IncompleteFeatureActivationException When Privacy declares no analytics exception */
    public static function checkPrivacy(): void
    {
        static::refuseAnalyticsWithoutPrivacyDeclaration();
    }
}

/** A visit writer alone cannot activate analytics. */
abstract class AnalyticsVisitsOnlyHilos extends Hilos
{
    public const array AGENTS = [
        AnalyticsVisitsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsVisitsAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsVisitsAgentDaemon::class,
        ],
    ];
}

/** The journal agent alone cannot activate analytics. */
abstract class AnalyticsJournalOnlyHilos extends Hilos
{
    public const array AGENTS = [
        AnalyticsJournalAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsJournalAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsJournalAgentDaemon::class,
        ],
    ];
}

/** The cluster writer alone cannot activate analytics. */
abstract class AnalyticsWriterOnlyHilos extends Hilos
{
    public const array AGENTS = [
        AnalyticsWriterAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsWriterAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsWriterAgentDaemon::class,
        ],
    ];
}

/** Minimal section page registered in the wrong feature state. */
final class AnalyticsActivationPage extends AbstractHilosAnalyticsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS;
}

/** Analytics page without the feature declaration. */
abstract class AnalyticsActivationPageOnlyHilos extends Hilos
{
    public const array PAGES = [AnalyticsActivationPage::PAGE => AnalyticsActivationPage::class];
}

/** Analytics actions table without the feature declaration. */
abstract class AnalyticsActivationActionsOnlyHilos extends Hilos
{
    public const array TABLES = [HilosAnalyticsActionsTable::TABLE => HilosAnalyticsActionsTable::class];
}

/** Analytics browser sessions table without the feature declaration. */
abstract class AnalyticsActivationSessionsOnlyHilos extends Hilos
{
    public const array TABLES = [HilosAnalyticsBrowserSessionsTable::TABLE => HilosAnalyticsBrowserSessionsTable::class];
}

/** A Privacy catalog with an old declaration and a current revision that omits it. */
final class AnalyticsActivationOldPrivacyCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Published Privacy revisions */
    public static function revisions(): array
    {
        return [LegalDocument::PRIVACY->value => [
            self::privacy('2026-09-17', withDeclaration: true),
            self::privacy('2026-10-05', withDeclaration: false),
        ]];
    }

    /**
     * @param string $date Revision publication and effective date
     * @param bool $withDeclaration Whether to declare the analytics deletion exception
     * @return LegalRevision Privacy revision
     */
    public static function privacy(string $date, bool $withDeclaration): LegalRevision
    {
        return new LegalRevision(
            LegalDocument::PRIVACY, $date, $date, 1, LegalSignificance::SUBSTANTIAL, $date,
            $withDeclaration ? [new Deviation(
                StandardSetCatalog::CLAUSE_DELETION,
                DeviationDirection::LOOSER,
                'Numbered analytics remains after deletion',
                __DIR__ . '/Fixtures/privacy/standard.deletion.txt',
            )] : [],
        );
    }
}

/** A current Privacy revision declares the analytics exception. */
final class AnalyticsActivationDeclaredPrivacyCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Published Privacy revisions */
    public static function revisions(): array
    {
        return [LegalDocument::PRIVACY->value => [
            AnalyticsActivationOldPrivacyCatalog::privacy('2026-10-05', withDeclaration: true),
        ]];
    }
}

/** Analytics with an old declaration but none in its current Privacy revision. */
abstract class AnalyticsActivationOldPrivacyHilos extends AnalyticsActivationHilos
{
    protected const ?string LEGAL_CATALOG = AnalyticsActivationOldPrivacyCatalog::class;
}

/** Analytics with the current Privacy declaration. */
abstract class AnalyticsActivationDeclaredHilos extends AnalyticsActivationHilos
{
    protected const ?string LEGAL_CATALOG = AnalyticsActivationDeclaredPrivacyCatalog::class;
}

/** Topology fixture that inherits the framework's actual probe declaration. */
abstract class AnalyticsProbeValidationHilos extends Hilos
{
    public const array AGENTS = [HilosAgentType::HILOS_ANALYTICS => [AgentRegistryKey::WORKER => AnalyticsProbeValidationAgent::class]];
}

final class AnalyticsProbeValidationRouter extends SignalRouter
{
    /** @return class-string<Hilos> Facade that registers the analytics agent */
    protected function hilosClass(): string
    {
        return AnalyticsProbeValidationHilos::class;
    }
}

/** A malformed probe must answer before it reaches the database. */
final class AnalyticsProbeValidationAgent extends AbstractHilosAnalyticsAgent
{
    /** @var list<CommandReplyDTO> Replies produced by one command */
    public array $replies = [];

    /** @return AnalyticsSectionReader Never reached by validation cases */
    public function sectionReader(): AnalyticsSectionReader
    {
        TestCase::fail('Invalid requests must not read analytics');
    }

    /** @param CommandReplyDTO $reply Captured reply */
    public function replyToCommand(CommandReplyDTO $reply): void
    {
        $this->replies[] = $reply;
    }
}
