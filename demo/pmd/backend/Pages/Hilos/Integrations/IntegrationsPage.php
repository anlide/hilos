<?php

declare(strict_types=1);

namespace Demo\Pmd\Pages\Hilos\Integrations;

use Demo\Pmd\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;

/**
 * IntegrationsPage - Integrations overview for the PMD demo.
 */
final class IntegrationsPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
