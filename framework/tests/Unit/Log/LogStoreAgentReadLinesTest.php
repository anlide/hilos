<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Log;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\AdminViewMode\HiddenValue;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\LogRotationConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Log\DTO\LogsReadLinesSignalData;
use Hilos\Log\LogStoreAgent;
use Hilos\Pages\Logs\DTO\LogsReadLinesActionDTO;
use Hilos\Pages\Logs\DTO\LogsReadLinesReplyDTO;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Tests the owner's half of the log-reading channel (HIL-757).
 *
 * The agent is the LAST step of somebody else's action - the viewer page deferred its ack when it
 * handed the read over - so what is judged here is that every ending produces one: a page of lines
 * for a file that is there, a readable-false page for one that is not, and a failure ack rather
 * than silence when the read itself blows up. Silence would leave a browser on another machine
 * waiting out its own timeout with the reason recorded where nobody looking can see it.
 *
 * The store underneath is a throwaway temp directory, the fixture shape borrowed from
 * {@see LogStoreAgentIndexTest}.
 */
final class LogStoreAgentReadLinesTest extends TestCase
{
    /** @var string Accept key of the connection waiting for the page of lines */
    private const string ACCEPT_KEY = 'ak-logs-view-1';

    /** @var string Request id of the tracked dispatch being answered */
    private const string REQUEST_ID = 'req-1';

    /** @var string Name of the rotated batch the archive fixture is written into */
    private const string BATCH_DIR = '2026-08-01-00-00-00Z';

    /** @var int Bytes of unstamped lines put between an entry and the end of its file, past the 8 MiB an anchored read searches back */
    private const int PAST_THE_ANCHOR_SEARCH_BYTES = 9 * 1024 * 1024;

    /** @var int Lines in a file one line longer than the page the owner reads */
    private const int ONE_PAST_A_PAGE_LINES = 205;

    private string $dir = '';

    private string $logFile = '';

    private ?EnvAccessor $previousEnv = null;

    /** Process zone deliberately differs from the UTC disk contract. */
    private string $previousTimeZone;

    protected function setUp(): void
    {
        $this->previousTimeZone = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hilos-logstore-read-' . uniqid('', true);
        if (!mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            $this->fail("Could not create fixture directory: {$this->dir}");
        }
        // Outside the fixture on purpose: the agent logs into the very directory it reads.
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-logstore-read-journal');
        Logger::setLogFile($this->logFile);

        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        Hilos::$env = new EnvAccessor();
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->dir . '/daemon.log');
        Hilos::$sr = new SignalRouter();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimeZone);
        putenv(EnvConstants::DAEMON_LOG_FILE->name);
        putenv(EnvConstants::DAEMON_ERROR_LOG_FILE->name);
        if ($this->previousEnv !== null) {
            Hilos::$env = $this->previousEnv;
        }
        Hilos::$sr = null;
        Logger::resetLogFile();
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
        $this->removeTree($this->dir);

        parent::tearDown();
    }

    public function testALiveFileComesBackAsAPageOfLinesOnTheAskersAck(): void
    {
        $this->write('worker-0.log', "[2026-08-01T00:00:00.000Z] first\n[2026-08-01T00:00:01.000Z] ERROR: second\n");

        new LogStoreAgent()->onSignalAgent(
            new AgentSignalData($this->request(LogsReadLinesActionDTO::SOURCE_LIVE, null, 'worker-0.log')),
            'agent',
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
        );

        $reply = $this->acked();
        $this->assertTrue($reply[LogsReadLinesReplyDTO::readable]);
        $this->assertSame(
            ['first', 'second'],
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
        $this->assertSame(
            ['2026-08-01T00:00:00.000Z', '2026-08-01T00:00:01.000Z'],
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::time),
        );
    }

    /**
     * A live file is still being written, so its tail without a newline is a line in the making
     * and stays off the page; a batch file is final, and the same tail is its last line (HIL-2564).
     */
    public function testALiveFileHidesItsUnfinishedTailThatTheSameBatchFileShows(): void
    {
        $contents = "[2026-08-01T00:00:00.000Z] finished\n[2026-08-01T00:00:01.000Z] cut short";
        $this->write('worker-0.log', $contents);
        $this->writeBatch('worker-0.log', $contents);

        $this->read($this->request(LogsReadLinesActionDTO::SOURCE_LIVE, null, 'worker-0.log'));
        $this->assertSame(
            ['finished'],
            array_column($this->acked()[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );

        $this->read($this->request(LogsReadLinesActionDTO::SOURCE_BATCH, $this->batchTimestamp(), 'worker-0.log'));
        $this->assertSame(
            ['finished', 'cut short'],
            array_column($this->acked()[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
    }

    public function testWideFilteredSearchDeclaresEachLargeWindowAndReturnsTheMatch(): void
    {
        $message = "[2026-08-01T00:00:00.000Z] ERROR: first\n";
        $line = str_pad('[2026-08-01T00:00:01.000Z] ', 255, 'x') . "\n";
        $this->write('worker-0.log', $message . str_repeat($line, 4400));
        $declarations = [];
        $agent = new LogStoreAgent();
        $agent->bindLongOperation(static function (string $what, float $seconds) use (&$declarations): void {
            $declarations[] = [$what, $seconds];
        });

        $agent->onSignalAgent(
            new AgentSignalData($this->request(LogsReadLinesActionDTO::SOURCE_LIVE, null, 'worker-0.log', Logger::LEVEL_ERROR)),
            'agent',
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
        );

        self::assertSame([['scan log file', 2.0], ['scan log file', 2.0]], $declarations);
        self::assertSame(['first'], array_column($this->acked()[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text));
    }

    public function testArchiveAnchorSearchBudgetsOnePassOverALongEntry(): void
    {
        $before = "[2026-08-01T00:00:00.000Z] earlier\n";
        $entry = '[2026-08-01T00:00:02.500Z] ';
        // Split the target stamp across a chunk boundary during the reverse walk.
        $this->writeBatch('worker-0.log', $before
            . str_pad($entry, 2 * 1024 * 1024 + 7, 'x') . "\n");
        $declarations = [];
        $agent = new LogStoreAgent();
        $agent->bindLongOperation(static function (string $what, float $seconds) use (&$declarations): void {
            $declarations[] = [$what, $seconds];
        });
        $agent->onSignalAgent(new AgentSignalData($this->request(
            LogsReadLinesActionDTO::SOURCE_BATCH, $this->batchTimestamp(), 'worker-0.log',
            anchorAtMs: $this->milliseconds('2026-08-01 00:00:02', 500), hideText: true,
        )), 'agent', HilosSignalConstants::LOGS_AGENT_READ_LINES);

        $reply = $this->acked();
        self::assertTrue($reply[LogsReadLinesReplyDTO::anchorFound]);
        self::assertSame(strlen($before), $reply[LogsReadLinesReplyDTO::nextCursor]);
        self::assertSame([['scan log file', 3.0], ['scan log file', 3.0]], $declarations);
    }

    /**
     * A row of the recent-failures panel opens the file on the entry it names: that line comes
     * first and what was written after it follows, and the page's cursor is the ordinary one, so
     * the Earlier button reads what came before the entry (HIL-868).
     */
    public function testAnAnchoredReadOpensThePageOnTheEntryAndReadsOnFromIt(): void
    {
        $lines = [
            '[2026-08-01T00:00:00.000Z] booted',
            '[2026-08-01T00:00:01.000Z] served',
            '[2026-08-01T00:00:02.500Z] ERROR: the entry the row names',
            '#0 /app/a.php(7): a()',
            '[2026-08-01T00:00:03.000Z] served again',
        ];
        $this->write('worker-0.log', implode("\n", $lines) . "\n");

        $this->read($this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE,
            null,
            'worker-0.log',
            anchorAtMs: $this->milliseconds('2026-08-01 00:00:02', 500),
        ));

        $reply = $this->acked();
        $this->assertTrue($reply[LogsReadLinesReplyDTO::anchorFound]);
        $this->assertSame(
            ['the entry the row names', '#0 /app/a.php(7): a()', 'served again'],
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
        $this->assertSame(strlen($lines[0]) + strlen($lines[1]) + 2, $reply[LogsReadLinesReplyDTO::nextCursor]);
        $this->assertTrue($reply[LogsReadLinesReplyDTO::hasMore]);
        $this->assertSame($this->fileLabel('worker-0.log'), $reply[LogsReadLinesReplyDTO::fileId]);

        $this->read($this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE,
            null,
            'worker-0.log',
            cursor: $reply[LogsReadLinesReplyDTO::nextCursor],
            fileId: $reply[LogsReadLinesReplyDTO::fileId],
        ));

        $earlier = $this->acked();
        $this->assertSame(
            ['booted', 'served'],
            array_column($earlier[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
        $this->assertNull($earlier[LogsReadLinesReplyDTO::anchorFound]);
    }

    public function testAnUnterminatedAnchorIsMissedUntilItsNewlineArrives(): void
    {
        $earlier = "[2026-08-01T00:00:00.000Z] ERROR: earlier\n";
        $message = str_repeat('x', 70000);
        $this->write('worker-0.log', $earlier . '[2026-08-01T00:00:02.500Z] ' . $message);
        $request = $this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE, null, 'worker-0.log', Logger::LEVEL_ERROR,
            anchorAtMs: $this->milliseconds('2026-08-01 00:00:02', 500),
        );
        $this->read($request);
        $miss = $this->acked();
        self::assertFalse($miss[LogsReadLinesReplyDTO::anchorFound]);
        self::assertSame(['earlier'], array_column($miss[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text));

        file_put_contents($this->dir . '/worker-0.log', "\n", FILE_APPEND);
        $this->read($request);
        $found = $this->acked();
        self::assertTrue($found[LogsReadLinesReplyDTO::anchorFound]);
        self::assertSame(strlen($earlier), $found[LogsReadLinesReplyDTO::nextCursor]);
        self::assertSame([$message], array_column($found[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text));
    }

    public function testAnAnchoredReadOfTheDaemonErrorStreamTagsTheEntryError(): void
    {
        putenv(EnvConstants::DAEMON_ERROR_LOG_FILE->name . '=' . $this->dir . '/daemon-error.log');
        $this->write('daemon-error.log', "[2026-08-01T00:00:02.500Z] failure\n");

        $this->read($this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE,
            null,
            'daemon-error.log',
            anchorAtMs: $this->milliseconds('2026-08-01 00:00:02', 500),
        ));

        $reply = $this->acked();
        $this->assertTrue($reply[LogsReadLinesReplyDTO::anchorFound]);
        $this->assertSame(
            Logger::LEVEL_ERROR,
            $reply[LogsReadLinesReplyDTO::lines][0][LogsReadLinesReplyDTO::level],
        );
    }

    /**
     * A rotation started this file after the entry had left: every line is later than the moment,
     * and the answer is the tail with the flag down rather than the first line passed off as the place.
     */
    public function testAnAnchorTheFileDoesNotHoldAnswersTheTailAndSaysSo(): void
    {
        $lines = ['[2026-08-01T00:00:05.000Z] first after the rotation', '[2026-08-01T00:00:06.000Z] next'];
        $this->write('worker-0.log', implode("\n", $lines) . "\n");

        $this->read($this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE,
            null,
            'worker-0.log',
            anchorAtMs: $this->milliseconds('2026-08-01 00:00:02', 500),
        ));

        $reply = $this->acked();
        $this->assertFalse($reply[LogsReadLinesReplyDTO::anchorFound]);
        $this->assertTrue($reply[LogsReadLinesReplyDTO::readable]);
        $this->assertSame(
            ['first after the rotation', 'next'],
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
    }

    /**
     * The search is one read on a click and has a ceiling: an entry further back than that is
     * answered like one that is not there.
     */
    public function testAnAnchorBeyondTheSearchAnswersTheTailToo(): void
    {
        $last = '[2026-08-01T00:00:09.000Z] the last line';
        // Written a block at a time: the file is bigger than what a test may hold in memory at once.
        $handle = fopen($this->dir . DIRECTORY_SEPARATOR . 'worker-0.log', 'wb');
        $this->assertNotFalse($handle);
        fwrite($handle, "[2026-08-01T00:00:02.500Z] ERROR: the entry the row names\n");
        $block = str_repeat("#0 /app/src/Service/Handler.php(120): Handler->handle()\n", 1000);
        for ($written = 0; $written < self::PAST_THE_ANCHOR_SEARCH_BYTES; $written += strlen($block)) {
            fwrite($handle, $block);
        }
        fwrite($handle, $last . "\n");
        fclose($handle);

        $this->read($this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE,
            null,
            'worker-0.log',
            anchorAtMs: $this->milliseconds('2026-08-01 00:00:02', 500),
        ));

        $reply = $this->acked();
        $this->assertFalse($reply[LogsReadLinesReplyDTO::anchorFound]);
        $texts = array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text);
        $this->assertSame('the last line', $texts[count($texts) - 1]);
    }

    /**
     * Without an anchor nothing about the read moved: backwards from the tail, the cursor of the
     * page before it, and no word about an anchor at all — the Earlier button depends on exactly this.
     */
    public function testAReadWithoutAnAnchorIsTheOrdinaryTailRead(): void
    {
        $lines = [];
        for ($index = 0; $index < self::ONE_PAST_A_PAGE_LINES; $index++) {
            $lines[] = "[2026-08-01T00:00:00.000Z] line {$index}";
        }
        $this->write('worker-0.log', implode("\n", $lines) . "\n");
        $firstShown = self::ONE_PAST_A_PAGE_LINES - 200;

        $this->read($this->request(LogsReadLinesActionDTO::SOURCE_LIVE, null, 'worker-0.log'));

        $reply = $this->acked();
        $this->assertSame(
            array_map(static fn(int $index): string => "line {$index}", range($firstShown, self::ONE_PAST_A_PAGE_LINES - 1)),
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
        $this->assertTrue($reply[LogsReadLinesReplyDTO::hasMore]);
        $this->assertSame(strlen(implode("\n", array_slice($lines, 0, $firstShown))) + 1, $reply[LogsReadLinesReplyDTO::nextCursor]);
        $this->assertNull($reply[LogsReadLinesReplyDTO::anchorFound]);
    }

    public function testALivePageCarriesTheLabelOfTheFileItWasReadFrom(): void
    {
        $this->write('worker-0.log', "[2026-08-01T00:00:00.000Z] first\n[2026-08-01T00:00:01.000Z] second\n");

        $this->read($this->request(LogsReadLinesActionDTO::SOURCE_LIVE, null, 'worker-0.log'));

        $reply = $this->acked();
        $this->assertSame($this->fileLabel('worker-0.log'), $reply[LogsReadLinesReplyDTO::fileId]);
        $this->assertFalse($reply[LogsReadLinesReplyDTO::rotated]);
    }

    /**
     * The Earlier button sends back the label of the page it continues; while the same file is under
     * the name, the page is the one the cursor alone always gave (HIL-2566).
     */
    public function testEarlierOnTheSameFileIsThePageItAlwaysWas(): void
    {
        $lines = [];
        for ($index = 0; $index < self::ONE_PAST_A_PAGE_LINES; $index++) {
            $lines[] = "[2026-08-01T00:00:00.000Z] line {$index}";
        }
        $this->write('worker-0.log', implode("\n", $lines) . "\n");
        $this->read($this->request(LogsReadLinesActionDTO::SOURCE_LIVE, null, 'worker-0.log'));
        $first = $this->acked();

        $this->read($this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE,
            null,
            'worker-0.log',
            cursor: $first[LogsReadLinesReplyDTO::nextCursor],
            fileId: $first[LogsReadLinesReplyDTO::fileId],
        ));

        $earlier = $this->acked();
        $this->assertSame(
            array_map(static fn(int $index): string => "line {$index}", range(0, self::ONE_PAST_A_PAGE_LINES - 201)),
            array_column($earlier[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
        $this->assertFalse($earlier[LogsReadLinesReplyDTO::rotated]);
        $this->assertSame($first[LogsReadLinesReplyDTO::fileId], $earlier[LogsReadLinesReplyDTO::fileId]);
    }

    /**
     * Between two pages the rotation renamed the live file away and a new one took the name. The
     * cursor belongs to the old file, so Earlier reads nothing of the new one and says so, with the
     * newcomer's label (HIL-2566).
     */
    public function testEarlierAfterARotationAnswersRotatedAndReadsNothing(): void
    {
        $lines = [];
        for ($index = 0; $index < self::ONE_PAST_A_PAGE_LINES; $index++) {
            $lines[] = "[2026-08-01T00:00:00.000Z] old line {$index}";
        }
        $this->write('worker-0.log', implode("\n", $lines) . "\n");
        $this->read($this->request(LogsReadLinesActionDTO::SOURCE_LIVE, null, 'worker-0.log'));
        $first = $this->acked();
        $this->assertTrue($first[LogsReadLinesReplyDTO::hasMore]);
        rename($this->dir . DIRECTORY_SEPARATOR . 'worker-0.log', $this->dir . DIRECTORY_SEPARATOR . 'worker-0.log.rotated');
        $this->write('worker-0.log', "[2026-08-01T00:00:02.000Z] new first\n[2026-08-01T00:00:03.000Z] new second\n");

        $this->read($this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE,
            null,
            'worker-0.log',
            cursor: $first[LogsReadLinesReplyDTO::nextCursor],
            fileId: $first[LogsReadLinesReplyDTO::fileId],
        ));

        $earlier = $this->acked();
        $this->assertTrue($earlier[LogsReadLinesReplyDTO::rotated]);
        $this->assertTrue($earlier[LogsReadLinesReplyDTO::readable]);
        $this->assertSame([], $earlier[LogsReadLinesReplyDTO::lines]);
        $this->assertNull($earlier[LogsReadLinesReplyDTO::nextCursor]);
        $this->assertFalse($earlier[LogsReadLinesReplyDTO::hasMore]);
        $this->assertNull($earlier[LogsReadLinesReplyDTO::anchorFound]);
        $this->assertSame($this->fileLabel('worker-0.log'), $earlier[LogsReadLinesReplyDTO::fileId]);
        $this->assertNotSame($first[LogsReadLinesReplyDTO::fileId], $earlier[LogsReadLinesReplyDTO::fileId]);
    }

    /**
     * The one place the wire's unix stamp meets the directory name rotation writes.
     */
    public function testABatchIsReadFromTheDirectoryItsTimestampNames(): void
    {
        $this->writeBatch('worker-0.log', "[2026-08-01T00:00:00.000Z] archived\n");

        new LogStoreAgent()->onSignalAgent(
            new AgentSignalData($this->request(
                LogsReadLinesActionDTO::SOURCE_BATCH,
                $this->batchTimestamp(),
                'worker-0.log',
            )),
            'agent',
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
        );

        $reply = $this->acked();
        $this->assertTrue($reply[LogsReadLinesReplyDTO::readable]);
        $this->assertSame(
            ['archived'],
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
    }

    /**
     * A stack trace has no level of its own and belongs to the error above it. Filtering for
     * ERROR must therefore carry it along, or the operator gets the sentence without the trace.
     */
    public function testAFilteredReadCarriesTheContinuationLinesOfTheEntriesItKeeps(): void
    {
        $this->write(
            'worker-0.log',
            "[2026-08-01T00:00:00.000Z] quiet\n[2026-08-01T00:00:01.000Z] ERROR: boom\n    #0 somewhere.php\n",
        );

        new LogStoreAgent()->onSignalAgent(
            new AgentSignalData($this->request(
                LogsReadLinesActionDTO::SOURCE_LIVE,
                null,
                'worker-0.log',
                Logger::LEVEL_ERROR,
            )),
            'agent',
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
        );

        $reply = $this->acked();
        $this->assertSame(
            ['boom', '    #0 somewhere.php'],
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::text),
        );
        $this->assertSame(
            ['2026-08-01T00:00:01.000Z', null],
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::time),
        );
        $this->assertSame(
            [false, true],
            array_column($reply[LogsReadLinesReplyDTO::lines], LogsReadLinesReplyDTO::isContinuation),
        );
    }

    public function testAViewerReadsTimesAndLevelsButNoTextEvenOnAContinuation(): void
    {
        $this->write('worker-0.log', "[2026-08-01T00:00:01.000Z] ERROR: private text\nprivate continuation\n");

        $this->read($this->request(LogsReadLinesActionDTO::SOURCE_LIVE, null, 'worker-0.log', hideText: true));

        $lines = $this->acked()[LogsReadLinesReplyDTO::lines];
        $this->assertSame([HiddenValue::mark(), HiddenValue::mark()], array_column($lines, LogsReadLinesReplyDTO::text));
        $this->assertSame(['2026-08-01T00:00:01.000Z', null], array_column($lines, LogsReadLinesReplyDTO::time));
        $this->assertSame([Logger::LEVEL_ERROR, Logger::LEVEL_ERROR], array_column($lines, LogsReadLinesReplyDTO::level));
        $this->assertSame([false, true], array_column($lines, LogsReadLinesReplyDTO::isContinuation));
    }

    public function testAnAnchoredReadAndAnAnchorMissBothHideTheirPages(): void
    {
        $this->write('worker-0.log', "[2026-08-01T00:00:01.000Z] first\n[2026-08-01T00:00:02.000Z] second\n");

        $this->read($this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE,
            null,
            'worker-0.log',
            anchorAtMs: $this->milliseconds('2026-08-01 00:00:01', 0),
            hideText: true,
        ));
        $found = $this->acked();
        $this->assertTrue($found[LogsReadLinesReplyDTO::anchorFound]);
        $this->assertSame([HiddenValue::mark(), HiddenValue::mark()], array_column(
            $found[LogsReadLinesReplyDTO::lines],
            LogsReadLinesReplyDTO::text,
        ));

        $this->read($this->request(
            LogsReadLinesActionDTO::SOURCE_LIVE,
            null,
            'worker-0.log',
            anchorAtMs: $this->milliseconds('2026-07-31 00:00:00', 0),
            hideText: true,
        ));
        $missed = $this->acked();
        $this->assertFalse($missed[LogsReadLinesReplyDTO::anchorFound]);
        $this->assertSame([HiddenValue::mark(), HiddenValue::mark()], array_column(
            $missed[LogsReadLinesReplyDTO::lines],
            LogsReadLinesReplyDTO::text,
        ));
    }

    public function testAFileThatIsNotThereIsAnAnswerAndNotAFailure(): void
    {
        new LogStoreAgent()->onSignalAgent(
            new AgentSignalData($this->request(LogsReadLinesActionDTO::SOURCE_LIVE, null, 'never-existed.log')),
            'agent',
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
        );

        $reply = $this->acked();
        $this->assertFalse($reply[LogsReadLinesReplyDTO::readable]);
        $this->assertSame([], $reply[LogsReadLinesReplyDTO::lines]);
    }

    public function testAPathClimbingOutOfTheLogRootIsRefusedAsUnreadable(): void
    {
        new LogStoreAgent()->onSignalAgent(
            new AgentSignalData($this->request(
                LogsReadLinesActionDTO::SOURCE_LIVE,
                null,
                '../' . basename($this->logFile),
            )),
            'agent',
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
        );

        $this->assertFalse($this->acked()[LogsReadLinesReplyDTO::readable]);
    }

    /**
     * A batch naming no batch cannot be turned into a path at all. It still gets an ack, because
     * the browser is waiting on one either way.
     */
    public function testABatchReadCarryingNoTimestampIsAnsweredUnreadable(): void
    {
        new LogStoreAgent()->onSignalAgent(
            new AgentSignalData($this->request(LogsReadLinesActionDTO::SOURCE_BATCH, null, 'worker-0.log')),
            'agent',
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
        );

        $this->assertFalse($this->acked()[LogsReadLinesReplyDTO::readable]);
    }

    public function testAnUntrackedReadIsNotReadAndNotAnswered(): void
    {
        $this->write('worker-0.log', "[2026-08-01T00:00:00.000Z] first\n");

        new LogStoreAgent()->onSignalAgent(
            new AgentSignalData($this->request(
                LogsReadLinesActionDTO::SOURCE_LIVE,
                null,
                'worker-0.log',
                null,
                null,
            )),
            'agent',
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
        );

        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'There is no ack to correlate, so there is no ack');
    }

    /**
     * Builds one read frame as the viewer page hands it over.
     *
     * @param string $source Which half of the store to read
     * @param ?int $batchTimestamp Unix timestamp of the batch, or null
     * @param string $stream File name of the stream inside the source
     * @param ?string $level Level filter, or null for any level
     * @param ?string $requestId Request id to answer on, or null for an untracked read
     * @param ?int $cursor Byte offset to continue from, or null for the first page
     * @param ?int $anchorAtMs Unix milliseconds of the entry to open the file on, or null for a read from the tail
     * @param bool $hideText Whether the answer must hide line text
     * @param ?string $fileId Label of the file the cursor was measured in, or null without a cursor
     * @return LogsReadLinesSignalData Frame the owner receives
     */
    private function request(
        string $source,
        ?int $batchTimestamp,
        string $stream,
        ?string $level = null,
        ?string $requestId = self::REQUEST_ID,
        ?int $cursor = null,
        ?int $anchorAtMs = null,
        bool $hideText = false,
        ?string $fileId = null,
    ): LogsReadLinesSignalData {
        return new LogsReadLinesSignalData(
            nodeId: '',
            source: $source,
            batchTimestamp: $batchTimestamp,
            stream: $stream,
            level: $level,
            substring: null,
            cursor: $cursor,
            anchorAtMs: $anchorAtMs,
            acceptKey: self::ACCEPT_KEY,
            action: HilosSignalConstants::LOGS_READ_LINES,
            requestId: $requestId,
            hideText: $hideText,
            fileId: $fileId,
        );
    }

    /**
     * Hands one read to a fresh owner, the way the viewer page's frame reaches it.
     *
     * @param LogsReadLinesSignalData $request Frame the owner receives
     */
    private function read(LogsReadLinesSignalData $request): void
    {
        new LogStoreAgent()->onSignalAgent(
            new AgentSignalData(LogsReadLinesSignalData::fromArray($request->toArray())),
            'agent',
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
        );
    }

    /**
     * The unix milliseconds a line stamped with this UTC time is read as.
     *
     * @param string $stamp UTC time without milliseconds
     * @param int $milliseconds Millisecond part of the stamp
     * @return int Unix milliseconds
     */
    private function milliseconds(string $stamp, int $milliseconds): int
    {
        return strtotime($stamp . ' UTC') * 1000 + $milliseconds;
    }

    /**
     * Reads back the success ack the owner sent, and nothing but it.
     *
     * @return array<string, mixed> Reply the ack carries
     */
    private function acked(): array
    {
        $signal = Hilos::$sr?->getNextQueuedSignal();

        $this->assertNotNull($signal, 'The owner is the last step of the action and owes an ack');
        $this->assertSame(SignalConstants::ACTION_SUCCESS, $signal->signalName->getName());
        $this->assertInstanceOf(WebSocketSignalData::class, $signal->data);
        $this->assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        $this->assertInstanceOf(PageActionSuccessSignalData::class, $signal->data->data);
        $this->assertSame(HilosSignalConstants::LOGS_READ_LINES, $signal->data->data->action);
        $this->assertSame(self::REQUEST_ID, $signal->data->data->requestId);
        $this->assertNotNull($signal->data->data->reply);
        $this->assertNull(Hilos::$sr?->getNextQueuedSignal(), 'One read is one ack');

        return $signal->data->data->reply;
    }

    /**
     * @return int Unix timestamp of the fixture batch, as the wire carries it
     */
    private function batchTimestamp(): int
    {
        $parsed = DateTimeImmutable::createFromFormat(
            '!' . LogRotationConstants::TIMESTAMP_FORMAT,
            self::BATCH_DIR,
            new DateTimeZone(TimeConstants::UTC_TIME_ZONE),
        );
        $this->assertNotFalse($parsed);

        return $parsed->getTimestamp();
    }

    /**
     * Writes one live log file at the log root.
     *
     * @param string $name Basename to write
     * @param string $contents File contents
     */
    private function write(string $name, string $contents): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . $name, $contents);
    }

    /**
     * Label `"<dev>:<ino>"` of the live file now under this name, asked of the path afresh.
     *
     * @param string $name Basename of the live file
     * @return string Device and inode of the file, joined by a colon
     */
    private function fileLabel(string $name): string
    {
        $path = $this->dir . DIRECTORY_SEPARATOR . $name;
        clearstatcache(true, $path);
        $stat = stat($path);
        $this->assertNotFalse($stat);

        return $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * Writes one file into the fixture's rotated batch.
     *
     * @param string $name Basename to write
     * @param string $contents File contents
     */
    private function writeBatch(string $name, string $contents): void
    {
        $batch = $this->dir . DIRECTORY_SEPARATOR . LogRotationConstants::LOG_ARCHIVE_SUBDIR_NAME
            . DIRECTORY_SEPARATOR . self::BATCH_DIR;
        if (!mkdir($batch, 0755, true) && !is_dir($batch)) {
            $this->fail("Could not create fixture batch: {$batch}");
        }
        file_put_contents($batch . DIRECTORY_SEPARATOR . $name, $contents);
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
