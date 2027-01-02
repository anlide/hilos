<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Generator;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Throwable;

/**
 * Fixed input bounds for one pass. Each generator owns its cursors and holds no database transaction.
 *
 * The last visit input, the last loss and the proof of the journals come from one PRIMARY snapshot.
 * Both numbers only order what was committed: neither says anything about time.
 */
final readonly class AnalyticsVisitInput
{
    private const int PAGE_ROWS = 500;
    private const string LATER_TRANSFER = 'SELECT `id` FROM `hilos_analytics_visit_input` WHERE `kind` IN (?, ?) AND `id` > ? LIMIT 1';

    /**
     * @param int $throughInputId Accepted lower bound, zero on a full rebuild
     * @param int $cutoffId Last committed input at capture, zero without work
     * @param ?int $throughSessionId Upper bound for a full walk, null for incremental work
     * @param int $throughConnectionId Last connection eligible for launch expansion
     * @param bool $hasPublishedBasis Whether the accepted cutoff comes from a usable previous marker
     * @param int $throughLossId Last committed loss at capture, zero without losses
     * @param AnalyticsJournalProgress $progress Required nodes and their proof at capture
     */
    private function __construct(
        public int $throughInputId,
        public int $cutoffId,
        public ?int $throughSessionId,
        private int $throughConnectionId,
        public bool $hasPublishedBasis,
        public int $throughLossId,
        public AnalyticsJournalProgress $progress,
    ) {
    }

    /**
     * The writer stores a node's proof after the files it covers were committed, so a snapshot that
     * shows the proof shows their input and losses too: the data is seen before the boundary over it.
     *
     * @param ?int $throughInputId Accepted cutoff, null for a full rebuild including pre-migration sessions
     * @return self Bounds from one primary snapshot
     * @throws Throwable When the snapshot or a read fails
     */
    public static function capture(?int $throughInputId): self
    {
        return Database::readSnapshot(DatabaseNames::PRIMARY, static function () use ($throughInputId): self {
            $cutoff = self::latestId();
            $lastLoss = self::latestLossId();
            $progress = AnalyticsJournalProgress::capture();
            $walkAll = $throughInputId === null;
            $upper = $walkAll ? (int)Database::sql(
                'SELECT MAX(`id`) AS last_id FROM `hilos_analytics_browser_session`',
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->field('last_id') : null;

            $lastConnection = (int)Database::sql(
                'SELECT MAX(`id`) AS last_id FROM `hilos_analytics_ws_connection`',
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->field('last_id');

            return new self(
                $walkAll ? 0 : $throughInputId, $cutoff, $upper, $lastConnection, $throughInputId !== null, $lastLoss, $progress,
            );
        });
    }

    /**
     * @return int Highest visible loss id in the caller's reading, zero for an empty table
     * @throws DatabaseException When the primary read fails
     */
    public static function latestLossId(): int
    {
        return (int)Database::sql(
            'SELECT MAX(`id`) AS last_id FROM `hilos_analytics_loss`',
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->field('last_id');
    }

    /**
     * @return int Highest visible work id in the caller's reading, zero for an empty or guard-only table
     * @throws DatabaseException When the primary read fails
     */
    public static function latestId(): int
    {
        return (int)Database::sql(
            'SELECT MAX(`id`) AS last_id FROM `hilos_analytics_visit_input` WHERE `id` > ?',
            [AnalyticsVisitInputBatch::GUARD_ID],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->field('last_id');
    }

    /**
     * Use the publication reader's PRIMARY snapshot. A pending transfer invalidates a whole
     * read, but a session read only depends on transfers reachable through its merge history.
     *
     * @param int $throughInputId Accepted cutoff of the publication
     * @param ?int $browserSessionId Requested history, null for the whole publication
     * @return bool Whether the requested result depends on an unaccepted move or merge
     * @throws HilosException When a link read fails
     */
    public static function hasPendingTransfer(int $throughInputId, ?int $browserSessionId): bool
    {
        $pending = Database::sql(
            self::LATER_TRANSFER,
            [AnalyticsVisitInputBatch::MOVE, AnalyticsVisitInputBatch::MERGE, max(AnalyticsVisitInputBatch::GUARD_ID, $throughInputId)],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->row() !== null;
        if (!$pending || $browserSessionId === null) {
            return $pending;
        }

        foreach (self::connectedTransfers($browserSessionId, $throughInputId, self::latestId()) as $id => $link) {
            if ($id > $throughInputId) {
                return true;
            }
        }
        return false;
    }

    /**
     * The same group can be reached from different pages. A launch with no attached connection
     * can yield an empty page. Only exhaustion of the generator ends the pass.
     *
     * @param int $publishedGeneration Generation selected by the caller, zero before publication
     * @param bool $coverageAdvanced Include provisional ends on new proof of coverage
     * @return Generator<int, list<int>> Candidate session ids, deduplicated within each source page
     * @throws HilosException When a source or published version cannot be read
     */
    public function candidates(int $publishedGeneration, bool $coverageAdvanced = false): Generator
    {
        if ($this->throughSessionId !== null) {
            $after = 0;
            while ($after < $this->throughSessionId) {
                $rows = Database::sql(
                    'SELECT `id` FROM `hilos_analytics_browser_session` WHERE `id` > ? AND `id` <= ? ORDER BY `id` LIMIT ' . self::PAGE_ROWS,
                    [$after, $this->throughSessionId],
                    index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                )->rows();
                if ($rows === []) {
                    break;
                }
                $after = (int)$rows[array_key_last($rows)]['id'];
                yield array_map(intval(...), array_column($rows, 'id'));
            }
        }

        $after = max(AnalyticsVisitInputBatch::GUARD_ID, $this->throughInputId);
        while ($after < $this->cutoffId) {
            $rows = Database::sql(
                'SELECT `id`, `kind`, `browser_session_id`, `run_end_id` FROM `hilos_analytics_visit_input`
                 WHERE `id` > ? AND `id` <= ? ORDER BY `id` LIMIT ' . self::PAGE_ROWS,
                [$after, $this->cutoffId],
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->rows();
            if ($rows === []) {
                break;
            }
            $sessions = [];
            foreach ($rows as $row) {
                $after = (int)$row['id'];
                if ($row['kind'] === AnalyticsVisitInputBatch::RUN) {
                    foreach ($this->runSessions((int)$row['run_end_id']) as $page) {
                        yield $page;
                    }
                } else {
                    // Starting at either endpoint reaches both through group().
                    $sessions[(int)$row['browser_session_id']] = true;
                }
            }
            if ($sessions !== []) {
                yield array_keys($sessions);
            }
        }

        foreach ($this->publishedCandidates($publishedGeneration, $coverageAdvanced, uncollectedOnly: false) as $page) {
            yield $page;
        }
    }

    /**
     * @param int $publishedGeneration Accepted publication, zero before the first
     * @return Generator<int, list<int>> Disputed histories needing their first participant set
     * @throws HilosException When a published version cannot be read
     */
    public function traceCandidates(int $publishedGeneration): Generator
    {
        yield from $this->publishedCandidates($publishedGeneration, false, uncollectedOnly: true);
    }

    /**
     * Follow merge ancestry in either direction, including ids no longer present in the raw
     * session table. A shared hold can still connect both sides of an accepted move.
     *
     * @param int $sessionId Any member of the group
     * @param int $publishedGeneration Comparison generation, zero before the first publication
     * @return AnalyticsVisitGroup Surviving sessions and absorbed ids at this cutoff
     * @throws HilosException When a link or hold read fails
     * @throws ValidationException When a merge has no unique final survivor
     */
    public function group(int $sessionId, int $publishedGeneration = 0): AnalyticsVisitGroup
    {
        $merged = [];
        $links = self::connectedTransfers($sessionId, $this->throughInputId, $this->cutoffId, $publishedGeneration);
        foreach ($links as $link) {
            if ($link['kind'] === AnalyticsVisitInputBatch::MERGE) {
                $source = (int)$link['browser_session_id'];
                $target = (int)$link['target_session_id'];
                if (isset($merged[$source]) && $merged[$source] !== $target) {
                    throw new ValidationException('A browser session has two merge destinations.');
                }
                $merged[$source] = $target;
            }
        }

        $absorbed = $this->survivorsByFormerId($merged);
        $survivors = array_keys(array_diff_key($links->getReturn(), $absorbed));
        sort($survivors);

        return new AnalyticsVisitGroup($survivors, $absorbed);
    }

    /**
     * Use a current read even if the caller opened its snapshot before taking the input guard.
     *
     * @return bool Whether a move or merge committed beyond this pass
     * @throws DatabaseException When the check fails
     */
    public function hasLaterTransfer(): bool
    {
        return Database::sql(
            self::LATER_TRANSFER . ' LOCK IN SHARE MODE',
            [AnalyticsVisitInputBatch::MOVE, AnalyticsVisitInputBatch::MERGE, max(AnalyticsVisitInputBatch::GUARD_ID, $this->cutoffId)],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->row() !== null;
    }

    /**
     * Use a current read for the same reason: the register and the stored rows are asked as they are
     * now, so a node that joined after the capture counts, proven or not.
     *
     * @param int $coveredThroughTs Moment this pass is about to publish as newly proven
     * @return bool Whether every node required now is still proven through that moment
     * @throws DatabaseException When the check fails
     * @throws RtCollectionNotReadableException When this process does not read the node register
     */
    public function isStillCovered(int $coveredThroughTs): bool
    {
        $proven = AnalyticsJournalProgress::capture(current: true)->coveredThroughTs;
        return $proven !== null && $proven >= $coveredThroughTs;
    }

    /**
     * @param int $publishedGeneration Comparison generation, zero before the first
     * @param bool $coverageAdvanced Include provisional ends on new time proof
     * @param bool $uncollectedOnly Select preparation work after ordinary candidates
     * @return Generator<int, list<int>> Pages of selected published sessions
     * @throws HilosException When a published version cannot be read
     */
    private function publishedCandidates(int $publishedGeneration, bool $coverageAdvanced, bool $uncollectedOnly): Generator
    {
        if ($publishedGeneration === 0) {
            return;
        }
        $after = 0;
        do {
            $sessions = [];
            $versions = Hilos::$db->analyticsVisitSnapshots->rebuildPage(
                $publishedGeneration, $after, $this->throughSessionId !== null, $coverageAdvanced, $uncollectedOnly,
            );
            foreach ($versions as $version) {
                $after = $version->browserSessionId;
                $sessions[] = $after;
            }
            if ($sessions !== []) {
                yield $sessions;
            }
        } while ($sessions !== []);
    }

    /**
     * @param int $sessionId Any member, including a former id
     * @param int $throughInputId Moves at or below this mark no longer join histories
     * @param int $cutoffId Inclusive upper bound of the walk
     * @param int $publishedGeneration Follow internal holds only when building against a publication
     * @return Generator<int, array<string, mixed>, void, array<int, true>> Raw links by input id, returning the set of members
     * @throws HilosException When a link page cannot be read
     */
    private static function connectedTransfers(int $sessionId, int $throughInputId, int $cutoffId, int $publishedGeneration = 0): Generator
    {
        $members = [$sessionId => true];
        $queue = [$sessionId];
        $offset = 0;
        while ($offset < count($queue)) {
            $batch = array_slice($queue, $offset, self::PAGE_ROWS);
            $offset += count($batch);
            if ($publishedGeneration > 0) {
                foreach (Hilos::$db->analyticsVisitSnapshots->sharingHolds($publishedGeneration, ...$batch) as $id) {
                    if (!isset($members[$id])) {
                        $members[$id] = true;
                        $queue[] = $id;
                    }
                }
            }
            $keys = implode(', ', array_fill(0, count($batch), '?'));
            $after = AnalyticsVisitInputBatch::GUARD_ID;
            do {
                $links = Database::sql(
                    "SELECT `id`, `kind`, `browser_session_id`, `target_session_id` FROM `hilos_analytics_visit_input`
                     WHERE `id` > ? AND `id` <= ? AND (`kind` = ? OR (`kind` = ? AND `id` > ?))
                       AND (`browser_session_id` IN ($keys) OR `target_session_id` IN ($keys))
                     ORDER BY `id` LIMIT " . self::PAGE_ROWS,
                    [$after, $cutoffId, AnalyticsVisitInputBatch::MERGE, AnalyticsVisitInputBatch::MOVE, $throughInputId, ...$batch, ...$batch],
                    index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                )->rows();
                foreach ($links as $link) {
                    $after = (int)$link['id'];
                    yield $after => $link;
                    foreach ([(int)$link['browser_session_id'], (int)$link['target_session_id']] as $id) {
                        if (!isset($members[$id])) {
                            $members[$id] = true;
                            $queue[] = $id;
                        }
                    }
                }
            } while (count($links) === self::PAGE_ROWS);
        }
        return $members;
    }

    /**
     * @param array<int, int> $merged Immediate merge destinations
     * @return array<int, int> Final destinations, with each path traversed once
     * @throws ValidationException When a merge chain has no survivor
     */
    private function survivorsByFormerId(array $merged): array
    {
        $absorbed = [];
        foreach ($merged as $source => $target) {
            $path = [$source => true];
            while (isset($merged[$target]) && !isset($absorbed[$target])) {
                if (isset($path[$target])) {
                    throw new ValidationException('A browser session merge has no final survivor.');
                }
                $path[$target] = true;
                $target = $merged[$target];
            }
            foreach ($path as $id => $_) {
                $absorbed[$id] = $absorbed[$target] ?? $target;
            }
        }
        ksort($absorbed);
        return $absorbed;
    }

    /**
     * @param int $runEndId Source launch end
     * @return Generator<int, list<int>> Attached sessions by connection page
     * @throws DatabaseException When reading the launch fails
     */
    private function runSessions(int $runEndId): Generator
    {
        $after = 0;
        do {
            $rows = Database::sql(
                'SELECT c.`id`, c.`browser_session_id` FROM `hilos_analytics_ws_run_end` e
                 JOIN `hilos_analytics_ws_connection` c ON c.`node_id` = e.`node_id` AND c.`run_key` = e.`run_key`
                 WHERE e.`id` = ? AND c.`id` > ? AND c.`id` <= ? ORDER BY c.`id` LIMIT ' . self::PAGE_ROWS,
                [$runEndId, $after, $this->throughConnectionId],
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->rows();
            $sessions = [];
            foreach ($rows as $row) {
                $after = (int)$row['id'];
                if ($row['browser_session_id'] !== null) {
                    $sessions[(int)$row['browser_session_id']] = true;
                }
            }
            if ($rows !== [] || $after === 0) {
                yield array_keys($sessions);
            }
        } while (count($rows) === self::PAGE_ROWS && $after < $this->throughConnectionId);
    }
}
