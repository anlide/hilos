<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Hilos;
use Hilos\HilosException;

/** Bounded work under the publisher's build lock. Each call finds the remainder in storage. */
final class AnalyticsVisitCleanup
{
    private const int ROWS_PER_STEP = 500;

    /**
     * Remove future rows before reopening any previous versions. A crash between those steps
     * leaves the same published generation visible.
     *
     * @param int $generation Published generation, zero before the first
     * @return int Number of rows removed or reopened
     * @throws HilosException When a read or a write fails
     */
    public static function recover(int $generation): int
    {
        $count = self::discard($generation, retired: false);
        if ($count === 0) {
            foreach (Hilos::$db->analyticsVisitSnapshots->interruptedPage($generation) as $version) {
                $version->actions->setUntil(null);
                if (++$count === self::ROWS_PER_STEP) {
                    break;
                }
            }
        }
        return $count;
    }

    /**
     * The same budget covers children and parents. Never let a foreign key cascade replace
     * a child's own removal grant and announcement.
     *
     * @param int $generation Published generation
     * @param bool $retired Select versions closed by publication instead of abandoned future versions
     * @return int Number of rows removed
     * @throws HilosException When a read or removal fails
     */
    public static function discard(int $generation, bool $retired): int
    {
        $count = 0;
        foreach (Hilos::$db->analyticsVisitSnapshots->discardedPage($generation, $retired) as $version) {
            foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($version->id) as $record) {
                foreach (Hilos::$db->analyticsVisitEvents->forRecord($record->id) as $event) {
                    $event->actions->delete();
                    if (++$count === self::ROWS_PER_STEP) {
                        return $count;
                    }
                }
                foreach (Hilos::$db->analyticsVisitAnchors->forRecord($record->id) as $anchor) {
                    $anchor->actions->delete();
                    if (++$count === self::ROWS_PER_STEP) {
                        return $count;
                    }
                }
                $record->actions->delete();
                if (++$count === self::ROWS_PER_STEP) {
                    return $count;
                }
            }
            foreach (Hilos::$db->analyticsVisitHolds->forSnapshot($version->id) as $hold) {
                $hold->actions->delete();
                if (++$count === self::ROWS_PER_STEP) {
                    return $count;
                }
            }
            foreach (Hilos::$db->analyticsVisitUserTraces->forSnapshot($version->id) as $trace) {
                $trace->actions->delete();
                if (++$count === self::ROWS_PER_STEP) {
                    return $count;
                }
            }
            foreach (Hilos::$db->analyticsVisitSlices->forSnapshot($version->id) as $slice) {
                $slice->actions->delete();
                if (++$count === self::ROWS_PER_STEP) {
                    return $count;
                }
            }
            $version->actions->delete();
            if (++$count === self::ROWS_PER_STEP) {
                break;
            }
        }
        return $count;
    }
}
