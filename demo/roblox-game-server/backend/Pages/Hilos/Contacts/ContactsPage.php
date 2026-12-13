<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Pages\Hilos\Contacts;

use Demo\RobloxGameServer\Constants\AgentType;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;

/**
 * ContactsPage - Contacts admin section for roblox-game-server demo.
 */
final class ContactsPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
