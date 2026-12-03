<?php

declare(strict_types=1);

namespace Demo\ConcertTickets\Pages\Hilos\Integrations;

use Demo\ConcertTickets\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;

/** Integrations overview page for Concert Tickets. */
final class IntegrationsPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
