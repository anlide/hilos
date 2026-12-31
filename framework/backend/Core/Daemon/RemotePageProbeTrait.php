<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Placement\PageMirrorProof;
use Hilos\Cluster\Probe\ProbePageGate;
use Hilos\Cluster\Probe\ProbePageReleaseOutcome;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Utils\Logger;
use Throwable;

trait RemotePageProbeTrait
{
    /**
     * @param ProbePageGate $probe Master-local probe slot
     * @param PeerServer $peer Transport that owns the selected session
     * @param RemoteAgentDestination $destination Original agent address
     * @param SignalDispatch $dispatch Dispatch owning the browser target and ingress context
     * @param SignalDTO $signal Original signal before preparation for peer delivery
     * @param string $signalType Original signal kind
     * @param SignalDTO $outbound Prepared peer signal
     * @param ?PendingPageDelivery $pending Original obligation recorded for the send
     * @param ?PageReturnAdmission $admission Return authority of the original send
     * @param ?int $sourceId Selected-address generation of the original obligation
     * @param bool $relay Whether this send relays a recovery attempt
     * @param ?Closure(): bool $windowCurrent Admission guard for a verification window
     * @param ?Closure(PeerRequestOutcome): void $onOutcome Terminal action after a confirmed peer request settles
     * @param ?PageMirrorProof $mirrorProof Start observed when the original route was selected
     * @param ?Closure(): bool $socketCurrent Original transport admission check
     * @param ?Closure(): void $positionAssigned Records the release address at actual numbering
     * @return ?AgentDeliveryOutcome Held, or null when the original send stays with the dispatch
     */
    private function tryHoldRemotePageProbe(
        ProbePageGate $probe,
        PeerServer $peer,
        RemoteAgentDestination $destination,
        SignalDispatch $dispatch,
        SignalDTO $signal,
        string $signalType,
        SignalDTO $outbound,
        ?PendingPageDelivery $pending,
        ?PageReturnAdmission $admission,
        ?int $sourceId,
        bool $relay,
        ?Closure $windowCurrent,
        ?Closure $onOutcome,
        ?PageMirrorProof $mirrorProof,
        ?Closure $socketCurrent,
        ?Closure $positionAssigned,
    ): ?AgentDeliveryOutcome {
        if (!$relay && !$dispatch->placementRecoveryRelay
            && $dispatch->peerOrigin === null && $dispatch->peerReply === null && $dispatch->release === null
            && $signal->signalSource->getSource() === SignalSource::WEBSOCKET && $pending?->handoff === false
            && $admission !== null && $admission->deliveryId === $pending->deliveryId && $sourceId !== null
            && $windowCurrent === null && $onOutcome === null
            && (($signalType === SignalTypeConstants::PAGE_SUBSCRIBE && $outbound->data instanceof WebSocketPageSubscribeSignalDTO)
                || ($signalType === SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION
                    && $outbound->data instanceof WebSocketPageUpdateSubscriptionSignalDTO))
            && ($probeTarget = $dispatch->clientTarget) !== null
            && $probe->matches($probeTarget, $admission->peer->session, $pending->page, $signalType)
            && self::usesPolicyPageMirror(AgentId::fromId($pending->agentId))) {
            return $this->holdRemotePageProbe(
                $probe, $peer, $destination, $probeTarget, $pending, $sourceId, $outbound, $admission,
                $mirrorProof, $socketCurrent, $positionAssigned,
            );
        }

        return null;
    }

    /**
     * Keeps the resolved send and its original page authority without retaining the dispatch.
     *
     * @param ProbePageGate $probe Armed slot matching this tab, attempt kind and peer session
     * @param PeerServer $peer Transport that owns the selected session
     * @param RemoteAgentDestination $destination Original agent address
     * @param BrowserDeliveryTarget $target Exact tab that opened or refined the page
     * @param PendingPageDelivery $pending Original obligation recorded for the send
     * @param int $sourceId Selected-address generation of the original obligation
     * @param SignalDTO $outbound Original prepared peer signal
     * @param PageReturnAdmission $admission Return authority of the original send
     * @param ?PageMirrorProof $mirrorProof Start observed when the original route was selected
     * @param ?Closure(): bool $socketCurrent Original transport admission check
     * @param ?Closure(): void $positionAssigned Records the release address at actual numbering
     * @return ?AgentDeliveryOutcome Held, or null when the original send stays with the dispatch
     */
    private function holdRemotePageProbe(
        ProbePageGate $probe, PeerServer $peer, RemoteAgentDestination $destination, BrowserDeliveryTarget $target,
        PendingPageDelivery $pending, int $sourceId, SignalDTO $outbound, PageReturnAdmission $admission,
        ?PageMirrorProof $mirrorProof, ?Closure $socketCurrent, ?Closure $positionAssigned,
    ): ?AgentDeliveryOutcome {
        $pages = $this->pendingPageIndex();
        $session = $admission->peer->session;
        $openingId = $target->getClient()?->pageOpeningId($pending->page);
        $kind = $outbound->signalType->getType();
        $current = static function () use ($pages, $sourceId, $pending, $target, $openingId, $kind, $admission, $peer, $session): bool {
            if ($pages->candidate($sourceId) !== $pending || $pending->awaitsRecovery || $pages->hasNodeRefusal($sourceId)
                || $pages->hasPageOutcome($sourceId) || $pages->holdsNodeRecovery($pending) || $admission->refusalPending
                || $admission->refusalReceived || $peer->pageDeliverySession($session->nodeId) !== $session) {
                return false;
            }
            $client = $target->getClient();
            $recovery = $client?->pageOpeningRecovery($pending->page);

            // Placement may move while the original request still owns this opening and admission.
            return $openingId !== null && ($kind !== SignalTypeConstants::PAGE_SUBSCRIBE || $openingId === $pending->deliveryId)
                && $client?->isCurrentPageSubscription($pending->page, $openingId) === true
                && $client->isDeliveryPending($pending->page, $pending->deliveryId)
                && ($kind !== SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION || $client->isAcceptedPageDelivery($pending->deliveryId))
                && $recovery?->started !== true && $recovery?->hasWaitingReturn($pending->deliveryId) !== true
                && $admission->admitsRecovery(true, openingOnly: true);
        };
        $opening = $kind === SignalTypeConstants::PAGE_SUBSCRIBE
            ? $this->currentRemotePageOpening($target, $pending->page, $pending->deliveryId) : null;
        $resume = function () use (
            $peer, $destination, $outbound, $socketCurrent, $admission, $positionAssigned, $target, $sourceId, $current, $opening,
        ): ProbePageReleaseOutcome {
            $numbered = false;
            $skipped = false;
            $admitted = false;
            try {
                $admitted = $peer->sendSignalToNode(
                    $destination->nodeId, $destination->agentType, $destination->agentIndex, $outbound,
                    mayAdmit: $socketCurrent === null ? null : static function () use ($socketCurrent, &$skipped): bool {
                        $skipped = !$socketCurrent();
                        return !$skipped;
                    },
                    pageAdmission: $admission->peer,
                    positionAssigned: static function () use (&$numbered, $positionAssigned, $target, $admission, $opening): void {
                        $numbered = true;
                        $positionAssigned?->__invoke();
                        $opening?->markProbeOpeningHeld(false);
                        $target->getClient()?->markActionPageSent($admission);
                    },
                );
            } catch (Throwable $failure) {
                Logger::warning('Page probe send failed with ' . $failure::class);
            }
            // A queued frame may be numbered later. Once owned, only transport can settle its outcome.
            if ($numbered || ($admitted && !$skipped)) {
                return ProbePageReleaseOutcome::Transferred;
            }
            if ($skipped || !$current()) {
                return ProbePageReleaseOutcome::Retired;
            }
            $this->answerRemotePageRefusal($outbound, $sourceId);
            return ProbePageReleaseOutcome::Refused;
        };
        $deliveryNumber = substr($pending->deliveryId, strlen($target->acceptKey) + 1);
        if (!$probe->captures($target, $session, $pending->page, $kind, $deliveryNumber, $pages, $sourceId, $current, $resume)) {
            return null;
        }

        $opening?->markProbeOpeningHeld(true);
        $pending->mirrorProof = $mirrorProof;
        $pending->mirrorRegistration = $this->pageMirrorRegistration($pending, $outbound);
        $pending->mirrorReturn = $pending->mirrorRegistration === null ? null : $admission;
        return AgentDeliveryOutcome::Held;
    }

    /**
     * @param SignalDispatch $dispatch Local update whose registry decision is known
     * @param SignalDTO $signal Original update envelope
     * @param bool $accepted Whether the registry applied the update
     */
    private function finishPageUpdatePreparation(SignalDispatch $dispatch, SignalDTO $signal, bool $accepted): void
    {
        $update = $signal->data;
        if (!$update instanceof WebSocketPageUpdateSubscriptionSignalDTO || $update->deliveryId === null) {
            return;
        }
        $target = $this->deliveryTarget($dispatch, $update->acceptKey);
        $client = $target?->getClient();
        if ($client === null) {
            return;
        }
        $page = $update->page ?? $signal->signalName->getName();
        if ($accepted) {
            $probe = Hilos::$cluster?->probePageGate();
            $heldSource = $probe?->heldUpdateSource($target, $page);
            $client->finishPageUpdatePreparation($update->deliveryId, accepted: true);
            if ($heldSource !== null && $client->isAcceptedPageDelivery($update->deliveryId)) {
                $this->retireSupersededPageProbeUpdate($probe, $heldSource, $dispatch, $signal, $update);
            }
        } else {
            $client->cancelDelivery($page, $update->deliveryId);
            $this->wakeCanceledPageRecovery($dispatch, $update->acceptKey, $page);
        }
    }

    /**
     * @param ProbePageGate $probe Master-local probe holding the earlier update
     * @param int $heldSource Selected-address generation of the earlier update
     * @param SignalDispatch $dispatch Dispatch owning the newly accepted update
     * @param SignalDTO $signal Original envelope of the newly accepted update
     * @param WebSocketPageUpdateSubscriptionSignalDTO $update Payload of the newly accepted update
     * @throws InvalidArgumentException When the replacement or completion signal cannot be named
     */
    private function retireSupersededPageProbeUpdate(
        ProbePageGate $probe,
        int $heldSource,
        SignalDispatch $dispatch,
        SignalDTO $signal,
        WebSocketPageUpdateSubscriptionSignalDTO $update,
    ): void {
        $pages = $this->pendingPageIndex();
        $held = $pages->candidate($heldSource);
        $probe->retireSource($pages, $heldSource);
        if ($held === null) {
            return;
        }
        // The live registration already contains both updates. Pass both fragments to its serving mirror.
        $dispatch->replaceSignal(new SignalDTO(
            $signal->signalSource, $signal->signalType, $signal->signalName,
            new WebSocketPageUpdateSubscriptionSignalDTO(
                $update->acceptKey, $update->page, array_merge($held->params, $update->params), $update->deliveryId,
            ),
            $signal->meta,
        ));
        $this->completeRefusedDelivery($held->acceptKey, $held->page, $held->deliveryId);
    }
}
