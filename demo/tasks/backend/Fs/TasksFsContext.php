<?php

declare(strict_types=1);

namespace Demo\Tasks\Fs;

use Demo\Tasks\Constants\TasksEnvConstants;
use Demo\Tasks\Hilos;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;

/** Shared files, uploads, exports, public Status files and the change log archive, plus the node-local analytics journal. */
final class TasksFsContext extends FsContext
{
    /**
     * Registers shared upload, registry, export and Status storage beside the node's analytics journal.
     *
     * @throws EnvException When the published-files directory override or the IP-to-country directory override cannot be read
     */
    public function configure(): void
    {
        $filesPath = Hilos::$env[TasksEnvConstants::TASKS_FILES_PUBLISHED_DIR]->string();
        $this->setTmpPath(dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/files/tmp', DirectoryScope::CLUSTER);
        $this->registerDirectory(
            FsContext::FILES,
            $filesPath !== '' ? $filesPath : dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/files/published',
            DirectoryScope::CLUSTER,
        );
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
            FsContext::LEGAL_EXPORT,
            dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/legal_export',
            DirectoryScope::CLUSTER,
        );
        $this->registerDirectory(
            FsContext::STATUS,
            dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/status',
            DirectoryScope::CLUSTER,
        );
        $this->registerIpCountryDirectory(dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/ip_country');
        $this->registerDirectory(
            FsContext::CHANGE_LOG_ARCHIVE,
            dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/change_log_archive',
            DirectoryScope::CLUSTER,
        );
    }
}
