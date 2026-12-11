<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Log;

use Closure;
use Hilos\Core\Daemon\DaemonCrashReason;
use Hilos\Core\Daemon\DaemonOutputQuote;
use Hilos\Log\LogLine;
use Hilos\Log\LogLinePage;
use Hilos\Log\LogLineReader;
use Hilos\Log\LogReadQuery;
use Hilos\Log\LogStoreReader;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the single-file log line read primitive (HIL-384).
 *
 * Drives a fixture log file mirroring real {@see Logger} output — timestamped INFO/ERROR/WARNING/DEBUG
 * entries, a wrapped stack trace, and an agent-pipe line — and locks: forward and backward pagination
 * cursors, the per-line level heuristic, continuation inheritance (so an ERROR filter also carries the
 * stack trace), the level and substring filters, and the traversal/availability guard. Also locks the
 * window ceiling a backward scan may be given, the stamp of a line, and the search for the line an entry
 * was written on (HIL-868), a backward read of a file still being written, which leaves the line being
 * written out and ends at the last whole line (HIL-2564), and the label of the file a page was read from,
 * against which a cursor taken from a rotated file is refused (HIL-2566).
 */
final class LogLineReaderTest extends TestCase
{
    /** Temp log root created per test; removed in {@see tearDown()}. */
    private string $root;

    /**
     * Fixture lines in file order; the text and the level each line must be classified as.
     *
     * @var list<array{text: string, level: string, continuation: bool}>
     */
    private const array FIXTURE = [
        ['text' => '[2026-07-28T12:00:00.001Z] server started', 'level' => Logger::LEVEL_INFO, 'continuation' => false],
        ['text' => '[2026-07-28T12:00:00.002Z] ERROR: connection failed', 'level' => Logger::LEVEL_ERROR, 'continuation' => false],
        ['text' => '#0 /app/foo.php(10): bar()', 'level' => Logger::LEVEL_ERROR, 'continuation' => true],
        ['text' => '#1 {main}', 'level' => Logger::LEVEL_ERROR, 'continuation' => true],
        ['text' => '[2026-07-28T12:00:00.003Z] WARNING: retrying', 'level' => Logger::LEVEL_WARNING, 'continuation' => false],
        ['text' => '[2026-07-28T12:00:00.004Z] DEBUG: tick', 'level' => Logger::LEVEL_DEBUG, 'continuation' => false],
        ['text' => '[AGENT_LOG]agent-7|ERROR|[2026-07-28T12:00:00.005Z] agent boom', 'level' => Logger::LEVEL_ERROR, 'continuation' => false],
        ['text' => '[2026-07-28T12:00:00.006Z] all good', 'level' => Logger::LEVEL_INFO, 'continuation' => false],
    ];

    /**
     * Bytes of non-matching padding written past the matches in the window-growth test.
     *
     * Above the reader's own 64 KiB window step, so the backward scan has to take more than one of them before it
     * can say whether an older match remains.
     */
    private const int PADDING_BYTES = 70000;

    /**
     * Ceiling put on the backward reads of the window-ceiling and anchor-search tests.
     *
     * Below the reader's own 64 KiB window step, so the ceiling rather than the step decides where the first window ends.
     */
    private const int CEILING_BYTES = 4096;

    /** The reader's own window step, which the chunk-edge test has to know to place a line across it. */
    private const int WINDOW_STEP_BYTES = 65536;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('hilos-log-', true);
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testUtcStampAndAnchorKeepExactMillisecondsInAnotherProcessZone(): void
    {
        $previousZone = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');
        try {
            $lines = ['[2026-01-01T00:30:05.122Z] before', '[2026-01-01T00:30:05.123Z] WARNING: target'];
            $this->writeLines('worker-1.log', $lines);
            $this->assertSame(1767227405123, LogLineReader::stampMilliseconds($lines[1]));
            $this->assertSame('2026-01-01T00:30:05.123Z', LogLineReader::stampText($lines[1]));
            $this->assertSame(
                strlen($lines[0]) + 1,
                new LogLineReader($this->root)->locate('worker-1.log', 1767227405123, self::CEILING_BYTES),
            );
        } finally {
            date_default_timezone_set($previousZone);
        }
    }

    public function testLegacyAndImpossibleStampsStayWholeAndAreContinuations(): void
    {
        $lines = [
            '[2026-01-01 00:30:05.123] WARNING: no zone',
            '[2026-01-01T00:30:05.123] WARNING: missing Z',
            '[2026-01-01T00:30:05Z] WARNING: missing milliseconds',
            '[2026-02-31T00:30:05.123Z] WARNING: impossible date',
            '[2026-01-01T24:30:05.123Z] WARNING: impossible clock',
            '[2026-01-01T00:30:05.123+00:00] WARNING: offset',
        ];
        $this->writeLines('worker-1.log', $lines);
        foreach ($lines as $line) {
            $this->assertNull(LogLineReader::stampText($line));
            $this->assertNull(LogLineReader::stampMilliseconds($line));
            $this->assertSame($line, LogLineReader::entryText($line));
        }
        $page = new LogLineReader($this->root)->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));
        $this->assertCount(6, $page->lines);
        foreach ($page->lines as $line) {
            $this->assertTrue($line->isContinuation);
            $this->assertSame(Logger::LEVEL_INFO, $line->detectedLevel);
        }
    }

    public function testEntryStampAndTextUseOneServerSideReadingOfBothLevelPrefixes(): void
    {
        $this->assertSame('2026-07-28T12:00:00.003Z', LogLineReader::stampText('[2026-07-28T12:00:00.003Z] [WARNING] retrying'));
        $this->assertSame('retrying', LogLineReader::entryText('[2026-07-28T12:00:00.003Z] [WARNING] retrying'));
        $this->assertSame('retrying', LogLineReader::entryText('[2026-07-28T12:00:00.003Z] WARNING: retrying'));
        $this->assertSame('failure', LogLineReader::entryText('[2026-07-28T12:00:00.003Z] failure'));
        $this->assertNull(LogLineReader::stampText('#0 /app/foo.php(10): bar()'));
        $this->assertSame('#0 /app/foo.php(10): bar()', LogLineReader::entryText('#0 /app/foo.php(10): bar()'));
        $agentLine = '[AGENT_LOG]agent-7|ERROR|[2026-07-28T12:00:00.005Z] agent boom';
        $this->assertNull(LogLineReader::stampText($agentLine));
        $this->assertSame($agentLine, LogLineReader::entryText($agentLine));
    }

    public function testRestoreRecordAfterWarningHasItsOwnHeadAndMoment(): void
    {
        $warning = '[2026-07-28T12:00:00.003Z] WARNING: retrying';
        $restore = '[2026-07-28T12:00:00.004Z] Restore: {"step":"prepared"}';
        $this->writeLines('worker-1.log', [$warning, $restore]);

        $page = new LogLineReader($this->root)->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));

        $this->assertSame([false, false], array_map(static fn(LogLine $line): bool => $line->isContinuation, $page->lines));
        $this->assertSame(
            [Logger::LEVEL_WARNING, Logger::LEVEL_INFO],
            array_map(static fn(LogLine $line): string => $line->detectedLevel, $page->lines),
        );
        $this->assertSame(
            ['2026-07-28T12:00:00.003Z', '2026-07-28T12:00:00.004Z'],
            array_map(static fn(LogLine $line): ?string => LogLineReader::stampText($line->text), $page->lines),
        );
    }

    /** Quoted ISO stamps remain continuations between the crash entry and the next real entry. */
    public function testQuotedIsoStampsRemainCrashContinuations(): void
    {
        $quote = DaemonOutputQuote::markedAt($this->root . '/daemon.log', $this->root . '/daemon-error.log');
        $this->writeLines('daemon-error.log', [
            '[2026-11-03T12:00:00.001Z] first master failure',
            '[2026-11-03T12:00:00.002Z] second master failure',
            '[2026-11-03T12:00:00.003Z] WARNING: probe',
        ]);
        $crash = '[2026-11-03T12:00:00.004Z] ERROR: Daemon process exited: '
            . DaemonCrashReason::render(255, null, 0.5, $quote->render(2000));
        file_put_contents(
            $this->root . '/daemon-error.log',
            $crash . "\n[2026-11-03T12:00:00.005Z] next entry\n",
            FILE_APPEND,
        );
        $reader = new LogLineReader($this->root, new LogStoreReader($this->root, [], 'daemon-error.log'));

        foreach ([LogReadQuery::ANCHOR_HEAD, LogReadQuery::ANCHOR_TAIL] as $anchor) {
            $page = $reader->read('daemon-error.log', new LogReadQuery($anchor));
            $this->assertTrue($page->readable);
            $this->assertCount(7, $page->lines);
            $this->assertSame(
                [false, false, false, false, true, true, false],
                array_map(static fn(LogLine $line): bool => $line->isContinuation, $page->lines),
            );
            $this->assertSame(
                [
                    '2026-11-03T12:00:00.001Z',
                    '2026-11-03T12:00:00.002Z',
                    '2026-11-03T12:00:00.003Z',
                    '2026-11-03T12:00:00.004Z',
                    null,
                    null,
                    '2026-11-03T12:00:00.005Z',
                ],
                array_map(static fn(LogLine $line): ?string => LogLineReader::stampText($line->text), $page->lines),
            );
        }
    }

    public function testHeadReadsFirstLinesAndReportsMore(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $page = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD, limit: 3));

        $this->assertTrue($page->readable);
        $this->assertSame(
            [self::FIXTURE[0]['text'], self::FIXTURE[1]['text'], self::FIXTURE[2]['text']],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
        $this->assertTrue($page->hasMore);
        $this->assertNotNull($page->nextCursor);
    }

    public function testHeadCursorWalksTheWholeFile(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $collected = [];
        $cursor = null;
        do {
            $page = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD, cursor: $cursor, limit: 3));
            foreach ($page->lines as $line) {
                $collected[] = $line->text;
            }
            $cursor = $page->nextCursor;
        } while ($page->hasMore);

        $this->assertSame(array_column(self::FIXTURE, 'text'), $collected);
    }

    public function testTailReturnsLastLinesInFileOrder(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $page = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3));

        $this->assertSame(
            [self::FIXTURE[5]['text'], self::FIXTURE[6]['text'], self::FIXTURE[7]['text']],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
        $this->assertTrue($page->hasMore);
    }

    public function testTailCursorWalksBackwardToStart(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $pages = [];
        $cursor = null;
        do {
            $page = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, cursor: $cursor, limit: 3));
            array_unshift($pages, array_map(static fn (LogLine $line): string => $line->text, $page->lines));
            $cursor = $page->nextCursor;
        } while ($page->hasMore);

        $this->assertSame(array_column(self::FIXTURE, 'text'), array_merge(...$pages));
    }

    public function testALiveTailLeavesTheLineBeingWrittenOutAndEndsAtTheLastWholeLine(): void
    {
        $this->writeFixture('worker-1.log');
        $this->appendUnfinished('worker-1.log', '[2026-07-28T12:00:00.007Z] half wri');
        $reader = new LogLineReader($this->root);

        $page = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, stillWritten: true));

        $this->assertSame(
            [self::FIXTURE[5]['text'], self::FIXTURE[6]['text'], self::FIXTURE[7]['text']],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
        $this->assertSame($this->writtenBytes(array_column(self::FIXTURE, 'text')), $page->endCursor);
    }

    public function testAFinalTailKeepsAFragmentWithoutNewlineAsItsLastLine(): void
    {
        $this->writeFixture('worker-1.log');
        $this->appendUnfinished('worker-1.log', '[2026-07-28T12:00:00.007Z] written without a newline');
        $reader = new LogLineReader($this->root);

        $page = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3));

        $this->assertSame(
            [self::FIXTURE[6]['text'], self::FIXTURE[7]['text'], '[2026-07-28T12:00:00.007Z] written without a newline'],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
        $this->assertNull($page->endCursor);
    }

    public function testALiveTailOfOneUnfinishedLineOrOfAnEmptyFileEndsAtTheStart(): void
    {
        $this->appendUnfinished('worker-1.log', '[2026-07-28T12:00:00.001Z] half wri');
        file_put_contents($this->root . DIRECTORY_SEPARATOR . 'worker-2.log', '');
        $reader = new LogLineReader($this->root);
        $query = new LogReadQuery(LogReadQuery::ANCHOR_TAIL, stillWritten: true);

        $unfinished = $reader->read('worker-1.log', $query);
        $empty = $reader->read('worker-2.log', $query);

        $this->assertSame([], $unfinished->lines);
        $this->assertSame(0, $unfinished->endCursor);
        $this->assertSame([], $empty->lines);
        $this->assertSame(0, $empty->endCursor);
    }

    public function testALiveTailWithoutAMatchStillEndsAtTheLastWholeLine(): void
    {
        $this->writeFixture('worker-1.log');
        $this->appendUnfinished('worker-1.log', '[2026-07-28T12:00:00.007Z] needle half wri');
        $reader = new LogLineReader($this->root);

        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, substring: 'needle', stillWritten: true),
        );

        $this->assertSame([], $page->lines);
        $this->assertFalse($page->hasMore);
        $this->assertSame($this->writtenBytes(array_column(self::FIXTURE, 'text')), $page->endCursor);
    }

    public function testAnEarlierPageOfALiveFileIsTheSameAsOfAFinalOne(): void
    {
        $this->writeFixture('worker-1.log');
        $this->appendUnfinished('worker-1.log', '[2026-07-28T12:00:00.007Z] half wri');
        $reader = new LogLineReader($this->root);
        $latest = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, stillWritten: true));

        $live = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, cursor: $latest->nextCursor, limit: 3, stillWritten: true),
        );
        $final = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, cursor: $latest->nextCursor, limit: 3),
        );

        $this->assertEquals($final, $live);
        $this->assertSame(
            [self::FIXTURE[2]['text'], self::FIXTURE[3]['text'], self::FIXTURE[4]['text']],
            array_map(static fn (LogLine $line): string => $line->text, $live->lines),
        );
        $this->assertNull($live->endCursor);
    }

    /**
     * A line being written that outgrows two window steps and the 1 MiB a pass reads undeclared: its end is searched
     * for once, back from the end of the file, under one declaration — a search that grew windows over it would
     * declare each of them.
     */
    public function testALiveTailWhoseLineBeingWrittenOutgrowsTwoWindowsIsSearchedOnceAndDeclared(): void
    {
        $lines = [
            '[2026-07-28T12:00:00.001Z] first',
            '[2026-07-28T12:00:00.002Z] second',
            '[2026-07-28T12:00:00.003Z] third',
            '[2026-07-28T12:00:00.004Z] fourth',
        ];
        $this->writeLines('worker-1.log', $lines);
        $this->appendUnfinished('worker-1.log', str_repeat('x', 1_048_576 + 2 * self::WINDOW_STEP_BYTES));
        $declared = [];
        $reader = new LogLineReader(
            $this->root,
            longOperation: static function (string $what, float $seconds, Closure $read) use (&$declared): mixed {
                $declared[] = [$what, $seconds];
                return $read();
            },
        );

        $page = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, stillWritten: true));

        $this->assertSame(array_slice($lines, -3), array_map(static fn (LogLine $line): string => $line->text, $page->lines));
        $this->assertSame($this->writtenBytes($lines), $page->endCursor);
        $this->assertSame([['scan log file', 2.0]], $declared);
    }

    public function testALiveTailOfALargeFileWhoseLineBeingWrittenIsShortDeclaresNothing(): void
    {
        $lines = [
            str_repeat('x', 1_048_576),
            '[2026-07-28T12:00:00.001Z] first',
            '[2026-07-28T12:00:00.002Z] second',
            '[2026-07-28T12:00:00.003Z] third',
            '[2026-07-28T12:00:00.004Z] fourth',
        ];
        $this->writeLines('worker-1.log', $lines);
        $this->appendUnfinished('worker-1.log', '[2026-07-28T12:00:00.005Z] half wri');
        $declared = [];
        $reader = new LogLineReader(
            $this->root,
            longOperation: static function (string $what, float $seconds, Closure $read) use (&$declared): mixed {
                $declared[] = [$what, $seconds];
                return $read();
            },
        );

        $page = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, stillWritten: true));

        $this->assertSame(array_slice($lines, -3), array_map(static fn (LogLine $line): string => $line->text, $page->lines));
        $this->assertSame($this->writtenBytes($lines), $page->endCursor);
        $this->assertSame([], $declared);
    }

    public function testLevelIsDetectedPerLine(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $page = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD, limit: 100));

        $this->assertSame(
            array_column(self::FIXTURE, 'level'),
            array_map(static fn (LogLine $line): string => $line->detectedLevel, $page->lines),
        );
        $this->assertSame(
            array_column(self::FIXTURE, 'continuation'),
            array_map(static fn (LogLine $line): bool => $line->isContinuation, $page->lines),
        );
    }

    public function testErrorFilterCarriesTheStackTrace(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_HEAD, limit: 100, levelFilter: Logger::LEVEL_ERROR),
        );

        // Lines 2 (ERROR), 3-4 (its continuation), 7 (agent ERROR) — the INFO/WARNING/DEBUG lines drop.
        $this->assertSame(
            [self::FIXTURE[1]['text'], self::FIXTURE[2]['text'], self::FIXTURE[3]['text'], self::FIXTURE[6]['text']],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
    }

    public function testEveryLineOfTheDaemonErrorStreamIsError(): void
    {
        $lines = [
            '[2026-07-28T12:00:00.001Z] first failure',
            '[2026-07-28T12:00:00.002Z] second failure',
            '#0 /app/foo.php(10): bar()',
        ];
        $this->writeLines('daemon-error.log', $lines);
        $reader = new LogLineReader(
            $this->root,
            new LogStoreReader($this->root, [], 'daemon-error.log'),
        );

        $page = $reader->read('daemon-error.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));

        $this->assertSame(
            [Logger::LEVEL_ERROR, Logger::LEVEL_ERROR, Logger::LEVEL_ERROR],
            array_map(static fn (LogLine $line): string => $line->detectedLevel, $page->lines),
        );
        $this->assertSame(
            [false, false, true],
            array_map(static fn (LogLine $line): bool => $line->isContinuation, $page->lines),
        );
    }

    public function testAnErrorStreamIsKnownByItsSuffixInsideAnArchiveBatch(): void
    {
        $relativePath = 'archive/2026-07-28-12-00-00Z/worker-regular-1.error.log';
        mkdir(dirname($this->root . DIRECTORY_SEPARATOR . $relativePath), recursive: true);
        file_put_contents(
            $this->root . DIRECTORY_SEPARATOR . $relativePath,
            "[2026-07-28T12:00:00.001Z] archived failure\n",
        );
        $reader = new LogLineReader($this->root, new LogStoreReader($this->root));

        $page = $reader->read($relativePath, new LogReadQuery(LogReadQuery::ANCHOR_HEAD));

        $this->assertSame(Logger::LEVEL_ERROR, $page->lines[0]->detectedLevel);
    }

    public function testALevelWordOpeningAnErrorStreamLineIsText(): void
    {
        $text = '[2026-07-28T12:00:00.001Z] WARNING: disk almost full';
        $this->writeLines('agent-x.error.log', [$text]);
        $reader = new LogLineReader($this->root, new LogStoreReader($this->root));

        $page = $reader->read('agent-x.error.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));

        $this->assertSame($text, $page->lines[0]->text);
        $this->assertSame(Logger::LEVEL_ERROR, $page->lines[0]->detectedLevel);
    }

    public function testTheErrorFilterReturnsTheWholeErrorStreamAndInfoNothing(): void
    {
        $lines = [
            '[2026-07-28T12:00:00.001Z] first failure',
            '[2026-07-28T12:00:00.002Z] second failure',
            '#0 /app/foo.php(10): bar()',
        ];
        $this->writeLines('daemon-error.log', $lines);
        $reader = new LogLineReader(
            $this->root,
            new LogStoreReader($this->root, [], 'daemon-error.log'),
        );

        $errorPage = $reader->read(
            'daemon-error.log',
            new LogReadQuery(LogReadQuery::ANCHOR_HEAD, levelFilter: Logger::LEVEL_ERROR),
        );
        $infoPage = $reader->read(
            'daemon-error.log',
            new LogReadQuery(LogReadQuery::ANCHOR_HEAD, levelFilter: Logger::LEVEL_INFO),
        );

        $this->assertSame($lines, array_map(static fn (LogLine $line): string => $line->text, $errorPage->lines));
        $this->assertSame([], $infoPage->lines);
    }

    public function testAReaderWithoutAStoreKnowsNoErrorStream(): void
    {
        $this->writeLines('daemon-error.log', ['[2026-07-28T12:00:00.001Z] failure']);
        $reader = new LogLineReader($this->root);

        $page = $reader->read('daemon-error.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));

        $this->assertSame(Logger::LEVEL_INFO, $page->lines[0]->detectedLevel);
    }

    public function testSubstringFilterKeepsOnlyMatchingLines(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_HEAD, limit: 100, substring: 'retry'),
        );

        $this->assertSame(
            [self::FIXTURE[4]['text']],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
    }

    public function testTailWithLevelFilterKeepsLastMatches(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 2, levelFilter: Logger::LEVEL_ERROR),
        );

        // The four ERROR lines are 2,3,4,7; the last two in file order are the continuation #1 and the agent line.
        $this->assertSame(
            [self::FIXTURE[3]['text'], self::FIXTURE[6]['text']],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
    }

    public function testATailWindowOpeningInsideAnEntryTakesTheLevelOfItsHead(): void
    {
        $lines = [
            '[2026-07-28T12:00:00.001Z] ERROR: connection failed',
            'continuation 1 ' . str_repeat('a', 1000),
            'continuation 2 ' . str_repeat('b', 16000),
            'continuation 3 ' . str_repeat('c', 16000),
            'continuation 4 ' . str_repeat('d', 16000),
            'continuation 5 ' . str_repeat('e', 16000),
        ];
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);

        $errorPage = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, levelFilter: Logger::LEVEL_ERROR),
        );
        $infoPage = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 100, levelFilter: Logger::LEVEL_INFO),
        );

        $this->assertSame(array_slice($lines, -3), array_map(static fn (LogLine $line): string => $line->text, $errorPage->lines));
        $this->assertSame([], $infoPage->lines);
    }

    public function testATailUnderACeilingDoesNotLookBack(): void
    {
        $lines = [
            '[2026-07-28T12:00:00.001Z] ERROR: connection failed',
            str_repeat('x', 5000),
            '#1 first frame',
            '#2 second frame',
            '#3 third frame',
        ];
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);

        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 100, maxWindowBytes: self::CEILING_BYTES),
        );

        $this->assertSame(
            [Logger::LEVEL_INFO, Logger::LEVEL_INFO, Logger::LEVEL_INFO],
            array_map(static fn (LogLine $line): string => $line->detectedLevel, $page->lines),
        );
    }

    public function testAHeadReadStartingOnAContinuationLooksBackForItsEntry(): void
    {
        $lines = [
            '[2026-07-28T12:00:00.001Z] ERROR: connection failed',
            '#0 /app/foo.php(10): bar()',
        ];
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);
        $cursor = strlen($lines[0]) + 1;

        $detected = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_HEAD, cursor: $cursor),
        );
        $inherited = $reader->read(
            'worker-1.log',
            new LogReadQuery(
                LogReadQuery::ANCHOR_HEAD,
                cursor: $cursor,
                inheritedLevel: Logger::LEVEL_INFO,
            ),
        );

        $this->assertSame(Logger::LEVEL_ERROR, $detected->lines[0]->detectedLevel);
        $this->assertSame(Logger::LEVEL_INFO, $inherited->lines[0]->detectedLevel);
    }

    public function testLookingBackStopsAfterOneReadStep(): void
    {
        $lines = [
            '[2026-07-28T12:00:00.001Z] ERROR: connection failed',
            str_repeat('x', self::PADDING_BYTES),
            '#1 {main}',
        ];
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);
        $cursor = strlen($lines[0]) + strlen($lines[1]) + 2;

        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_HEAD, cursor: $cursor),
        );

        $this->assertSame(Logger::LEVEL_INFO, $page->lines[0]->detectedLevel);
    }

    public function testTailLastPageOfAFilteredSetPromisesNoMore(): void
    {
        $this->writeLines('worker-1.log', [
            '[2026-07-28T12:00:00.001Z] unrelated',
            '[2026-07-28T12:00:00.002Z] unrelated',
            '[2026-07-28T12:00:00.003Z] unrelated',
            '[2026-07-28T12:00:00.004Z] needle 1',
            '[2026-07-28T12:00:00.005Z] needle 2',
            '[2026-07-28T12:00:00.006Z] needle 3',
            '[2026-07-28T12:00:00.007Z] needle 4',
        ]);
        $reader = new LogLineReader($this->root);

        $first = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, substring: 'needle'),
        );

        $this->assertSame(
            ['[2026-07-28T12:00:00.005Z] needle 2', '[2026-07-28T12:00:00.006Z] needle 3', '[2026-07-28T12:00:00.007Z] needle 4'],
            array_map(static fn (LogLine $line): string => $line->text, $first->lines),
        );
        $this->assertTrue($first->hasMore);

        // The page that carries the last match answers that none is left, so the viewer is not invited to ask again.
        $last = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, cursor: $first->nextCursor, limit: 3, substring: 'needle'),
        );

        $this->assertSame(
            ['[2026-07-28T12:00:00.004Z] needle 1'],
            array_map(static fn (LogLine $line): string => $line->text, $last->lines),
        );
        $this->assertFalse($last->hasMore);
        $this->assertNull($last->nextCursor);
    }

    public function testTailSetSizedExactlyToThePagePromisesNoMore(): void
    {
        $this->writeLines('worker-1.log', [
            '[2026-07-28T12:00:00.001Z] unrelated',
            '[2026-07-28T12:00:00.002Z] unrelated',
            '[2026-07-28T12:00:00.003Z] needle 1',
            '[2026-07-28T12:00:00.004Z] needle 2',
            '[2026-07-28T12:00:00.005Z] needle 3',
        ]);
        $reader = new LogLineReader($this->root);

        // A set sized to a whole number of pages is the second way to reach the same defect: the first page is
        // already the last one, and the non-matching bytes in front of it must not promise an older page.
        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, substring: 'needle'),
        );

        $this->assertSame(
            ['[2026-07-28T12:00:00.003Z] needle 1', '[2026-07-28T12:00:00.004Z] needle 2', '[2026-07-28T12:00:00.005Z] needle 3'],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
        $this->assertFalse($page->hasMore);
        $this->assertNull($page->nextCursor);
    }

    public function testTailGrowsThroughChunksToAnswerHasMore(): void
    {
        $lines = [
            '[2026-07-28T12:00:00.001Z] unrelated',
            '[2026-07-28T12:00:00.002Z] needle 1',
            '[2026-07-28T12:00:00.003Z] needle 2',
            '[2026-07-28T12:00:00.004Z] needle 3',
        ];
        $written = 0;
        while ($written < self::PADDING_BYTES) {
            $padding = '[2026-07-28T12:00:01.000Z] unrelated ' . count($lines);
            $lines[] = $padding;
            $written += strlen($padding) + 1;
        }
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);

        // Every match sits behind more than one window step, so the answer can only come from growing the window
        // to the start of the file — the branch the first two tests never reach.
        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, substring: 'needle'),
        );

        $this->assertSame(
            ['[2026-07-28T12:00:00.002Z] needle 1', '[2026-07-28T12:00:00.003Z] needle 2', '[2026-07-28T12:00:00.004Z] needle 3'],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
        $this->assertFalse($page->hasMore);
        $this->assertNull($page->nextCursor);
    }

    public function testTailStoppedByItsCeilingReadsNoFurtherAndHandsBackTheWindowBoundary(): void
    {
        $lines = $this->needlesAroundPadding();
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);

        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, substring: 'needle', maxWindowBytes: self::CEILING_BYTES),
        );

        // The old needle lies behind the ceiling, so the scan cannot tell whether an older match is there: it says
        // "maybe" and names the first line it read whole as the place to go on from.
        $this->assertSame(
            [$lines[count($lines) - 1]],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
        $this->assertTrue($page->hasMore);
        $windowStart = filesize($this->root . DIRECTORY_SEPARATOR . 'worker-1.log') - self::CEILING_BYTES;
        $this->assertSame(
            min(array_filter($this->lineOffsets($lines), static fn (int $offset): bool => $offset > $windowStart)),
            $page->nextCursor,
        );

        $rest = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, cursor: $page->nextCursor, limit: 3, substring: 'needle'),
        );

        $this->assertSame([$lines[0]], array_map(static fn (LogLine $line): string => $line->text, $rest->lines));
        $this->assertFalse($rest->hasMore);
    }

    public function testALiveTailUnderACeilingWindowsBackFromTheLastWholeLine(): void
    {
        $lines = $this->needlesAroundPadding();
        $this->writeLines('worker-1.log', $lines);
        $this->appendUnfinished('worker-1.log', '[2026-07-28T12:00:03.000Z] needle half wri');
        $reader = new LogLineReader($this->root);

        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(
                LogReadQuery::ANCHOR_TAIL,
                limit: 3,
                substring: 'needle',
                maxWindowBytes: self::CEILING_BYTES,
                stillWritten: true,
            ),
        );

        // Cut back to the last whole line, the file reads as if the line being written were not there yet: the same
        // window, the same boundary handed back as on the file without it.
        $this->assertSame(
            [$lines[count($lines) - 1]],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
        $this->assertTrue($page->hasMore);
        $windowStart = $this->writtenBytes($lines) - self::CEILING_BYTES;
        $this->assertSame(
            min(array_filter($this->lineOffsets($lines), static fn (int $offset): bool => $offset > $windowStart)),
            $page->nextCursor,
        );
        $this->assertSame($this->writtenBytes($lines), $page->endCursor);
    }

    public function testALiveTailWithNoWholeLineUnderItsCeilingIsAnEmptyPage(): void
    {
        $this->writeLines('worker-1.log', ['[2026-07-28T12:00:00.001Z] server started']);
        $this->appendUnfinished('worker-1.log', '[2026-07-28T12:00:01.000Z] ' . str_repeat('x', self::CEILING_BYTES));
        $reader = new LogLineReader($this->root);

        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, maxWindowBytes: self::CEILING_BYTES, stillWritten: true),
        );

        $this->assertEquals(new LogLinePage(true, [], null, false, null, null, $this->fileLabel('worker-1.log')), $page);
    }

    public function testTailWithoutACeilingStillAnswersByTheMatchPastThePage(): void
    {
        $lines = $this->needlesAroundPadding();
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);

        // The ceiling is a third reason to stop, not a replacement for the rule HIL-882 put in: without one the
        // window still grows to the start of the file and answers "no older page" exactly.
        $page = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3, substring: 'needle'),
        );

        $this->assertSame(
            [$lines[0], $lines[count($lines) - 1]],
            array_map(static fn (LogLine $line): string => $line->text, $page->lines),
        );
        $this->assertFalse($page->hasMore);
        $this->assertNull($page->nextCursor);
    }

    public function testStampMillisecondsReadsTheStampALineOpensWith(): void
    {
        $this->assertSame(
            $this->milliseconds('2026-07-28 12:00:00', 250),
            LogLineReader::stampMilliseconds('[2026-07-28T12:00:00.250Z] WARNING: retrying'),
        );
        // A continuation and an agent-pipe line do not open with a stamp, so nothing orders them.
        $this->assertNull(LogLineReader::stampMilliseconds(self::FIXTURE[2]['text']));
        $this->assertNull(LogLineReader::stampMilliseconds(self::FIXTURE[6]['text']));
    }

    public function testTextAfterLevelTakesOffEitherFormOfTheLevelPrefixAndNothingElse(): void
    {
        $this->assertSame('retrying', LogLineReader::textAfterLevel('[WARNING] retrying'));
        $this->assertSame('retrying', LogLineReader::textAfterLevel('WARNING: retrying'));
        $this->assertSame('connection failed', LogLineReader::textAfterLevel('ERROR: connection failed'));
        // Text that only mentions a level opens with no prefix, and a line without one stays as it is.
        $this->assertSame('WARNING retrying', LogLineReader::textAfterLevel('WARNING retrying'));
        $this->assertSame('server started', LogLineReader::textAfterLevel('server started'));
    }

    public function testLocateFindsTheLineAnEntryWasWrittenOn(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        // The WARNING entry is stamped .003 and follows an ERROR whose trace runs over two unstamped lines.
        $this->assertSame(
            $this->lineOffsets(array_column(self::FIXTURE, 'text'))[4],
            $reader->locate('worker-1.log', $this->milliseconds('2026-07-28 12:00:00', 3), self::CEILING_BYTES),
        );
    }

    public function testLocateBetweenTwoLinesLandsOnTheLaterOne(): void
    {
        $lines = ['[2026-07-28T12:00:00.001Z] before', '[2026-07-28T12:00:00.009Z] after'];
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);

        // The earlier line inside the window proves the boundary, so the first line past it is the place.
        $this->assertSame(
            $this->lineOffsets($lines)[1],
            $reader->locate('worker-1.log', $this->milliseconds('2026-07-28 12:00:00', 5), self::CEILING_BYTES),
        );
    }

    public function testLocateFindsAPlaceSeveralWindowStepsBack(): void
    {
        $lines = ['[2026-07-28T12:00:00.000Z] before', ...$this->needlesAroundPadding()];
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);
        $offsets = $this->lineOffsets($lines);

        // The old needle is the first line not earlier than .001, the first padding line the first not earlier than
        // 12:00:01 — both more than one window step from the end, each found past the boundary the walk reaches.
        $this->assertSame($offsets[1], $reader->locate('worker-1.log', $this->milliseconds('2026-07-28 12:00:00', 1), self::PADDING_BYTES * 2));
        $this->assertSame($offsets[2], $reader->locate('worker-1.log', $this->milliseconds('2026-07-28 12:00:01', 0), self::PADDING_BYTES * 2));
    }

    public function testLocateReadsWholeTheLineAWindowStepCutsInTwo(): void
    {
        $lines = $this->needlesAroundPadding();
        $offsets = $this->lineOffsets($lines);
        $fileSize = $offsets[count($offsets) - 1] + strlen($lines[count($lines) - 1]) + 1;
        $cut = max(array_keys(array_filter($offsets, static fn (int $offset): bool => $offset < $fileSize - self::WINDOW_STEP_BYTES)));
        foreach ($lines as $index => $line) {
            if ($index === $cut) {
                $lines[$index] = str_replace('12:00:01.000Z]', '12:00:01.500Z]', $line);
            } elseif ($index > $cut) {
                $lines[$index] = str_replace('12:00:01.000Z]', '12:00:01.900Z]', $line);
            }
        }
        $this->writeLines('worker-1.log', $lines);
        $reader = new LogLineReader($this->root);

        // The entry crosses the first chunk boundary. Its stamp still belongs to the line's original offset.
        $this->assertSame(
            $offsets[$cut],
            $reader->locate('worker-1.log', $this->milliseconds('2026-07-28 12:00:01', 500), self::PADDING_BYTES * 2),
        );
    }

    public function testLocateAnswersNullForAMomentNewerThanTheLastLine(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $this->assertNull($reader->locate('worker-1.log', $this->milliseconds('2026-07-28 12:00:00', 7), self::CEILING_BYTES));
    }

    public function testLocateAnswersNullWhenThePlaceLiesBeyondTheCeiling(): void
    {
        $this->writeLines('worker-1.log', $this->needlesAroundPadding());
        $reader = new LogLineReader($this->root);
        $atMs = $this->milliseconds('2026-07-28 12:00:00', 1);

        // Within reach of a generous ceiling the old needle is found at the start of the file; behind a tight one the
        // window holds only later lines, which prove nothing, so no place is claimed.
        $this->assertSame(0, $reader->locate('worker-1.log', $atMs, self::PADDING_BYTES * 2));
        $this->assertNull($reader->locate('worker-1.log', $atMs, self::CEILING_BYTES));
    }

    public function testLocateAtTheStartOfTheFileClaimsOnlyTheExactMoment(): void
    {
        $this->writeLines('worker-1.log', [
            '[2026-07-28T12:00:00.005Z] first line after rotation',
            '[2026-07-28T12:00:00.006Z] next',
        ]);
        $reader = new LogLineReader($this->root);

        // No earlier line is left to prove a boundary: an entry older than the file went away with the rotated one,
        // and opening the viewer on the first line would claim that line is the place.
        $this->assertNull($reader->locate('worker-1.log', $this->milliseconds('2026-07-28 12:00:00', 2), self::CEILING_BYTES));
        $this->assertSame(0, $reader->locate('worker-1.log', $this->milliseconds('2026-07-28 12:00:00', 5), self::CEILING_BYTES));
    }

    public function testMissingFileYieldsUnavailable(): void
    {
        $reader = new LogLineReader($this->root);

        $page = $reader->read('does-not-exist.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));

        $this->assertFalse($page->readable);
        $this->assertSame([], $page->lines);
        $this->assertNull($page->nextCursor);
    }

    public function testPathTraversalIsRejected(): void
    {
        file_put_contents(dirname($this->root) . DIRECTORY_SEPARATOR . 'outside-secret.log', "secret\n");
        $reader = new LogLineReader($this->root);

        $page = $reader->read('../outside-secret.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));

        unlink(dirname($this->root) . DIRECTORY_SEPARATOR . 'outside-secret.log');
        $this->assertFalse($page->readable);
    }

    public function testUnresolvedRootYieldsUnavailable(): void
    {
        $reader = new LogLineReader(null);

        $this->assertEquals(LogLinePage::unavailable(), $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD)));
    }

    /**
     * Both directions name the file they opened by its device and inode, so a cursor can travel with the file
     * it was measured in (HIL-2566).
     */
    public function testAPageCarriesTheLabelOfTheFileItWasReadFrom(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);

        $head = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD, limit: 3));
        $tail = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3));

        $this->assertSame($this->fileLabel('worker-1.log'), $head->fileId);
        $this->assertSame($this->fileLabel('worker-1.log'), $tail->fileId);
        $this->assertFalse($head->replaced);
        $this->assertFalse($tail->replaced);
    }

    public function testACursorCarryingTheLabelOfItsOwnFileReadsAsBefore(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);
        $first = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3));

        $unlabeled = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, $first->nextCursor, 3));
        $labeled = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, $first->nextCursor, 3, fileId: $first->fileId),
        );

        $this->assertEquals($unlabeled, $labeled);
        $this->assertSame(
            [self::FIXTURE[2]['text'], self::FIXTURE[3]['text'], self::FIXTURE[4]['text']],
            array_map(static fn (LogLine $line): string => $line->text, $labeled->lines),
        );
        $this->assertFalse($labeled->replaced);
    }

    /**
     * A rotation renames the file away and a new one takes the name: a cursor measured in the old file means
     * nothing in the new one, so neither direction reads a byte of it and the page names the newcomer (HIL-2566).
     */
    public function testACursorFromARotatedFileReadsNothingOfTheFileNowUnderTheName(): void
    {
        $this->writeFixture('worker-1.log');
        $reader = new LogLineReader($this->root);
        $first = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_TAIL, limit: 3));
        rename($this->root . DIRECTORY_SEPARATOR . 'worker-1.log', $this->root . DIRECTORY_SEPARATOR . 'worker-1.log.rotated');
        $this->writeFixture('worker-1.log');
        $newcomer = $this->fileLabel('worker-1.log');
        $this->assertNotSame($first->fileId, $newcomer);

        $backward = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_TAIL, $first->nextCursor, 3, fileId: $first->fileId),
        );
        $forward = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_HEAD, $first->nextCursor, 3, fileId: $first->fileId),
        );

        foreach ([$backward, $forward] as $page) {
            $this->assertTrue($page->readable);
            $this->assertSame([], $page->lines);
            $this->assertNull($page->nextCursor);
            $this->assertNull($page->endCursor);
            $this->assertFalse($page->hasMore);
            $this->assertSame($newcomer, $page->fileId);
            $this->assertTrue($page->replaced);
        }
    }

    /**
     * Write the given lines to a log file under the temp root.
     *
     * @param string $name File basename
     * @param list<string> $lines Lines in file order, each written with a trailing newline
     */
    private function writeLines(string $name, array $lines): void
    {
        file_put_contents($this->root . DIRECTORY_SEPARATOR . $name, implode("\n", $lines) . "\n");
    }

    /**
     * Append bytes with no newline after them, as a writer half-way through a line leaves them.
     *
     * @param string $name File basename, created when missing
     * @param string $fragment Bytes of the line being written
     */
    private function appendUnfinished(string $name, string $fragment): void
    {
        file_put_contents($this->root . DIRECTORY_SEPARATOR . $name, $fragment, FILE_APPEND);
    }

    /**
     * Label `"<dev>:<ino>"` of the file now under this name, asked of the path afresh.
     *
     * @param string $name File basename
     *
     * @return string Device and inode of the file, joined by a colon
     */
    private function fileLabel(string $name): string
    {
        $path = $this->root . DIRECTORY_SEPARATOR . $name;
        clearstatcache(true, $path);
        $stat = stat($path);
        $this->assertNotFalse($stat);

        return $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * Where the last of these lines ends once written by {@see writeLines()}.
     *
     * @param list<string> $lines Lines in file order
     *
     * @return int Byte offset just past the newline of the last line
     */
    private function writtenBytes(array $lines): int
    {
        return strlen(implode("\n", $lines) . "\n");
    }

    /**
     * An old needle at the start of a file, more than one window step of later padding, and a recent needle at its end.
     *
     * @return list<string> Lines in file order
     */
    private function needlesAroundPadding(): array
    {
        $lines = ['[2026-07-28T12:00:00.001Z] needle old'];
        $written = 0;
        while ($written < self::PADDING_BYTES) {
            $padding = '[2026-07-28T12:00:01.000Z] unrelated ' . count($lines);
            $lines[] = $padding;
            $written += strlen($padding) + 1;
        }
        $lines[] = '[2026-07-28T12:00:02.000Z] needle recent';

        return $lines;
    }

    /**
     * Byte offset each line starts at once written by {@see writeLines()}.
     *
     * @param list<string> $lines Lines in file order
     *
     * @return list<int> Start offset of each line, in the same order
     */
    private function lineOffsets(array $lines): array
    {
        $offsets = [];
        $offset = 0;
        foreach ($lines as $line) {
            $offsets[] = $offset;
            $offset += strlen($line) + 1;
        }

        return $offsets;
    }

    /**
     * The unix milliseconds a line stamped with this UTC time must be read as.
     *
     * @param string $stamp UTC time without milliseconds
     * @param int $milliseconds Millisecond part of the stamp
     *
     * @return int Unix milliseconds
     */
    private function milliseconds(string $stamp, int $milliseconds): int
    {
        return strtotime($stamp . ' UTC') * 1000 + $milliseconds;
    }

    /**
     * Write the fixture lines to a log file under the temp root.
     *
     * @param string $name File basename
     */
    private function writeFixture(string $name): void
    {
        $body = implode("\n", array_column(self::FIXTURE, 'text')) . "\n";
        file_put_contents($this->root . DIRECTORY_SEPARATOR . $name, $body);
    }

    /**
     * Remove the fixture directory and everything under it.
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
