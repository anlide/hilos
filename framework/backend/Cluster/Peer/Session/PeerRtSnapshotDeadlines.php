<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Utils\Logger;

/** The master's single timer for the active RT answer waits of its exact sessions. */
final class PeerRtSnapshotDeadlines
{
    private const int WAITS_PER_PORTION = 64;

    /** @var array<int, PeerRtSnapshotWait> Active waits in deadline order, all taken with the same duration */
    private array $active = [];
    private readonly SignalHoldIndex $order;
    private int $nextSlot = 1;
    private ?EventLoopTimer $timer = null;
    private ?ReadyWork $armFailure = null;
    private ?float $armedAt = null;
    private ?PeerRtSnapshotWait $unarmed = null;
    private bool $advancing = false;

    /** @param ?Closure(): float $clock Managed monotonic clock, absent when using the native clock */
    public function __construct(private readonly ?Closure $clock)
    {
        $this->order = new SignalHoldIndex();
    }

    /** @param ?EventLoop $loop Owning loop, absent during detach */
    public function bind(?EventLoop $loop): void
    {
        $this->timer?->close();
        $this->armFailure?->close();
        $this->armedAt = null;
        $this->unarmed = null;
        $this->armFailure = $loop?->createReadyWork($this->advance(...));
        $this->timer = $loop?->createTimer(function (): void {
            $this->armedAt = null;
            $this->advance();
        });
        $this->armNext();
    }

    /** End the remaining waits when the master retires its session owners. */
    public function retire(): void
    {
        $this->bind(null);
        foreach ($this->order->candidates() as $slot) {
            $this->active[$slot]->finish(PeerRtSnapshotOutcome::SessionEnded);
        }
    }

    /**
     * @param PeerNodeSession $session Exact recipient taking the obligation
     * @param string $collectionKey Collection owed
     * @param ?int $version Interest version being addressed
     * @param ?int $repairId Addressed repair
     * @param ?PeerSourceInterestAdmission $admission Physical publication owing the collection
     * @return PeerRtSnapshotWait Correlation registered before the frame can be sent
     */
    public function start(
        PeerNodeSession $session, string $collectionKey, ?int $version, ?int $repairId, ?PeerSourceInterestAdmission $admission = null,
    ): PeerRtSnapshotWait {
        $wait = new PeerRtSnapshotWait(
            $this,
            $this->nextSlot++,
            $session->nodeId,
            $session->id,
            $collectionKey,
            $this->now() + PeerNodeSession::RT_SNAPSHOT_ANSWER_TIMEOUT_SECONDS,
            $session->rtSnapshotEnd,
            $version,
            $repairId,
            $admission,
        );
        $this->active[$wait->slot] = $wait;
        $this->order->add($wait->slot);
        $this->armNext();

        return $wait;
    }

    /**
     * @param PeerSourceInterestAdmission $admission Attempt whose enqueue was refused
     */
    public function refuseAdmission(PeerSourceInterestAdmission $admission): void
    {
        $admission->settle(false, $this->now());
    }

    /** @param PeerRtSnapshotEnd $end Fact shared by the exact generation's waits */
    public function recordEnd(PeerRtSnapshotEnd $end): void
    {
        $end->record($this->now());
    }

    /**
     * @param PeerRtSnapshotWait $wait Exact attempt to check
     * @return bool Whether a result processed now is late
     */
    public function hasElapsed(PeerRtSnapshotWait $wait): bool
    {
        return $this->now() >= $wait->deadline;
    }

    /** @param PeerRtSnapshotWait $wait Exact wait that just recorded its terminal outcome */
    public function remove(PeerRtSnapshotWait $wait): void
    {
        if (($this->active[$wait->slot] ?? null) !== $wait) {
            return;
        }
        unset($this->active[$wait->slot]);
        $this->order->remove($wait->slot);
        if ($this->unarmed === $wait) {
            $this->unarmed = null;
            $this->armFailure?->cancel();
        }
        $coordinate = $wait->version !== null ? "version {$wait->version}" : "repair {$wait->repairId}";
        $message = "RT snapshot answer from {$wait->nodeId}, session {$wait->sessionId}, {$coordinate}, "
            . "{$wait->collectionKey}: {$wait->outcome->value}";
        if ($wait->outcome === PeerRtSnapshotOutcome::Answered) {
            Logger::info($message);
        } else {
            Logger::warning($message);
        }
        $this->armNext();
    }

    /** Settle one bounded portion of due waits and schedule the next active deadline. */
    public function advance(): void
    {
        $this->advancing = true;
        try {
            for ($step = 0; $step < self::WAITS_PER_PORTION && ($slot = $this->order->successor(null)) !== null; ++$step) {
                $wait = $this->active[$slot];
                $wait->expireIfDue();
                if ($wait->outcome !== null) {
                    continue;
                }
                if ($wait === $this->unarmed) {
                    $wait->finish(PeerRtSnapshotOutcome::TimerUnavailable);
                } else {
                    break;
                }
            }
        } finally {
            $this->advancing = false;
            $this->armNext();
        }
    }

    private function armNext(): void
    {
        if ($this->timer === null || $this->advancing || $this->unarmed !== null) {
            return;
        }
        $slot = $this->order->successor(null);
        $first = $slot === null ? null : $this->active[$slot];
        $deadline = $first?->deadline;
        if ($deadline === $this->armedAt) {
            return;
        }
        $nativeAt = $deadline;
        if ($deadline !== null && $this->clock !== null) {
            $nativeAt = self::nativeNow() + max(0.0, $deadline - $this->now());
        }
        try {
            $this->timer->armAt($nativeAt);
            $this->armedAt = $deadline;
        } catch (EventLoopException $failure) {
            Logger::warning("Could not arm the RT snapshot answer deadline: {$failure->getMessage()}");
            $this->armedAt = null;
            $this->unarmed = $first;
            $this->armFailure?->markReady();
        }
    }

    /** @return float Monotonic seconds from the local wait clock */
    private function now(): float
    {
        return $this->clock === null ? self::nativeNow() : ($this->clock)();
    }

    /** @return float Native monotonic seconds expected by the event loop */
    private static function nativeNow(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }
}
