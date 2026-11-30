<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Fs;

use Demo\BinanceBtcTracker\Hilos;
use Hilos\Environment\Exception\EnvException;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;

/** Shared account exports, public Status files and the change log archive, plus the node-local analytics journal. */
final class BinanceBtcTrackerFsContext extends FsContext
{
    /**
     * Registers shared account exports and Status files and node-local analytics journal storage.
     *
     * @throws EnvException When the IP-to-country directory override cannot be read
     */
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
        $this->registerIpCountryDirectory(dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/ip_country');
        $this->registerDirectory(
            FsContext::CHANGE_LOG_ARCHIVE,
            dirname(__DIR__, 2) . '/' . Hilos::DATA_DIR . '/change_log_archive',
            DirectoryScope::CLUSTER,
        );
    }
}
