<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;

/**
 * @internal The worker supplies this only after a timely done on the original channel
 * for the current agent, dispatch and request. The start message itself grants no admission.
 */
interface AnalyticsVisitAdmission
{
    /** Correlation id returned for this worker's pending claim. */
    public string $claimId { get; }

    /** The confirmed request required a newly issued Place for this dispatch. */
    public bool $freshPlace { get; }

    /** Original Backup reply for a new round, absent on an ordinary transfer. */
    public ?AnalyticsVisitsRestoreCheckedSignalData $restoreCheck { get; }
}
