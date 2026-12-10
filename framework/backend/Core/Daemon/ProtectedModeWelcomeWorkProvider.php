<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Socket\Worker\WorkerCircleWork;

/** Supplies the master dispatch allowance for a native protected-mode upgrade. */
interface ProtectedModeWelcomeWorkProvider extends ProtectedModeAdmissionRecorder
{
    /** @return ?WorkerCircleWork Shared work owner for the first browser frame */
    public function protectedModeWelcomeWork(): ?WorkerCircleWork;
}
