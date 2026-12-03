<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Request;

use Closure;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Logger;
use WeakMap;

/** Recipient's single answer on the generation that admitted this request. */
final class PeerRequestReply
{
    /** @var ?Closure(PeerRequestOutcome): void Alive until the first answer */
    private ?Closure $send;
    private bool $deferred = false;
    private bool $handling = true;
    private ?PeerRequestOutcome $prepared = null;

    /**
     * @param Closure(PeerRequestOutcome): void $send Delivers to the original session while it lives
     * @param ?WeakMap<self, Closure(): void> $deferredReplies Withdrawals owned by the admitting session
     */
    public function __construct(Closure $send, private readonly ?WeakMap $deferredReplies = null)
    {
        $this->send = $send;
    }

    /**
     * @param ?PeerDTO $reply Typed answer, if the handler produces one
     * @throws PeerTransportException When the reply declares the data lane
     */
    public function done(?PeerDTO $reply = null): void
    {
        $reply?->frameDelivery()->requireControlReply();
        $this->answer(new PeerRequestOutcome(DeliveryOutcome::Done, reply: $reply));
    }

    /** @param DeliveryRefusalReason $reason Why the handler could not serve the request */
    public function refuse(DeliveryRefusalReason $reason): void
    {
        $this->answer(new PeerRequestOutcome(DeliveryOutcome::Refused, $reason));
    }

    /** @param ?Closure(): void $withdraw Releases the handler's demand if its session ends first */
    public function defer(?Closure $withdraw = null): void
    {
        $this->deferred = true;
        if ($withdraw !== null && $this->deferredReplies !== null) {
            $this->deferredReplies[$this] = $withdraw;
        }
    }

    /** A successful synchronous handler may leave its empty answer to the transport. */
    public function returned(): void
    {
        $this->handling = false;
        if ($this->prepared !== null) {
            $this->publish($this->prepared);
        } elseif (!$this->deferred && $this->send !== null) {
            $this->publish(new PeerRequestOutcome(DeliveryOutcome::Done));
        }
    }

    /** A handler that threw before returning cannot publish its prepared answer. */
    public function handlerFailed(): void
    {
        $this->handling = false;
        $this->publish(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed));
    }

    /** @param PeerRequestOutcome $outcome First answer wins even if sending it ends the generation */
    private function answer(PeerRequestOutcome $outcome): void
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
        $this->send = null;
        $this->prepared = null;
        if ($this->deferredReplies !== null) {
            unset($this->deferredReplies[$this]);
        }
        $send($outcome);
    }
}
