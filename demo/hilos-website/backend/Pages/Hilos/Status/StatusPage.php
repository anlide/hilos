<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Status;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Status\AbstractHilosStatusPage;

/** Binds the framework Status overview to the website index agent. */
final class StatusPage extends AbstractHilosStatusPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
