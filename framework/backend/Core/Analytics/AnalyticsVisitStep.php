<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/** Outcome of one synchronous call on a visit publisher. */
enum AnalyticsVisitStep
{
    /** Another portion of this pass is due. */
    case More;

    /** The switch committed. Continue with bounded retirement. */
    case Published;

    /** A later transfer requires a fresh pass from the last publication. */
    case Restart;

    /** No more work in this pass, including after an unchanged liveness check. */
    case Finished;
}
