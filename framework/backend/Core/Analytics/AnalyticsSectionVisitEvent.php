<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * One event in the published timeline of a visit.
 *
 * @internal
 */
final readonly class AnalyticsSectionVisitEvent
{
    /**
     * @param int $position Published position within the visit, starting at 1
     * @param int $createdTs Source moment in milliseconds
     * @param string $kind Published event kind
     * @param ?string $pageName Page associated with the event, if any
     * @param ?string $actionName Recorded action name for an attempt
     */
    public function __construct(
        public int $position,
        public int $createdTs,
        public string $kind,
        public ?string $pageName,
        public ?string $actionName,
    ) {
    }
}
