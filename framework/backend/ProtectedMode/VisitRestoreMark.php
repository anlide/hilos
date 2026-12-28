<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Cluster\Peer\Topic\FreezeScannedText;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime as ProtectedModeView;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Utils\Logger;
use LogicException;

/** A node owes a check even when it cannot identify the round. Absence of the mark means no restore. */
final readonly class VisitRestoreMark
{
    /** @param ?VisitRestore $round Exact coordinates, or null to keep visits waiting for a known replacement */
    public function __construct(public ?VisitRestore $round)
    {
    }

    /**
     * @param ProtectedModeQuiesceData $next Incoming full freeze
     * @return bool Whether a new generation could carry forward this node's visit check
     */
    public static function needsContinuityProof(ProtectedModeQuiesceData $next): bool
    {
        return $next->freezeAttemptId === null && $next->operation === BackupAgent::RESTORE_OPERATION
            && $next->initiatorAgentType === BackupAgent::AGENT_TYPE && $next->initiatorAgentIndex === null
            && Hilos::hasFeature(HilosFeature::ANALYTICS);
    }

    /**
     * The old phase still stands here. A local close identifies the window directly.
     * A follower may have missed an import even while its own window stayed open.
     *
     * @param ?self $last Last check on this node, even after installation
     * @param ProtectedModeView $before Original row for the transition
     * @param ProtectedModeQuiesceData $next Incoming full descriptor
     * @param ?LocalFreezeState $import Catch-up decision, absent for a locally issued round
     * @return ?self Check to install once the RT transition succeeds
     */
    public static function forTransition(
        ?self $last, ProtectedModeView $before, ProtectedModeQuiesceData $next, ?LocalFreezeState $import,
    ): ?self {
        if (!Hilos::hasFeature(HilosFeature::ANALYTICS) || $next->operation !== BackupAgent::RESTORE_OPERATION) {
            return $last;
        }
        if ($next->initiatorAgentType !== BackupAgent::AGENT_TYPE || $next->initiatorAgentIndex !== null) {
            return new self(null);
        }
        if (self::retainsCheck($last, $before, $next->freezeAttemptId, $before->freezeId === $next->freezeId, $import)) {
            return $last;
        }
        return self::forNode($next->freezeAttemptId, $next->freezeId);
    }

    /**
     * @param ?self $last Check observed before the first portion
     * @param ProtectedModeRuntime $before Owner of this exact draft
     * @param ProtectedModeRuntime $next Candidate phase with segmented fields
     * @param ?LocalFreezeState $import Catch-up decision, absent for a local transition
     * @return Generator<int, int, mixed, ?self> Check to encode, paying for a new generation in portions
     */
    public static function prepare(
        ?self $last, ProtectedModeRuntime $before, ProtectedModeRuntime $next, ?LocalFreezeState $import,
    ): Generator {
        if (!Hilos::hasFeature(HilosFeature::ANALYTICS) || $next->entryMode !== ProtectedModeRuntime::ENTRY_MODE_FREEZE
            || $next->operationValue()?->shortText(strlen(BackupAgent::RESTORE_OPERATION)) !== BackupAgent::RESTORE_OPERATION) {
            return $last;
        }
        if ($next->watchdogInitiatorValues()[0]?->shortText(strlen(BackupAgent::AGENT_TYPE)) !== BackupAgent::AGENT_TYPE
            || $next->initiatorAgentIndex !== null) {
            return new self(null);
        }
        $generation = $next->generationValue();
        $installed = $before->generationValue();
        $same = $generation?->rootIdentity() === $installed?->rootIdentity();
        $attempt = $next->freezeAttemptId;
        if (self::retainsCheck($last, $before, $attempt, $same, $import)) {
            return $last;
        }
        try {
            $id = $generation === null ? null : yield from WorkerCircleWork::paidRtSteps(FreezeScannedText::readRow($generation->reader()));
            // A reinstalled descriptor can have fresh pages for the same opaque generation.
            if (!$same && $installed !== null && $id !== null && self::retainsCheck($last, $before, $attempt, true, $import)
                && (yield from WorkerCircleWork::paidRtSteps(FreezeScannedText::matchesRow($installed->reader(), $id)))) {
                return $last;
            }
        } catch (InvalidFormatException | LogicException $failure) {
            Logger::warning("Visit restore generation unavailable: {$failure->getMessage()}");
            return new self(null);
        }
        return self::forNode($attempt, $id);
    }

    /**
     * @param ?string $attempt Attempt recorded by Backup
     * @param ?string $generation Exact generation, absent off cluster
     * @return self Check required by the local topology
     */
    public static function forNode(?string $attempt, ?string $generation): self
    {
        try {
            if ($attempt !== null && Hilos::$cluster?->isEnabled() === ($generation !== null)) {
                return new self(new VisitRestore($attempt, $generation));
            }
        } catch (InvalidFormatException | EnvException $failure) {
            Logger::warning("Visit restore unavailable: {$failure->getMessage()}");
        }

        return new self(null);
    }

    /**
     * @param ProtectedModeRuntime $row Validated v2 descriptor
     * @param bool $present Whether the file carries a separate mark, including an unreadable one
     * @param mixed $value Additional file field
     * @return ?self Check for the first dispatch after restart
     */
    public static function fromFile(ProtectedModeRuntime $row, bool $present, mixed $value): ?self
    {
        $mark = null;
        if ($present) {
            if (!is_array($value)) {
                return new self(null);
            }
            try {
                $round = VisitRestore::fromArray($value);
            } catch (InvalidFormatException) {
                return new self(null);
            }
            $mark = self::forNode($round->freezeAttemptId, $round->freezeId);
        }
        if ($row->phase === ProtectedModeRuntime::PHASE_INACTIVE) {
            return $mark;
        }
        if ($row->operation !== BackupAgent::RESTORE_OPERATION) {
            return $row->operation === null && $row->initiatorAgentType === BackupAgent::AGENT_TYPE ? new self(null) : $mark;
        }
        if ($row->entryMode !== ProtectedModeRuntime::ENTRY_MODE_FREEZE
            || $row->initiatorAgentType !== BackupAgent::AGENT_TYPE || $row->initiatorAgentIndex !== null) {
            return new self(null);
        }
        if ($row->freezeAttemptId === null) {
            // Closing a window changes the barrier and leaves the original attempt only in the file header.
            return $mark ?? new self(null);
        }
        $occupied = self::forNode($row->freezeAttemptId, $row->freezeId);
        if ($present && !$occupied->round?->equals($mark?->round)) {
            return new self(null);
        }
        return $occupied;
    }

    /**
     * @param ?self $last Last restore observed on this node
     * @param ProtectedModeRuntime|ProtectedModeView $before Original installed row
     * @param ?string $attempt Attempt on the incoming restore
     * @param bool $sameGeneration Whether this transition retains the installed barrier
     * @param ?LocalFreezeState $import Catch-up decision, absent for a local transition
     * @return bool Whether a phase change or operator close preserves the prior installation status
     */
    private static function retainsCheck(
        ?self $last, ProtectedModeRuntime|ProtectedModeView $before, ?string $attempt, bool $sameGeneration, ?LocalFreezeState $import,
    ): bool {
        if ($last === null || $before->phase === ProtectedModeRuntime::PHASE_INACTIVE
            || $before->entryMode !== ProtectedModeRuntime::ENTRY_MODE_FREEZE
            || $before->operationValue()?->shortText(strlen(BackupAgent::RESTORE_OPERATION)) !== BackupAgent::RESTORE_OPERATION
            || $before->watchdogInitiatorValues()[0]?->shortText(strlen(BackupAgent::AGENT_TYPE)) !== BackupAgent::AGENT_TYPE
            || $before->initiatorAgentIndex !== null) {
            return false;
        }
        if ($sameGeneration && $attempt === $before->freezeAttemptId) {
            return true;
        }
        return $attempt === null && ($import?->continuesRestore ?? $before->phase === ProtectedModeRuntime::PHASE_VERIFYING);
    }
}
