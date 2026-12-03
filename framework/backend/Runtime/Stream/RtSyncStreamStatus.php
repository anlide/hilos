<?php

declare(strict_types=1);

namespace Hilos\Runtime\Stream;

/**
 * What a receiver answers about one part or one skip of an ordinary RT stream.
 *
 * Only a non-final `Next` grants credit: one following part of the same operation. A final part
 * is answered once its operation was applied and its further delivery queued (`Applied`), or never
 * applied at all (`Refused`, `Gap`); neither of those two is ever read as success. A skip - the
 * position of an operation its sender dropped before its first part - is answered `Skipped` once
 * the receiver closed the position: there was nothing to apply, and nothing was lost on the way.
 */
enum RtSyncStreamStatus: string
{
    case Next = 'next';
    case Applied = 'applied';
    case Refused = 'refused';
    case Gap = 'gap';
    case Skipped = 'skipped';
}
