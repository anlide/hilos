<?php

declare(strict_types=1);

namespace Demo\ConcertTickets\Pages\Hilos\Integrations;

use Demo\ConcertTickets\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;

/** Service keys page for Integrations. */
final class IntegrationsSecretsPage extends AbstractHilosIntegrationsSecretsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
