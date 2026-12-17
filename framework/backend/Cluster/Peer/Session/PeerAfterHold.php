<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerSignalDeadlines;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Core\Daemon\SignalHoldIndex;
use Throwable;
use WeakReference;

/**
 * Control waiting on the terminal RT prefix of a receiving session.
 * The release index tracks heads of every group. Membership also checks its own head for a placement release.
 */
final class PeerAfterHold
{
    /** Default incoming after-hold byte limit; the per-node ceiling comes from CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES. */
    public const int LIMIT_BYTES = 64 * 1024 * 1024;
    /** Transport frame count ceiling reused for unnumbered Maintenance continuations. */
    public const int FRAME_LIMIT = 8192;
    private const int GROUP_LIMIT_PER_FRAME = 256;
    private const int GROUP_REFERENCE_LIMIT = 16_384;
    private const int GROUP_KEY_LIMIT_BYTES = 8 * 1024 * 1024;

    /** @var array<int, PeerAfterHoldFrame> The sole owner of each held frame */
    private array $held = [];
    /** @var array<string, array<int, true>> Held browser subscribes by original attempt id */
    private array $groupAdmissions = [];
    /** @var array<int, int> Number of groups in which the held frame still has a predecessor */
    private array $blockedGroups = [];
    /** @var array<string, SignalHoldIndex> Admission order of each group */
    private array $groups = [];
    /** @var array<string, int> Held publications naming each hosted agent key among their charged groups */
    private array $hostedAgentReferences = [];
    private readonly SignalHoldIndex $admissions;
    private readonly SignalHoldIndex $heads;
    private int $lastAdmission = 0;
    private int $bytes = 0;
    private int $groupReferences = 0;
    private int $groupKeyBytes = 0;
    private bool $scheduled = false;
    private bool $closed = false;

    /**
     * @param PeerCleanup $work Shared bounded peer work of the receiving master
     * @param PeerSignalDeadlines $deadlines Existing clock and nearest request deadline
     * @param Closure(): void $endOnOverflow Ends the exact generation with its local overflow cause
     * @param int $completedThrough Incoming RT prefix at creation
     * @param int $limitBytes Maximum combined original line bytes
     */
    public function __construct(
        private readonly PeerCleanup $work,
        private readonly PeerSignalDeadlines $deadlines,
        private readonly Closure $endOnOverflow,
        private int $completedThrough,
        private readonly int $limitBytes = self::LIMIT_BYTES,
    ) {
        $this->admissions = new SignalHoldIndex();
        $this->heads = new SignalHoldIndex();
    }

    /**
     * @param PeerAfterHoldFrame $frame Validated frame after any numbered deduplication
     * @param ?Closure(): void $accepted Publishes the receipt once queued or ready for the handler
     * @throws Throwable If immediate dispatch or the session end raises
     */
    public function accept(PeerAfterHoldFrame $frame, ?Closure $accepted = null): void
    {
        if ($this->closed) {
            return;
        }
        $deadline = $frame->reply?->deadlineAtMs;
        if ($deadline !== null && $this->deadlines->isDue($deadline)) {
            $accepted?->__invoke();
            $frame->reply->expireBeforeHandler();
            return;
        }
        $id = null;
        $woken = false;
        $waiting = false;
        if (!$this->mustHold($frame)) {
            $waiting = $frame->awaitCapacity?->__invoke(function () use (&$id, &$woken): void {
                $woken = true;
                if ($id !== null) {
                    $this->wakeHead($id);
                }
            }) === true;
            if ($this->closed) {
                return;
            }
            if (!$waiting) {
                $accepted?->__invoke();
                ($frame->dispatch)($frame->reply);
                return;
            }
        }

        $references = count($frame->groups);
        if ($frame->bytes > $this->limitBytes - $this->bytes || count($this->held) >= self::FRAME_LIMIT
            || $references > self::GROUP_LIMIT_PER_FRAME || $references > self::GROUP_REFERENCE_LIMIT - $this->groupReferences) {
            $this->overflow();
            return;
        }
        $keyBytes = 0;
        foreach ($frame->groups as $key => $_) {
            $keyBytes += strlen((string) $key);
        }
        if ($keyBytes > self::GROUP_KEY_LIMIT_BYTES - $this->groupKeyBytes) {
            $this->overflow();
            return;
        }

        $id = ++$this->lastAdmission;
        $this->held[$id] = $frame;
        if ($frame->groupSource !== null) {
            $this->groupAdmissions[$frame->groupSource->attemptId][$id] = true;
        }
        $this->admissions->add($id);
        $this->bytes += $frame->bytes;
        $this->groupReferences += $references;
        $this->groupKeyBytes += $keyBytes;
        $blocked = 0;
        foreach ($frame->groups as $key => $_) {
            $group = $this->groups[$key] ??= new SignalHoldIndex();
            if (!$group->isEmpty()) {
                ++$blocked;
            }
            $group->add($id);
            if (isset($frame->hostedAgentGroups[$key])) {
                $this->hostedAgentReferences[$key] = ($this->hostedAgentReferences[$key] ?? 0) + 1;
            }
        }
        $this->blockedGroups[$id] = $blocked;
        if ($blocked === 0 && (!$waiting || $woken)) {
            $this->heads->add($id, $frame->after ?? 0);
        }
        if ($deadline !== null) {
            $queue = WeakReference::create($this);
            $frame->reply->holdBeforeHandler($this->deadlines, $deadline, static function (PeerRequestReply $reply) use ($queue, $id): void {
                $hold = $queue->get();
                if ($hold === null || $hold->closed) {
                    $reply->discardBeforeHandler();
                } else {
                    $hold->withdraw($id);
                }
            });
        }
        $accepted?->__invoke();
        $this->scheduleRelease();
    }

    /** @param int $through Newly closed prefix, including applied, refused and skipped RT operations */
    public function advanceThrough(int $through): void
    {
        $this->completedThrough = $through;
        $this->scheduleRelease();
    }

    /**
     * @param string $key Receive order key
     * @return bool Whether an admitted frame of the group is waiting for dispatch
     */
    public function holdsGroup(string $key): bool
    {
        return isset($this->groups[$key]);
    }

    /** @return array<string, true> Agent keys named by publications awaiting dispatch */
    public function heldHostedAgentGroups(): array
    {
        return $this->closed ? [] : array_fill_keys(array_keys($this->hostedAgentReferences), true);
    }

    /**
     * @param string $acceptKey Original socket named by the cancellation on this session
     * @param int $generation Original membership generation
     * @param string $attemptId Admission id assigned by that socket master
     * @return ConnectionOrderResult Whether a held subscribe took this cancellation
     */
    public function cancelGroupAdmission(string $acceptKey, int $generation, string $attemptId): ConnectionOrderResult
    {
        if ($this->closed) {
            return ConnectionOrderResult::Stale;
        }
        $result = ConnectionOrderResult::Stale;
        foreach ($this->groupAdmissions[$attemptId] ?? [] as $id => $_) {
            $source = $this->held[$id]->groupSource;
            if ($source->acceptKey === $acceptKey && $source->generation === $generation && !$source->canceled) {
                // Keep the frame's turn and charge until the ordinary RT release.
                $source->canceled = true;
                $result = ConnectionOrderResult::Applied;
            }
        }
        return $result;
    }

    /** Revoke dispatch immediately and surrender the physical entries to the master's cleanup budget. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if (!$this->admissions->isEmpty()) {
            $this->work->discard($this->discardOne(...));
        }
    }

    /**
     * Stop admitting frames before reporting the end of the exact generation.
     *
     * @throws Throwable If the session end raises
     */
    private function overflow(): void
    {
        $this->close();
        ($this->endOnOverflow)();
    }

    /**
     * @param PeerAfterHoldFrame $frame Frame with keys established by the receiving transport
     * @return bool Whether the RT prefix or a group predecessor prevents immediate dispatch
     */
    private function mustHold(PeerAfterHoldFrame $frame): bool
    {
        if ($frame->after !== null && $frame->after > $this->completedThrough) {
            return true;
        }
        foreach ($frame->groups as $key => $_) {
            if (isset($this->groups[$key])) {
                return $frame->isPlacementRelease === null || isset($this->groups[PeerTopicName::Membership->orderKey()])
                    || !($frame->isPlacementRelease)();
            }
        }
        return false;
    }

    /** At most one ticket owns release work for this session. */
    private function scheduleRelease(): void
    {
        if (!$this->scheduled && $this->readyId() !== null) {
            $this->scheduled = true;
            $this->work->schedule($this->releaseOne(...));
        }
    }

    /** @param int $id Exact admission whose local capacity became ready */
    private function wakeHead(int $id): void
    {
        if (!$this->closed && isset($this->held[$id]) && $this->blockedGroups[$id] === 0) {
            $this->heads->add($id, $this->held[$id]->after ?? 0);
            $this->scheduleRelease();
        }
    }

    /** @return ?int First ready group head, absent if the queue must wait */
    private function readyId(): ?int
    {
        if ($this->closed) {
            return null;
        }
        // The preceding membership handler may have just applied the version that makes this release eligible.
        $membership = ($this->groups[PeerTopicName::Membership->orderKey()] ?? null)?->successor(null);
        if ($membership !== null && $this->blockedGroups[$membership] === 1) {
            $frame = $this->held[$membership];
            if (($frame->after === null || $frame->after <= $this->completedThrough) && $frame->isPlacementRelease?->__invoke() === true) {
                return $membership;
            }
        }
        $mark = $this->heads->minimumPosition();
        if ($mark === null || $mark > $this->completedThrough) {
            return null;
        }
        return $this->heads->candidates(tail: $this->completedThrough)->current();
    }

    /** @param int $id Held request withdrawn by its existing deadline owner */
    private function withdraw(int $id): void
    {
        if (isset($this->held[$id])) {
            $this->take($id);
            $this->scheduleRelease();
        }
    }

    /**
     * @return bool Whether another frame is ready for the master to release
     * @throws Throwable If the released frame's dispatch raises
     */
    private function releaseOne(): bool
    {
        $id = $this->readyId();
        if ($id === null) {
            $this->scheduled = false;
            return false;
        }
        try {
            $pending = $this->held[$id];
            if ($pending->awaitCapacity !== null) {
                // Remove readiness before requesting the wake, including a wake delivered on this stack.
                $this->heads->remove($id);
            }
            $waiting = $pending->awaitCapacity?->__invoke(fn () => $this->wakeHead($id)) === true;
            if (!$waiting && !$this->closed && !$pending->reply?->withdrawSignalIfDue()) {
                $frame = $this->take($id);
                $frame->reply?->finishSignalWait();
                if (!$this->closed) {
                    ($frame->dispatch)($frame->reply);
                }
            }
        } catch (Throwable $failure) {
            $this->scheduled = false;
            $this->wakeHead($id);
            $this->scheduleRelease();
            throw $failure;
        }
        $this->scheduled = $this->readyId() !== null;
        return $this->scheduled;
    }

    /** @return bool Whether another surrendered entry remains to be freed */
    private function discardOne(): bool
    {
        $id = $this->admissions->successor(null);
        if ($id === null) {
            return false;
        }
        $this->take($id)->reply?->discardBeforeHandler();
        return !$this->admissions->isEmpty();
    }

    /**
     * @param int $id Entry leaving the hold once by dispatch, withdrawal or close
     * @return PeerAfterHoldFrame Removed entry
     */
    private function take(int $id): PeerAfterHoldFrame
    {
        $frame = $this->held[$id];
        if ($this->blockedGroups[$id] === 0) {
            $this->heads->remove($id);
        }
        unset($this->held[$id], $this->blockedGroups[$id]);
        $this->admissions->remove($id);
        if ($frame->groupSource !== null) {
            $attemptId = $frame->groupSource->attemptId;
            unset($this->groupAdmissions[$attemptId][$id]);
            if ($this->groupAdmissions[$attemptId] === []) {
                unset($this->groupAdmissions[$attemptId]);
            }
        }
        $this->bytes -= $frame->bytes;
        $this->groupReferences -= count($frame->groups);
        foreach ($frame->groups as $key => $_) {
            $this->groupKeyBytes -= strlen((string) $key);
            if (isset($frame->hostedAgentGroups[$key]) && --$this->hostedAgentReferences[$key] === 0) {
                unset($this->hostedAgentReferences[$key]);
            }
            $group = $this->groups[$key];
            $head = $group->successor(null);
            $group->remove($id);
            if ($group->isEmpty()) {
                unset($this->groups[$key]);
            } elseif (!$this->closed && $head === $id) {
                $next = $group->successor(null);
                if (--$this->blockedGroups[$next] === 0) {
                    $this->heads->add($next, $this->held[$next]->after ?? 0);
                }
            }
        }
        return $frame;
    }
}
