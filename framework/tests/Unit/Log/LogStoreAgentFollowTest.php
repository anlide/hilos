<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Log;

use Generator;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\LogRotationConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Log\DTO\LogsFollowStartSignalData;
use Hilos\Log\DTO\LogsFollowStopSignalData;
use Hilos\Log\DTO\LogsLinesAppendedSignalData;
use Hilos\Log\DaemonRawStream;
use Hilos\Log\LogCommandConstants;
use Hilos\Log\LogFollowWatcher;
use Hilos\Log\LogStoreAgent;
use Hilos\Pages\Logs\DTO\LogsReadLinesReplyDTO;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosConnections as StateHilosConnections;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Fixtures\WireContractSide;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Tests the owner's half of following a live log file (HIL-389).
 *
 * The agent is the only process that may touch the file, so everything a follow means happens
 * here: it takes the end of the file's last whole line as the position to continue from, and once
 * a round it says the ONE thing that happened since - lines arrived, the file was replaced, the
 * viewer fell too far behind, or the follow ended. A round with nothing to say sends nothing,
 * which is why the cases below assert absence as often as presence: a frame per second per viewer
 * would be traffic and blocking file I/O spent on saying that nothing occurred.
 *
 * The round is driven directly rather than through {@see LogStoreAgent::onTick()}, the way the
 * walks are: the tick is a clock, and a test of what a round reads should not have to wait one.
 *
 * The owner's own rotation (HIL-2565) is the real rotator over the fixture directory, reached
 * through the test-only rotate command of an agent started the way a node starts it, with one
 * axis on and never due by itself: the very attempt an axis makes, without a sleep and without
 * a rename by hand standing in for it. A rename by hand is the other kind of rotation - somebody
 * else's - and the cases above keep it.
 */
final class LogStoreAgentFollowTest extends TestCase
{
    /** @var string Accept key of the viewer the frames are addressed to */
    private const string ACCEPT_KEY = 'ak-logs-follow-1';

    /** @var string Accept key of a second viewer of the same file */
    private const string OTHER_ACCEPT_KEY = 'ak-logs-follow-2';

    /** @var string Request id of the start, which is also the id of the follow */
    private const string REQUEST_ID = 'req-follow-1';

    /** @var string Request id of the second viewer's start */
    private const string OTHER_REQUEST_ID = 'req-follow-2';

    /** @var string Live file every case follows */
    private const string STREAM = 'worker-0.log';

    /** @var string Worker error stream used to prove filename-based classification */
    private const string ERROR_STREAM = 'worker-regular-1.error.log';

    /** @var string Age axis the rotation cases arm: on, so the command may rotate, and an hour away from firing */
    private const string MAX_AGE_SECONDS = '3600';

    private string $dir = '';

    private string $logFile = '';

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hilos-logstore-follow-' . uniqid('', true);
        if (!mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            $this->fail("Could not create fixture directory: {$this->dir}");
        }
        // Outside the fixture on purpose: the agent logs into the very directory it reads.
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-logstore-follow-journal');
        Logger::setLogFile($this->logFile);

        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        Hilos::$env = new EnvAccessor();
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->dir . '/daemon.log');
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = new FollowRtContext();
        Hilos::$rt->configure();
        $this->connect(self::ACCEPT_KEY);
    }

    protected function tearDown(): void
    {
        foreach ([
            EnvConstants::DAEMON_LOG_FILE,
            EnvConstants::DAEMON_ERROR_LOG_FILE,
            EnvConstants::LOG_ROTATION_MAX_AGE_SECONDS,
            EnvConstants::LOG_ROTATION_MAX_LIVE_SIZE_BYTES,
            EnvConstants::LOG_ROTATION_CRON,
        ] as $key) {
            putenv($key->name);
        }
        if ($this->previousEnv !== null) {
            Hilos::$env = $this->previousEnv;
        }
        Hilos::$rt = null;
        Hilos::$sr = null;
        Logger::resetLogFile();
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
        $this->removeTree($this->dir);

        parent::tearDown();
    }

    public function testAppendedLinesWireContract(): void
    {
        WireContract::read('frame/logs_lines_appended.json')->prove([
            'append' => fn (WireContractCase $case) => $this->assertFollowFrame($case, function (LogStoreAgent $agent): void {
                $this->append("[2026-08-01T00:00:01.000Z] next entry\n");
                $agent->pushAppendedLines();
            }),
            'rotate' => fn (WireContractCase $case) => $this->assertFollowFrame($case, function (LogStoreAgent $agent): void {
                rename($this->path(), $this->path() . '.rotated');
                $this->write("[2026-08-01T00:00:02.000Z] new file\n");
                $agent->pushAppendedLines();
            }),
            'skip' => fn (WireContractCase $case) => $this->assertFollowFrame($case, function (LogStoreAgent $agent): void {
                $this->append(str_repeat("x\n", 550000));
                $agent->pushAppendedLines();
            }),
            'stop' => fn (WireContractCase $case) => $this->assertFollowFrame($case, function (LogStoreAgent $agent): void {
                $agent->onSignalAgent(
                    new AgentSignalData(new LogsFollowStopSignalData('', self::ACCEPT_KEY)),
                    'agent',
                    HilosSignalConstants::LOGS_AGENT_FOLLOW_STOP,
                );
            }),
        ]);
    }

    public function testTheStartAnswersWithTheEndOfTheFileAndFollowsOnFromExactlyThere(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] before the follow\n");
        $agent = $this->following();

        $reply = $this->acked(self::REQUEST_ID);
        $this->assertTrue($reply[LogsReadLinesReplyDTO::readable]);
        $this->assertSame(
            ['before the follow'],
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
        $this->assertSame($this->fileLabel(), $reply[LogsReadLinesReplyDTO::fileId], 'Earlier sends this label back with its cursor');

        $this->append("[2026-08-01T00:00:01.000Z] after the follow\n");
        $agent->pushAppendedLines();

        $frame = $this->frame(self::ACCEPT_KEY);
        $this->assertSame(self::REQUEST_ID, $frame->followId, 'A frame is stamped with the id of its follow');
        $this->assertSame(
            ['after the follow'],
            array_column($frame->lines, LogsReadLinesReplyDTO::text),
        );
        $this->assertFalse($frame->rotated);
        $this->assertNull($frame->skippedBytes);
        $this->assertFalse($frame->stopped);
    }

    /**
     * The raw size of a file being written may fall inside a line its writer has not finished. The
     * follow starts where the first page's last whole line ends, so that line is on neither side of
     * the start twice: it is not on the page, and it arrives whole once its newline does (HIL-2564).
     */
    public function testAStartInsideAnUnfinishedLineSendsThatLineWholeOnceItEnds(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] finished\n[2026-08-01T00:00:01.000Z] half writ");
        $agent = $this->following();

        $this->assertSame(
            ['finished'],
            array_column($this->acked(self::REQUEST_ID)[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );

        $this->append("ten\n");
        $agent->pushAppendedLines();

        $frame = $this->frame(self::ACCEPT_KEY);
        $this->assertSame(['half written'], array_column($frame->lines, LogsReadLinesReplyDTO::text));
        $this->assertNull($frame->skippedBytes);

        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'The line was sent once and nothing else was written');
    }

    /**
     * A filter that matches nothing still reads the first page to the end of the file, and that end
     * is where the follow goes on from - not the start of the file, which would leave the viewer
     * a backlog to be jumped over on the very next round.
     */
    public function testAFilteredStartWithoutAMatchOnALargeFileStaysSilentUntilTheFileGrows(): void
    {
        $this->write(str_repeat("[2026-08-01T00:00:00.000Z] nothing to see\n", 30000));
        $agent = $this->following(level: Logger::LEVEL_ERROR);

        $reply = $this->acked(self::REQUEST_ID);
        $this->assertTrue($reply[LogsReadLinesReplyDTO::readable]);
        $this->assertSame([], $reply[LogsReadLinesReplyDTO::lines]);

        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'Nothing was written after the start, so nothing was skipped');
    }

    /**
     * The fragment a crashed daemon left in its raw output has no newline, and the next daemon
     * appends to the same file. Neither half is a line on its own: the fragment is not on the first
     * page, and once the next daemon ends a line the two come as the one line the file now holds.
     */
    public function testACrashedDaemonFragmentInTheRawStreamArrivesGluedToTheNextLine(): void
    {
        $raw = DaemonRawStream::pathFor('daemon.log');
        $this->write("PHP Warning:  an earlier warning\nPHP Fatal error:  Allowed memory size exhausted in", $raw);
        $agent = $this->following(stream: $raw);

        $this->assertSame(
            ['PHP Warning:  an earlier warning'],
            array_column($this->acked(self::REQUEST_ID)[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );

        $this->append("PHP Warning:  the next daemon speaks\n", $raw);
        $agent->pushAppendedLines();

        $this->assertSame(
            ['PHP Fatal error:  Allowed memory size exhausted inPHP Warning:  the next daemon speaks'],
            array_column($this->frame(self::ACCEPT_KEY)->lines, LogsReadLinesReplyDTO::text),
        );
    }

    public function testAViewerFollowHidesTheFirstPageAndEachAppendedLine(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] private before\n");
        $agent = $this->following(hideText: true);

        $first = $this->acked(self::REQUEST_ID)[LogsReadLinesReplyDTO::lines];
        $this->assertSame(HiddenValue::mark(), $first[0][LogsReadLinesReplyDTO::text]);
        $this->assertSame('2026-08-01T00:00:00.000Z', $first[0][LogsReadLinesReplyDTO::time]);

        $this->append("[2026-08-01T00:00:01.000Z] WARNING: private after\nprivate continuation\n");
        $agent->pushAppendedLines();

        $frame = $this->frame(self::ACCEPT_KEY);
        $this->assertSame([HiddenValue::mark(), HiddenValue::mark()], array_column($frame->lines, LogsReadLinesReplyDTO::text));
        $this->assertSame(['2026-08-01T00:00:01.000Z', null], array_column($frame->lines, LogsReadLinesReplyDTO::time));
        $this->assertSame([Logger::LEVEL_WARNING, Logger::LEVEL_WARNING], array_column($frame->lines, LogsReadLinesReplyDTO::level));
        $this->assertFalse($frame->rotated);
        $this->assertNull($frame->skippedBytes);
    }

    public function testAFollowStartedInsideAnEntryGivesItsTailTheLevelOfItsHead(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] ERROR: before the follow\n");
        $agent = $this->following(level: Logger::LEVEL_ERROR);
        $this->acked(self::REQUEST_ID);

        $this->append("#0 first frame\n#1 second frame\n");
        $agent->pushAppendedLines();

        $this->assertSame(
            [Logger::LEVEL_ERROR, Logger::LEVEL_ERROR],
            array_column($this->frame(self::ACCEPT_KEY)->lines, LogsReadLinesReplyDTO::level),
        );
    }

    public function testAFollowedWorkerErrorStreamIsErrorFromItsFirstLine(): void
    {
        $this->write('', self::ERROR_STREAM);
        $agent = $this->following(level: Logger::LEVEL_ERROR, stream: self::ERROR_STREAM);
        $this->acked(self::REQUEST_ID);

        $this->append("[2026-08-01T00:00:00.000Z] worker failure\n", self::ERROR_STREAM);
        $agent->pushAppendedLines();

        $this->assertSame(
            [Logger::LEVEL_ERROR],
            array_column($this->frame(self::ACCEPT_KEY)->lines, LogsReadLinesReplyDTO::level),
        );
    }

    public function testAFileThatGainedNothingProducesNoFrameAtAll(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] quiet\n");
        $agent = $this->following();
        $this->acked(self::REQUEST_ID);

        $agent->pushAppendedLines();

        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'Silence is the answer when nothing was written');
    }

    /**
     * Rotation renames the live file away whole and the writer opens a new one under the same
     * name. The follow goes on by NAME, so the viewer keeps its tail across the outage it is
     * probably watching - it just has to be told the ground moved.
     */
    public function testAFileCarriedOffByRotationRestartsTheFollowAtTheStartOfTheNewOne(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] before rotation\n");
        $agent = $this->following();
        $this->acked(self::REQUEST_ID);

        rename($this->path(), $this->dir . DIRECTORY_SEPARATOR . 'worker-0.log.rotated');
        $this->write("[2026-08-01T00:00:02.000Z] after rotation\n");
        $agent->pushAppendedLines();

        $rotated = $this->frame(self::ACCEPT_KEY);
        $this->assertTrue($rotated->rotated);
        $this->assertSame([], $rotated->lines, 'The rotation is its own frame; the new lines follow');

        $agent->pushAppendedLines();
        $this->assertSame(
            ['after rotation'],
            array_column($this->frame(self::ACCEPT_KEY)->lines, LogsReadLinesReplyDTO::text),
        );
    }

    public function testATruncatedFileIsReadTheSameWayAsARotatedOne(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] a long first line that will be cut away\n");
        $agent = $this->following();
        $this->acked(self::REQUEST_ID);

        $this->write("[2026-08-01T00:00:01.000Z] short\n");
        $agent->pushAppendedLines();

        $this->assertTrue($this->frame(self::ACCEPT_KEY)->rotated);
    }

    /**
     * Lines written after the viewer's last round and before the owner's rotation are in the file
     * the rotation moved. The viewer reads them there first, is told of the rotation only then, and
     * starts the new file from its first line.
     */
    public function testLinesWrittenBeforeTheOwnersRotationArriveBeforeTheRotationAndTheNewFileAfterIt(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] before the follow\n");
        $agent = $this->startedFollowing();

        $this->append("[2026-08-01T00:00:01.000Z] written before the rotation\n");
        $this->assertSame([LogCommandConstants::FIELD_MOVED => 1], $this->rotate($agent)->payload);
        $this->write("[2026-08-01T00:00:02.000Z] new\n");

        $agent->pushAppendedLines();
        $this->assertSame(['written before the rotation'], $this->texts($this->frame(self::ACCEPT_KEY)));
        $agent->pushAppendedLines();
        $rotated = $this->frame(self::ACCEPT_KEY);
        $this->assertTrue($rotated->rotated, 'The rotation is told once the old file is read to its end');
        $this->assertSame([], $rotated->lines);
        $agent->pushAppendedLines();
        $this->assertSame(['new'], $this->texts($this->frame(self::ACCEPT_KEY)));
        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    /**
     * The new file outgrows the old position before the next round. By size alone that would read
     * as more lines of the same file, from the middle of the new one; the held file says otherwise.
     */
    public function testANewFileLongerThanTheOldPositionIsReadFromItsStartWithItsFirstLineOnce(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] old\n");
        $agent = $this->startedFollowing();

        $this->assertSame([LogCommandConstants::FIELD_MOVED => 1], $this->rotate($agent)->payload);
        $this->write(
            "[2026-08-01T00:00:01.000Z] the first line of the new file\n"
            . "[2026-08-01T00:00:02.000Z] the second line of the new file\n",
        );

        $agent->pushAppendedLines();
        $this->assertTrue($this->frame(self::ACCEPT_KEY)->rotated, 'Nothing was left in the old file');
        $agent->pushAppendedLines();
        $this->assertSame(
            ['the first line of the new file', 'the second line of the new file'],
            $this->texts($this->frame(self::ACCEPT_KEY)),
        );
        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    /**
     * The batch carrier may move the batch to another volume right after the rotation, which
     * removes the file under the batch's name. The open handle still reads it to its end.
     */
    public function testAFileRemovedFromTheBatchRightAfterTheRotationIsStillReadToItsEnd(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->startedFollowing();

        $this->append("[2026-08-01T00:00:01.000Z] carried off with the batch\n");
        $this->assertSame([LogCommandConstants::FIELD_MOVED => 1], $this->rotate($agent)->payload);
        unlink($this->stagedPath());
        $this->write("[2026-08-01T00:00:02.000Z] new\n");

        $agent->pushAppendedLines();
        $this->assertSame(['carried off with the batch'], $this->texts($this->frame(self::ACCEPT_KEY)));
        $agent->pushAppendedLines();
        $this->assertTrue($this->frame(self::ACCEPT_KEY)->rotated);
        $agent->pushAppendedLines();
        $this->assertSame(['new'], $this->texts($this->frame(self::ACCEPT_KEY)));
    }

    /**
     * The runtime rotation leaves the daemon's raw output live, so a viewer of it was never moved:
     * no rotation to tell and no position to reset, and the lines go on arriving as before.
     */
    public function testAViewerOfTheRawStreamTheRotationLeavesLiveGoesOnWithoutARotation(): void
    {
        $raw = DaemonRawStream::pathFor('daemon.log');
        $this->write("PHP Warning:  before the rotation\n", $raw);
        $this->write("[2026-08-01T00:00:00.000Z] a file the rotation moves\n");
        $agent = $this->startedFollowing($raw);

        $this->assertSame([LogCommandConstants::FIELD_MOVED => 1], $this->rotate($agent)->payload);
        $this->append("PHP Warning:  after the rotation\n", $raw);

        $agent->pushAppendedLines();
        $this->assertSame(['PHP Warning:  after the rotation'], $this->texts($this->frame(self::ACCEPT_KEY)));
        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'The raw stream was not moved, so there is no rotation');
    }

    /**
     * A write that caught the rename may still be finishing its line in the old file, so the first
     * round leaves an unfinished tail out. Nobody opens that file by its name again, so the next
     * round hands the tail out as its last line, and the rotation comes after it.
     */
    public function testAnOldFileEndingInAnUnfinishedLineGivesItOnTheNextRoundThenTheRotation(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->startedFollowing();

        $this->append("[2026-08-01T00:00:01.000Z] whole\n[2026-08-01T00:00:02.000Z] half writ");
        $this->assertSame([LogCommandConstants::FIELD_MOVED => 1], $this->rotate($agent)->payload);
        $this->write("[2026-08-01T00:00:03.000Z] new\n");

        $agent->pushAppendedLines();
        $this->assertSame(['whole'], $this->texts($this->frame(self::ACCEPT_KEY)), 'The first round leaves the tail');
        $agent->pushAppendedLines();
        $this->assertSame(['half writ'], $this->texts($this->frame(self::ACCEPT_KEY)), 'The next one hands it out');
        $agent->pushAppendedLines();
        $this->assertTrue($this->frame(self::ACCEPT_KEY)->rotated);
        $agent->pushAppendedLines();
        $this->assertSame(['new'], $this->texts($this->frame(self::ACCEPT_KEY)));
    }

    /**
     * A viewer that fell too far behind in the rotated file is jumped over the backlog by the rule
     * of a live file - to the start of the last line, with the exact count - and then gets the rest
     * and the rotation.
     */
    public function testABacklogPastTheCatchUpLimitInTheOldFileIsSkippedExactlyThenTheRestThenTheRotation(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->startedFollowing();

        $flood = str_repeat("[2026-08-01T00:00:01.000Z] flooding the log\n", 30000);
        $this->append($flood . '[2026-08-01T00:00:02.000Z] the rest');
        $this->assertSame([LogCommandConstants::FIELD_MOVED => 1], $this->rotate($agent)->payload);
        $this->write("[2026-08-01T00:00:03.000Z] new\n");

        $agent->pushAppendedLines();
        $skipped = $this->frame(self::ACCEPT_KEY);
        $this->assertSame(strlen($flood), $skipped->skippedBytes);
        $this->assertSame([], $skipped->lines);
        $agent->pushAppendedLines();
        $this->assertSame(['the rest'], $this->texts($this->frame(self::ACCEPT_KEY)));
        $agent->pushAppendedLines();
        $this->assertTrue($this->frame(self::ACCEPT_KEY)->rotated);
        $agent->pushAppendedLines();
        $this->assertSame(['new'], $this->texts($this->frame(self::ACCEPT_KEY)));
    }

    /**
     * A second rotation while the viewer is still reading the first rotated file gives it no
     * second one: it reads the first to its end, is told of the rotation, and starts the file that
     * is live now. The file in between went into the second batch unseen.
     */
    public function testASecondRotationInTheMiddleOfReadingTheFirstSkipsTheFileInBetween(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->startedFollowing();

        $this->append($this->numberedLines('old', 250));
        $this->assertSame([LogCommandConstants::FIELD_MOVED => 1], $this->rotate($agent)->payload);
        $this->write("[2026-08-01T00:00:02.000Z] in between\n");
        $agent->pushAppendedLines();
        $first = $this->texts($this->frame(self::ACCEPT_KEY));
        $this->assertCount(200, $first, 'One round sends one page, so the old file is not read to its end yet');
        $this->assertSame('old 1', $first[0]);

        // The carrier has taken the first batch on, as it does within seconds: a batch of the same
        // second is reused, and one still holding the name would leave the file in between live.
        unlink($this->stagedPath());
        $this->assertSame([LogCommandConstants::FIELD_MOVED => 1], $this->rotate($agent)->payload);
        $this->write("[2026-08-01T00:00:03.000Z] current\n");

        $agent->pushAppendedLines();
        $rest = $this->texts($this->frame(self::ACCEPT_KEY));
        $this->assertCount(50, $rest);
        $this->assertSame('old 201', $rest[0]);
        $this->assertSame('old 250', $rest[49]);
        $agent->pushAppendedLines();
        $this->assertTrue($this->frame(self::ACCEPT_KEY)->rotated);
        $agent->pushAppendedLines();
        $this->assertSame(['current'], $this->texts($this->frame(self::ACCEPT_KEY)));
        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    /**
     * The staging path is taken by a file, so the batch cannot be made and nothing is moved. The
     * file taken in hand for the rotation is let go, and the viewer goes on reading the live file
     * by name with no rotation to be told.
     *
     * The failing `mkdir()` warns before it returns false, and the assertion is about what the
     * agent does after the exception - hence the error handler is stood down for this test alone.
     */
    #[WithoutErrorHandler]
    public function testARotationThatCannotMakeItsBatchLeavesTheViewerOnTheLiveFile(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->startedFollowing();
        file_put_contents(
            $this->dir . DIRECTORY_SEPARATOR . LogRotationConstants::LOG_STAGING_SUBDIR_NAME,
            'a file where the staging directory would go',
        );

        $this->assertFalse($this->rotate($agent)->isOk());
        $this->append("[2026-08-01T00:00:01.000Z] after the failed rotation\n");

        $agent->pushAppendedLines();
        $this->assertSame(['after the failed rotation'], $this->texts($this->frame(self::ACCEPT_KEY)));
        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'Nothing was rotated, so there is no rotation to tell');
    }

    public function testAViewerGoneInTheMiddleOfReadingTheRotatedFileIsSentNothingMore(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->startedFollowing();

        $this->append($this->numberedLines('old', 250));
        $this->assertSame([LogCommandConstants::FIELD_MOVED => 1], $this->rotate($agent)->payload);
        $this->write("[2026-08-01T00:00:02.000Z] new\n");
        $agent->pushAppendedLines();
        $this->assertCount(200, $this->frame(self::ACCEPT_KEY)->lines);

        $this->disconnect(self::ACCEPT_KEY);
        $agent->pushAppendedLines();
        $agent->pushAppendedLines();

        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    /**
     * A file that never appears is not a rotation happening once a second: nothing has moved, so
     * nothing is said.
     */
    public function testAFollowOfAFileThatIsNotThereSaysNothingUntilItAppears(): void
    {
        $agent = $this->following();
        $reply = $this->acked(self::REQUEST_ID);
        $this->assertFalse($reply[LogsReadLinesReplyDTO::readable], 'A missing file is an answer, not a refusal');

        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());

        $this->write("[2026-08-01T00:00:00.000Z] the worker finally started\n");
        $agent->pushAppendedLines();

        $this->assertSame(
            ['the worker finally started'],
            array_column($this->frame(self::ACCEPT_KEY)->lines, LogsReadLinesReplyDTO::text),
        );
    }

    /**
     * A tail showing the day before yesterday is lying about the word "now", and a queue of
     * unshown lines grows faster than a reader drains it.
     */
    public function testAViewerTooFarBehindIsJumpedToTheEndAndToldHowMuchItMissed(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->following();
        $this->acked(self::REQUEST_ID);

        $flood = str_repeat("[2026-08-01T00:00:01.000Z] flooding the log\n", 30000);
        $this->append($flood);
        $agent->pushAppendedLines();

        $frame = $this->frame(self::ACCEPT_KEY);
        $this->assertSame(strlen($flood), $frame->skippedBytes);
        $this->assertSame([], $frame->lines, 'Skipping is the frame; the backlog is not shipped');

        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'The jump lands at the end, so nothing remains');
    }

    /**
     * A backlog that ends inside an unfinished line is jumped to the start of that line, not to
     * the raw end of the file: the follow goes on from a whole line, the frame counts exactly the
     * bytes passed over, and the line arrives whole once it ends (HIL-2564).
     */
    public function testAJumpIntoAnUnfinishedLineLandsOnItsStartAndSendsItWholeOnceItEnds(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->following();
        $this->acked(self::REQUEST_ID);

        $flood = str_repeat("[2026-08-01T00:00:01.000Z] flooding the log\n", 30000);
        $this->append($flood . '[2026-08-01T00:00:02.000Z] half writ');
        $agent->pushAppendedLines();

        $frame = $this->frame(self::ACCEPT_KEY);
        $this->assertSame(strlen($flood), $frame->skippedBytes, 'The unfinished line is not counted as skipped');
        $this->assertSame([], $frame->lines);

        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'The line is still being written');

        $this->append("ten\n");
        $agent->pushAppendedLines();

        $this->assertSame(
            ['half written'],
            array_column($this->frame(self::ACCEPT_KEY)->lines, LogsReadLinesReplyDTO::text),
        );
    }

    /**
     * A single line longer than the catch-up limit that has no newline yet gives the jump nowhere
     * whole to land, so the follow says nothing until the line ends - and then one skip, counted
     * to the byte, past it.
     */
    public function testALineLongerThanTheCatchUpLimitKeepsTheFollowSilentUntilItEnds(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->following();
        $this->acked(self::REQUEST_ID);

        $longLine = '[2026-08-01T00:00:01.000Z] ' . str_repeat('x', 1100000);
        $this->append($longLine);
        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'No whole line to land on yet');

        $this->append("\n");
        $agent->pushAppendedLines();

        $frame = $this->frame(self::ACCEPT_KEY);
        $this->assertSame(strlen($longLine) + 1, $frame->skippedBytes);
        $this->assertSame([], $frame->lines);

        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'The jump lands past the line, so nothing remains');
    }

    /**
     * Filtered-out lines are not news. That they still move the reading position is the reader's
     * property and is pinned in {@see LogLineReaderAppendedTest}; what matters here is that the
     * viewer is not woken for them, and that a line it did ask for still arrives exactly once.
     */
    public function testLinesTheFilterRejectsWakeNobodyAndDoNotHideTheNextMatchingOne(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->following(level: Logger::LEVEL_ERROR);
        $this->acked(self::REQUEST_ID);

        $this->append("[2026-08-01T00:00:01.000Z] nothing to see\n[2026-08-01T00:00:02.000Z] still nothing\n");
        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());

        $this->append("[2026-08-01T00:00:03.000Z] ERROR: there it is\n");
        $agent->pushAppendedLines();

        $this->assertSame(
            ['there it is'],
            array_column($this->frame(self::ACCEPT_KEY)->lines, LogsReadLinesReplyDTO::text),
        );
    }

    /**
     * The only thing that catches a viewer who left without a word. Asked BEFORE the file is
     * touched, because reading for somebody who has gone is exactly the work this leaf promised
     * not to do.
     */
    public function testAViewerGoneFromTheConnectionRosterIsDroppedWithoutReadingItsFile(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->following();
        $this->acked(self::REQUEST_ID);

        $this->disconnect(self::ACCEPT_KEY);
        $this->append("[2026-08-01T00:00:01.000Z] nobody is listening\n");
        $agent->pushAppendedLines();

        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'A departed viewer is sent nothing');

        // Reconnecting proves the follow was dropped rather than merely skipped for one round.
        $this->connect(self::ACCEPT_KEY);
        $agent->pushAppendedLines();
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    public function testTheViewerAskingToStopIsDroppedAndReadNoFurther(): void
    {
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->following();
        $this->acked(self::REQUEST_ID);

        $agent->onSignalAgent(
            new AgentSignalData(new LogsFollowStopSignalData('', self::ACCEPT_KEY)),
            'agent',
            HilosSignalConstants::LOGS_AGENT_FOLLOW_STOP,
        );
        $stopped = $this->frame(self::ACCEPT_KEY);
        $this->assertTrue($stopped->stopped);
        $this->assertSame(self::REQUEST_ID, $stopped->followId);
        $this->append("[2026-08-01T00:00:01.000Z] after the stop\n");
        $agent->pushAppendedLines();

        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    public function testStoppingAConnectionWithNoFollowSendsNoFrame(): void
    {
        $agent = new LogStoreAgent();
        $agent->onSignalAgent(
            new AgentSignalData(new LogsFollowStopSignalData('', self::ACCEPT_KEY)),
            'agent',
            HilosSignalConstants::LOGS_AGENT_FOLLOW_STOP,
        );

        $this->assertNull(Hilos::$sr?->getNextQueuedSignal());
    }

    /**
     * One pass per viewer, not one pass per file: two people looking at the same log through
     * different filters are two different questions about it.
     */
    public function testTwoViewersOfOneFileAreAnsweredEachThroughItsOwnFilter(): void
    {
        $this->connect(self::OTHER_ACCEPT_KEY);
        $this->write("[2026-08-01T00:00:00.000Z] start\n");
        $agent = $this->following(level: Logger::LEVEL_ERROR);
        $this->acked(self::REQUEST_ID);
        $agent->onSignalAgent(
            new AgentSignalData(new LogsFollowStartSignalData(
                nodeId: '',
                stream: self::STREAM,
                level: null,
                substring: null,
                acceptKey: self::OTHER_ACCEPT_KEY,
                action: HilosSignalConstants::LOGS_FOLLOW_START,
                requestId: self::OTHER_REQUEST_ID,
                hideText: false,
            )),
            'agent',
            HilosSignalConstants::LOGS_AGENT_FOLLOW_START,
        );
        $this->acked(self::OTHER_REQUEST_ID, self::OTHER_ACCEPT_KEY);

        $this->append("[2026-08-01T00:00:01.000Z] routine\n[2026-08-01T00:00:02.000Z] ERROR: not routine\n");
        $agent->pushAppendedLines();

        $filtered = $this->frame(self::ACCEPT_KEY);
        $this->assertSame(self::REQUEST_ID, $filtered->followId);
        $this->assertSame(
            ['not routine'],
            array_column($filtered->lines, LogsReadLinesReplyDTO::text),
        );

        $unfiltered = $this->frame(self::OTHER_ACCEPT_KEY);
        $this->assertSame(self::OTHER_REQUEST_ID, $unfiltered->followId);
        $this->assertSame(
            ['routine', 'not routine'],
            array_column($unfiltered->lines, LogsReadLinesReplyDTO::text),
        );
    }

    public function testTicksShareAFilteredMegabyteAcrossViewersAndResumeAfterAViewerIsReplaced(): void
    {
        $this->write('');
        $agent = new LogStoreAgent();
        $viewers = [];
        for ($i = 0; $i < 10; ++$i) {
            $key = 'tab-' . $i;
            $viewers[] = $key;
            $this->connect($key);
            $this->startFollow($agent, $key, $key, Logger::LEVEL_ERROR);
            $this->acked($key, $key);
        }
        $later = microtime(true) + 3600;
        foreach (['lastLiveScanAt', 'lastFullScanAt', 'lastPushAt'] as $clock) {
            new ReflectionProperty(LogStoreAgent::class, $clock)->setValue($agent, $later);
        }
        $clock = new ReflectionProperty(LogStoreAgent::class, 'lastFollowPushAt');
        $followers = new ReflectionProperty(LogStoreAgent::class, 'followers');
        $firstLine = str_pad('[2026-08-01T00:00:01.000Z] routine', 127, '.') . "\n";
        $this->append(str_repeat($firstLine, 8192));
        $agent->onTick();
        $clock->setValue($agent, $later);
        $offsets = static fn (): array => array_map(static fn (LogFollowWatcher $watcher): int => $watcher->offset(), $followers->getValue($agent));
        self::assertSame([1048576, 1048576, ...array_fill(0, 8, 0)], array_values($offsets()));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $agent->onSignalAgent(new AgentSignalData(new LogsFollowStopSignalData('', 'tab-2')), 'agent', HilosSignalConstants::LOGS_AGENT_FOLLOW_STOP);
        self::assertTrue($this->frame('tab-2')->stopped);
        $this->startFollow($agent, 'tab-2', 'rejoined', Logger::LEVEL_ERROR);
        $this->acked('rejoined', 'tab-2');
        $agent->onTick();
        self::assertSame(1048576, $offsets()['tab-3']);
        self::assertSame(0, $offsets()['tab-5']);
        for ($i = 0; $i < 3; ++$i) {
            $agent->onTick();
        }
        self::assertSame(array_fill(0, 10, 1048576), array_values($offsets()));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $this->append("[2026-08-01T00:00:02.000Z] ERROR: next round\n");
        $agent->onTick();
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $clock->setValue($agent, 0.0);
        $deliveryOrder = ['tab-0', 'tab-1', ...array_slice($viewers, 3), 'tab-2'];
        foreach (array_chunk($deliveryOrder, 2) as $portion) {
            $agent->onTick();
            $clock->setValue($agent, $later);
            foreach ($portion as $key) {
                $frame = $this->frame($key);
                self::assertSame($key === 'tab-2' ? 'rejoined' : $key, $frame->followId);
                self::assertSame(['next round'], array_column($frame->lines, LogsReadLinesReplyDTO::text));
            }
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        }
    }

    /**
     * @param WireContractCase $case Expected frame for the viewer
     * @param callable(LogStoreAgent): void $change One event in the life of a followed file
     */
    private function assertFollowFrame(WireContractCase $case, callable $change): void
    {
        self::assertSame(WireContractSide::Server, $case->from);
        $this->write("[2026-08-01T00:00:00.000Z] first entry\n");
        $agent = new LogStoreAgent();
        $this->startFollow($agent, self::ACCEPT_KEY, '1', null);
        $this->acked('1');
        $change($agent);
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($signal));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * Starts a follow of the fixture file as the viewer page hands it over.
     *
     * @param ?string $level Level filter, or null for any level
     * @param string $stream File name of the live stream to follow
     * @param bool $hideText Whether the owner must hide line text
     * @return LogStoreAgent Agent already following, its ack still queued
     */
    private function following(?string $level = null, string $stream = self::STREAM, bool $hideText = false): LogStoreAgent
    {
        $agent = new LogStoreAgent();
        $this->startFollow($agent, self::ACCEPT_KEY, self::REQUEST_ID, $level, $stream, $hideText);
        return $agent;
    }

    private function startFollow(
        LogStoreAgent $agent,
        string $key,
        string $requestId,
        ?string $level,
        string $stream = self::STREAM,
        bool $hideText = false,
    ): void {
        $agent->onSignalAgent(
            new AgentSignalData(new LogsFollowStartSignalData(
                nodeId: '',
                stream: $stream,
                level: $level,
                substring: null,
                acceptKey: $key,
                action: HilosSignalConstants::LOGS_FOLLOW_START,
                requestId: $requestId,
                hideText: $hideText,
            )),
            'agent',
            HilosSignalConstants::LOGS_AGENT_FOLLOW_START,
        );
    }

    /**
     * Reads back the success ack the owner owes the browser for its start.
     *
     * @param string $requestId Request id the ack must quote
     * @param string $acceptKey Connection the ack must be addressed to
     * @return array<string, mixed> Reply the ack carries
     */
    private function acked(string $requestId, string $acceptKey = self::ACCEPT_KEY): array
    {
        $signal = Hilos::$sr?->getNextQueuedSignal();

        $this->assertNotNull($signal, 'The owner is the last step of the start and owes an ack');
        $this->assertSame(SignalConstants::ACTION_SUCCESS, $signal->signalName->getName());
        $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
        $this->assertSame($acceptKey, $signal->data->targetAcceptKey);
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $signal->data->data);
        $this->assertSame($requestId, $signal->data->data->requestId);
        $this->assertNotNull($signal->data->data->reply);

        return $signal->data->data->reply;
    }

    /**
     * Reads back the one appended-lines frame queued for a viewer.
     *
     * @param string $acceptKey Connection the frame must be addressed to
     * @return LogsLinesAppendedSignalData Frame the owner sent
     */
    private function frame(string $acceptKey): LogsLinesAppendedSignalData
    {
        $signal = Hilos::$sr?->getNextQueuedSignal();

        $this->assertNotNull($signal, 'Something happened to the file and nothing was sent');
        $this->assertSame(HilosSignalConstants::LOGS_LINES_APPENDED, $signal->signalName->getName());
        $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
        $this->assertSame($acceptKey, $signal->data->targetAcceptKey);
        $this->assertInstanceOf(LogsLinesAppendedSignalData::class, $signal->data->data);

        return $signal->data->data;
    }

    /**
     * Starts the agent the way a node starts it, with rotation on and never due by itself, then a
     * follow of one live stream, its ack taken.
     *
     * @param string $stream File name of the live stream to follow
     * @return LogStoreAgent Started agent already following, the queue empty
     */
    private function startedFollowing(string $stream = self::STREAM): LogStoreAgent
    {
        putenv(EnvConstants::DAEMON_ERROR_LOG_FILE->name . '=' . $this->dir . '/daemon-error.log');
        putenv(EnvConstants::LOG_ROTATION_MAX_AGE_SECONDS->name . '=' . self::MAX_AGE_SECONDS);
        putenv(EnvConstants::LOG_ROTATION_MAX_LIVE_SIZE_BYTES->name . '=0');
        putenv(EnvConstants::LOG_ROTATION_CRON->name . '=');
        $agent = new LogStoreAgent();
        $agent->onStart();
        do {
            $started = Hilos::$sr?->getNextQueuedSignal();
        } while ($started !== null);

        $this->startFollow($agent, self::ACCEPT_KEY, self::REQUEST_ID, null, $stream);
        $this->acked(self::REQUEST_ID);

        return $agent;
    }

    /**
     * Makes the owner's rotation attempt through the test-only command, the way the daemon routes
     * it, and takes everything it queued.
     *
     * @param LogStoreAgent $agent Started agent
     * @return CommandReplyDTO The command's answer
     */
    private function rotate(LogStoreAgent $agent): CommandReplyDTO
    {
        $agent->onSignalCommand(
            new CommandRequestDTO(correlationId: 'corr-rotate', command: CliCommands::LOGS_TEST_ROTATE, payload: []),
            '',
            '',
        );

        $reply = null;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->assertNotSame(
                HilosSignalConstants::LOGS_LINES_APPENDED,
                $signal->signalName->getName(),
                'The rotation itself tells the viewer nothing; the next round does',
            );
            if ($signal->data instanceof CommandReplyDTO) {
                $reply = $signal->data;
            }
        }
        $this->assertNotNull($reply, 'The command answers');

        return $reply;
    }

    /**
     * @return string Path of the followed file in the one batch the rotation staged
     */
    private function stagedPath(): string
    {
        $staging = $this->dir . DIRECTORY_SEPARATOR . LogRotationConstants::LOG_STAGING_SUBDIR_NAME;
        $paths = glob($staging . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . self::STREAM) ?: [];
        $this->assertCount(1, $paths, 'The rotation staged the followed file in one batch');

        return $paths[0];
    }

    /**
     * @param string $prefix Text every line starts with
     * @param int $count Number of lines
     * @return string Stamped lines `<prefix> 1` to `<prefix> <count>`, each ending with a newline
     */
    private function numberedLines(string $prefix, int $count): string
    {
        $lines = '';
        for ($i = 1; $i <= $count; ++$i) {
            $lines .= "[2026-08-01T00:00:01.000Z] {$prefix} {$i}\n";
        }

        return $lines;
    }

    /**
     * @param LogsLinesAppendedSignalData $frame Frame the owner sent
     * @return list<string> Text of each line the frame carries, in file order
     */
    private function texts(LogsLinesAppendedSignalData $frame): array
    {
        return array_column($frame->lines, LogsReadLinesReplyDTO::text);
    }

    /**
     * Puts a connection row on the node's roster, the way a live handshake does.
     *
     * @param string $acceptKey Accept key of the connection
     */
    private function connect(string $acceptKey): void
    {
        Hilos::$rt?->connectionsSource()?->add(FollowConnection::create($acceptKey, null));
    }

    /**
     * Strikes a connection row off the roster, the way a closed socket is struck.
     *
     * @param string $acceptKey Accept key of the connection
     */
    private function disconnect(string $acceptKey): void
    {
        Hilos::$rt?->connectionsSource()?->remove($acceptKey);
    }

    /**
     * @param string $stream File name of the live stream
     * @return string Absolute path of the followed fixture file
     */
    private function path(string $stream = self::STREAM): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $stream;
    }

    /**
     * @return string Label `"<dev>:<ino>"` of the followed file now under its name, asked of the path afresh
     */
    private function fileLabel(): string
    {
        clearstatcache(true, $this->path());
        $stat = stat($this->path());
        $this->assertNotFalse($stat);

        return $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * Writes the followed file from scratch.
     *
     * @param string $contents File contents
     * @param string $stream File name of the live stream
     */
    private function write(string $contents, string $stream = self::STREAM): void
    {
        file_put_contents($this->path($stream), $contents);
    }

    /**
     * Appends to the followed file, the way a running process writes its log.
     *
     * @param string $contents Bytes to append
     * @param string $stream File name of the live stream
     */
    private function append(string $contents, string $stream = self::STREAM): void
    {
        file_put_contents($this->path($stream), $contents, FILE_APPEND);
    }

    /**
     * Removes the fixture directory and everything under it.
     *
     * @param string $path Directory to remove
     */
    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . DIRECTORY_SEPARATOR . $entry;
            is_dir($child) ? $this->removeTree($child) : unlink($child);
        }

        rmdir($path);
    }
}

/**
 * Presence-stage row with nothing of its own, as the two simple demos have.
 */
final class FollowConnection extends StateHilosConnection
{
    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row (nothing of its own to read)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination after both base stages
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Partial update (nothing of its own to apply)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/**
 * @extends StateHilosConnections<FollowConnection>
 */
final class FollowConnections extends StateHilosConnections
{
    public const string STATE_CLASS = FollowConnection::class;
}

/**
 * Runtime context of a project that mounts connections, which is every project carrying a page.
 */
final class FollowRtContext extends RtContext
{
    public const string connections = 'followTestConnections';

    public function configure(): void
    {
        $this->_stateCollections[self::connections] = FollowConnections::init();
    }
}
