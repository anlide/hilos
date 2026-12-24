<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeRole;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsJournalAgent;
use Hilos\Core\Analytics\AnalyticsJournalDirectory;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsJournalLosses;
use Hilos\Core\Analytics\AnalyticsLossCount;
use Hilos\Core\Analytics\AnalyticsLossReason;
use Hilos\Core\Analytics\AnalyticsSettingsCatalog;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalLoadedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalPortionSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsJournalReadySignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Command\TestOnlyCommandRegistry;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The journal agent of a node (HIL-1154): a batch becomes lines of a file, a read is answered with
 * a portion, a confirmation deletes the file, and a stop either closes the journal or - under a
 * freeze - throws it away. The test-only rotation (HIL-1858) brings the rotation by age to now.
 * A start records the end of an earlier master launch only by its free marker (HIL-2742); the lock
 * of a living master is held here by a second descriptor of this process.
 */
final class AnalyticsJournalAgentTest extends TestCase
{
    private const string NODE = 'node-1';

    private const string SENDER = 'agent:hilos_analytics_writer';

    private const string RUN_KEY = '0123456789abcdef0123456789abcdef';

    private const string OTHER_RUN_KEY = 'fedcba9876543210fedcba9876543210';

    private string $root = '';

    private string $path = '';

    private string $logDir = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/hilos-analytics-agent-' . bin2hex(random_bytes(6));
        $this->path = $this->root . '/test/' . self::NODE;
        // An agent writes its lines into a stream beside the process log, so the case reads the directory.
        $this->logDir = $this->root . '-log';
        mkdir($this->logDir);
        Logger::setLogFile($this->logDir . '/daemon.log');
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = null;
    }

    protected function tearDown(): void
    {
        Hilos::$sr = null;
        Hilos::$rt = null;
        Logger::resetLogFile();
        $this->removeTree($this->logDir);
        $this->removeTree($this->root);

        parent::tearDown();
    }

    /** @return iterable<string, array{bool, string}> Node modes and their journal directory names */
    public static function startupModes(): iterable
    {
        yield 'standalone with configured effective id' => [false, 'node'];
        yield 'cluster' => [true, self::NODE];
    }

    /**
     * @param bool $clustered Whether this node participates in a cluster
     * @param string $directory Expected node directory under APP_ENV
     */
    #[DataProvider('startupModes')]
    public function testOnStartUsesTheSharedPathAndKeepsTheEffectiveNodeId(bool $clustered, string $directory): void
    {
        $previousEnv = Hilos::$env;
        $previousCluster = Hilos::$cluster;
        $previousFs = Hilos::$fs;
        $previousSetting = Hilos::$setting;
        $previousValues = [];
        foreach ([EnvConstants::APP_ENV, EnvConstants::CLUSTER_ENABLED, EnvConstants::CLUSTER_NODE_ID,
            EnvConstants::CLUSTER_NODE_NAME, EnvConstants::CLUSTER_NODE_ROLE, EnvConstants::CLUSTER_PEER_ADVERTISE] as $key) {
            $previousValues[$key->name] = getenv($key->name);
        }

        try {
            putenv(EnvConstants::APP_ENV->name . '=test');
            putenv(EnvConstants::CLUSTER_ENABLED->name . '=' . ($clustered ? 'true' : 'false'));
            putenv(EnvConstants::CLUSTER_NODE_ID->name . '=' . self::NODE);
            putenv(EnvConstants::CLUSTER_NODE_NAME->name . '=Journal test node');
            putenv(EnvConstants::CLUSTER_NODE_ROLE->name . '=' . NodeRole::Master->value);
            putenv(EnvConstants::CLUSTER_PEER_ADVERTISE->name . '=127.0.0.1');
            Hilos::$env = new EnvAccessor();
            Hilos::$cluster = new ClusterContext();
            Hilos::$setting = null;
            Hilos::$fs = new class($this->root) extends FsContext {
                /** @param string $path Root of the fixture's node journal */
                public function __construct(string $path)
                {
                    $this->registerDirectory(self::ANALYTICS_JOURNAL, $path, DirectoryScope::NODE);
                }

                /** Registration is supplied by the fixture constructor. */
                public function configure(): void
                {
                }
            };
            $this->path = $this->root . '/test/' . $directory;
            self::assertSame($this->path, AnalyticsJournalDirectory::currentNodePath());

            $agent = new AnalyticsJournalAgent();
            $agent->onStart();
            $this->append($agent, ['{"t":"a"}']);
            $agent->onStop();

            $files = $this->files();
            self::assertCount(1, $files);
            self::assertTrue(AnalyticsJournalDirectory::isReadyName($files[0]));
            self::assertSame(self::NODE, $this->journalRecords()[0][AnalyticsJournalRecord::KEY_NODE]);
            $this->read($agent, '', 0);
            self::assertSame(self::NODE, $this->portion()->nodeId);
        } finally {
            Hilos::$env = $previousEnv;
            Hilos::$cluster = $previousCluster;
            Hilos::$fs = $previousFs;
            Hilos::$setting = $previousSetting;
            foreach ($previousValues as $key => $value) {
                putenv($key . ($value === false ? '' : '=' . $value));
            }
        }
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testABatchBecomesLinesOfTheOpenFileAndBrokenLinesAreDropped(): void
    {
        $agent = $this->startedAgent();

        $this->append($agent, ['{"t":"a"}', '', "{\"t\":\n\"b\"}", '{"t":"c"}']);

        $files = $this->files();
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.open', $files[0]);
        $lines = explode("\n", rtrim((string)file_get_contents($this->path . '/' . $files[0]), "\n"));
        $this->assertSame(['{"t":"a"}', '{"t":"c"}'], array_slice($lines, 1));
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAReadIsAnsweredWithTheOldestReadyFileAndAConfirmationDeletesIt(): void
    {
        $agent = $this->startedAgent();
        $this->append($agent, ['{"t":"a"}']);
        $agent->onStop();

        $this->read($agent, '', 0);
        $portion = $this->portion();
        $this->assertSame(self::NODE, $portion->nodeId);
        $this->assertTrue(AnalyticsJournalDirectory::isReadyName($portion->file));
        $this->assertSame(['{"t":"a"}'], array_slice($portion->lines, 1, -1));
        $this->assertSame(AnalyticsJournalRecord::TYPE_JOURNAL_END, json_decode($portion->lines[array_key_last($portion->lines)], true)['t']);
        $this->assertTrue($portion->complete);
        $this->assertFalse($portion->gone);

        $agent->onSignalAgent(
            new AgentSignalData(data: new AnalyticsJournalLoadedSignalData(self::NODE, $portion->file)),
            self::SENDER,
            HilosSignalConstants::ANALYTICS_JOURNAL_LOADED,
        );
        $this->assertSame([], $this->files());

        $this->read($agent, $portion->file, 0);
        $this->assertTrue($this->portion()->gone);

        $this->read($agent, '', 0);
        $empty = $this->portion();
        $this->assertSame('', $empty->file);
        $this->assertFalse($empty->gone);
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAnOversizedLineIsOmittedAndWarnedAboutOncePerPortion(): void
    {
        $agent = $this->startedAgent();
        $long = str_repeat('x', AnalyticsJournalRecord::MAX_LINE_BYTES + 1);
        $this->append($agent, [$long, '{"t":"small"}']);
        $agent->onStop();

        $this->read($agent, '', 0);
        $portion = $this->portion();
        $lines = $portion->lines;
        while (!$portion->complete) {
            $this->read($agent, $portion->file, $portion->nextOffset);
            $portion = $this->portion();
            $lines = [...$lines, ...$portion->lines];
        }

        $this->assertSame(['{"t":"small"}'], array_slice($lines, 1, -1));
        $warning = 'passed over 1 line(s) longer than ' . AnalyticsJournalRecord::MAX_LINE_BYTES;
        $this->assertStringContainsString($warning . " bytes in {$portion->file}", $this->agentLog());
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAnOrdinaryStopLeavesTheJournalReadyForTheWriter(): void
    {
        $agent = $this->startedAgent();
        $this->append($agent, ['{"t":"a"}']);

        $agent->onStop();

        $files = $this->files();
        $this->assertCount(1, $files);
        $this->assertTrue(AnalyticsJournalDirectory::isReadyName($files[0]));
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testSizeRotationAnnouncesAReadyFile(): void
    {
        $agent = $this->startedAgent();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
        $this->append($agent, array_fill(0, 9, str_repeat('x', 120_000)));
        $this->assertReadyNotice();
    }

    /**
     * A failed rename follows a successful append: the bytes remain in the open file and
     * must not also become a journal_unwritable loss episode.
     *
     * @throws HilosException When a frame or ready notice cannot be handled
     */
    public function testFailedRotationDoesNotCountAnAlreadyWrittenBatchAsLost(): void
    {
        $agent = $this->startedAgent();
        $this->append($agent, ['{"t":"first"}'], 1);
        $open = $this->files()[0];
        $readyPath = $this->path . '/' . substr($open, 0, -strlen('.open')) . '.jsonl';
        mkdir($readyPath);
        try {
            $large = '{"t":"' . str_repeat('x', 120_000) . '"}';
            $this->append($agent, array_fill(0, 9, $large), 9);
            self::assertStringContainsString('cannot sync or rotate', $this->agentLog());
        } finally {
            rmdir($readyPath);
        }

        $agent->step((int)floor(microtime(true) * 1000));
        $records = $this->journalRecords();
        self::assertCount(10, array_filter($records, static fn(array $record): bool => !in_array(
            $record[AnalyticsJournalRecord::KEY_TYPE],
            [AnalyticsJournalRecord::TYPE_JOURNAL, AnalyticsJournalRecord::TYPE_JOURNAL_END],
            true,
        )));
        self::assertNotContains(AnalyticsJournalRecord::TYPE_LOSS, array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        self::assertSame(10, $records[array_key_last($records)][AnalyticsJournalRecord::KEY_EVENTS]);
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAgeRotationAnnouncesAReadyFile(): void
    {
        $journal = new AnalyticsJournalDirectory($this->path, self::NODE);
        $agent = new AnalyticsJournalAgent();
        $agent->openJournal($journal, self::NODE, AnalyticsSettingsCatalog::DEFAULT_JOURNAL_MAX_BYTES);
        $journal->append(['{"t":"a"}'], 1, 1);

        $agent->onTick();
        $this->assertReadyNotice();
    }

    /**
     * The socket refuses a test-only name on production on the declaration alone, so the
     * declaration is what has to be pinned: the route is the agent's and carries the prefix.
     */
    public function testTheRotateRouteDeclaresItselfTestOnly(): void
    {
        self::assertContains(CliCommands::ANALYTICS_TEST_ROTATE, AnalyticsJournalAgent::AGENT_COMMANDS);
        self::assertTrue(TestOnlyCommandRegistry::isTestOnly(CliCommands::ANALYTICS_TEST_ROTATE));
    }

    /**
     * @throws HilosException When a frame or the command cannot be handled
     */
    public function testRotateCommandMakesTheOpenFileReadyAndTellsTheWriter(): void
    {
        $agent = $this->startedAgent();
        $this->append($agent, ['{"t":"a"}']);
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());

        $this->command($agent, CliCommands::ANALYTICS_TEST_ROTATE);

        $this->assertNextIsReadyNotice();
        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk());
        self::assertSame([AnalyticsCommandConstants::FIELD_ROTATED => true], $reply->payload);
        $files = $this->files();
        self::assertCount(1, $files);
        self::assertTrue(AnalyticsJournalDirectory::isReadyName($files[0]));
    }

    /**
     * @throws HilosException When the command cannot be handled
     */
    public function testRotateCommandWithoutAnOpenFileAnswersFalseAndTellsNobody(): void
    {
        $agent = $this->startedAgent();

        $this->command($agent, CliCommands::ANALYTICS_TEST_ROTATE);

        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk());
        self::assertSame([AnalyticsCommandConstants::FIELD_ROTATED => false], $reply->payload);
        self::assertSame([], $this->files());
    }

    /**
     * @throws HilosException When the command cannot be handled
     */
    public function testAnUnownedCommandIsAnsweredWithAnError(): void
    {
        $agent = $this->startedAgent();

        $this->command($agent, 'test:analytics:no-such-command');

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertSame('Unknown command: test:analytics:no-such-command', $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    /**
     * @throws HilosException When the command cannot be handled
     */
    public function testRotateCommandOnAJournalThatCannotStartIsRefused(): void
    {
        mkdir($this->root);
        file_put_contents($this->root . '/test', 'blocks the journal directory');
        $agent = new AnalyticsJournalAgent();
        $agent->openJournal(new AnalyticsJournalDirectory($this->path, self::NODE), self::NODE, AnalyticsSettingsCatalog::DEFAULT_JOURNAL_MAX_BYTES);

        $this->command($agent, CliCommands::ANALYTICS_TEST_ROTATE);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertSame('Analytics journal is not writable on this node', $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    /**
     * A failed rename is said the way the tick says it, and the caller hears it instead of a timeout.
     *
     * @throws HilosException When a frame or the command cannot be handled
     */
    public function testAFailedRotateCommandIsSaidAndAnsweredWithItsFailure(): void
    {
        $agent = $this->startedAgent();
        $this->append($agent, ['{"t":"a"}']);
        $open = $this->files()[0];
        $readyPath = $this->path . '/' . substr($open, 0, -strlen('.open')) . '.jsonl';
        mkdir($readyPath);
        try {
            $this->command($agent, CliCommands::ANALYTICS_TEST_ROTATE);
        } finally {
            rmdir($readyPath);
        }

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertStringStartsWith('Analytics journal rotation failed: ', (string)$reply->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertStringContainsString('cannot sync or rotate', $this->agentLog());
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testStartAnnouncesFilesLeftReadyByAnEarlierLife(): void
    {
        $journal = new AnalyticsJournalDirectory($this->path, self::NODE);
        $journal->start();
        $journal->append(['{"t":"a"}'], 1, 1);
        $journal->rotate(1);

        $this->startedAgent();
        $this->assertReadyNotice();
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAFailedStartRetriesAndAnnouncesTheFilesItThenFinds(): void
    {
        mkdir($this->root);
        file_put_contents($this->root . '/test', 'blocks the journal directory');
        $agent = new AnalyticsJournalAgent();
        $agent->openJournal(new AnalyticsJournalDirectory($this->path, self::NODE), self::NODE, AnalyticsSettingsCatalog::DEFAULT_JOURNAL_MAX_BYTES);
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());

        unlink($this->root . '/test');
        $journal = new AnalyticsJournalDirectory($this->path, self::NODE);
        $journal->start();
        $journal->append(['{"t":"a"}'], 1, 1);
        $journal->rotate(1);

        $agent->onTick();
        $this->assertReadyNotice();
    }

    /**
     * @throws HilosException When a frame cannot be handled
     */
    public function testAStopUnderTheFreezeThrowsTheWholeJournalAway(): void
    {
        $agent = $this->startedAgent();
        $this->append($agent, ['{"t":"a"}']);
        $agent->onStop();
        $agent = $this->startedAgent();
        $this->append($agent, ['{"t":"b"}'], 1, [
            new AnalyticsLossCount(AnalyticsLossReason::PAYLOAD_DROPPED, 1, 10, 20),
        ]);

        $this->freeze(ProtectedModeRuntime::PHASE_ACTIVATING);
        $agent->onStop();

        $files = $this->files();
        $this->assertCount(1, $files);
        $this->assertTrue(AnalyticsJournalDirectory::isReadyName($files[0]));
        $records = array_map(
            static fn(string $line): array => (array)json_decode($line, true),
            array_filter(explode("\n", (string)file_get_contents($this->path . '/' . $files[0]))),
        );
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_JOURNAL,
            AnalyticsJournalRecord::TYPE_LOSS,
            AnalyticsJournalRecord::TYPE_LOSS,
            AnalyticsJournalRecord::TYPE_JOURNAL_END,
        ], array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertSame(2, $records[1][AnalyticsJournalRecord::KEY_EVENTS]);
        $this->assertSame('restore', $records[1][AnalyticsJournalRecord::KEY_REASON]);
        $this->assertSame('payload_dropped', $records[2][AnalyticsJournalRecord::KEY_REASON]);
        $this->assertFileDoesNotExist($this->path . '/losses.json');
        $this->assertStringContainsString('2 file(s) of this node thrown away', $this->agentLog());
    }

    /**
     * @throws HilosException When a frame or ready notice cannot be handled
     */
    public function testCeilingDropsNewBatchesButAClosedLossWritesPastIt(): void
    {
        $agent = $this->startedAgent(1);
        $this->append($agent, ['{"t":"first"}'], 1);
        $this->append($agent, ['{"t":"second"}'], 1, [
            new AnalyticsLossCount(AnalyticsLossReason::PAYLOAD_DROPPED, 1, 10, 10),
        ]);
        $this->append($agent, ['{"t":"third"}'], 1);

        $nowMs = (int)floor(microtime(true) * 1000);
        $agent->step($nowMs + AnalyticsJournalLosses::QUIET_MS + 1);
        $agent->onStop();

        $records = $this->journalRecords();
        self::assertContains('first', array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        self::assertNotContains('second', array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        self::assertNotContains('third', array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        $losses = array_values(array_filter($records, static fn(array $record): bool => $record['t'] === AnalyticsJournalRecord::TYPE_LOSS));
        $counts = array_map(static fn(array $record): array => [$record['reason'], $record['events']], $losses);
        sort($counts);
        self::assertSame([
            ['journal_full', 2],
            ['payload_dropped', 1],
        ], $counts);
        self::assertSame(1, substr_count($this->agentLog(), 'at its ceiling of 1 bytes'));
        self::assertStringContainsString('closed with 2 event(s)', $this->agentLog());
        self::assertFileDoesNotExist($this->path . '/losses.json');
    }

    /**
     * @throws HilosException When a saved count cannot be written or reopened
     */
    public function testStartClosesEpisodesSavedByThePreviousLife(): void
    {
        $journal = new AnalyticsJournalDirectory($this->path, self::NODE);
        $journal->start();
        $losses = new AnalyticsJournalLosses();
        $losses->add(new AnalyticsLossCount(AnalyticsLossReason::JOURNAL_UNWRITABLE, 3, 10, 20), 20);
        $journal->writeLossState($losses->toJson());

        $agent = $this->startedAgent();
        self::assertFileDoesNotExist($this->path . '/losses.json');
        $agent->onStop();

        $records = $this->journalRecords();
        $closed = array_values(array_filter($records, static fn(array $record): bool => $record['t'] === AnalyticsJournalRecord::TYPE_LOSS));
        self::assertSame('journal_unwritable', $closed[0]['reason']);
        self::assertSame(3, $closed[0]['events']);
    }

    /**
     * @throws HilosException When a failed start or later write cannot be handled
     */
    public function testFailedDirectoryStartCountsTheBatchItCouldNotWrite(): void
    {
        mkdir($this->root);
        file_put_contents($this->root . '/test', 'blocks the journal directory');
        $agent = new AnalyticsJournalAgent();
        $agent->openJournal(new AnalyticsJournalDirectory($this->path, self::NODE), self::NODE, 1);
        $this->append($agent, ['{"t":"lost"}'], 1);

        unlink($this->root . '/test');
        $nowMs = (int)floor(microtime(true) * 1000);
        $agent->step($nowMs + AnalyticsJournalLosses::QUIET_MS + 1);
        $agent->onStop();

        $records = $this->journalRecords();
        $closed = array_values(array_filter($records, static fn(array $record): bool => $record['t'] === AnalyticsJournalRecord::TYPE_LOSS));
        self::assertSame('journal_unwritable', $closed[0]['reason']);
        self::assertSame(1, $closed[0]['events']);
    }

    /**
     * @throws HilosException When the journal cannot be opened or ticked
     */
    public function testUnreadableCeilingRetainsTheLastValueAndReportsOnce(): void
    {
        $previous = Hilos::$setting;
        $settings = new class(AnalyticsSettingsCatalog::class) extends SettingsAccessor {
            public int $value = AnalyticsJournalDirectory::ROTATE_BYTES;

            public function effectiveValueFor(string $key): mixed
            {
                return $this->value;
            }
        };
        Hilos::$setting = $settings;
        try {
            $agent = new AnalyticsJournalAgent();
            $agent->openJournal(new AnalyticsJournalDirectory($this->path, self::NODE), self::NODE);
            $settings->value = 1;
            $nowMs = (int)floor(microtime(true) * 1000);
            $agent->step($nowMs + 5000);
            $agent->step($nowMs + 10000);
            self::assertSame(1, substr_count($this->agentLog(), 'cannot read its ceiling'));
            $this->append($agent, ['{"t":"kept"}'], 1);
            self::assertContains('kept', array_column($this->journalRecords(), AnalyticsJournalRecord::KEY_TYPE));
        } finally {
            Hilos::$setting = $previous;
        }
    }

    /**
     * A restart of the agent under a living master meets the marker held, and says nothing about the launch.
     */
    public function testARestartUnderALivingMasterRecordsNoEndOfItsLaunch(): void
    {
        $marker = $this->leaveMarker(self::RUN_KEY);
        $master = fopen($marker, 'r');
        self::assertIsResource($master);
        self::assertTrue(flock($master, LOCK_EX | LOCK_NB));

        try {
            $this->startedAgent()->onStop();
            $agent = $this->startedAgent();

            self::assertSame([basename($marker)], $this->files());
            self::assertNull(Hilos::$sr?->getNextQueuedSignal());
            self::assertSame('', $this->agentLog());
        } finally {
            fclose($master);
        }

        $agent->onStop();
        $this->startedAgent();
        self::assertSame([self::RUN_KEY], array_column($this->runEnds(), AnalyticsJournalRecord::KEY_RUN_KEY));
    }

    /** @return iterable<string, array{list<string>}> Launches whose free markers the crash left */
    public static function crashedLaunches(): iterable
    {
        yield 'a torn file alone' => [[]];
        yield 'one free marker' => [[self::RUN_KEY]];
        yield 'markers of two launches' => [[self::RUN_KEY, self::OTHER_RUN_KEY]];
    }

    /**
     * A crash leaves the open file torn; only the free marker of a launch proves that it ended.
     *
     * @param list<string> $runKeys Launches whose markers were left
     */
    #[DataProvider('crashedLaunches')]
    public function testAfterACrashOnlyAFreeMarkerRecordsTheEndAndTheWriterIsToldOnce(array $runKeys): void
    {
        $previous = new AnalyticsJournalDirectory($this->path, self::NODE);
        $previous->start();
        $previous->append(['{"t":"a"}'], 1, 1);
        $ready = $previous->rotate(1);
        $opening = AnalyticsJournalRecord::encode(AnalyticsJournalRecord::wsConnectionOpen('accept', null, 2, self::RUN_KEY));
        $previous->append([(string)$opening], 1, 2);
        file_put_contents($this->path . '/' . current(preg_grep('/\.open$/', $this->files())), '{"t":"ws_conn', FILE_APPEND);
        foreach ($runKeys as $runKey) {
            $this->leaveMarker($runKey);
        }

        $before = (int)floor(microtime(true) * 1000);
        $agent = $this->startedAgent();
        $after = (int)floor(microtime(true) * 1000);

        $this->assertReadyNotice();
        self::assertSame([], preg_grep('/\.jsonl$/', $this->files(), PREG_GREP_INVERT), 'no marker and no open file is left');
        $ends = $this->runEnds();
        self::assertSame($runKeys, array_column($ends, AnalyticsJournalRecord::KEY_RUN_KEY));
        foreach ($ends as $end) {
            self::assertGreaterThanOrEqual($before, $end[AnalyticsJournalRecord::KEY_TS]);
            self::assertLessThanOrEqual($after, $end[AnalyticsJournalRecord::KEY_TS]);
        }
        $summaries = array_filter(
            $this->journalRecords(),
            static fn(array $record): bool => ($record[AnalyticsJournalRecord::KEY_TYPE] ?? null) === AnalyticsJournalRecord::TYPE_JOURNAL_END,
        );
        self::assertSame(array_fill(0, 2 + count($runKeys), 1), array_column($summaries, AnalyticsJournalRecord::KEY_EVENTS));

        $this->read($agent, '', 0);
        self::assertSame($ready, $this->portion()->file, 'the queue of the earlier life is read from its beginning');
    }

    /** A marker the start could not turn into a record stays, is no loss, and is recorded by a later start. */
    public function testAMarkerThatCouldNotBeRecordedWaitsForTheNextStart(): void
    {
        $previous = $this->startedAgent();
        $this->append($previous, ['{"t":"a"}']);
        $previous->onStop();
        $marker = $this->leaveMarker(self::RUN_KEY);

        $this->startedAgent(1)->onStop();
        $this->assertReadyNotice();
        self::assertFileExists($marker);
        self::assertSame([], $this->runEnds());

        // A directory under a marker's name cannot be read: said once, and the start goes on past it.
        $unreadable = $this->path . '/ws-run-' . str_repeat('0', 32) . '.lock';
        mkdir($unreadable);
        $agent = $this->startedAgent();
        $this->assertReadyNotice();
        self::assertFileDoesNotExist($marker);
        self::assertSame([self::RUN_KEY], array_column($this->runEnds(), AnalyticsJournalRecord::KEY_RUN_KEY));
        self::assertDirectoryExists($unreadable);
        self::assertSame(1, substr_count($this->agentLog(), 'cannot record the end of an earlier master launch'));

        $this->append($agent, ['{"t":"b"}']);
        $agent->onStop();
        $types = array_column($this->journalRecords(), AnalyticsJournalRecord::KEY_TYPE);
        self::assertContains('b', $types, 'the journal works on');
        self::assertNotContains(AnalyticsJournalRecord::TYPE_LOSS, $types);
    }

    /** Neither a start under the freeze nor one made on the way out judges a marker; the next real start does. */
    public function testAStartUnderTheFreezeOrOnTheWayOutLeavesTheMarkerAlone(): void
    {
        $marker = $this->leaveMarker(self::RUN_KEY);
        $this->freeze(ProtectedModeRuntime::PHASE_ACTIVE);
        $this->startedAgent();
        self::assertSame([basename($marker)], $this->files());
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        Hilos::$rt = null;

        rename($this->path, $this->path . '-aside');
        file_put_contents($this->path, 'blocks the journal directory');
        $leaving = new AnalyticsJournalAgent();
        $leaving->openJournal(
            new AnalyticsJournalDirectory($this->path, self::NODE),
            self::NODE,
            AnalyticsSettingsCatalog::DEFAULT_JOURNAL_MAX_BYTES,
        );
        unlink($this->path);
        rename($this->path . '-aside', $this->path);
        $leaving->onStop();
        self::assertSame([basename($marker)], $this->files());
        self::assertNull(Hilos::$sr?->getNextQueuedSignal());

        $this->startedAgent();
        $this->assertReadyNotice();
        self::assertFileDoesNotExist($marker);
        self::assertSame([self::RUN_KEY], array_column($this->runEnds(), AnalyticsJournalRecord::KEY_RUN_KEY));
    }

    /**
     * @return AnalyticsJournalAgent An agent over this case's journal, started
     */
    private function startedAgent(?int $ceilingBytes = null): AnalyticsJournalAgent
    {
        $agent = new AnalyticsJournalAgent();
        $agent->openJournal(
            new AnalyticsJournalDirectory($this->path, self::NODE),
            self::NODE,
            $ceilingBytes ?? AnalyticsSettingsCatalog::DEFAULT_JOURNAL_MAX_BYTES,
        );

        return $agent;
    }

    /**
     * @param AnalyticsJournalAgent $agent Agent to hand the batch to
     * @param list<string> $lines Lines of the batch
     * @param ?int $events Event count when not equal to the line count
     * @param list<AnalyticsLossCount> $losses Source losses
     * @throws HilosException When the frame cannot be handled
     */
    private function append(AnalyticsJournalAgent $agent, array $lines, ?int $events = null, array $losses = []): void
    {
        $agent->onSignalAgent(
            new AgentSignalData(data: new AnalyticsJournalAppendSignalData($lines, $events ?? count($lines), $losses)),
            'worker',
            HilosSignalConstants::ANALYTICS_JOURNAL_APPEND,
        );
    }

    /**
     * @param AnalyticsJournalAgent $agent Agent to drive
     * @param string $command Command-channel wire name to send, with an empty payload
     */
    private function command(AnalyticsJournalAgent $agent, string $command): void
    {
        $agent->onSignalCommand(new CommandRequestDTO(correlationId: 'corr-1', command: $command, payload: []), '', '');
    }

    /**
     * Takes the single reply the agent queued last and fails the test when it queued none.
     *
     * @return CommandReplyDTO The queued reply
     */
    private function consumeReply(): CommandReplyDTO
    {
        $signal = Hilos::$sr?->getNextQueuedSignal();
        self::assertNotNull($signal, 'Every command branch answers exactly once');
        self::assertInstanceOf(CommandReplyDTO::class, $signal->data);
        self::assertNull(Hilos::$sr?->getNextQueuedSignal(), 'Nothing follows the reply');

        return $signal->data;
    }

    /**
     * @param AnalyticsJournalAgent $agent Agent to ask
     * @param string $file File to read, '' for the oldest
     * @param int $offset Offset to read from
     * @throws HilosException When the frame cannot be handled
     */
    private function read(AnalyticsJournalAgent $agent, string $file, int $offset): void
    {
        $agent->onSignalAgent(
            new AgentSignalData(data: new AnalyticsJournalReadSignalData(self::NODE, $file, $offset)),
            self::SENDER,
            HilosSignalConstants::ANALYTICS_JOURNAL_READ,
        );
    }

    /**
     * @return AnalyticsJournalPortionSignalData The answer the agent queued to the writer
     */
    private function portion(): AnalyticsJournalPortionSignalData
    {
        $signal = Hilos::$sr?->getNextQueuedSignal();

        $this->assertNotNull($signal, 'The read was not answered');
        $this->assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_PORTION, $signal->signalName->getName());
        $this->assertInstanceOf(AgentSignalData::class, $signal->data);
        $this->assertInstanceOf(AnalyticsJournalPortionSignalData::class, $signal->data->data);

        return $signal->data->data;
    }

    private function assertReadyNotice(): void
    {
        $this->assertNextIsReadyNotice();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    private function assertNextIsReadyNotice(): void
    {
        $signal = Hilos::$sr?->getNextQueuedSignal();
        $this->assertNotNull($signal);
        $this->assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_READY, $signal->signalName->getName());
        $this->assertInstanceOf(AgentSignalData::class, $signal->data);
        $this->assertInstanceOf(AnalyticsJournalReadySignalData::class, $signal->data->data);
        $this->assertSame(self::NODE, $signal->data->data->nodeId);
        $this->assertSame(self::NODE, AnalyticsJournalReadySignalData::fromArray($signal->data->data->toArray())->nodeId);
    }

    /**
     * @return string Every line the agent logged, whatever stream file it went to
     */
    private function agentLog(): string
    {
        $log = '';
        foreach (array_diff((array)scandir($this->logDir), ['.', '..']) as $entry) {
            $log .= (string)file_get_contents($this->logDir . '/' . $entry);
        }

        return $log;
    }

    /**
     * @param string $phase Freeze phase to mount
     */
    private function freeze(string $phase): void
    {
        Hilos::$rt = new AnalyticsJournalAgentTestRtContext();
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::fromRow([
            ProtectedModeRuntime::phase => $phase,
            ProtectedModeRuntime::passHashes => [],
            ProtectedModeRuntime::admittedSessionTokenHashes => [],
            ProtectedModeRuntime::circleSessionTokenHashes => [],
            ProtectedModeRuntime::circleNamedCount => 0,
            ProtectedModeRuntime::circlePhotographed => false,
            ProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /**
     * @return list<string> Files of the journal's subdirectory, sorted
     */
    private function files(): array
    {
        $files = array_values(array_diff((array)scandir($this->path), ['.', '..']));
        sort($files);

        return $files;
    }

    /**
     * @return list<array<string, mixed>> Decoded records of this node's open and ready files; a torn line is an empty one
     */
    private function journalRecords(): array
    {
        $records = [];
        foreach ($this->files() as $file) {
            if (!str_ends_with($file, '.open') && !AnalyticsJournalDirectory::isReadyName($file)) {
                continue;
            }

            foreach (array_filter(explode("\n", (string)file_get_contents($this->path . '/' . $file))) as $line) {
                $records[] = (array)json_decode($line, true);
            }
        }

        return $records;
    }

    /**
     * @return list<array<string, mixed>> Records that end a master launch, in file order
     */
    private function runEnds(): array
    {
        return array_values(array_filter(
            $this->journalRecords(),
            static fn(array $record): bool => ($record[AnalyticsJournalRecord::KEY_TYPE] ?? null) === AnalyticsJournalRecord::TYPE_WS_RUN_END,
        ));
    }

    /**
     * Leaves the published marker of a master launch, its lock free.
     *
     * @param string $runKey Key of the launch
     * @return string Absolute path of the marker
     */
    private function leaveMarker(string $runKey): string
    {
        if (!is_dir($this->path)) {
            mkdir($this->path, 0700, true);
        }
        $marker = $this->path . '/ws-run-' . $runKey . '.lock';
        file_put_contents($marker, '{"node":"' . self::NODE . '","runKey":"' . $runKey . '"}');

        return $marker;
    }

    /**
     * @param string $path Directory to remove with everything under it
     */
    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (array_diff((array)scandir($path), ['.', '..']) as $entry) {
            $child = $path . '/' . $entry;
            is_dir($child) ? $this->removeTree($child) : unlink($child);
        }

        rmdir($path);
    }
}

/**
 * Runtime context that registers no project state: the framework mount supplies the freeze row.
 */
final class AnalyticsJournalAgentTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}
