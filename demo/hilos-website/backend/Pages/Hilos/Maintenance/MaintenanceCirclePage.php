<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Maintenance;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Maintenance\AbstractHilosMaintenanceCirclePage;

/** Binds the framework Maintenance Circle page to the website index agent. */
final class MaintenanceCirclePage extends AbstractHilosMaintenanceCirclePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
