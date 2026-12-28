<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\Utils\Helpers\RandomHelper;
use Random\RandomException;

/** One dispatch and its observed predecessor. Only the worker keeps the predecessor coordinates. */
final readonly class AnalyticsVisitClaim
{
    private const int CLAIM_ID_BYTES = 16;

    public string $claimId;
    public ?int $previousEpoch;
    public ?string $previousKey;
    public ?VisitRestore $previousRestore;
    public ?VisitRestore $restoreToCheck;

    private bool $delayed;
    private bool $needsPlace;

    /**
     * @param ?PlacementId $placementId Order bound before the start hook
     * @param string $masterStart Launch of the dispatching master
     * @param int $startSequence Dispatch within that launch
     * @param ?AnalyticsVisitHead $head Unlocked observation on PRIMARY
     * @param ?VisitRestore $restore Round carried by this start
     * @throws InvalidFormatException When the stored restore coordinates are malformed
     * @throws RandomException When a fresh claim id cannot be drawn
     */
    public function __construct(
        public ?PlacementId $placementId,
        public string $masterStart,
        public int $startSequence,
        ?AnalyticsVisitHead $head,
        ?VisitRestore $restore = null,
    ) {
        $this->claimId = RandomHelper::secureHex(self::CLAIM_ID_BYTES);
        $this->previousEpoch = $head?->ownerEpoch;
        $this->previousKey = $head?->ownerKey;
        $this->previousRestore = $head?->restoreAttemptId === null ? null : new VisitRestore($head->restoreAttemptId, $head->restoreFreezeId);
        $this->restoreToCheck = $restore?->equals($this->previousRestore) ? null : $restore;
        $sameMaster = $head?->masterStart === $masterStart;
        $this->delayed = $sameMaster && $startSequence <= $head->startSequence;
        $this->needsPlace = $placementId !== null && $head !== null
            && (!$sameMaster || !self::continuesOrder($head, $placementId));
    }

    /**
     * @param AnalyticsVisitsRestoreCheckedSignalData $answer Reply from the initiating Backup instance
     * @return bool Whether the reply belongs to this observation and its outstanding round
     */
    public function matchesCheck(AnalyticsVisitsRestoreCheckedSignalData $answer): bool
    {
        return $this->claimId === $answer->claimId && $answer->restore->equals($this->restoreToCheck);
    }

    /**
     * Check before asking the master and again when consuming its answer.
     *
     * @param ?AnalyticsVisitsRestoreCheckedSignalData $check Backup evidence for a round absent from the head
     * @return bool Whether confirmation must prove a fresh Place instead of adoption or replay
     * @throws WriteNotAllowedException When the evidence does not fit the claim or the dispatch did not advance
     */
    public function requireNewPlace(?AnalyticsVisitsRestoreCheckedSignalData $check = null): bool
    {
        if ($check !== null) {
            if (!$this->matchesCheck($check) || $check->result === VisitRestoreResult::Unknown) {
                throw new WriteNotAllowedException('The visit restore check does not confirm this claim.');
            }
            if ($check->result === VisitRestoreResult::Restored) {
                return false;
            }
        } elseif ($this->restoreToCheck !== null) {
            throw new WriteNotAllowedException('The visit claim requires a restore check.');
        }
        if ($this->delayed) {
            throw new WriteNotAllowedException('The visit dispatch has already been superseded.');
        }
        return $this->needsPlace;
    }

    /**
     * @param AnalyticsVisitHead $head Prior placement on this master
     * @param PlacementId $order Order of the proposed writer
     * @return bool Whether the dispatch retained or advanced the existing order
     */
    private static function continuesOrder(AnalyticsVisitHead $head, PlacementId $order): bool
    {
        if ($head->leaderNodeId === null || $head->placementTerm === null || $head->placementSequence === null) {
            return false;
        }
        $previous = new PlacementId($head->leaderNodeId, $head->placementTerm, $head->placementSequence);
        return $previous->equals($order) || $previous->precedes($order);
    }
}
