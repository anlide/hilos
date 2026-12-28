<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Socket\DeliveryRefusalReason;
use Throwable;

/** One accepted stop, shared by its requests until local execution and RT writes settle. */
final class ReceivedPlacementStop
{
    /** @var array<int, array{PeerRequestReply, ?int}> Independent answers and the authority they joined under */
    private array $replies = [];

    /**
     * @param string $nodeId Leader that sent the stop
     * @param PeerStopAgentDTO $order Accepted command
     */
    public function __construct(public readonly string $nodeId, public readonly PeerStopAgentDTO $order)
    {
    }

    /**
     * @param string $nodeId Leader repeating the stop
     * @param PeerStopAgentDTO $order Incoming command for the same address
     * @return bool Whether the sender reused this stop's identifier in the same term
     */
    public function sharesId(string $nodeId, PeerStopAgentDTO $order): bool
    {
        return $this->nodeId === $nodeId && $this->order->stopId === $order->stopId && $this->order->authorityTerm === $order->authorityTerm;
    }

    /**
     * @param string $nodeId Leader repeating the stop
     * @param PeerStopAgentDTO $order Incoming command for the same address
     * @return bool Whether both commands name this exact stop with the same admission conditions
     */
    public function matches(string $nodeId, PeerStopAgentDTO $order): bool
    {
        return $this->sharesId($nodeId, $order) && $this->order->planned === $order->planned && $this->order->drain == $order->drain
            && ($order->placementId === null ? $this->order->placementId === null : $order->placementId->equals($this->order->placementId));
    }

    /**
     * @param PeerRequestReply $reply Session-specific response
     * @param ?int $placingGeneration Placing authority on acceptance, or null to check the current leader
     */
    public function await(PeerRequestReply $reply, ?int $placingGeneration): void
    {
        $key = spl_object_id($reply);
        $this->replies[$key] = [$reply, $placingGeneration];
        $reply->defer(function () use ($key): void {
            unset($this->replies[$key]);
        });
    }

    /**
     * @param Closure(?int): bool $canAnswer Checks the authority that accepted each reply
     * @throws Throwable When one of the replies fails to publish
     */
    public function answer(Closure $canAnswer): void
    {
        $status = $this->order->stoppedStatus();
        $failure = null;
        // A send can end a session and withdraw other replies in this batch.
        foreach (array_keys($this->replies) as $key) {
            if (!isset($this->replies[$key])) {
                continue;
            }
            [$reply, $generation] = $this->replies[$key];
            unset($this->replies[$key]);
            try {
                if ($canAnswer($generation)) {
                    $reply->done($status);
                } else {
                    $reply->refuse(DeliveryRefusalReason::NotLeader);
                }
            } catch (Throwable $raised) {
                $failure ??= $raised;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
