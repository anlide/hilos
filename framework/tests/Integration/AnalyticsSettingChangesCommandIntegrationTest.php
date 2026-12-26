<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Hilos\AbstractHilosAnalyticsAgent;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsSettingChangeSubscriber;
use Hilos\Core\Analytics\DTO\AnalyticsSettingChangesCommandData;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\Settings\SettingsCommandConstants;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use mysqli;
use ReflectionProperty;

/** Counts changes after real settings commits reach the analytics tables through the journal. */
final class AnalyticsSettingChangesCommandIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string TEST_AGENT_ID = 'analytics-setting-changes-command-test';

    private const string TEXT_KEY = SettingsCatalogConstants::STUB_KEY_EXAMPLE_STRING;
    private const string INTEGER_KEY = SettingsCatalogConstants::STUB_KEY_EXAMPLE_INTEGER;
    private const string BOOLEAN_KEY = SettingsCatalogConstants::STUB_KEY_EXAMPLE_BOOLEAN;
    private const string OUTSIDE_KEY = SettingsCatalogConstants::STUB_KEY_CHAT_BOT_TIMEOUT_SEC;

    private ?SettingsWriteFixture $settingsWrites = null;
    private ?HilosDbContext $previousDb = null;
    private ?RtContext $previousRuntime = null;
    private ?AnalyticsCollector $previousCollector = null;
    /** @var array<string, mixed> Source bus state before the test replaces it */
    private array $previousBus = [];
    private AnalyticsSettingChangesProbeWorker $worker;

    /** @throws HilosException When the tables, journal or context cannot be prepared */
    protected function setUp(): void
    {
        $this->previousDb = Hilos::$db;
        $this->previousRuntime = Hilos::$rt;
        $this->previousCollector = Hilos::$ac;
        $this->settingsWrites = new SettingsWriteFixture();
        parent::setUp();

        self::runSettingStub('create_hilos_setting_down');
        self::runSettingStub('create_hilos_setting');
        Schema::reset();
        Schema::initialize();
        TruthSourceRegistry::register(HilosDbContext::settings, TruthSourceKeys::all(), self::TEST_AGENT_ID);

        Hilos::$rt = null;
        Hilos::$db = new class extends HilosDbContext {};
        Hilos::$db->configure();
        $this->settingsWrites->mount();
        $this->settingsWrites->enableJournalReceipts();
        Hilos::$ac = new AnalyticsCollector();
        foreach (['mirrors', 'reactions', 'provenance'] as $property) {
            $this->previousBus[$property] = new ReflectionProperty(SourceChangeBus::class, $property)->getValue();
        }
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        SourceChangeBus::subscribe(new AnalyticsSettingChangeSubscriber());
        $this->worker = new AnalyticsSettingChangesProbeWorker();
    }

    /** @throws HilosException When a table cannot be dropped */
    protected function tearDown(): void
    {
        try {
            self::runSettingStub('create_hilos_setting_down');
        } finally {
            try {
                $this->settingsWrites?->dropJournal();
            } finally {
                foreach ($this->previousBus as $property => $value) {
                    new ReflectionProperty(SourceChangeBus::class, $property)->setValue(null, $value);
                }
                TruthSourceRegistry::unregister(HilosDbContext::settings, self::TEST_AGENT_ID);
                $this->settingsWrites?->restoreFacades();
                Hilos::$db = $this->previousDb;
                Hilos::$rt = $this->previousRuntime;
                Hilos::$ac = $this->previousCollector;
                parent::tearDown();
            }
        }
    }

    public function testTheProbeCountsLoadedCreatesUpdatesAndDeletesOnlyWhenTheSettingChanges(): void
    {
        $this->assertChangeCount(self::TEXT_KEY, 0);
        $this->assertWriteAccepted(self::TEXT_KEY, 'Good morning');
        $this->assertChangeCount(self::TEXT_KEY, 0);
        self::assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        $this->assertChangeCount(self::TEXT_KEY, 1);

        $this->assertWriteAccepted(self::TEXT_KEY, 'Good morning');
        self::assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        $this->assertChangeCount(self::TEXT_KEY, 1);

        $this->assertWriteAccepted(self::TEXT_KEY, 'Good evening');
        self::assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        $this->assertChangeCount(self::TEXT_KEY, 2);

        $reply = $this->settingsCommand(CliCommands::SETTINGS_RESET, [SettingsCommandConstants::FIELD_KEY => self::TEXT_KEY]);
        self::assertInstanceOf(HandoverAnswerSignalData::class, $reply);
        self::assertNull($reply->error);
        self::assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        $this->assertChangeCount(self::TEXT_KEY, 3);
    }

    public function testOnlyTheThreeTestSettingsAreCountedAndTheirKeysMatchExactly(): void
    {
        $this->assertWriteAccepted(self::TEXT_KEY, 'Good morning');
        self::assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        $this->assertChangeCount(self::TEXT_KEY, 1);
        $this->assertChangeCount(self::INTEGER_KEY, 0);
        $this->assertChangeCount(self::BOOLEAN_KEY, 0);

        $this->assertWriteAccepted(self::INTEGER_KEY, '7');
        $this->assertWriteAccepted(self::BOOLEAN_KEY, 'true');
        self::assertSame([], $this->loadJournal(Hilos::$ac)->skipped);
        Database::sql(
            "INSERT INTO `hilos_analytics_setting_change` (`change_key`, `setting_key`, `operation`, `changed_ts`)
             VALUES (UNHEX('33445566778899001122334455667788'), 'Example_string', 'create', 1)",
        );
        $this->assertChangeCount(self::TEXT_KEY, 1);
        $this->assertChangeCount(self::INTEGER_KEY, 1);
        $this->assertChangeCount(self::BOOLEAN_KEY, 1);

        $write = $this->writeSetting(self::OUTSIDE_KEY, '45');
        self::assertSame(CommandConstants::STATUS_ERROR, $write->status);
        self::assertSame(['message' => 'Only the example settings keys can be written by this test command.'], $write->payload);

        $reply = $this->dispatch($this->settingChangesRequest('setting-changes-outside', self::OUTSIDE_KEY));
        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame([
            'message' => 'Invalid payload type for test:analytics:setting-changes: expected ' . AnalyticsSettingChangesCommandData::class
                . ', got array; fromArray failed: ' . InvalidFormatException::class . ': Invalid setting changes probe payload',
        ], $reply->payload);
    }

    public function testAnUnavailableTableProducesOneSafeErrorAndOneSafeLog(): void
    {
        Database::sql('RENAME TABLE `hilos_analytics_setting_change` TO `probe_setting_change_unavailable`');
        try {
            $reply = $this->dispatch($this->settingChangesRequest('setting-changes-unavailable', self::TEXT_KEY));
            self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
            self::assertSame(['message' => 'Cannot read analytics setting changes'], $reply->payload);
            self::assertSame(['Cannot read analytics setting changes'], $this->worker->agent->errors);
        } finally {
            Database::sql('RENAME TABLE `probe_setting_change_unavailable` TO `hilos_analytics_setting_change`');
        }
    }

    public function testTheWorkerCountsChangesWithoutWritingAReceipt(): void
    {
        $this->assertWriteAccepted(self::TEXT_KEY, 'Good morning');
        self::assertSame([], $this->loadJournal(Hilos::$ac)->skipped);

        $before = $this->receiptWriteCounters();
        $this->assertChangeCount(self::TEXT_KEY, 1);
        self::assertSame($before, $this->receiptWriteCounters());

        $reply = $this->dispatch(new CommandRequestDTO(
            'browser-session-with-journal',
            AnalyticsCommandConstants::TEST_BROWSER_SESSION,
            [AnalyticsCommandConstants::FIELD_USER_ID => 42],
        ));
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame(['browserSessionId' => null, 'actionNames' => []], $reply->payload);
        self::assertSame(array_map(static fn (int $count): int => $count + 1, $before), $this->receiptWriteCounters());
    }

    public function testTheWorkerReportsALostReadAndTheNextRequestUsesANewConnection(): void
    {
        $this->assertWriteAccepted(self::TEXT_KEY, 'Good morning');
        self::assertSame([], $this->loadJournal(Hilos::$ac)->skipped);

        $connectionId = (int)Database::sql('SELECT CONNECTION_ID() AS id')->field('id');
        self::assertGreaterThan(0, $connectionId);
        $config = Database::getConnectionConfig(Database::getCurrentIndex());
        $killer = new mysqli($config->host, $config->user, $config->password, $config->database, $config->port);
        try {
            $killer->query("KILL {$connectionId}");
        } finally {
            $killer->close();
        }

        $reply = $this->dispatch($this->settingChangesRequest('setting-changes-on-lost-link', self::TEXT_KEY));
        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame(['message' => 'Cannot read analytics setting changes'], $reply->payload);
        self::assertSame(['Cannot read analytics setting changes'], $this->worker->agent->errors);

        $reply = $this->dispatch($this->settingChangesRequest('setting-changes-on-reopened-link', self::TEXT_KEY));
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame(['count' => 1], $reply->payload);
        self::assertSame(['Cannot read analytics setting changes'], $this->worker->agent->errors);
        self::assertNotSame($connectionId, (int)Database::sql('SELECT CONNECTION_ID() AS id')->field('id'));
    }

    /** @return array<string, int> DML statement counts on the physical receipt connection */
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
     * @param string $key Setting key to count
     * @param int $count Expected number of loaded changes
     */
    private function assertChangeCount(string $key, int $count): void
    {
        $reply = $this->dispatch($this->settingChangesRequest('setting-changes-count', $key));
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame(['count' => $count], $reply->payload);
        self::assertSame([], $this->worker->agent->errors);
    }

    /**
     * @param string $correlationId Held command address
     * @param string $key Setting key as supplied on the command channel
     * @return CommandRequestDTO Request ready for the worker to hydrate
     */
    private function settingChangesRequest(string $correlationId, string $key): CommandRequestDTO
    {
        return new CommandRequestDTO(
            $correlationId,
            CliCommands::ANALYTICS_TEST_SETTING_CHANGES,
            [CommandConstants::FIELD_SETTING_KEY => $key],
        );
    }

    /**
     * @param CommandRequestDTO $request Request as parked by the daemon
     * @return CommandReplyDTO Sole reply restored from the worker's outgoing frame
     */
    private function dispatch(CommandRequestDTO $request): CommandReplyDTO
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
        $deliver($this->worker, DaemonAgentMessageDTO::fromJson($frame->toJson()));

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
        self::assertNull($this->worker->agent->exchangeActiveCommand(null));

        return $reply->data;
    }

    /**
     * @param string $key Example setting to write
     * @param string $value Value as supplied by the CLI
     */
    private function assertWriteAccepted(string $key, string $value): void
    {
        $reply = $this->writeSetting($key, $value);
        self::assertSame(CommandConstants::STATUS_OK, $reply->status, json_encode($reply->payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $key Setting key
     * @param string $value Value as supplied by the CLI
     * @return CommandReplyDTO The writer's reply
     */
    private function writeSetting(string $key, string $value): CommandReplyDTO
    {
        $reply = $this->settingsCommand(CliCommands::SETTINGS_TEST_WRITE, [
            SettingsCommandConstants::FIELD_WRITES => [[
                SettingsCommandConstants::FIELD_KEY => $key,
                SettingsCommandConstants::FIELD_VALUE => $value,
            ]],
        ]);
        self::assertInstanceOf(CommandReplyDTO::class, $reply);

        return $reply;
    }

    /**
     * @param string $command Settings library command name
     * @param array<string, mixed> $payload Command fields
     * @return CommandReplyDTO|HandoverAnswerSignalData The library's one answer
     */
    private function settingsCommand(string $command, array $payload): CommandReplyDTO|HandoverAnswerSignalData
    {
        $library = new SettingsLibraryAgent();
        $request = new CommandRequestDTO('setting-changes-fixture', $command, $payload);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        JournalReceiptScope::run(
            JournalReceiptData::cli($command, $library->getId()),
            static fn () => $library->onSignalCommand($request, 'cli', $command),
        );

        $answers = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $data = $signal->data instanceof AgentSignalData ? $signal->data->data : $signal->data;
            if ($data instanceof CommandReplyDTO) {
                self::assertSame($request->correlationId, $data->correlationId);
                $answers[] = $data;
            } elseif ($data instanceof HandoverAnswerSignalData) {
                self::assertSame($request->correlationId, $data->requestId);
                $answers[] = $data;
            }
        }
        self::assertCount(1, $answers);

        return $answers[0];
    }

    /**
     * @param string $name Settings table stub without its extension
     * @throws HilosException When the statement fails
     */
    private static function runSettingStub(string $name): void
    {
        Database::sqlRun((string)file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/{$name}.sql"));
    }
}

final class AnalyticsSettingChangesProbeAgent extends AbstractHilosAnalyticsAgent
{
    /** @var list<string> Read failures logged by the agent */
    public array $errors = [];

    /** @param string $message Read failure to capture */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}

abstract class AnalyticsSettingChangesProbeHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_ANALYTICS => [AgentRegistryKey::WORKER => AnalyticsSettingChangesProbeAgent::class],
    ];
}

final class AnalyticsSettingChangesProbeWorker extends WorkerManager
{
    public readonly AnalyticsSettingChangesProbeAgent $agent;

    /** Registers the analytics reader that receives the parked commands. */
    public function __construct()
    {
        parent::__construct(1);
        $this->agent = new AnalyticsSettingChangesProbeAgent();
        $this->agentManager->addAgent($this->agent->getId(), $this->agent);
    }

    /** @return SignalRouter Router using the analytics reader's declared command DTO */
    protected function createSignalRouter(): SignalRouter
    {
        return new class extends SignalRouter {
            /** @return class-string<Hilos> Facade declaring the fixture's command routes */
            protected function hilosClass(): string
            {
                return AnalyticsSettingChangesProbeHilos::class;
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
                return new AnalyticsSettingChangesProbeAgent();
            }
        };
    }
}
