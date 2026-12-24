<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Status;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Status\AbstractHilosStatusWorksPage;

/** Binds the framework Status works page to the website index agent. */
final class StatusWorksPage extends AbstractHilosStatusWorksPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
