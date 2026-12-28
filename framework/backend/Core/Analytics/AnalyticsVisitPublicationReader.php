<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Generator;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Database\View\Collection\AnalyticsVisitSnapshots;
use Hilos\Database\View\Item\AnalyticsVisitSnapshot;
use Hilos\Hilos;
use Hilos\HilosException;
use Throwable;

/**
 * SCAFFOLD: the visit list will consume this internal read in HIL-2749.
 *
 * @internal
 */
final class AnalyticsVisitPublicationReader
{
    /**
     * @param ?int $browserSessionId One history by its own id, null for the whole publication
     * @return AnalyticsVisitPublication Fresh answer with no cursor into a previous generation
     * @throws Throwable When the snapshot or a selection fails
     */
    public function read(?int $browserSessionId = null): AnalyticsVisitPublication
    {
        return Database::readSnapshot(DatabaseNames::PRIMARY, function () use ($browserSessionId): AnalyticsVisitPublication {
            $head = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID] ?? null;
            $marker = $head === null ? null : Hilos::$db->analyticsVisitSnapshots->publishedMarker($head);
            if ($marker === null) {
                return AnalyticsVisitPublication::withheld($head);
            }
            if (AnalyticsVisitInput::hasPendingTransfer($marker->observedInputId, $browserSessionId)) {
                return AnalyticsVisitPublication::withheld($head, pendingTransfer: true);
            }

            $snapshots = [];
            $records = [];
            $events = [];
            $anchors = [];
            foreach ($this->versions($marker->fromGeneration, $browserSessionId) as $version) {
                $sessionId = $version->browserSessionId;
                $snapshots[$sessionId] = $version;
                $records[$sessionId] = [];
                foreach (Hilos::$db->analyticsVisitRecords->forSnapshot($version->id) as $record) {
                    $records[$sessionId][] = $record;
                    $events[$record->id] = iterator_to_array(Hilos::$db->analyticsVisitEvents->forRecord($record->id), false);
                    $anchors[$record->id] = iterator_to_array(Hilos::$db->analyticsVisitAnchors->forRecord($record->id), false);
                }
            }

            return AnalyticsVisitPublication::ready($head, $snapshots, $records, $events, $anchors);
        });
    }

    /**
     * @param int $generation Generation of the accepted marker
     * @param ?int $browserSessionId Requested history or null for all sessions
     * @return Generator<int, AnalyticsVisitSnapshot> Visible versions in session order
     * @throws HilosException When versions overlap or a read fails
     */
    private function versions(int $generation, ?int $browserSessionId): Generator
    {
        $versions = Hilos::$db->analyticsVisitSnapshots;
        if ($browserSessionId !== null) {
            $version = $versions->forSession($browserSessionId, $generation);
            if ($version !== null) {
                yield $version;
            }
            return;
        }

        $after = 0;
        do {
            $count = 0;
            foreach ($versions->rebuildPage($generation, $after, true, false) as $version) {
                if ($after === $version->browserSessionId) {
                    throw new ValidationException('Multiple visible visit versions for one browser session.');
                }
                $after = $version->browserSessionId;
                ++$count;
                yield $version;
            }
            if ($count === AnalyticsVisitSnapshots::PAGE_ROWS) {
                // A second version of the last session would fall beyond the page and behind the next cursor.
                $versions->forSession($after, $generation);
            }
        } while ($count === AnalyticsVisitSnapshots::PAGE_ROWS);
    }
}
