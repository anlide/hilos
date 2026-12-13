<?php

declare(strict_types=1);

namespace Hilos\Testing\TimeLimit;

use PHPUnit\Event\TestRunner\ChildProcessFinished;
use PHPUnit\Event\TestRunner\ChildProcessFinishedSubscriber as PHPUnitChildProcessFinishedSubscriber;

final class ChildProcessFinishedSubscriber implements PHPUnitChildProcessFinishedSubscriber
{
    /** @param TestTimeLimit $timeLimit Alarm shared by the execution subscribers */
    public function __construct(private readonly TestTimeLimit $timeLimit)
    {
    }

    /**
     * Resumes after result processing and event replay in PHPUnit 11.5.57 src/Util/PHP/JobRunner.php:55–75,143–177.
     *
     * @param ChildProcessFinished $event Isolated process lifecycle event
     */
    public function notify(ChildProcessFinished $event): void
    {
        $this->timeLimit->resumeAfterChild();
    }
}
