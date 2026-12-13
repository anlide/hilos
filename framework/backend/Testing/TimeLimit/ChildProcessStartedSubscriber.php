<?php

declare(strict_types=1);

namespace Hilos\Testing\TimeLimit;

use PHPUnit\Event\TestRunner\ChildProcessStarted;
use PHPUnit\Event\TestRunner\ChildProcessStartedSubscriber as PHPUnitChildProcessStartedSubscriber;

final class ChildProcessStartedSubscriber implements PHPUnitChildProcessStartedSubscriber
{
    /** @param TestTimeLimit $timeLimit Alarm shared by the execution subscribers */
    public function __construct(private readonly TestTimeLimit $timeLimit)
    {
    }

    /**
     * Pauses the parent alarm before PHPUnit reads the child process streams.
     *
     * @param ChildProcessStarted $event Isolated process lifecycle event
     */
    public function notify(ChildProcessStarted $event): void
    {
        $this->timeLimit->pauseForChild();
    }
}
