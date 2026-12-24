<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Status;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Status\AbstractHilosStatusSubscribersPage;

/** Binds the framework Status subscribers page to the website index agent. */
final class StatusSubscribersPage extends AbstractHilosStatusSubscribersPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
