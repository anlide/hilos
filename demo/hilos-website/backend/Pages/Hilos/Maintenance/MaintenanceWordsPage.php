<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Maintenance;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Maintenance\AbstractHilosMaintenanceWordsPage;

/** Binds the framework Maintenance Words page to the website index agent. */
final class MaintenanceWordsPage extends AbstractHilosMaintenanceWordsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
