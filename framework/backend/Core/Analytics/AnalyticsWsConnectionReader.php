<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Hilos;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;

/**
 * Bounded reads of what is proven about the connections of one browser session.
 *
 * A caller hands over a session whose token rotations are already resolved and gets no key, node or
 * address back. An agent that reads through this class declares `hilosClusterNodes` in its READS_RT,
 * as {@see AnalyticsWriterAgent} does; every process already holds the connection registry.
 *
 * Nothing is remembered between reads and nothing is written: a fact loaded later changes the next
 * answer, and the moment of a reading never becomes a moment of presence.
 *
 * See docs/agents/architecture/analytics.md, Missing close.
 */
final class AnalyticsWsConnectionReader
{
    public const int MAX_PAGE_ROWS = 500;

    /**
     * Reads one page in row-number order; an empty page is the end of the session's connections.
     *
     * @param int $browserSessionId Row number of the resolved browser session
     * @param int $afterId Connection the preceding page ended with, or 0 for the first page
     * @param int $limit Requested number of connections, held between 1 and MAX_PAGE_ROWS
     * @return list<AnalyticsWsConnectionEvidence> Evidence by ascending connection id
     * @throws DatabaseException When the query fails
     * @throws RtCollectionNotReadableException When this process does not read the node register or the connections
     * @throws RtActionsStateCollectionNullException When a runtime collection has no backing state
     */
    public function forSession(int $browserSessionId, int $afterId = 0, int $limit = self::MAX_PAGE_ROWS): array
    {
        $rows = Database::sql(
            'SELECT c.`id`, c.`accept_key`, c.`node_id`, c.`opened_ts`, c.`last_present_ts`, c.`closed_ts`, e.`ended_by_ts`
             FROM `hilos_analytics_ws_connection` c
             LEFT JOIN `hilos_analytics_ws_run_end` e ON e.`node_id` = c.`node_id` AND e.`run_key` = c.`run_key`
             WHERE c.`browser_session_id` = ? AND c.`id` > ?
             ORDER BY c.`id` LIMIT ' . max(1, min($limit, self::MAX_PAGE_ROWS)),
            [$browserSessionId, $afterId],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows();

        return array_map($this->evidence(...), $rows);
    }

    /**
     * Weighs the facts of one connection, the exact ones before the bounds.
     *
     * @param array<string, int|string|null> $row Connection columns with the end of its launch
     * @return AnalyticsWsConnectionEvidence What they prove
     * @throws RtCollectionNotReadableException When this process does not read the node register or the connections
     * @throws RtActionsStateCollectionNullException When a runtime collection has no backing state
     */
    private function evidence(array $row): AnalyticsWsConnectionEvidence
    {
        // Only a recorded opening writes the node; the `opened_ts` of any other row is temporary.
        $isOpeningProven = $row['node_id'] !== null;
        $lastPresentTs = $row['last_present_ts'] === null ? null : (int)$row['last_present_ts'];
        $closedTs = $row['closed_ts'] === null ? null : (int)$row['closed_ts'];
        $endedByTs = $row['ended_by_ts'] === null ? null : (int)$row['ended_by_ts'];

        $state = match (true) {
            $closedTs !== null => AnalyticsWsConnectionState::Closed,
            $endedByTs !== null => AnalyticsWsConnectionState::Incomplete,
            $this->isLive($row['node_id'], $row['accept_key']) => AnalyticsWsConnectionState::Live,
            default => AnalyticsWsConnectionState::Unknown,
        };

        // The opening itself is the first presence, so the last one is never before it.
        $contradictedFromTs = $closedTs !== null && $lastPresentTs !== null && $closedTs < $lastPresentTs
            ? $lastPresentTs : null;
        $endConflicts = array_filter([$lastPresentTs, $closedTs],
            static fn (?int $ts): bool => $endedByTs !== null && $ts !== null && $ts > $endedByTs);
        if ($endConflicts !== []) {
            $first = min($endConflicts);
            $contradictedFromTs = min($contradictedFromTs ?? $first, $first);
        }

        return new AnalyticsWsConnectionEvidence(
            (int)$row['id'],
            $isOpeningProven ? (int)$row['opened_ts'] : null,
            $lastPresentTs,
            $closedTs,
            $endConflicts === [] ? $endedByTs : null,
            $state,
            !$isOpeningProven || $contradictedFromTs !== null
                || $state === AnalyticsWsConnectionState::Incomplete || $state === AnalyticsWsConnectionState::Unknown,
            $contradictedFromTs,
            $endConflicts === [] ? null : $endedByTs,
        );
    }

    /**
     * Asks the runtime this process holds; a stale copy, a doubted socket or an unreachable node proves no life.
     *
     * @param ?string $nodeId Node whose master opened the connection, or null when no opening is proven
     * @param string $acceptKey WebSocket accept key
     * @return bool Whether the connection has a current row and its node a current, reachable one
     * @throws RtCollectionNotReadableException When this process does not read the node register or the connections
     * @throws RtActionsStateCollectionNullException When a runtime collection has no backing state
     */
    private function isLive(?string $nodeId, string $acceptKey): bool
    {
        $connection = Hilos::$rt?->connectionsRegistry()[$acceptKey] ?? null;
        $node = Hilos::$rt?->hilosClusterNodes[$nodeId];

        return $connection?->probablyOffline === false && $connection->staleSince() === null
            && $node?->online === true && $node->staleSince() === null;
    }
}
