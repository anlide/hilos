<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Pages\Hilos;

use Demo\RobloxGameServer\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosPublicContactsPage;

/**
 * PublicContactsPage - Public contacts page implementation for the roblox-game-server demo.
 */
final class PublicContactsPage extends AbstractHilosPublicContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
