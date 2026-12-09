<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Constants\TimeConstants;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Utils\Logger;
use WeakReference;

/**
 * Holds a freeze request back until the lift before it has finished putting the roster together
 * (HIL-1000).
 *
 * **What it is for.** A lift asks this node's workers to start the agents the freeze stopped, and
 * an agent is only back once its worker reports it. A freeze entered in that gap deregisters an
 * agent whose start report is already on the wire: the master meets the report with a roster that
 * does not name it, stops it as an orphan, and the snapshot the new freeze took - one agent short -
 * is what the next lift replays. Nothing asks for that agent again, so the loss is permanent, and
 * it is a loss per freeze: on a stand driving the mode 58 times the roster walked from 19 agents
 * down to 9 with 56 orphan kills on the way.
 *
 * **Why a hold and not a refusal.** The asking side is an agent in the middle of a destructive
 * operation - a restore - and its question is "may I run now", not "is now convenient". Refused,
 * it would have to invent a retry of its own and every caller would invent a different one; held,
 * it waits exactly as long as the node needs and hears the same answer it always hears.
 *
 * **Why it gives up.** A start that never lands must not freeze the freeze: a node with one stuck
 * worker would refuse every restore it is ever asked for, which is a worse failure than the one
 * being prevented here. So the hold is bounded, and the entry that goes through anyway says which
 * agents it went through on top of - the same bargain the WebSocket readiness wait makes when it
 * opens degraded rather than never.
 *
 * **What it does NOT cover.** A follower being quiesced by its leader ({@see ProtectedModeSwitch}
 * implementations reach {@see ProtectedModeExecutor::enterActivating()} on that path too) does not
 * pass through here: this gate stands at the door an INITIATOR knocks on, which is the only door a
 * single-node installation has. Giving a leader's broadcast the same hold means holding a
 * cluster-wide decision on one node's local roster, and that is a question about the quiesce
 * protocol rather than about this door.
 * A direct verification window does not stop a roster and skips this wait, but still follows an
 * enable already held at the gate.
 */
final class ProtectedModeEntryGate
{
    /** Longest a freeze waits for the roster to settle before it is entered anyway. */
    private const float SETTLE_DEADLINE_SECONDS = 5.0;

    /** @var ?ProtectedModeEnableSignalData Enable held until the roster settles, or null when none is */
    private ?ProtectedModeEnableSignalData $pendingEnable = null;

    private ?PeerRequestReply $pendingReply = null;

    /** @var float Monotonic seconds at admission, retained across loop bindings */
    private float $pendingSince = 0.0;

    private ?float $pendingDeadline = null;

    private ?EventLoopTimer $timer = null;

    private ?ReadyWork $work = null;

    private int $bindingGeneration = 0;

    private bool $checkReady = false;

    /**
     * Rebinds native work without changing the held request or its original deadline.
     * Native callbacks only cue; the ready portion runs under the master's normal guard.
     *
     * @param EventLoop $loop Existing master loop
     * @throws EventLoopException When the original settle deadline cannot be armed
     */
    public function attachEventLoop(EventLoop $loop): void
    {
        $this->detachEventLoop();
        $owner = WeakReference::create($this);
        $generation = $this->bindingGeneration;
        $this->work = $loop->createReadyWork(static function () use ($owner, $generation): void {
            $gate = $owner->get();
            if ($gate !== null && $gate->bindingGeneration === $generation) {
                $gate->dispatchReady();
            }
        });
        $this->timer = $loop->createTimer(static function () use ($owner, $generation): void {
            $gate = $owner->get();
            if ($gate !== null && $gate->bindingGeneration === $generation) {
                $gate->noteRosterChanged();
            }
        });
        $this->timer->armAt($this->pendingDeadline);
        // Facts may have arrived while detached; one check covers that gap.
        $this->noteRosterChanged();
    }

    /** Detaches only this binding; a held request remains held until reattachment or another request. */
    public function detachEventLoop(): void
    {
        ++$this->bindingGeneration;
        $this->timer?->close();
        $this->timer = null;
        $this->work?->close();
        $this->work = null;
    }

    /** Coalesces actual starting-roster mutations; an idle gate schedules and reads nothing. */
    public function noteRosterChanged(): void
    {
        if ($this->pendingEnable !== null) {
            $this->checkReady = true;
            $this->work?->markReady();
        }
    }

    /**
     * Takes one enable request, entering the freeze now or holding it until the roster settles.
     *
     * A second request arriving while one is held lets the held one through first and follows it
     * in: what a freeze on top of a freeze means is the switch's answer to give, and giving it
     * here as well is how two answers to one question drift apart. All this gate owes the pair is
     * the order they were asked in.
     *
     * @param ProtectedModeEnableSignalData $data Initiator identity and the operation the freeze protects
     * @param ?float $now Explicit monotonic admission observation, current clock by default
     * @param ?PeerRequestReply $reply Original IPC request retained through the hold
     * @throws EventLoopException When the settle deadline cannot be armed or canceled
     */
    public function requestEnter(ProtectedModeEnableSignalData $data, ?float $now = null, ?PeerRequestReply $reply = null): void
    {
        $held = $this->pendingEnable;
        if ($held !== null) {
            $heldReply = $this->pendingReply;
            $this->consumePending();
            $this->enter($held, $heldReply);
            $this->enter($data, $reply);

            return;
        }

        if ($data->entryMode === ProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW) {
            $this->enter($data, $reply);

            return;
        }

        $starting = $this->agentsStillStarting();
        if ($starting === []) {
            $this->enter($data, $reply);

            return;
        }

        $this->pendingEnable = $data;
        $this->pendingReply = $reply;
        $reply?->defer();
        $this->pendingSince = $now ?? hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $this->pendingDeadline = $this->pendingSince + self::SETTLE_DEADLINE_SECONDS;
        $this->checkReady = false;
        $this->timer?->armAt($this->pendingDeadline);
        Logger::info("Protected mode: holding the freeze for '{$data->operation}' until the roster settles -"
            . ' still starting: ' . implode(', ', $starting));
    }

    /**
     * Enters a held freeze as soon as the roster settles, or once the hold has waited long enough.
     *
     * A concrete worker report may consume the same cue inside its existing client guard,
     * so a long burst releases the hold before its next frame. No per-frame probe is needed.
     *
     * @param ?float $now Explicit monotonic observation, current clock by default
     * @throws EventLoopException When the original settle deadline cannot be armed or canceled
     */
    public function dispatchReady(?float $now = null): void
    {
        $held = $this->pendingEnable;
        if ($held === null || !$this->checkReady) {
            return;
        }

        $reply = $this->pendingReply;
        $this->checkReady = false;
        $this->work?->cancel();
        $now ??= hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $starting = $this->agentsStillStarting();
        $waitedMs = (int)round(($now - $this->pendingSince) * TimeConstants::MS_PER_SECOND);
        if ($starting === []) {
            $this->consumePending();
            Logger::info("Protected mode: the roster settled after {$waitedMs}ms, entering the freeze"
                . " for '{$held->operation}'");
            $this->enter($held, $reply);

            return;
        }

        if ($now < $this->pendingDeadline) {
            $this->timer?->armAt($this->pendingDeadline);
            return;
        }

        $this->consumePending();
        Logger::warning("Protected mode: the roster did not settle in {$waitedMs}ms, entering the freeze"
            . " for '{$held->operation}' on top of: " . implode(', ', $starting));
        $this->enter($held, $reply);
    }

    /** @throws EventLoopException When canceling the consumed request's native deadline fails */
    private function consumePending(): void
    {
        $this->pendingEnable = null;
        $this->pendingReply = null;
        $this->pendingSince = 0.0;
        $this->pendingDeadline = null;
        $this->checkReady = false;
        $this->work?->cancel();
        $this->timer?->armAt(null);
    }

    /**
     * @param ProtectedModeEnableSignalData $data Held request
     * @param ?PeerRequestReply $reply Original IPC response with its recipient deadline
     */
    private function enter(ProtectedModeEnableSignalData $data, ?PeerRequestReply $reply): void
    {
        $deadline = $reply?->deadlineAtMs;
        if ($deadline !== null && $deadline <= TimeHelper::nowMs()) {
            $reply->expired();
            return;
        }
        $switch = Hilos::$cluster?->protectedMode();
        if ($switch === null) {
            $reply?->refuse(DeliveryRefusalReason::FreezeUnavailable);
            return;
        }
        if ($reply === null) {
            $switch->requestEnable($data);
        } else {
            $reply->handle(static fn (PeerRequestReply $reply) => $switch->requestEnable($data, $deadline, $reply), resume: true);
        }
    }

    /**
     * @return list<string> Ids of agents this node has asked for and not yet heard back about
     */
    private function agentsStillStarting(): array
    {
        return Hilos::$cluster?->protectedModeAgentFreezer()?->agentsStillStarting() ?? [];
    }
}
