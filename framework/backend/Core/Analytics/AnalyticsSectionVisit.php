<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Database\View\Item\AnalyticsVisitRecord;

/**
 * A published visit with its current browser label.
 *
 * @internal
 */
final readonly class AnalyticsSectionVisit
{
    /**
     * @param int $visitNo Stable number of this visit
     * @param int $browserSessionId Current browser session number
     * @param string $participantKind Stored participant kind
     * @param ?int $userId Confirmed actor, including the administrator during a takeover
     * @param ?int $subjectUserId Target of a takeover
     * @param int $startedTs First presence in epoch milliseconds
     * @param int $lastPresentTs Last confirmed presence in epoch milliseconds
     * @param ?int $endedByTs Latest possible end in epoch milliseconds
     * @param ?int $endedTs Exact end in epoch milliseconds when known
     * @param string $endKind Stored kind of end
     * @param bool $incomplete Whether connection evidence is incomplete
     * @param int $viewCount Attributed views in the whole visit
     * @param int $actionCount Attributed actions in the whole visit
     * @param ?string $browser Recognized short browser label
     */
    public function __construct(
        public int $visitNo,
        public int $browserSessionId,
        public string $participantKind,
        public ?int $userId,
        public ?int $subjectUserId,
        public int $startedTs,
        public int $lastPresentTs,
        public ?int $endedByTs,
        public ?int $endedTs,
        public string $endKind,
        public bool $incomplete,
        public int $viewCount,
        public int $actionCount,
        public ?string $browser,
    ) {
    }

    /**
     * @param AnalyticsVisitRecord $record Visible visit record
     * @param int $browserSessionId Session of the record's visible version
     * @param ?string $browser Recognized label from the same read snapshot
     * @return self Scalar card projection
     */
    public static function fromRecord(AnalyticsVisitRecord $record, int $browserSessionId, ?string $browser): self
    {
        return new self(
            $record->visitNo,
            $browserSessionId,
            $record->participantKind,
            $record->userId,
            $record->subjectUserId,
            $record->startedTs,
            $record->lastPresentTs,
            $record->endedByTs,
            $record->endedTs,
            $record->endKind,
            $record->incomplete,
            $record->viewCount,
            $record->actionCount,
            $browser,
        );
    }
}
