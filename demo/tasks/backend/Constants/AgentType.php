<?php

declare(strict_types=1);

namespace Demo\Tasks\Constants;

use Hilos\Constants\HilosAgentType;

/**
 * AgentType - Agent type constants for the tasks demo.
 *
 * Defines agent type identifiers used in the tasks demo project.
 * Hilos-level agent types are inherited from HilosAgentType.
 */
final class AgentType
{
    /** Change Log section reader agent type. */
    public const string HILOS_CHANGE_LOG = HilosAgentType::HILOS_CHANGE_LOG;
    public const string HILOS_CHANGE_LOG_ARCHIVER = HilosAgentType::HILOS_CHANGE_LOG_ARCHIVER;

    /** Analytics section agent type. */
    public const string HILOS_ANALYTICS = HilosAgentType::HILOS_ANALYTICS;

    /** @var string Tasks agent type (monopolistic) */
    public const string TASKS = 'tasks';

    /** @var string Hilos index agent type (dashboard the shell gear links to) */
    public const string HILOS_INDEX = HilosAgentType::HILOS_INDEX;

    /** @var string Hilos notifications library agent type (owns the rows and the bell's group) */
    public const string HILOS_NOTIFICATIONS_LIBRARY = HilosAgentType::HILOS_NOTIFICATIONS_LIBRARY;

    /** @var string Hilos logs agent type (serves every screen of the logs section) */
    public const string HILOS_LOGS = HilosAgentType::HILOS_LOGS;

    /** Daemon section page agent type. */
    public const string HILOS_DAEMON = HilosAgentType::HILOS_DAEMON;

    /** Legal administration subscriptions and aggregate reads. */
    public const string HILOS_LEGAL = HilosAgentType::HILOS_LEGAL;
}
