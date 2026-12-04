<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\Fs\FsDirectory;

/** The archive reconciliation fixed under the boundary before the first database write. */
final readonly class BackupJournalArchiveRestorePlan
{
    /**
     * @param FsDirectory $archive Target archive directory
     * @param string $sourceDirectory Directory of unpacked batch files in the copy
     * @param list<BackupJournalArchiveMetaBatch> $batches Expected restored journal rows
     * @param array<string, BackupJournalArchiveMetaBatch> $place Included batches to place, keyed by filename
     * @param list<string> $setAside Top-level entries to move into superseded
     * @param list<string> $parts Temporary files to delete
     * @param int $kept Number of already matching files
     */
    public function __construct(
        public FsDirectory $archive,
        public string $sourceDirectory,
        public array $batches,
        public array $place,
        public array $setAside,
        public array $parts,
        public int $kept,
    ) {
    }
}
