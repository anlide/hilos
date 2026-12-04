<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\Fs\FsDirectory;

/**
 * The archive reconciliation fixed under the boundary before the first database write.
 *
 * @phpstan-type RewrittenBatch array{batch: BackupJournalArchiveMetaBatch, path: string, sha256: string, bytes: int, counts: array<string, int>}
 */
final readonly class BackupJournalArchiveRestorePlan
{
    public const string BATCH_KEY = 'batch';
    public const string PATH_KEY = 'path';

    /**
     * @param FsDirectory $archive Target archive directory
     * @param string $sourceDirectory Directory of unpacked batch files in the copy
     * @param list<BackupJournalArchiveMetaBatch> $batches Expected restored journal rows
     * @param array<string, BackupJournalArchiveMetaBatch> $place Included batches to place, keyed by filename
     * @param array<string, RewrittenBatch> $rewritten All prepared outputs, including files already matching in the archive
     * @param list<string> $setAside Top-level entries to move into superseded
     * @param list<string> $parts Temporary files to delete
     * @param int $kept Number of already matching files
     */
    public function __construct(
        public FsDirectory $archive,
        public string $sourceDirectory,
        public array $batches,
        public array $place,
        public array $rewritten,
        public array $setAside,
        public array $parts,
        public int $kept,
    ) {
    }
}
