<?php

declare(strict_types=1);

namespace Demo\Tasks\Pages\Hilos\Integrations;

use Demo\Tasks\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;

/**
 * Integrations overview for the project.
 */
final class IntegrationsPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
