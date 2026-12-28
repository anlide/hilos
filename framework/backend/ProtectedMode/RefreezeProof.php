<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

/** Both continuations can reuse a completed physical stop. Only the last proves an adjacent release. */
enum RefreezeProof
{
    case Unrelated;
    case SameOperation;
    case ReleasedPredecessor;
}
