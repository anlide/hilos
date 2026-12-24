<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalLoadOutcome;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPresenceBoundary;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsPresenceEnd;
use Hilos\Core\Analytics\AnalyticsPresenceTimeline;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsWsConnectionEvidence;
use Hilos\Core\Analytics\AnalyticsWsConnectionReader;
use Hilos\Core\Analytics\AnalyticsWsConnectionState;
use Hilos\Database\Database;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Presence of a session from the journal files of two nodes: loaded, read and calculated (HIL-2746).
 *
 * Every step reads the session anew and compares both what the reader returned and the whole timeline.
 * The moments are constants, and every tab has a recorded close, so no case needs a runtime or a
 * clock. The rules of the calculation belong to its unit test.
 *
 * A tab is given as [openedTs, closedTs]. An expected piece of evidence is [accept key, node of the
 * proven opening, openedTs, lastPresentTs, closedTs, endedByTs, state, incomplete].
 */
final class AnalyticsPresenceCalculatorIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string NODE = 'node-a';

    private const string OTHER_NODE = 'node-b';

    private const string TOKEN = 'hil-2746-session';

    private const string ROTATED_TOKEN = 'hil-2746-rotated-session';

    private const string INDEPENDENT_TOKEN = 'hil-2746-independent-session';

    private const string ADDRESS = '192.0.2.1';

    private const string NEW_ADDRESS = '198.51.100.7';

    private const int START_TS = 1_800_000_000_000;

    /**
     * @return iterable<string, array{list<string>}> Nodes in the order their first files are loaded
     */
    public static function fileOrders(): iterable
    {
        yield 'chronological file order' => [[self::NODE, self::OTHER_NODE]];
        yield 'reverse file order' => [[self::OTHER_NODE, self::NODE]];
    }

    /**
     * The return comes a minute after the outer tab closed, long after the nested one did.
     *
     * @param list<string> $nodes Nodes in the order their first files are loaded
     */
    #[DataProvider('fileOrders')]
    public function testFilesOfTwoNodesGiveOneAnswerInAnyOrderAndALateFileRefinesIt(array $nodes): void
    {
        $start = self::START_TS;
        $tabs = [
            self::NODE => ['outer' => [$start, $start + 100_000]],
            self::OTHER_NODE => [
                'nested' => [$start + 10_000, $start + 20_000],
                'returned' => [$start + 160_000, $start + 170_000],
            ],
        ];
        $evidence = [];
        foreach ($nodes as $node) {
            $this->assertFalse($this->load($node, 1, $this->records(self::TOKEN, $tabs[$node]))->alreadyLoaded);
            array_push($evidence, ...self::closedTabs($node, $tabs[$node]));
        }
        $sessionId = $this->sessionId(self::TOKEN);
        $joined = [
            self::span(
                AnalyticsPresenceBoundary::FIRST,
                AnalyticsPresenceEnd::PROVISIONAL,
                [$start, $start + 100_000],
                [$start + 160_000, $start + 170_000],
            ),
        ];
        $this->assertPresence($evidence, false, $joined, $sessionId, null, ...$this->read($sessionId));

        foreach ($nodes as $node) {
            $this->assertTrue($this->load($node, 1, $this->records(self::TOKEN, $tabs[$node]))->alreadyLoaded);
        }
        $this->assertPresence($evidence, false, $joined, $sessionId, null, ...$this->read($sessionId));

        $later = ['later' => [$start + 230_001, $start + 240_000]];
        $this->load(self::NODE, 2, $this->records(self::TOKEN, $later));
        array_push($evidence, ...self::closedTabs(self::NODE, $later));
        $this->assertPresence($evidence, false, [
            self::span(
                AnalyticsPresenceBoundary::FIRST,
                AnalyticsPresenceEnd::CLOSED,
                [$start, $start + 100_000],
                [$start + 160_000, $start + 170_000],
            ),
            self::span(
                AnalyticsPresenceBoundary::SEPARATE,
                AnalyticsPresenceEnd::PROVISIONAL,
                [$start + 230_001, $start + 240_000],
            ),
        ], $sessionId, null, ...$this->read($sessionId));

        // The last file of the other node held a tab across that gap; with it every event is settled.
        $bridge = ['bridge' => [$start + 165_000, $start + 235_000]];
        $this->load(self::OTHER_NODE, 2, $this->records(self::TOKEN, $bridge));
        array_push($evidence, ...self::closedTabs(self::OTHER_NODE, $bridge));
        $this->assertPresence($evidence, false, [
            self::span(
                AnalyticsPresenceBoundary::FIRST,
                AnalyticsPresenceEnd::CLOSED,
                [$start, $start + 100_000],
                [$start + 160_000, $start + 240_000],
            ),
        ], $sessionId, $start + 300_000, ...$this->read($sessionId));
    }

    /**
     * The independent tab spans the gap between the two others: taken for one of theirs, it would close that gap.
     */
    public function testMergedTokensAndANewAddressStayOneSessionApartFromASimultaneousOne(): void
    {
        $start = self::START_TS;
        $this->load(self::NODE, 1, [
            ...$this->records(self::TOKEN, ['before' => [$start, $start + 30_000]]),
            AnalyticsJournalRecord::wsConnectionIpChange('before', self::NEW_ADDRESS, $start + 20_000),
            ...$this->records(self::INDEPENDENT_TOKEN, ['independent' => [$start + 5_000, $start + 85_000]]),
        ]);
        $this->load(self::OTHER_NODE, 1, [
            ...$this->records(self::ROTATED_TOKEN, ['after' => [$start + 40_000, $start + 90_000]], self::NEW_ADDRESS),
            AnalyticsJournalRecord::wsConnectionAttach('unopened', self::ROTATED_TOKEN, null, null, $start + 200_000),
            AnalyticsJournalRecord::wsConnectionClose('unopened', $start + 210_000),
        ]);
        $retiredId = $this->sessionId(self::TOKEN);
        $survivingId = $this->sessionId(self::ROTATED_TOKEN);
        $independentId = $this->sessionId(self::INDEPENDENT_TOKEN);
        $this->assertCount(1, $this->read($retiredId));

        $this->load(self::NODE, 2, [
            AnalyticsJournalRecord::browserSessionRename(self::TOKEN, self::ROTATED_TOKEN, $start + 35_000),
        ]);
        $this->assertSame([], $this->read($retiredId));

        // The address change shows as the last sign of presence before the close.
        $this->assertPresence([
            ['before', self::NODE, $start, $start + 20_000, $start + 30_000, null, AnalyticsWsConnectionState::Closed, false],
            ...self::closedTabs(self::OTHER_NODE, ['after' => [$start + 40_000, $start + 90_000]]),
            ['unopened', null, null, null, $start + 210_000, null, AnalyticsWsConnectionState::Closed, true],
        ], true, [
            self::span(
                AnalyticsPresenceBoundary::FIRST,
                AnalyticsPresenceEnd::CLOSED,
                [$start, $start + 30_000],
                [$start + 40_000, $start + 90_000],
            ),
        ], $survivingId, $start + 150_000, ...$this->read($survivingId));

        $this->assertPresence(
            self::closedTabs(self::NODE, ['independent' => [$start + 5_000, $start + 85_000]]),
            false,
            [self::span(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, [$start + 5_000, $start + 85_000])],
            $independentId,
            $start + 150_000,
            ...$this->read($independentId),
        );
    }

    /**
     * Pages follow the row numbers, and the tab that opened first is loaded last: the first page alone
     * gives another answer than the whole session.
     */
    public function testTheEarliestTabOnTheSecondPageChangesTheAnswerAndThePageSizeDoesNot(): void
    {
        $start = self::START_TS;
        $crowd = [];
        foreach (range(1, AnalyticsWsConnectionReader::MAX_PAGE_ROWS) as $number) {
            $openedTs = $start + ($number % 2 === 1 ? 100_000 : 300_000) + $number;
            $crowd["crowd-{$number}"] = [$openedTs, $openedTs + 10_000];
        }
        $earliest = ['earliest' => [$start, $start + 305_000]];
        $this->load(self::NODE, 1, $this->records(self::TOKEN, $crowd));
        $this->load(self::OTHER_NODE, 1, $this->records(self::TOKEN, $earliest));
        $sessionId = $this->sessionId(self::TOKEN);

        $firstPage = $this->pages($sessionId, AnalyticsWsConnectionReader::MAX_PAGE_ROWS)[0];
        $this->assertPresence(self::closedTabs(self::NODE, $crowd), false, [
            self::span(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, [$start + 100_001, $start + 110_499]),
            self::span(AnalyticsPresenceBoundary::SEPARATE, AnalyticsPresenceEnd::CLOSED, [$start + 300_002, $start + 310_500]),
        ], $sessionId, $start + 400_000, ...$firstPage);

        $evidence = [...self::closedTabs(self::NODE, $crowd), ...self::closedTabs(self::OTHER_NODE, $earliest)];
        $spans = [self::span(AnalyticsPresenceBoundary::FIRST, AnalyticsPresenceEnd::CLOSED, [$start, $start + 310_500])];
        foreach ([AnalyticsWsConnectionReader::MAX_PAGE_ROWS => [500, 1], 200 => [200, 200, 101]] as $limit => $sizes) {
            $pages = $this->pages($sessionId, $limit);
            $this->assertSame($sizes, array_map(count(...), $pages));
            $this->assertPresence($evidence, false, $spans, $sessionId, $start + 400_000, ...array_merge(...$pages));
        }
    }

    /**
     * Expected evidence about tabs that did nothing between their opening and their recorded close.
     *
     * @param string $node Node whose files opened and closed them
     * @param array<string, array{int, int}> $tabs Tabs by accept key, in load order
     * @return list<list<mixed>> Evidence in the same order
     */
    private static function closedTabs(string $node, array $tabs): array
    {
        $evidence = [];
        foreach ($tabs as $tab => [$openedTs, $closedTs]) {
            $evidence[] = [$tab, $node, $openedTs, $openedTs, $closedTs, null, AnalyticsWsConnectionState::Closed, false];
        }

        return $evidence;
    }

    /**
     * Expected span of parts that all ended exactly.
     *
     * @param array{int, int} ...$parts Start and end of every part by ascending start
     * @return list<mixed> Boundary, end, the four moments, the mark and the parts
     */
    private static function span(AnalyticsPresenceBoundary $boundary, AnalyticsPresenceEnd $end, array ...$parts): array
    {
        $closedTs = $parts[array_key_last($parts)][1];

        return [
            $boundary, $end, $parts[0][0], $closedTs, $closedTs, $closedTs, false,
            array_map(static fn (array $part): array => [$part[0], $part[1], $part[1], $part[1], false, false], $parts),
        ];
    }

    /**
     * @param AnalyticsPresenceTimeline $timeline Calculated presence
     * @return list<list<mixed>> Its spans with their parts, as {@see self::span()} spells them
     */
    private static function spanFacts(AnalyticsPresenceTimeline $timeline): array
    {
        $spans = [];
        foreach ($timeline as $span) {
            $parts = [];
            foreach ($span as $part) {
                $parts[] = [$part->startedTs, $part->lastPresentTs, $part->endedByTs, $part->closedTs, $part->live, $part->incomplete];
            }
            $spans[] = [
                $span->boundary, $span->end, $span->startedTs, $span->lastPresentTs, $span->endedByTs, $span->closedTs,
                $span->incomplete, $parts,
            ];
        }

        return $spans;
    }

    /**
     * Compares what the reader returned and the whole timeline calculated from it.
     *
     * @param list<list<mixed>> $expectedEvidence Evidence in page order
     * @param bool $isIncomplete Expected mark of the timeline
     * @param list<list<mixed>> $expectedSpans Spans as {@see self::span()} spells them
     * @param int $sessionId Session the evidence was read for
     * @param ?int $coveredThroughTs Moment through which every event is settled, or null when unknown
     * @param AnalyticsWsConnectionEvidence ...$evidence Evidence as it was read
     */
    private function assertPresence(
        array $expectedEvidence,
        bool $isIncomplete,
        array $expectedSpans,
        int $sessionId,
        ?int $coveredThroughTs,
        AnalyticsWsConnectionEvidence ...$evidence,
    ): void {
        $this->assertSame($expectedEvidence, $this->evidenceFacts($evidence));

        $timeline = new AnalyticsPresenceCalculator()->calculate($sessionId, $coveredThroughTs, ...$evidence);
        $this->assertSame(
            [$sessionId, $coveredThroughTs, $isIncomplete, $expectedSpans],
            [$timeline->browserSessionId, $timeline->coveredThroughTs, $timeline->incomplete, self::spanFacts($timeline)],
        );
    }

    /**
     * @param array<int, AnalyticsWsConnectionEvidence> $evidence Connections as they were read
     * @return list<list<mixed>> Their facts in the same order, each after its stored accept key and node
     */
    private function evidenceFacts(array $evidence): array
    {
        Database::sql('SELECT `id`, `accept_key`, `node_id` FROM `hilos_analytics_ws_connection`');
        $stored = array_column(Database::rows(), null, 'id');

        $facts = [];
        foreach ($evidence as $connection) {
            $row = $stored[$connection->connectionId];
            $facts[] = [
                $row['accept_key'], $row['node_id'], $connection->openedTs, $connection->lastPresentTs, $connection->closedTs,
                $connection->endedByTs, $connection->state, $connection->incomplete,
            ];
        }

        return $facts;
    }

    /**
     * Reads the session to its end with a new reader.
     *
     * @return list<AnalyticsWsConnectionEvidence> Evidence of all pages together
     */
    private function read(int $sessionId): array
    {
        return array_merge(...$this->pages($sessionId, AnalyticsWsConnectionReader::MAX_PAGE_ROWS));
    }

    /**
     * @param int $sessionId Row number of the session
     * @param int $limit Connections asked for at once
     * @return list<list<AnalyticsWsConnectionEvidence>> Pages up to the first empty one
     */
    private function pages(int $sessionId, int $limit): array
    {
        $reader = new AnalyticsWsConnectionReader();
        $pages = [];
        $afterId = 0;
        while (($page = $reader->forSession($sessionId, $afterId, $limit)) !== []) {
            $pages[] = $page;
            $afterId = $page[array_key_last($page)]->connectionId;
        }

        return $pages;
    }

    /**
     * @param string $token Token the handshake of every tab resolved
     * @param array<string, array{int, int}> $tabs Tabs by accept key
     * @param string $address Address they connect from
     * @return list<array<string, mixed>> Attachment, opening and close of every tab
     */
    private function records(string $token, array $tabs, string $address = self::ADDRESS): array
    {
        $records = [];
        foreach ($tabs as $tab => [$openedTs, $closedTs]) {
            $records[] = AnalyticsJournalRecord::wsConnectionAttach($tab, $token, null, null, $openedTs);
            $records[] = AnalyticsJournalRecord::wsConnectionOpen($tab, $address, $openedTs);
            $records[] = AnalyticsJournalRecord::wsConnectionClose($tab, $closedTs);
        }

        return $records;
    }

    /**
     * Loads one journal file of a node as a writer that has just started; every record must be applied.
     *
     * @param string $node Node of the file, named in its header as well
     * @param int $number Number of the file, counted on each node apart
     * @param list<array<string, mixed>> $records Records after the header
     * @return AnalyticsJournalLoadOutcome What the load did
     */
    private function load(string $node, int $number, array $records): AnalyticsJournalLoadOutcome
    {
        $lines = array_map(AnalyticsJournalRecord::encode(...), [AnalyticsJournalRecord::journal($node, self::START_TS), ...$records]);
        $this->assertNotContains(null, $lines);
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load(
            $node,
            sprintf('%012d-0000000000000000.jsonl', $number),
            $lines,
        );
        $this->assertSame([], $outcome->skipped);

        return $outcome;
    }

    /**
     * @param string $token Browser session token
     * @return int Row number of the session that answers to it
     */
    private function sessionId(string $token): int
    {
        Database::sql('SELECT `id` FROM `hilos_analytics_browser_session` WHERE `session_token` = ?', [$token]);
        $id = Database::field('id');
        $this->assertNotNull($id);

        return (int)$id;
    }
}
