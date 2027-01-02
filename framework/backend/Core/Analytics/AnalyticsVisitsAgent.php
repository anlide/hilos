<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Closure;
use Hilos\Backup\Agent\DTO\BackupVisitCheckSignalData;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\PlacementAware;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsChangedSignalData;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Worker\DTO\VisitClaimOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitClaimDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitSettledDTO;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Throwable;

/**
 * One admission belongs to one physical start. The admitted writer can restart a calculation
 * from PRIMARY, but a superseded instance cannot request another admission.
 */
final class AnalyticsVisitsAgent extends AbstractAgent implements PlacementAware
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS_VISITS;

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::ANALYTICS_VISITS_CHANGED => AnalyticsVisitsChangedSignalData::class,
        HilosSignalConstants::ANALYTICS_VISITS_RESTORE_CHECKED => AnalyticsVisitsRestoreCheckedSignalData::class,
    ];

    public const array READS_RT = [HilosClusterNode::RT_COLLECTION];

    public const array OWNS_DB = [
        HilosDbContext::analyticsVisitHeads => [TruthSourceOperation::Add, TruthSourceOperation::Update],
        HilosDbContext::analyticsVisitSnapshots => TruthSourceOperation::ALL,
        HilosDbContext::analyticsVisitRecords => [TruthSourceOperation::Add, TruthSourceOperation::Remove],
        HilosDbContext::analyticsVisitEvents => [TruthSourceOperation::Add, TruthSourceOperation::Remove],
        HilosDbContext::analyticsVisitAnchors => [TruthSourceOperation::Add, TruthSourceOperation::Remove],
        HilosDbContext::analyticsVisitHolds => [TruthSourceOperation::Add, TruthSourceOperation::Remove],
        HilosDbContext::analyticsVisitUserTraces => [TruthSourceOperation::Add, TruthSourceOperation::Remove],
        HilosDbContext::analyticsVisitSlices => [TruthSourceOperation::Add, TruthSourceOperation::Remove],
    ];

    private const int RETRY_MS = 5000;
    private const int LIVENESS_PAUSE_MS = 5000;
    private const int DATABASE_STEP_SECONDS = 5;

    private ?AnalyticsVisitStart $start = null;
    private ?AnalyticsVisitAuthority $authority = null;
    private ?AnalyticsVisitClaim $checking = null;
    private ?WorkerVisitClaimDTO $pending = null;
    private ?AnalyticsVisitsRestoreCheckedSignalData $pendingCheck = null;
    private ?int $retryAtMs = null;
    private ?string $lastFailure = null;
    private ?AnalyticsVisitPublisher $pass = null;
    private bool $inputChanged = false;
    private int $nextPassAtMs = 0;

    /** @var ?Closure(): bool Original worker IPC and instance still current */
    private ?Closure $current = null;

    /** @var ?Closure(VisitClaimData, int): WorkerVisitClaimDTO Number on the original connection */
    private ?Closure $number = null;

    /** @var ?Closure(WorkerVisitClaimDTO|WorkerVisitSettledDTO): void Ordered worker transport */
    private ?Closure $send = null;

    /**
     * @param ?PlacementId $placementId Order received with this start
     * @param ?int $startSequence Dispatch within the sending master
     * @param ?string $masterStart Launch of that master
     * @param ?VisitRestore $visitRestore Round to check before admission
     */
    public function bindPlacement(
        ?PlacementId $placementId, ?int $startSequence, ?string $masterStart = null, ?VisitRestore $visitRestore = null,
    ): void {
        $this->start = new AnalyticsVisitStart($placementId, $startSequence, $masterStart, $visitRestore);
    }

    /**
     * The first observation decides whether this start needs a Backup check.
     *
     * @throws EnvException When the deployment mode cannot be read
     */
    public function onStart(): void
    {
        if (Hilos::$cluster !== null && $this->start?->isEligible(Hilos::$cluster->isEnabled())) {
            $this->retryAtMs = TimeHelper::nowMs();
        }
    }

    /**
     * @internal Installed once, after the worker has sent its startup report.
     * @param Closure(): bool $current Checks the original agent and channel
     * @param Closure(VisitClaimData, int): WorkerVisitClaimDTO $number Assigns a request id on this link
     * @param Closure(WorkerVisitClaimDTO|WorkerVisitSettledDTO): void $send Writes in lifecycle order
     */
    public function afterStartReport(Closure $current, Closure $number, Closure $send): void
    {
        $this->current = $current;
        $this->number = $number;
        $this->send = $send;
    }

    /** Advance admission or one portion of the admitted writer's work. */
    public function onTick(): void
    {
        if ($this->authority !== null) {
            $this->advancePublication($this->authority);
            return;
        }
        if ($this->retryAtMs === null || $this->current === null) {
            return;
        }
        if (!$this->mayWork()) {
            if ($this->pending !== null || $this->checking !== null) {
                $this->retryLater();
            }
            return;
        }
        if (TimeHelper::nowMs() < $this->retryAtMs) {
            return;
        }

        // The outstanding request already spent the retry interval. Retire it before reading again.
        $this->clearAttempt();
        try {
            $claim = $this->longOperation('Observe visit writer', self::DATABASE_STEP_SECONDS, $this->start->prepareClaim(...));
            if (!$this->mayWork()) {
                $this->retryLater();
                return;
            }
            if ($claim->restoreToCheck !== null) {
                $this->checking = $claim;
                $this->retryAtMs = TimeHelper::nowMs() + self::RETRY_MS;
                $this->sendToAgent(HilosSignalConstants::BACKUP_AGENT_VISIT_CHECK,
                    new BackupVisitCheckSignalData($claim->claimId, $claim->restoreToCheck));
                return;
            }
            $this->requestAdmission($claim, null);
        } catch (Throwable $failure) {
            $this->claimFailed($failure);
        }
    }

    /**
     * @param AgentSignalData $data Input notice or reply from the initiating Backup instance
     * @param string $sender Source description, unused
     * @param string $name Direct signal name
     * @throws AgentUnknownSignalException When the name has no handler
     * @throws InvalidAgentSignalPayloadException When the inner payload has the wrong type
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::ANALYTICS_VISITS_CHANGED:
                if (!$data->data instanceof AnalyticsVisitsChangedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AnalyticsVisitsChangedSignalData::class, $data->data);
                }
                $this->inputChanged = true;
                return;

            case HilosSignalConstants::ANALYTICS_VISITS_RESTORE_CHECKED:
                $answer = $data->data;
                if (!$answer instanceof AnalyticsVisitsRestoreCheckedSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, AnalyticsVisitsRestoreCheckedSignalData::class, $answer);
                }
                $this->restoreChecked($answer);
                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * @param WorkerVisitClaimDTO $request Request waiting behind previous lifecycle reports
     * @return bool Whether the worker may still send it
     */
    public function awaitsClaim(WorkerVisitClaimDTO $request): bool
    {
        return $this->pending === $request && TimeHelper::nowMs() < $request->deadlineAtMs && $this->mayWork();
    }

    /**
     * @internal Called in the agent's execution frame on the original connection.
     * @param VisitClaimOutcomeDTO $answer Result of a numbered attempt
     * @throws InvalidFormatException When the settlement cannot be addressed
     */
    public function receiveClaimOutcome(VisitClaimOutcomeDTO $answer): void
    {
        $request = $this->pending;
        if ($request === null || $answer->requestId !== $request->requestId || $answer->claimId !== $request->claim->claimId
            || $answer->agentId !== $this->getId()) {
            return;
        }
        if (TimeHelper::nowMs() >= $request->deadlineAtMs) {
            // Keep the original deadline. A late reply cannot buy another retry interval.
            $this->clearAttempt();
            return;
        }
        if ($answer->outcome !== DeliveryOutcome::Done || !$this->mayWork()) {
            $this->retryLater();
            return;
        }

        $check = $this->pendingCheck;
        $this->clearAttempt();
        $this->retryAtMs = null;
        try {
            $this->longOperation('Install visit writer', self::DATABASE_STEP_SECONDS, function () use ($request, $check): void {
                if ($this->mayWork() && TimeHelper::nowMs() < $request->deadlineAtMs) {
                    $this->authority = AnalyticsVisitAuthority::acquire($this->start, new ConfirmedVisitAdmission($request->claim, $check));
                    $this->lastFailure = null;
                }
            });
        } catch (Throwable $failure) {
            Logger::logAgentError($this->getId(), "Visit installation failed: {$failure->getMessage()}");
        }
        if ($this->mayWork()) {
            ($this->send)(new WorkerVisitSettledDTO($this->getId(), $answer->claimId, $this->authority !== null));
        }
    }

    /** Discard the pending observation and any installed right with its owning instance. */
    public function onStop(): void
    {
        $this->retryAtMs = null;
        $this->clearAttempt();
        $this->pass = null;
        $this->inputChanged = false;
        $this->nextPassAtMs = 0;
        $this->lastFailure = null;
        $this->authority = null;
        $this->start = null;
        $this->current = null;
        $this->number = null;
        $this->send = null;
    }

    /**
     * A notice can end an idle wait. A failed pass always observes its retry delay.
     *
     * Nothing tells the agent that the proof of the journals or the losses moved: the first pass and
     * the pass after each pause read them with the input, in one snapshot. Whatever moved during a
     * pass or a pause therefore reaches the next pass together. A pass that finds all three
     * boundaries where the publication has them still publishes when the liveness of a connection
     * changed a history.
     *
     * @param AnalyticsVisitAuthority $owner Right installed on this dispatch
     */
    private function advancePublication(AnalyticsVisitAuthority $owner): void
    {
        $wake = $this->inputChanged && $this->lastFailure === null;
        if ($this->pass === null && !$wake && TimeHelper::nowMs() < $this->nextPassAtMs) {
            return;
        }
        if (!$this->mayWork()) {
            return;
        }

        try {
            if ($this->pass === null) {
                $this->inputChanged = false;
                $this->pass = $this->longOperation(
                    'Start visit publication', self::DATABASE_STEP_SECONDS, static fn () => AnalyticsVisitPublisher::start($owner),
                );
                return;
            }

            $step = $this->longOperation('Advance visit publication', self::DATABASE_STEP_SECONDS, $this->pass->step(...));
            switch ($step) {
                case AnalyticsVisitStep::More:
                case AnalyticsVisitStep::Published:
                    return;
                case AnalyticsVisitStep::Restart:
                    $this->pass = null;
                    $this->nextPassAtMs = 0;
                    return;
                case AnalyticsVisitStep::Finished:
                    $this->pass = null;
                    $this->lastFailure = null;
                    $this->nextPassAtMs = TimeHelper::nowMs() + self::LIVENESS_PAUSE_MS;
                    return;
            }
        } catch (WriteNotAllowedException $failure) {
            $this->pass = null;
            $this->authority = null;
            $this->logAgentError("Visit publication refused: {$failure->getMessage()}");
        } catch (Throwable $failure) {
            $this->pass = null;
            $this->nextPassAtMs = TimeHelper::nowMs() + self::RETRY_MS;
            if ($failure->getMessage() !== $this->lastFailure) {
                $this->lastFailure = $failure->getMessage();
                $this->logAgentError("Visit publication failed: {$this->lastFailure}");
            }
        }
    }

    /** @param AnalyticsVisitsRestoreCheckedSignalData $answer Decision about one unlocked observation */
    private function restoreChecked(AnalyticsVisitsRestoreCheckedSignalData $answer): void
    {
        $claim = $this->checking;
        if ($claim === null || !$claim->matchesCheck($answer)) {
            return;
        }
        $this->checking = null;
        if ($answer->result === VisitRestoreResult::Unknown || TimeHelper::nowMs() >= $this->retryAtMs || !$this->mayWork()) {
            return;
        }
        try {
            $this->requestAdmission($claim, $answer);
        } catch (Throwable $failure) {
            $this->claimFailed($failure);
        }
    }

    /**
     * @param AnalyticsVisitClaim $claim Original observation on PRIMARY
     * @param ?AnalyticsVisitsRestoreCheckedSignalData $check Backup reply when this start carries a new round
     * @throws WriteNotAllowedException When the check or the dispatch does not permit admission
     * @throws InvalidFormatException When the dispatch cannot be addressed
     */
    private function requestAdmission(AnalyticsVisitClaim $claim, ?AnalyticsVisitsRestoreCheckedSignalData $check): void
    {
        $data = new VisitClaimData(
            $this->getId(), $claim->masterStart, $claim->startSequence, $claim->claimId, $claim->placementId, $claim->requireNewPlace($check),
        );
        $this->pending = ($this->number)($data, TimeHelper::nowMs() + VisitClaimData::DEADLINE_MS);
        $this->pendingCheck = $check;
        $this->retryAtMs = $this->pending->deadlineAtMs;
        ($this->send)($this->pending);
    }

    /** @param Throwable $failure Refused dispatch or temporary observation or transport failure */
    private function claimFailed(Throwable $failure): void
    {
        if ($failure instanceof WriteNotAllowedException) {
            // A superseded dispatch cannot become a successor by reading the head again.
            $this->clearAttempt();
            $this->retryAtMs = null;
            Logger::logAgentError($this->getId(), "Visit dispatch refused: {$failure->getMessage()}");
            return;
        }
        $this->retryLater();
        if ($failure->getMessage() !== $this->lastFailure) {
            $this->lastFailure = $failure->getMessage();
            Logger::logAgentError($this->getId(), "Visit claim failed: {$this->lastFailure}");
        }
    }

    /**
     * A null row means this process holds no runtime state.
     *
     * @return bool Whether this link and instance are live outside a full freeze
     */
    private function mayWork(): bool
    {
        return $this->current !== null && ($this->current)() && Hilos::$rt?->hilosProtectedModeRuntime?->silencesUnstoppedWriters() !== true;
    }

    /** Retire both stages together so the next observation cannot inherit an answer. */
    private function clearAttempt(): void
    {
        $this->checking = null;
        $this->pending = null;
        $this->pendingCheck = null;
    }

    /** Release the wait before a fresh observation. */
    private function retryLater(): void
    {
        $this->clearAttempt();
        $this->retryAtMs = TimeHelper::nowMs() + self::RETRY_MS;
    }
}
