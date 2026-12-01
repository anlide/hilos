<?php

declare(strict_types=1);

namespace Demo\Chat\Pages\Hilos\Integrations;

use Demo\Chat\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;

/**
 * IntegrationsPage - Integrations overview for chat demo.
 */
final class IntegrationsPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
