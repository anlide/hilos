<?php

declare(strict_types=1);

namespace Hilos\Core\Browser\DTO;

use Hilos\Core\Table\DTO\TableSnapshotDTO;
use Hilos\Core\Table\DTO\TableSortOrderDTO;

/**
 * One window a connection has just been built, before it is written into a frame.
 *
 * Two frames carry a window and they carry it differently — the page subscription answers with
 * a section of its payload, a viewport request answers with a table_window signal — while the
 * work behind both is the same query, the same row serialization and the same record of what
 * this connection was given. This is the result of that one build, handed to whichever frame
 * asked for it (HIL-642).
 *
 * The rows are already in their wire shape; the snapshot is kept whole rather than unpacked,
 * because the coordinates a window travels with — its size, its total, and the places its
 * first and last rows sit at — are the snapshot's own answer.
 *
 * What the snapshot does not answer is carried beside it, and both frames read it from here so
 * that neither works it out a second time: the server's word on whether rows of the set stand
 * before the window and after it, read off the connection's window as this build leaves it, and
 * the order that window was served in.
 */
final readonly class BrowserTableWindow
{
    /**
     * @param list<array{rowKey: int|string, slots: array<string, mixed>, staleSources?: list<string>}> $rows Window
     *     rows in display order, in their wire shape
     * @param TableSnapshotDTO $snapshot Window the table served, with its total and its boundaries
     * @param bool $hasRowsBefore Whether rows of the set stand before the window
     * @param bool $hasRowsAfter Whether rows of the set stand after the window
     * @param ?TableSortOrderDTO $sort Order the window was served in, or null when it was served in none
     */
    public function __construct(
        public array $rows,
        public TableSnapshotDTO $snapshot,
        public bool $hasRowsBefore,
        public bool $hasRowsAfter,
        public ?TableSortOrderDTO $sort,
    ) {
    }
}
