<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Hilos\Fs\Context\FsContext;
use Hilos\Fs\Exception\DirectoryCreateException;
use Hilos\Fs\Exception\DirectoryNotFoundException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsPath;
use Hilos\Hilos;

/**
 * The one cross-process boundary that every change of an archive batch's state passes.
 *
 * The archive owner holds it for a whole transfer, a whole return and a protection change, from
 * its first state read to its last state write. A full backup holds it while it reads the batch
 * list and dumps the journal's SQL. Holding it is exclusive for every holder on every node, so a
 * holder never sees a live `transferring` or `returning` batch: a transitional state found under
 * the boundary was left by a process that died.
 *
 * It is an advisory lock on a permanent service file in the cluster archive directory, held by a
 * private descriptor: released when the work ends on every outcome, and by the kernel when the
 * holding process dies. Every node and every CLI must therefore see that directory on one volume
 * that gives `flock` between them (docs/agents/architecture/filesystem.md, "One Disk In This Version").
 * The file name is not a contract: only this class names it.
 *
 * Static because the boundary has no state of its own: it is addressed by the archive directory.
 */
final class ChangeLogArchiveBoundary
{
    /** Service file in the archive directory; the leading dot keeps it apart from the `YYYY-MM.vN.jsonl.gz` batch files. */
    private const string FILE_NAME = '.hilos-change-log-archive.lock';

    /**
     * Run the work inside the boundary when no other process holds it; never wait.
     *
     * One attempt: an agent may not pause its worker for a holder, so a held boundary is answered
     * at once and the work does not start. A process that may wait - a CLI - repeats the attempt
     * itself until its own deadline. The work's return value and exceptions pass through, and the
     * boundary is let go on every outcome.
     *
     * @template T
     *
     * @param callable(): T $work Work performed while the boundary is held
     * @return T|ChangeLogArchiveBusy Whatever the work returned, or {@see ChangeLogArchiveBusy::BoundaryHeld} when it did not start
     *
     * @throws DirectoryNotFoundException When the archive directory is not configured
     * @throws DirectoryCreateException When the archive directory cannot be created
     * @throws FileWriteException When the service file cannot be opened, locked or closed
     */
    public static function tryHold(callable $work): mixed
    {
        $archive = Hilos::$fs?->getDirectory(FsContext::CHANGE_LOG_ARCHIVE)
            ?? throw new DirectoryNotFoundException('Change log archive directory is not configured');
        $archive->ensureDirectory();

        return FsPath::withExclusiveLockIfFree($archive[self::FILE_NAME]->getPath(), $work, ChangeLogArchiveBusy::BoundaryHeld);
    }
}
