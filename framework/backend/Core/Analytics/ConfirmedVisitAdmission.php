<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;

/** The worker keeps the Backup reply locally alongside the request confirmed by the master. */
final readonly class ConfirmedVisitAdmission implements AnalyticsVisitAdmission
{
    public string $claimId;
    public bool $freshPlace;

    /**
     * @param VisitClaimData $claim Local request confirmed on its original channel
     * @param ?AnalyticsVisitsRestoreCheckedSignalData $restoreCheck Evidence used to choose the placement requirement
     */
    public function __construct(VisitClaimData $claim, public ?AnalyticsVisitsRestoreCheckedSignalData $restoreCheck = null)
    {
        $this->claimId = $claim->claimId;
        $this->freshPlace = $claim->requireNewPlace;
    }
}
