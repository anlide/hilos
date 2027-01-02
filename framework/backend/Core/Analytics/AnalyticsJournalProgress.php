<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Schema\FrameworkTablesWithoutEntity;
use Hilos\Hilos;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;

/**
 * One reading of how far the journals of all required nodes are proven to be loaded (HIL-2845).
 *
 * A node is required while the node register lists it, reachable or not, and for as long as its row
 * stands in the database, so a node that left the register is not quietly taken for a complete one.
 * The proof lives in the database alone, written by {@see AnalyticsWriterAgent}; nothing is
 * remembered between readings. An agent that reads through this class declares `hilosClusterNodes`
 * in its READS_RT. A pass of the visits takes the boundary as the time coverage of its input.
 *
 * The boundary covers what the journals had accepted. It says nothing about events still on their
 * way to a journal, and nothing about which of the loaded input the visits have taken in.
 */
final readonly class AnalyticsJournalProgress
{
    /** @var list<AnalyticsJournalNodeProgress> Every required node, by id */
    public array $nodes;

    /** @var ?int Inclusive moment every required node is proven through, in milliseconds; null while one of them is unknown */
    public ?int $coveredThroughTs;

    /**
     * @param bool $isRegisterFilled Whether the register named any node at all
     * @param AnalyticsJournalNodeProgress ...$nodes Every required node
     */
    private function __construct(bool $isRegisterFilled, AnalyticsJournalNodeProgress ...$nodes)
    {
        $this->nodes = array_values($nodes);
        $moments = array_map(static fn(AnalyticsJournalNodeProgress $node): ?int => $node->coveredThroughTs, $this->nodes);
        // A register not filled yet may hide a node that has proven nothing.
        $this->coveredThroughTs = $isRegisterFilled && !in_array(null, $moments, true) ? min($moments) : null;
    }

    /**
     * Reads the register and the stored proof; inside an open transaction of PRIMARY it reads that snapshot.
     *
     * A current reading ignores the snapshot and holds the rows until the transaction ends. The register
     * lives in memory and belongs to no snapshot either way. The losses are counted per node over the
     * whole loss table, so a pass of the visits does not ask for them.
     *
     * @param bool $current Whether to read the rows as committed now, under a shared lock
     * @param bool $withLosses Whether to count the registered losses of every required node
     * @return self Every required node and the boundary they share
     * @throws DatabaseException When the stored proof or the losses cannot be read
     * @throws RtCollectionNotReadableException When this process does not read the node register
     */
    public static function capture(bool $current = false, bool $withLosses = false): self
    {
        $online = [];
        foreach (Hilos::$rt?->hilosClusterNodes ?? [] as $row) {
            $online[$row->nodeId] = $row->online;
        }

        $stored = [];
        $query = 'SELECT `node_id`, `covered_through_ts`, `confirmed_ts`, `quiet`, `gap_file`
             FROM `' . FrameworkTablesWithoutEntity::JOURNAL_PROGRESS . '`';
        if ($current) {
            $query .= ' LOCK IN SHARE MODE';
        }
        $rows = Database::sql($query, index: DatabaseConnectionDefaults::PRIMARY_INDEX)->rows();
        foreach ($rows as $row) {
            $stored[$row['node_id']] = $row;
        }

        $losses = [];
        if ($withLosses) {
            $rows = Database::sql(
                'SELECT `node_id`, COUNT(*) AS loss_count, SUM(`event_count`) AS lost_events FROM `hilos_analytics_loss` GROUP BY `node_id`',
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->rows();
            foreach ($rows as $row) {
                $losses[$row['node_id']] = $row;
            }
        }

        $nodeIds = array_map(strval(...), array_keys($online + $stored));
        sort($nodeIds, SORT_STRING);
        $nodes = [];
        foreach ($nodeIds as $nodeId) {
            $row = $stored[$nodeId] ?? null;
            $nodes[] = new AnalyticsJournalNodeProgress(
                $nodeId,
                $online[$nodeId] ?? false,
                isset($row['covered_through_ts']) ? (int)$row['covered_through_ts'] : null,
                isset($row['confirmed_ts']) ? (int)$row['confirmed_ts'] : null,
                isset($row['quiet']) ? (bool)$row['quiet'] : null,
                $row['gap_file'] ?? null,
                $withLosses ? (int)($losses[$nodeId]['loss_count'] ?? 0) : null,
                $withLosses ? (int)($losses[$nodeId]['lost_events'] ?? 0) : null,
            );
        }

        return new self($online !== [], ...$nodes);
    }
}
