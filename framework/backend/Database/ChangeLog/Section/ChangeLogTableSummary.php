<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Section;

/** One live table's journal declaration and activity. */
final readonly class ChangeLogTableSummary
{
    /**
     * @param string $name Live table name
     * @param ChangeLogTableOwner $owner Framework or project declaration
     * @param bool $journaled Whether its mounted Entity opted in
     * @param array<string, int> $modeCounts Counts by JournalColumnMode value
     * @param ?int $changesLast24h Recent writes, or null outside the journal
     * @param ?int $lastChangeAt Most recent journal write
     * @param int $customTriggersOn Custom triggers on this table
     * @param int $customTriggersInto Custom triggers on other tables with this table as a write target
     */
    public function __construct(
        public string $name,
        public ChangeLogTableOwner $owner,
        public bool $journaled,
        public array $modeCounts,
        public ?int $changesLast24h,
        public ?int $lastChangeAt,
        public int $customTriggersOn,
        public int $customTriggersInto,
    ) {
    }
}
