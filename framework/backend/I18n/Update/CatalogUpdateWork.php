<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

use Hilos\HilosException;

/**
 * The work of one update attempt, cut into short steps.
 *
 * One object serves one attempt. It is handed over not started: whatever it opens, it opens
 * inside a step, and holds until close(). {@see I18nCatalogUpdateAgent} owns the attempt and
 * drives the work from its tick.
 *
 * SCAFFOLD: no production implementation yet — the outside sources bring it (HIL-2962).
 */
interface CatalogUpdateWork
{
    /**
     * Does one short step, under 0.1 s, and returns.
     *
     * A step never waits: no sleep, no loop until an answer comes, no blocking call. When the
     * answer is not there yet, it returns Pending at once and looks again on the next call.
     * After Succeeded, Failed or an exception the agent makes no further call.
     *
     * @param CatalogUpdateRun $run Attempt this work serves, the same one on every call
     * @return CatalogUpdateStep Whether the work goes on, and how it ended if it does not
     * @throws HilosException When the step breaks, which ends the attempt as not succeeded
     */
    public function advance(CatalogUpdateRun $run): CatalogUpdateStep;

    /**
     * Remains readable after a step throws, until the work is released.
     *
     * @return CatalogSourceVersions Releases identified by the steps so far
     * @throws HilosException When the known releases cannot be read, which ends the attempt
     */
    public function sourceVersions(): CatalogSourceVersions;

    /**
     * Releases everything the work holds, whether or not it finished or took a single step.
     *
     * The agent calls it exactly once per attempt: after Succeeded or Failed, after an exception
     * of a step, and when the attempt is stopped halfway. It is as short as a step.
     *
     * @throws HilosException When a resource cannot be released
     */
    public function close(): void;
}
