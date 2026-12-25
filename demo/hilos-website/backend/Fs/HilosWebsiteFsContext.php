<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Fs;

use Demo\HilosWebsite\Hilos;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;

/** Shared account exports, public Status files and the change log archive, plus the node-local analytics journal. */
final class HilosWebsiteFsContext extends FsContext
{
    /** Registers shared account exports, Status files and the change log archive, and node-local analytics journal storage. */
    public function configure(): void
    {
        $this->registerDirectory(
            FsContext::ANALYTICS_JOURNAL,
            dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/analytics_journal',
            DirectoryScope::NODE,
        );
        $this->registerDirectory(
            FsContext::DATA_EXPORT,
            dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/data_export',
            DirectoryScope::CLUSTER,
        );
        $this->registerDirectory(
            FsContext::STATUS,
            dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/status',
            DirectoryScope::CLUSTER,
        );
        $this->registerDirectory(
            FsContext::CHANGE_LOG_ARCHIVE,
            dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/change_log_archive',
            DirectoryScope::CLUSTER,
        );
    }
}
