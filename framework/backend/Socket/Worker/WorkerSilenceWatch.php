<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker;

use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\MasterHeartbeat;

/** Monotonic deadlines and the open declaration of one registered worker connection. */
final class WorkerSilenceWatch
{
    private ?float $lastFrame = null;
    private ?WorkerBusy $busy = null;
    private ?string $lastOrder = null;
    private ?float $questionSentAt = null;
    private bool $killed = false;
    private ?float $killAt = null;
    private bool $outlivedLink = false;

    /** @param float $now First receipt of a complete frame */
    public function frameReceived(float $now): void
    {
        if ($this->killAt === null) {
            $this->busy = null;
            $this->lastOrder = null;
            $this->questionSentAt = null;
            $this->lastFrame = $now;
        }
    }

    /** @param string $type Database re-read order sent on this link */
    public function orderSent(string $type): void
    {
        if (!$this->isStopping()) {
            $this->lastOrder = $type;
        }
    }

    /** @return ?string Last database order sent since the most recent frame from this worker */
    public function lastOrder(): ?string
    {
        return $this->lastOrder;
    }

    /**
     * @param float $now Monotonic receipt time
     * @param float $seconds Silence allowance
     * @param string $agentId Agent holding the worker
     * @param string $what Description shown to operators
     * @param int $receivedAtUs Wall clock at receipt in Unix microseconds
     */
    public function declared(float $now, float $seconds, string $agentId, string $what, int $receivedAtUs): void
    {
        if ($this->killAt !== null) {
            return;
        }
        $this->frameReceived($now);
        $this->busy = new WorkerBusy($agentId, $what, $now + $seconds, $receivedAtUs, $seconds);
    }

    /** Releases the declaration at EOF. The child's escalation can outlive the socket. */
    public function closed(): void
    {
        $this->lastFrame = null;
        $this->busy = null;
        $this->lastOrder = null;
        $this->questionSentAt = null;
    }

    /**
     * @param float $now Monotonic time of this arming
     * @return ?float Next native wake, capped to a representable interval for distant declarations
     */
    public function nextWakeAt(float $now): ?float
    {
        if ($this->isStopping()) {
            return $this->killAt();
        }
        $deadline = $this->pingAt() ?? $this->staleAt();
        return $deadline === null ? null : min($deadline, $now + TimeConstants::SECONDS_PER_DAY);
    }

    /** @return ?WorkerBusy Declaration retained until the next frame */
    public function busy(): ?WorkerBusy
    {
        return $this->busy;
    }

    /** @return ?float First quiet moment at which a question is owed */
    public function pingAt(): ?float
    {
        return $this->lastFrame === null || $this->questionSentAt !== null || $this->killAt !== null
            ? null : $this->lastFrame + MasterHeartbeat::INTERVAL_SECONDS;
    }

    /** @param float $now Time of the single unanswered question on this link */
    public function pingSent(float $now): void
    {
        $this->questionSentAt = $now;
    }

    /** @return ?float Earliest time at which silence warrants replacement */
    public function staleAt(): ?float
    {
        if ($this->lastFrame === null || $this->killAt !== null) {
            return null;
        }
        return max($this->lastFrame, $this->busy?->untilMonotonic ?? $this->lastFrame) + MasterHeartbeat::STALE_SECONDS;
    }

    /** @param float $now Time the master resumed after a pause */
    public function restartSilence(float $now): void
    {
        if ($this->killAt === null) {
            $this->lastFrame = $now;
        }
    }

    /** @param float $now Time the master sent TERM to this child */
    public function beginStop(float $now): void
    {
        $this->killAt ??= $now + MasterHeartbeat::STOP_GRACE_SECONDS;
    }

    /** @param float $now Time the master sent TERM to a child whose registered link had already closed */
    public function beginStopAfterClose(float $now): void
    {
        if ($this->killAt === null) {
            $this->outlivedLink = true;
        }
        $this->beginStop($now);
    }

    /** @return bool Whether the stop was decided after the link closed rather than for silence */
    public function outlivedLink(): bool
    {
        return $this->outlivedLink;
    }

    /** @return ?float Irrevocable escalation deadline */
    public function killAt(): ?float
    {
        return $this->killed ? null : $this->killAt;
    }

    /** @return bool Whether the decision has been made, even after escalation */
    public function isStopping(): bool
    {
        return $this->killAt !== null;
    }

    /** Retires the deadline after KILL or after the condemned process has left its slot. */
    public function markKilled(): void
    {
        $this->killed = true;
    }
}
