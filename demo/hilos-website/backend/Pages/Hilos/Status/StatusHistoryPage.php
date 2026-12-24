<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Status;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Status\AbstractHilosStatusHistoryPage;

/** Binds the framework Status history page to the website index agent. */
final class StatusHistoryPage extends AbstractHilosStatusHistoryPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
