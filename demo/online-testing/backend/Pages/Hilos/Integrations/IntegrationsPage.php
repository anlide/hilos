<?php

declare(strict_types=1);

namespace Demo\OnlineTesting\Pages\Hilos\Integrations;

use Demo\OnlineTesting\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;

/** Integrations overview page for Online Testing. */
final class IntegrationsPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
