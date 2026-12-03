<?php

declare(strict_types=1);

namespace Hilos\Backup;

/**
 * Where a copy keeps the data of one journal archive batch it lists (HIL-2393).
 *
 * Stored by its value in {@see BackupJournalArchiveMetaBatch}; the set is closed.
 */
enum BackupJournalArchiveFileStatus: string
{
    /** An archived batch whose file the copy carries, in the exact version its SQL names. */
    case Included = 'included';

    /** An archived batch whose file the copy could not take; the omission names why. */
    case NotTaken = 'not_taken';

    /** A returned batch: its rows and their protection are in the journal's SQL, there is no file to take. */
    case InSql = 'in_sql';
}
