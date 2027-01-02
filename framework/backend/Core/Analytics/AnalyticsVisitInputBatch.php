<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;

/**
 * Visit inputs of one staged journal file, spanning all its fact portions.
 * Source keys live only until the store can look up their final connections.
 */
final class AnalyticsVisitInputBatch
{
    public const int GUARD_ID = 1;
    public const string SESSION = 'session';
    public const string MERGE = 'merge';
    public const string MOVE = 'move';
    public const string RUN = 'run';

    /** @var array<string, list<int|string|null>> Unique SQL rows in insert order, awaiting the file id */
    private array $rows = [];

    /** @var array<int|string, true> Accept keys of changed connections or new attempts */
    private array $connections = [];

    /** @var array<string, true> Page keys of changed subscriptions or new views */
    private array $pages = [];

    /** @var array<string, true> Attempt keys whose actor evidence changed */
    private array $actions = [];

    /** @var bool Whether this file already holds the common lock */
    private bool $guarded = false;

    /**
     * Takes the common lock until the caller's primary transaction ends, restoring the row after a purge.
     *
     * @throws DatabaseException When the guard cannot be acquired
     */
    public static function lockGuard(): void
    {
        Database::sql(
            "INSERT INTO `hilos_analytics_visit_input` (`id`, `kind`) VALUES (?, 'guard') ON DUPLICATE KEY UPDATE `id` = `id`",
            [self::GUARD_ID],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        );
    }

    /**
     * Takes the common lock once for the staged file, before a number of its visit input or of its loss is given out.
     *
     * @throws DatabaseException When the guard cannot be acquired
     */
    public function holdGuard(): void
    {
        if (!$this->guarded) {
            self::lockGuard();
            $this->guarded = true;
        }
    }

    /**
     * @param int $sessionId Changed browser session
     * @throws DatabaseException When the guard cannot be acquired
     */
    public function session(int $sessionId): void
    {
        $this->add(self::SESSION, $sessionId);
    }

    /**
     * @param int $oldId Session about to be deleted
     * @param int $targetId Session inheriting its facts
     * @throws DatabaseException When the guard cannot be acquired
     */
    public function merge(int $oldId, int $targetId): void
    {
        $this->add(self::MERGE, $oldId, $targetId);
    }

    /**
     * @param int $oldId Session losing a connection
     * @param int $targetId Session receiving the connection
     * @throws DatabaseException When the guard cannot be acquired
     */
    public function move(int $oldId, int $targetId): void
    {
        $this->add(self::MOVE, $oldId, $targetId);
    }

    /**
     * @param int $runEndId New or corrected launch end
     * @throws DatabaseException When the guard cannot be acquired
     */
    public function run(int $runEndId): void
    {
        $this->add(self::RUN, runEndId: $runEndId);
    }

    /** @param string $acceptKey Connection whose attachment may still arrive */
    public function connection(string $acceptKey): void
    {
        $this->connections[$acceptKey] = true;
    }

    /** @param string $pageKey Subscription whose opening may still arrive */
    public function page(string $pageKey): void
    {
        $this->pages[$pageKey] = true;
    }

    /** @param string $actionKey Evidence whose attempt may still arrive */
    public function actor(string $actionKey): void
    {
        $this->actions[$actionKey] = true;
    }

    /**
     * Resolves late links after the last fact flush and writes the batch under the new receipt.
     *
     * @param int $fileId Journal file receipt in the same transaction
     * @return ?int Last input id of this file, or null without a resolved change
     * @throws DatabaseException When a lookup, guard or insert fails
     */
    public function write(int $fileId): ?int
    {
        $this->resolve($this->connections, 'WHERE c.`accept_key` IN ', '?');
        $this->resolve($this->pages, 'JOIN `hilos_analytics_page_session` p ON p.`ws_connection_id` = c.`id`
            WHERE p.`session_key` IN ', 'UNHEX(?)');
        $this->resolve($this->actions, 'JOIN `hilos_analytics_user_action` a ON a.`ws_connection_id` = c.`id`
            WHERE a.`action_key` IN ', 'UNHEX(?)');
        if ($this->rows === []) {
            return null;
        }

        foreach (array_chunk($this->rows, AnalyticsStore::FACT_PORTION_ROWS) as $portion) {
            $params = [];
            foreach ($portion as $row) {
                $params[] = $fileId;
                array_push($params, ...$row);
            }
            Database::sql(
                'INSERT INTO `hilos_analytics_visit_input` (`file_id`, `kind`, `browser_session_id`, `target_session_id`, `run_end_id`)
                 VALUES ' . implode(', ', array_fill(0, count($portion), '(?, ?, ?, ?, ?)')),
                $params,
            );
        }

        // A multi-row insert reports its first id. Read the actual last one even with non-unit auto-increment steps.
        return (int)Database::sql(
            'SELECT `id` FROM `hilos_analytics_visit_input` WHERE `file_id` = ? ORDER BY `id` DESC LIMIT 1',
            [$fileId],
        )->field('id');
    }

    /**
     * @param string $kind Input reason
     * @param ?int $sessionId Changed or former session
     * @param ?int $targetId Destination of a merge or move
     * @param ?int $runEndId Launch end to expand during recalculation
     * @throws DatabaseException When the first change cannot lock the guard
     */
    private function add(string $kind, ?int $sessionId = null, ?int $targetId = null, ?int $runEndId = null): void
    {
        $this->holdGuard();
        $this->rows["$kind:$sessionId:$targetId:$runEndId"] = [$kind, $sessionId, $targetId, $runEndId];
    }

    /**
     * @param array<int|string, true> $keys Keys of changed source rows
     * @param string $relation Join and predicate for that source
     * @param string $placeholder SQL placeholder for a text or binary key
     * @throws DatabaseException When a lookup or guard fails
     */
    private function resolve(array $keys, string $relation, string $placeholder): void
    {
        foreach (array_chunk(array_keys($keys), AnalyticsStore::FACT_PORTION_ROWS) as $portion) {
            $sessions = Database::sql(
                'SELECT DISTINCT c.`browser_session_id` FROM `hilos_analytics_ws_connection` c ' . $relation
                . '(' . implode(', ', array_fill(0, count($portion), $placeholder)) . ')
                 AND c.`browser_session_id` IS NOT NULL LOCK IN SHARE MODE',
                array_map(strval(...), $portion),
            )->rows();
            foreach ($sessions as $row) {
                $this->session((int)$row['browser_session_id']);
            }
        }
    }
}
