<?php

declare(strict_types=1);

namespace Hilos\Testing\TimeLimit;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;

final class TestPreparationStartedSubscriber implements PreparationStartedSubscriber
{
    /**
     * @param TestTimeLimit $timeLimit Alarm shared by the execution subscribers
     * @param TestTimeLimitRegistry $registry Snapshot of the ordinary runner's per-test limits
     * @param string|null $project Composer package name, absent when there is no XML configuration
     */
    public function __construct(
        private readonly TestTimeLimit $timeLimit,
        private readonly TestTimeLimitRegistry $registry,
        private readonly ?string $project,
    ) {
    }

    /**
     * Starts a fresh limit for test preparation and its body.
     *
     * @param PreparationStarted $event Execution lifecycle event
     */
    public function notify(PreparationStarted $event): void
    {
        $testId = $event->test()->id();
        $this->timeLimit->arm($testId, $this->registry->secondsFor($this->project, $testId));
    }
}
