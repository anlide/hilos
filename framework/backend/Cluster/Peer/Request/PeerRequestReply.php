<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Random\RandomException;
use Throwable;
use WeakMap;

/** Recipient's single answer on the generation that admitted this request. */
final class PeerRequestReply
{
    /** A worker FIFO, unwritten IPC position or onward request now owns this signal's answer. */
    public private(set) bool $signalAdmitted = false;

    /** Absolute deadline while a request is held or a confirmed signal is still unwritten. */
    public private(set) ?int $signalDeadlineAtMs = null;

    /** @var ?Closure(PeerRequestOutcome, ?Closure(): bool=): (void|PeerSendAdmission) Alive until the first answer */
    private ?Closure $send;

    /** @var ?Closure(): bool Whether a successful reply is still valid when numbered */
    private ?Closure $mayAdmitDone = null;

    private ?PeerSignalDeadlines $signalDeadlines = null;
    /** @var ?Closure(self): void Withdrawal at the current hold, dispatch or IPC owner */
    private ?Closure $withdrawSignal = null;
    private bool $signalWithdrawn = false;
    private bool $deferred = false;
    private bool $handling = true;
    private ?PeerRequestOutcome $prepared = null;
    /** @var ?Closure(): void Placement verdict to offer once the handler returns */
    private ?Closure $placementVerdictOnReturn = null;
    /** @var ?WeakMap<PlacementRecord, PendingPlacementVerdict> Current offer for each exact reservation */
    private ?WeakMap $pendingPlacementOffers = null;

    /**
     * @param Closure(PeerRequestOutcome, ?Closure(): bool=): (void|PeerSendAdmission) $send Delivers to the original session while it lives
     * @param ?WeakMap<self, Closure(): void> $deferredReplies Withdrawals owned by the admitting session
     * @param ?int $deadlineAtMs UTC deadline of the received request
     * @param ?Closure(): int $nowMs Recipient's clock when supplied by the admitting transport
     * @param ?Closure(PeerRequestOutcome, Closure(): bool, Closure(): void): PeerSendAdmission $sendPlacement Offers a verdict for numbering
     * @param ?Closure(int, Closure(): bool): PeerSendAdmission $sendWorking Offers a work declaration to the admitting session
     */
    public function __construct(
        Closure $send, private readonly ?WeakMap $deferredReplies = null, public readonly ?int $deadlineAtMs = null,
        private readonly ?Closure $nowMs = null,
        private readonly ?Closure $sendPlacement = null,
        private readonly ?Closure $sendWorking = null,
    ) {
        $this->send = $send;
    }

    /** @return int Current UTC milliseconds on the request recipient */
    public function nowMs(): int
    {
        return $this->nowMs === null ? TimeHelper::nowMs() : ($this->nowMs)();
    }

    /**
     * @param PeerSignalDeadlines $deadlines The master's existing incoming request clock and timer
     * @param int $at UTC deadline from the request envelope
     * @param Closure(self): void $withdraw Releases this frame from its receive hold
     */
    public function holdBeforeHandler(PeerSignalDeadlines $deadlines, int $at, Closure $withdraw): void
    {
        $this->handling = false;
        $this->watchSignal($deadlines, $at);
        $this->onSignalWithdrawal($withdraw);
    }

    /** Drop the held reply when its generation no longer owes local dispatch. */
    public function discardBeforeHandler(): void
    {
        $this->send = null;
        $this->finishSignalWait();
    }

    /** Publish expiry for a request whose handler has never started. */
    public function expireBeforeHandler(): void
    {
        $this->handling = false;
        $this->expired();
    }

    /**
     * @param PeerSignalDeadlines $deadlines This receiving master's pre-write waits
     * @param int $at UTC deadline from this request's signal envelope
     */
    public function watchSignal(PeerSignalDeadlines $deadlines, int $at): void
    {
        $this->signalDeadlineAtMs = $at;
        $this->signalDeadlines = $deadlines;
        $deadlines->add($this);
    }

    /** @param Closure(self): void $withdraw Removes only this request's unwritten delivery at its current owner */
    public function onSignalWithdrawal(Closure $withdraw): void
    {
        if ($this->signalDeadlines !== null) {
            $this->withdrawSignal = $withdraw;
        }
    }

    /** The accepting transport retains the reply through any further write wait. */
    public function admitSignal(): void
    {
        $this->signalAdmitted = true;
        $this->defer();
    }

    /** The worker's first transport byte or an accepted relay transfers the outcome to the next handler. */
    public function finishSignalWait(): void
    {
        $deadlines = $this->signalDeadlines;
        $this->signalDeadlines = null;
        $this->withdrawSignal = null;
        $deadlines?->remove($this);
    }

    /** @return bool Whether the recipient revoked this signal before handoff */
    public function withdrawSignalIfDue(): bool
    {
        $terminal = $this->signalDeadlines?->terminal($this);
        if ($terminal === null) {
            return $this->signalWithdrawn;
        }
        $reason = $terminal === DeliveryOutcome::Refused ? DeliveryRefusalReason::HandlerFailed : null;
        $this->withdrawUnwrittenSignal(new PeerRequestOutcome($terminal, $reason));
        return true;
    }

    /**
     * @param ?PeerDTO $reply Typed answer, if the handler produces one
     * @param ?Closure(): bool $mayAdmit Whether the successful reply is still valid when numbered
     * @param ?string $afterAgent Agent id whose hosted facts published so far must leave before this answer
     * @throws PeerTransportException When the reply declares the data lane
     */
    public function done(?PeerDTO $reply = null, ?Closure $mayAdmit = null, ?string $afterAgent = null): void
    {
        $reply?->frameDelivery()->requireControlReply();
        if ($this->send !== null && $this->prepared === null) {
            $this->mayAdmitDone = $mayAdmit;
        }
        $this->answer(new PeerRequestOutcome(DeliveryOutcome::Done, reply: $reply, afterAgent: $afterAgent));
    }

    /**
     * A positive placement verdict leaves the request open until the session takes it.
     * A fresh check for the same reservation and payload keeps the existing turn.
     *
     * @param PeerPlacementVerdictDTO $reply Positive verdict offered to the original session
     * @param PlacementRecord $placement Exact reservation for this offer
     * @param Closure(): bool $isCurrent Whether the exact placement can still answer this request
     * @param Closure(): void $accepted Retires the caller's demand before the session notifies its writer
     * @throws PeerTransportException When the reply declares the data lane
     */
    public function offerPlacementVerdict(PeerPlacementVerdictDTO $reply, PlacementRecord $placement, Closure $isCurrent, Closure $accepted): void
    {
        $reply->frameDelivery()->requireControlReply();
        $offer = function () use ($reply, $placement, $isCurrent, $accepted): void {
            if (!$this->isPendingDeferred() || !$isCurrent()) {
                return;
            }
            $outcome = new PeerRequestOutcome(DeliveryOutcome::Done, reply: $reply);
            $settle = function () use ($accepted): void {
                $this->finishReply();
                $accepted();
            };
            if ($this->sendPlacement === null) {
                // A direct reply port takes the outcome synchronously.
                $send = $this->send;
                $settle();
                $send($outcome);
                return;
            }

            $offers = $this->pendingPlacementOffers ??= new WeakMap();
            $payload = $reply->toArray();
            $pending = $offers[$placement] ?? null;
            if ($pending?->payload === $payload) {
                $pending->isCurrent = $isCurrent;
                return;
            }

            $pending = new PendingPlacementVerdict($payload, $isCurrent);
            $offers[$placement] = $pending;
            $forget = static function () use ($offers, $placement, $pending): void {
                if (($offers[$placement] ?? null) === $pending) {
                    unset($offers[$placement]);
                }
            };
            $mayAdmit = function () use ($offers, $placement, $pending, $forget): bool {
                $admit = false;
                try {
                    $admit = ($offers[$placement] ?? null) === $pending && $this->isDeferredInSession() && ($pending->isCurrent)();
                    return $admit;
                } finally {
                    if (!$admit) {
                        $forget();
                    }
                }
            };
            $admission = PeerSendAdmission::Refused;
            try {
                $admission = ($this->sendPlacement)($outcome, $mayAdmit, $settle);
            } finally {
                if ($admission !== PeerSendAdmission::Accepted) {
                    $forget();
                }
            }
        };
        if ($this->handling) {
            $this->placementVerdictOnReturn = $offer;
        } else {
            $offer();
        }
    }

    /** @return bool Whether a synchronous placement attempt has selected a positive verdict */
    public function hasPlacementVerdictOnReturn(): bool
    {
        return $this->placementVerdictOnReturn !== null;
    }

    /**
     * @param DeliveryRefusalReason $reason Why the handler could not serve the request
     * @param ?int $until End of the busy declaration in UTC epoch milliseconds, required only for busy
     */
    public function refuse(DeliveryRefusalReason $reason, ?int $until = null): void
    {
        try {
            $refusal = new DeliveryRefusal($reason, $until);
        } catch (InvalidFormatException $failure) {
            Logger::warning("Peer request handler failed: {$failure->getMessage()}");
            $this->answer(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
            return;
        }
        $this->answer(new PeerRequestOutcome(DeliveryOutcome::Refused, $refusal->reason, until: $refusal->until));
    }

    /** @param PeerRequestOutcome $outcome Outcome of the next hop of this addressed signal */
    public function relay(PeerRequestOutcome $outcome): void
    {
        $this->finishSignalWait();
        $this->answer($outcome);
    }

    /**
     * Offers a work declaration after handoff while this reply still owes a terminal outcome.
     *
     * @param int $until End of the declared work in UTC epoch milliseconds
     * @return PeerSendAdmission Transport disposition of the notice
     * @throws PeerTransportException When the declaration is outside the wire range
     * @throws Throwable When the session transport raises a failure
     */
    public function working(int $until): PeerSendAdmission
    {
        if ($this->sendWorking === null || !$this->maySendWorking()) {
            return PeerSendAdmission::Refused;
        }
        return ($this->sendWorking)($until, $this->maySendWorking(...));
    }

    /** The request reached its deadline before its first effect. */
    public function expired(): void
    {
        $this->answer(new PeerRequestOutcome(DeliveryOutcome::Expired));
    }

    /** Delivery ended before the request was handed off. */
    public function notDelivered(): void
    {
        $this->answer(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
    }

    /** The request was handed off but its outcome could not be established. */
    public function unknown(): void
    {
        $this->answer(new PeerRequestOutcome(DeliveryOutcome::Unknown));
    }

    /** @param ?Closure(): void $withdraw Releases the handler's demand if its session ends first */
    public function defer(?Closure $withdraw = null): void
    {
        $this->deferred = true;
        if ($withdraw !== null && $this->deferredReplies !== null) {
            $this->deferredReplies[$this] = $withdraw;
        }
    }

    /** @return ?PeerDTO Typed result ready to publish when the current handler returns */
    public function preparedReply(): ?PeerDTO
    {
        return $this->prepared?->reply;
    }

    /**
     * @param DeliveryRefusalReason $reason Refusal expected by the active handler
     * @return bool Whether that exact refusal is prepared for this request
     */
    public function hasPreparedRefusal(DeliveryRefusalReason $reason): bool
    {
        return $this->prepared?->outcome === DeliveryOutcome::Refused && $this->prepared->reason === $reason;
    }

    /** @return bool Whether a deferred handler can still prepare an answer */
    public function isPendingDeferred(): bool
    {
        return $this->deferred && $this->send !== null && $this->prepared === null;
    }

    /** @return bool Whether the admitting session still owns this deferred answer */
    public function isDeferredInSession(): bool
    {
        return $this->isPendingDeferred() && isset($this->deferredReplies[$this]);
    }

    /**
     * @param Closure(self): void $handler Prepares an answer or keeps the request deferred
     * @param bool $resume Whether the owner is handing a deferred request back to its handler
     */
    public function handle(Closure $handler, bool $resume = false): void
    {
        if ($resume && !$this->isPendingDeferred()) {
            return;
        }
        // Inline release inside the receiving handler leaves publication to its outer return.
        $publishOnReturn = !$resume || !$this->handling;
        $this->handling = true;
        try {
            $handler($this);
        } catch (Throwable $failure) {
            Logger::warning("Peer request handler failed: {$failure->getMessage()}");
            $this->handlerFailed();
            return;
        }
        if ($publishOnReturn) {
            $this->returned();
        }
    }

    /**
     * Discards the prepared reply before transferring an entropy failure to the master.
     *
     * @param Closure(self): void $handler Executes the leader's command
     * @throws RandomException When executing the command cannot obtain entropy
     */
    public function handleLeaderCommand(Closure $handler): void
    {
        $entropyFailure = null;
        $this->handle(static function (self $reply) use ($handler, &$entropyFailure): void {
            try {
                $handler($reply);
            } catch (RandomException $failure) {
                $entropyFailure = $failure;
                $reply->finishReply();
            }
        });
        if ($entropyFailure !== null) {
            throw $entropyFailure;
        }
    }

    /** A successful handler publishes its prepared outcome or offers its current placement verdict. */
    public function returned(): void
    {
        $this->handling = false;
        if ($this->prepared !== null) {
            $this->publish($this->prepared);
        } elseif ($this->placementVerdictOnReturn !== null) {
            $offer = $this->placementVerdictOnReturn;
            $this->placementVerdictOnReturn = null;
            $offer();
        } elseif (!$this->deferred && $this->send !== null) {
            $this->answer(new PeerRequestOutcome(DeliveryOutcome::Done));
        }
    }

    /** A handler that threw before returning cannot publish its prepared answer. */
    public function handlerFailed(): void
    {
        $this->handling = false;
        if ($this->send === null) {
            return;
        }
        if ($this->signalWithdrawn || $this->signalAdmitted) {
            $this->returned();
            return;
        }
        $failure = new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed);
        if ($this->signalDeadlines !== null) {
            if (!$this->withdrawSignalIfDue()) {
                $this->withdrawUnwrittenSignal($failure);
            }
        } else {
            $this->publish($failure);
        }
    }

    /** @return bool Whether a handed-off signal still has an open terminal reply */
    private function maySendWorking(): bool
    {
        return $this->signalAdmitted && !$this->signalWithdrawn && $this->signalDeadlines === null && $this->isPendingDeferred();
    }

    /** @param PeerRequestOutcome $outcome Terminal reason that revoked local write authority */
    private function withdrawUnwrittenSignal(PeerRequestOutcome $outcome): void
    {
        $this->signalWithdrawn = true;
        $withdraw = $this->withdrawSignal;
        $this->finishSignalWait();
        try {
            $withdraw?->__invoke($this);
        } catch (Throwable $failure) {
            Logger::warning("Failed to clean up an unwritten peer signal: {$failure->getMessage()}");
        }
        if ($this->send !== null) {
            $this->complete($outcome);
        }
    }

    /** @param PeerRequestOutcome $outcome First answer wins even if sending it ends the generation */
    private function answer(PeerRequestOutcome $outcome): void
    {
        if (!$this->withdrawSignalIfDue()) {
            $this->finishSignalWait();
            $this->complete($outcome);
        }
    }

    /** @param PeerRequestOutcome $outcome Terminal outcome of this request */
    private function complete(PeerRequestOutcome $outcome): void
    {
        if ($this->send === null || $this->prepared !== null) {
            Logger::warning('Ignoring a second answer to a peer request');
            return;
        }
        if ($this->handling) {
            $this->prepared = $outcome;
        } else {
            $this->publish($outcome);
        }
    }

    /** @param PeerRequestOutcome $outcome Final decision once the handler has left the stack */
    private function publish(PeerRequestOutcome $outcome): void
    {
        $send = $this->send;
        $mayAdmit = $outcome->outcome === DeliveryOutcome::Done ? $this->mayAdmitDone : null;
        $this->finishReply();
        $send($outcome, $mayAdmit);
    }

    /** Releases the session's deferred registration before calling its writer. */
    private function finishReply(): void
    {
        $this->send = null;
        $this->prepared = null;
        $this->mayAdmitDone = null;
        $this->placementVerdictOnReturn = null;
        $this->pendingPlacementOffers = null;
        if ($this->deferredReplies !== null) {
            unset($this->deferredReplies[$this]);
        }
    }
}
