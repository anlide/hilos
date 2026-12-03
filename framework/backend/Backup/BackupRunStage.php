<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\Backup\Agent\BackupAgent;

/**
 * One stage of a full copy the backup agent drives in two children around its own work (HIL-2393).
 *
 * A full copy of an installation with the journal places the journal's archive files between the
 * dump and the pack, and that placing is the agent's own PHP work, which does not belong in a
 * child: so {@see BackupAgent} spawns `backup:run` once per stage and places the files itself in
 * between. A `backup:run` without a stage - a run by hand, and every copy the agent takes without
 * the archive window - does the whole copy in one process. Stored by its value in
 * {@see BackupConstants::STAGE_OPTION}; the set is closed.
 */
enum BackupRunStage: string
{
    /** Dumps every connection into the attempt's work directory and leaves its dump file beside it. */
    case Dump = 'dump';

    /** Packs the work directory the agent placed the archive files into, and publishes the copy. */
    case Pack = 'pack';
}
