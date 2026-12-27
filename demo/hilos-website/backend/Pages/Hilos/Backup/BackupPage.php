<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Backup;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Backup\AbstractHilosBackupPage;

/** The Backups page served by the website's Hilos index agent. */
final class BackupPage extends AbstractHilosBackupPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
