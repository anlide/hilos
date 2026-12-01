<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Pages\Hilos\Integrations;

use Demo\BinanceBtcTracker\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;

/**
 * IntegrationsSecretsPage - Service keys for Integrations.
 */
final class IntegrationsSecretsPage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
