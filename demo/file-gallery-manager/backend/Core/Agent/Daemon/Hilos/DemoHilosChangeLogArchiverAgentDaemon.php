<?php

declare(strict_types=1);

namespace Demo\FileGalleryManager\Core\Agent\Daemon\Hilos;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;

/** Daemon proxy for the Change Log archive owner. */
final class DemoHilosChangeLogArchiverAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_CHANGE_LOG_ARCHIVER;

    /**
     * The archive owner runs in a dedicated worker.
     *
     * @return bool True for a monopolistic process
     */
    public function requiresMonopolisticProcess(): bool
    {
        return true;
    }
}
