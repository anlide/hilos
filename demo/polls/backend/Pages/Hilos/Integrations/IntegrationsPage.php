<?php

declare(strict_types=1);

namespace Demo\Polls\Pages\Hilos\Integrations;

use Demo\Polls\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;

/** Integrations overview page for Polls. */
final class IntegrationsPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
