<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Status;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Status\AbstractHilosStatusComponentsPage;

/** Binds the framework Status components page to the website index agent. */
final class StatusComponentsPage extends AbstractHilosStatusComponentsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
