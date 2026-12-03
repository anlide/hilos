<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Section;

/** Presence flags distinguish an absent side from a present SQL NULL. */
final readonly class ChangeLogFieldChange
{
    /**
     * @param string $field Field name
     * @param string $kind Change kind
     * @param bool $oldPresent Whether the old side exists
     * @param bool $newPresent Whether the new side exists
     * @param ?string $oldValue Old value, if included
     * @param ?string $newValue New value, if included
     * @param bool $bodyOmitted Whether a long body was omitted
     * @param ?string $customTriggerName Case-sensitive custom trigger name, if present
     */
    public function __construct(
        public string $field,
        public string $kind,
        public bool $oldPresent,
        public bool $newPresent,
        public ?string $oldValue,
        public ?string $newValue,
        public bool $bodyOmitted,
        public ?string $customTriggerName = null,
    ) {
    }
}
