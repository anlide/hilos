<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Pages\Hilos\Integrations;

use Demo\EcommerceShop\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;

/**
 * Service keys for Integrations.
 */
final class IntegrationsSecretsPage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
