<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Database\DTO\ReHydrateVerdict;

/** One local application attempt, with a lifetime independent of its freeze generation. */
final class ProtectedModeCatchUpWork
{
    /** @var ?ReHydrateVerdict Local barrier result, including failure or supersession */
    public private(set) ?ReHydrateVerdict $databaseVerdict = null;

    /**
     * Records only the first result for this attempt.
     *
     * @param ReHydrateVerdict $verdict Result of the numbered local database barrier
     */
    public function recordDatabaseVerdict(ReHydrateVerdict $verdict): void
    {
        $this->databaseVerdict ??= $verdict;
    }
}
