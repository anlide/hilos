<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Exception\AgentCreationFailedException;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumns;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\DTO\DbReHydrateOutcome;
use Hilos\Hilos;
use Hilos\Socket\Worker\DTO\DbReHydrateCompleteDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydratedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydrateMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReReadMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Utils\Logger;
use Hilos\Tests\Fixtures\TriggerSourceState;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/**
 * The worker's half of the re-hydrate barrier (HIL-436, HIL-694).
 *
 * A worker told that the database underneath it was replaced re-reads its collections and now
 * answers - on both outcomes. The failure branch is the whole point of the frame: it used to end
 * in a lone log line on the worker, where nobody restoring a database would ever look, so a node
 * holding one worker full of caches of a database that no longer exists still counted as ready.
 * Now that worker's "no" travels back and keeps the node closed.
 *
 * The other direction is the return leg: the aggregated verdict arrives addressed to the agent
 * that announced the swap, and this worker hands it to that agent and to nobody else.
 *
 * Every answer echoes the round it was asked under, and echoing is all the worker does with the
 * number: it answers the frame in front of it, so two announcements in a row leave two answers
 * carrying two numbers, and which of them still counts is the daemon's question, not this one's.
 */
final class WorkerManagerDbReHydrateAckTest extends TestCase
{
    /** Round the announcements in these cases are made under. */
    private const int ROUND = 3;

    /** User action key the analytics collector holds from before the swap. */
    private const string CAPTURED_USER_ACTION_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var ?DbContext Database context to restore after the test */
    private ?DbContext $previousDb = null;

    private ?TriggerSourceState $triggerSource = null;

    /** Temporary main log file the undelivered-verdict case reads its line back from */
    private string $logFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDb = Hilos::$db;
        $this->triggerSource = new TriggerSourceState();
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-db-rehydrate-ack');
        Logger::setLogFile($this->logFile);
    }

    protected function tearDown(): void
    {
        try {
            Logger::resetLogFile();
            if (is_file($this->logFile)) {
                unlink($this->logFile);
            }
        } finally {
            Hilos::$db = $this->previousDb;
            Hilos::$sr = null;
            Hilos::$ac = null;
            $this->triggerSource?->restore();

            parent::tearDown();
        }
    }

    public function testAWorkerThatReReadItsCollectionsAnswersThatItDid(): void
    {
        Hilos::$db = new WorkerManagerDbReHydrateAckTestDbContext();
        $manager = new WorkerManagerDbReHydrateAckTestManager();

        $manager->handleDaemonMessage(new WorkerDbReHydrateMessageDTO('backup', self::ROUND));

        $answer = $manager->singleAnswer();
        $this->assertSame(self::ROUND, $answer->round, 'The answer names the announcement it answers');
        $this->assertTrue($answer->ok);
        $this->assertNull($answer->error, 'A worker that came back whole has nothing to report');
    }

    public function testAWorkerThatCouldNotReReadAnswersWithTheReason(): void
    {
        // The case the barrier exists for: without an answer here the daemon would wait out its
        // whole deadline and then report a timeout, naming the wrong fault.
        Hilos::$db = new WorkerManagerDbReHydrateAckTestDbContext(
            new DatabaseException('table hilos_users is missing'),
        );
        $manager = new WorkerManagerDbReHydrateAckTestManager();

        $manager->handleDaemonMessage(new WorkerDbReHydrateMessageDTO('backup', self::ROUND));

        $answer = $manager->singleAnswer();
        $this->assertSame(self::ROUND, $answer->round, 'A failure answers the same announcement a success does');
        $this->assertFalse($answer->ok);
        $this->assertSame(
            'table hilos_users is missing',
            $answer->error,
            'The operator reads this line to learn which process could not come back, and why',
        );
    }

    public function testAFailedReReadStillLeavesTheWorkerRunning(): void
    {
        // Contained on purpose: a worker that died here would take live browser connections with
        // it while the node is still finishing a restore.
        Hilos::$db = new WorkerManagerDbReHydrateAckTestDbContext(new DatabaseException('gone'));
        $manager = new WorkerManagerDbReHydrateAckTestManager();

        $manager->handleDaemonMessage(new WorkerDbReHydrateMessageDTO('backup', self::ROUND));

        $this->assertFalse($manager->singleAnswer()->ok);
    }

    public function testTheAnswerToTheRoundMakesTheCollectorForgetTheReplacedDatabase(): void
    {
        // A captured cause key belongs to the old database and must be cleared after a swap.
        Hilos::$db = new WorkerManagerDbReHydrateAckTestDbContext();
        Hilos::$ac = $this->collectorHoldingAKey();
        $manager = new WorkerManagerDbReHydrateAckTestManager();

        $manager->handleDaemonMessage(new WorkerDbReHydrateMessageDTO('backup', self::ROUND));

        $this->assertSame([], Hilos::$ac->captureSignalMeta());
    }

    public function testAFailedReReadStillMakesTheCollectorForget(): void
    {
        // The database was replaced whether or not this worker could read the new one.
        Hilos::$db = new WorkerManagerDbReHydrateAckTestDbContext(new DatabaseException('gone'));
        Hilos::$ac = $this->collectorHoldingAKey();
        $manager = new WorkerManagerDbReHydrateAckTestManager();

        $manager->handleDaemonMessage(new WorkerDbReHydrateMessageDTO('backup', self::ROUND));

        $this->assertSame([], Hilos::$ac->captureSignalMeta());
    }

    public function testTheReReadOnANewPeerSessionLeavesTheCollectorAlone(): void
    {
        // A re-read on a new peer session keeps the same database, so its captured cause key stays valid.
        Hilos::$db = new WorkerManagerDbReHydrateAckTestDbContext();
        Hilos::$ac = $this->collectorHoldingAKey();
        $manager = new WorkerManagerDbReHydrateAckTestManager();

        $manager->handleDaemonMessage(new WorkerDbReReadMessageDTO());

        $this->assertSame(
            [AnalyticsCollector::META_USER_ACTION_KEY => self::CAPTURED_USER_ACTION_KEY],
            Hilos::$ac->captureSignalMeta(),
        );
    }

    public function testTheWorkerReplacesItsSnapshotOnlyOnAConfirmedDatabaseReplacement(): void
    {
        $previousConfiguration = [];
        foreach (['configurations', 'databaseBindings', 'connections', 'resultSets', 'lastSql', 'closedByHand', 'transactionIndex'] as $name) {
            $property = new ReflectionProperty(Database::class, $name);
            $previousConfiguration[] = [$property, $property->getValue()];
        }
        $directory = sys_get_temp_dir() . '/hilos-rehydrate-triggers-' . getmypid();
        mkdir($directory);
        $source = $directory . '/retired_invoice_total.sql';
        try {
            Database::configure(database: 'replacement_fixture');
            JournalTriggerFiles::setPath($directory);
            $primary = Database::getDatabase(DatabaseNames::PRIMARY);
            $identity = $primary->getIdentity();
            CustomTriggerWriteColumnSource::verifyAndPublish();
            $oldSnapshot = CustomTriggerWriteColumnSource::forWrite($primary);
            self::assertInstanceOf(CustomTriggerWriteColumns::class, $oldSnapshot);

            $db = $this->createMock(HilosDbContext::class);
            $db->expects($this->exactly(3))->method('reHydrateDbBackedCollections');
            Hilos::$db = $db;

            file_put_contents($source, "-- valid from migration #1\nDROP TRIGGER IF EXISTS `retired_invoice_total`;\n");
            $manager = new WorkerManagerDbReHydrateAckTestManager();
            $manager->handleDaemonMessage(new WorkerDbReReadMessageDTO());
            self::assertSame($oldSnapshot, CustomTriggerWriteColumnSource::forWrite($primary));

            $manager->handleDaemonMessage(new WorkerDbReHydrateMessageDTO('backup', self::ROUND));
            $answer = $manager->singleAnswer();
            self::assertFalse($answer->ok);
            self::assertSame('Custom trigger files need the change log: retired_invoice_total.sql', $answer->error);
            try {
                CustomTriggerWriteColumnSource::forWrite($primary);
                self::fail('The snapshot of the replaced database is unavailable after verification fails');
            } catch (WriteNotAllowedException $failure) {
                self::assertStringContainsString('installed triggers have not been verified', $failure->getMessage());
            }

            unlink($source);
            $manager = new WorkerManagerDbReHydrateAckTestManager(static function (WorkerDbReHydratedDTO $answer) use (
                $primary,
                $oldSnapshot,
            ): void {
                self::assertTrue($answer->ok);
                $snapshot = CustomTriggerWriteColumnSource::forWrite($primary);
                self::assertInstanceOf(CustomTriggerWriteColumns::class, $snapshot);
                self::assertNotSame($oldSnapshot, $snapshot);
            });
            $manager->handleDaemonMessage(new WorkerDbReHydrateMessageDTO('backup', self::ROUND + 1));
            self::assertSame(self::ROUND + 1, $manager->singleAnswer()->round);
            self::assertSame($identity, $primary->getIdentity());
        } finally {
            try {
                if (is_file($source)) {
                    unlink($source);
                }
                rmdir($directory);
            } finally {
                foreach ($previousConfiguration as [$property, $value]) {
                    $property->setValue(null, $value);
                }
            }
        }
    }

    /** @param ?string $id The initiating call may omit the id */
    #[TestWith([null])]
    #[TestWith(['0123456789abcdef0123456789abcdef'])]
    public function testTheVerdictReachesTheAgentThatAnnouncedTheSwap(?string $id): void
    {
        $manager = new WorkerManagerDbReHydrateAckTestManager();
        $agent = $manager->hostAgent();

        $reply = new DbReHydrateCompleteDTO(
            WorkerManagerDbReHydrateAckTestAgent::AGENT_TYPE,
            false,
            ['worker #2: timeout'],
            $id,
        );
        $manager->handleDaemonMessage(WorkerDTO::factoryWorkerDTO($reply->toJson()));

        $this->assertNotNull($agent->outcome);
        $this->assertSame($id, $agent->outcome->rehydrateId);
        $this->assertFalse($agent->outcome->complete);
        $this->assertSame(['worker #2: timeout'], $agent->outcome->problems);
    }

    public function testAVerdictForAnAgentThisWorkerDoesNotHostIsDroppedAndSaidSo(): void
    {
        // Agents move between workers, and a verdict that arrives after its initiator has gone
        // must not be handed to whoever happens to answer to a similar id here. It is not dropped
        // in silence any more (HIL-694): the announcing agent has no deadline of its own left, so
        // a verdict that stops here stops a restore, and this line is the only trace of where.
        $manager = new WorkerManagerDbReHydrateAckTestManager();
        $agent = $manager->hostAgent();

        $manager->handleDaemonMessage(new DbReHydrateCompleteDTO('somebody-else', true, []));

        $this->assertNull($agent->outcome);
        $this->assertStringContainsString(
            'somebody-else',
            $this->written(),
            'The line names the agent the verdict could not reach',
        );
    }

    public function testAnUnaddressedVerdictIsDropped(): void
    {
        $manager = new WorkerManagerDbReHydrateAckTestManager();
        $agent = $manager->hostAgent();

        $manager->handleDaemonMessage(new DbReHydrateCompleteDTO(null, true, []));

        $this->assertNull($agent->outcome);
    }

    /**
     * Builds a collector holding a correlation key, which needs no database row.
     *
     * @return AnalyticsCollector Collector with a user action captured
     */
    private function collectorHoldingAKey(): AnalyticsCollector
    {
        $collector = new AnalyticsCollector();
        $collector->startUserActionCapture(self::CAPTURED_USER_ACTION_KEY);

        return $collector;
    }

    /**
     * Reads back whatever the worker wrote to the temporary log.
     *
     * @return string Log contents, empty when the worker stayed silent
     */
    private function written(): string
    {
        return (string)file_get_contents($this->logFile);
    }
}

/**
 * Worker manager with the daemon link replaced by a recorder, so the answers it sends are
 * readable without a socket.
 */
final class WorkerManagerDbReHydrateAckTestManager extends WorkerManager
{
    /** Everything this worker handed to the daemon */
    private readonly WorkerManagerDbReHydrateAckTestDaemonClient $recorder;

    /** @param (Closure(WorkerDbReHydratedDTO): void)|null $onAnswer Observation made as the acknowledgement is sent */
    public function __construct(?Closure $onAnswer = null)
    {
        parent::__construct(1);

        $this->recorder = new WorkerManagerDbReHydrateAckTestDaemonClient($onAnswer);
        $this->daemonClient = $this->recorder;
    }

    /**
     * Puts the test agent on this worker, the way a daemon start message would.
     *
     * @return WorkerManagerDbReHydrateAckTestAgent The hosted agent
     * @throws AgentCreationFailedException If the agent cannot be created
     */
    public function hostAgent(): WorkerManagerDbReHydrateAckTestAgent
    {
        $agent = $this->agentManager->createAndAddAgent(
            WorkerManagerDbReHydrateAckTestAgent::AGENT_TYPE,
            null,
        );

        return $agent instanceof WorkerManagerDbReHydrateAckTestAgent
            ? $agent
            : throw new RuntimeException('The test agent manager handed out a foreign agent.');
    }

    /**
     * @param string $id Announcement id supplied by the initiating instance
     * @return WorkerDbReHydrateMessageDTO Frame handed to the daemon link
     */
    public function announceReplacement(string $id): WorkerDbReHydrateMessageDTO
    {
        $agent = $this->hostAgent();
        Closure::bind(fn () => $this->announceDbReHydrate($id), $agent, AbstractAgent::class)();
        new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon')->invoke($this);
        $frames = $this->recorder->sent;
        if (count($frames) !== 1 || !$frames[0] instanceof WorkerDbReHydrateMessageDTO) {
            throw new RuntimeException('Expected one worker announcement.');
        }

        return $frames[0];
    }

    /**
     * @return WorkerDbReHydratedDTO The one re-hydrate answer this worker sent
     */
    public function singleAnswer(): WorkerDbReHydratedDTO
    {
        $answers = array_values(array_filter(
            $this->recorder->sent,
            static fn($sent) => $sent instanceof WorkerDbReHydratedDTO,
        ));
        if (count($answers) !== 1) {
            throw new RuntimeException('A re-hydrate announcement is answered exactly once.');
        }

        return $answers[0];
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        return new WorkerManagerDbReHydrateAckTestAgentManager();
    }
}

final class WorkerManagerDbReHydrateAckTestAgentManager extends AgentManager
{
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new WorkerManagerDbReHydrateAckTestAgent();
    }
}

/**
 * An agent that keeps the verdict it was handed, instead of acting on it.
 */
final class WorkerManagerDbReHydrateAckTestAgent extends AbstractAgent
{
    /** @var string Agent type identifier */
    public const string AGENT_TYPE = HilosAgentType::HILOS_BACKUP;

    /** The verdict this agent received, or null while it has received none */
    public ?DbReHydrateOutcome $outcome = null;

    public function onStop(): void
    {
    }

    /**
     * @param DbReHydrateOutcome $outcome Whether every process re-read, and who did not
     */
    public function onDbReHydrateComplete(DbReHydrateOutcome $outcome): void
    {
        $this->outcome = $outcome;
    }
}

/**
 * Daemon link that records what the worker sent instead of writing it to a socket.
 */
final class WorkerManagerDbReHydrateAckTestDaemonClient extends WorkerDaemonClient
{
    /** @var list<WorkerDTO|array<string, mixed>> Everything the worker handed to the daemon */
    public array $sent = [];

    /** @param (Closure(WorkerDbReHydratedDTO): void)|null $onAnswer Observation made as the acknowledgement is sent */
    public function __construct(private readonly ?Closure $onAnswer)
    {
    }

    public function isConnected(): bool
    {
        return true;
    }

    /**
     * @param WorkerDTO|array<string, mixed> $data Message the worker wants delivered
     */
    public function send(WorkerDTO|array $data): void
    {
        $this->sent[] = $data;
        if ($data instanceof WorkerDbReHydratedDTO && $this->onAnswer !== null) {
            ($this->onAnswer)($data);
        }
    }
}

/**
 * Database context whose re-read either returns or fails, without a database behind it.
 */
final class WorkerManagerDbReHydrateAckTestDbContext extends HilosDbContext
{
    /**
     * @param ?DatabaseException $failure Failure the re-read raises, or null when it succeeds
     */
    public function __construct(private readonly ?DatabaseException $failure = null)
    {
        parent::__construct();
    }

    public function configure(): void
    {
    }

    /**
     * @throws DatabaseException When the case under test is a worker that could not re-read
     */
    public function reHydrateDbBackedCollections(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
