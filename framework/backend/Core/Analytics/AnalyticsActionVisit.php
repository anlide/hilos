<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** @internal */
final readonly class AnalyticsActionVisit
{
    /**
     * @param AnalyticsSectionAction $action Loaded action in the browser session
     * @param ?int $visitNo Current visit number when the attempt has a proven placement
     */
    public function __construct(public AnalyticsSectionAction $action, public ?int $visitNo)
    {
    }
}
