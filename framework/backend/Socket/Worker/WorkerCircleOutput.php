<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker;

use Hilos\Cluster\Peer\Topic\FreezeJsonWriter;
use Hilos\Cluster\Peer\Topic\FreezePartData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeCircleDTO;
use JsonException;

/** Captures the original photograph at its one position in the worker's writer. */
final class WorkerCircleOutput
{
    private readonly FreezeJsonWriter $writer;
    private int $part = 0;
    public readonly int $deadlineAtMs;

    /**
     * @param int $requestId Number reserved on the exact IPC
     * @param ProtectedModeCircleSignalData $photo Photograph already taken on this worker
     * @throws InvalidArgumentException Never: the part capacity is positive
     */
    public function __construct(public readonly int $requestId, ProtectedModeCircleSignalData $photo)
    {
        $this->deadlineAtMs = $photo->deadlineAtMs;
        $this->writer = new FreezeJsonWriter($photo->toArray(), FreezePartData::MAX_BYTES);
    }

    /**
     * @param RtWorkBudget $budget Worker preparation allowance
     * @return ?WorkerProtectedModeCircleDTO First prepared part, or null until more work can run
     * @throws InvalidArgumentException Never: the code requests nonnegative work
     * @throws InvalidFormatException Never: locally numbered parts satisfy their envelope
     * @throws JsonException When the photograph cannot be encoded
     */
    public function advance(RtWorkBudget $budget): ?WorkerProtectedModeCircleDTO
    {
        do {
            $spent = $budget->usedSteps();
            $bytes = $this->writer->advance($budget);
            if ($bytes !== null) {
                return new WorkerProtectedModeCircleDTO(
                    $this->requestId, $this->deadlineAtMs, $this->part++, $this->isFinished(), base64_encode($bytes),
                );
            }
        } while ($budget->usedSteps() !== $spent && !$this->isFinished());

        return null;
    }

    /** @return bool Whether all parts were handed to the exact writer */
    public function isFinished(): bool
    {
        return $this->writer->isFinished();
    }
}
