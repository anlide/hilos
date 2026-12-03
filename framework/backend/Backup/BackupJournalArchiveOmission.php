<?php

declare(strict_types=1);

namespace Hilos\Backup;

/**
 * Why a copy did not take the file of an archived journal batch (HIL-2393).
 *
 * Stored by its value in {@see BackupJournalArchiveMetaBatch}; the set is closed.
 */
enum BackupJournalArchiveOmission: string
{
    /** The file of the version the SQL names is not in the archive. */
    case Missing = 'missing';

    /** The file is there, but its bytes do not match the digest the SQL names for that version. */
    case Damaged = 'damaged';
}
