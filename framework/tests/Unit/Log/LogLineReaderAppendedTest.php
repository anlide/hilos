<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Log;

use Closure;
use Hilos\Log\LogLine;
use Hilos\Log\LogLinePage;
use Hilos\Log\LogLineReader;
use Hilos\Log\LogReadQuery;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the append-aware half of the single-file log reader (HIL-389).
 *
 * Where {@see LogLineReaderTest} locks paging over a file that sits still, this drives a file the way a
 * live tail meets one: read, let the writer append, read again from where the last read stopped. It locks
 * the properties a follower stands on — {@see LogLinePage::$endCursor} advances only over complete lines
 * so a half-written trailing line is never split in two, {@see LogLinePage::$endLevel} carries the
 * running entry level across the cut so a stack trace keeps its ERROR, {@see LogLineReader::size()}
 * answers through the same traversal guard as a read, and {@see LogLineReader::size()} reports growth
 * appended by another process — the master writes an agent's log — on the very next call rather than
 * from this process's stat cache (HIL-874). {@see LogLineReader::lastLineStart()} names where the line
 * being written begins, the only position a follower may be moved to (HIL-2564).
 */
final class LogLineReaderAppendedTest extends TestCase
{
    /** Temp log root created per test; removed in {@see tearDown()}. */
    private string $root;

    /** Process zone deliberately differs from the UTC disk contract. */
    private string $previousTimeZone;

    protected function setUp(): void
    {
        $this->previousTimeZone = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('hilos-log-tail-', true);
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimeZone);
        foreach (glob($this->root . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    public function testReadFromEndCursorReturnsExactlyTheAppendedLines(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n");
        $reader = new LogLineReader($this->root);

        $first = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));
        $this->append('worker-1.log', "[2026-07-28T12:00:00.003Z] third\n[2026-07-28T12:00:00.004Z] fourth\n");
        $second = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD, cursor: $first->endCursor));

        $this->assertSame(
            ['[2026-07-28T12:00:00.003Z] third', '[2026-07-28T12:00:00.004Z] fourth'],
            self::texts($second),
        );
        $this->assertSame(filesize($this->root . DIRECTORY_SEPARATOR . 'worker-1.log'), $second->endCursor);
    }

    public function testHalfWrittenTrailingLineIsHeldBackAndDeliveredOnceComplete(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] hal");
        $reader = new LogLineReader($this->root);

        $first = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));

        $this->assertSame(['[2026-07-28T12:00:00.001Z] first'], self::texts($first));
        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n"), $first->endCursor);

        $this->append('worker-1.log', "f written\n");
        $second = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD, cursor: $first->endCursor));

        $this->assertSame(['[2026-07-28T12:00:00.002Z] half written'], self::texts($second));
    }

    public function testFollowReadsOnlyTheBacklogItAdmittedBeforeOpeningTheFile(): void
    {
        $name = 'worker-1.log';
        $this->write($name, "first\nsecond");
        $reader = new LogLineReader($this->root);
        $end = $reader->size($name);
        $this->append($name, " line\nthird\n");
        $first = $reader->read($name, new LogReadQuery(LogReadQuery::ANCHOR_HEAD, headEnd: $end));
        self::assertSame(['first'], self::texts($first));
        self::assertSame(6, $first->endCursor);
        $next = $reader->read($name, new LogReadQuery(LogReadQuery::ANCHOR_HEAD, cursor: $first->endCursor));
        self::assertSame(['second line', 'third'], self::texts($next));
    }

    public function testGrowthDuringAnOpenReadWaitsBehindItsMeasuredEnd(): void
    {
        $name = 'worker-1.log';
        $complete = str_pad('[2026-07-28T12:00:00.001Z] ERROR: full', 1_048_576, 'x') . "\n";
        $this->write($name, $complete . 'partial');
        $reader = new LogLineReader($this->root, longOperation: function (string $what, float $seconds, Closure $read) use ($name): LogLinePage {
            self::assertSame('scan log file', $what);
            self::assertSame(2.0, $seconds);
            $this->append($name, " line\nlater line\n");
            return $read();
        });

        $first = $reader->read($name, new LogReadQuery(LogReadQuery::ANCHOR_HEAD, substring: 'line'));
        self::assertSame([], $first->lines);
        self::assertSame(strlen($complete), $first->endCursor);
        self::assertSame(Logger::LEVEL_ERROR, $first->endLevel);

        $next = $reader->read($name, new LogReadQuery(
            LogReadQuery::ANCHOR_HEAD, cursor: $first->endCursor, inheritedLevel: $first->endLevel,
        ));
        self::assertSame(['partial line', 'later line'], self::texts($next));
        self::assertSame(Logger::LEVEL_ERROR, $next->endLevel);
        self::assertSame(strlen($complete . "partial line\nlater line\n"), $next->endCursor);
    }

    public function testStackTraceCutByAPageBoundaryKeepsItsErrorLevel(): void
    {
        $this->write(
            'worker-1.log',
            "[2026-07-28T12:00:00.001Z] ERROR: connection failed\n#0 /app/foo.php(10): bar()\n#1 {main}\n",
        );
        $reader = new LogLineReader($this->root);

        $first = $reader->read('worker-1.log', new LogReadQuery(
            LogReadQuery::ANCHOR_HEAD,
            limit: 1,
            levelFilter: Logger::LEVEL_ERROR,
        ));
        $second = $reader->read('worker-1.log', new LogReadQuery(
            LogReadQuery::ANCHOR_HEAD,
            cursor: $first->endCursor,
            levelFilter: Logger::LEVEL_ERROR,
            inheritedLevel: $first->endLevel,
        ));

        $this->assertSame(Logger::LEVEL_ERROR, $first->endLevel);
        $this->assertSame(['#0 /app/foo.php(10): bar()', '#1 {main}'], self::texts($second));
        $this->assertSame([true, true], array_map(static fn (LogLine $line): bool => $line->isContinuation, $second->lines));
    }

    public function testContinuationOpeningAPageFindsItsEntryLevelWithoutAnInheritedLevel(): void
    {
        $this->write(
            'worker-1.log',
            "[2026-07-28T12:00:00.001Z] ERROR: connection failed\n#0 /app/foo.php(10): bar()\n",
        );
        $reader = new LogLineReader($this->root);

        $first = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD, limit: 1));
        $detected = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_HEAD, cursor: $first->endCursor),
        );
        $inherited = $reader->read(
            'worker-1.log',
            new LogReadQuery(
                LogReadQuery::ANCHOR_HEAD,
                cursor: $first->endCursor,
                inheritedLevel: Logger::LEVEL_INFO,
            ),
        );

        $this->assertSame(Logger::LEVEL_ERROR, $detected->lines[0]->detectedLevel);
        $this->assertSame(Logger::LEVEL_INFO, $inherited->lines[0]->detectedLevel);
    }

    public function testEndPositionIsFilledBothWhenTheLimitFillsUpAndWhenTheFileRunsOut(): void
    {
        $this->write(
            'worker-1.log',
            "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] WARNING: second\n",
        );
        $reader = new LogLineReader($this->root);

        $limited = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD, limit: 1));
        $whole = $reader->read('worker-1.log', new LogReadQuery(LogReadQuery::ANCHOR_HEAD));

        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n"), $limited->endCursor);
        $this->assertSame(Logger::LEVEL_INFO, $limited->endLevel);
        $this->assertSame(filesize($this->root . DIRECTORY_SEPARATOR . 'worker-1.log'), $whole->endCursor);
        $this->assertSame(Logger::LEVEL_WARNING, $whole->endLevel);
    }

    public function testEndPositionStandsStillWhenNothingWasAppended(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n");
        $reader = new LogLineReader($this->root);
        $size = filesize($this->root . DIRECTORY_SEPARATOR . 'worker-1.log');

        $page = $reader->read('worker-1.log', new LogReadQuery(
            LogReadQuery::ANCHOR_HEAD,
            cursor: $size,
            inheritedLevel: Logger::LEVEL_ERROR,
        ));
        $unknown = $reader->read(
            'worker-1.log',
            new LogReadQuery(LogReadQuery::ANCHOR_HEAD, cursor: $size),
        );

        $this->assertSame([], $page->lines);
        $this->assertSame($size, $page->endCursor);
        $this->assertSame(Logger::LEVEL_ERROR, $page->endLevel);
        $this->assertSame($size, $unknown->endCursor);
        $this->assertNull($unknown->endLevel);
    }

    public function testLinesFilteredOutStillAdvanceTheEndCursor(): void
    {
        $this->write(
            'worker-1.log',
            "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n",
        );
        $reader = new LogLineReader($this->root);

        $page = $reader->read('worker-1.log', new LogReadQuery(
            LogReadQuery::ANCHOR_HEAD,
            levelFilter: Logger::LEVEL_ERROR,
        ));

        $this->assertSame([], $page->lines);
        $this->assertSame(filesize($this->root . DIRECTORY_SEPARATOR . 'worker-1.log'), $page->endCursor);
    }

    public function testSizeAnswersThroughTheTraversalGuard(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n");
        file_put_contents(dirname($this->root) . DIRECTORY_SEPARATOR . 'outside-secret.log', "secret\n");
        $reader = new LogLineReader($this->root);

        $inside = $reader->size('worker-1.log');
        $outside = $reader->size('../outside-secret.log');
        $missing = $reader->size('does-not-exist.log');

        unlink(dirname($this->root) . DIRECTORY_SEPARATOR . 'outside-secret.log');
        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n"), $inside);
        $this->assertNull($outside);
        $this->assertNull($missing);
        $this->assertNull((new LogLineReader(null))->size('worker-1.log'));
    }

    public function testLastLineStartIsTheStartOfTheLineBeingWritten(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n");
        $reader = new LogLineReader($this->root);
        $whole = strlen("[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n");

        $atLineEnd = $reader->lastLineStart('worker-1.log', 0, $whole);
        $this->append('worker-1.log', '[2026-07-28T12:00:00.003Z] thi');
        $midLine = $reader->lastLineStart('worker-1.log', 0, $whole + strlen('[2026-07-28T12:00:00.003Z] thi'));
        $insideAnEarlierLine = $reader->lastLineStart(
            'worker-1.log',
            0,
            strlen("[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] sec"),
        );

        $this->assertSame($whole, $atLineEnd);
        $this->assertSame($whole, $midLine);
        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n"), $insideAnEarlierLine);
    }

    public function testLastLineStartFindsALineEndMoreThanAChunkBack(): void
    {
        $unfinished = '[2026-07-28T12:00:00.002Z] ' . str_repeat('x', 70000);
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n" . $unfinished);
        $reader = new LogLineReader($this->root);

        $start = $reader->lastLineStart(
            'worker-1.log',
            0,
            strlen("[2026-07-28T12:00:00.001Z] first\n" . $unfinished),
        );

        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n"), $start);
    }

    public function testLastLineStartWithoutALineEndInItsRangeIsNull(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] sec");
        $this->write('worker-2.log', '[2026-07-28T12:00:00.001Z] fir');
        $reader = new LogLineReader($this->root);

        $pastTheLastLineEnd = $reader->lastLineStart(
            'worker-1.log',
            strlen("[2026-07-28T12:00:00.001Z] first\n"),
            strlen("[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] sec"),
        );
        $noLineEndAtAll = $reader->lastLineStart('worker-2.log', 0, strlen('[2026-07-28T12:00:00.001Z] fir'));

        $this->assertNull($pastTheLastLineEnd);
        $this->assertNull($noLineEndAtAll);
    }

    public function testLastLineStartOfAFileItCannotReadIsNull(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n");
        $reader = new LogLineReader($this->root);

        $missing = $reader->lastLineStart('does-not-exist.log', 0, strlen("[2026-07-28T12:00:00.001Z] first\n"));
        $unresolved = (new LogLineReader(null))->lastLineStart('worker-1.log', 0, strlen("[2026-07-28T12:00:00.001Z] first\n"));

        $this->assertNull($missing);
        $this->assertNull($unresolved);
    }

    /**
     * An end past the file is held to its size before the search is measured: what the search may read, and so
     * what it declares, is the file and not the gap behind it.
     */
    public function testLastLineStartHoldsAnEndPastTheFileToItsSize(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n");
        $declared = [];
        $reader = new LogLineReader(
            $this->root,
            longOperation: static function (string $what, float $seconds, Closure $read) use (&$declared): mixed {
                $declared[] = [$what, $seconds];
                return $read();
            },
        );

        $start = $reader->lastLineStart('worker-1.log', 0, 2 * 1_048_576);

        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n"), $start);
        $this->assertSame([], $declared);
    }

    public function testHoldOfAFileItCannotReadIsNull(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n");
        $reader = new LogLineReader($this->root);

        $this->assertNull($reader->hold('does-not-exist.log'));
        $this->assertNull((new LogLineReader(null))->hold('worker-1.log'));
    }

    /**
     * The rotation renames the followed file and the writer starts a new one under its name; the held file keeps
     * reading the old one, including what a writer that still had it open appended after the rename (HIL-2565).
     */
    public function testReadHeldReadsTheRenamedFileNotTheNewOneUnderItsName(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n");
        $reader = new LogLineReader($this->root);
        $held = $reader->hold('worker-1.log');
        self::assertNotNull($held);

        rename($this->root . DIRECTORY_SEPARATOR . 'worker-1.log', $this->root . DIRECTORY_SEPARATOR . 'worker-1.rotated');
        $this->write('worker-1.log', "[2026-07-28T12:00:00.004Z] fresh\n");
        $this->append('worker-1.rotated', "[2026-07-28T12:00:00.003Z] third\n");
        $page = $reader->readHeld($held, new LogReadQuery(LogReadQuery::ANCHOR_HEAD));
        $held->close();

        $this->assertSame(
            [
                '[2026-07-28T12:00:00.001Z] first',
                '[2026-07-28T12:00:00.002Z] second',
                '[2026-07-28T12:00:00.003Z] third',
            ],
            self::texts($page),
        );
        $this->assertSame(
            strlen("[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n[2026-07-28T12:00:00.003Z] third\n"),
            $page->endCursor,
        );
    }

    public function testATrailingFragmentOfAHeldFileIsALineOnlyOnceTheFileIsFinal(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] sec");
        $reader = new LogLineReader($this->root);
        $held = $reader->hold('worker-1.log');
        self::assertNotNull($held);

        $stillWritten = $reader->readHeld($held, new LogReadQuery(LogReadQuery::ANCHOR_HEAD));
        $held->markFinal();
        $final = $reader->readHeld($held, new LogReadQuery(LogReadQuery::ANCHOR_HEAD, cursor: $stillWritten->endCursor));
        $held->close();

        $this->assertSame(['[2026-07-28T12:00:00.001Z] first'], self::texts($stillWritten));
        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n"), $stillWritten->endCursor);
        $this->assertSame(['[2026-07-28T12:00:00.002Z] sec'], self::texts($final));
        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] sec"), $final->endCursor);
        $this->assertFalse($final->hasMore);
    }

    public function testLinesFilteredOutOfAHeldFileStillAdvanceTheEndCursor(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n");
        $reader = new LogLineReader($this->root);
        $held = $reader->hold('worker-1.log');
        self::assertNotNull($held);

        $page = $reader->readHeld($held, new LogReadQuery(LogReadQuery::ANCHOR_HEAD, levelFilter: Logger::LEVEL_ERROR));
        $held->close();

        $this->assertSame([], $page->lines);
        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] second\n"), $page->endCursor);
    }

    public function testSizeAndLastLineStartOfAHeldFileAreThoseOfTheRenamedFile(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] sec");
        $reader = new LogLineReader($this->root);
        $held = $reader->hold('worker-1.log');
        self::assertNotNull($held);

        rename($this->root . DIRECTORY_SEPARATOR . 'worker-1.log', $this->root . DIRECTORY_SEPARATOR . 'worker-1.rotated');
        $this->write('worker-1.log', "[2026-07-28T12:00:00.003Z] fresh\n");
        $size = $reader->heldSize($held);
        $start = $reader->lastLineStartHeld($held, 0, strlen("[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] sec"));
        $held->close();

        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n[2026-07-28T12:00:00.002Z] sec"), $size);
        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n"), $start);
    }

    public function testAClosedHeldFileIsUnavailable(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n");
        $reader = new LogLineReader($this->root);
        $held = $reader->hold('worker-1.log');
        self::assertNotNull($held);

        $held->close();

        $this->assertEquals(LogLinePage::unavailable(), $reader->readHeld($held, new LogReadQuery(LogReadQuery::ANCHOR_HEAD)));
        $this->assertNull($reader->heldSize($held));
        $this->assertNull($reader->lastLineStartHeld($held, 0, strlen("[2026-07-28T12:00:00.001Z] first\n")));
    }

    /**
     * Nothing may sit between the foreign append and the second {@see LogLineReader::size()} — a PHPUnit
     * assertion in that gap drops the stat cache by itself and the case goes green on the broken code.
     */
    public function testSizeSeesGrowthAppendedByAnotherProcess(): void
    {
        $this->write('worker-1.log', "[2026-07-28T12:00:00.001Z] first\n");
        $reader = new LogLineReader($this->root);
        $path = $this->root . DIRECTORY_SEPARATOR . 'worker-1.log';

        $warmed = $reader->size('worker-1.log');
        $this->appendFromAnotherProcess('worker-1.log', "[2026-07-28T12:00:00.002Z] second\n");
        $grown = $reader->size('worker-1.log');

        clearstatcache(true, $path);
        $this->assertSame(strlen("[2026-07-28T12:00:00.001Z] first\n"), $warmed);
        $this->assertGreaterThan($warmed, filesize($path), 'The other process must really have appended');
        $this->assertSame(filesize($path), $grown);
    }

    /**
     * Create a log file with the given body under the temp root.
     *
     * @param string $name File basename
     * @param string $body Raw file content
     */
    private function write(string $name, string $body): void
    {
        file_put_contents($this->root . DIRECTORY_SEPARATOR . $name, $body);
    }

    /**
     * Append raw bytes to an existing log file under the temp root, as a writing daemon would.
     *
     * @param string $name File basename
     * @param string $body Raw bytes to append
     */
    private function append(string $name, string $body): void
    {
        file_put_contents($this->root . DIRECTORY_SEPARATOR . $name, $body, FILE_APPEND);
    }

    /**
     * Append raw bytes to a log file from a separate process, the way the master appends an agent's log.
     *
     * The defect the case above locks is a cross-process one: PHP refreshes its per-path stat cache only
     * for changes made from the running process, so the in-process {@see append()} could never reproduce
     * it. Three details of this helper are load-bearing rather than taste, all three measured on PHP
     * 8.4.24 (HIL-874): the child is spawned through `proc_open()` and not `exec()`/`popen()`, which talk
     * to the child over a plain-file stream and drop the stat cache on the way; it is given no pipes, for
     * the same reason; and it is not asserted about here, because a PHPUnit assertion drops the cache too
     * and the caller has not asked its question yet. A spawn that fails is caught in place; a spawn that
     * writes nothing is caught by the caller, which asserts the file really grew before it compares the
     * reader's answer with it — without that the case would go green on the broken reader, both sides
     * holding the old size. `printf` takes the format as its own argument and the body as the next one,
     * or a percent sign inside a logged line would be eaten by it.
     *
     * @param string $name File basename
     * @param string $body Raw bytes to append
     */
    private function appendFromAnotherProcess(string $name, string $body): void
    {
        $pipes = [];
        $process = proc_open(
            ['sh', '-c', 'printf %s "$1" >> "$2"', 'sh', $body, $this->root . DIRECTORY_SEPARATOR . $name],
            [],
            $pipes,
        );
        if ($process === false) {
            self::fail('Spawning the process that appends to the log must succeed');
        }

        proc_close($process);
    }

    /**
     * Line texts of a page, in file order.
     *
     * @param LogLinePage $page Page to read
     *
     * @return list<string> Text of every line the page carries
     */
    private static function texts(LogLinePage $page): array
    {
        return array_map(static fn (LogLine $line): string => $line->text, $page->lines);
    }
}
