<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;

/** Joins an accepted release to the originating worker's observation of its freeze. */
final class ProtectedModeReleaseConfirmation
{
    public readonly ?string $freezeId;
    public readonly ?string $freezeAttemptId;

    private readonly ?int $startedAt;
    private readonly ?string $operation;
    private readonly ?string $initiatorType;
    private readonly ?int $initiatorIndex;
    private bool $superseded = false;
    private bool $accepted = false;

    /** @param ProtectedModeRuntime $freeze Occupied local row before the release is queued */
    public function __construct(ProtectedModeRuntime $freeze)
    {
        $this->freezeId = $freeze->freezeId;
        $this->freezeAttemptId = $freeze->freezeAttemptId;
        $this->startedAt = $freeze->startedAt;
        $this->operation = $freeze->operation;
        $this->initiatorType = $freeze->initiatorAgentType;
        $this->initiatorIndex = $freeze->initiatorAgentIndex;
    }

    /** Records the successful outcome of this release. */
    public function accept(): void
    {
        $this->accepted = true;
    }

    /** @param ?ProtectedModeRuntime $row Current local row */
    public function observe(?ProtectedModeRuntime $row): void
    {
        // Even while authority is unconfirmed, a different occupied row has already
        // replaced the original locally. Its later removal cannot prove this opening.
        if ($row === null || $row->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
            return;
        }

        $this->superseded = $this->superseded || $row->freezeId !== $this->freezeId
            || $row->freezeAttemptId !== $this->freezeAttemptId
            || ($this->freezeId === null && $this->freezeAttemptId === null
                && ($row->operation !== $this->operation || $row->startedAt !== $this->startedAt
                    || $row->initiatorAgentType !== $this->initiatorType || $row->initiatorAgentIndex !== $this->initiatorIndex));
    }

    /**
     * @param ?ProtectedModeRuntime $row Current local row
     * @return bool Whether the accepted release has opened this worker's original freeze
     */
    public function confirmsOpening(?ProtectedModeRuntime $row): bool
    {
        return $this->accepted && !$this->superseded
            && $row?->phase === StateProtectedModeRuntime::PHASE_INACTIVE
            && RtStaleness::staleSince(StateProtectedModeRuntime::RT_ITEM, $row->getId()) === null;
    }
}
