<?php

declare(strict_types=1);

namespace Demo\Preferans\Pages\Hilos\Integrations;

use Demo\Preferans\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;

/** Integrations overview page for Preferans. */
final class IntegrationsPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
