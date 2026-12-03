<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Section;

use Hilos\Database\ChangeLog\CustomTriggerHeader;

/** The interface declared by a trigger file. */
final readonly class ChangeLogTrigger
{
    /**
     * @param string $name Trigger name
     * @param ChangeLogTriggerOwner $owner Service or custom declaration
     * @param 'BEFORE'|'AFTER' $timing When the trigger fires
     * @param 'INSERT'|'UPDATE'|'DELETE' $event Which event fires the trigger
     * @param string $table Table on which the trigger fires
     * @param CustomTriggerHeader $writes Declared write targets, empty for service triggers
     * @param int $validFromMigration First migration for which the declaration applies
     */
    public function __construct(
        public string $name,
        public ChangeLogTriggerOwner $owner,
        public string $timing,
        public string $event,
        public string $table,
        public CustomTriggerHeader $writes,
        public int $validFromMigration,
    ) {
    }
}
