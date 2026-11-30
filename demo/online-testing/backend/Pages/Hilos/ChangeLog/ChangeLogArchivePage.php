<?php

declare(strict_types=1);

namespace Demo\OnlineTesting\Pages\Hilos\ChangeLog;

use Demo\OnlineTesting\Constants\AgentType;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogArchivePage;

/**
 * ChangeLogArchivePage - Hilos change log archive for the online-testing demo.
 */
final class ChangeLogArchivePage extends AbstractHilosChangeLogArchivePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_CHANGE_LOG;
}
