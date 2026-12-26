<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Maintenance;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Maintenance\AbstractHilosMaintenancePage;

/** Binds the framework Maintenance overview to the website index agent. */
final class MaintenancePage extends AbstractHilosMaintenancePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
