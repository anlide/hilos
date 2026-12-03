<?php

declare(strict_types=1);

namespace Hilos\Backup\Agent;

use Hilos\Backup\Agent\DTO\BackupJournalSnapshotPreparedSignalData;

/**
 * What the archive owner answered about the journal snapshot of one backup attempt.
 *
 * Carried on the wire by its value in {@see BackupJournalSnapshotPreparedSignalData}; the set is closed.
 */
enum BackupJournalSnapshotOutcome: string
{
    /** No batch is left moving to the archive or back: the journal's SQL may be taken. */
    case Ready = 'ready';

    /** A batch stays moving on a named month the recovery could not bring to a whole state. */
    case Stuck = 'stuck';
}
