<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Pages\Hilos\Integrations;

use Demo\RobloxGameServer\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;

/**
 * IntegrationsSecretsPage - Service keys for Integrations.
 */
final class IntegrationsSecretsPage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
