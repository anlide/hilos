<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Random\RandomException;

/** The dispatch bound to one new agent. A confirmed attempt spends it even if the transaction fails. */
final class AnalyticsVisitStart
{
    private bool $consumed = false;
    private ?AnalyticsVisitClaim $pending = null;

    /**
     * @param ?PlacementId $placementId Order received at placement binding
     * @param ?int $startSequence Dispatch number on the sending master
     * @param ?string $masterStart Launch label of that master
     * @param ?VisitRestore $restore Freeze round bound to this dispatch
     */
    public function __construct(
        public readonly ?PlacementId $placementId,
        private readonly ?int $startSequence,
        private readonly ?string $masterStart,
        private readonly ?VisitRestore $restore = null,
    ) {
    }

    /**
     * @param bool $clustered Whether the node runs in cluster mode
     * @return bool Whether the dispatch carries the required start facts for this mode
     */
    public function isEligible(bool $clustered): bool
    {
        return $this->masterStart !== null && VisitClaimData::validMasterStart($this->masterStart)
            && $this->startSequence !== null && $this->startSequence > 0
            && $clustered === ($this->placementId !== null)
            && ($this->restore === null || $clustered === ($this->restore->freezeId !== null));
    }

    /**
     * A retry before confirmation retires the previous request, including its observation.
     *
     * @return AnalyticsVisitClaim Fresh request with no transaction held during the wait
     * @throws WriteNotAllowedException When the dispatch is unavailable or the caller holds a transaction
     * @throws HilosException When the deployment mode or the head cannot be read
     * @throws RandomException When the claim id cannot be drawn
     */
    public function prepareClaim(): AnalyticsVisitClaim
    {
        $this->pending = null;
        if ($this->consumed || !$this->inAgentContext()) {
            $this->consumed = true;
            throw new WriteNotAllowedException('The visit writer requires a new agent start for this deployment.');
        }
        if (Database::hasOpenTransactions()) {
            throw new WriteNotAllowedException('A visit claim cannot wait inside a transaction.');
        }

        $this->pending = new AnalyticsVisitClaim(
            $this->placementId,
            $this->masterStart,
            $this->startSequence,
            Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID] ?? null,
            $this->restore,
        );
        return $this->pending;
    }

    /**
     * @internal Only a matching admission can consume the pending claim.
     * @param AnalyticsVisitAdmission $admission Confirmed dispatch on its original channel
     * @return AnalyticsVisitClaim The original observation for one installation
     * @throws WriteNotAllowedException When the admission is absent, obsolete or lacks the required placement
     * @throws EnvException When the deployment mode cannot be read
     */
    public function consumeClaim(AnalyticsVisitAdmission $admission): AnalyticsVisitClaim
    {
        $claim = $this->pending;
        if ($claim === null || $claim->claimId !== $admission->claimId) {
            throw new WriteNotAllowedException('No pending visit claim matches this admission.');
        }
        $this->pending = null;
        $this->consumed = true;
        if (!$this->inAgentContext() || ($claim->requireNewPlace($admission->restoreCheck) && !$admission->freshPlace)) {
            throw new WriteNotAllowedException('The visit claim requires confirmation for the current dispatch and placement.');
        }

        return $claim;
    }

    /** The binding belongs to one instance. */
    private function __clone(): void
    {
    }

    /**
     * @return bool Whether the agent has a complete dispatch for the active deployment
     * @throws EnvException When the cluster mode cannot be read
     */
    private function inAgentContext(): bool
    {
        return ExecutionContext::currentAgentId() !== null && Hilos::$cluster !== null && $this->isEligible(Hilos::$cluster->isEnabled());
    }
}
