<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

/**
 * The answer of a batch state change that did not start because another process holds the archive boundary.
 *
 * Not a failure and not a verdict on the month: nothing was read or written, and the month keeps
 * whatever state it had. The holder today is a full backup taking the journal's SQL; it lets go
 * once that SQL and the batch list are fixed. The month is not counted as failed, and whoever
 * wants the change asks for it again later: a backup waiting on the archive asks its owner again.
 * A month in transfer that a recovery finds behind the boundary stays so until the next recovery:
 * at the owner's next start, on the first tick of a later nightly pass, or for a full backup's
 * prepare request. A month the nightly pass chose itself is tried again by the next night.
 * See {@see ChangeLogArchiveBoundary}.
 */
enum ChangeLogArchiveBusy
{
    /** Another process holds the boundary; the change did not start. */
    case BoundaryHeld;
}
