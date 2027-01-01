<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Generator;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\AnalyticsVisitSnapshots as EntityAnalyticsVisitSnapshots;
use Hilos\Database\Entity\Item\AnalyticsVisitHold as EntityAnalyticsVisitHold;
use Hilos\Database\Object\Item\AnalyticsVisitSnapshot as ObjectAnalyticsVisitSnapshot;
use Hilos\Database\Object\Objects;
use Hilos\HilosException;

/**
 * @extends Objects<ObjectAnalyticsVisitSnapshot>
 * @method ObjectAnalyticsVisitSnapshot|null first()
 * @method ObjectAnalyticsVisitSnapshot|null last()
 * @method ObjectAnalyticsVisitSnapshot|null get(int|string $key)
 * @method ObjectAnalyticsVisitSnapshot|null offsetGet(mixed $offset)
 */
class AnalyticsVisitSnapshots extends Objects
{
    public const string OBJECT_CLASS = ObjectAnalyticsVisitSnapshot::class;
    public const string ENTITY_COLLECTION_CLASS = EntityAnalyticsVisitSnapshots::class;
    public const string COLLECTION_KEY = HilosDbContext::analyticsVisitSnapshots;
    public const bool CACHE_ROWS = false;
    public const int PAGE_ROWS = 500;
    public const string VISIBLE_SESSION = '`browser_session_id` IS NOT NULL AND ' . self::VISIBLE;
    private const string VISIBLE = '`from_generation` <= ? AND (`until_generation` IS NULL OR `until_generation` > ?)';

    /**
     * @param int $generation Exact generation the head names
     * @return ?ObjectAnalyticsVisitSnapshot Its marker with the stored nullable slice count, or null if absent
     * @throws HilosException When the read fails or the generation has duplicate markers
     */
    public function marker(int $generation): ?ObjectAnalyticsVisitSnapshot
    {
        $rows = static::entityClass()::get( // fresh-sql: a nullable unique key cannot exclude a second marker.
            '`from_generation` = ? AND `browser_session_id` IS NULL', [$generation], limit: 2,
        );
        if (count($rows) > 1) {
            throw new ValidationException('Multiple markers for one visit generation.');
        }
        $entity = $rows->first();
        return $entity === null ? null : static::OBJECT_CLASS::fromEntity($entity);
    }

    /**
     * @param int $generation Generation under construction
     * @param int $afterSessionId Last session checked, zero for the first page
     * @return list<int> One page of staged session ids in the generation index
     * @throws HilosException When the selection fails
     */
    public function stagedSessions(int $generation, int $afterSessionId): array
    {
        $page = static::entityClass()::get( // fresh-sql: verify groups committed in earlier transactions in bounded pages.
            '`from_generation` = ? AND `browser_session_id` > ?', [$generation, $afterSessionId],
            '`browser_session_id` ASC', self::PAGE_ROWS,
        );
        $sessions = [];
        foreach ($page as $entity) {
            $sessions[] = $entity->browser_session_id;
        }
        return $sessions;
    }

    /**
     * @param int $generation Last accepted generation, zero before publication
     * @param bool $retired Select obsolete versions instead of abandoned ones
     * @return Generator<int, ObjectAnalyticsVisitSnapshot> One page of invisible versions, children still attached
     * @throws HilosException When the page cannot be read
     */
    public function discardedPage(int $generation, bool $retired): Generator
    {
        $rows = static::entityClass()::get( // fresh-sql: an uncached cleanup page follows the remaining indexed range.
            $retired ? '`until_generation` <= ?' : '`from_generation` > ?',
            [$generation],
            $retired ? '`until_generation`, `id`' : '`from_generation`, `browser_session_id`',
            self::PAGE_ROWS,
        );
        foreach ($rows as $entity) {
            yield static::OBJECT_CLASS::fromEntity($entity);
        }
    }

    /**
     * @param int $generation Last accepted generation
     * @return Generator<int, ObjectAnalyticsVisitSnapshot> One page of former ends left by an abandoned build
     * @throws HilosException When the page cannot be read
     */
    public function interruptedPage(int $generation): Generator
    {
        $rows = static::entityClass()::get( // fresh-sql: the interrupted upper bounds are not a collection key.
            '`until_generation` > ?', [$generation], '`until_generation`, `id`', self::PAGE_ROWS,
        );
        foreach ($rows as $entity) {
            yield static::OBJECT_CLASS::fromEntity($entity);
        }
    }

    /**
     * @param int $browserSessionId Source browser session
     * @param int $generation Selected generation
     * @return ?ObjectAnalyticsVisitSnapshot Its visible version, or null before the first or after retirement
     * @throws HilosException When versions overlap or the read fails
     */
    public function forSession(int $browserSessionId, int $generation): ?ObjectAnalyticsVisitSnapshot
    {
        $rows = static::entityClass()::get( // fresh-sql: visibility spans two generation columns on uncached rows.
            '`browser_session_id` = ? AND ' . self::VISIBLE,
            [$browserSessionId, $generation, $generation],
            limit: 2,
        );
        if (count($rows) > 1) {
            throw new ValidationException('Multiple visit versions for one browser session in the selected generation.');
        }
        $entity = $rows->first();
        return $entity === null ? null : static::OBJECT_CLASS::fromEntity($entity);
    }

    /**
     * Both ends must belong to the same publication. Multiple witnesses give one link.
     *
     * @param int $generation Published generation
     * @param int ...$sessions One page of browser session ids, including absorbed ids
     * @return Generator<int, int> Browser sessions sharing a held number, in snapshot id order
     * @throws HilosException When the selection or binding fails
     */
    public function sharingHolds(int $generation, int ...$sessions): Generator
    {
        if ($sessions === []) {
            return;
        }
        $versions = static::entityClass()::getSqlTableName();
        $holds = EntityAnalyticsVisitHold::getSqlTableName();
        $keys = implode(', ', array_fill(0, count($sessions), '?'));
        $sources = "SELECT `id` FROM $versions WHERE `browser_session_id` IN ($keys) AND " . self::VISIBLE;
        $numbers = "SELECT `visit_no` FROM $holds WHERE `snapshot_id` IN ($sources)";
        $after = 0;
        do {
            $page = static::entityClass()::get( // fresh-sql: both ends of a hold must be visible in the caller's primary snapshot.
                '`id` > ? AND `browser_session_id` IS NOT NULL AND ' . self::VISIBLE
                    . " AND `id` IN (SELECT `snapshot_id` FROM $holds WHERE `visit_no` IN ($numbers))",
                [$after, $generation, $generation, ...$sessions, $generation, $generation],
                '`id` ASC',
                self::PAGE_ROWS,
            );
            foreach ($page as $entity) {
                $after = $entity->id;
                yield $entity->browser_session_id;
            }
        } while (count($page) === self::PAGE_ROWS);
    }

    /**
     * @param int $generation Accepted publication in the current snapshot
     * @param int $afterSnapshotId Last version id of the preceding page, zero to start
     * @return array<int, ?int> Expected actor counts by visible undecided version id in ascending order, null for an uncollected set
     * @throws HilosException When the selection fails
     */
    public function undecidedTraceCountPage(int $generation, int $afterSnapshotId): array
    {
        $rows = static::entityClass()::get( // fresh-sql: a bounded page of disputed versions in the accepted generation.
            '`id` > ? AND `browser_session_id` IS NOT NULL AND `undecided` AND ' . self::VISIBLE,
            [$afterSnapshotId, $generation, $generation],
            '`id` ASC',
            self::PAGE_ROWS,
        );
        $counts = [];
        foreach ($rows as $entity) {
            $counts[$entity->id] = $entity->user_trace_count;
        }

        return $counts;
    }

    /**
     * @param int $generation Selected generation
     * @param int $afterSessionId Last browser session of the preceding page, zero to start
     * @param bool $all Include all sessions on a full rebuild
     * @param bool $includeProvisional Revisit provisional ends when coverage advances
     * @param bool $uncollectedOnly Select just disputed versions missing an actor count
     * @return Generator<int, ObjectAnalyticsVisitSnapshot> One page in session order, excluding the publication marker
     * @throws HilosException When the selection or binding fails
     */
    public function rebuildPage(
        int $generation, int $afterSessionId, bool $all, bool $includeProvisional, bool $uncollectedOnly = false,
    ): Generator {
        $filter = '`browser_session_id` > ? AND ' . self::VISIBLE;
        if ($uncollectedOnly) {
            $filter .= ' AND `undecided` = 1 AND `user_trace_count` IS NULL';
        } elseif (!$all) {
            $filter .= $includeProvisional ? ' AND (`needs_liveness` OR `has_provisional`)' : ' AND `needs_liveness`';
        }
        $rows = static::entityClass()::get( // fresh-sql: a bounded generation scan cannot use unbounded column reads.
            $filter,
            [$afterSessionId, $generation, $generation],
            '`browser_session_id` ASC',
            self::PAGE_ROWS,
        );
        foreach ($rows as $entity) {
            yield static::OBJECT_CLASS::fromEntity($entity);
        }
    }
}
