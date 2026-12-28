<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Pages\Hilos;

use Demo\RobloxGameServer\Agents\Hilos\UserAgent;
use Demo\RobloxGameServer\Agents\Hilos\UsersLibraryAgent;
use Demo\RobloxGameServer\Browser\List\ProfileSessionsBrowserList;
use Demo\RobloxGameServer\Database\RobloxGameServerDbContext;
use Hilos\Pages\AbstractHilosProfileSessionsPage;

/**
 * Roblox Game Server binding of the framework current-user sessions page.
 *
 * Served by the person's own agent, while durable sessions stay on the sessions collection and live
 * tabs stay on the connections runtime; a guest is refused at the users library.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileSessionsPage extends AbstractHilosProfileSessionsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = self::PERSON_SUBSCRIPTION_AGENT_TYPE;

    public const array SUBSCRIPTION_AGENT_INDEX = self::PERSON_SUBSCRIPTION_AGENT_INDEX;

    public const array READS_DB = [...parent::READS_DB, RobloxGameServerDbContext::sessions];

    public const array REQUIRED_LISTS = [...parent::REQUIRED_LISTS, ProfileSessionsBrowserList::class];
}
