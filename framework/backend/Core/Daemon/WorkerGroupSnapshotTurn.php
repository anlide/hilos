<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Socket\Worker\DTO\DaemonGroupAdmissionCanceledDTO;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use SplQueue;

/** Output of a direct RT cut at the position reserved on its original IPC. */
final class WorkerGroupSnapshotTurn
{
    public bool $complete = false;

    /** @var SplQueue<DaemonGroupAdmissionCanceledDTO|GroupOperationResultDTO> */
    public readonly SplQueue $outputs;

    /** Creates the empty output at the reserved position. */
    public function __construct()
    {
        $this->outputs = new SplQueue();
    }

    /** Transfers the unwritten tail to process retirement when its original IPC turn leaves. */
    public function __destruct()
    {
        RtNativeRetirement::retireQueue($this->outputs);
    }
}
