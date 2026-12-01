<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Pages\Hilos\Integrations;

use Demo\RobloxGameServer\Constants\AgentType;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;

/**
 * IntegrationsPage - Integrations overview for the roblox-game-server demo.
 */
final class IntegrationsPage extends AbstractHilosIntegrationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
