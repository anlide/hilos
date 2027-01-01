<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Hilos\AbstractHilosAnalyticsAgent;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitPublication;
use Hilos\Core\Analytics\DTO\AnalyticsBrowserEntryCommandData;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use mysqli;
use ReflectionProperty;

final class AnalyticsBrowserEntryCommandIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string FIRST_KEY = '0123456789abcdef0123456789abcdef';
    private const string SECOND_KEY = 'fedcba9876543210fedcba9876543210';

    private const array SOURCE = [
        'referrerDomain' => 'news.example',
        'utmSource' => 'Newsletter',
        'utmMedium' => 'Email',
        'utmCampaign' => 'Café',
        'utmTerm' => 'December',
        'utmContent' => 'Sidebar',
    ];

    public function testTheProbeSeesOnlyLoadedEntriesEvenAfterTheArrivalIsDeliveredAgain(): void
    {
        $collector = new AnalyticsCollector();
        $this->recordEntries($collector, 'first-opening', [self::FIRST_KEY]);
        $collector->flush();
        $lines = $this->queuedJournalLines();
        self::assertNotEmpty($lines);

        $this->assertMatchCount(0, [self::FIRST_KEY]);
        $loader = new AnalyticsJournalLoader(new AnalyticsStore());
        self::assertSame([], $loader->load('', '000000000001-0000000000000000.jsonl', $lines)->skipped);
        $this->assertMatchCount(1, [self::FIRST_KEY]);
        $this->assertMatchCount(1, [self::FIRST_KEY]);

        $this->recordEntries($collector, 'reconnected-opening', [self::FIRST_KEY]);
        $collector->flush();
        $redelivery = $this->queuedJournalLines();
        self::assertNotEmpty($redelivery);
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load('', '000000000002-0000000000000000.jsonl', $redelivery);
        self::assertFalse($outcome->alreadyLoaded);
        self::assertSame([], $outcome->skipped);
        $this->assertMatchCount(1, [self::FIRST_KEY]);
    }

    public function testCountsOnlyTheNamedRowsOnceEachEvenWhenTheyShareASource(): void
    {
        $collector = new AnalyticsCollector();
        $outsideKey = 'abcdefabcdefabcdefabcdefabcdefab';
        $this->recordEntries($collector, 'first-opening', [self::FIRST_KEY, self::SECOND_KEY]);
        $this->recordEntries($collector, 'another-opening', [$outsideKey]);
        $this->loadJournal($collector);

        $this->assertMatchCount(1, [$outsideKey]);
        $this->assertMatchCount(1, [self::FIRST_KEY]);
        $this->assertMatchCount(1, [self::FIRST_KEY, self::FIRST_KEY]);
        $this->assertMatchCount(2, [self::FIRST_KEY, self::SECOND_KEY]);
        $this->assertMatchCount(0, ['11111111111111111111111111111111']);
    }

    public function testMatchesAllSixSourceFieldsByteForByteAndNullOnlyWithNull(): void
    {
        $collector = new AnalyticsCollector();
        $withoutSource = array_fill_keys(array_keys(self::SOURCE), null);
        $this->recordEntries($collector, 'with-source', [self::FIRST_KEY]);
        $this->recordEntries($collector, 'without-source', [self::SECOND_KEY], $withoutSource);
        $this->loadJournal($collector);

        $this->assertMatchCount(1, [self::FIRST_KEY]);
        foreach ([
            'referrerDomain' => 'archive.example',
            'utmSource' => 'newsletter',
            'utmMedium' => 'Social',
            'utmCampaign' => 'Cafe',
            'utmTerm' => 'January',
            'utmContent' => 'Footer',
        ] as $field => $value) {
            $this->assertMatchCount(0, [self::FIRST_KEY], [$field => $value] + self::SOURCE);
            $this->assertMatchCount(0, [self::FIRST_KEY], [$field => null] + self::SOURCE);
            $this->assertMatchCount(0, [self::SECOND_KEY], [$field => $value] + $withoutSource);
        }
        $this->assertMatchCount(1, [self::FIRST_KEY, self::SECOND_KEY], $withoutSource);
    }

    public function testAnUnavailableEntryTableProducesOneSafeErrorAndOneSafeLog(): void
    {
        Database::sql('RENAME TABLE `hilos_analytics_browser_entry` TO `probe_browser_entry_unavailable`');
        try {
            $agent = new AnalyticsBrowserEntryProbeAgent();
            $reply = $this->probe($agent, [self::FIRST_KEY], self::SOURCE);

            self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
            self::assertSame(['message' => 'Cannot read analytics browser entry'], $reply->payload);
            self::assertSame(['Cannot read analytics browser entry'], $agent->errors);
        } finally {
            Database::sql('RENAME TABLE `probe_browser_entry_unavailable` TO `hilos_analytics_browser_entry`');
        }
    }

    public function testTheWorkerCountsLoadedEntriesWithoutWritingAReceipt(): void
    {
        $collector = new AnalyticsCollector();
        $this->recordEntries($collector, 'journal-enabled-opening', [self::FIRST_KEY]);
        $this->loadJournal($collector);

        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $journalName = ChangeLogDatabase::configuredName();
        $journal = ChangeLogDatabase::identifier($journalName);
        Database::configure(ChangeLogDatabase::CONNECTION_INDEX, $primary->host, $primary->user, $primary->password,
            $journalName, $primary->port, $primary->charset);
        Database::connect(ChangeLogDatabase::CONNECTION_INDEX);

        $appClass = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $previousDb = Hilos::$db;
        try {
            Database::sqlRun(str_replace(JournalTriggerRenderer::DATABASE_TOKEN, $journal,
                (string)file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql')));
            $appClass->setValue(null, AnalyticsBrowserEntryProbeHilos::class);
            Hilos::$db = new class extends HilosDbContext {};
            Hilos::$db->configure();

            $worker = new AnalyticsBrowserEntryProbeWorker();
            $before = $this->receiptWriteCounters();
            $reply = $this->dispatch($worker, $this->entryRequest('entry-with-journal'));
            self::assertSame(CommandConstants::STATUS_OK, $reply->status);
            self::assertSame(['count' => 1], $reply->payload);
            self::assertSame($before, $this->receiptWriteCounters());

            $consumer = SourceConsumer::agent($worker->agent->getId());
            SourceInterestRegistry::readsWhatIsDelivered();
            try {
                foreach ($worker->agent::readDbCollections() as $collectionKey) {
                    SourceInterestRegistry::register(SourceChange::KIND_DB, $collectionKey, $consumer);
                    SourceInterestRegistry::markReady(SourceChange::KIND_DB, $collectionKey);
                }

                $reply = $this->dispatch($worker, new CommandRequestDTO(
                    'visit-with-journal',
                    AnalyticsCommandConstants::TEST_VISIT,
                    [
                        AnalyticsCommandConstants::FIELD_AFTER_GENERATION => 0,
                        AnalyticsCommandConstants::FIELD_ACTIONS => [[
                            SignalPayloadConstants::FIELD_ENTRY_KEY => self::FIRST_KEY,
                            AnalyticsCommandConstants::FIELD_ACTION_NAME => 'Save_Item',
                            AnalyticsCommandConstants::FIELD_OCCURRENCE => 1,
                        ]],
                    ],
                ));
                self::assertSame(CommandConstants::STATUS_OK, $reply->status);
                self::assertSame([
                    AnalyticsCommandConstants::FIELD_STATE => AnalyticsVisitPublication::WAITING,
                    AnalyticsCommandConstants::FIELD_BROWSER_SESSION_ID => null,
                    AnalyticsCommandConstants::FIELD_VISIT_NO => null,
                    AnalyticsCommandConstants::FIELD_PUBLISHED_GENERATION => null,
                    AnalyticsCommandConstants::FIELD_MATCHED_ACTION_COUNT => 0,
                ], $reply->payload);
                self::assertSame([], $worker->agent->errors);
                self::assertSame($before, $this->receiptWriteCounters());
            } finally {
                SourceInterestRegistry::releaseConsumer($consumer);
                SourceInterestRegistry::readsWhatItMounts();
            }

            $reply = $this->dispatch($worker, new CommandRequestDTO(
                'session-with-journal',
                AnalyticsCommandConstants::TEST_BROWSER_SESSION,
                [AnalyticsCommandConstants::FIELD_USER_ID => 42],
            ));
            self::assertSame(CommandConstants::STATUS_OK, $reply->status);
            self::assertSame(['browserSessionId' => null, 'actionNames' => []], $reply->payload);
            self::assertSame(array_map(static fn (int $count): int => $count + 1, $before), $this->receiptWriteCounters());
        } finally {
            Hilos::$db = $previousDb;
            $appClass->setValue(null, $previousApp);
            foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
                Database::sql("DROP TABLE IF EXISTS {$journal}.`{$table}`");
            }
        }
    }

    public function testTheWorkerReportsALostEntryReadAndTheNextRequestSucceeds(): void
    {
        $collector = new AnalyticsCollector();
        $this->recordEntries($collector, 'reconnect-opening', [self::FIRST_KEY]);
        $this->loadJournal($collector);

        $worker = new AnalyticsBrowserEntryProbeWorker();
        $connectionId = (int)Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        self::assertGreaterThan(0, $connectionId);
        $config = Database::getConnectionConfig(Database::getCurrentIndex());
        $killer = new mysqli($config->host, $config->user, $config->password, $config->database, $config->port);
        try {
            $killer->query("KILL {$connectionId}");
        } finally {
            $killer->close();
        }

        $reply = $this->dispatch($worker, $this->entryRequest('entry-on-lost-link'));
        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame(['message' => 'Cannot read analytics browser entry'], $reply->payload);
        self::assertSame(['Cannot read analytics browser entry'], $worker->agent->errors);

        $reply = $this->dispatch($worker, $this->entryRequest('entry-on-reopened-link'));
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame(['count' => 1], $reply->payload);
        self::assertSame(['Cannot read analytics browser entry'], $worker->agent->errors);
    }

    /** @return array<string, int> DML statement counts on the physical connection that writes receipts */
    private function receiptWriteCounters(): array
    {
        $rows = Database::sql(
            "SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert', 'Com_update', 'Com_delete')",
            index: Database::getDatabase(DatabaseNames::CHANGE_LOG)->connectionIndex,
        )->rows();
        self::assertCount(3, $rows);

        return array_map('intval', array_column($rows, 'Value', 'Variable_name'));
    }

    /**
     * @param string $correlationId Held command address
     * @return CommandRequestDTO Unhydrated request for the fixture's loaded entry
     */
    private function entryRequest(string $correlationId): CommandRequestDTO
    {
        return new CommandRequestDTO(
            $correlationId,
            CliCommands::ANALYTICS_TEST_BROWSER_ENTRY,
            [AnalyticsCommandConstants::FIELD_ENTRY_KEYS => [self::FIRST_KEY]] + self::SOURCE,
        );
    }

    /**
     * @param AnalyticsBrowserEntryProbeWorker $worker Dispatcher hosting the test reader
     * @param CommandRequestDTO $request Request as parked by the daemon
     * @return CommandReplyDTO Reply restored from the worker's outgoing frame
     */
    private function dispatch(AnalyticsBrowserEntryProbeWorker $worker, CommandRequestDTO $request): CommandReplyDTO
    {
        $attempt = $request->correlationId . '.origin';
        $frame = new DaemonAgentMessageDTO(HilosAgentType::HILOS_ANALYTICS, new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::COMMAND_REQUEST),
            new SignalName($request->command),
            $request,
            [SignalDTO::COMMAND_ATTEMPT_ID => $attempt],
        ));
        $deliver = Closure::bind(
            static function (WorkerManager $manager, DaemonAgentMessageDTO $message): void {
                $manager->handleAgentMessage($message);
            },
            null,
            WorkerManager::class,
        );
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $deliver($worker, DaemonAgentMessageDTO::fromJson($frame->toJson()));

        $replies = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof DbSyncSignalDataInterface && $signal->data->collectionKey === HilosDbContext::changeLogReceipts) {
                continue;
            }
            $replies[] = $signal;
        }
        self::assertCount(1, $replies);
        $reply = WorkerAgentMessageDTO::fromJson(new WorkerAgentMessageDTO(null, $replies[0])->toJson())->signal;
        self::assertSame(SignalTypeConstants::COMMAND_REPLY, $reply->signalType->getType());
        self::assertSame($request->correlationId, $reply->signalName->getName());
        self::assertInstanceOf(CommandReplyDTO::class, $reply->data);
        self::assertSame($request->correlationId, $reply->data->correlationId);
        self::assertSame($attempt, $reply->meta[SignalDTO::COMMAND_ATTEMPT_ID]);
        self::assertNull($worker->agent->exchangeActiveCommand(null));

        return $reply->data;
    }

    /**
     * @param AnalyticsCollector $collector Collector that will write the test journal
     * @param string $acceptKey Opening to attach the entries to
     * @param list<string> $keys Entries recorded on that opening
     * @param array<string, ?string> $source Stored source fields for each entry
     */
    private function recordEntries(AnalyticsCollector $collector, string $acceptKey, array $keys, array $source = self::SOURCE): void
    {
        $collector->openWsConnection($acceptKey, null);
        $collector->attachWsConnectionToBrowserSession($acceptKey, $acceptKey . '-session', null, null);
        foreach ($keys as $key) {
            $entry = AnalyticsBrowserEntry::fromJournal($key, ...$source);
            self::assertNotNull($entry);
            $collector->logBrowserEntry($acceptKey, $entry);
        }
    }

    /**
     * @param int $count Expected number of rows when the command succeeds
     * @param list<string> $keys Entries to look up
     * @param array<string, ?string> $source Exact source fields to match
     */
    private function assertMatchCount(int $count, array $keys, array $source = self::SOURCE): void
    {
        $agent = new AnalyticsBrowserEntryProbeAgent();
        $reply = $this->probe($agent, $keys, $source);
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame(['count' => $count], $reply->payload);
        self::assertSame([], $agent->errors);
    }

    /**
     * @param AnalyticsBrowserEntryProbeAgent $agent Agent that answers through the command reply queue
     * @param list<string> $keys Entries to look up
     * @param array<string, ?string> $source Exact source fields to match
     * @return CommandReplyDTO The sole reply with the request's correlation id
     */
    private function probe(AnalyticsBrowserEntryProbeAgent $agent, array $keys, array $source): CommandReplyDTO
    {
        $payload = [AnalyticsCommandConstants::FIELD_ENTRY_KEYS => $keys] + $source;
        $request = new CommandRequestDTO(
            'analytics-entry-probe',
            CliCommands::ANALYTICS_TEST_BROWSER_ENTRY,
            $payload,
            parsedPayload: AnalyticsBrowserEntryCommandData::fromArray($payload),
        );

        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $agent->onSignalCommand($request, '', '');
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::COMMAND_REPLY, $signal->signalType->getType());
        self::assertSame($request->correlationId, $signal->signalName->getName());
        self::assertInstanceOf(CommandReplyDTO::class, $signal->data);
        self::assertSame($request->correlationId, $signal->data->correlationId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal->data;
    }
}

final class AnalyticsBrowserEntryProbeAgent extends AbstractHilosAnalyticsAgent
{
    /** @var list<string> Read failures logged during the current command */
    public array $errors = [];

    /** @param string $message Read failure to capture */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}

abstract class AnalyticsBrowserEntryProbeHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::CHANGE_LOG, HilosFeature::ANALYTICS];

    public const array AGENTS = [
        HilosAgentType::HILOS_ANALYTICS => [AgentRegistryKey::WORKER => AnalyticsBrowserEntryProbeAgent::class],
    ];
}

final class AnalyticsBrowserEntryProbeWorker extends WorkerManager
{
    public readonly AnalyticsBrowserEntryProbeAgent $agent;

    /** Registers the analytics reader before delivering a parked command. */
    public function __construct()
    {
        parent::__construct(1);
        $this->agent = new AnalyticsBrowserEntryProbeAgent();
        $this->agentManager->addAgent($this->agent->getId(), $this->agent);
    }

    /** @return SignalRouter Router using the analytics reader's declared command DTO */
    protected function createSignalRouter(): SignalRouter
    {
        return new class extends SignalRouter {
            /** @return class-string<Hilos> Facade declaring the fixture's command routes */
            protected function hilosClass(): string
            {
                return AnalyticsBrowserEntryProbeHilos::class;
            }
        };
    }

    /** @return AgentManager Manager hosting the worker's analytics reader */
    protected function createAgentManager(): AgentManager
    {
        return new class extends AgentManager {
            /**
             * @param string $agentType Requested agent type
             * @param ?string $agentIndex Requested instance index
             * @return AgentInterface Analytics reader fixture
             */
            protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
            {
                return new AnalyticsBrowserEntryProbeAgent();
            }
        };
    }
}
