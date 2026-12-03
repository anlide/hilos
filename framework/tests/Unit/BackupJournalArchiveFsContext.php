<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;

/**
 * File-system context registering only the journal's archive directory, with its production cluster scope.
 *
 * For the backup cases that place a full copy's archive files from a temporary archive.
 */
final class BackupJournalArchiveFsContext extends FsContext
{
    /** @param string $archive Temporary archive directory */
    public function __construct(private readonly string $archive)
    {
    }

    /** Registers the archive directory with its production cluster scope. */
    public function configure(): void
    {
        $this->registerDirectory(self::CHANGE_LOG_ARCHIVE, $this->archive, DirectoryScope::CLUSTER);
    }
}
