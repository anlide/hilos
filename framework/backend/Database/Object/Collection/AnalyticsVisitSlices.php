<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Core\Analytics\AnalyticsVisitSlicePosition;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Collection\AnalyticsVisitSlices as EntityAnalyticsVisitSlices;
use Hilos\Database\Entity\Item\AnalyticsVisitSlice as EntityAnalyticsVisitSlice;
use Hilos\Database\Entity\Item\AnalyticsVisitSnapshot as EntityAnalyticsVisitSnapshot;
use Hilos\Database\Object\Item\AnalyticsVisitSlice as ObjectAnalyticsVisitSlice;
use Hilos\Database\Object\Objects;
use Hilos\HilosException;

/**
 * @extends Objects<ObjectAnalyticsVisitSlice>
 * @method ObjectAnalyticsVisitSlice|null first()
 * @method ObjectAnalyticsVisitSlice|null last()
 * @method ObjectAnalyticsVisitSlice|null get(int|string $key)
 * @method ObjectAnalyticsVisitSlice|null offsetGet(mixed $offset)
 */
class AnalyticsVisitSlices extends Objects
{
    public const string OBJECT_CLASS = ObjectAnalyticsVisitSlice::class;
    public const string ENTITY_COLLECTION_CLASS = EntityAnalyticsVisitSlices::class;
    public const string COLLECTION_KEY = HilosDbContext::analyticsVisitSlices;
    public const bool CACHE_ROWS = false;

    /**
     * @param int $snapshotId Session version
     * @return int Stored interval count in the caller's transaction
     * @throws HilosException When the column or query cannot be resolved
     */
    public function countForSnapshot(int $snapshotId): int
    {
        return $this->countByColumn(EntityAnalyticsVisitSlice::snapshot_id, $snapshotId);
    }

    /**
     * Start with the visible parents so a missing last child and a checked zero remain distinguishable.
     *
     * @param int $generation Generation of the accepted marker
     * @return bool Whether each visible session has one version with its exact declared interval count
     * @throws HilosException When the selection or binding fails
     */
    public function hasCompleteVersions(int $generation): bool
    {
        $versions = EntityAnalyticsVisitSnapshot::getSqlTableName();
        $slices = static::entityClass()::getSqlTableName();
        $visible = AnalyticsVisitSnapshots::VISIBLE_SESSION;
        return EntityAnalyticsVisitSnapshot::countUpTo(
            0,
            "$visible AND (cube_slice_count IS NULL
                OR cube_slice_count <> (SELECT COUNT(*) FROM $slices WHERE snapshot_id = $versions.id)
                OR EXISTS (SELECT 1 FROM $versions other WHERE $visible
                    AND other.browser_session_id = $versions.browser_session_id AND other.id < $versions.id))",
            [$generation, $generation, $generation, $generation],
        ) === 0;
    }

    /**
     * @param int $generation Accepted publication in the caller's snapshot
     * @param int $asOfTs Inclusive right edge
     * @param ?int $fromTs Inclusive left edge or null for a point
     * @param int $limit Requested rows before the lookahead
     * @param ?AnalyticsVisitSlicePosition $after Last returned key, null to start
     * @return Generator<int, ObjectAnalyticsVisitSlice> Selected states and one lookahead, empty for an absent anchor
     * @throws HilosException When the selection or binding fails
     */
    public function publishedPage(
        int $generation, int $asOfTs, ?int $fromTs, int $limit, ?AnalyticsVisitSlicePosition $after,
    ): Generator {
        $versions = EntityAnalyticsVisitSnapshot::getSqlTableName();
        $visible = AnalyticsVisitSnapshots::VISIBLE_SESSION;
        $filter = "snapshot_id IN (SELECT id FROM $versions WHERE $visible)
            AND valid_from_ts <= ? AND (valid_until_ts IS NULL OR valid_until_ts > ?)";
        $params = [$generation, $generation, $asOfTs, $fromTs ?? $asOfTs];
        if ($after !== null) {
            if (static::entityClass()::countUpTo(
                0, "$filter AND valid_from_ts = ? AND id = ?", [...$params, $after->validFromTs, $after->id],
            ) === 0) {
                return;
            }
            $filter .= ' AND (valid_from_ts > ? OR (valid_from_ts = ? AND id > ?))';
            array_push($params, $after->validFromTs, $after->validFromTs, $after->id);
        }

        $slices = static::entityClass()::getSqlTableName();
        $page = Database::sql(
            "SELECT * FROM $slices WHERE $filter ORDER BY valid_from_ts, id LIMIT ?",
            [...$params, min(AnalyticsVisitSnapshots::PAGE_ROWS, max(1, $limit)) + 1],
            index: static::entityClass()::getDatabase()->connectionIndex,
        )->rows();
        foreach ($page as $row) {
            yield static::OBJECT_CLASS::fromEntity(static::entityClass()::fromRow($row));
        }
    }

    /**
     * @param int $snapshotId Session version
     * @return Generator<int, ObjectAnalyticsVisitSlice> Slices in sequence and validity order, read in bounded pages
     * @throws HilosException When the selection or binding fails
     */
    public function forSnapshot(int $snapshotId): Generator
    {
        $after = null;
        do {
            $filter = '`snapshot_id` = ?';
            $params = [$snapshotId];
            if ($after !== null) {
                $filter .= ' AND (`visit_seq` > ? OR (`visit_seq` = ? AND `valid_from_ts` > ?))';
                $params = [$snapshotId, $after->visit_seq, $after->visit_seq, $after->valid_from_ts];
            }
            $page = static::entityClass()::get( // fresh-sql: a column lookup cannot bound or resume this ordered snapshot range.
                $filter,
                $params,
                '`visit_seq` ASC, `valid_from_ts` ASC',
                AnalyticsVisitSnapshots::PAGE_ROWS,
            );
            foreach ($page as $entity) {
                $after = $entity;
                yield static::OBJECT_CLASS::fromEntity($entity);
            }
        } while (count($page) === AnalyticsVisitSnapshots::PAGE_ROWS);
    }
}
